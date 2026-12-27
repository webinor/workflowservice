<?php

namespace App\Services\Dashboard;

use App\Services\Document\DocumentServiceClient;
use Exception;

class DashboardDocumentFilterService
{
    protected $documentClient;

    public function __construct(DocumentServiceClient $documentClient)
    {
        $this->documentClient = $documentClient;
    }

    public function filterByCity($tasks, $city, $request)
    {
        if ($city !== 'YAOUNDE' || $tasks->isEmpty()) {
            return $tasks;
        }

        $documentIds = $tasks
            ->pluck('workflowInstance.document_id')
            ->filter()
            ->unique()
            ->values();

        if ($documentIds->isEmpty()) {
            return $tasks->values();
        }



        $documents = $this->documentClient->fetchDocuments(
            $documentIds,
            [],
            ['city' => $city],
            $request,
            false,
            false,
            false
        );

        

        $filteredDocumentIds = collect($documents)
            ->pluck('id')
            ->filter()
            ->unique()
            ->values();

        return $tasks->filter(function ($task) use ($filteredDocumentIds) {
            return $filteredDocumentIds->contains(
                optional($task->workflowInstance)->document_id
            );
        })->values();
    }
}