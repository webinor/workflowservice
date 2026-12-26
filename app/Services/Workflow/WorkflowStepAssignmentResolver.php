<?php

namespace App\Services\Workflow;

use App\Models\WorkflowStep;
use App\Models\WorkflowStepRole;
use Exception;

class WorkflowStepAssignmentResolver
{
    /**
     * Résout les destinataires d'une étape du workflow.
     *
     * Retourne toujours :
     * [
     *     'roles_ids' => [],
     *     'assignments' => [],
     * ]
     */
    public function resolve(
        WorkflowStep $step,
        array $userConnected,
        WorkflowDynamicResolverService $resolver,
        array $documentData
    ): array {

        /*
         * Déplacer ici le contenu actuel de getStepRolesIds().
         *
         * Conserver les règles :
         * - STATIC
         * - OWNER
         * - SYSTEM
         * - DYNAMIC
         *
         * Et toutes les règles métier :
         * - DIRECT_MANAGER
         * - HEAD_OF_DEPARTMENT
         * - MISSION_EXECUTOR
         * - SIGNATORY
         * - OLDSIGNATORY
         * - OPERATOR
         * - PURCHASE_SERVICE
         * - PURCHASE_AGENT
         */


        
        //   throw new Exception(($step["id"]), 1);

        if ($step["id"] == 230) {
            //    throw new Exception(json_encode($step), 1);
        }

        $strict[] = [
            "value" => $step["assignment_mode"],
            "is_stict" => $step["assignment_mode"] === "DYNAMIC",
        ];

        // throw new Exception(json_encode($step["assignment_mode"]), 1);


        // return [$step];
        // Déterminer les rôles à partir de assignationMode
        $stepRoles = [];
        if ($step["assignment_mode"] === "STATIC") {
            $stepRoles = WorkflowStepRole::where(
                "workflow_step_id",
                $step["id"]
            )
                ->pluck("role_id")
                ->toArray();
        } elseif ($step["assignment_mode"] === "OWNER") {
            //   return
            $stepRoles = [$userConnected["role_ids"][0]];
        } elseif ($step["assignment_mode"] === "SYSTEM") {
            //   return
            $stepRoles = [];
        } elseif ($step["assignment_mode"] === "DYNAMIC") {
            //  return "okay";

            // throw new Exception(json_encode($step), 1);

            if ($step["assignment_rule"] === "DEPARTMENT_SUPERVISOR") {
                //il faut ue fonction qui prends en parametre le role et retourne le departement

                //return [$userConnected['id']];

                // $departmentId = $this->getDepartmentByUsers([
                //     $userConnected["id"],
                // ])["department_id"];
            } elseif ($step["assignment_rule"] === "DIRECT_MANAGER") {
                // throw new Exception(json_encode($stepRoles), 1);

                $actor = $resolver->resolveActor($documentData); //  $documentData[$documentData["document_type"]["slug"]]["actor_details"];
                // $validatorRole = $this->getRoleValidator($departmentId);
                // throw new Exception(json_encode($step["assignment_rule"]), 1);
                // throw new Exception(json_encode($actor["department_data"]['manager']['employee']['user']['role_ids']), 1);
                if (!isset($actor["department_data"]["manager"])) {
                    $stepRoles = [];
                } else {
                    $stepRoles =
                        $actor["department_data"]["manager"]["employee"][
                            "user"
                        ]["role_ids"];
                }
                // throw new Exception(json_encode($stepRoles), 1);
            } elseif ($step["assignment_rule"] === "HEAD_OF_DEPARTMENT") {
                $actor = $resolver->resolveActor($documentData);



               

                /*
                    |--------------------------------------------------------------------------
                    | Override
                    |--------------------------------------------------------------------------
                    */

                     if (!$actor) {

                // throw new Exception(json_encode($actor), 1);

                
                    $stepRoles = [];
                    $exceptionalApprovers = null;
                    // return $stepRoles;
                }
                else{


                 $exceptionalApprovers = $resolver->resolveExceptionalApprovers(
                    $actor["id"]
                );



                }

               

                // throw new Exception(json_encode($actor), 1);

                if ($exceptionalApprovers) {
                    $stepRoles = $resolver->formatExceptionalApprovers(
                        $exceptionalApprovers
                    );

                    // throw new Exception(json_encode($stepRoles), 1);
                    return $stepRoles;

                     return [
        "roles_ids" => $stepRoles["roles_ids"] ?? [],
        "assignments" => $stepRoles["assignments"] ?? [],
    ];

                    // $stepRoles = $exceptionalApprovers["role_ids"] ?? [];
                } else {
                    $dynamicUser = $resolver->resolveHeadStepRole(
                        $step,
                        $documentData
                    );

                    // throw new Exception(json_encode($dynamicUser), 1);

                    $user = $resolver->resolveUser($dynamicUser["user_id"]);

                    // throw new Exception(json_encode($user), 1);

                    $stepRoles = $user["role_ids"];

                    // $validatorRole = $this->getRoleValidator($departmentId);
                    // $stepRoles = $documentData[$documentData["document_type"]["slug"]]["actor_details"]["employee"]["manager"]["user"]["role_ids"];
                    // throw new Exception(json_encode($stepRoles), 1);
                }
            } elseif ($step["assignment_rule"] === "MISSION_EXECUTOR") {
                $missionExecutor = $resolver->resolveActor($documentData);

                $agent_user_id = $documentData["actor_details"]["id"]; //resolveActor

                // throw new Exception(json_encode($documentData[$documentData["document_type"]["slug"]]["actor_details"]), 1);
                // throw new Exception(json_encode($missionExecutor['user']), 1);

                $stepRoles = $missionExecutor["user"]["role_ids"];

                // throw new Exception(json_encode($stepRoles), 1);

                // $validatorRole = $this->getRoleValidator($departmentId);
                // $stepRoles = $documentData[$documentData["document_type"]["slug"]]["actor_details"]["employee"]["manager"]["user"]["role_ids"];
                // throw new Exception(json_encode($validatorRole), 1);
            } 
            elseif ($step["assignment_rule"] === "SIGNATORY") {

    $dynamicUsers = $resolver->resolveHeadStepRole(
        $step,
        $documentData
    );

    /*
     * =========================================================
     * 1. Identification du soumissionnaire
     * =========================================================
     *
     * On récupère son identifiant utilisateur.
     * On ne compare surtout pas les rôles.
     */
    $currentUserId = $documentData["user"]["id"] ?? null;

    /*
     * =========================================================
     * 2. Exclusion du soumissionnaire
     * =========================================================
     *
     * On exclut uniquement l'utilisateur qui a soumis
     * le document.
     *
     * Les autres utilisateurs sont conservés, même s'ils
     * possèdent les mêmes rôles que le soumissionnaire.
     */
    $dynamicUsers = collect($dynamicUsers ?? [])
        ->reject(function ($user) use ($currentUserId) {

            return $currentUserId !== null
                && (int) ($user["id"] ?? 0) === (int) $currentUserId;

        })
        ->values()
        ->toArray();

                // throw new Exception(json_encode($dynamicUsers), 1);

    /*
     * =========================================================
     * 3. Construction des affectations explicites
     * =========================================================
     *
     * Chaque utilisateur est associé à ses rôles.
     */
    $assignments = [];

    foreach ($dynamicUsers as $user) {

        $userId = $user["id"] ?? null;

        foreach ($user["roles"] ?? [] as $role) {

            $roleId = $role["id"] ?? null;

            if (!$userId || !$roleId) {
                continue;
            }

            $assignments[] = [
                "user_id" => (int) $userId,
                "role_id" => (int) $roleId,
            ];
        }
    }

                // throw new Exception(json_encode($assignments), 1);


    return [
        "roles_ids" => [],
        "assignments" => $assignments,
    ];
}
            
            elseif ($step["assignment_rule"] === "OLDSIGNATORY") {

                throw new Exception(json_encode($documentData["user"]), 1);
                $dynamicUsers = $resolver->resolveHeadStepRole(
                    $step,
                    $documentData
                );
                
                // throw new Exception(json_encode($dynamicUsers), 1);


                $CURRENT_SIGNATORY_ROLE_ID = $documentData["user"]["roles"]; ////le signataire qui soumet le PT

                // $DG_ROLE_ID =
                // collect($dynamicUsers)
                //     ->pluck("roles")
                //     ->flatten(1)
                //     ->firstWhere("name", "Directeur General")[
                //     "id"
                // ] ?? null;

                $dynamicUsers = array_filter($dynamicUsers, function (
                    $dynamicUser
                ) use ($CURRENT_SIGNATORY_ROLE_ID) {
                    foreach ($dynamicUser["roles"] as $role) {
                        if (in_array($role["id"], $CURRENT_SIGNATORY_ROLE_ID)) {
                            return false; // exclure cet utilisateur
                        }
                    }

                    return true;
                });


                $assignments = [];

foreach ($dynamicUsers ?? [] as $user) {

    $userId = $user['id'] ?? null;

    foreach ($user['roles'] ?? [] as $role) {

        $roleId = $role['id'] ?? null;

        if (!$userId || !$roleId) {
            continue;
        }

        $assignments[] = [
            'user_id' => (int) $userId,
            'role_id' => (int) $roleId,
        ];
    }
}

return [
        "roles_ids" => [],
        "assignments" => $assignments,
    ];

                // throw new Exception(json_encode($dynamicUsers), 1);
                // throw new Exception(json_encode($CURRENT_SIGNATORY_ROLE_ID), 1);

                // $dynamicUsers = collect($dynamicUsers)
                //     ->reject(function ($user) use ($DG_ROLE_ID) {
                //         return collect($user["roles"])
                //             ->pluck("id")
                //             ->contains($DG_ROLE_ID);
                //     })
                //     ->values();

                // throw new Exception(json_encode($dynamicUsers), 1);

                $stepRoles = collect($dynamicUsers)
                    ->pluck("roles")
                    ->flatten(1)
                    ->pluck("id")
                    ->unique()
                    ->values()
                    ->toArray();

                // $userIds = collect($dynamicUsers)
                //     ->pluck("id")
                //     ->toArray();

                // $users = $resolver->resolveUsers($userIds);

                // $stepRoles = collect($users)
                //     ->pluck("roles")
                //     ->flatten(1)
                //     ->pluck("id")
                //     ->unique()
                //     ->values()
                //     ->toArray();

                // throw new Exception(json_encode($stepRoles), 1);
            } elseif (in_array($step["assignment_rule"] , ["OPERATOR" , "PURCHASE_SERVICE"]) ) {
                // throw new Exception(json_encode($step["assignment_rule"]), 1);

                $dynamicUsers = $resolver->resolveHeadStepRole(
                    $step,
                    $documentData
                );

    // throw new Exception(json_encode($dynamicUsers), 1);

  $assignments = [];

    foreach ($dynamicUsers ?? [] as $employee) {

        $userId = $employee["user_id"] ?? null;
        $roleId = data_get($employee, "position.role_id");

        if (!$userId || !$roleId) {
            continue;
        }

        $assignments[] = [
            "user_id" => (int) $userId,
            "employee_id" => (int) $employee["employee_id"],
            "role_id" => (int) $roleId,
        ];
    }

    // throw new Exception(json_encode($assignments), 1);


    return [
        "roles_ids" => [],
        "assignments" => $assignments,
    ];


                // $CURRENT_OPERATOR_ROLE_ID = $documentData["user"]["roles"]; ////le signataire qui soumet la FR ASSISTANCE

                // throw new Exception(json_encode($CURRENT_OPERATOR_ROLE_ID), 1);

                // $dynamicUsers = array_filter($dynamicUsers, function (
                //     $dynamicUser
                // ) use ($CURRENT_OPERATOR_ROLE_ID) {
                //     foreach ($dynamicUser["roles"] as $role) {
                //         if (in_array($role["id"], $CURRENT_OPERATOR_ROLE_ID)) {
                //             return false; // exclure cet utilisateur
                //         }
                //     }

                //     return true;
                // });

                $stepRoles = $dynamicUsers["roleIds"];

                // $userIds = collect($dynamicUsers)
                //     ->pluck("id")
                //     ->toArray();

                // $users = $resolver->resolveUsers($userIds);

                // $stepRoles = collect($users)
                //     ->pluck("roles")
                //     ->flatten(1)
                //     ->pluck("id")
                //     ->unique()
                //     ->values()
                //     ->toArray();

                // throw new Exception(json_encode($stepRoles), 1);
            } 

            elseif ($step["assignment_rule"] === "PURCHASE_AGENT") {


            // $assignedAgentId = $documentData['purchase_request']['request_order']['payment_agent_employee_id']?? null;

             $dynamicUsers = $resolver->resolveHeadStepRole(
                    $step,
                    $documentData
                );
            //$assignedAgentId = $documentData['purchase_request']['request_order']?? null;

                // $stepRoles = ["assignments" =>[]];// $dynamicUsers['role_ids'];

                // array_push( $stepRoles["assignments"] , ['user_id'=>$dynamicUsers['id'] , 'role_id'=>$dynamicUsers['role_ids'][0]]);

                // $stepRoles["assignments"]['user_id']=$dynamicUsers['id'];
                // $stepRoles["assignments"]['role_id']=$dynamicUsers['role_ids'][0];

                return [
        // "roles_ids" => $dynamicUsers["roles_ids"] ?? [],
        "roles_ids" => [],
        "assignments" => [['user_id'=>$dynamicUsers['id'] , 'role_id'=>$dynamicUsers['role_ids'][0]]],
    ];

                // throw new Exception(json_encode($stepRoles), 1);




            }
            
            else {
                throw new Exception(
                    "Aucune regle d'assigantion pour {$step["assignment_rule"]}",
                    1
                );
            }
        } else {
            throw new Exception(
                "Aucun mode de traitement pour {$step["assignment_rule"]}",
                1
            );
        }

        // throw new Exception(json_encode(["roles_ids" => $stepRoles , "assignments" => []]), 1);

        return ["roles_ids" => $stepRoles, "assignments" => []];

    }
}