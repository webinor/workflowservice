<?php

namespace App\Services\DocumentWorkflow;

use App\Models\Signature;
use App\Models\WorkflowInstance;
use App\Models\WorkflowInstanceStep;
use App\Services\DocumentEnricherRegistry;
use App\Services\ResponsibilityService;
use App\Services\Workflow\WorkflowInstanceResolverService;
use App\Services\WorkflowInstanceService;
use CasConnect\ApplicationCache\Contracts\ApplicationCacheInterface;

class DocumentWorkflowEnrichmentService
{
    private const AVAILABILITY_FEATURE = 'workflow_availability';

    protected DocumentEnricherRegistry $registry;
    protected WorkflowInstanceService $workflowInstanceService;
    protected ResponsibilityService $responsibilityService;
    protected WorkflowInstanceResolverService $resolver;
    protected ApplicationCacheInterface $cache;

    public function __construct(
        DocumentEnricherRegistry $registry,
        WorkflowInstanceService $workflowInstanceService,
        ResponsibilityService $responsibilityService,
        WorkflowInstanceResolverService $resolver,
        ApplicationCacheInterface $cache
    ) {
        $this->registry = $registry;
        $this->workflowInstanceService = $workflowInstanceService;
        $this->responsibilityService = $responsibilityService;
        $this->resolver = $resolver;
        $this->cache = $cache;
    }

    /**
     * Enrichit un document avec son contexte métier et ses disponibilités.
     */
    public function enrichDocument(
        array $doc,
        WorkflowInstance $instance,
        $currentUserId,
        ?array $context
    ): array {
        if (!isset($doc["document_type_slug"])) {
            // Comportement existant conservé.
        }

        $resolver = $this->registry->resolve(
            $doc["document_type"]["slug"]
        );

        $resolved = $resolver->enrich($doc, $context);

        $user = request()->get('user');

        $responsibilities =
            $user['employeeContext']['responsibilities'] ?? [];

        $isSuperAdmin = $this->responsibilityService->hasAnyCode(
            $responsibilities,
            [
                'SUPER_ADMIN',
                'DOCUMENT_ADMIN',
            ]
        );

        $cancelable = $this->workflowInstanceService->cancelable(
            $instance
        );

        $resolved["availability"]["can_cancel"] =
            $isSuperAdmin ||
            (
                $cancelable &&
                $currentUserId == $doc["created_by"]
            );

        $workflowClosedAt =
            $this->workflowInstanceService->getWorkflowClosedAt(
                $instance
            );

        $resolved["availability"]['can_delete'] = $isSuperAdmin;
        $resolved["availability"]['workflow_closed_at'] =
            $workflowClosedAt;

        return $resolved;
    }

    /**
     * Récupère les contextes de disponibilité.
     *
     * Les contextes sont mis en cache individuellement par document.
     * Les documents absents du cache sont calculés en batch.
     */
    public function availabilityContexts(array $documentIds): array
    {
        $documentIds = array_values(array_unique($documentIds));

        if (empty($documentIds)) {
            return [];
        }

        if (!$this->cache->enabled(self::AVAILABILITY_FEATURE)) {
            return $this->buildAvailabilityContexts($documentIds);
        }

        /*
        * Les résultats calculés sont conservés temporairement
        * pour éviter plusieurs exécutions du batch SQL.
        */
        $computedContexts = null;

        $contexts = [];

        foreach ($documentIds as $documentId) {
            $cacheKey = $this->availabilityCacheKey($documentId);

            $contexts[(string) $documentId] = $this->cache->remember(
                self::AVAILABILITY_FEATURE,
                $cacheKey,
                function () use (
                    &$computedContexts,
                    $documentIds,
                    $documentId
                ) {
                    if ($computedContexts === null) {
                        $computedContexts = collect(
                            $this->buildAvailabilityContexts($documentIds)
                        )->keyBy(function ($context) {
                            return (string) $context['document_id'];
                        })->all();
                    }

                    return $computedContexts[(string) $documentId] ?? null;
                }
            );
        }

        return collect($documentIds)
            ->map(function ($documentId) use ($contexts) {
                return $contexts[(string) $documentId];
            })
            ->values()
            ->toArray();
    }

    /**
     * Construit les contextes de disponibilité en batch.
     *
     * Cette méthode conserve les requêtes et la logique existantes.
     */
    protected function buildAvailabilityContexts(
        array $documentIds
    ): array {
        // 1. Récupérer tous les workflows en une fois.
        $workflows = WorkflowInstance::query()
            ->whereIn("document_id", $documentIds)
            ->get()
            ->keyBy("document_id");

        // 2. Signatures en batch.
        $signatures = Signature::query()
            ->whereIn("document_id", $documentIds)
            ->with("signatureType")
            ->get()
            ->groupBy("document_id");

        // 3. Steps en batch avec actions + permissions.
        $workflowIds = $workflows->pluck("id")->toArray();

        $steps = WorkflowInstanceStep::query()
            ->whereIn("workflow_instance_id", $workflowIds)
            ->where("status", "COMPLETE")
            ->with([
                "workflowStep.workflowActionSteps.workflowAction"
            ])
            ->get()
            ->groupBy("workflow_instance_id");

        // 4. Construire la réponse.
        return collect($documentIds)
            ->map(function ($documentId) use (
                $workflows,
                $signatures,
                $steps
            ) {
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
                    "workflowClosedAt" =>
                        $this->workflowInstanceService
                            ->getWorkflowClosedAt($workflow),
                ];
            })
            ->values()
            ->toArray();
    }

    /**
     * Construit la clé de cache d'un document.
     */
    protected function availabilityCacheKey($documentId): string
    {
        return "document:{$documentId}";
    }

    /**
     * Récupère le contexte de disponibilité d'un document.
     */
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
            ->with([
                "workflowStep.workflowActionSteps.workflowAction"
            ])
            ->get();

        $docSteps = $this->formatCompletedSteps(
            $completedSteps ?? collect()
        );

        return response()->json([
            "workflow_status" => $workflow->status,
            "signatures" => $signatures,
            "completed_steps" => $docSteps,
        ]);
    }

    /**
     * Ajoute les informations de workflow aux documents.
     */
    public function enrichDocuments(
        array $documents,
        $workflowInstances,
        $actionableSteps
    ): array {
        return collect($documents)
            ->map(function ($doc) use (
                $workflowInstances,
                $actionableSteps
            ) {
                $instance = $workflowInstances[$doc["id"]] ?? null;

                $doc["workflow_status"] = null;
                $doc["can_validate"] = false;

                $statusLabelResolved =
                    $this->resolver->resolveWorkflowStatusLabel($instance)
                    ?? "N/D";

                if ($instance) {
                    $doc["workflow_status"] = $statusLabelResolved;
                    $doc["can_validate"] = isset(
                        $actionableSteps[$instance->id]
                    );
                }

                return $doc;
            })
            ->values()
            ->toArray();
    }

    /**
     * Formate les étapes terminées.
     */
    protected function formatCompletedSteps($steps)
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
                                "message" =>
                                    $actionStep->action_step_message,
                                "transaction_type_code" =>
                                    $actionStep->transaction_type_code,
                                "requirements" =>
                                    $actionStep->requirements,
                                "visibility_requirements" =>
                                    $actionStep->visibility_requirements,
                            ];
                        })
                        ->values(),
                ];
            })
            ->values();
    }
}
