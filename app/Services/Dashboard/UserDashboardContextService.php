<?php

namespace App\Services\Dashboard;

use Exception;

class UserDashboardContextService
{
    protected $taskService;
    protected $documentFilterService;
    protected $workflowDataService;
    protected $signatureService;

    public function __construct(
        PendingWorkflowTaskService $taskService,
        DashboardDocumentFilterService $documentFilterService,
        DashboardWorkflowDataService $workflowDataService,
        DashboardSignatureService $signatureService
    ) {
        $this->taskService = $taskService;
        $this->documentFilterService = $documentFilterService;
        $this->workflowDataService = $workflowDataService;
        $this->signatureService = $signatureService;
    }

    /**
     * Construction du contexte du dashboard utilisateur.
     */
   public function getContext(array $context, $request): array
{
    $userId = $context['user_id'];
    $roles = $context['roles'];

    /*
    |--------------------------------------------------------------------------
    | 1. Tâches de validation
    |--------------------------------------------------------------------------
    */

    $validationTasks = $this->taskService->getPendingTasks(
        $userId,
        $roles
    );

    // Identification des destinataires réels
    $validationTasks = $this->taskService->filterTasksForUser(
        $validationTasks,
        $userId,
        $context
    );

    // Filtrage par ville
    $validationTasks = $this->documentFilterService->filterByCity(
        $validationTasks,
        $context['current_city'],
        $request
    );

    /*
    |--------------------------------------------------------------------------
    | 2. Mes tâches personnelles / documents soumis
    |--------------------------------------------------------------------------
    */

    $mySubmittedTasks = $this->taskService->getMySubmittedTasks(
        $userId,
        $roles
    );

//     $duplicates = $mySubmittedTasks
//     ->groupBy('workflowInstance.document_uuid')
//     ->filter(function ($steps) {
//         return $steps->count() > 1;
//     })
//     ->map(function ($steps) {
//         return $steps->map(function ($step) {
//             return [
//                 'instance_step_id' => $step->id,
//                 'workflow_step_id' => $step->workflow_step_id,
//                 'assignment_rule' => optional($step->workflowStep)->assignment_rule,
//                 'status' => $step->status,
//             ];
//         })->values();
//     });

// throw new Exception(json_encode($duplicates, JSON_PRETTY_PRINT));

     
// $uuids = $mySubmittedTasks->pluck('workflowInstance.document_uuid');

        // throw new Exception(json_encode($mySubmittedTasks
        // ->pluck('workflowInstance.document_uuid')
        // ->filter()
        // ->unique()
        // ->count()), 1);

    // Identification des destinataires réels
    $mySubmittedTasks = $this->taskService->filterTasksForUser(
        $mySubmittedTasks,
        $userId,
        $context
    );

    // $uuids = $mySubmittedTasks->pluck('workflowInstance.document_uuid');

        // throw new Exception(json_encode($uuids), 1);



    // Filtrage par ville
    $mySubmittedTasks = $this->documentFilterService->filterByCity(
        $mySubmittedTasks,
        $context['current_city'],
        $request
    );

        /*
    |--------------------------------------------------------------------------
    | 3. Classification des tâches
    |--------------------------------------------------------------------------
    */

    $classifiedValidationTasks = $this->classifyTasks(
        $validationTasks
    );

    $classifiedPersonalTasks = $this->classifyTasks(
        $mySubmittedTasks
    );

    // On conserve uniquement les tâches de validation
    $validationTasks = $classifiedValidationTasks->get(
        'VALIDATION',
        collect()
    );

    // On conserve uniquement les actions personnelles
    $myPendingTasks = $classifiedPersonalTasks->get(
        'PERSONAL_ACTION',
        collect()
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Regroupement par type de document
    |--------------------------------------------------------------------------
    */

    $formattedValidationTasks = $this->workflowDataService->formatTasks(
        $validationTasks
    );

    $formattedPersonalTasks = $this->workflowDataService->formatTasks(
        $myPendingTasks
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Construction du contexte
    |--------------------------------------------------------------------------
    */

    return [
        'user_id' => $userId,

        'validation_tasks' => $formattedValidationTasks,

        'my_pending_tasks' => $formattedPersonalTasks,

        'has_pending_validation_tasks' =>
            $formattedValidationTasks->isNotEmpty(),

        'has_my_pending_tasks' =>
            $formattedPersonalTasks->isNotEmpty(),

        'signatures' => $this->signatureService->getUserSignatures(
            $context['actor_type'],
            $context['actor_id']
        ),
    ];
}

/**
 * Classification selon la règle d'affectation.
 */
private function classifyTasks($tasks)
{
    $categories = config(
        'workflow.assignment_rule_categories',
        []
    );

    return $tasks->groupBy(function ($step) use ($categories) {

        $rule = optional($step->workflowStep)->assignment_rule;

        return $categories[$rule] ?? 'VALIDATION';
    });
}
}