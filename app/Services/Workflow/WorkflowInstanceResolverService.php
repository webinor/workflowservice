<?php

namespace App\Services\Workflow;

use App\Models\WorkflowActionStep;
use App\Models\WorkflowInstance;
use App\Models\WorkflowInstanceStep;
use App\Models\WorkflowStatusLabel;
use App\Services\WorkflowInstanceService;
use Illuminate\Support\Facades\Http;

class WorkflowInstanceResolverService
{

//  protected WorkflowInstanceService $workflowInstanceService;

//     public function __construct(
//         WorkflowInstanceService $workflowInstanceService
//     ) {
//         $this->workflowInstanceService = $workflowInstanceService;
//     }


public function getCurrentStep(
    WorkflowInstance $instance
): ?WorkflowInstanceStep {

    $assignmentColumns = [
        'id',
        'instance_step_id',
        'role_id',
        'assigned_user_id',
        'source_type',
        'source_value',
    ];

    $query = $instance->instance_steps()
        ->with([
            'workflowInstance',
            'workflowStep.workflowActionSteps',
            'workflowStatusLabel',
            'assignments' => function ($query) use ($assignmentColumns) {
                $query->select($assignmentColumns);
            },
        ]);

    if ($instance->status === 'COMPLETE') {
        // return null;
        return $query
            ->where('status', 'COMPLETE')
            ->orderByDesc('executed_at')
        //      ->whereHas('workflowStep', function ($q) {
        //     $q->where('is_archived_step', true);
        // })
            ->first();
    }

    return $query
        ->where('status', 'PENDING')
        ->orderBy('position')
        ->first();
}


  public function OldgetCurrentStep2(
    WorkflowInstance $instance
): ?WorkflowInstanceStep {

    // Colonnes significatives des affectations de l'étape.
    $assignmentColumns = [
        'id',
        'instance_step_id',
        'role_id',
        'assigned_user_id',
        'source_type',
        'source_value',
    ];

    if ($instance->status === 'COMPLETE') {
        return $instance
            ->instance_steps()
            ->with([
                'workflowStep.workflowActionSteps',
                'workflowStatusLabel',
                'assignments' => function ($query) use ($assignmentColumns) {
                    $query->select($assignmentColumns);
                },
            ])
            ->orderByDesc('position')
            ->first();
    }

    return $instance
        ->instance_steps()
        ->with([
            'workflowInstance',
            'workflowStep.workflowActionSteps',
            'workflowStatusLabel',
            'assignments' => function ($query) use ($assignmentColumns) {
                $query->select($assignmentColumns);
            },
        ])
        ->where('status', 'PENDING')
        ->orderBy('position', 'asc')
        ->first();
}

    public function OldgetCurrentStep(
    WorkflowInstance $instance
): ?WorkflowInstanceStep
{

    /*
    |--------------------------------------------------------------------------
    | Etape active
    |--------------------------------------------------------------------------
    */
    $pendingStep = $instance
        ->instance_steps()
        ->with([
            'workflowStep.workflowActionSteps',
            'workflowStatusLabel'
        ])
        ->where("status", "PENDING")
        ->orderBy("position", "asc")
        ->first();


    if ($pendingStep) {
        return $pendingStep;
    }


    /*
    |--------------------------------------------------------------------------
    | Sinon dernière étape connue
    |--------------------------------------------------------------------------
    |
    | Cas :
    | - COMPLETE
    | - CANCELLED
    | - REJECTED
    | - RETURNED
    |
    */
    return $instance
        ->instance_steps()
        ->with([
            'workflowStep.workflowActionSteps',
            'workflowStatusLabel'
        ])
        ->orderByDesc("position")
        ->first();
}

    public function resolveWorkflowStatusLabel(
        WorkflowInstance $instance
    ): ?WorkflowStatusLabel {

        $currentInstanceStep = $this->getCurrentStep($instance);

        //   throw new \Exception(json_encode($currentInstanceStep), 1);

        if (!$currentInstanceStep) {

        //   throw new \Exception(json_encode($currentInstanceStep), 1);


    return WorkflowStatusLabel::where(
        'code',
        $instance->status
    )->first();

}

        $step = $currentInstanceStep->workflowStep;


        
        // étape paiement
        if ($step->is_payment_step) { //cette fonction permet de savoir le status de paiement 

            $response = Http::withToken(request()->bearerToken())
                ->get(
                    config('services.document_service.base_url')
                    . "/"
                    . $instance->document_id
                    . "/payment-status"
                );

            $paymentStatus = $response->json()['status'];

            // return WorkflowStatusLabel::where(
            //     'code',
            //     $paymentStatus
            // )->first();
        }



              
        // label configuré sur la instance step
        if ($currentInstanceStep->workflowStatusLabel) {
            return $currentInstanceStep->workflowStatusLabel;
        }

        //   throw new \Exception(json_encode($step), 1);


        // label configuré sur la step
        if ($step->workflowStatusLabel) {
            return $step->workflowStatusLabel;
        }
        else{

        //   throw new \Exception(json_encode($step), 1);

        }

        return null;
    }

    public function OldresolveReturnTarget(
    WorkflowInstance $instance,
    WorkflowInstanceStep $currentStep,
    WorkflowActionStep $actionStep
): ?WorkflowInstanceStep
{
    switch ($actionStep->return_target_type) {

        case 'SUBMITTER':
            return $this->resolveSubmitterStep($instance);

        case 'PREVIOUS_STEP':
            // return $this->resolvePreviousStep($instance, $currentStep);

        case 'SPECIFIC_STEP':
            // return $this->resolveSpecificStep(
            //     $instance,
            //     $actionStep->return_step_id
            // );

        case 'LAST_VALIDATOR':
            // return $this->resolveLastValidatorStep($instance);

        default:
            
            return $this->resolveSubmitterStep($instance);
            
            throw new \RuntimeException(
                "Unsupported return target : {$actionStep->return_target_type}"
            );
    }
}

/**
 * Détermine l'étape cible d'un retour pour modification.
 *
 * Règles :
 * - Avant le début de la régularisation : retour à la soumission.
 * - Pendant la régularisation : retour à une étape COMPLETE autorisée,
 *   sélectionnée par l'utilisateur.
 *
 * @param WorkflowInstance $instance
 * @param WorkflowInstanceStep $currentStep
 * @param WorkflowInstanceService $workflowInstanceService
 * @param int|null $returnTo
 *
 * @return WorkflowInstanceStep|null
 */
public function resolveReturnTarget(
    WorkflowInstance $instance,
    WorkflowInstanceStep $currentStep,
    WorkflowInstanceService $workflowInstanceService,
    ?int $returnTo = null
): ?WorkflowInstanceStep {

    /*
    |--------------------------------------------------------------------------
    | 1. Récupérer les étapes de l'instance dans leur ordre d'exécution
    |--------------------------------------------------------------------------
    */

    $steps = $instance
        ->instance_steps()
        ->with('workflowStep')
        ->orderBy('position', 'asc')
        ->get();

    /*
    |--------------------------------------------------------------------------
    | 2. Trouver le début de la régularisation
    |--------------------------------------------------------------------------
    */

    $regularizationStartStep = $steps->first(function ($step) {
        return $step->workflowStep
            && $step->workflowStep->is_regularization_start;
    });

    /*
    |--------------------------------------------------------------------------
    | 3. Trouver l'étape de soumission
    |--------------------------------------------------------------------------
    */

    $submitterStep = $steps->first(function ($step) {
        return (int) $step->position === 0;
    });

    if (!$submitterStep) {
        throw new \RuntimeException(
            "Impossible de retrouver l'étape de soumission."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 4. Avant la régularisation : retour obligatoire à la soumission
    |--------------------------------------------------------------------------
    |
    | Si le marqueur de régularisation n'existe pas, ou si l'étape courante
    | se situe avant ou au début de cette phase, on conserve le comportement
    | historique : retour à l'étape de soumission.
    |
    */

    if (
        !$regularizationStartStep
        || (int) $currentStep->position
            <= (int) $regularizationStartStep->position
    ) {
        return $submitterStep;
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Pendant la régularisation : destinations autorisées
    |--------------------------------------------------------------------------
    */

    $allowedSteps =
    $workflowInstanceService->getAllowedReturnSteps(
        $instance,
        $currentStep
    );

    if ($allowedSteps->isEmpty()) {
        throw new \RuntimeException(
            "Aucune étape de retour n'est autorisée."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 6. Vérifier la destination choisie
    |--------------------------------------------------------------------------
    |
    | On recherche exclusivement parmi les étapes autorisées de cette
    | instance. Un identifiant fourni par le frontend ne suffit pas.
    |
    */

    if (!$returnTo) {
        throw new \RuntimeException(
            "Veuillez sélectionner une étape de retour."
        );
    }

    //    throw new \Exception(
    //                 json_encode($allowedSteps)
    //             );

    $targetStep = $allowedSteps->first(function ($step) use ($returnTo) {
        return (int) $step->id === (int) $returnTo;
    });

    if (!$targetStep) {
        throw new \RuntimeException(
            "L'étape de retour sélectionnée n'est pas autorisée."
        );
    }

    return $targetStep;
}



private function resolveSubmitterStep(
    WorkflowInstance $instance
): ?WorkflowInstanceStep
{

// SUBMITTER signifie aujourd'hui "retour à l'étape de soumission", et non "retour au créateur

    return WorkflowInstanceStep::with("workflowStep")
        ->where('workflow_instance_id', $instance->id)
        ->where('position', 0)
        ->first();

    /*
     * Évolution future :
     *
     * Ne plus se baser sur la position 0, mais sur le type de l'étape.
     *
     * Ajouter une colonne `step_type` dans `workflow_steps` avec par exemple :
     *
     * - SUBMISSION
     * - APPROVAL
     * - SIGNATURE
     * - PAYMENT
     * - ARCHIVE
     *
     * Puis remplacer la recherche par :
     *
     * return WorkflowInstanceStep::query()
     *     ->where('workflow_instance_id', $instance->id)
     *     ->whereHas('workflowStep', function ($query) {
     *         $query->where('step_type', 'SUBMISSION');
     *     })
     *     ->first();
     *
     * Cette approche sera plus robuste si l'ordre des étapes devient configurable.
     */
}
}