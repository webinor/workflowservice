<?php

namespace App\Services;


use App\Models\WorkflowInstance;
use App\Models\WorkflowInstanceStep;
use App\Services\Document\DocumentServiceClient;
use App\Services\DocumentWorkflow\DocumentWorkflowContextService;
use App\Services\DocumentWorkflow\DocumentWorkflowEnrichmentService;
use App\Services\DocumentWorkflow\DocumentWorkflowPermissionService;
use App\Services\DocumentWorkflow\DocumentWorkflowQueryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;


    class DocumentWorkflowService
{
    protected DocumentServiceClient $documentClient;

    protected DocumentWorkflowQueryService $queryService;

    protected DocumentWorkflowContextService $contextService;

    protected DocumentWorkflowEnrichmentService $enrichmentService;

    protected DocumentWorkflowPermissionService $permissionService;

    const CONTEXT_VALIDATION = "TO_VALIDATE";
    const CONTEXT_MY_DOCUMENTS = "MY_DOCUMENTS";

    const FILTER_PENDING = "PENDING";
    const FILTER_IN_PROGRESS = "IN_PROGRESS";
    const FILTER_WAITING_CLOSURE = "PAID_WAITING_CLOSURE";
    const FILTER_COMPLETE = "COMPLETE";
    const FILTER_REJECTED = "REJECTED";
    const FILTER_ALL_DOCUMENTS = "ALL_DOCUMENTS";

    public function __construct(
        DocumentServiceClient $documentClient,
        DocumentWorkflowQueryService $queryService,
        DocumentWorkflowContextService $contextService,
        DocumentWorkflowEnrichmentService $enrichmentService,
        DocumentWorkflowPermissionService $permissionService
    ) {
        $this->documentClient = $documentClient;
        $this->queryService = $queryService;
        $this->contextService = $contextService;
        $this->enrichmentService = $enrichmentService;
        $this->permissionService = $permissionService;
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

        Log::debug(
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



    // $baseQuery = $this->buildWorkflowQuery(
    //     $validationContext
    // );

    $baseQuery = $this->queryService->buildWorkflowQuery(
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

    $currentEmployeeContext = $this->contextService
    ->getEmployeeContext($employeeId);

$currentUserContext = $this->contextService
    ->getUserContext($employeeId);

$responsibilities = $this->contextService
    ->getResponsibilities($employeeId, $currentEmployeeContext);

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

    // $documentIdsNotPaginated = $this->getDocumentIds(
    //     $filterContext,
    //     clone $baseQuery,
    //     $roleId,
    //     $userId,
    //     $validationContext,
    //     $document_type[0],
    //     $employeeId,
    //     $responsibilities,
    //     $filters,
    //     $filterContext['applyStatus'],
    //     $filterContext['applyRole']
    // );

    $documentIdsNotPaginated = $this->queryService->getDocumentIds(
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

    $permissionsByDocType = $this->permissionService->getPermissions(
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

    // $sameDepartmentMap = $this->getSameDepartmentMap(
    //     $actorIds,
    //     $currentDepartmentId
    // );

    $sameDepartmentMap = $this->contextService
    ->getSameDepartmentMap($actorIds, $currentDepartmentId);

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

    // $documentUuids = collect($documentIdsNotPaginated)
    //     ->pluck("document_uuid")
    //     ->filter()
    //     ->unique()
    //     ->values();

    // throw new Exception(json_encode($documentUuids), 1);


    $filteredDocuments = collect($flatDocuments)
        ->filter(
            fn($doc) => $this->permissionService->canView(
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

    // throw new Exception(json_encode($authorizedDocumentIds->count()), 1);


        $documentsCount = $this->documentClient->fetchDocuments(
            $authorizedDocumentIds,
            $document_type,
            $filters,
            $request,
            true,
            false,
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

    // throw new Exception(json_encode(count($flatDocuments)), 1);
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
        false,
        false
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
| 23. Récupération et enrichissement des documents de la page courante
|--------------------------------------------------------------------------
|
| À ce stade :
| - les permissions Workflow ont été contrôlées ;
| - les filtres métier ont été appliqués ;
| - la pagination a été effectuée.
|
| Nous récupérons donc uniquement les documents réellement nécessaires.
|
*/

$documents = $this->documentClient->fetchDocuments(
    $filteredDocumentIds,
    $document_type,
    $filters,//    [],
    $request,
    false,
    true,
    true
);

// On conserve l'ordre exact de la pagination.
$documentsById = collect($documents)->keyBy('id');

$documents = $filteredDocumentIds
    ->map(function ($id) use ($documentsById) {
        return $documentsById->get($id);
    })
    ->filter()
    ->values()
    ->all();

$logPerf('21_FETCH_AND_ENRICH_PAGE_DOCUMENTS', [
    'requested_ids_count' => $filteredDocumentIds->count(),
    'enriched_documents_count' => count($documents),
]);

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

    $availabilityContexts = $this->enrichmentService->availabilityContexts(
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

            return $this->enrichmentService->enrichDocument(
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

    $documents = $this->enrichmentService->enrichDocuments(
        $documents,
        $workflowInstances,
        $actionableSteps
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

   


    public function availabilityContext(int $documentId)
{
    return $this->enrichmentService->availabilityContext($documentId);
}


 
}
