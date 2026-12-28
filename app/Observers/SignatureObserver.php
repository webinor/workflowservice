<?php

namespace App\Observers;

use App\Models\Signature;
use App\Services\WorkflowCache\WorkflowAvailabilityCacheService;

class SignatureObserver
{
    protected WorkflowAvailabilityCacheService $cacheService;

    /**
     * Identifiant du document avant modification ou suppression.
     */
    protected ?int $previousDocumentId = null;

    public function __construct(
        WorkflowAvailabilityCacheService $cacheService
    ) {
        $this->cacheService = $cacheService;
    }

    /**
     * Signature créée.
     */
    public function created(Signature $signature): void
    {
        $this->cacheService->forgetDocument(
            (int) $signature->document_id
        );
    }

    /**
     * Capture l'ancien document avant modification.
     */
    public function updating(Signature $signature): void
    {
        $this->previousDocumentId = $signature->getOriginal('document_id')
            ? (int) $signature->getOriginal('document_id')
            : null;
    }

    /**
     * Signature modifiée.
     */
    public function updated(Signature $signature): void
    {
        $this->cacheService->forgetDocuments([
            $this->previousDocumentId,
            $signature->document_id
                ? (int) $signature->document_id
                : null,
        ]);

        $this->previousDocumentId = null;
    }

    /**
     * Capture le document avant suppression.
     */
    public function deleting(Signature $signature): void
    {
        $this->previousDocumentId = $signature->document_id
            ? (int) $signature->document_id
            : null;
    }

    /**
     * Signature supprimée.
     */
    public function deleted(Signature $signature): void
    {
        $this->cacheService->forgetDocument(
            $this->previousDocumentId
        );

        $this->previousDocumentId = null;
    }
}