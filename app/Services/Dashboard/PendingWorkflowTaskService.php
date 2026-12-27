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
    $filteredTasks = collect();

    // Cache local : une seule récupération par document
    $documentDataCache = [];

    $token = request()->bearerToken();


    /*
     * Récupération unique des documents dont l'utilisateur
     * est propriétaire ou bénéficiaire.
     */
    $employeeId = ($context['actor_type'] ?? null) === 'EMPLOYEE'
        ? (int) ($context['actor_id'] ?? 0)
        : null;

    $documents = $this->documentServiceClient
        ->getOwnedOrBeneficiaryDocuments(
            $userId,
            $employeeId
        );

    // Indexation par UUID.
    $documentsByUuid = collect($documents)->keyBy('uuid');

    foreach ($tasks as $instanceStep) {

        $workflowInstance = $instanceStep->workflowInstance;
        $workflowStep = $instanceStep->workflowStep;

        $assignments = $instanceStep->assignments;

        // if ($workflowInstance) {

        //   if ($workflowInstance->document_uuid == "caa7802a-9f1c-431d-81d5-557af5104a66") {
        //     throw new Exception(json_encode($instanceStep), 1);
        //     throw new Exception(json_encode($workflowInstance), 1);
        //     throw new Exception(json_encode($workflowInstance), 1);
            
        // }
            
        
        // }

        if (!$workflowInstance || !$workflowStep) {

        // if ($documentUuid == "caa7802a-9f1c-431d-81d5-557af5104a66") {
            // throw new Exception(json_encode($workflowStep), 1);
            
        // }
            continue;
        }

        // Identification du document
        $documentUuid = $workflowInstance->document_uuid;

        

        if (!$documentUuid) {
            continue;
        }

        
            // throw new Exception(json_encode($documents), 1);

       

        $assignmentRule = optional($workflowStep)->assignment_rule;

        $category = config(
            'workflow.assignment_rule_categories.' . $assignmentRule
        );

        // if ($documentUuid == "caa7802a-9f1c-431d-81d5-557af5104a66") {
        //     throw new Exception(json_encode("Debut du test"), 1);
            
        // }

        if ($category === 'PERSONAL_ACTION') { // Recherche directe du document correspondant à cette étape.
    $documentData = $documentsByUuid->get($documentUuid);

    if (!$documentData) {
        continue;
    }

    // Si le Document Service retourne un objet plutôt qu'un tableau.
    if (is_object($documentData)) {
        $documentData = (array) $documentData;
    }

    $isOwnerOrBeneficiary = $this->isOwnerOrBeneficiary(
        $documentData,
        $userId,
        (int) ($context['actor_id'] ?? 0)
    );

    if ($isOwnerOrBeneficiary) {
        $filteredTasks->push($instanceStep);
    }

    continue;

        }

        // Les validations nécessitent une affectation
if ($assignments->isEmpty()) {
    continue;
}


 /*
         * Récupération des données du document :
         * uniquement lors de la première rencontre.
         */
        if (!array_key_exists($documentUuid, $documentDataCache)) {

            $documentDataCache[$documentUuid] =
                $this->documentDataService->getDocumentDataForPendingTask(
                    $workflowInstance,
                    $token
                );
        }

        // Réutilisation des données déjà récupérées
        $documentData = $documentDataCache[$documentUuid];

      


        if (!$documentData) {
            continue;
        }




        // Traitement habituel des tâches de validation
        foreach ($assignments as $assignment) {

            $isRecipient = $this->recipientService->isRecipient(
                $workflowStep,
                $instanceStep,
                $assignment,
                $userId,
                $documentData
            );

            if ($isRecipient) {
                $filteredTasks->push($instanceStep);
                break;
            }
        }
    }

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

    public function OldfilterTasksForUser(
    $tasks,
    int $userId,
    array $context = []
) {
    $filteredTasks = collect();

    foreach ($tasks as $instanceStep) {

    // throw new Exception("Error Processing Request", 1);
    

    

        $workflowInstance = $instanceStep->workflowInstance;
        $workflowStep = $instanceStep->workflowStep;


        
        
        // if ($workflowInstance['document_uuid'] == "d6de10f2-4feb-40d0-b940-33331b108e8f") {
        //     # code...
        //     throw new Exception(json_encode($workflowInstance), 1);
        // }

          $documentData = $this->documentDataService->getDocumentDataForPendingTask($workflowInstance, request()->bearerToken());

        




      

        $assignments = $instanceStep->assignments;

        if ($assignments->isEmpty() || !$documentData) {
        // throw new Exception(json_encode('vide'), 1);

            // throw new Exception(json_encode('$documentData'), 1);


            continue;
        }

        // throw new Exception(json_encode($assignments), 1);


        foreach ($assignments as $assignment) {

            $isRecipient = $this->recipientService->isRecipient(
                $workflowStep,
                $instanceStep,
                $assignment,
                $userId,
                $documentData
            );

          if ($workflowInstance['document_uuid'] == "c61c3c4d-46c5-43bf-8d70-354e0d92dbb7") {
            // throw new Exception(json_encode($isRecipient), 1);
        }

         

            if ($isRecipient) {

                $filteredTasks->push($instanceStep);

                // Une assignation correspondante suffit
                // pour retenir cette étape.
                break;
            }
        }
    }

            // throw new Exception(json_encode($filteredTasks), 1);


    return $filteredTasks
        ->unique('id')
        ->values();
}

}