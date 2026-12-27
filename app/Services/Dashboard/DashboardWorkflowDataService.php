<?php

namespace App\Services\Dashboard;

use App\Models\DocumentTypeWorkflow;
use App\Services\HttpClientService;

class DashboardWorkflowDataService
{
    public function formatTasks($tasks)
    {
        if ($tasks->isEmpty()) {
            return collect();
        }

        // 1. Récupération des workflow IDs
        $workflowIds = $tasks
            ->pluck('workflowStep.workflow_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($workflowIds)) {
            return collect();
        }

        // 2. Correspondance Workflow -> Document Type
        $mapping = DocumentTypeWorkflow::query()
            ->whereIn('workflow_id', $workflowIds)
            ->get()
            ->groupBy('workflow_id');

        // 3. Récupération des document type IDs
        $documentTypeIds = $mapping
            ->flatten()
            ->pluck('document_type_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($documentTypeIds)) {
            return collect();
        }

        // 4. Récupération des types auprès du Document Service
        $client = HttpClientService::service('document');

        $response = $client->get(
            'documentTypes',
            [
                'ids' => $documentTypeIds,
            ]
        );

        $documentTypes = collect(
            $response['data']['data'] ?? []
        )->keyBy('id');

        // 5. Regroupement des tâches par type de document
        return $tasks
            ->groupBy(function ($step) use ($mapping) {

                $workflowId = $step->workflowStep->workflow_id;

                return optional(
                    $mapping->get($workflowId, collect())->first()
                )->document_type_id;
            })
            ->map(function ($steps, $typeId) use ($documentTypes) {

                $documentType = $documentTypes->get($typeId);

                if (!$documentType) {
                    return null;
                }

                return [
                    'document_type' => $documentType,
                    // 'count' => $steps->count(),
                    'count' => $steps
    ->pluck('workflowInstance.document_uuid')
    ->filter()
    ->unique()
    ->count(),
                ];
            })
            ->filter()
            ->values();
    }
}