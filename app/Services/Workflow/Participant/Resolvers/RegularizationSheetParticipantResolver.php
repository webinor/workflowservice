<?php

namespace App\Services\Workflow\Participant\Resolvers;

use App\Models\WorkflowInstance;
use App\Services\Workflow\Participant\ParticipantResolver;
use Carbon\Carbon;
use Exception;

class RegularizationSheetParticipantResolver implements ParticipantResolver
{
    public function resolve(WorkflowInstance $instance , $context = []): array
    {
        $participants = [];

        /*
        |--------------------------------------------------------------------------
        | 1. Identifier l'instance step de la régularisation
        |--------------------------------------------------------------------------
        |
        | On recherche l'instance step qui contient une action step dont
        | transaction_type_code = REGULARIZATION_ADVANCE.
        |
        | La position appartient à WorkflowInstanceStep.
        |
        */

        $regularizationSheet = $context['regularization_sheet'];

        $assistanceMode = $regularizationSheet['assistance_mode'] ?? null;

        $isUrgent = $assistanceMode === 'ASSISTANCE_URGENT';

        // throw new Exception(json_encode(($isUrgent)), 1);

        if (!$isUrgent) {

         $regularizationStep = $instance
            ->instance_steps()
            ->whereHas(
                'workflowStep.workflowActionSteps',
                function ($query) {
                    $query->where(
                        'transaction_type_code',
                        'REGULARIZATION_ADVANCE'
                    );
                }
            )
            ->first();



        /*
        |--------------------------------------------------------------------------
        | 2. Récupérer la position de la régularisation
        |--------------------------------------------------------------------------
        */

        $regularizationPosition = $regularizationStep
            ? $regularizationStep->position
            : null;

        
      
        /*
        |--------------------------------------------------------------------------
        | 3. Récupérer uniquement les étapes AVANT la régularisation
        |--------------------------------------------------------------------------
        */

        $instanceSteps = $instance
            ->instance_steps()
            ->with([
                'assignments',
                'workflowStep'
            ])
            ->when(
                $regularizationPosition !== null,
                function ($query) use ($regularizationPosition) {

                    $query->where(
                        'position',
                        '<',
                        $regularizationPosition
                    );

                }
            )
            ->orderBy('executed_at')
            ->get();
            
            
        
        } else {


             $instanceSteps = $instance
    ->instance_steps()
    // ->whereHas('workflowStep', function ($query) {
    //     $query->where('dynamic_rule', 'OPERATIONS_DIRECTOR');
    // })
    ->with(['assignments'])
    ->get();




//     $odDateSign = Carbon::createFromFormat(
//     'd-m-Y H:i',
//     $operationsDirectorStep->executed_at
// );

// $instanceSteps = $instance
//     ->instance_steps()
//     ->with(['assignments'])
//     ->when(

//         $odDateSign !== null,
//         function ($query) use ($odDateSign) {
//             $query->where('executed_at', '', $odDateSign);
//         }

//     )
//     ->whereNotNull('executed_at')
//     ->orderBy('executed_at')
//     ->get();

        // throw new Exception(json_encode(($odDateSign)), 1);
        // throw new Exception(json_encode(($instanceSteps->count())), 1);

            
        
                throw new Exception(json_encode(($instanceSteps->pluck('workflow_step_id'))), 1);
                // throw new Exception(json_encode(($instanceSteps)), 1);
        
        }
        
        

       

       


        /*
        |--------------------------------------------------------------------------
        | 4. Construire les participants
        |--------------------------------------------------------------------------
        */

        foreach ($instanceSteps as $instanceStep) {

            foreach ($instanceStep->assignments as $assignment) {

                $isApproved =
                    $assignment->decision === 'APPROVED';

                $participants[] = [

                    /*
                    |--------------------------------------------------------------------------
                    | Rôle métier
                    |--------------------------------------------------------------------------
                    */

                    'type' =>
                        $this->mapSourceValueToType(
                            $assignment->source_value
                        ),

                    /*
                    |--------------------------------------------------------------------------
                    | Nom de l'étape
                    |--------------------------------------------------------------------------
                    */

                    'label' =>
                        $instanceStep->name,

                    /*
                    |--------------------------------------------------------------------------
                    | Informations de décision
                    |--------------------------------------------------------------------------
                    */

                    'decided_at' =>
                        $assignment->decided_at,

                    'status' =>
                        $assignment->decision,

                    /*
                    |--------------------------------------------------------------------------
                    | Signature
                    |--------------------------------------------------------------------------
                    */

                    'signature_visibility' =>
                        $assignment->signature_visibility,

                    'signature_mode' =>
                        $assignment->signature_mode,

                    /*
                    |--------------------------------------------------------------------------
                    | Paraphe
                    |--------------------------------------------------------------------------
                    */

                    'paraph_visibility' =>
                        $assignment->paraph_visibility,

                    'paraph_mode' =>
                        $assignment->paraph_mode,

                    /*
                    |--------------------------------------------------------------------------
                    | Utilisateur
                    |--------------------------------------------------------------------------
                    */

                    'user_id' =>
                        $assignment->user_id,

                    'role_id' =>
                        $assignment->role_id,

                    'name' =>
                        $assignment->user->name ?? null,

                    /*
                    |--------------------------------------------------------------------------
                    | État de signature
                    |--------------------------------------------------------------------------
                    */

                    'signed' =>
                        $isApproved,

                    /*
                    |--------------------------------------------------------------------------
                    | Traçabilité
                    |--------------------------------------------------------------------------
                    */

                    'source_type' =>
                        $assignment->source_type,

                    'source_value' =>
                        $assignment->source_value,

                    'dynamic_rule' => $instanceStep->workflowStep->dynamic_rule
                ];
            }
        }

        /*
        |--------------------------------------------------------------------------
        | 5. Signataire final
        |--------------------------------------------------------------------------
        |
        | Le signataire final est ajouté séparément s'il existe.
        |
        */

        if ($instance->final_signer_id) {

            $participants[] = [

                'type' =>
                    'SIGNER',

                'label' =>
                    'Signataire final',

                'user_id' =>
                    $instance->final_signer_id,

                'name' =>
                    $instance->finalSigner->name ?? null,

                'status' =>
                    'APPROVED',

                'signed' =>
                    true,
            ];
        }

        return $participants;
    }


    /*
    |--------------------------------------------------------------------------
    | Mapper le source_value vers un type métier
    |--------------------------------------------------------------------------
    */

    private function mapSourceValueToType(
        string $value
    ): string {

        $map = [

            'DIRECT_MANAGER' =>
                'APPROVER',

            'HEAD_OF_DEPARTMENT' =>
                'APPROVER',

            'SIGNATORY' =>
                'SIGNER',

            'OWNER' =>
                'PRIMARY_ACTOR',
        ];

        return $map[$value] ?? 'APPROVER';
    }
}