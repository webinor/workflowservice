<?php

namespace App\Services\Cache;

use InvalidArgumentException;

class CacheKeyFactory
{
    /**
     * Construit une clé de cache propre au microservice
     * et à la fonctionnalité.
     */
    public function make(string $feature, string $key): string
    {
        $service = config('application_cache.service', 'workflow');

        $feature = $this->normalize($feature);
        $key = $this->normalize($key);
        $service = $this->normalize($service);

        if ($feature === '' || $key === '' || $service === '') {
            throw new InvalidArgumentException(
                'Les composants de la clé de cache sont obligatoires.'
            );
        }

        return implode(':', [
            $service,
            $feature,
            $key,
        ]);
    }

    /**
     * Normalise un composant de clé.
     */
    private function normalize(string $value): string
{
    $value = trim($value);

    $value = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $value);

    return strtolower($value);
}
}
