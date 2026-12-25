<?php

namespace App\Services;

use App\Models\Signature;
use App\Models\WorkflowInstance;
use App\Models\WorkflowInstanceStep;
use App\Models\WorkflowStatusLabel;
use App\Services\Document\DocumentServiceClient;
use App\Services\DocumentEnricherRegistry;
use App\Services\EffectiveResponsibilityService;
use App\Services\Visibility\VisibilityPolicyResolver;
use App\Services\Workflow\WorkflowInstanceResolverService;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class DocumentWorkflowService
{
    protected WorkflowInstanceResolverService $resolver;
    protected DocumentEnricherRegistry $registry;
    protected DocumentServiceClient $documentClient;
    protected WorkflowInstanceService $workflowInstanceService;
    protected EffectiveResponsibilityService $effectiveResponsibilityService;
    protected VisibilityPolicyResolver $visibilityPolicyResolver;
    protected DepartmentContextService $departmentContextService;
    protected ResponsibilityService $responsibilityService;
    

    const CONTEXT_VALIDATION = "TO_VALIDATE";
    const CONTEXT_MY_DOCUMENTS = "MY_DOCUMENTS";

    const FILTER_PENDING = "PENDING";
    const FILTER_IN_PROGRESS = "IN_PROGRESS";
    const FILTER_WAITING_CLOSURE = "PAID_WAITING_CLOSURE";
    const FILTER_COMPLETE = "COMPLETE";
    const FILTER_REJECTED = "REJECTED";
    const FILTER_ALL_DOCUMENTS = "ALL_DOCUMENTS";

    public function __construct(
        WorkflowInstanceResolverService $workflowInstanceResolverService,
        DocumentEnricherRegistry $documentEnricherRegistry,
        DocumentServiceClient $documentClient,
        WorkflowInstanceService $workflowInstanceService,
        EffectiveResponsibilityService $effectiveResponsibilityService,
        VisibilityPolicyResolver $visibilityPolicyResolver,
        DepartmentContextService $departmentContextService,
        ResponsibilityService $responsibilityService
        
    ) {
        $this->resolver = $workflowInstanceResolverService;
        $this->registry = $documentEnricherRegistry;
        $this->documentClient = $documentClient;
        $this->workflowInstanceService = $workflowInstanceService;
        $this->effectiveResponsibilityService = $effectiveResponsibilityService;
        $this->visibilityPolicyResolver = $visibilityPolicyResolver;
        $this->departmentContextService = $departmentContextService;
        $this->responsibilityService = $responsibilityService;
    }

    
public function getDocuments(
    array $params,
    Request $request,
    WorkflowPermissionService $permissionService
): array {

    /*
    |--------------------------------------------------------------------------
    | 0. Initialisation des mesures de performance
    |--------------------------------------------------------------------------
    |
    | step_ms  : durée depuis la dernière mesure.
    | total_ms : durée cumulée depuis le début de getDocuments().
    |
    | Les logs ne contiennent que des indicateurs techniques et des nombres
    | de documents. On évite de journaliser les données métier complètes.
    |
    */

    $perfStart = microtime(true);
    $perfLast = $perfStart;

    $logPerf = function (
        string $step,
        array $context = []
    ) use (&$perfLast, $perfStart) {

        $now = microtime(true);

        \Illuminate\Support\Facades\Log::debug(
            'WORKFLOW - PERF',
            array_merge([
                'step' => $step,
                'step_ms' => round(
                    ($now - $perfLast) * 1000,
                    2
                ),
                'total_ms' => round(
                    ($now - $perfStart) * 1000,
                    2
                ),
            ], $context)
        );

        $perfLast = $now;
    };

    /*
    |--------------------------------------------------------------------------
    | 1. Initialisation des paramètres
    |--------------------------------------------------------------------------
    */

    [
        "employeeId" => $employeeId,
        "userId" => $userId,
        "roleId" => $roleId,
        "document_type" => $document_type,
        "validationContext" => $validationContext,
        "filters" => $filters,
        "filterContext" => $filterContext,
        "currentPage" => $currentPage,
        "per_page" => $per_page,
        "isStat" => $isStat,
    ] = $params;

    $isExport = (bool) ($params["export"] ?? false);

    $logPerf('01_INITIALISATION', [
        'is_stat' => (bool) $isStat,
        'is_export' => $isExport,
        'validation_context' => $validationContext,
        'document_type_count' => is_array($document_type)
            ? count($document_type)
            : 0,
    ]);

    /*
    |--------------------------------------------------------------------------
    | 2. Construction de la requête Workflow
    |--------------------------------------------------------------------------
    */



    $baseQuery = $this->buildWorkflowQuery(
        $validationContext
    );

    if (!empty($document_type)) {
        $baseQuery->where(
            "workflow_instances.document_type_relation_name",
            $document_type
        );
    }

    $logPerf('02_BUILD_WORKFLOW_QUERY');

    /*
    |--------------------------------------------------------------------------
    | 3. Contexte de l'employé et de l'utilisateur
    |--------------------------------------------------------------------------
    */

    $currentEmployeeContext = $this
        ->effectiveResponsibilityService
        ->getContext($employeeId);

    $logPerf('03_GET_EMPLOYEE_CONTEXT');

    $currentUserContext = $this
        ->effectiveResponsibilityService
        ->getUserContext($employeeId);

    $logPerf('04_GET_USER_CONTEXT');

    /*
    |--------------------------------------------------------------------------
    | 4. Responsabilités effectives
    |--------------------------------------------------------------------------
    */

    $responsibilities = $this
        ->effectiveResponsibilityService
        ->getForEmployee(
            $employeeId,
            $currentEmployeeContext
        );

    $logPerf('05_GET_RESPONSIBILITIES', [
        'responsibilities_count' => is_countable($responsibilities)
            ? count($responsibilities)
            : null,
    ]);

    /*
    |--------------------------------------------------------------------------
    | 5. Sélection des identifiants de workflow
    |--------------------------------------------------------------------------
    */

    $documentIdsNotPaginated = $this->getDocumentIds(
        $filterContext,
        clone $baseQuery,
        $roleId,
        $userId,
        $validationContext,
        $document_type[0],
        $employeeId,
        $responsibilities,
        $filters,
        $filterContext['applyStatus'],
        $filterContext['applyRole']
    );

    // throw new Exception(json_encode($documentIdsNotPaginated), 1);


    $logPerf('06_GET_DOCUMENT_IDS', [
        'workflow_results_count' => is_countable(
            $documentIdsNotPaginated
        )
            ? count($documentIdsNotPaginated)
            : null,
    ]);

    /*
    |--------------------------------------------------------------------------
    | 6. Extraction des identifiants des documents
    |--------------------------------------------------------------------------
    */

    $documentIds = collect($documentIdsNotPaginated)
        ->pluck("document_id")
        ->filter()
        ->unique()
        ->values();

    // throw new Exception(json_encode($documentIds), 1);
    

    $logPerf('07_EXTRACT_DOCUMENT_IDS', [
        'document_ids_count' => $documentIds->count(),
    ]);

    /*
    |--------------------------------------------------------------------------
    | 7. Récupération des documents auprès du Document Service
    |--------------------------------------------------------------------------
    */

    $flatDocuments = collect(
        $this->documentClient->getDocumentTypesByIds(
            $documentIds->toArray()
        )
    )
        ->sortByDesc("id")
        ->values()
        ->all();

    // throw new Exception(json_encode($flatDocuments), 1);
    

    // throw new Exception(json_encode($flatDocuments), 1);
    

    $logPerf('08_GET_DOCUMENTS_BY_IDS', [
        'documents_count' => count($flatDocuments),
    ]);

    /*
    |--------------------------------------------------------------------------
    | 8. Récupération des permissions par type de document
    |--------------------------------------------------------------------------
    */

    $permissionsByDocType = $this->getPermissions(
        $flatDocuments,
        $userId,
        $roleId,
        $request,
        $permissionService
    );

    $logPerf('09_GET_PERMISSIONS', [
        'document_types_count' => count($permissionsByDocType),
    ]);

    // throw new Exception(json_encode($permissionsByDocType), 1);


    /*
    |--------------------------------------------------------------------------
    | 9. Préparation des départements des acteurs
    |--------------------------------------------------------------------------
    */

    $actorIds = collect($flatDocuments)
        ->pluck('actor_id')
        ->filter()
        ->unique()
        ->values()
        ->toArray();

    $currentDepartmentId = data_get(
        $currentEmployeeContext,
        'active_position.department_id'
    );

    $sameDepartmentMap = $this->getSameDepartmentMap(
        $actorIds,
        $currentDepartmentId
    );

    $logPerf('10_GET_SAME_DEPARTMENT_MAP', [
        'actor_ids_count' => count($actorIds),
        'department_map_count' => is_countable($sameDepartmentMap)
            ? count($sameDepartmentMap)
            : null,
    ]);

    /*
    |--------------------------------------------------------------------------
    | 10. Chargement des instances de workflow
    |--------------------------------------------------------------------------
    */

    $workflowInstances = WorkflowInstance::query()
        ->whereIn("document_id", $documentIds)
        ->get()
        ->keyBy("document_id");

    $logPerf('11_LOAD_WORKFLOW_INSTANCES', [
        'workflow_instances_count' => $workflowInstances->count(),
    ]);



    /*
    |--------------------------------------------------------------------------
    | 11. Chargement des étapes de workflow
    |--------------------------------------------------------------------------
    */

    $workflowInstanceIds = $workflowInstances
        ->pluck("id")
        ->filter()
        ->values()
        ->toArray();

    $workflowSteps = WorkflowInstanceStep::query()
        ->whereIn(
            "workflow_instance_id",
            $workflowInstanceIds
        )
        ->with([
            "workflowStep.workflowActionSteps.workflowAction"
        ])
        ->get()
        ->groupBy("workflow_instance_id");

    $logPerf('12_LOAD_WORKFLOW_STEPS', [
        'workflow_instance_ids_count' => count(
            $workflowInstanceIds
        ),
        'workflow_steps_count' => $workflowSteps->sum(
            function ($steps) {
                return $steps->count();
            }
        ),
    ]);

    /*
    |--------------------------------------------------------------------------
    | 12. Contrôle des permissions de visibilité
    |--------------------------------------------------------------------------
    */

    $filteredDocuments = collect($flatDocuments)
        ->filter(
            fn($doc) => $this->canView(
                $doc,
                $permissionsByDocType,
                $employeeId,
                $userId,
                $validationContext,
                $document_type,
                $responsibilities,
                $workflowInstances,
                $workflowSteps,
                $sameDepartmentMap,
                $currentUserContext
            )
        )
        ->values();

    // throw new Exception(json_encode($filteredDocuments), 1);
    

    $logPerf('13_FILTER_CAN_VIEW', [
        'documents_before' => count($flatDocuments),
        'documents_authorized' => $filteredDocuments->count(),
        'documents_rejected' => count($flatDocuments)
            - $filteredDocuments->count(),
    ]);

    /*
    |--------------------------------------------------------------------------
    | 13. Mode statistiques
    |--------------------------------------------------------------------------
    */

    if ($isStat) {

        $authorizedDocumentIds = $filteredDocuments
            ->pluck("id")
            ->values();

        $logPerf('14_STATS_PREPARATION', [
            'authorized_ids_count' => $authorizedDocumentIds->count(),
        ]);

    // throw new Exception(json_encode($filters), 1);


        $documentsCount = $this->documentClient->fetchDocuments(
            $authorizedDocumentIds,
            $document_type,
            $filters,
            $request,
            true,
            false
        );



        $logPerf('15_STATS_FETCH_DOCUMENTS');

        $logPerf('END_GET_DOCUMENTS', [
            'mode' => 'statistics',
            'result_count' => $documentsCount,
        ]);

        return [
            "count" => $documentsCount,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | 14. Identifiants de tous les documents autorisés
    |--------------------------------------------------------------------------
    */

    $authorizedDocumentIds = $filteredDocuments
        ->pluck("id")
        ->filter()
        ->unique()
        ->values();

    // throw new Exception(json_encode($authorizedDocumentIds), 1);


    $logPerf('14_PREPARE_AUTHORIZED_IDS', [
        'authorized_ids_count' => $authorizedDocumentIds->count(),
    ]);

    /*
    |--------------------------------------------------------------------------
    | 15. Application des filtres avant la pagination
    |--------------------------------------------------------------------------
    */

    logger()->info('AUTHORIZED DOCUMENT IDS - TYPE', [
    'type' => get_debug_type($authorizedDocumentIds),
    'class' => is_object($authorizedDocumentIds)
        ? get_class($authorizedDocumentIds)
        : null,
]);

    $documentsAfterFilters = $this->documentClient->fetchDocuments(
        $authorizedDocumentIds,
        $document_type,
        $filters,
        $request,
        false,
        true
    );

    // throw new Exception(json_encode($documentsAfterFilters), 1);


    $logPerf('15_FETCH_DOCUMENTS_WITH_FILTERS', [
        'authorized_ids_count' => $authorizedDocumentIds->count(),
        'returned_type' => is_object($documentsAfterFilters)
            ? get_class($documentsAfterFilters)
            : gettype($documentsAfterFilters),
    ]);

    /*
    |--------------------------------------------------------------------------
    | 16. Conversion du résultat en Collection
    |--------------------------------------------------------------------------
    */

    $documentsAfterFilters = collect($documentsAfterFilters)
        ->values();

    $logPerf('16_NORMALIZE_DOCUMENTS', [
        'documents_after_filters' => $documentsAfterFilters->count(),
    ]);

    /*
    |--------------------------------------------------------------------------
    | 17. Calcul du total après filtrage
    |--------------------------------------------------------------------------
    */

    $total = $documentsAfterFilters->count();

    $logPerf('17_COUNT_FILTERED_DOCUMENTS', [
        'total' => $total,
    ]);

    /*
    |--------------------------------------------------------------------------
    | 18. Préparation de la pagination
    |--------------------------------------------------------------------------
    */

    $page = max((int) $currentPage, 1);

    $perPage = max((int) $per_page, 1);

    $lastPage = max(
        1,
        (int) ceil($total / $perPage)
    );

    $logPerf('18_PREPARE_PAGINATION', [
        'requested_page' => (int) $currentPage,
        'per_page' => $perPage,
        'total' => $total,
        'last_page' => $lastPage,
    ]);

    /*
    |--------------------------------------------------------------------------
    | 19. Pagination / Export
    |--------------------------------------------------------------------------
    */

    if ($isExport) {

        $documentsToReturn = $documentsAfterFilters
            ->values();

    } else {

        $page = min($page, $lastPage);

        $documentsToReturn = $documentsAfterFilters
            ->slice(($page - 1) * $perPage, $perPage)
            ->values();
    }

    $logPerf('19_APPLY_PAGINATION', [
        'is_export' => $isExport,
        'current_page' => $page,
        'documents_to_return' => $documentsToReturn->count(),
    ]);

    /*
    |--------------------------------------------------------------------------
    | 20. Préparation des documents de la page courante
    |--------------------------------------------------------------------------
    */

    $documents = $documentsToReturn
        ->values()
        ->all();

    $filteredDocumentIds = collect($documents)
        ->pluck("id")
        ->filter()
        ->unique()
        ->values();

    $logPerf('20_PREPARE_CURRENT_PAGE', [
        'page_document_count' => count($documents),
        'page_document_ids_count' => $filteredDocumentIds->count(),
    ]);

    /*
    |--------------------------------------------------------------------------
    | 21. Métadonnées de pagination
    |--------------------------------------------------------------------------
    */

    $pagination = [
        "current_page" => $page,
        "per_page" => $perPage,
        "total" => $total,
        "last_page" => $lastPage,
    ];

    /*
    |--------------------------------------------------------------------------
    | 22. Retour anticipé si aucun document ne correspond
    |--------------------------------------------------------------------------
    */

    if (empty($documents)) {

        $logPerf('END_GET_DOCUMENTS', [
            'mode' => $isExport ? 'export' : 'normal',
            'result_count' => 0,
            'total_filtered' => $total,
        ]);

        return [
            "data" => [],
            "pagination" => $pagination,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | 23. Chargement des instances des documents retournés
    |--------------------------------------------------------------------------
    */

    $workflowInstances = WorkflowInstance::query()
        ->whereIn("document_id", $filteredDocumentIds)
        ->get()
        ->keyBy("document_id");

    $logPerf('21_LOAD_PAGE_WORKFLOW_INSTANCES', [
        'workflow_instances_count' => $workflowInstances->count(),
    ]);

    /*
    |--------------------------------------------------------------------------
    | 24. Récupération des contextes de disponibilité
    |--------------------------------------------------------------------------
    */

    $availabilityContexts = $this->availabilityContexts(
        $filteredDocumentIds->toArray()
    );

    $logPerf('22_GET_AVAILABILITY_CONTEXTS', [
        'contexts_count' => is_countable($availabilityContexts)
            ? count($availabilityContexts)
            : null,
    ]);

    $contextsByDocId = collect($availabilityContexts)
        ->keyBy("document_id");

    /*
    |--------------------------------------------------------------------------
    | 25. Enrichissement individuel des documents
    |--------------------------------------------------------------------------
    */

    $documents = collect($documents)
        ->map(function ($doc) use (
            $contextsByDocId,
            $workflowInstances,
            $userId
        ) {

            $context = $contextsByDocId->get($doc["id"]);

            $workflowInstance = $workflowInstances->get(
                $doc["id"]
            );

            return $this->enrichDocument(
                $doc,
                $workflowInstance,
                $userId,
                $context
            );

        })
        ->values()
        ->toArray();

    // throw new Exception(json_encode($documents), 1);
    

    $logPerf('23_ENRICH_DOCUMENTS_INDIVIDUALLY', [
        'documents_count' => count($documents),
    ]);

    /*
    |--------------------------------------------------------------------------
    | 26. Chargement des étapes actionnables
    |--------------------------------------------------------------------------
    */

    $actionableSteps = WorkflowInstanceStep::query()
        ->whereHas("assignments", function ($q) use ($roleId) {

            $q->where("role_id", $roleId)
                ->where("decision", "PENDING");

        })
        ->where("status", "PENDING")
        ->with("assignments")
        ->get()
        ->keyBy("workflow_instance_id");

    $logPerf('24_LOAD_ACTIONABLE_STEPS', [
        'actionable_steps_count' => $actionableSteps->count(),
    ]);

    /*
    |--------------------------------------------------------------------------
    | 27. Enrichissement final
    |--------------------------------------------------------------------------
    */

    $documents = $this->enrichDocuments(
        $documents,
        $permissionsByDocType,
        $workflowInstances,
        $actionableSteps,
        $employeeId,
        $userId,
        $validationContext
    );

    // throw new Exception(json_encode($workflowInstances), 1);


    $logPerf('25_ENRICH_DOCUMENTS_FINAL', [
        'documents_count' => is_countable($documents)
            ? count($documents)
            : null,
    ]);

    /*
    |--------------------------------------------------------------------------
    | 28. Réponse finale
    |--------------------------------------------------------------------------
    */

    $logPerf('END_GET_DOCUMENTS', [
        'mode' => $isExport ? 'export' : 'normal',
        'result_count' => is_countable($documents)
            ? count($documents)
            : null,
        'total_filtered' => $total,
        'current_page' => $page,
    ]);

    return [
        "data" => $documents,
        "pagination" => $pagination,
    ];
}

    public function OldgetDocuments(
    array $params,
    Request $request,
    WorkflowPermissionService $permissionService
): array {




    /*
    |--------------------------------------------------------------------------
    | 1. Initialisation
    |--------------------------------------------------------------------------
    |
    | On récupère les paramètres préparés par le contrôleur appelant.
    |
    | Important :
    | - $filters contient les filtres transmis par le frontend.
    | - $filterContext détermine les règles de sélection du workflow.
    | - $currentPage et $per_page définissent la pagination.
    | - $isStat indique si l'appel concerne les statistiques.
    |
    */

    [
        "employeeId" => $employeeId,
        "userId" => $userId,
        "roleId" => $roleId,
        "document_type" => $document_type,
        "validationContext" => $validationContext,
        "filters" => $filters,
        "filterContext" => $filterContext,
        "currentPage" => $currentPage,
        "per_page" => $per_page,
        "isStat" => $isStat,
    ] = $params;

    /*
    |--------------------------------------------------------------------------
    | 2. Détection du mode export
    |--------------------------------------------------------------------------
    |
    | En mode export :
    | - on conserve tous les documents autorisés correspondant aux filtres ;
    | - on ne découpe pas les résultats en pages.
    |
    */

    $isExport = (bool) ($params["export"] ?? false);


    /*
    |--------------------------------------------------------------------------
    | 3. Construction de la requête Workflow
    |--------------------------------------------------------------------------
    |
    | Cette requête détermine les instances de workflow correspondant
    | au contexte demandé.
    |
    | On conserve ici les règles de sélection existantes.
    |
    */

    $baseQuery = $this->buildWorkflowQuery(
        $validationContext
    );

    if (!empty($document_type)) {
        $baseQuery->where(
            "workflow_instances.document_type_relation_name",
            $document_type
        );
    }


    /*
    |--------------------------------------------------------------------------
    | 4. Contexte de l'employé et de l'utilisateur
    |--------------------------------------------------------------------------
    |
    | Ces contextes sont utilisés par les règles de responsabilité
    | et les contrôles de visibilité.
    |
    */

    $currentEmployeeContext = $this
        ->effectiveResponsibilityService
        ->getContext($employeeId);

    $currentUserContext = $this
        ->effectiveResponsibilityService
        ->getUserContext($employeeId);


    /*
    |--------------------------------------------------------------------------
    | 5. Responsabilités effectives
    |--------------------------------------------------------------------------
    |
    | On conserve la résolution actuelle des responsabilités de l'employé.
    |
    */

    $responsibilities = $this
        ->effectiveResponsibilityService
        ->getForEmployee(
            $employeeId,
            $currentEmployeeContext
        );


    /*
    |--------------------------------------------------------------------------
    | 6. Sélection des identifiants de workflow
    |--------------------------------------------------------------------------
    |
    | getDocumentIds() applique les règles de sélection existantes :
    | contexte, rôle, utilisateur, responsabilités et filtres de workflow.
    |
    | À ce stade, les filtres propres aux documents, comme la référence,
    | peuvent ne pas encore avoir été appliqués par le Document Service.
    |
    | C'est pourquoi nous ne devons pas encore appliquer la pagination.
    |
    */

    $documentIdsNotPaginated = $this->getDocumentIds(
        $filterContext,
        clone $baseQuery,
        $roleId,
        $userId,
        $validationContext,
        $document_type[0],
        $employeeId,
        $responsibilities,
        $filters,
        $filterContext['applyStatus'],
        $filterContext['applyRole']
    );


    /*
    |--------------------------------------------------------------------------
    | 7. Extraction des identifiants des documents
    |--------------------------------------------------------------------------
    |
    | On conserve tous les identifiants retournés par getDocumentIds().
    |
    | Aucun découpage en pages n'est effectué à ce stade.
    |
    */

    $documentIds = collect($documentIdsNotPaginated)
        ->pluck("document_id")
        ->filter()
        ->unique()
        ->values();


    /*
    |--------------------------------------------------------------------------
    | 8. Récupération des documents auprès du Document Service
    |--------------------------------------------------------------------------
    |
    | On récupère les documents correspondant aux identifiants sélectionnés.
    |
    | Cette première récupération sert à :
    | - obtenir les données nécessaires aux contrôles de visibilité ;
    | - préparer les permissions par type de document ;
    | - récupérer les informations nécessaires à canView().
    |
    | On ne passe pas encore les filtres dynamiques à cette méthode :
    | ils seront appliqués lors de la récupération finale.
    |
    | Cela évite d'exclure prématurément un document avant le contrôle
    | des permissions.
    |
    */

    $flatDocuments = collect(
        $this->documentClient->getDocumentTypesByIds(
            $documentIds->toArray()
        )
    )
        ->sortByDesc("id")
        ->values()
        ->all();


    /*
    |--------------------------------------------------------------------------
    | 9. Récupération des permissions par type de document
    |--------------------------------------------------------------------------
    |
    | Les permissions sont calculées sur les documents récupérés.
    |
    | Elles seront utilisées par canView() pour déterminer les documents
    | que l'employé est autorisé à consulter.
    |
    */

    $permissionsByDocType = $this->getPermissions(
        $flatDocuments,
        $userId,
        $roleId,
        $request,
        $permissionService
    );


    /*
    |--------------------------------------------------------------------------
    | 10. Préparation des départements des acteurs
    |--------------------------------------------------------------------------
    |
    | Ces données sont utilisées par getSameDepartmentMap() et les règles
    | de visibilité existantes.
    |
    */

    $actorIds = collect($flatDocuments)
        ->pluck('actor_id')
        ->filter()
        ->unique()
        ->values()
        ->toArray();

    $currentDepartmentId = data_get(
        $currentEmployeeContext,
        'active_position.department_id'
    );

    $sameDepartmentMap = $this->getSameDepartmentMap(
        $actorIds,
        $currentDepartmentId
    );


    /*
    |--------------------------------------------------------------------------
    | 11. Chargement des instances de workflow
    |--------------------------------------------------------------------------
    |
    | On charge les instances associées aux documents candidats.
    |
    | Ces instances sont nécessaires à canView().
    |
    */

    $workflowInstances = WorkflowInstance::query()
        ->whereIn("document_id", $documentIds)
        ->get()
        ->keyBy("document_id");


    /*
    |--------------------------------------------------------------------------
    | 12. Chargement des étapes de workflow
    |--------------------------------------------------------------------------
    |
    | On charge les étapes et les actions associées afin que canView()
    | puisse appliquer les règles de visibilité existantes.
    |
    */

    $workflowInstanceIds = $workflowInstances
        ->pluck("id")
        ->filter()
        ->values()
        ->toArray();

    $workflowSteps = WorkflowInstanceStep::query()
        ->whereIn(
            "workflow_instance_id",
            $workflowInstanceIds
        )
        ->with([
            "workflowStep.workflowActionSteps.workflowAction"
        ])
        ->get()
        ->groupBy("workflow_instance_id");


    /*
    |--------------------------------------------------------------------------
    | 13. Contrôle des permissions de visibilité
    |--------------------------------------------------------------------------
    |
    | Cette étape est essentielle.
    |
    | On conserve canView() afin que les filtres du frontend ne puissent
    | jamais contourner les permissions du workflow.
    |
    | Seuls les documents autorisés seront transmis à la récupération
    | finale.
    |
    */

    $filteredDocuments = collect($flatDocuments)
        ->filter(
            fn($doc) => $this->canView(
                $doc,
                $permissionsByDocType,
                $employeeId,
                $userId,
                $validationContext,
                $document_type,
                $responsibilities,
                $workflowInstances,
                $workflowSteps,
                $sameDepartmentMap,
                $currentUserContext
            )
        )
        ->values();


    /*
    |--------------------------------------------------------------------------
    | 14. Mode statistiques
    |--------------------------------------------------------------------------
    |
    | Le mode statistiques conserve son fonctionnement distinct.
    |
    | On transmet tous les identifiants autorisés au Document Service,
    | qui applique les filtres et calcule le nombre de résultats.
    |
    | Aucune pagination n'est appliquée ici.
    |
    */

    if ($isStat) {

        $authorizedDocumentIds = $filteredDocuments
            ->pluck("id")
            ->values();

        $documentsCount = $this->documentClient->fetchDocuments(
            $authorizedDocumentIds,
            $document_type,
            $filters,
            $request,
            true,
            false
        );

        return [
            "count" => $documentsCount,
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | 15. Identifiants de tous les documents autorisés
    |--------------------------------------------------------------------------
    |
    | CORRECTION PRINCIPALE :
    |
    | On récupère tous les identifiants des documents ayant passé canView().
    |
    | On ne doit surtout pas appliquer la pagination ici.
    |
    | Exemple :
    |
    | Documents autorisés :
    | [1574, 1572, 1570, ..., 1488, ...]
    |
    | Filtre :
    | reference = A5PB4U
    |
    | Si le document 1488 correspond à cette référence, il doit pouvoir
    | être récupéré même s'il se trouve après les dix premiers documents.
    |
    */

    $authorizedDocumentIds = $filteredDocuments
        ->pluck("id")
        ->filter()
        ->unique()
        ->values();


    /*
    |--------------------------------------------------------------------------
    | 16. Application des filtres avant la pagination
    |--------------------------------------------------------------------------
    |
    | On transmet TOUS les identifiants autorisés au Document Service.
    |
    | Le Document Service applique notamment :
    | - reference ;
    | - accounting_entry_number ;
    | - date_start et date_end ;
    | - status_paid et status ;
    | - employee_id ;
    | - document_type_id ;
    | - les autres filtres pris en charge par documentFilterService.
    |
    | Le résultat contient uniquement les documents correspondant aux
    | identifiants autorisés ET aux filtres demandés.
    |
    | IMPORTANT :
    | On ne transmet pas encore une liste d'identifiants paginée.
    |
    */

    $documentsAfterFilters = $this->documentClient->fetchDocuments(
        $authorizedDocumentIds,
        $document_type,
        $filters,
        $request,
        false,
        true
    );


    /*
    |--------------------------------------------------------------------------
    | 17. Conversion du résultat en Collection
    |--------------------------------------------------------------------------
    |
    | Cette collection permet d'appliquer la pagination après les filtres.
    |
    | Le Document Service trie déjà ses résultats par identifiant décroissant.
    | On conserve donc l'ordre retourné par ce service.
    |
    */

    $documentsAfterFilters = collect($documentsAfterFilters)
        ->values();


    /*
    |--------------------------------------------------------------------------
    | 18. Calcul du total après filtrage
    |--------------------------------------------------------------------------
    |
    | Le total doit représenter le nombre de documents correspondant
    | aux filtres, et non le nombre de documents avant leur application.
    |
    | C'est ce total qui doit alimenter la pagination du frontend.
    |
    */

    $total = $documentsAfterFilters->count();


    /*
    |--------------------------------------------------------------------------
    | 19. Préparation de la pagination
    |--------------------------------------------------------------------------
    |
    | On sécurise les valeurs reçues.
    |
    | page :
    |   minimum 1
    |
    | per_page :
    |   minimum 1
    |
    | last_page :
    |   minimum 1, même si aucun résultat n'est disponible.
    |
    */

    $page = max((int) $currentPage, 1);

    $perPage = max((int) $per_page, 1);

    $lastPage = max(
        1,
        (int) ceil($total / $perPage)
    );


    /*
    |--------------------------------------------------------------------------
    | 20. Pagination / Export
    |--------------------------------------------------------------------------
    |
    | Mode normal :
    |   On découpe les résultats APRÈS l'application des filtres.
    |
    | Mode export :
    |   On conserve tous les résultats filtrés, sans pagination.
    |
    */

    if ($isExport) {

        /*
         * Export :
         * tous les documents correspondant aux filtres sont conservés.
         */

        $documentsToReturn = $documentsAfterFilters
            ->values();

    } else {

        /*
         * Liste normale :
         * on évite de conserver une page supérieure à la dernière page.
         *
         * Exemple :
         * total = 2
         * per_page = 10
         * page demandée = 3
         *
         * La page est ramenée à 1.
         */

        $page = min($page, $lastPage);

        $documentsToReturn = $documentsAfterFilters
            ->slice(($page - 1) * $perPage, $perPage)
            ->values();
    }


    /*
    |--------------------------------------------------------------------------
    | 21. Préparation des documents de la page courante
    |--------------------------------------------------------------------------
    |
    | À partir de maintenant, on travaille uniquement sur les documents
    | qui doivent réellement être retournés au frontend.
    |
    | Les identifiants sont également utilisés pour récupérer les contextes
    | de disponibilité et les instances nécessaires aux enrichissements.
    |
    */

    $documents = $documentsToReturn
        ->values()
        ->all();

    $filteredDocumentIds = collect($documents)
        ->pluck("id")
        ->filter()
        ->unique()
        ->values();


    /*
    |--------------------------------------------------------------------------
    | 22. Métadonnées de pagination
    |--------------------------------------------------------------------------
    |
    | Le total correspond aux résultats filtrés avant pagination.
    |
    | En mode export, le tableau retourné n'est pas découpé en pages.
    | Les métadonnées restent calculées à partir du total et de per_page.
    |
    */

    $pagination = [
        "current_page" => $page,
        "per_page" => $perPage,
        "total" => $total,
        "last_page" => $lastPage,
    ];


    /*
    |--------------------------------------------------------------------------
    | 23. Retour anticipé si aucun document ne correspond
    |--------------------------------------------------------------------------
    |
    | Si les filtres ne correspondent à aucun document autorisé,
    | on retourne une liste vide avec des métadonnées cohérentes.
    |
    | On évite ainsi d'exécuter inutilement les requêtes d'enrichissement.
    |
    */

    if (empty($documents)) {

        return [
            "data" => [],
            "pagination" => $pagination,
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | 24. Chargement des instances des documents retournés
    |--------------------------------------------------------------------------
    |
    | Contrairement au premier chargement, utilisé pour canView(),
    | on ne charge ici que les instances des documents de la page courante.
    |
    | Cela réduit le volume de données manipulé pendant l'enrichissement.
    |
    */

    $workflowInstances = WorkflowInstance::query()
        ->whereIn("document_id", $filteredDocumentIds)
        ->get()
        ->keyBy("document_id");


    /*
    |--------------------------------------------------------------------------
    | 25. Récupération des contextes de disponibilité
    |--------------------------------------------------------------------------
    |
    | Les contextes sont chargés uniquement pour les documents de la page
    | courante.
    |
    */

    $availabilityContexts = $this->availabilityContexts(
        $filteredDocumentIds->toArray()
    );

    $contextsByDocId = collect($availabilityContexts)
        ->keyBy("document_id");


    /*
    |--------------------------------------------------------------------------
    | 26. Enrichissement individuel des documents
    |--------------------------------------------------------------------------
    |
    | On conserve enrichDocument() et ses paramètres existants.
    |
    | Chaque document reçoit :
    | - son instance de workflow ;
    | - son contexte de disponibilité ;
    | - les informations liées à l'utilisateur courant.
    |
    */

    $documents = collect($documents)
        ->map(function ($doc) use (
            $contextsByDocId,
            $workflowInstances,
            $userId
        ) {

            $context = $contextsByDocId->get($doc["id"]);

            /*
             * On conserve l'accès à l'instance correspondant au document.
             * La valeur peut être absente si aucune instance n'existe.
             */

            $workflowInstance = $workflowInstances->get(
                $doc["id"]
            );

            return $this->enrichDocument(
                $doc,
                $workflowInstance,
                $userId,
                $context
            );

        })
        ->values()
        ->toArray();


    /*
    |--------------------------------------------------------------------------
    | 27. Chargement des étapes actionnables
    |--------------------------------------------------------------------------
    |
    | On conserve la logique existante :
    | une étape est actionnable si elle est en attente et qu'une affectation
    | du rôle courant possède une décision PENDING.
    |
    */

    $actionableSteps = WorkflowInstanceStep::query()
        ->whereHas("assignments", function ($q) use ($roleId) {

            $q->where("role_id", $roleId)
                ->where("decision", "PENDING");

        })
        ->where("status", "PENDING")
        ->with("assignments")
        ->get()
        ->keyBy("workflow_instance_id");


    /*
    |--------------------------------------------------------------------------
    | 28. Enrichissement final
    |--------------------------------------------------------------------------
    |
    | On conserve enrichDocuments() pour compléter les données nécessaires
    | à l'affichage frontend.
    |
    | Les permissions calculées plus haut sont réutilisées.
    |
    */

    $documents = $this->enrichDocuments(
        $documents,
        $permissionsByDocType,
        $workflowInstances,
        $actionableSteps,
        $employeeId,
        $userId,
        $validationContext
    );


    /*
    |--------------------------------------------------------------------------
    | 29. Réponse finale
    |--------------------------------------------------------------------------
    |
    | On retourne :
    | - les documents correspondant aux filtres et à la page courante ;
    | - les métadonnées de pagination.
    |
    */

    return [
        "data" => $documents,
        "pagination" => $pagination,
    ];
}





protected function getSameDepartmentMap(
    array $employeeIds,
    int $currentDepartmentId
): array {

    $employeeIds = array_values(array_unique(
        array_filter($employeeIds)
    ));

    if (empty($employeeIds)) {
        return [];
    }

    $contexts = $this->departmentContextService
        ->getEmployeeContextMap($employeeIds);

    // throw new Exception(json_encode($contexts), 1);
    

    $result = [];

    foreach ($contexts as $employeeId => $context) {

        $departmentId = data_get(
            $context,
            'active_position.department_id'
        );

        $result[$employeeId] =
            $departmentId !== null &&
            (int) $departmentId === (int) $currentDepartmentId;
    }

    return $result;
}


    private function buildWorkflowQuery(string $validationContext)
    {
        // $query = WorkflowInstanceStep::query()->with("workflowInstance");

        $query = WorkflowInstanceStep::query()->join(
            "workflow_instances",
            "workflow_instance_steps.workflow_instance_id",
            "=",
            "workflow_instances.id"
        );

        if ($validationContext === self::CONTEXT_VALIDATION) {
        }

        if ($validationContext === self::CONTEXT_MY_DOCUMENTS) {
        }

        return $query;
    }

    private function enrichDocument(
        array $doc,
        WorkflowInstance $instance,
        $currentUserId,
        ?array $context
    ): array {
        if (!isset($doc["document_type_slug"])) {
            // throw new Exception(json_encode($doc), 1);
        }

        $resolver = $this->registry->resolve($doc["document_type"]["slug"]);

        $resolved = $resolver->enrich($doc, $context);

        // throw new Exception(json_encode($resolved), 1);

            $user = request()->get('user');

    // return
    $responsibilities =
    $user['employeeContext']['responsibilities'] ?? [];

    $isSuperAdmin = $this->responsibilityService->hasAnyCode(
    $responsibilities,
    [
        'SUPER_ADMIN',
        'DOCUMENT_ADMIN',
    ]
); 




        $cancelable = $this->workflowInstanceService->cancelable($instance);

        $resolved["availability"]["can_cancel"] = $isSuperAdmin ||  ( $cancelable && $currentUserId == $doc["created_by"]);
        // $resolved["availability"]["can_cancel"] =true;

       $workflowClosedAt = $this->workflowInstanceService->getWorkflowClosedAt($instance) ;

      

    $canDelete = $isSuperAdmin;

$resolved["availability"]['can_delete'] = $canDelete;
$resolved["availability"]['workflow_closed_at'] = $workflowClosedAt;



        return $resolved;
    }

    public function availabilityContexts(array $documentIds)
    {
        // 1. Récupérer tous les workflows en une fois
        $workflows = WorkflowInstance::query()
            ->whereIn("document_id", $documentIds)
            ->get()
            ->keyBy("document_id");

        // 2. Signatures en batch
        $signatures = Signature::query()
            ->whereIn("document_id", $documentIds)
            ->with("signatureType")
            ->get()
            ->groupBy("document_id");

        // 3. Steps en batch avec actions + permissions
        $workflowIds = $workflows->pluck("id")->toArray();

        $steps = WorkflowInstanceStep::query()
            ->whereIn("workflow_instance_id", $workflowIds)
            ->where("status", "COMPLETE")
            ->with(["workflowStep.workflowActionSteps.workflowAction"])
            ->get()
            ->groupBy("workflow_instance_id");

        // 4. Build response
        return collect($documentIds)
            ->map(function ($documentId) use ($workflows, $signatures, $steps) {
                $workflow = $workflows[$documentId] ?? null;

                if (!$workflow) {
                    return [
                        "document_id" => $documentId,
                        "workflow_status" => null,
                        "signatures" => [],
                        "completed_steps" => [],
                        "workflowClosedAt" => null,
                    ];
                }

                $docSignatures = ($signatures[$documentId] ?? collect())

                    ->map(function ($signature) {
                        return [
                            "code" => $signature->signatureType->code,
                            "signed" => true,
                            "signed_at" => $signature->signed_at,
                        ];
                    })
                    ->values();

                $docSteps = $this->formatCompletedSteps(
                    $steps[$workflow->id] ?? collect()
                );

                return [
                    "document_id" => $documentId,

                    "workflow_status" => $workflow->status,

                    "signatures" => $docSignatures,

                    "completed_steps" => $docSteps,

                    "workflowClosedAt" => $this->workflowInstanceService->getWorkflowClosedAt($workflow) 
                ];
            })
            ->values()
            ->toArray();
    }

    public function availabilityContext(int $documentId)
    {
        $workflow = WorkflowInstance::where(
            "document_id",
            $documentId
        )->first();

        if (!$workflow) {
            return response()->json([
                "workflow_status" => null,
                "signatures" => [],
                "completed_steps" => [],
            ]);
        }

        $signatures = Signature::query()
            ->where("document_id", $documentId)
            ->with("signatureType")
            ->get()
            ->map(function ($signature) {
                return [
                    "code" => $signature->signatureType->code,
                    "signed" => true,
                    "signed_at" => $signature->signed_at,
                ];
            });

        $completedSteps = WorkflowInstanceStep::query()
            ->where("workflow_instance_id", $workflow->id)
            ->where("status", "COMPLETE")
            ->with(["workflowStep.workflowActionSteps.workflowAction"])
            ->get();

        $docSteps = $this->formatCompletedSteps($completedSteps ?? collect());

        return response()->json([
            "workflow_status" => $workflow->status,

            "signatures" => $signatures,

            "completed_steps" => $docSteps,
        ]);
    }

    private function getDocumentIds(
        array $filterContext,
        Builder $query,
        int $roleId,
        int $userId,
        string $validationContext,
        string $document_type,
        int $employeeId,
        array $responsibilities,
        array $filters = [],
        bool $applyStatusFilter = true,
        bool $applyRoleFilter = true
    ) {
        // $filterContext = $filters["statut"];
        $statut = $filters["statut"] ?? null;

        // $applyStatusFilter = false;
        // $applyRoleFilter = false;

                // throw new Exception($applyRoleFilter, 1);
                // throw new Exception($applyRoleFilter, 1);


        if ($validationContext === self::CONTEXT_MY_DOCUMENTS) {
            if ($filterContext['context'] === self::FILTER_PENDING) {
                // throw new Exception($filterContext['context'], 1);

                /*
    |--------------------------------------------------------------------------
    | FILTRE ROLE (OPTIONNEL)
    |--------------------------------------------------------------------------
    */

                if ($applyRoleFilter) {
                    $query->whereHas("assignments", function ($q) use (
                        $roleId,
                        $statut
                    ) {
                        $q->where("role_id", $roleId)->where(
                            "decision",
                            "PENDING"
                            // $statut != "COMPLETE" ? $statut : "APPROVED"
                        );
                    });
                }

                /*
    |--------------------------------------------------------------------------
    | FILTRE STATUT
    |--------------------------------------------------------------------------
    */
                if ($applyStatusFilter && !empty($statut)) {
                // if ($applyRoleFilter && !empty($statut)) {

                // throw new Exception($filterContext['context'], 1);

                    $query->where(function ($q) use ($roleId, $statut) {
                        $q->whereHas("assignments", function ($a) use (
                            $roleId,
                            $statut
                        ) {
                            $a->where("role_id", $roleId)->where(
                                "decision",
                                "PENDING"
                                // $statut != "COMPLETE" ? $statut : "APPROVED"
                            );
                        })->where("status", "PENDING");
                    });
                }
            }

            if ($filterContext['context'] === self::FILTER_IN_PROGRESS) {
                if ($applyStatusFilter && !empty($statut)) {
                    // throw new Exception($filterContext['context'], 1);

                    $query->whereHas("workflowInstance", function ($q) use (
                        $statut
                    ) {
                        $q->where("status", "PENDING");
                    });
                }
            }

            if ($filterContext['context'] === self::FILTER_COMPLETE) {
                // throw new Exception($filterContext['context'], 1);

                $query->whereHas("workflowInstance", function ($q) use (
                    $statut
                ) {
                    $q->where("status", $statut);
                });
            }
        }

        if ($validationContext === self::CONTEXT_VALIDATION) {
            // throw new Exception($validationContext, 1);


            $policy = $this->visibilityPolicyResolver->resolve(
    $document_type
);

$query = $policy->apply(
    $query,
    $roleId,
    $userId,
    $employeeId,
    $responsibilities
);



            if ($filterContext['context'] === self::FILTER_PENDING) {
             
            


                /*
    |--------------------------------------------------------------------------
    | FILTRE ROLE (OPTIONNEL)
    |--------------------------------------------------------------------------
    */

                if ($applyRoleFilter) {
                    // throw new Exception($applyRoleFilter, 1);

                    $query
                        ->where("workflow_instance_steps.status", "PENDING")
                        ->whereHas("assignments", function ($q) use (
                            $roleId,
                            $statut
                        ) {
                            $q->where("role_id", $roleId)->where(
                                "decision",
                                "PENDING"
                            );
                        });
                }

                /*
    |--------------------------------------------------------------------------
    | FILTRE STATUT
    |--------------------------------------------------------------------------
    */

                // if ($applyStatusFilter && !empty($statut)) {
                //     $query->where(function ($q) use ($roleId, $statut) {
                //         $q->whereHas("assignments", function ($a) use (
                //             $roleId,
                //             $statut
                //         ) {
                //             $a->where("role_id", $roleId)->where("decision","PENDING");
                //         })->where("status", $statut);
                //     });
                // }
            }

            if ($filterContext['context'] === self::FILTER_IN_PROGRESS) {
                if ($applyStatusFilter && !empty($statut)) {
                   

                    $query->whereHas("workflowInstance", function ($q) use (
                        $statut
                    ) {
                        $q->where("status", "PENDING");
                    });
                }
            }

                    // throw new Exception($filterContext['context'], 1);


              if ($filterContext['context'] === self::FILTER_WAITING_CLOSURE) {


                if ($applyStatusFilter && !empty($statut)) {
                    
                    $status_label = WorkflowStatusLabel::whereCode($statut)->first();
                    
                    // throw new Exception($status_label, 1);

                    $query->where('workflow_instance_steps.workflow_status_label_id', $status_label->id);
                    // $query->where('workflow_instance.status', '!=', 'COMPLETE');
                    $query->whereHas("workflowInstance", function ($q) use (
                    $statut
                ) {
                    $q->where("status",  'PENDING');
                });

                }
            }

            //COMPLETE

            if ($filterContext['context'] === self::FILTER_COMPLETE) {
                // throw new Exception($filterContext['context'], 1);

                $query->whereHas("workflowInstance", function ($q) use (
                    $statut
                ) {
                    $q->where("status", $statut);
                });
            }

            if ($filterContext['context'] === self::FILTER_ALL_DOCUMENTS) {
            }
        }


        
        

        return $query
            ->select("workflow_instances.document_id")
            ->distinct()
            ->get();
        // ->paginate($count);

        // return $query
        //     ->get()
        //     ->pluck("workflowInstance.document_id")
        //     ->filter()
        //     ->unique()
        //     ->values();
    }




    private function getDocumentStats(
        array $documentTypes,
        string $context
    ): array {
        $query = WorkflowInstance::query();

        $query->whereIn("document_type_id", $documentTypes);

        return [
            "total" => (clone $query)->count(),

            "pending" => (clone $query)->where("status", "PENDING")->count(),

            "complete" => (clone $query)->where("status", "COMPLETE")->count(),

            "rejected" => (clone $query)->where("status", "REJECTED")->count(),
        ];
    }

    // protected function fetchDocuments(
    //     $documentIds,
    //     array $documentTypes,
    //     ?array $filters,
    //     Request $request,
    //     bool $isStat=false,
    //     bool $shouldEnrich = true
    // ): array {
        
    //     $response = Http::withToken($request->bearerToken())
    //         ->acceptJson()
    //         ->get(config("services.document_service.base_url") . "/lby-ids", [
    //             "ids" => $documentIds->toArray(),
    //             "documentTypes" => $documentTypes,
    //             "filters" => $filters,
    //             "shouldEnrich" => $shouldEnrich,
    //             "isStat"=>$isStat
    //         ]);

       

    //     if ($response->ok()) {

    //     // throw new Exception(json_encode($response->json()[0]), 1);

    //         return $response->json();
    //     } else {
    //         throw new Exception(json_encode($response->body()), 1);
    //     }

    //     // return $response->ok() ? $response->json() : [];
    // }

    protected function getPermissions(
        array $documents,
        int $userId,
        int $roleId,
        Request $request,
        WorkflowPermissionService $workflowPermissionService
    ) {
        $data = [
            "user_id" => $userId,
            "role_id" => $roleId,
            "count" => count($documents),
            "documents" => $documents,
        ];

        $permissions = $workflowPermissionService->checkPermissions2(
            $data,
            $request
        );

        // app()->call(
        //     'App\Http\Controllers\WorkflowValidationController@checkPermissions2',
        //     ['data' => $data, 'request' => $request]
        // );

        return collect($permissions)->keyBy("documentId");
    }

    protected function enrichDocuments(
        array $documents,
        $permissionsByDocType,
        $workflowInstances,
        $actionableSteps,
        int $employeeId,
        int $userId,
        string $context
    ): array {
        // $translations = $this->statusTranslations();

        // throw new Exception(json_encode($documents), 1);

        return collect($documents)
           
            ->map(function ($doc) use (
                $workflowInstances,
                $actionableSteps
            ) {
                $instance = $workflowInstances[$doc["id"]] ?? null;

                $doc["workflow_status"] = null;
                $doc["can_validate"] = false;

                $status_label_resolved =$this->resolver->resolveWorkflowStatusLabel($instance) ??
                    "N/D";

                // throw new Exception(json_encode($status_label_resolved), 1);

                if ($instance) {
                    $doc["workflow_status"] = $status_label_resolved;
                    $doc["can_validate"] = isset(
                        $actionableSteps[$instance->id]
                    );
                }

                return $doc;
            })
            ->values()
            ->toArray();
    }

    private function formatCompletedSteps($steps)
    {
        return $steps
            ->map(function ($step) {
                return [
                    "code" => $step->workflowStep->code,

                    "name" => $step->workflowStep->name,

                    "actions" => $step->workflowStep->workflowActionSteps
                        ->map(function ($actionStep) {
                            return [
                                "action" => [
                                    "id" => $actionStep->workflowAction->id,
                                    "name" => $actionStep->workflowAction->name,
                                    "label" =>
                                        $actionStep->workflowAction
                                            ->action_label,
                                ],

                                "permission_required" =>
                                    $actionStep->permission_required,

                                "message" => $actionStep->action_step_message,

                                "transaction_type_code" =>
                                    $actionStep->transaction_type_code,

                                "requirements" => $actionStep->requirements,

                                "visibility_requirements" =>
                                    $actionStep->visibility_requirements,
                            ];
                        })
                        ->values(),
                ];
            })
            ->values();
    }

    private function getStepsByPermissions(
        array $completedSteps,
        array $permissions
    ): array {
        return collect($completedSteps)
            ->map(function ($instanceStep) use ($permissions) {
                $matchedActions = collect(
                    $instanceStep["workflow_step"]["workflow_action_steps"] ??
                        []
                )
                    ->filter(function ($actionStep) use ($permissions) {
                        return in_array(
                            $actionStep["permission_required"] ?? null,
                            $permissions
                        );
                    })
                    ->map(function ($actionStep) {
                        return [
                            "permission_required" =>
                                $actionStep["permission_required"],

                            "message" =>
                                $actionStep["action_step_message"] ?? null,

                            "transaction_type_code" =>
                                $actionStep["transaction_type_code"] ?? null,

                            "requirements" =>
                                $actionStep["requirements"] ?? null,

                            "visibility_requirements" =>
                                $actionStep->visibility_requirements ?? null,

                            "action" => [
                                "id" =>
                                    $actionStep["workflow_action"]["id"] ??
                                    null,
                                "name" =>
                                    $actionStep["workflow_action"]["name"] ??
                                    null,
                                "label" =>
                                    $actionStep["workflow_action"][
                                        "action_label"
                                    ] ?? null,
                            ],
                        ];
                    })
                    ->values();

                if ($matchedActions->isEmpty()) {
                    return null;
                }

                return [
                    "step_id" => $instanceStep["workflow_step_id"],

                    "instance_step_id" => $instanceStep["id"],

                    "name" => $instanceStep["workflow_step"]["name"] ?? null,

                    "status" => $instanceStep["status"],

                    "executed_at" => $instanceStep["executed_at"],

                    "actions" => $matchedActions,
                ];
            })
            ->filter()
            ->values()
            ->toArray();
    }

    protected function hasFinancialDocumentCityResponsibility(
    array $currentUserContext
): bool {
    $cityResponsibilities = [
        'VIEW_ALL_FINANCIAL_DOCUMENT_YAOUNDE',
        'VIEW_ALL_FINANCIAL_DOCUMENT_KRIBI',
        // 'VIEW_ALL_FINANCIAL_DOCUMENT_DOUALA',
    ];

    return $this->responsibilityService->hasAnyCode(
        $currentUserContext['employeeContext']['responsibilities'] ?? [],
        $cityResponsibilities
    );
}

    protected function canViewFinancialDocumentForAssignmentPlace(
    array $doc,
    array $currentUserContext
): bool {
    $assignmentPlace = strtoupper(
        trim((string) data_get($doc, 'actor_details.assignment_place', ''))
    );

    switch ($assignmentPlace) {
        case 'YAOUNDE':
            return (bool) data_get(
                $currentUserContext,
                'assignmentContext.canViewFinancialDocYaounde',
                false
            );

        // case 'DOUALA':
        //     return (bool) data_get(
        //         $currentUserContext,
        //         'assignmentContext.canViewFinancialDocDouala',
        //         false
        //     );

        case 'KRIBI':
            return (bool) data_get(
                $currentUserContext,
                'assignmentContext.canViewFinancialDocKribi',
                false
            );

        default:
            return false;
    }
}

    protected function canView(
    array $doc,
    object $permissionsByDocType,
    int $employeeId,
    int $userId,
    string $context,
    array $currentDocTypeSlug,
    array $responsibilities,
     $workflowInstances,
     $workflowSteps,
     $sameDepartmentMap,
     $currentUserContext
): bool {



    $perm = $permissionsByDocType[
    $doc["document_type_id"]
] ?? null;


    // throw new Exception(json_encode($perm), 1);



if (!$perm) {
    return false;
}

    /*
    |--------------------------------------------------------------------------
    | Owner / Actor
    |--------------------------------------------------------------------------
    */

    $isOwner = $doc["created_by"] === $userId;

    $isActor =
        $doc["actor_type"] === "EMPLOYEE" &&
        $doc["actor_id"] === $employeeId;

    


    /*
    |--------------------------------------------------------------------------
    | MY DOCUMENTS
    |--------------------------------------------------------------------------
    */

    if ($context === "MY_DOCUMENTS") {
        return $isOwner || $isActor;
    }

    // throw new Exception(json_encode($context), 1);

    /*
    |--------------------------------------------------------------------------
    | Document type
    |--------------------------------------------------------------------------
    */

    // throw new Exception(json_encode($currentDocTypeSlug), 1);

    if (
        !in_array(
            $doc["document_type"]["relation_name"],
            $currentDocTypeSlug
        )
    ) { 
        return false;
    }



    $isDocAssistance = isset($doc['child_type']) && $doc['child_type'] == "ASSISTANCE";

 

        // throw new Exception(json_encode($canViewFinancialDocYaounde), 1);
        // throw new Exception(json_encode($currentUserContext['assignmentContext']), 1);
        




    /*
    |--------------------------------------------------------------------------
    | Workflow
    |--------------------------------------------------------------------------
    */

    $workflowInstance = $workflowInstances->get($doc["id"]);

    if (!$workflowInstance) {
        return false;
    }

    $steps = $workflowSteps->get($workflowInstance->id, collect());


    // $completedSteps = $steps->where(
    //     "status",
    //     "COMPLETE"
    // );


    /*
    |--------------------------------------------------------------------------
    | Signatures
    |--------------------------------------------------------------------------
    */

    // $completedStepWithSignPermission =
    //     $this->getStepsByPermissions(
    //         $completedSteps->toArray(),
    //         ["sign"]
    //     );


    // $stepWithSignPermission =
    //     $this->getStepsByPermissions(
    //         $steps->toArray(),
    //         ["sign"]
    //     );


    // $hasSignStep = !empty($stepWithSignPermission);

    // $hasCompletedSignStep = !empty($completedStepWithSignPermission);

    $hasSignStep = false;
$hasCompletedSignStep = false;

foreach ($steps as $instanceStep) {

    $actionSteps =
        $instanceStep->workflowStep->workflowActionSteps ?? [];

    foreach ($actionSteps as $actionStep) {

        if (($actionStep->permission_required ?? null) !== "sign") {
            continue;
        }

        $hasSignStep = true;

        if ($instanceStep->status === "COMPLETE") {
            $hasCompletedSignStep = true;
        }

        if ($hasSignStep && $hasCompletedSignStep) {
            break 2;
        }
    }
}


    /*
    |--------------------------------------------------------------------------
    | Responsibilities
    |--------------------------------------------------------------------------
    */

    $isAccounting = in_array(
        "ACCOUNTING",
        $responsibilities
    );

    $isSignatory = in_array(
        "SIGNATORY",
        $responsibilities
    );

    $canViewAllAssistance = in_array(
        "VIEW_ALL_ASSISTANCE_REGULARIZATION",
        $responsibilities
    );

   

        // throw new Exception(json_encode($isPurchaseDoc), 1);


    /*
    |--------------------------------------------------------------------------
    | Accounting visibility rule
    |--------------------------------------------------------------------------
    */

    if (
        $hasSignStep &&
        !$hasCompletedSignStep &&
        $isAccounting &&
        !$isSignatory
    ) {
        return false;
    }

    // throw new Exception(json_encode($currentDocTypeSlug), 1);





//        $beneficiaryIsFromYaounde = $doc['actor_details']['assignment_place'] == "YAOUNDE";
//     $beneficiaryIsFromDouala = $doc['actor_details']['assignment_place'] == "DOUALA";
//     $beneficiaryIsFromKribi = $doc['actor_details']['assignment_place'] == "KRIBI";

//     // $currentUserCanViewFinancialDocYaounde = 
//     $canViewFinancialDocYaounde = (bool) data_get(
//     $currentUserContext,
//     'assignmentContext.canViewFinancialDocYaounde',
//     false
// );


        // throw new Exception(json_encode($currentDocTypeSlug), 1);

     
        
        if ($this->hasFinancialDocumentCityResponsibility($currentUserContext) && !in_array(
            $doc["document_type"]["relation_name"],
            $currentDocTypeSlug
        )) {
    // Le user possède une responsabilité financière liée à une ville

       $assignmentPlace = strtoupper(
        trim((string) data_get($doc, 'actor_details.assignment_place', ''))
    );

      $actor_details =  data_get($doc, 'actor_details', []);

      $canViewFinancialDocYaounde =  (bool) data_get(
                $currentUserContext,
                'assignmentContext.canViewFinancialDocYaounde',
                false
            );

        
    // throw new Exception(json_encode($doc), 1);


    if ($assignmentPlace == "YAOUNDE") {

    
    // throw new Exception(json_encode($assignmentPlace), 1);
    // throw new Exception(json_encode($canViewFinancialDocYaounde), 1);
    // throw new Exception(json_encode($currentUserContext), 1);
    
    
        
    
    }

    

      if ($this->canViewFinancialDocumentForAssignmentPlace(
    $doc,
    $currentUserContext
)) {

// throw new Exception("yes", 1);

    return true;
}
else{

// throw new Exception("no", 1);
return false;
}


}



    if ($canViewAllAssistance && $isDocAssistance) {

    
    // if (condition) {
        return true;
    // } else {
    //     return false;
    // }
    
    
    
        
    }


    




    /*
    |--------------------------------------------------------------------------
    | Permissions
    |--------------------------------------------------------------------------
    */

    // $perm = $permissionsByDocType[
    //     $doc["document_type_id"]
    // ] ?? null;

    // if (!$perm) {
    //     return false;
    // }

    $permissions = $perm["permissions"];

     $isUserFromPurchaseService = in_array(
        "PURCHASE_SERVICE",
        $responsibilities
    );

    $isPurchaseDoc = $doc['document_type']['code'] == 'PURCHASE_REQUEST';

    if ($isPurchaseDoc && (!$isUserFromPurchaseService && !$permissions["view_all"] && !$permissions["view_department"])) {

// throw new Exception($permissions["view_all"], 1);


    return false;
                
        
    
    }

// throw new Exception($permissions["view_all"], 1);


    // /*
    // |--------------------------------------------------------------------------
    // | Owner / Actor
    // |--------------------------------------------------------------------------
    // */

    // $isOwner = $doc["created_by"] === $userId;

    // $isActor =
    //     $doc["actor_type"] === "EMPLOYEE" &&
    //     $doc["actor_id"] === $employeeId;


    /*
    |--------------------------------------------------------------------------
    | Department
    |--------------------------------------------------------------------------
    */
    // $start = microtime(true);

    // $isSameDepartment = //true;
    
    // $this->checkSameDepartment(
    //     $doc["actor_id"],
    //     $employeeId
    // );
    $actorId = $doc["actor_id"] ?? null;

    $isSameDepartment = $actorId !== null
        ? ($sameDepartmentMap[$actorId] ?? false)
        : false;

    // $duration = (microtime(true) - $start) * 1000;

    // if ($duration > 10) {
    //     logger()->info("SLOW checkSameDepartment", [
    //         "document_id" => $doc["id"],
    //         "actor_id" => $doc["actor_id"],
    //         "employee_id" => $employeeId,
    //         "duration_ms" => round($duration, 2),
    //     ]);
    // }


    // /*
    // |--------------------------------------------------------------------------
    // | MY DOCUMENTS
    // |--------------------------------------------------------------------------
    // */

    // if ($context === "MY_DOCUMENTS") {
    //     return $isOwner || $isActor;
    // }


    /*
    |--------------------------------------------------------------------------
    | TO VALIDATE / IN PROGRESS / COMPLETE
    |--------------------------------------------------------------------------
    */

    if (
        $context === "TO_VALIDATE" ||
        $context === "IN_PROGRESS" ||
        $context === "COMPLETE"
    ) {
        return
            ($permissions["view_department"] && $isSameDepartment)
            ||
            $permissions["view_all"];
    }


    /*
    |--------------------------------------------------------------------------
    | ALL DOCUMENTS
    |--------------------------------------------------------------------------
    */

    if ($context === "ALL_DOCUMENTS") {
        return
            $permissions["view_all"]
            ||
            (
                $permissions["view_department"]
                && $isSameDepartment
            )
            ||
            (
                $permissions["view_own"]
                && $isOwner
            );
    }


    return false;
}

 

    protected function checkSameDepartment(
        ?int $employee1,
        ?int $employee2
    ): bool {
        if (
            empty($employee1) ||
            empty($employee2) ||
            $employee1 == 0 ||
            $employee2 == 0
        ) {
            return false;
        }

        $response = Http::acceptJson()->get(
            config("services.department_service.base_url") .
                "/employees/same-department",
            [
                "employee1_id" => $employee1,
                "employee2_id" => $employee2,
            ]
        );

        if (!$response->successful()) {
            throw new Exception(
                json_encode([
                    "body" => $response->body(),
                    "employee1_id" => $employee1,
                    "employee2_id" => $employee2,
                ]),
                1
            );
            return false;
        }

        return (bool) data_get($response->json(), "same_department", false);
    }

    protected function statusTranslations(): array
    {
        return [
            "NOT_STARTED" => [
                "label" => "Validation non démarrée",
                "emoji" => "⏳",
                "color" => "info",
            ],
            "PENDING" => [
                "label" => "En cours de validation",
                "emoji" => "🟡",
                "color" => "warning",
            ],
            "COMPLETE" => [
                "label" => "Validation terminée",
                "emoji" => "✅",
                "color" => "success",
            ],
            "REJECT" => [
                "label" => "Rejetée",
                "emoji" => "❌",
                "color" => "error",
            ],
        ];
    }
}
