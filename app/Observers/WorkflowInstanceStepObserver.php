<?php

namespace App\Observers;

use App\Models\WorkflowInstance;
use App\Models\WorkflowInstanceStep;
use App\Services\WorkflowCache\WorkflowAvailabilityCacheService;

class WorkflowInstanceStepObserver
{
    protected WorkflowAvailabilityCacheService $cacheService;

    public function __construct(
        WorkflowAvailabilityCacheService $cacheService
    ) {
        $this->cacheService = $cacheService;
    }

    /**
     * Récupère le document associé à une instance.
     */
    protected function getDocumentId(?int $workflowInstanceId): ?int
    {
        if (!$workflowInstanceId) {
            return null;
        }

        $documentId = WorkflowInstance::whereKey($workflowInstanceId)
            ->value('document_id');

        return $documentId ? (int) $documentId : null;
    }

    /**
     * Étape créée.
     */
    public function created(WorkflowInstanceStep $step): void
    {
        $this->cacheService->forgetDocument(
            $this->getDocumentId(
                (int) $step->workflow_instance_id
            )
        );
    }

    /**
     * Étape modifiée.
     */
    public function updated(WorkflowInstanceStep $step): void
    {
        $oldInstanceId = $step->getOriginal('workflow_instance_id');
        $newInstanceId = $step->workflow_instance_id;

        $this->cacheService->forgetDocuments([
            $this->getDocumentId(
                $oldInstanceId ? (int) $oldInstanceId : null
            ),
            $this->getDocumentId(
                $newInstanceId ? (int) $newInstanceId : null
            ),
        ]);
    }

    /**
     * Étape supprimée.
     */
    public function deleted(WorkflowInstanceStep $step): void
    {
        $this->cacheService->forgetDocument(
            $this->getDocumentId(
                (int) $step->workflow_instance_id
            )
        );
    }
}