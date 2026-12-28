<?php

namespace App\Http\Controllers;

use App\Models\Workflow;
use Illuminate\Support\Str;
use App\Models\WorkflowStep;
use App\Models\WorkflowStepRole;
use App\Models\WorkflowCondition;
use App\Models\WorkflowTransition;
use Illuminate\Support\Facades\DB;
use App\Models\DocumentTypeWorkflow;
use App\Models\WorkflowInstanceStep;
use App\Http\Requests\StoreWorkflowRequest;
use App\Http\Requests\UpdateWorkflowRequest;
use App\Models\Signature;
use App\Models\WorkflowActionStep;
use App\Models\WorkflowActionStepEvent;
use App\Models\WorkflowEventAudience;
use App\Models\WorkflowInstance;
use App\Models\WorkflowStatusLabel;
use App\Models\WorkflowStepAttachmentType;
use App\Services\Cache\ApplicationCacheService;
use App\Services\Cache\WorkflowConfigurationCacheService;
use App\Services\DocumentWorkflowService;
use App\Services\Workflow\WorkflowInstanceResolverService;
use App\Services\WorkflowInstanceService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

use function PHPUnit\Framework\isEmpty;

class WorkflowController extends Controller
{
    protected WorkflowInstanceService $workflowInstanceService;
    // protected WorkflowInstanceResolverService $resolver;
    protected ApplicationCacheService $cache;
    protected WorkflowConfigurationCacheService $workflowConfigurationCacheService;

    public function __construct(
        WorkflowInstanceService $workflowInstanceService,
        ApplicationCacheService $cache,
        WorkflowConfigurationCacheService $workflowConfigurationCacheService
    ) {
        // WorkflowInstanceResolverService $workflowInstanceResolverService
        $this->workflowInstanceService = $workflowInstanceService;
        $this->cache = $cache;
        $this->workflowConfigurationCacheService = $workflowConfigurationCacheService;
        // $this->resolver = $workflowInstanceResolverService;
    }
    /**
     * Display a listing of the resource.
     *
     * Retourne les workflows actifs avec leurs étapes et transitions.
     *
     * @return \Illuminate\Http\JsonResponse
     */

    public function index(Request $request)
{
    $feature = 'workflow_configurations';
    $cacheKey = 'index:v1';

    $startedAt = microtime(true);
    $computationMs = 0;
    $workflowCount = 0;

    $cacheEnabled = $this->cache->enabled($feature);

    // Vérification préalable pour distinguer HIT et MISS.
    $cacheHit = $cacheEnabled
        && $this->cache->has($feature, $cacheKey);

    $cacheStatus = !$cacheEnabled
        ? 'BYPASS'
        : ($cacheHit ? 'HIT' : 'MISS');

    try {

        $mapped = $this->cache->remember(
            $feature,
            $cacheKey,
            function () use (
                $request,
                &$computationMs,
                &$workflowCount
            ) {

                $computationStartedAt = microtime(true);

                try {

                    $token = $request->bearerToken();

                    /*
                    |--------------------------------------------------------------------------
                    | 1. Chargement des workflows et relations
                    |--------------------------------------------------------------------------
                    */

                    $workflows = Workflow::with([
                        "steps.stepRoles",
                        "steps.attachmentTypes",
                        "transitions.conditions",
                        "transitions.fromStep",
                        "transitions.toStep",
                        "documentTypeWorkflow",
                    ])->get();

                    $workflowCount = $workflows->count();

                    /*
                    |--------------------------------------------------------------------------
                    | 2. Transformation des workflows
                    |--------------------------------------------------------------------------
                    */

                    $mapped = $workflows->map(function ($workflow) use ($token) {

                        $attachmentTypesData = collect([]);

                        /*
                        |--------------------------------------------------------------------------
                        | 2.1 Récupération des types de pièces jointes
                        |--------------------------------------------------------------------------
                        */

                        $attachmentTypeIds = $workflow->steps
                            ->flatMap(function ($step) {
                                return $step->attachmentTypes->pluck(
                                    "attachment_type_id"
                                );
                            })
                            ->unique()
                            ->values()
                            ->all();

                        if (!empty($attachmentTypeIds)) {

                            $response = Http::acceptJson()
                                ->withHeaders([
                                    "Authorization" => "Bearer " . $token,
                                ])
                                ->get(
                                    config("services.document_service.base_url") .
                                    "/get-attachment-types",
                                    [
                                        "ids" => implode(",", $attachmentTypeIds),
                                    ]
                                );

                            if ($response->failed()) {
                                throw new \RuntimeException(
                                    "Document Service indisponible lors de la récupération des types de pièces jointes. HTTP " .
                                    $response->status()
                                );
                            }

                            $attachmentTypesData = collect(
                                $response->json()["data"] ?? []
                            )->keyBy("id");
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | 2.2 Construction du workflow
                        |--------------------------------------------------------------------------
                        */

                        return [
                            "id" => $workflow->id,
                            "name" => $workflow->name,
                            "code" => $workflow->code,

                            /*
                            |--------------------------------------------------------------------------
                            | Étapes
                            |--------------------------------------------------------------------------
                            */

                            "steps" => $workflow->steps->map(function ($step) use (
                                $attachmentTypesData
                            ) {

                                return [
                                    "id" => (string) $step->id,
                                    "stepName" => $step->name,
                                    "position" => $step->position,
                                    "stepStatus" => $step->workflow_status_label_id,
                                    "assignationMode" => $step->assignment_mode,
                                    "assignmentRule" => $step->assignment_rule,

                                    "is_payment_step" => $step->is_payment_step
                                        ? "1"
                                        : "0",

                                    "is_archived_step" => $step->is_archived_step
                                        ? "1"
                                        : "0",

                                    "roleId" => $step->stepRoles->map(function ($role) {
                                        return $role->role_id;
                                    }),

                                    "attachmentTypeCategoryRequiredId" => $step->attachmentTypes
                                        ->map(function ($attachmentType) use (
                                            $attachmentTypesData
                                        ) {

                                            $docType = $attachmentTypesData[
                                                $attachmentType->attachment_type_id
                                            ] ?? null;

                                            $categoryName = data_get(
                                                $docType,
                                                'attachment_type_category.name'
                                            );

                                            return [
                                                "id" => $attachmentType->attachment_type_id,

                                                "name" => $docType["name"] ?? null,

                                                "slug" => $docType["slug"] ?? null,

                                                "category_id" => $docType[
                                                    "attachment_type_category_id"
                                                ] ?? null,

                                                "category" => $categoryName
                                                    ? Str::lower($categoryName . "-attachment")
                                                    : "",
                                            ];
                                        }),
                                ];
                            }),

                            /*
                            |--------------------------------------------------------------------------
                            | Transitions
                            |--------------------------------------------------------------------------
                            */

                            "transitions" => $workflow->transitions->map(
                                function ($transition) {

                                    return [
                                        "id" => (string) $transition->id,

                                        "fromStep" => (string) $transition->from_step_id,

                                        "toStep" => (string) $transition->to_step_id,

                                        "name" => $transition->name,

                                        "conditionType" => Str::upper(
                                            $transition->type
                                        ),

                                        /*
                                        |--------------------------------------------------------------------------
                                        | Règles bloquantes
                                        |--------------------------------------------------------------------------
                                        */

                                        "blockingRuleGroups" => $transition->conditions
                                            ->where("condition_kind", "BLOCKING")
                                            ->map(function ($condition) {

                                                $condition->group_id =
                                                    $condition->group_id ?? "default";

                                                return $condition;

                                            })
                                            ->groupBy("group_id")
                                            ->map(function ($conditions, $groupId) {

                                                return [
                                                    "id" => $groupId,

                                                    "rules" => $conditions
                                                        ->map(function ($condition) {

                                                            return [
                                                                "id" => $condition->id,

                                                                "type" => $condition->condition_type,

                                                                "existsTarget" => $condition->required_type,

                                                                "value" => is_array(
                                                                    $condition->required_id
                                                                )
                                                                    ? collect(
                                                                        $condition->required_id
                                                                    )->map(function ($value) {
                                                                        return (string) $value;
                                                                    })
                                                                    : $condition->value,

                                                                "operator" => $condition->operator,

                                                                "field" => $condition->field ?? null,
                                                            ];
                                                        })
                                                        ->values(),
                                                ];
                                            })
                                            ->values(),

                                        /*
                                        |--------------------------------------------------------------------------
                                        | Règles de chemin
                                        |--------------------------------------------------------------------------
                                        */

                                        "pathRuleGroups" => $transition->conditions
                                            ->where("condition_kind", "PATH")
                                            ->map(function ($condition) {

                                                $condition->group_id =
                                                    $condition->group_id ?? "default";

                                                return $condition;

                                            })
                                            ->groupBy("group_id")
                                            ->map(function ($conditions, $groupId) {

                                                return [
                                                    "id" => $groupId,

                                                    "rules" => $conditions
                                                        ->map(function ($condition) {

                                                            return [
                                                                "id" => $condition->id,

                                                                "type" => $condition->condition_type,

                                                                "field" => $condition->field,

                                                                "operator" => $condition->operator,

                                                                "value" => $condition->value,

                                                                "nextStep" => $condition->next_step_id,
                                                            ];
                                                        })
                                                        ->values(),
                                                ];
                                            })
                                            ->values(),
                                    ];
                                }
                            ),

                            /*
                            |--------------------------------------------------------------------------
                            | Type de document associé
                            |--------------------------------------------------------------------------
                            */

                            "document_type" => $workflow->documentTypeWorkflow
                                ? [
                                    "id" => $workflow->documentTypeWorkflow->id,

                                    "document_type_id" =>
                                        $workflow->documentTypeWorkflow
                                            ->document_type_id,
                                ]
                                : null,

                            /*
                            |--------------------------------------------------------------------------
                            | Date de création
                            |--------------------------------------------------------------------------
                            */

                            "created_at" => $workflow->created_at
                                ? $workflow->created_at->format("Y-m-d H:i:s")
                                : "",
                        ];
                    })->values()->all();

                    return $mapped;

                } finally {

                    $computationMs = round(
                        (microtime(true) - $computationStartedAt) * 1000,
                        2
                    );

                }
            }
        );

        /*
        |--------------------------------------------------------------------------
        | 3. Mesures de performance du cache
        |--------------------------------------------------------------------------
        */

        $totalMs = round(
            (microtime(true) - $startedAt) * 1000,
            2
        );

        Log::info("APPLICATION_CACHE_METRIC", [

            "service" => "workflow",

            "feature" => $feature,

            "key" => $cacheKey,

            "status" => $cacheStatus,

            "hit" => $cacheStatus === "HIT" ? 1 : 0,

            "miss" => $cacheStatus === "MISS" ? 1 : 0,

            "bypass" => $cacheStatus === "BYPASS" ? 1 : 0,

            "workflow_count" => $cacheHit
                ? count($mapped)
                : $workflowCount,

            "computation_ms" => $computationMs,

            "total_ms" => $totalMs,

            "saved_ms_estimate" => $cacheStatus === "HIT"
                ? $totalMs
                : 0,

        ]);

        return response()->json([
            "success" => true,
            "data" => $mapped,
        ]);

    } catch (\Throwable $th) {

        Log::error("WORKFLOW_INDEX_ERROR", [

            "message" => $th->getMessage(),

            "file" => $th->getFile(),

            "line" => $th->getLine(),

            "total_ms" => round(
                (microtime(true) - $startedAt) * 1000,
                2
            ),

            "cache_status" => $cacheStatus,

        ]);

        return response()->json(
            [
                "success" => false,
                "message" => "Erreur lors de la récupération des workflows",
                "error" => $th->getMessage(),
            ],
            500
        );
    }
}
    public function Stableindex(Request $request)
    {
        try {
            $token = $request->bearerToken();

            $workflows = Workflow:://whereActive(1)
                // ->
                with([
                    "steps.stepRoles",
                    "steps.attachmentTypes",
                    "transitions.conditions",
                    "transitions.fromStep",
                    "transitions.toStep",
                    "documentTypeWorkflow",
                ])
                ->get();

            $mapped = $workflows->map(function ($workflow) use ($token) {
                $attachmentTypesData = collect([]);

                $attachmentTypeIds = $workflow->steps
                    ->flatMap(
                        fn($step) => $step->attachmentTypes->pluck(
                            "attachment_type_id"
                        )
                    )
                    ->unique()
                    ->values()
                    ->all();

                if (sizeof($attachmentTypeIds) > 0) {
                    # code...

                    // throw new Exception($attachmentTypeIds, 1);

                    $response = Http::acceptJson()
                        ->withHeaders([
                            "Authorization" => "Bearer $token",
                        ])
                        ->get(
                            config("services.document_service.base_url") .
                                "/get-attachment-types",
                            [
                                "ids" => implode(",", $attachmentTypeIds),
                            ]
                        );

                    // throw new Exception($attachmentTypeIds, 1);
                    // throw new Exception($response->body(), 1);

                    $attachmentTypesData = collect(
                        $response->json()["data"]
                    )->keyBy("id");

                    // throw new Exception($attachmentTypesData, 1);
                }
                return [
                    "id" => $workflow->id,
                    "name" => $workflow->name,
                    "code" => $workflow->code,

                    "steps" => $workflow->steps->map(function ($step) use (
                        $attachmentTypesData
                    ) {
                        return [
                            "id" => (string) $step->id,
                            "stepName" => $step->name,
                            "position" => $step->position,
                            "stepStatus" => $step->workflow_status_label_id,
                            "assignationMode" => $step->assignment_mode,
                            "assignmentRule" => $step->assignment_rule,
                            "is_payment_step" => $step->is_payment_step
                                ? "1"
                                : "0",
                            "is_archived_step" => $step->is_archived_step
                                ? "1"
                                : "0",

                            "roleId" => $step->stepRoles->map(function ($role) {
                                return $role->role_id;
                                // [
                                //     'id' => $role->id,
                                //     'role_id' => $role->role_id
                                // ];
                            }),

                            //  'attachmentTypeCategoryRequiredIdo' => $step->attachmentTypes ? [
                            //      'id' => ($step->attachmentTypes->first()),
                            //     // 'attachment_type_id' => $step->attachmentTypes->first()->attachment_type_id,
                            // ] : null,

                            "attachmentTypeCategoryRequiredId" => $step->attachmentTypes->map(
                                function ($attachmentType) use (
                                    $attachmentTypesData
                                ) {
                                    // Récupère les infos du microservice
                                    $docType =
                                        $attachmentTypesData[
                                            $attachmentType->attachment_type_id
                                        ] ?? null;

                                    return [
                                        "id" =>
                                            $attachmentType->attachment_type_id,
                                        "name" => $docType["name"] ?? null,
                                        "slug" => $docType["slug"] ?? null,
                                        "category_id" =>
                                            $docType[
                                                "attachment_type_category_id"
                                            ] ?? null,
                                        "category" =>
                                            Str::lower(
                                                $docType[
                                                    "attachment_type_category"
                                                ]["name"] . "-attachment"
                                            ) ?? "",
                                    ];
                                }
                            ),
                        ];
                    }),

                    "transitions" => $workflow->transitions->map(function (
                        $transition
                    ) {
                        return [
                            "id" => (string) $transition->id,
                            "fromStep" => (string) $transition->from_step_id,
                            "toStep" => (string) $transition->to_step_id,
                            "name" => $transition->name,
                            "conditionType" => Str::upper($transition->type),

                            //             'blockingRuleGroups' => $transition->conditions
                            // ->where('condition_kind', 'BLOCKING')
                            // ->map(function ($condition) {
                            //     return [
                            //         'id' => $condition->id,
                            //         'type' => $condition->condition_type, // exists / comparison
                            //         'existsTarget' => $condition->required_type,
                            //         'value' => collect($condition->required_id)
                            //         ->map(fn($v) => (string) $v),
                            //         'operator' => $condition->operator,
                            //         'field' => $condition->field ?? null,
                            //     ];
                            // })->values(),

                            "blockingRuleGroups" => $transition->conditions
                                ->where("condition_kind", "BLOCKING")
                                ->map(function ($condition) {
                                    // fallback group_id null
                                    $condition->group_id =
                                        $condition->group_id ?? "default";
                                    return $condition;
                                })
                                ->groupBy("group_id")
                                ->map(function ($conditions, $groupId) {
                                    return [
                                        "id" => $groupId,
                                        "rules" => $conditions
                                            ->map(function ($condition) {
                                                return [
                                                    "id" => $condition->id,
                                                    "type" =>
                                                        $condition->condition_type,
                                                    "existsTarget" =>
                                                        $condition->required_type,
                                                    "value" => is_array(
                                                        $condition->required_id
                                                    )
                                                        ? collect(
                                                            $condition->required_id
                                                        )->map(
                                                            fn(
                                                                $v
                                                            ) => (string) $v
                                                        )
                                                        : $condition->value,
                                                    "operator" =>
                                                        $condition->operator,
                                                    "field" =>
                                                        $condition->field ??
                                                        null,
                                                ];
                                            })
                                            ->values(),
                                    ];
                                })
                                ->values(),

                            // 🔵 Path Rules
                            // 'pathRuleGroups' => $transition->conditions
                            //     ->where('condition_kind', 'PATH')
                            //     ->map(function ($condition) {
                            //         return [
                            //             'id' => $condition->id,
                            //             'type' => $condition->condition_type, // comparison
                            //             'field' => $condition->field,
                            //             'operator' => $condition->operator,
                            //             'value' => $condition->condition_type == "comparison" ? floatval($condition->value) : $condition->value ,
                            //             'nextStep' => $condition->next_step_id,
                            //         ];
                            //     })->values(),

                            "pathRuleGroups" => $transition->conditions
                                ->where("condition_kind", "PATH")
                                ->map(function ($condition) {
                                    $condition->group_id =
                                        $condition->group_id ?? "default";
                                    return $condition;
                                })
                                ->groupBy("group_id")
                                ->map(function ($conditions, $groupId) {
                                    return [
                                        "id" => $groupId,
                                        "rules" => $conditions
                                            ->map(function ($condition) {
                                                return [
                                                    "id" => $condition->id,
                                                    "type" =>
                                                        $condition->condition_type,
                                                    "field" =>
                                                        $condition->field,
                                                    "operator" =>
                                                        $condition->operator,
                                                    "value" =>
                                                        $condition->value,
                                                    // $condition->condition_type ===
                                                    // "comparison"
                                                    //     ? floatval(
                                                    //         $condition->value
                                                    //     )
                                                    //     : $condition->value,
                                                    "nextStep" =>
                                                        $condition->next_step_id,
                                                ];
                                            })
                                            ->values(),
                                    ];
                                })
                                ->values(),
                        ];
                    }),

                    "document_type" => $workflow->documentTypeWorkflow
                        ? [
                            "id" => $workflow->documentTypeWorkflow->id,
                            "document_type_id" =>
                                $workflow->documentTypeWorkflow
                                    ->document_type_id,
                        ]
                        : null,

                    "created_at" => $workflow->created_at
                        ? $workflow->created_at->format("Y-m-d H:i:s")
                        : "",
                ];
            });

            return response()->json([
                "success" => true,
                "data" => $mapped,
            ]);
        } catch (\Throwable $th) {
            return response()->json(
                [
                    "success" => false,
                    "message" => "Erreur lors de la récupération des workflows",
                    "error" => $th->getMessage(),
                ],
                500
            );
        }
    }

    public function getAvailabilityContext(
        DocumentWorkflowService $documentWorkflowService,
        $documentId
    ) {
        return $documentWorkflowService->availabilityContext($documentId);
    }

    public function status(
        WorkflowInstanceResolverService $resolver,
        $documentId
    ) {

   
    
        if (Str::isUuid($documentId)) {
            $documentKey = "document_uuid";
        } else {
            $documentKey = "document_id";
        }

        Log::info("[WORKFLOW:STATUS] Start", [
            $documentKey => $documentId,
        ]);

        $instance = WorkflowInstance::where($documentKey, $documentId)->first();

        $signatures = Signature::where($documentKey, $documentId)->get();

        if (!$instance) {
            Log::warning("[WORKFLOW:STATUS] Workflow instance not found", [
                $documentKey => $documentId,
            ]);

            return [
                "status" => null,
                "isReturnedForModification" => false,
                "cancelable" =>false,
                "step" => null,
                "transaction_types" => [],
            ];
        }

        Log::info("[WORKFLOW:STATUS] Instance found", [
            "instance_id" => $instance->id,
            "status" => $instance->status,
        ]);

        // throw new \Exception('iciiiiiiii', 1);

        $currentInstanceStep = $resolver->getCurrentStep($instance);

        if (!$currentInstanceStep) {
            Log::warning("[WORKFLOW:STATUS] No current step found", [
                "instance_id" => $instance->id,
            ]);

            return [
                "status" => $instance->status,
                "isReturnedForModification" => false,
                "cancelable" =>false,
                "step" => null,
                "transaction_types" => [],
            ];
        }

        $step = $currentInstanceStep->workflowStep;
        $permissions_required =
            $currentInstanceStep->workflowStep->workflowActionSteps
                ->pluck("permission_required")
                ->toArray() ?? [];

        $business_actions = [];

        if (in_array("add_justificatif", $permissions_required)) {
            $business_actions[] = "ADD_REGULARIZATION_ITEM";
        }

        Log::info("[WORKFLOW:STATUS] Current step resolved", [
            "instance_id" => $instance->id,
            "step_id" => $step->id ?? null,
            "step_name" => $step->name ?? null,
        ]);

        $transactionTypes = collect($step->workflowActionSteps)
            ->pluck("transaction_type_code")
            ->filter()
            ->unique()
            ->values()
            ->all();

        Log::info("[WORKFLOW:STATUS] Transaction types resolved", [
            "instance_id" => $instance->id,
            "transaction_types" => $transactionTypes,
        ]);

       $is_signable = !empty(
    array_intersect(
        ['sign', 'validate'],
        $permissions_required
    )
);

$completedAt = null;

if ($instance->status === 'COMPLETE') {
    $completedAt = $instance->instance_steps()
        ->whereNotNull('executed_at')
        ->orderByDesc('executed_at')
        ->value('executed_at');
}

// throw new Exception(json_encode('$completedAt'), 1);


        $response = [
            "status" => $instance->status,
            "is_active" => in_array($instance->status , ["PENDING", "IN_PROGRESS"]),
            "isReturnedForModification" => $this->workflowInstanceService->isReturnedForModification(
                $instance
            ),
            "cancelable"=>$this->workflowInstanceService->cancelable(
                $instance
            ),

            "completed_at" => $completedAt,

            "currentInstanceStep" => $currentInstanceStep,
            "is_signable" => $is_signable,
            "is_bypassable" => $currentInstanceStep->workflowStep->is_bypassable,
            "signatures" => $signatures,
            "step" => $step->name,
            "business_actions" => $business_actions,
            "permissions_required" => $permissions_required,
            "transaction_types" => $transactionTypes,
        ];

        Log::info("[WORKFLOW:STATUS] End", $response);

        return $response;
    }

    public function checkIfInjectDepartments(
        Request $request,
        string $documentTypeId
    ) {
        // On récupère l'ID du workflow actif lié via la table pivot
        $workflowIds = DocumentTypeWorkflow::where(
            "document_type_id",
            $documentTypeId
        )
            ->get()
            ->pluck("workflow_id");

        if ($workflowIds) {
            $workflow = Workflow::with([
                "steps",
                "steps.workflowActionSteps.workflowAction",
            ])
                ->whereIN("id", $workflowIds)
                ->where("active", true)
                ->first();

            $workflow = Workflow::with([
                "steps" => function ($query) {
                    $query
                        ->where("position", 1)
                        ->with("workflowActionSteps.workflowAction");
                },
            ])
                ->whereIn("id", $workflowIds)
                ->where("active", true)
                ->first();

            $secondStep =
                $workflow && $workflow->steps->count()
                    ? $workflow->steps->first()
                    : null;

            return response()->json([
                "success" => true,
                "step" => $secondStep,
            ]);
        } else {
            return response()->json([
                "success" => false,
                "message" => "Aucun workflow actif pour ce type de document",
            ]);
        }
    }

    // Récupérer les étapes d’un workflow donné
    public function steps($id): JsonResponse
    {
        try {
            $workflow = Workflow::with("steps")->findOrFail($id);

            return response()->json([
                "success" => true,
                "data" => $workflow->steps,
            ]);
        } catch (\Throwable $th) {
            throw $th;
        }
    }

    public function getConfigurableStatusLabels()
    {
        $labels = WorkflowStatusLabel::where("is_configurable", true)
            ->orderBy("label")
            ->get(["id", "label", "emoji", "color"]);

        return response()->json(
            [
                "success" => true,
                "data" => $labels,
            ],
            200
        );
    }

    /**
     * Récupère tous les status labels pour les workflows
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function getStatusLabels(Request $request)
    {
        try {
            $query = WorkflowStatusLabel::query();

            if ($request->input("status_types")) {
                $query->whereIn("status_type", $request->input("status_types"));
            }
            // Récupération des labels triés par label
            $labels = $query->orderBy("label")->get();

            // Formatage pour le frontend (optionnel)
            $formatted = $labels->map(function ($label) {
                return [
                    "id" => $label->id,
                    "label" => $label->label,
                    "emoji" => $label->emoji,
                    "color" => $label->color,
                ];
            });

            return response()->json(
                [
                    "success" => true,
                    "data" => $formatted,
                ],
                200
            );
        } catch (\Exception $e) {
            return response()->json(
                [
                    "success" => false,
                    "message" =>
                        "Erreur lors de la récupération des status labels",
                    "error" => $e->getMessage(),
                ],
                500
            );
        }
    }


    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    public function getByDocumentType($documentTypeId)
    {
        try {
            /*  return $documentTypeWorkflow = DocumentTypeWorkflow::where('document_type_id', $documentTypeId)
            ->with(['workflow'=>function ($query)  {
                $query->whereActive(true);
            },'workflow.steps'=>function ($query)  {
                   $query->orderBy("position" , "desc");
               }])
            ->get();*/

            $workflowIds = DocumentTypeWorkflow::where(
                "document_type_id",
                $documentTypeId
            )->pluck("workflow_id");

            if (count($workflowIds) == 0) {
                // Pas de workflow pour ce type de document → on renvoie id null
                return response()->json([
                    "workflow" => null,
                    "message" => "Aucun workflow associé à ce type de document",
                ]);
            }

            $workflow = Workflow::whereIn("id", $workflowIds)
                ->with("steps")
                ->with("transitions.conditions")
                ->where("active", true)
                ->first();

            return response()->json($workflow);
        } catch (\Throwable $th) {
            throw $th;
        }
    }

    public function getDocumentTypeData(int $documentTypeId)
    {
        $response = Http::timeout(10)
            ->withHeaders([
                "Accept" => "application/json",
                "Authorization" => "Bearer " . request()->bearerToken(),
            ])
            ->get(
                config("services.document_service.base_url") .
                    "/documentTypes/{$documentTypeId}"
            );

        if ($response->failed()) {
            return $response->body();
            return null;
        }

        return $response->json() ?? null;
    }

    public function store(StoreWorkflowRequest $request)
    {
        DB::beginTransaction();

        // return
        $request->validated();

        try {
            /*
        |--------------------------------------------------------------------------
        | 1. Désactiver les workflows existants du document type
        |--------------------------------------------------------------------------
        */

            $workflowIds = DocumentTypeWorkflow::where(
                "document_type_id",
                $request->document_type
            )->pluck("workflow_id");

            Workflow::whereIn("id", $workflowIds)
                ->where("active", true)
                ->update(["active" => false]);

            /*
        |--------------------------------------------------------------------------
        | 2. Créer nouveau workflow
        |--------------------------------------------------------------------------
        */

            $workflow = Workflow::create([
                "name" => $request->name,
                "active" => true,
            ]);

            DocumentTypeWorkflow::create([
                "workflow_id" => $workflow->id,
                "document_type_id" => $request->document_type,
            ]);

            /*
        |--------------------------------------------------------------------------
        | 🔥 IMPORTANT : récupération document type data (pour PATH rules)
        |--------------------------------------------------------------------------
        */

            $documentTypeData =
                $this->getDocumentTypeData($request->document_type)["data"] ??
                null;

            $child = isset($documentTypeData["relation_name"])
                ? explode(".", $documentTypeData["relation_name"])[0]
                : null;

            /*
        |--------------------------------------------------------------------------
        | 3. Charger ancien workflow pour reuse
        |--------------------------------------------------------------------------
        */

            $oldWorkflow = Workflow::whereIn("id", $workflowIds)
                ->where("active", false)
                ->latest()
                ->first();

            $oldSteps = collect();
            $oldStepMap = [];
            $keys = [];

            if ($oldWorkflow) {
                $oldSteps = WorkflowStep::where(
                    "workflow_id",
                    $oldWorkflow->id
                )->get();

                foreach ($oldSteps as $i => $step) {
                    $oldStepSignature = md5(
                        json_encode([
                            $step["name"],
                            $step["assignment_mode"],
                            $step["assignment_rule"] ?? null,
                            $step["is_payment_step"],
                            $step["is_archived_step"],
                        ])
                    );

                    if ($i == 0) {
                        //     return [
                        //     $step["name"],
                        //     $step["assignment_mode"],
                        //     $step["assignment_rule"] ?? null,
                        //     $step["is_payment_step"],
                        //     $step["is_archived_step"],
                        // ];
                    }

                    $keys[] = $oldStepSignature;
                    // $oldStepMap[$step->signature] = $step;
                    $oldStepMap[$oldStepSignature] = $step;
                }
            }

            // return $keys;

            /*
        |--------------------------------------------------------------------------
        | 4. Création steps + reuse actions
        |--------------------------------------------------------------------------
        */

            $stepIdMap = [];

            foreach ($request->steps as $index => $stepData) {
                $signature = md5(
                    json_encode([
                        $stepData["stepName"],
                        $stepData["assignationMode"],
                        $stepData["assignmentRule"] ?? null,
                        filter_var(
                            $stepData["is_payment_step"] ?? false,
                            FILTER_VALIDATE_BOOLEAN
                        ),
                        filter_var(
                            $stepData["is_archived_step"] ?? false,
                            FILTER_VALIDATE_BOOLEAN
                        ),
                    ])
                );

                //         if ($index == 0) {
                //             return [
                //             $stepData["stepName"],
                //             $stepData["assignationMode"],
                //             $stepData["assignmentRule"] ?? null,
                //             filter_var(
                //     $stepData["is_payment_step"] ?? false,
                //     FILTER_VALIDATE_BOOLEAN
                // ),
                //  filter_var(
                //     $stepData["is_archived_step"] ?? false,
                //     FILTER_VALIDATE_BOOLEAN
                // ),
                //         ];//
                //         }
                // return    $signature;

                $oldStep = $oldStepMap[$signature] ?? null;

                $step = WorkflowStep::create([
                    "workflow_id" => $workflow->id,
                    "name" => $stepData["stepName"],
                    "workflow_status_label_id" =>
                        $stepData["stepStatus"] ?? null,
                    "assignment_mode" => $stepData["assignationMode"],
                    "is_payment_step" => $stepData["is_payment_step"],
                    "is_archived_step" => $stepData["is_archived_step"],
                    // "assignment_rule" => $stepData["assignmentRule"] ?? null,
                    "assignment_rule" =>
                        $stepData["assignmentRule"] ??
                        $stepData["assignationMode"],
                    "position" => $stepData["stepPosition"],

                    // IMPORTANT
                    "signature" => $signature,
                ]);

                $stepIdMap[$stepData["id"]] = $step->id;

                /*
            |--------------------------------------------------------------------------
            | 4.1 Reuse actions si step identique
            |--------------------------------------------------------------------------
            */

                // if ($oldStep) {
                if (false) {
                    // return $oldStep;

                    $oldActionSteps = WorkflowActionStep::with([
                        "workflowActionStepEvents.workflowEventAudiences",
                    ])
                        ->where("workflow_step_id", $oldStep->id)
                        ->get();

                    foreach ($oldActionSteps as $oldActionStep) {
                        $newActionStep = WorkflowActionStep::create([
                            "workflow_action_id" =>
                                $oldActionStep->workflow_action_id,
                            "workflow_step_id" => $step->id,
                            "permission_required" =>
                                $oldActionStep->permission_required,
                            "transaction_type_code" =>
                                $oldActionStep->transaction_type_code,
                        ]);

                        foreach (
                            $oldActionStep->workflowActionStepEvents
                            as $oldEvent
                        ) {
                            if (!$newActionStep) {
                                //      throw new Exception(json_encode($newActionStep), 1);
                            }

                            $newEvent = WorkflowActionStepEvent::create([
                                "workflow_action_step_id" => $newActionStep->id,
                                "code" => $oldEvent->code,
                                "delivery_mode" => $oldEvent->delivery_mode,
                                "handler_class" => $oldEvent->handler_class,
                                "config" => $oldEvent->config,
                                "is_active" => $oldEvent->is_active,
                                "execution_order" => $oldEvent->execution_order,
                            ]);

                            foreach (
                                $oldEvent->workflowEventAudiences
                                as $oldAudience
                            ) {
                                WorkflowEventAudience::create([
                                    "workflow_action_step_event_id" =>
                                        $newEvent->id,
                                    "target_type" => $oldAudience->target_type,
                                    "target_value" =>
                                        $oldAudience->target_value,
                                    "channel" => $oldAudience->channel,
                                    "recipient_type" =>
                                        $oldAudience->recipient_type,
                                    "notification_template_id" =>
                                        $oldAudience->notification_template_id,
                                    "active" => $oldAudience->active,
                                    "metadata" => $oldAudience->metadata,
                                ]);
                            }
                        }
                    }
                }

                /*
            |--------------------------------------------------------------------------
            | 4.2 Roles
            |--------------------------------------------------------------------------
            */

                if (
                    !empty($stepData["roleId"]) &&
                    is_array($stepData["roleId"])
                ) {
                    foreach ($stepData["roleId"] as $roleId) {
                        WorkflowStepRole::create([
                            "workflow_step_id" => $step->id,
                            "role_id" => $roleId,
                        ]);
                    }
                }

                /*
            |--------------------------------------------------------------------------
            | 4.3 Attachments
            |--------------------------------------------------------------------------
            */

                if (!empty($stepData["attachmentTypeRequired"])) {
                    foreach (
                        $stepData["attachmentTypeRequired"]
                        as $attachmentTypeId
                    ) {
                        WorkflowStepAttachmentType::create([
                            "workflow_step_id" => $step->id,
                            "attachment_type_id" => $attachmentTypeId,
                        ]);
                    }
                }
            }

            /*
        |--------------------------------------------------------------------------
        | 5. TRANSITIONS (inchangé)
        |--------------------------------------------------------------------------
        */

            foreach ($request->transitions as $transitionData) {
                $fromStep = WorkflowStep::find(
                    $stepIdMap[$transitionData["fromStep"]] ?? null
                );

                $toStep = WorkflowStep::find(
                    $stepIdMap[$transitionData["toStep"]] ?? null
                );

                if (!$fromStep || !$toStep) {
                    continue;
                }

                $workflowTransition = WorkflowTransition::create([
                    "workflow_id" => $workflow->id,
                    "from_step_id" => $fromStep->id,
                    "to_step_id" => $toStep->id,
                    "name" =>
                        Str::slug($fromStep->name, "_") .
                        "_to_" .
                        Str::slug($toStep->name, "_"),
                    "type" => strtolower($transitionData["conditionType"]),
                    "rules" => $transitionData["conditionExpression"] ?? null,
                ]);

                /*
            |--------------------------------------------------------------------------
            | BLOCKING RULES
            |--------------------------------------------------------------------------
            */

                if (!empty($transitionData["blockingRuleGroups"])) {
                    foreach ($transitionData["blockingRuleGroups"] as $group) {
                        $groupId = $group["id"] ?? Str::uuid()->toString();

                        foreach ($group["rules"] as $rule) {
                            WorkflowCondition::create([
                                "workflow_step_id" => $fromStep->id,
                                "workflow_transition_id" =>
                                    $workflowTransition->id,
                                "group_id" => $groupId,
                                "condition_kind" => "BLOCKING",
                                "condition_type" => $rule["type"] ?? null,
                                "required_type" =>
                                    $rule["existsTarget"] ?? null,
                                "required_id" => $rule["value"] ?? null,
                                "field" =>
                                    $rule["type"] === "exists"
                                        ? "secondary_attachments.[].attachment_type_id"
                                        : $rule["field"] ?? null,
                                "operator" => $rule["operator"] ?? null,
                                "value" => $rule["value"] ?? null,
                            ]);
                        }
                    }
                } else {
                    // Aucun blocking rule configuré
                    // Exemple : supprimer les anciennes règles si modification d'un workflow

                    WorkflowCondition::where("workflow_step_id", $fromStep->id)
                        ->where(
                            "workflow_transition_id",
                            $workflowTransition->id
                        )
                        ->where("condition_kind", "BLOCKING")
                        ->delete();
                }

                /*
            |--------------------------------------------------------------------------
            | PATH RULES
            |--------------------------------------------------------------------------
            */

                if (!empty($transitionData["pathRuleGroups"])) {
                    foreach ($transitionData["pathRuleGroups"] as $group) {
                        $groupId = $group["id"] ?? Str::uuid()->toString();

                        foreach ($group["rules"] as $rule) {
                            WorkflowCondition::create([
                                "workflow_step_id" => $fromStep->id,
                                "workflow_transition_id" =>
                                    $workflowTransition->id,
                                "group_id" => $groupId,
                                "condition_kind" => "PATH",
                                "condition_type" => $rule["type"] ?? null,
                                "field" => $rule["field"] ?? null, // isset($rule["field"]) ? $child . "." . $rule["field"] : null,
                                "operator" => $rule["operator"] ?? null,
                                "value" => $rule["value"] ?? null,
                                "next_step_id" => $toStep->id,
                            ]);
                        }
                    }
                }
            }

            DB::commit();

            $this->workflowConfigurationCacheService
    ->invalidateIndex();

            return response()->json(
                [
                    "success" => true,
                    // "success" => false,
                    "data" => [
                        "workflow" => $workflow->load(
                            "steps.workflowActionSteps.workflowActionStepEvents.workflowEventAudiences",
                            "steps.workflowActionSteps.workflowAction",
                            "transitions.conditions"
                        ),
                    ],
                ],
                201
            );
        } catch (\Throwable $th) {
            DB::rollBack();
            throw $th;
        }
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\Workflow  $workflow
     * @return \Illuminate\Http\Response
     */
    public function show(Workflow $workflow)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  \App\Models\Workflow  $workflow
     * @return \Illuminate\Http\Response
     */
    public function edit(Workflow $workflow)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \App\Http\Requests\UpdateWorkflowRequest  $request
     * @param  \App\Models\Workflow  $workflow
     * @return \Illuminate\Http\Response
     */
    public function update(UpdateWorkflowRequest $request, Workflow $workflow)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Workflow  $workflow
     * @return \Illuminate\Http\Response
     */
    public function destroy(Workflow $workflow)
    {
        //
    }

  

public function destroyByDocument($documentId)
{
    DB::beginTransaction();

    try {

        $workflows = WorkflowInstance::where(
            'document_uuid',
            $documentId
        )->get();

        foreach ($workflows as $workflow) {

            // Propagation vers Transaction Service
            $response = Http::timeout(15)
                ->delete(
                    config('services.user_service.base_url') .
                    "/transactions/by-workflow/{$documentId}"
                );

            if ($response->failed()) {
                throw new \Exception(
                    "Impossible de supprimer les transactions du workflow {$documentId}."
                );
            }

            // Suppression du workflow
            $workflow->delete();
        }

        $this->workflowConfigurationCacheService
    ->invalidateIndex();

        DB::commit();

        return response()->json([
            'success' => true,
            'message' => 'Workflow supprimé avec succès.',
            'document_id' => $documentId,
        ]);

    } catch (\Throwable $e) {

        DB::rollBack();

        report($e);

        return response()->json([
            'success' => false,
            'message' => $e->getMessage(),
        ], 500);
    }
}
}
