<?php

namespace App\Providers;

use App\Models\Signature;
use App\Models\WorkflowInstance;
use App\Models\WorkflowInstanceStep;
use App\Observers\SignatureObserver;
use App\Observers\WorkflowInstanceObserver;
use App\Observers\WorkflowInstanceStepObserver;
use Doctrine\DBAL\Types\Type;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register()
    {
        //
    }

    public function boot()
    {
        if (!Type::hasType('enum')) {
            Type::addType('enum', \Doctrine\DBAL\Types\StringType::class);
        }

        Schema::defaultStringLength(191);

        // Workflow availability cache observers
        Signature::observe(SignatureObserver::class);

        WorkflowInstance::observe(WorkflowInstanceObserver::class);

        WorkflowInstanceStep::observe(WorkflowInstanceStepObserver::class);
    }
}