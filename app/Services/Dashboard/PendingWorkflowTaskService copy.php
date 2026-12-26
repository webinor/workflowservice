<?php

namespace App\Services\Dashboard;

use App\Models\WorkflowInstanceStep;

class PendingWorkflowTaskService
{
    public function OldgetPendingTasks(
        int $userId,
        array $roles
    ) {
        return WorkflowInstanceStep::query()
            ->where('status', 'PENDING')
            ->whereHas('assignments', function ($query) use ($userId, $roles) {
                $query->where('decision', 'PENDING')
                    ->where(function ($sub) use ($userId, $roles) {

                        // Assignation nominative
                        $sub->where('assigned_user_id', $userId);

                        // Assignation basée sur un rôle
                        if (!empty($roles)) {
                            $sub->orWhereIn('role_id', $roles);
                        }
                    });
            })
            ->with([
                'workflowStep.workflow',
                'workflowInstance',
                'assignments' => function ($query) use ($userId, $roles) {
                    $query->where('decision', 'PENDING')
                        ->where(function ($sub) use ($userId, $roles) {
                            $sub->where('assigned_user_id', $userId);

                            if (!empty($roles)) {
                                $sub->orWhereIn('role_id', $roles);
                            }
                        })
                        ->select([
                            'id',
                            'instance_step_id',
                            'user_id',
                            'assigned_user_id',
                            'role_id',
                            'source_type',
                            'source_value',
                            'decision',
                        ]);
                },
            ])
            ->get();
    }
}