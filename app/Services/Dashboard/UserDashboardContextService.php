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

        // 1. Récupération des tâches
        $tasks = $this->taskService->getPendingTasks(
            $userId,
            $roles
        );


        // $uuids = $tasks->pluck('workflowInstance.document_uuid');

        
        // throw new Exception(json_encode($uuids), 1);


        // 2. Identification des destinataires réels
        $tasks = $this->taskService->filterTasksForUser(
            $tasks,
            $userId,
            $context
        );

        // 3. Filtrage par ville
        $tasks = $this->documentFilterService->filterByCity(
            $tasks,
            $context['current_city'],
            $request
        );

        // $uuids = $tasks->pluck('workflowInstance.document_uuid');


        // throw new Exception(json_encode($uuids), 1);
        

        // 4. Classification VALIDATION / PERSONAL_ACTION
        $classifiedTasks = $this->classifyTasks($tasks);

        $validationTasks = $classifiedTasks->get(
            'VALIDATION',
            collect()
        );

        $myPendingTasks = $classifiedTasks->get(
            'PERSONAL_ACTION',
            collect()
        );

        // 5. Regroupement par type de document
        $formattedValidationTasks = $this->workflowDataService->formatTasks(
            $validationTasks
        );

        $formattedPersonalTasks = $this->workflowDataService->formatTasks(
            $myPendingTasks
        );

        // 6. Construction du contexte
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