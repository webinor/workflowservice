<?php

namespace App\Observers;

use App\Models\WorkflowInstance;
use App\Services\WorkflowCache\WorkflowAvailabilityCacheService;

class WorkflowInstanceObserver
{
    protected WorkflowAvailabilityCacheService $cacheService;

    public function __construct(
        WorkflowAvailabilityCacheService $cacheService
    ) {
        $this->cacheService = $cacheService;
    }

    /**
     * Instance créée.
     */
    public function created(WorkflowInstance $instance): void
    {
        $this->cacheService->forgetDocument(
            $instance->document_id
                ? (int) $instance->document_id
                : null
        );
    }

    /**
     * Instance modifiée.
     */
    public function updated(WorkflowInstance $instance): void
    {
        $this->cacheService->forgetDocuments([
            $instance->getOriginal('document_id')
                ? (int) $instance->getOriginal('document_id')
                : null,

            $instance->document_id
                ? (int) $instance->document_id
                : null,
        ]);
    }

    /**
     * Instance supprimée.
     */
    public function deleted(WorkflowInstance $instance): void
    {
        $this->cacheService->forgetDocument(
            $instance->document_id
                ? (int) $instance->document_id
                : null
        );
    }
}