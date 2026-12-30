<?php
namespace App\Services;

use App\Enums\NotificationPolicy;
use App\Models\DocumentTypeWorkflow;
use App\Models\WorkflowInstance;
use App\Models\WorkflowInstanceStep;
use App\Models\WorkflowInstanceStepAssignment;
use App\Models\WorkflowStatusHistory;
use App\Models\WorkflowStatusLabel;
use App\Services\ResolveDepartmentValidator;
use App\Services\ResponsibilityService;
use App\Services\Workflow\WorkflowDynamicResolverService;
use App\Services\Workflow\WorkflowInstanceResolverService;
use App\Services\Workflow\WorkflowStepAssignmentResolver;
use App\Services\WorkflowNotificationMessageRegistry;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class WorkflowInstanceService
{
    use ResolveDepartmentValidator;

    protected WorkflowInstanceResolverService $resolver;
    protected ResponsibilityService $responsibilityService;

    protected WorkflowStepAssignmentResolver $assignmentResolver;

    protected WorkflowDynamicResolverService $dynamicResolver;


    public function __construct(
        WorkflowInstanceResolverService $workflowInstanceResolverService,
        ResponsibilityService $responsibilityService,
         WorkflowStepAssignmentResolver $assignmentResolver,
         WorkflowDynamicResolverService $dynamicResolver

    ) {
        $this->resolver = $workflowInstanceResolverService;
        $this->responsibilityService = $responsibilityService;
        $this->assignmentResolver = $assignmentResolver;
        $this->dynamicResolver = $dynamicResolver;


    }

    /**
 * Récupère la date et l'heure de clôture du workflow.
 *
 * La clôture est déterminée par l'étape dont la définition
 * possède is_archived_step = true.
 *
 * @param WorkflowInstance $instance
 *
 * @return string|null Date de clôture ou null si le workflow
 *                     n'a pas encore été clôturé.
 */
public function getWorkflowClosedAt(
    WorkflowInstance $instance
): ?string {

    /*
    |--------------------------------------------------------------------------
    | 1. Récupérer l'étape de clôture de l'instance
    |--------------------------------------------------------------------------
    |
    | workflowStep correspond à la définition de l'étape.
    | is_archived_step indique qu'il s'agit de l'étape d'archivage.
    |
    */

    $archiveStep = $instance->instance_steps()
        ->whereHas('workflowStep', function ($query) {
            $query->where('is_archived_step', true);
        })
        ->where('status', 'COMPLETE')
        ->orderByDesc('position')
        ->first();

    /*
    |--------------------------------------------------------------------------
    | 2. Vérifier que l'étape a été exécutée
    |--------------------------------------------------------------------------
    */

    if (!$archiveStep || !$archiveStep->executed_at) {
        return null;
    }

    /*
    |--------------------------------------------------------------------------
    | 3. Retourner la date et l'heure de clôture
    |--------------------------------------------------------------------------
    */

     // executed_at peut être une chaîne ou une instance Carbon.
    return Carbon::parse($archiveStep->executed_at)->toDateTimeString();
    return $archiveStep->executed_at->toDateTimeString();
}

 /**
     * Récupère les identifiants des documents clôturés pendant une période.
     *
     * La clôture est déterminée par la dernière étape terminée dont
     * la définition possède is_archived_step = true.
     *
     * Optimisations :
     * - filtrage effectué directement en base de données ;
     * - aucune boucle sur les instances pour calculer leur date ;
     * - seuls les identifiants des documents sont retournés ;
     * - les bornes de dates permettent de conserver l'utilisation
     *   possible d'un index sur executed_at.
     *
     * @param string|null $dateStart Date de début au format YYYY-MM-DD.
     * @param string|null $dateEnd   Date de fin au format YYYY-MM-DD.
     *
     * @return Collection
     */
    public function getClosedDocumentIds(
        ?string $dateStart = null,
        ?string $dateEnd = null
    ): Collection {
        /*
         * 1. Trouver la dernière étape d'archivage terminée
         *    pour chaque instance de workflow.
         */
        $latestClosedSteps = DB::table(
            'workflow_instance_steps as wis2'
        )
            ->join(
                'workflow_steps as ws2',
                'ws2.id',
                '=',
                'wis2.workflow_step_id'
            )
            ->where('wis2.status', 'COMPLETE')
            ->whereNotNull('wis2.executed_at')
            ->where('ws2.is_archived_step', true)
            ->select('wis2.workflow_instance_id')
            ->selectRaw('MAX(wis2.position) AS closed_position')
            ->groupBy('wis2.workflow_instance_id');

        /*
         * 2. Récupérer uniquement les documents correspondant
         *    à cette dernière étape d'archivage.
         */
        $query = DB::table('workflow_instances as wi')
            ->joinSub(
                $latestClosedSteps,
                'latest_closed',
                function ($join) {
                    $join->on(
                        'latest_closed.workflow_instance_id',
                        '=',
                        'wi.id'
                    );
                }
            )
            ->join(
                'workflow_instance_steps as wis',
                function ($join) {
                    $join->on(
                        'wis.workflow_instance_id',
                        '=',
                        'wi.id'
                    )->on(
                        'wis.position',
                        '=',
                        'latest_closed.closed_position'
                    );
                }
            )
            ->join(
                'workflow_steps as ws',
                'ws.id',
                '=',
                'wis.workflow_step_id'
            )
            ->where('wis.status', 'COMPLETE')
            ->whereNotNull('wis.executed_at')
            ->where('ws.is_archived_step', true);

        /*
         * 3. Filtrer sur la date réelle de clôture.
         *
         * On utilise une borne de fin exclusive pour inclure
         * toute la journée de dateEnd, y compris ses dernières
         * fractions de seconde.
         */
        if ($dateStart !== null) {
            $startAt = Carbon::parse($dateStart)
                ->startOfDay()
                ->toDateTimeString();

            $query->where('wis.executed_at', '>=', $startAt);
        }

        if ($dateEnd !== null) {
            $endExclusive = Carbon::parse($dateEnd)
                ->addDay()
                ->startOfDay()
                ->toDateTimeString();

            $query->where('wis.executed_at', '<', $endExclusive);
        }

        /*
         * 4. Retourner une liste distincte d'identifiants.
         *
         * Le filtre porte sur la date de clôture de l'instance,
         * et non sur created_at ou updated_at du document.
         */
        return $query
            ->whereNotNull('wi.document_id')
            ->select('wi.document_id')
            ->distinct()
            ->orderBy('wi.document_id')
            ->pluck('wi.document_id')
            ->values();
    }

  

/**
 * Récupère les instances de workflow correspondant à plusieurs documents.
 *
 * Cette méthode est adaptée aux traitements batch entre microservices.
 *
 * @param array $documentIds
 * @return Collection
 */
public function getInstancesByDocumentIds(array $documentIds): Collection
{
    $documentIds = array_values(array_unique(array_filter(
        array_map('intval', $documentIds),
        function ($id) {
            return $id > 0;
        }
    )));

    if (empty($documentIds)) {
        return collect();
    }

    return DB::table('workflow_instances')
        ->whereIn('document_id', $documentIds)
        ->select([
            'id',
            'document_id',
            'document_uuid',
            'document_type_id',
            'document_type_relation_name',
            'status',
        ])
        ->orderBy('document_id')
        ->orderBy('id')
        ->get();
}




/**
 * Récupère les instances de workflow correspondant à plusieurs documents,
 * en conservant uniquement :
 *
 * - les instances dont le statut est COMPLETE ;
 * - les instances possédant une signature de régularisation
 *   (REGULARIZATION_ADVANCE ou REGULARIZATION_SETTLEMENT).
 *
 * Cette méthode est adaptée aux traitements batch entre microservices.
 *
 * @param array $documentIds
 * @return Collection
 */
public function getRelevantInstancesByDocumentIds(array $documentIds): Collection
{
    $documentIds = array_values(array_unique(array_filter(
        array_map('intval', $documentIds),
        function ($id) {
            return $id > 0;
        }
    )));

    if (empty($documentIds)) {
        return collect();
    }

    return DB::table('workflow_instances')
        ->whereIn('workflow_instances.document_id', $documentIds)
        ->where(function ($query) {
            // Cas 1 : le workflow est terminé.
            $query->where('workflow_instances.status', 'COMPLETE')

                // Cas 2 : le workflow possède une signature de régularisation.
                ->orWhereExists(function ($subQuery) {
                    $subQuery->select(DB::raw(1))
                        ->from('signatures')
                        ->join(
                            'signature_types',
                            'signature_types.id',
                            '=',
                            'signatures.signature_type_id'
                        )
                        ->whereColumn(
                            'signatures.document_id',
                            'workflow_instances.document_id'
                        )
                        ->whereIn('signature_types.code', [
                            // 'REGULARIZATION_ADVANCE',
                            'REGULARIZATION_SETTLEMENT',
                        ]);
                });
        })
        ->select([
            'workflow_instances.id',
            'workflow_instances.document_id',
            'workflow_instances.document_uuid',
            'workflow_instances.document_type_id',
            'workflow_instances.document_type_relation_name',
            'workflow_instances.status',
        ])
        ->orderBy('workflow_instances.document_id')
        ->orderBy('workflow_instances.id')
        ->get();
}

    public function resetStep(
    WorkflowInstanceStep $step
): void
{
    $step->update([
        'status' => 'PENDING',
        'executed_at' => null,
        // 'comments' => null,
    ]);
}

public function resetInstanceSteps(
    WorkflowInstance $instance,
    WorkflowInstanceStep $targetStep
): void
{
    WorkflowInstanceStep::where('workflow_instance_id', $instance->id)
        ->where('position', '>', $targetStep->position)
        ->each(function ($step) {

            $step->update([
                'status' => 'NOT_STARTED',
                'executed_at' => null,
                'comments' => null,
            ]);

            $this->resetAssignSteps($step);
        });
}

public function resetTargetStep(
    WorkflowInstanceStep $step
): void
{
    $step->update([
        'status' => 'PENDING',
        'executed_at' => null,
        'comments' => null,
        'workflow_status_label_id' => WorkflowStatusLabel::whereCode("RETURNED_FOR_MODIFICATION")->first()->id 

    ]);

    $this->resetAssignSteps($step);
}




private function resetAssignSteps(
    WorkflowInstanceStep $instanceStep
): void
{
    $data = $instanceStep->workflowStep->assignment_mode == "OWNER" && 
    !$instanceStep->workflowStep->is_regularization_start
    ? ['decision' => "PENDING" , 'decided_at'=>null] : 
    [
        'user_id'=> null,
        'decision' => "PENDING",
         'decided_at'=>null
    ];

    WorkflowInstanceStepAssignment::where(
        'instance_step_id',
        $instanceStep->id
    )
    ->update($data);
}

/**
 * Détermine les destinations de retour autorisées.
 *
 * Règles :
 *
 * 1. Si la phase de régularisation n'a pas encore été atteinte :
 *    retour uniquement à la première étape du workflow.
 *
 * 2. Si la phase de régularisation a été atteinte :
 *    retour vers les étapes COMPLETE de cette phase,
 *    antérieures à l'étape courante.
 *
 * Le début de la phase est déterminé par :
 * workflow_steps.is_regularization_start = true
 *
 * @param WorkflowInstance $instance
 * @param WorkflowInstanceStep $currentStep
 *
 * @return \Illuminate\Support\Collection
 */
public function OldgetAllowedReturnSteps(
    $instance,
    $currentStep
) {
    /*
     * Récupérer les étapes exécutées de cette instance
     * et charger leurs définitions.
     */
    $instanceSteps = $instance->instance_steps()
        ->with('workflowStep')
        ->orderBy('position', 'asc')
        ->get();

    /*
     * Identifier le début de la régularisation
     * à partir du flag de la définition de l'étape.
     */
    $regularizationStart = $instanceSteps->first(
        function ($instanceStep) {
            return $instanceStep->workflowStep
                && $instanceStep->workflowStep->is_regularization_start;
        }
    );

    /*
     * Identifier la première étape du workflow.
     */
    $firstInstanceStep = $instanceSteps->first(
        function ($instanceStep) {
            return (int) $instanceStep->position === 0;
        }
    );

    /*
     * Si aucune étape de début n'est disponible,
     * retourner une collection vide.
     */
    if (!$firstInstanceStep) {
        return collect();
    }

    /*
     * Si le début de la régularisation n'a pas encore
     * été atteint, le retour est limité à la soumission.
     */
    if (!$regularizationStart) {
        return collect([$firstInstanceStep]);
    }

    /*
     * Si l'étape courante précède le début de la
     * régularisation, seul le retour à la soumission
     * est autorisé.
     */
    if (
        (int) $currentStep->position
        < (int) $regularizationStart->position
    ) {
        return collect([$firstInstanceStep]);
    }

    /*
     * Dans la phase de régularisation :
     *
     * - conserver uniquement les étapes COMPLETE ;
     * - inclure l'étape de début de régularisation ;
     * - exclure l'étape courante ;
     * - conserver l'ordre du parcours.
     */
    return $instanceSteps
        ->filter(function ($step) use (
            $regularizationStart,
            $currentStep
        ) {
            return $step->status === 'COMPLETE'
                && (int) $step->position
                    >= (int) $regularizationStart->position
                && (int) $step->position
                    < (int) $currentStep->position;
        })
        ->sortBy('position')
        ->values();
}

/**
 * Détermine les destinations de retour autorisées.
 *
 * Règles :
 *
 * 1. Si aucune étape de régularisation n'existe :
 *    aucune destination personnalisée n'est proposée.
 *    Le retour sera effectué au début du workflow.
 *
 * 2. Si la régularisation n'a pas encore été atteinte :
 *    aucune destination personnalisée n'est proposée.
 *    Le retour sera effectué au début du workflow.
 *
 * 3. Si la régularisation a commencé :
 *    proposer les étapes COMPLETE de cette phase,
 *    antérieures à l'étape courante.
 *
 * Le début de la phase est déterminé par :
 * workflow_steps.is_regularization_start = true
 *
 * @param WorkflowInstance $instance
 * @param WorkflowInstanceStep $currentStep
 *
 * @return \Illuminate\Support\Collection
 */
public function getAllowedReturnSteps(
    $instance,
    $currentStep
) {
    /*
    |--------------------------------------------------------------------------
    | 1. Récupérer les étapes de l'instance
    |--------------------------------------------------------------------------
    */

    $instanceSteps = $instance->instance_steps()
        ->with('workflowStep')
        ->orderBy('position', 'asc')
        ->get();

    /*
    |--------------------------------------------------------------------------
    | 2. Identifier le début de la régularisation
    |--------------------------------------------------------------------------
    */

    $regularizationStart = $instanceSteps->first(
        function ($instanceStep) {
            return $instanceStep->workflowStep
                && $instanceStep->workflowStep->is_regularization_start;
        }
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Aucun début de régularisation défini
    |--------------------------------------------------------------------------
    |
    | Exemples :
    | - Papier taxi
    | - Notes de frais
    |
    | Le retour se fera au début du workflow.
    | Le frontend ne doit proposer aucune étape.
    |
    */

    if (!$regularizationStart) {
        return collect();
    }

    /*
    |--------------------------------------------------------------------------
    | 4. Vérifier si la régularisation a été atteinte
    |--------------------------------------------------------------------------
    |
    | Tant que l'étape courante précède le début de la régularisation,
    | le retour se fait automatiquement au début du workflow.
    |
    */

    if (
        (int) $currentStep->position
        < (int) $regularizationStart->position
    ) {
        return collect();
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Proposer les destinations autorisées
    |--------------------------------------------------------------------------
    |
    | Conditions :
    | - étape terminée (COMPLETE) ;
    | - position égale ou supérieure au début de la régularisation ;
    | - position strictement inférieure à celle de l'étape courante.
    |
    */

    return $instanceSteps
        ->filter(function ($step) use (
            $regularizationStart,
            $currentStep
        ) {
            return $step->status === 'COMPLETE'
                && (int) $step->position
                    >= (int) $regularizationStart->position
                && (int) $step->position
                    < (int) $currentStep->position;
        })
        ->sortBy('position')
        ->values();
}


public function isReturnedForModification(
    WorkflowInstance $instance
): bool
{
    $currentStep = $this->resolver->getCurrentStep($instance);

    if (!$currentStep) {
        return false;
    }

    if ($currentStep->position !== 0) {
        return false;
    }

    return WorkflowStatusHistory::where('model_id', $instance->id)
        ->where('model_type', WorkflowInstance::class)
        ->where('new_status', 'RETURNED_FOR_MODIFICATION')
        ->exists();
}
public function cancelable(WorkflowInstance $instance): bool
{
          $user = request()->get('user');

    // return
    $responsibilities =
    $user['employeeContext']['responsibilities'] ?? [];

    $isSuperAdmin = $this->responsibilityService->hasAnyCode(
    $responsibilities,
    [
        'SUPER_ADMIN',
        'DOCUMENT_ADMIN',
    ]
); 

    if ($isSuperAdmin) {
        
        return true;
    
    }

    // workflow déjà terminé
    if (in_array($instance->status, [
        'COMPLETE',
        'REJECTED',
        'CANCELLED',
    ])) {
        return false;
    }



    // throw new Exception(json_encode('$instance'), 1);


    // une validation (hors soumission) a déjà eu lieu
    if (
        $instance->instance_steps()
            ->where('position', '>', 0)
            ->where('status', 'COMPLETE')
            ->exists()
    ) {

        
        return false;
        
        
        }
        
        // throw new Exception("Error Processing Request", 1);
    

    return true;
}

public function cancel(
    WorkflowInstance $instance,
    int $userId,
    string $reason 
) {

    $instance->update([
        'status' => 'CANCELLED',
    ]);

    // return 
    // WorkflowStatusLabel::where(
    //     'code',
    //     'CANCELLED'
    // )->first();



    $instance->instance_steps()
        ->whereIn('status', [
            'PENDING',
            'NOT_STARTED'
        ])
        ->update([
            'status' => 'CANCELLED'
        ]);


    // WorkflowStatusHistory::create([
    //     'workflow_instance_id' => $instance->id,
    //     'action' => 'CANCELLED',
    //     'user_id' => $userId,
    //     'comment' => $reason,
    // ]);

    WorkflowStatusHistory::create([
         'model_id' => $instance->id,
            'model_type' => WorkflowInstance::class,
            'old_status' => 'PENDING',
            'new_status' => 'CANCELLED',
            'changed_by' => $userId,
            'comment' => $reason,
    ]);
    
}

protected function resolveNotificationUserIds(
    array $identifiers,
    string $policy,
    Request $request
): array {

    if (empty($identifiers)) {
        return [];
    }

    /*
    |--------------------------------------------------------------------------
    | USER
    |--------------------------------------------------------------------------
    | Les identifiants sont déjà des user_id.
    */

    if ($policy === "USER") {

        return collect($identifiers)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->toArray();
    }

    /*
    |--------------------------------------------------------------------------
    | ROLE
    |--------------------------------------------------------------------------
    | Les identifiants sont des role_id.
    |--------------------------------------------------------------------------
    */

    if ($policy === "ROLE") {

        $response = Http::acceptJson()
            ->withToken($request->bearerToken())
            ->post(
                config("services.user_service.base_url") .
                "/roles/users",
                [
                    "role_ids" => $identifiers,
                ]
            );

        if (!$response->successful()) {
            throw new Exception(
                json_encode($response->body()),
                $response->status()
            );
        }

        return collect(
            $response->json("data", [])
        )
            ->pluck("id")
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->toArray();
    }

    throw new Exception(
        "Politique de notification inconnue : {$policy}"
    );
}

protected function resolveNotificationTargets(
    array $targets,
    Request $request,
    array $documentData
): array {

    $roleIds = $targets['roles_ids'] ?? [];
    $assignments = $targets['assignments'] ?? [];

    /*
    |--------------------------------------------------------------------------
    | 1. Assignations utilisateur explicites
    |--------------------------------------------------------------------------
    */

    if (!empty($assignments)) {

        $userIds = collect($assignments)
            ->pluck('user_id')
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        return [
            'policy' => NotificationPolicy::USER,
            'user_ids' => $userIds,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | 2. Assignation par rôle
    |--------------------------------------------------------------------------
    */

    if (empty($roleIds)) {
        return [
            'policy' => NotificationPolicy::ROLE,
            'user_ids' => [],
        ];
    }

    $response = Http::acceptJson()
        ->withToken($request->bearerToken())
        ->post(
            config('services.user_service.base_url') . '/roles/users',
            [
                'role_ids' => $roleIds,
            ]
        );

    if (!$response->successful()) {
        throw new Exception(
            json_encode($response->body()),
            $response->status()
        );
    }

    $userIds = collect($response->json('data', []))
        ->pluck('id')
        ->filter()
        ->unique()
        ->values()
        ->toArray();

    return [
        'policy' => NotificationPolicy::ROLE,
        'user_ids' => $userIds,
    ];
}


public function notifyNextValidators(
    WorkflowInstanceStep $stepInstance,
    Request $request,
    array $targets,
    array $documentData
) {
    $workflowInstance = $stepInstance->workflowInstance;

    $documentId = $workflowInstance->document_uuid;
    $workflowId = $workflowInstance->workflow_id;

    /*
    |--------------------------------------------------------------------------
    | Déterminer les destinataires
    |--------------------------------------------------------------------------
    */

    $notificationTargets = $this->resolveNotificationTargets(
        $targets,
        $request,
        $documentData
    );

    // throw new Exception(json_encode($notificationTargets), 1);

    if (empty($notificationTargets["user_ids"])) {
        return;
    }

    $userIds = $notificationTargets["user_ids"];


    // throw new Exception(json_encode($userIds), 1);


    /*
    |--------------------------------------------------------------------------
    | Document type
    |--------------------------------------------------------------------------
    */

    $documentTypeWorkflow = DocumentTypeWorkflow::where(
        "workflow_id",
        $workflowId
    )->first();

    $documentTypeId = $documentTypeWorkflow
        ? $documentTypeWorkflow->document_type_id
        : null;

    /*
    |--------------------------------------------------------------------------
    | Récupérer le document
    |--------------------------------------------------------------------------
    */

    $response = Http::acceptJson()
        ->withToken($request->bearerToken())
        ->get(
            config("services.document_service.base_url") .
            "/{$documentId}"
        );

    if (!$response->successful()) {
        throw new Exception(
            json_encode($response->body()),
            $response->status()
        );
    }

    $documentData = $response->json();

    /*
    |--------------------------------------------------------------------------
    | Construire le message
    |--------------------------------------------------------------------------
    */

    $messageRegistry = new WorkflowNotificationMessageRegistry();

    $messageBuilder = $messageRegistry->resolve(
        $documentData["document_type"]["slug"]
    );

    if (!$messageBuilder) {
       
    return;
        
    }
        $payload = $messageBuilder->build($documentData);
        
    /*
    |--------------------------------------------------------------------------
    | Notification
    |--------------------------------------------------------------------------
    */

    $notifyResponse = Http::acceptJson()
        ->withToken($request->bearerToken())
        ->post(
            config("services.user_service.base_url") .
            "/notifications",
            [
                "user_ids" => $userIds,
                "payload" => $payload,
                "document_id" => $documentId,
                "document_type_id" => $documentTypeId,
            ]
        );

    if (!$notifyResponse->successful()) {
        throw new Exception(
            json_encode($notifyResponse->body()),
            $notifyResponse->status()
        );
    }
}

    



    

}
