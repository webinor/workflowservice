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
    /*
    |--------------------------------------------------------------------------
    | Services injectés
    |--------------------------------------------------------------------------
    |
    | DocumentWorkflowService est uniquement un orchestrateur.
    | Chaque responsabilité métier est déléguée à un service spécialisé.
    |
    */

    protected DocumentServiceClient $documentClient;

    protected DocumentWorkflowQueryService $queryService;

    protected DocumentWorkflowContextService $contextService;

    protected DocumentWorkflowEnrichmentService $enrichmentService;

    protected DocumentWorkflowPermissionService $permissionService;


    /*
    |--------------------------------------------------------------------------
    | Contextes de consultation
    |--------------------------------------------------------------------------
    */

    const CONTEXT_VALIDATION = "TO_VALIDATE";
    const CONTEXT_MY_DOCUMENTS = "MY_DOCUMENTS";


    /*
    |--------------------------------------------------------------------------
    | Filtres de workflow
    |--------------------------------------------------------------------------
    */

    const FILTER_PENDING = "PENDING";
    const FILTER_IN_PROGRESS = "IN_PROGRESS";
    const FILTER_WAITING_CLOSURE = "PAID_WAITING_CLOSURE";
    const FILTER_COMPLETE = "COMPLETE";
    const FILTER_REJECTED = "REJECTED";
    const FILTER_ALL_DOCUMENTS = "ALL_DOCUMENTS";


    /*
    |--------------------------------------------------------------------------
    | Constructeur
    |--------------------------------------------------------------------------
    */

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


    /*
    |--------------------------------------------------------------------------
    | Récupération des documents associés aux workflows
    |--------------------------------------------------------------------------
    |
    | Cette méthode orchestre les différentes opérations :
    |
    | 1. Initialisation des paramètres.
    | 2. Construction de la requête Workflow.
    | 3. Récupération des contextes utilisateur et employé.
    | 4. Sélection des identifiants des documents.
    | 5. Récupération des documents depuis Document Service.
    | 6. Vérification des permissions.
    | 7. Filtrage des documents visibles.
    | 8. Application des filtres métier.
    | 9. Pagination ou export.
    | 10. Enrichissement des documents.
    |
    | Les règles métier et les traitements sont délégués aux services
    | spécialisés. L'ordre des opérations est conservé.
    |
    */

    public function getDocuments(
        array $params,
        Request $request,
        WorkflowPermissionService $permissionService
    ): array {

        /*
        |--------------------------------------------------------------------------
        | 00. Initialisation des mesures de performance
        |--------------------------------------------------------------------------
        |
        | step_ms :
        | Durée écoulée depuis le dernier appel à logPerf().
        |
        | total_ms :
        | Durée cumulée depuis le début de getDocuments().
        |
        | memory_mb :
        | Mémoire actuellement utilisée par PHP.
        |
        | peak_memory_mb :
        | Pic de mémoire utilisé pendant l'exécution du processus.
        |
        */

        $perfStart = microtime(true);
        $perfLast = $perfStart;

        $logPerf = function (
            string $step,
            array $context = []
        ) use (&$perfLast, $perfStart) {

            $now = microtime(true);

            $stepDuration = ($now - $perfLast) * 1000;
            $totalDuration = ($now - $perfStart) * 1000;

            Log::debug('WORKFLOW - PERFORMANCE', array_merge([

                'step' => $step,

                'step_ms' => round($stepDuration, 2),

                'total_ms' => round($totalDuration, 2),

                'memory_mb' => round(
                    memory_get_usage(true) / 1024 / 1024,
                    2
                ),

                'peak_memory_mb' => round(
                    memory_get_peak_usage(true) / 1024 / 1024,
                    2
                ),

            ], $context));

            $perfLast = $now;
        };


        /*
        |--------------------------------------------------------------------------
        | 01. Initialisation des paramètres
        |--------------------------------------------------------------------------
        |
        | Extraction des paramètres transmis à la méthode.
        |
        | Le paramètre export permet de distinguer une consultation
        | paginée d'une récupération complète destinée à un export.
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

        $isExport = (bool) ($params["export"] ?? false);

        $logPerf('01_INITIALIZATION', [
            'is_stat' => (bool) $isStat,
            'is_export' => $isExport,
            'validation_context' => $validationContext,
            'document_type_count' => is_array($document_type)
                ? count($document_type)
                : 0,
        ]);


        /*
        |--------------------------------------------------------------------------
        | 02. Construction de la requête Workflow
        |--------------------------------------------------------------------------
        |
        | DocumentWorkflowQueryService construit la requête de base
        | permettant de récupérer les instances de workflow concernées.
        |
        | Si un type de document est fourni, on limite la requête
        | à ce type.
        |
        */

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
        | 03. Récupération des contextes utilisateur et employé
        |--------------------------------------------------------------------------
        |
        | Récupération :
        |
        | - du contexte professionnel de l'employé ;
        | - du contexte utilisateur et de ses responsabilités ;
        | - des responsabilités effectives de l'employé.
        |
        | Ces informations seront utilisées pour déterminer les droits
        | de consultation des documents.
        |
        */

        $currentEmployeeContext = $this->contextService
            ->getEmployeeContext($employeeId);

        $currentUserContext = $this->contextService
            ->getUserContext($employeeId);

        $responsibilities = $this->contextService
            ->getResponsibilities(
                $employeeId,
                $currentEmployeeContext
            );

        $logPerf('03_LOAD_USER_CONTEXTS', [
            'responsibilities_count' => is_countable($responsibilities)
                ? count($responsibilities)
                : null,
        ]);


        /*
        |--------------------------------------------------------------------------
        | 04. Sélection des identifiants des workflows
        |--------------------------------------------------------------------------
        |
        | Le QueryService applique les règles de sélection :
        |
        | - contexte de validation ;
        | - rôle et utilisateur ;
        | - filtres de statut ;
        | - responsabilités ;
        | - contexte de filtrage.
        |
        | On récupère ici les résultats avant pagination.
        |
        */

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

        $logPerf('04_SELECT_WORKFLOW_DOCUMENT_IDS', [
            'workflow_results_count' => is_countable(
                $documentIdsNotPaginated
            )
                ? count($documentIdsNotPaginated)
                : null,
        ]);


        /*
        |--------------------------------------------------------------------------
        | 05. Extraction des identifiants des documents
        |--------------------------------------------------------------------------
        |
        | Extraction des document_id retournés par les workflows.
        |
        | On élimine les valeurs vides et les doublons afin de ne récupérer
        | chaque document qu'une seule fois auprès du Document Service.
        |
        */

        $documentIds = collect($documentIdsNotPaginated)
            ->pluck("document_id")
            ->filter()
            ->unique()
            ->values();

        $logPerf('05_EXTRACT_DOCUMENT_IDS', [
            'document_ids_count' => $documentIds->count(),
        ]);


        /*
        |--------------------------------------------------------------------------
        | 06. Récupération des documents depuis Document Service
        |--------------------------------------------------------------------------
        |
        | Les identifiants obtenus depuis Workflow Service sont transmis
        | au Document Service.
        |
        | Les documents sont ensuite triés par identifiant décroissant.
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

        $logPerf('06_FETCH_DOCUMENTS', [
            'documents_count' => count($flatDocuments),
        ]);


        /*
        |--------------------------------------------------------------------------
        | 07. Récupération des permissions par type de document
        |--------------------------------------------------------------------------
        |
        | Le PermissionService interroge WorkflowPermissionService afin
        | de récupérer les permissions applicables aux différents types
        | de documents.
        |
        | Les permissions sont regroupées par document_type_id.
        |
        */

        $permissionsByDocType = $this->permissionService->getPermissions(
            $flatDocuments,
            $userId,
            $roleId,
            $request,
            $permissionService
        );

        $logPerf('07_LOAD_DOCUMENT_PERMISSIONS', [
            'document_types_count' => count($permissionsByDocType),
        ]);


        /*
        |--------------------------------------------------------------------------
        | 08. Préparation des départements des acteurs
        |--------------------------------------------------------------------------
        |
        | Extraction des identifiants des acteurs associés aux documents.
        |
        | Le ContextService détermine ensuite si chaque acteur appartient
        | au même département que l'employé actuellement connecté.
        |
        | Cette information sera utilisée dans les règles de visibilité.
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

        $sameDepartmentMap = $this->contextService
            ->getSameDepartmentMap(
                $actorIds,
                $currentDepartmentId
            );

        $logPerf('08_LOAD_ACTOR_DEPARTMENTS', [
            'actor_ids_count' => count($actorIds),
            'department_map_count' => is_countable($sameDepartmentMap)
                ? count($sameDepartmentMap)
                : null,
        ]);


        /*
        |--------------------------------------------------------------------------
        | 09. Chargement des instances de workflow
        |--------------------------------------------------------------------------
        |
        | Récupération des instances de workflow correspondant aux
        | identifiants des documents sélectionnés.
        |
        | Les résultats sont indexés par document_id afin de faciliter
        | leur accès pendant le contrôle des permissions.
        |
        */

        $workflowInstances = WorkflowInstance::query()
            ->whereIn("document_id", $documentIds)
            ->get()
            ->keyBy("document_id");

        $logPerf('09_LOAD_WORKFLOW_INSTANCES', [
            'workflow_instances_count' => $workflowInstances->count(),
        ]);


        /*
        |--------------------------------------------------------------------------
        | 10. Chargement des étapes de workflow
        |--------------------------------------------------------------------------
        |
        | Récupération des étapes associées aux instances de workflow.
        |
        | Les relations workflowStep, workflowActionSteps et workflowAction
        | sont chargées à l'avance afin d'éviter les requêtes répétitives
        | pendant le contrôle des permissions.
        |
        | Les étapes sont regroupées par workflow_instance_id.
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

        $logPerf('10_LOAD_WORKFLOW_STEPS', [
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
        | 11. Contrôle des permissions de visibilité
        |--------------------------------------------------------------------------
        |
        | Chaque document est soumis au contrôle de visibilité du
        | DocumentWorkflowPermissionService.
        |
        | Les règles prennent notamment en compte :
        |
        | - les permissions du type de document ;
        | - les responsabilités de l'employé ;
        | - les acteurs et leurs départements ;
        | - les instances et étapes de workflow ;
        | - le contexte utilisateur.
        |
        | Seuls les documents autorisés sont conservés.
        |
        */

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

        $logPerf('11_FILTER_VISIBLE_DOCUMENTS', [
            'documents_before' => count($flatDocuments),
            'documents_authorized' => $filteredDocuments->count(),
            'documents_rejected' => count($flatDocuments)
                - $filteredDocuments->count(),
        ]);


        /*
        |--------------------------------------------------------------------------
        | 12. Traitement du mode statistiques
        |--------------------------------------------------------------------------
        |
        | En mode statistiques, on récupère uniquement le nombre de
        | documents autorisés correspondant aux filtres transmis.
        |
        | Ce traitement s'arrête ici : il n'est pas nécessaire de charger
        | les documents complets ni de procéder à leur enrichissement.
        |
        */

        if ($isStat) {

            $authorizedDocumentIds = $filteredDocuments
                ->pluck("id")
                ->values();

            $logPerf('12_PREPARE_STATISTICS', [
                'authorized_ids_count' => $authorizedDocumentIds->count(),
            ]);

            $documentsCount = $this->documentClient->fetchDocuments(
                $authorizedDocumentIds,
                $document_type,
                $filters,
                $request,
                true,
                false,
                false
            );

            $logPerf('13_FETCH_STATISTICS', [
                'result_count' => $documentsCount,
            ]);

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
        | 13. Extraction des identifiants des documents autorisés
        |--------------------------------------------------------------------------
        |
        | On récupère les identifiants des documents ayant passé le contrôle
        | des permissions de visibilité.
        |
        | Ces identifiants serviront aux opérations de filtrage métier
        | et de pagination.
        |
        */

        $authorizedDocumentIds = $filteredDocuments
            ->pluck("id")
            ->filter()
            ->unique()
            ->values();

        $logPerf('12_PREPARE_AUTHORIZED_DOCUMENT_IDS', [
            'authorized_ids_count' => $authorizedDocumentIds->count(),
        ]);


        /*
        |--------------------------------------------------------------------------
        | 14. Application des filtres métier
        |--------------------------------------------------------------------------
        |
        | Le Document Service applique les filtres transmis à la méthode
        | sur les identifiants des documents autorisés.
        |
        | À cette étape, les documents ne sont pas encore enrichis.
        |
        */

        $documentsAfterFilters = $this->documentClient->fetchDocuments(
            $authorizedDocumentIds,
            $document_type,
            $filters,
            $request,
            false,
            false,
            false
        );

        $logPerf('13_APPLY_DOCUMENT_FILTERS', [
            'authorized_ids_count' => $authorizedDocumentIds->count(),
            'returned_count' => is_countable($documentsAfterFilters)
                ? count($documentsAfterFilters)
                : null,
            'returned_type' => is_object($documentsAfterFilters)
                ? get_class($documentsAfterFilters)
                : gettype($documentsAfterFilters),
        ]);


        /*
        |--------------------------------------------------------------------------
        | 15. Normalisation des résultats
        |--------------------------------------------------------------------------
        |
        | Conversion du résultat en Collection Laravel afin de garantir
        | un traitement homogène pour les opérations suivantes.
        |
        */

        $documentsAfterFilters = collect($documentsAfterFilters)
            ->values();

        $logPerf('14_NORMALIZE_FILTERED_DOCUMENTS', [
            'documents_after_filters' => $documentsAfterFilters->count(),
        ]);


        /*
        |--------------------------------------------------------------------------
        | 16. Calcul du nombre total de documents
        |--------------------------------------------------------------------------
        |
        | Le total correspond au nombre de documents après application
        | des filtres métier et avant pagination.
        |
        */

        $total = $documentsAfterFilters->count();

        $logPerf('15_COUNT_FILTERED_DOCUMENTS', [
            'total' => $total,
        ]);


        /*
        |--------------------------------------------------------------------------
        | 17. Préparation de la pagination
        |--------------------------------------------------------------------------
        |
        | On sécurise les paramètres de pagination :
        |
        | - la page doit être supérieure ou égale à 1 ;
        | - le nombre d'éléments par page doit être supérieur ou égal à 1 ;
        | - la dernière page est calculée à partir du total.
        |
        */

        $page = max((int) $currentPage, 1);

        $perPage = max((int) $per_page, 1);

        $lastPage = max(
            1,
            (int) ceil($total / $perPage)
        );

        $logPerf('16_PREPARE_PAGINATION', [
            'requested_page' => (int) $currentPage,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $lastPage,
        ]);


        /*
        |--------------------------------------------------------------------------
        | 18. Application de la pagination ou préparation de l'export
        |--------------------------------------------------------------------------
        |
        | En mode export :
        | Tous les documents correspondant aux filtres sont conservés.
        |
        | En mode normal :
        | Seuls les documents de la page demandée sont conservés.
        |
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

        $logPerf('17_APPLY_PAGINATION', [
            'is_export' => $isExport,
            'current_page' => $page,
            'documents_to_return' => $documentsToReturn->count(),
        ]);


        /*
        |--------------------------------------------------------------------------
        | 19. Préparation des documents de la page courante
        |--------------------------------------------------------------------------
        |
        | Extraction des documents retenus après pagination.
        |
        | On récupère également leurs identifiants uniques pour les
        | opérations ultérieures de récupération et d'enrichissement.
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

        $logPerf('18_PREPARE_CURRENT_PAGE', [
            'page_document_count' => count($documents),
            'page_document_ids_count' => $filteredDocumentIds->count(),
        ]);


        /*
        |--------------------------------------------------------------------------
        | 20. Préparation des métadonnées de pagination
        |--------------------------------------------------------------------------
        |
        | Les métadonnées sont préparées avant le retour éventuel
        | d'une collection vide.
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
        | 21. Retour anticipé si aucun document ne correspond
        |--------------------------------------------------------------------------
        |
        | Lorsqu'aucun document n'est disponible après les filtres,
        | on retourne immédiatement une réponse vide.
        |
        | Il est inutile dans ce cas de solliciter à nouveau le Document
        | Service ou de charger les informations de workflow.
        |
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
        | 22. Récupération et enrichissement des documents de la page
        |--------------------------------------------------------------------------
        |
        | Une seconde récupération est effectuée auprès du Document Service.
        |
        | Cette fois, les options d'enrichissement sont activées afin
        | d'obtenir les informations complémentaires nécessaires à
        | l'affichage des documents.
        |
        | Les documents sont ensuite réordonnés selon l'ordre des
        | identifiants issus de la pagination.
        |
        */

        $documents = $this->documentClient->fetchDocuments(
            $filteredDocumentIds,
            $document_type,
            $filters,
            $request,
            false,
            true,
            true
        );

        // Indexation des documents par identifiant.
        $documentsById = collect($documents)->keyBy('id');

        // Restauration de l'ordre initial de la pagination.
        $documents = $filteredDocumentIds
            ->map(function ($id) use ($documentsById) {
                return $documentsById->get($id);
            })
            ->filter()
            ->values()
            ->all();

        $logPerf('19_FETCH_AND_ENRICH_PAGE_DOCUMENTS', [
            'requested_ids_count' => $filteredDocumentIds->count(),
            'enriched_documents_count' => count($documents),
        ]);


        /*
        |--------------------------------------------------------------------------
        | 23. Chargement des instances de workflow de la page
        |--------------------------------------------------------------------------
        |
        | On récupère à nouveau les instances de workflow, cette fois
        | uniquement pour les documents de la page courante.
        |
        | Cette récupération permet de limiter les données manipulées
        | pendant l'enrichissement final.
        |
        */

        $workflowInstances = WorkflowInstance::query()
            ->whereIn("document_id", $filteredDocumentIds)
            ->get()
            ->keyBy("document_id");

        $logPerf('20_LOAD_PAGE_WORKFLOW_INSTANCES', [
            'workflow_instances_count' => $workflowInstances->count(),
        ]);


        /*
        |--------------------------------------------------------------------------
        | 24. Récupération des contextes de disponibilité
        |--------------------------------------------------------------------------
        |
        | Le EnrichmentService récupère les informations de disponibilité
        | des documents en effectuant un traitement groupé.
        |
        | Ces informations permettent notamment de déterminer les actions
        | disponibles pour chaque document.
        |
        | Les contextes sont indexés par document_id pour faciliter
        | leur association avec les documents.
        |
        */

        $availabilityContexts = $this->enrichmentService
            ->availabilityContexts(
                $filteredDocumentIds->toArray()
            );

        $logPerf('21_LOAD_AVAILABILITY_CONTEXTS', [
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
        |
        | Chaque document est enrichi avec :
        |
        | - son instance de workflow ;
        | - son contexte de disponibilité ;
        | - les informations liées à l'utilisateur courant.
        |
        | Le traitement est délégué au DocumentWorkflowEnrichmentService.
        |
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

        $logPerf('22_ENRICH_DOCUMENTS_INDIVIDUALLY', [
            'documents_count' => count($documents),
        ]);


        /*
        |--------------------------------------------------------------------------
        | 26. Chargement des étapes actionnables
        |--------------------------------------------------------------------------
        |
        | On récupère les étapes de workflow :
        |
        | - dont le statut est PENDING ;
        | - possédant une affectation au rôle courant ;
        | - dont la décision de l'affectation est également PENDING.
        |
        | Ces informations permettent de déterminer si l'utilisateur
        | peut intervenir sur les documents.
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

        $logPerf('23_LOAD_ACTIONABLE_STEPS', [
            'actionable_steps_count' => $actionableSteps->count(),
        ]);


        /*
        |--------------------------------------------------------------------------
        | 27. Enrichissement final des documents
        |--------------------------------------------------------------------------
        |
        | Dernière phase d'enrichissement.
        |
        | Le EnrichmentService complète les documents avec les informations
        | relatives à leur statut de workflow et à leur possibilité
        | de validation par le rôle courant.
        |
        */

        $documents = $this->enrichmentService->enrichDocuments(
            $documents,
            $workflowInstances,
            $actionableSteps
        );

        $logPerf('24_FINAL_DOCUMENT_ENRICHMENT', [
            'documents_count' => is_countable($documents)
                ? count($documents)
                : null,
        ]);


        /*
        |--------------------------------------------------------------------------
        | 28. Préparation de la réponse finale
        |--------------------------------------------------------------------------
        |
        | Retour des documents enrichis ainsi que des métadonnées
        | de pagination.
        |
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


    /*
    |--------------------------------------------------------------------------
    | Récupération du contexte de disponibilité d'un document
    |--------------------------------------------------------------------------
    |
    | Cette méthode reste exposée par DocumentWorkflowService pour
    | préserver les appels existants, notamment depuis WorkflowController.
    |
    | Le traitement est délégué au DocumentWorkflowEnrichmentService.
    |
    */

    public function availabilityContext(int $documentId)
    {
        return $this->enrichmentService->availabilityContext($documentId);
    }
}