<?php

namespace App\Services\Dashboard;

use App\Models\WorkflowInstanceStep;
use App\Models\WorkflowInstanceStepAssignment;
use App\Models\WorkflowStep;
use App\Services\Workflow\WorkflowDocumentDataService;
use App\Services\Workflow\WorkflowDynamicResolverService;
use App\Services\Workflow\WorkflowStepAssignmentResolver;
use Exception;

class AssignmentRecipientService
{
    protected $assignmentResolver;
    protected $workflowDynamicResolver;
    // protected WorkflowDocumentDataService $documentDataService;


    public function __construct(
        WorkflowStepAssignmentResolver $assignmentResolver,
        WorkflowDynamicResolverService $workflowDynamicResolver
    // WorkflowDocumentDataService $documentDataService

    ) {
        $this->assignmentResolver = $assignmentResolver;
        $this->workflowDynamicResolver = $workflowDynamicResolver;
        // $this->documentDataService = $documentDataService;
    }

    public function isRecipient(
        WorkflowStep $workflowStep,
        WorkflowInstanceStep $instanceStep,
        WorkflowInstanceStepAssignment $assignment,
        int $connectedUserId,
        array $documentData = []
    ): bool {

        /*
        |--------------------------------------------------------------------------
        | 1. Assignation nominative
        |--------------------------------------------------------------------------
        */
        


        if (!is_null($assignment->assigned_user_id)) {

        // throw new Exception(json_encode($assignment), 1);


            return (int) $assignment->assigned_user_id === $connectedUserId;
        }



        /*
        |--------------------------------------------------------------------------
        | 2. Assignation basée sur une règle
        |--------------------------------------------------------------------------
        */

        $connectedUser = request()->get('user', []);

        $resolvedUsers = $this->assignmentResolver->resolve(
            $workflowStep,
            $connectedUser,
            $this->workflowDynamicResolver,
            $documentData
        );

         if ($documentData['uuid'] == "d6de10f2-4feb-40d0-b940-33331b108e8f") {
            # code...
            // throw new Exception(json_encode($resolvedUsers), 1);
        }

        /*
         * Le resolver doit retourner les identifiants
         * des utilisateurs réellement concernés.
         */

          $isRecipient = collect($resolvedUsers['assignments'] ?? [])
    ->contains(function ($assignment) use ($connectedUserId) {
        return isset($assignment['user_id'])
            && (int) $assignment['user_id'] === (int) $connectedUserId;
    });

   
            // return $isRecipient;


if (!$isRecipient) {
    $isRecipient = in_array(
        (int) $assignment->role_id,
        array_map('intval', $resolvedUsers['roles_ids'] ?? []),
        true
    );
}

            // throw new Exception(json_encode($resolvedUsers), 1);
            

        //    if ($documentData && $isRecipient) {
                
        //     throw new Exception(json_encode($resolvedUsers), 1);
           
        //     }

            return $isRecipient;
    }
}