<?php

namespace App\Services\DocumentWorkflow;

use App\Models\WorkflowStatusLabel;
use App\Services\Visibility\VisibilityPolicyResolver;
use Illuminate\Database\Eloquent\Builder;

class DocumentWorkflowQueryService
{
    private VisibilityPolicyResolver $visibilityPolicyResolver;

    public function __construct(
        VisibilityPolicyResolver $visibilityPolicyResolver
    ) {
        $this->visibilityPolicyResolver = $visibilityPolicyResolver;
    }

    /**
     * Construit la requête de base des étapes de workflow.
     */
    public function buildWorkflowQuery(string $validationContext): Builder
    {
        $query = \App\Models\WorkflowInstanceStep::query()->join(
            'workflow_instances',
            'workflow_instance_steps.workflow_instance_id',
            '=',
            'workflow_instances.id'
        );

        if ($validationContext === 'TO_VALIDATE') {
        }

        if ($validationContext === 'MY_DOCUMENTS') {
        }

        return $query;
    }

    /**
     * Récupère les identifiants des documents selon le contexte
     * et les filtres de visibilité.
     */
    public function getDocumentIds(
        array $filterContext,
        Builder $query,
        int $roleId,
        int $userId,
        string $validationContext,
        string $document_type,
        int $employeeId,
        array $responsibilities,
        array $filters = [],
        bool $applyStatusFilter = true,
        bool $applyRoleFilter = true
    ) {
        $statut = $filters['statut'] ?? null;

        /*
        |--------------------------------------------------------------------------
        | MY_DOCUMENTS
        |--------------------------------------------------------------------------
        */

        if ($validationContext === 'MY_DOCUMENTS') {

            if ($filterContext['context'] === 'PENDING') {

                /*
                 * Filtre par rôle.
                 */
                if ($applyRoleFilter) {
                    $query->whereHas('assignments', function ($q) use (
                        $roleId,
                        $statut
                    ) {
                        $q->where('role_id', $roleId)
                            ->where('decision', 'PENDING');
                    });
                }

                /*
                 * Filtre par statut.
                 */
                if ($applyStatusFilter && !empty($statut)) {
                    $query->where(function ($q) use ($roleId, $statut) {
                        $q->whereHas('assignments', function ($a) use (
                            $roleId,
                            $statut
                        ) {
                            $a->where('role_id', $roleId)
                                ->where('decision', 'PENDING');
                        })->where('status', 'PENDING');
                    });
                }
            }

            if ($filterContext['context'] === 'IN_PROGRESS') {
                if ($applyStatusFilter && !empty($statut)) {
                    $query->whereHas('workflowInstance', function ($q) use (
                        $statut
                    ) {
                        $q->where('status', 'PENDING');
                    });
                }
            }

            if ($filterContext['context'] === 'COMPLETE') {
                $query->whereHas('workflowInstance', function ($q) use (
                    $statut
                ) {
                    $q->where('status', $statut);
                });
            }
        }

        /*
        |--------------------------------------------------------------------------
        | TO_VALIDATE
        |--------------------------------------------------------------------------
        */

        if ($validationContext === 'TO_VALIDATE') {

            $policy = $this->visibilityPolicyResolver->resolve(
                $document_type
            );

            $query = $policy->apply(
                $query,
                $roleId,
                $userId,
                $employeeId,
                $responsibilities
            );

            if ($filterContext['context'] === 'PENDING') {

                /*
                 * Filtre par rôle.
                 */
                if ($applyRoleFilter) {
                    $query
                        ->where(
                            'workflow_instance_steps.status',
                            'PENDING'
                        )
                        ->whereHas('assignments', function ($q) use (
                            $roleId,
                            $statut
                        ) {
                            $q->where('role_id', $roleId)
                                ->where('decision', 'PENDING');
                        });
                }
            }

            if ($filterContext['context'] === 'IN_PROGRESS') {
                if ($applyStatusFilter && !empty($statut)) {
                    $query->whereHas('workflowInstance', function ($q) use (
                        $statut
                    ) {
                        $q->where('status', 'PENDING');
                    });
                }
            }

            if ($filterContext['context'] === 'PAID_WAITING_CLOSURE') {

                if ($applyStatusFilter && !empty($statut)) {

                    $statusLabel = WorkflowStatusLabel::whereCode(
                        $statut
                    )->first();

                    $query->where(
                        'workflow_instance_steps.workflow_status_label_id',
                        $statusLabel->id
                    );

                    $query->whereHas('workflowInstance', function ($q) use (
                        $statut
                    ) {
                        $q->where('status', 'PENDING');
                    });
                }
            }

            if ($filterContext['context'] === 'COMPLETE') {
                $query->whereHas('workflowInstance', function ($q) use (
                    $statut
                ) {
                    $q->where('status', $statut);
                });
            }

            if ($filterContext['context'] === 'ALL_DOCUMENTS') {
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Résultat
        |--------------------------------------------------------------------------
        */

        return $query
            ->select([
                'workflow_instances.document_id',
                'workflow_instances.document_uuid',
            ])
            ->distinct()
            ->get();
    }
}
