<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Activation globale
    |--------------------------------------------------------------------------
    */

    'enabled' => env('APP_CACHE_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Identification du microservice
    |--------------------------------------------------------------------------
    */

    'service' => env('APP_CACHE_SERVICE', 'workflow'),

    /*
    |--------------------------------------------------------------------------
    | Connexion Redis
    |--------------------------------------------------------------------------
    */

    'redis_connection' => env(
        'APP_CACHE_REDIS_CONNECTION',
        'cache'
    ),

    /*
    |--------------------------------------------------------------------------
    | Verrous distribués
    |--------------------------------------------------------------------------
    */

    'lock' => [

        'enabled' => env('APP_CACHE_LOCK_ENABLED', true),

        'lease_seconds' => (int) env(
            'APP_CACHE_LOCK_LEASE',
            30
        ),

        'wait_seconds' => (int) env(
            'APP_CACHE_LOCK_WAIT',
            10
        ),

    ],

    /*
    |--------------------------------------------------------------------------
    | Métriques
    |--------------------------------------------------------------------------
    */

    'metrics' => [

        'enabled' => env('APP_CACHE_METRICS_ENABLED', true),

        'log' => env('APP_CACHE_METRICS_LOG', true),

        'ttl' => (int) env(
            'APP_CACHE_METRICS_TTL',
            2592000
        ),

    ],

    /*
    |--------------------------------------------------------------------------
    | Fonctionnalités activées
    |--------------------------------------------------------------------------
    */

    'features' => [

        'workflow_permissions' => env(
            'CACHE_WORKFLOW_PERMISSIONS',
            false
        ),

        'workflow_configurations' => env(
            'CACHE_WORKFLOW_CONFIGURATIONS',
            false
        ),

        'workflow_availability' => env(
    'CACHE_WORKFLOW_AVAILABILITY',
    false
),

    ],

    /*
    |--------------------------------------------------------------------------
    | Durées de conservation
    |--------------------------------------------------------------------------
    */

    'ttl' => [

        'workflow_permissions' => (int) env(
            'CACHE_WORKFLOW_PERMISSIONS_TTL',
            1800
        ),

        'workflow_configurations' => (int) env(
            'CACHE_WORKFLOW_CONFIGURATIONS_TTL',
            1800
        ),

        'workflow_availability' => (int) env(
    'CACHE_WORKFLOW_AVAILABILITY_TTL',
    600
),

    ],

];