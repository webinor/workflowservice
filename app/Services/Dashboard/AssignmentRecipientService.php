<?php

namespace App\Services\Dashboard;


use App\Models\WorkflowInstanceStep;
use App\Models\WorkflowStep;
use App\Services\Workflow\WorkflowDynamicResolverService;
use App\Services\Workflow\WorkflowStepAssignmentResolver;
use Illuminate\Support\Collection;

class AssignmentRecipientService
{
    protected $assignmentResolver;
    protected $workflowDynamicResolver;

    public function __construct(
        WorkflowStepAssignmentResolver $assignmentResolver,
        WorkflowDynamicResolverService $workflowDynamicResolver
    ) {
        $this->assignmentResolver = $assignmentResolver;
        $this->workflowDynamicResolver = $workflowDynamicResolver;
    }

    /**
     * Vérifie si l'utilisateur est destinataire d'au moins
     * une affectation de l'étape.
     *
     * La résolution dynamique est exécutée une seule fois
     * pour l'ensemble des affectations.
     */
    public function isStepRecipient(
        WorkflowStep $workflowStep,
        WorkflowInstanceStep $instanceStep,
        $assignments,
        int $connectedUserId,
        array $documentData = []
    ): bool {
        $assignments = collect($assignments);

        if ($assignments->isEmpty()) {
            return false;
        }

        /*
         * 1. Affectations nominatives :
         * aucune résolution dynamique nécessaire.
         */
        $hasDirectAssignment = $assignments->contains(function ($assignment) use ($connectedUserId) {
            return !is_null($assignment->assigned_user_id)
                && (int) $assignment->assigned_user_id === $connectedUserId;
        });

        if ($hasDirectAssignment) {
            return true;
        }

        /*
         * 2. On conserve uniquement les affectations
         * qui reposent sur un rôle.
         */
        $roleAssignments = $assignments->filter(function ($assignment) {
            return is_null($assignment->assigned_user_id)
                && !is_null($assignment->role_id);
        });

        if ($roleAssignments->isEmpty()) {
            return false;
        }

        /*
         * 3. Résolution exécutée une seule fois pour l'étape.
         */
        $connectedUser = request()->get('user', []);

        $resolvedUsers = $this->assignmentResolver->resolve(
            $workflowStep,
            $connectedUser,
            $this->workflowDynamicResolver,
            $documentData
        );

        /*
         * 4. Vérification des utilisateurs explicitement résolus.
         */
        $resolvedUserIds = collect($resolvedUsers['assignments'] ?? [])
            ->pluck('user_id')
            ->filter()
            ->map(function ($id) {
                return (int) $id;
            });

        if ($resolvedUserIds->contains($connectedUserId)) {
            return true;
        }

        /*
         * 5. Vérification des rôles résolus.
         */
        $resolvedRoleIds = collect($resolvedUsers['roles_ids'] ?? [])
            ->map(function ($id) {
                return (int) $id;
            });

        return $roleAssignments->contains(function ($assignment) use ($resolvedRoleIds) {
            return $resolvedRoleIds->contains(
                (int) $assignment->role_id
            );
        });
    }

    /**
     * Compatibilité avec les anciens appels.
     */
    public function isRecipient(
        WorkflowStep $workflowStep,
        WorkflowInstanceStep $instanceStep,
        $assignment,
        int $connectedUserId,
        array $documentData = []
    ): bool {
        return $this->isStepRecipient(
            $workflowStep,
            $instanceStep,
            collect([$assignment]),
            $connectedUserId,
            $documentData
        );
    }
}