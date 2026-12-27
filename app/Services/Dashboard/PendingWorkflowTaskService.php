<?php

namespace App\Services\Dashboard;

use App\Models\WorkflowInstanceStep;
use App\Services\Dashboard\AssignmentRecipientService;
use App\Services\Document\DocumentServiceClient;
use App\Services\Workflow\WorkflowDocumentDataService;
use Exception;

class PendingWorkflowTaskService
{

protected AssignmentRecipientService $recipientService;
protected WorkflowDocumentDataService $documentDataService;
protected DocumentServiceClient $documentServiceClient;



public function __construct(
    AssignmentRecipientService $recipientService,
    WorkflowDocumentDataService $documentDataService,
    DocumentServiceClient $documentServiceClient

) {
    $this->recipientService = $recipientService;
    $this->documentDataService = $documentDataService;
    $this->documentServiceClient = $documentServiceClient;
}






public function getPendingTasks(int $userId, array $roles)
{
    return WorkflowInstanceStep::query()
        ->select([
            'id',
            'workflow_instance_id',
            'workflow_step_id',
            'status',
            'position',
        ])
        ->where('status', 'PENDING')
        ->whereHas('assignments', function ($query) use ($userId, $roles) {
            $query->where('decision', 'PENDING')
                ->where(function ($sub) use ($userId, $roles) {
                    $sub->where('assigned_user_id', $userId);

                    if (!empty($roles)) {
                        $sub->orWhere(function ($roleQuery) use ($roles) {
                            $roleQuery->whereNull('assigned_user_id')
                                ->whereIn('role_id', $roles);
                        });
                    }
                });
        })
        ->with([
            'workflowStep:id,workflow_id,assignment_rule,assignment_mode,name,completion_rule',

            'workflowStep.workflow:id,name,type',

            'workflowInstance:id,workflow_id,document_id,document_uuid,document_type_id',

            'assignments' => function ($query) use ($userId, $roles) {
                $query->select([
                    'id',
                    'instance_step_id',
                    'assigned_user_id',
                    'role_id',
                    'decision',
                ])
                ->where('decision', 'PENDING')
                ->where(function ($sub) use ($userId, $roles) {
                    $sub->where('assigned_user_id', $userId);

                    if (!empty($roles)) {
                        $sub->orWhere(function ($roleQuery) use ($roles) {
                            $roleQuery->whereNull('assigned_user_id')
                                ->whereIn('role_id', $roles);
                        });
                    }
                });
            },
        ])
        ->get();
}

public function getMySubmittedTasks(int $userId, array $roles)
{
    $personalActionRules = collect(
        config('workflow.assignment_rule_categories', [])
    )
        ->filter(function ($category) {
            return $category === 'PERSONAL_ACTION';
        })
        ->keys()
        ->values()
        ->all();

    return WorkflowInstanceStep::query()
        ->select([
            'id',
            'workflow_instance_id',
            'workflow_step_id',
            'status',
            'position',
        ])
        ->whereHas('workflowInstance', function ($query) {
            $query->where('status', 'PENDING');
            // ->where('document_type_relation_name' , 'regularization_sheet');
        })
        ->whereHas('workflowStep', function ($query) use ($personalActionRules) {
            $query->whereIn('assignment_rule', $personalActionRules);
        })
        // ->whereHas('assignments', function ($query) use ($userId, $roles) {
        //     $query->where(function ($sub) use ($userId, $roles) {
        //         $sub->where('user_id', $userId);

        //         if (!empty($roles)) {
        //             $sub->orWhere(function ($roleQuery) use ($roles) {
        //                 $roleQuery//->whereNull('user_id')
        //                     ->whereIn('role_id', $roles);
        //             });
        //         }
        //     });
        // })
        ->with([
            'workflowStep:id,workflow_id,assignment_rule,assignment_mode,name,completion_rule',
            'workflowStep.workflow:id,name,type',
            'workflowInstance:id,workflow_id,document_id,document_uuid,document_type_id,status',
            'assignments' => function ($query) use ($userId, $roles) {
                $query->select([
                    'id',
                    'instance_step_id',
                    'user_id',
                    'role_id',
                    'assigned_user_id',
                    'decision',
                ])
                ->where(function ($sub) use ($userId, $roles) {
                    $sub->where('user_id', $userId);

                    if (!empty($roles)) {
                        $sub->orWhere(function ($roleQuery) use ($roles) {
                            $roleQuery->whereNull('user_id')
                                ->whereIn('role_id', $roles);
                        });
                    }
                });
            },
        ])
        ->get();
}


public function filterTasksForUser(
    $tasks,
    int $userId,
    array $context = []
) {
    $tasks = collect($tasks);

    if ($tasks->isEmpty()) {
        return collect();
    }

    /*
     * 1. Récupérer l'identifiant de l'employé connecté.
     */
    $employeeId = (
        ($context['actor_type'] ?? null) === 'EMPLOYEE'
    ) ? (int) ($context['actor_id'] ?? 0) : 0;

    /*
     * 2. Identifier les règles PERSONAL_ACTION.
     */
    $personalActionRules = collect(
        config('workflow.assignment_rule_categories', [])
    )
        ->filter(function ($category) {
            return $category === 'PERSONAL_ACTION';
        })
        ->keys()
        ->values()
        ->all();

    /*
     * 3. Récupérer les UUID des documents.
     */
    $documentUuids = $tasks
        ->map(function ($instanceStep) {
            return optional($instanceStep->workflowInstance)
                ->document_uuid;
        })
        ->filter()
        ->unique()
        ->values()
        ->toArray();

    /*
     * 4. Récupération batch des documents.
     *
     * Un seul appel pour l'ensemble des tâches.
     */
    $documentsData = [];

    if (!empty($documentUuids)) {

        $batchResult = $this->documentDataService
            ->getDocumentsDataForPendingTasks(
                $documentUuids,
                request()->bearerToken()
            );

        $documentsData = $batchResult ?? [];
    }

    // throw new Exception(json_encode($documentsData), 1);
    

    /*
     * 5. Filtrage des tâches.
     */
    $filteredTasks = collect();

    foreach ($tasks as $instanceStep) {

        $workflowInstance = $instanceStep->workflowInstance;
        $workflowStep = $instanceStep->workflowStep;

        if (!$workflowInstance || !$workflowStep) {
            continue;
        }

        $documentUuid = $workflowInstance->document_uuid;

        $documentData = $documentsData[$documentUuid] ?? [];

        $assignmentRule = strtoupper(
            (string) $workflowStep->assignment_rule
        );

        $assignments = collect($instanceStep->assignments);

        /*
         * 6. Traitement des actions personnelles.
         *
         * Le créateur ou le bénéficiaire peut consulter
         * les tâches relevant d'une action personnelle.
         */
        if (in_array($assignmentRule, $personalActionRules, true)) {

            if (
                !empty($documentData)
                && $this->isOwnerOrBeneficiary(
                    $documentData,
                    $userId,
                    $employeeId
                )
            ) {
                $filteredTasks->push($instanceStep);
            }

            continue;
        }

        /*
         * 7. Les étapes sans affectation.
         *
         * Elles restent accessibles au propriétaire
         * ou au bénéficiaire du document.
         */
        if ($assignments->isEmpty()) {

            if (
                !empty($documentData)
                && $this->isOwnerOrBeneficiary(
                    $documentData,
                    $userId,
                    $employeeId
                )
            ) {
                $filteredTasks->push($instanceStep);
            }

            continue;
        }

        /*
         * 8. Affectations nominatives.
         *
         * Aucun appel au résolveur dynamique nécessaire.
         */
        $hasDirectAssignment = $assignments->contains(
            function ($assignment) use ($userId) {
                return !is_null($assignment->assigned_user_id)
                    && (int) $assignment->assigned_user_id === $userId;
            }
        );

        if ($hasDirectAssignment) {
            $filteredTasks->push($instanceStep);
            continue;
        }

        /*
         * 9. Ne conserver que les affectations par rôle.
         */
        $roleAssignments = $assignments->filter(
            function ($assignment) {
                return //is_null($assignment->assigned_user_id)
                     !is_null($assignment->role_id);
            }
        );

        if ($roleAssignments->isEmpty()) {
            continue;
        }

        /*
         * 10. Vérifier si la règle nécessite les données
         * du document pour sa résolution dynamique.
         */
        if ($this->requiresDocumentData($workflowStep)) {

            if (empty($documentData)) {
                continue;
            }

        } else {
            $documentData = [];
        }

        /*
         * 11. Résoudre toutes les affectations en une fois.
         */
        $isRecipient = $this->recipientService->isStepRecipient(
            $workflowStep,
            $instanceStep,
            $roleAssignments,
            $userId,
            $documentData
        );

        if ($isRecipient) {
            $filteredTasks->push($instanceStep);
        }
    }

    /*
     * 12. Éviter les doublons.
     */
    return $filteredTasks
        ->unique('id')
        ->values();
}

private function isOwnerOrBeneficiary(
    array $documentData,
    int $userId,
    int $employeeId
): bool {

    $isOwner = isset($documentData['created_by'])
        && (int) $documentData['created_by'] === $userId;

    $isBeneficiary =
        ($documentData['actor_type'] ?? null) === 'EMPLOYEE'
        && isset($documentData['actor_id'])
        && (int) $documentData['actor_id'] === $employeeId;

    return $isOwner || $isBeneficiary;
}


private function requiresDocumentData($workflowStep): bool
{
    $assignmentMode = strtoupper(
        (string) $workflowStep->assignment_mode
    );

    $assignmentRule = strtoupper(
        (string) $workflowStep->assignment_rule
    );

    if ($assignmentMode !== 'DYNAMIC') {
        return false;
    }

    $rulesWithoutDocumentData = [
        'OPERATOR',
        'PURCHASE_SERVICE',
    ];

    if (in_array($assignmentRule, $rulesWithoutDocumentData, true)) {
        return false;
    }

    $rulesWithDocumentData = [
        'HEAD_OF_DEPARTMENT',
        'DIRECT_MANAGER',
        'MISSION_EXECUTOR',
        'PURCHASE_AGENT',
        'SIGNATORY',
        'OLDSIGNATORY',
    ];

    return in_array($assignmentRule, $rulesWithDocumentData, true);
}
 
}