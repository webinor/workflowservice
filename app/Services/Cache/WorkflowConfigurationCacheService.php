<?php

namespace App\Services\Cache;

class WorkflowConfigurationCacheService
{
    protected $cache;

    public function __construct(ApplicationCacheService $cache)
    {
        $this->cache = $cache;
    }

    public function invalidateIndex(): void
    {
        $this->cache->forget(
            'workflow_configurations',
            'index:v1'
        );
    }
}