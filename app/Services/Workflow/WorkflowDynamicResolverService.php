<?php

namespace App\Services\Workflow;

use App\Services\EffectiveResponsibilityService;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WorkflowDynamicResolverService
{
    /**
 * Cache local des utilisateurs par identifiant.
 */
protected array $resolvedUsersCache = [];

/**
 * Cache local des utilisateurs par ensemble de rôles.
 */
protected array $resolvedUsersByRolesCache = [];

/**
 * Cache local des résolutions de responsabilités.
 */
protected array $resolvedResponsibilitiesCache = [];

/**
 * Cache local des responsables exceptionnels.
 */
protected array $exceptionalApproversCache = [];

/**
 * Cache local des résolutions de destinataires dynamiques.
 */
protected array $headStepRoleCache = [];

protected array $resolvedUsersBatchCache = [];

/**
 * Cache des résolutions de rôles pendant la requête courante.
 */

    protected EffectiveResponsibilityService $effectiveResponsibilityService;

    public function __construct(EffectiveResponsibilityService $effectiveResponsibilityService) {
        $this->effectiveResponsibilityService = $effectiveResponsibilityService;
    }

    /**
 * Résout l'acteur associé à un document.
 *
 * L'acteur peut être :
 * - un EMPLOYEE ;
 * - un DEPARTMENT.
 *
 * @param array $document
 * @return array|null
 */
public function resolveActor($document)
{
    $mapper = [
        "mission" => "actor_details",
        "purchase_request" => "actor_details",
        "taxi_paper" => "actor_details",
        "fee_note" => "actor_details",
        "absence_request" => "actor_details",
        "regularization_sheet" => "actor_details",
        "invoice_provider" => "actor_details",
    ];

    $slug = data_get($document, 'document_type.relation_name')
    ?? data_get($document, 'relation_name');

    /*
    |--------------------------------------------------------------------------
    | 1. Conserver les informations détaillées existantes.
    |--------------------------------------------------------------------------
    */
    if (
        isset($mapper[$slug])
        && !empty($document[$mapper[$slug]])
    ) {
        return $document[$mapper[$slug]];
    }

    /*
    |--------------------------------------------------------------------------
    | 2. Repli sur actor_type et actor_id.
    |--------------------------------------------------------------------------
    */
    $actorType = data_get($document, 'actor_type');
    $actorId = data_get($document, 'actor_id');

    if (!$actorType || !$actorId) {
        return null;
    }

    return [
        'id' => $actorId,
        'actor_type' => $actorType,
    ];
}

   


    private function buildHeadStepRoleCacheKey($rule, $document): string
{
    $keyData = [
        'rule' => $rule,
    ];

    switch ($rule) {
        case 'HEAD_OF_DEPARTMENT':

            $keyData['actor_type'] = data_get($document, 'actor_type');
            $keyData['actor_id'] = data_get($document, 'actor_id');

            break;

        case 'DIRECT_MANAGER':

            $actor = $this->resolveActor($document);

            $keyData['employee_id'] = data_get($actor, 'id');

            break;

        case 'PURCHASE_AGENT':

            $keyData['payment_agent_employee_id'] = data_get(
                $document,
                'purchase_request.request_order.payment_agent_employee_id'
            );

            break;

        case 'MISSION_EXECUTOR':

            $keyData['actor_details'] = data_get(
                $document,
                'actor_details'
            );

            break;

        case 'SIGNATORY':

            $keyData['document_type_id'] = data_get(
                $document,
                'document_type_id'
            );

            break;

        case 'OPERATOR':
        case 'PURCHASE_SERVICE':

            // La résolution dépend uniquement de la responsabilité.
            break;

        default:

            // Sécurité pour les éventuelles règles futures.
            $keyData['document_uuid'] = data_get($document, 'uuid');

            break;
    }

    return md5(json_encode($keyData));
}

    public function resolveHeadStepRole($step, $document)
{
    $rule = data_get($step, 'assignment_rule');

    $cacheKey = $this->buildHeadStepRoleCacheKey($rule, $document);

    if (array_key_exists($cacheKey, $this->headStepRoleCache)) {
        return $this->headStepRoleCache[$cacheKey];
    }

    $result = $this->resolveHeadStepRoleUncached($step, $document);

    $this->headStepRoleCache[$cacheKey] = $result;

    return $result;
}

    
    public function resolveHeadStepRoleUncached($step, $document)
    {
        // $rule = $step->assignment_rule;
        $rule = $step["assignment_rule"];

        $actor = $this->resolveActor($document);


        // if ($actor) {
        //     $employeeId = $actor["id"] ?? null; // employee_id
        //     $actorId = $actor["id"];
        // }

        // throw new Exception(json_encode($actorId, JSON_PRETTY_PRINT), 1);

        switch ($rule) {
            /**
             * =====================================
             * CHEF DE SERVICE
             * =====================================
             */
            case "HEAD_OF_DEPARTMENT":

    $actorType = $document["actor_type"] ?? null;
    $actorId = $document["actor_id"] ?? null;

   

    if (!$actorId) {
        return null;
    }

    $baseUrl = config("services.department_service.base_url");

    /*
    |--------------------------------------------------------------------------
    | Résolution selon le type d'acteur
    |--------------------------------------------------------------------------
    */
    if ($actorType === "DEPARTMENT") {
        $url = $baseUrl . "/{$actorId}/head";
    } else {
        $url = $baseUrl . "/employee/{$actorId}/head-of-department";
    }

    // throw new Exception(json_encode($actorType, JSON_PRETTY_PRINT), 1);


    $response = Http::acceptJson()->get($url);

    // 

    if ($response->ok()) {
        return $response->json();
    }

     throw new Exception(
        json_encode($response->body(), JSON_PRETTY_PRINT),
        1
    );

   
            /**
             * =====================================
             * SUPÉRIEUR HIÉRARCHIQUE
             * =====================================
             */
            case "DIRECT_MANAGER":

                  if ($actor) {
            $employeeId = $actor["id"] ?? null; // employee_id
            $actorId = $actor["id"];
        }
        
                if (!$employeeId) {
                    return null;
                }

                $response = Http::acceptJson() //withToken(request()->bearerToken())->
                    ->get(
                        config("services.department_service.base_url") .
                            "/employee/{$employeeId}/relationships",
                        [
                            "type" => "manager",
                        ]
                    );

                if ($response->ok()) {
                    $data = $response->json()["related_employee"]["employee"][
                        "user"
                    ];

                    if (!$data) {
                        throw new Exception(json_encode($response->json()), 1);
                    }

                    return $data;
                }

                throw new Exception(json_encode($response->body()), 1);

                return null;

                  case "PURCHASE_AGENT":

               
            //  $assignedAgentId = $document['purchase_request']['request_order']['payment_agent_employee_id']?? null;
        
        
            $assignedAgentId = data_get(
    $document,
    'purchase_request.request_order.payment_agent_employee_id'
);

if (!$assignedAgentId) {
    return null;
}

                // throw new Exception(json_encode(config("services.user_service.base_url") .
                //             "/employee/{$assignedAgentId}" ), 1);

               

                $response = Http::acceptJson() //withToken(request()->bearerToken())->
                    ->get(
                        config("services.user_service.base_url") .
                            "/employee/{$assignedAgentId}"                    );

                if ($response->ok()) {
                    $assignedAgent = $response->json()["employee"];

                    if (!$assignedAgent) {
                        throw new Exception(json_encode($response->json()), 1);
                    }

                    $assignedAgentUser = $assignedAgent['user'] ?? null;

                    return $assignedAgentUser;
                }

                throw new Exception(json_encode($response->body()), 1);

               

            case "MISSION_EXECUTOR":
                $userData = $document["actor_details"];

                // throw new Exception(json_encode($document["mission"]['actor_details']), 1);

                return ["userData" => $userData];

            case "SIGNATORY":


                if (!isset($document["document_type_id"])) {
                    
        //               Log::error("Workflow: échec récupération document", [
        //     "document_uuid" => $document['uuid'],
        //     "response_body" => $response->body(),
        // ]);
                // throw new Exception(json_encode($document), 1);

                
                }
                $response = Http::acceptJson()
                    ->withToken(request()->bearerToken())
                    ->get(
                        config("services.user_service.base_url") .
                            "/by-permissions",
                        [
                            "actions" => ["sign"],
                            "document_type_id" => $document["document_type_id"],
                        ]
                    );

                // throw new Exception(json_encode(["ok"]), 1);

                if ($response->ok()) {
                    return $response->json("data");
                }

                 Log::error("Workflow: échec récupération document", [
            "document_uuid" => $document['uuid'],
            "response_body" => $response->body(),
        ]);

                throw new Exception(
                    json_encode($response->body(), JSON_PRETTY_PRINT),
                    1
                );

            case "OPERATOR":
            case "PURCHASE_SERVICE":

        // throw new Exception(    json_encode($rule, JSON_PRETTY_PRINT), 1);


                $response = Http::acceptJson()
                    ->withToken(request()->bearerToken())
                    ->get(
                        config("services.department_service.base_url") .
                            "/users-by-responsibility",
                        [
                            "responsibility" => [$rule],
                        ]
                    );

                // throw new Exception(json_encode(["ok"]), 1);

                if ($response->ok()) {
                // throw new Exception(json_encode($response->json()), 1);

                    return $response->json("data");
                    
                }


                throw new Exception(
                    json_encode($response->body(), JSON_PRETTY_PRINT),
                    1
                );

            default:
                return null;
        }
    }

    public function resolveUser(?int $userId): ?array
{
    if (!$userId) {
        return null;
    }

    if (array_key_exists($userId, $this->resolvedUsersCache)) {
        return $this->resolvedUsersCache[$userId];
    }

    $response = Http::acceptJson()
        ->withToken(request()->bearerToken())
        ->get(
            config('services.user_service.base_url') . "/{$userId}"
        );

    if (!$response->successful()) {
        Log::error('Workflow: échec récupération utilisateur', [
            'user_id' => $userId,
            'status' => $response->status(),
            'response' => $response->body(),
        ]);

        throw new Exception('Impossible de récupérer cet utilisateur.');
    }

    $user = $response->json('user');

    $this->resolvedUsersCache[$userId] = $user;

    return $user;
}

    public function StableresolveUser(?int $userId): ?array
    {
        if (!$userId) {
            return null;
        }

        $response = Http::acceptJson()->get(
            config("services.user_service.base_url") . "/{$userId}"
        );

        if (!$response->ok()) {
            throw new Exception(json_encode('$response->body()'), 1);
            return null;
        }

        return $response->json()["user"];
    }

    public function resolveUsers(array $userIds): array
{
    $userIds = array_values(array_unique(
        array_filter(array_map('intval', $userIds))
    ));

    sort($userIds);

    if (empty($userIds)) {
        return [];
    }

    $cacheKey = implode(':', $userIds);

    if (array_key_exists($cacheKey, $this->resolvedUsersBatchCache)) {
    return $this->resolvedUsersBatchCache[$cacheKey];
    }

    $response = Http::acceptJson()
        ->withToken(request()->bearerToken())
        ->post(
            config('services.user_service.base_url') . '/batch',
            [
                'user_ids' => $userIds,
            ]
        );

    if (!$response->successful()) {
        Log::error('Workflow: échec récupération utilisateurs par IDs', [
            'user_ids' => $userIds,
            'status' => $response->status(),
            'response' => $response->body(),
        ]);

        throw new Exception(
            'Impossible de récupérer les utilisateurs.'
        );
    }

    $users = $response->json('users') ?? [];

    $this->resolvedUsersBatchCache[$cacheKey] = $users;

    return $users;
}

    public function StableresolveUsers(array $userIds): array
    {
        if (empty($userIds)) {
            return [];
        }

        $response = Http::acceptJson()->post(
            config("services.user_service.base_url") . "/batch",
            [
                "user_ids" => array_values(array_unique($userIds)),
            ]
        );

        if (!$response->ok()) {
            return [];
        }

        return $response->json()["users"] ?? [];
    }

    /**
     * Résout les utilisateurs à partir d'une liste de rôles
     *
     * @param array $roleIds
     * @return array
     */

    public function resolveUsersByRoles(array $roleIds): array
{
    $roleIds = array_values(array_unique(
        array_filter(array_map('intval', $roleIds))
    ));

    sort($roleIds);

    if (empty($roleIds)) {
        return [];
    }

    $cacheKey = implode(':', $roleIds);

    if (array_key_exists($cacheKey, $this->resolvedUsersByRolesCache)) {
        return $this->resolvedUsersByRolesCache[$cacheKey];
    }

    $response = Http::acceptJson()
        ->withToken(request()->bearerToken())
        ->timeout(15)
        ->post(
            config('services.user_service.base_url') . '/users/by-roles',
            [
                'roles' => $roleIds,
                'group_by_role' => true,
            ]
        );

    if (!$response->successful()) {
        Log::error('Workflow: échec récupération utilisateurs par rôles', [
            'role_ids' => $roleIds,
            'status' => $response->status(),
            'response' => $response->body(),
        ]);

        throw new Exception(
            'Impossible de récupérer les utilisateurs par rôles.'
        );
    }

    $users = $response->json('data') ?? [];

    $this->resolvedUsersByRolesCache[$cacheKey] = $users;

    return $users;
}

    public function StableresolveUsersByRoles(array $roleIds): array
    {
        if (empty($roleIds)) {
            return [];
        }

        $users = [];

        foreach ($roleIds as $roleId) {
            $response = Http::acceptJson()->get(
                config("services.user_service.base_url") . "/by-role/{$roleId}"
            );

            if (!$response->ok()) {
                continue;
            }

            $data = $response->json();

            
            

            /**
             * Structure attendue :
             * [
             *   "success" => true,
             *   "data" => [...]
             * ]
             */

            if (!isset($data["data"])) {
                continue;
            }

            $users[$roleId] = $data["data"];
        }

        return $users;
    }

    /**
     * Retourne les users groupés par rôle
     *
     * [
     *   role_id => [users]
     * ]
     */
    public function resolveUsersGroupedByRoles(array $roleIds): array
    {
        $users = $this->resolveUsersByRoles($roleIds);

        return collect($users)
            ->groupBy("role_id")
            ->toArray();
    }

    public function resolveExceptionalApprovers(int $employeeId): array
{
    if (array_key_exists($employeeId, $this->exceptionalApproversCache)) {
        return $this->exceptionalApproversCache[$employeeId];
    }

    $approvers = $this->effectiveResponsibilityService
        ->getEmployeesWithResponsibility(
            'APPROVAL_EXCEPTION',
            $employeeId
        );

    $this->exceptionalApproversCache[$employeeId] = $approvers;

    return $approvers;
}

    public function StableresolveExceptionalApprovers(
    int $employeeId
): array {
    return $this->effectiveResponsibilityService
        ->getEmployeesWithResponsibility(
            "APPROVAL_EXCEPTION",$employeeId
        );
}
public function formatExceptionalApprovers(
    array $exceptionalApprovers
): array {

    $assignments = [];
    $roleIds = [];

    foreach ($exceptionalApprovers as $approver) {

        $userId = $approver["user_id"] ?? null;

        $employeeId = $approver["employee_id"] ?? null;

        $roleId = data_get(
            $approver,
            "position.role_id"
        );

        if (!$userId || !$roleId) {
            continue;
        }

        $roleId = (int) $roleId;

        $assignments[] = [
            "user_id" => (int) $userId,

            "employee_id" => $employeeId
                ? (int) $employeeId
                : null,

            "role_id" => $roleId,
        ];

        $roleIds[] = $roleId;
    }

    return [
        "role_ids" => array_values(
            array_unique($roleIds)
        ),

        "assignments" => $assignments,
    ];
}
}
