<?php

namespace App\Services\WorkflowCache;

use CasConnect\ApplicationCache\Contracts\ApplicationCacheInterface;
use Illuminate\Support\Facades\DB;

class WorkflowAvailabilityCacheService
{
    private const FEATURE = 'workflow_availability';

    private const KEY_PREFIX = 'document:';

    protected ApplicationCacheInterface $cache;

    public function __construct(ApplicationCacheInterface $cache)
    {
        $this->cache = $cache;
    }

    public function forgetDocument(?int $documentId): void
    {
        if (!$documentId || !$this->cache->enabled(self::FEATURE)) {
            return;
        }

        $callback = function () use ($documentId) {
            $this->cache->forget(
                self::FEATURE,
                self::KEY_PREFIX . $documentId
            );
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($callback);
            return;
        }

        $callback();
    }

    public function forgetDocuments(array $documentIds): void
    {
        foreach (array_unique(array_filter($documentIds)) as $documentId) {
            $this->forgetDocument((int) $documentId);
        }
    }
}