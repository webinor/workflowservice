<?php

namespace App\Services\Cache;

use Illuminate\Support\Facades\Cache;

class ApplicationCacheService
{
    protected $keyFactory;

    public function __construct(CacheKeyFactory $keyFactory)
    {
        $this->keyFactory = $keyFactory;
    }

    /**
     * Indique si le cache est activé pour une fonctionnalité.
     */
    public function enabled(string $feature): bool
    {
        if (!config('application_cache.enabled', true)) {
            return false;
        }

        return (bool) config(
            "application_cache.features.{$feature}",
            false
        );
    }

    /**
     * Récupère une valeur en cache ou exécute le callback.
     *
     * Le TTL est exprimé en secondes.
     */
    public function remember(
        string $feature,
        string $key,
        callable $callback,
        ?int $ttl = null
    ) {
        if (!$this->enabled($feature)) {
            return $callback();
        }

        $ttl = $ttl !== null
            ? $ttl
            : (int) config("application_cache.ttl.{$feature}", 300);

        if ($ttl <= 0) {
            return $callback();
        }

        $cacheKey = $this->keyFactory->make($feature, $key);

        return Cache::remember(
            $cacheKey,
            now()->addSeconds($ttl),
            $callback
        );
    }

    /**
     * Enregistre explicitement une valeur dans le cache.
     */
    public function put(
        string $feature,
        string $key,
        $value,
        ?int $ttl = null
    ): bool {
        if (!$this->enabled($feature)) {
            return false;
        }

        $ttl = $ttl !== null
            ? $ttl
            : (int) config("application_cache.ttl.{$feature}", 300);

        if ($ttl <= 0) {
            return false;
        }

        $cacheKey = $this->keyFactory->make($feature, $key);

        return Cache::put(
            $cacheKey,
            $value,
            now()->addSeconds($ttl)
        );
    }

    /**
     * Vérifie l'existence d'une valeur.
     */
    public function has(string $feature, string $key): bool
    {
        if (!$this->enabled($feature)) {
            return false;
        }

        $cacheKey = $this->keyFactory->make($feature, $key);

        return Cache::has($cacheKey);
    }

    /**
     * Invalide une clé précise.
     *
     * L'invalidation fonctionne même si le cache est désactivé.
     */
    public function forget(string $feature, string $key): bool
    {
        $cacheKey = $this->keyFactory->make($feature, $key);

        return Cache::forget($cacheKey);
    }

    /**
     * Invalide plusieurs clés d'une même fonctionnalité.
     */
    public function forgetMany(string $feature, array $keys): void
    {
        foreach ($keys as $key) {
            $this->forget($feature, (string) $key);
        }
    }
}
