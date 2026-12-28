<?php

namespace App\Services\Document;

use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class DocumentServiceClient
{
    protected string $baseUrl;

    public function __construct()
    {
        $this->baseUrl = rtrim(
            env("DOCUMENT_SERVICE_URL"),
            "/"
        );
    }

    /**
     * =========================================
     * Génération documents mission
     * =========================================
     */
    public function generateMissionDocuments(
        $documentUuid,
        int $instanceId,
        string $context
    ) {
        $response = Http::withToken(request()->bearerToken())
            ->acceptJson()
            ->post(
                config("services.document_service.base_url") .
                    "/missions/generate",
                [
                    "document_uuid" => $documentUuid,
                    "instance_id" => $instanceId,
                    "context" => $context ?? "logistics_validation",
                ]
            );

        if (!$response->successful()) {
            throw new Exception(
                "DocumentService error: " . $response->body()
            );
        }

        return $response->json();
    }

    /**
     * =========================================
     * Déduction des jours de congé
     * =========================================
     */
    public function deductLeaveDays(
        $documentUuid,
        int $instanceId,
        string $context = 'workflow_validation'
    ) {
        $response = Http::withToken(request()->bearerToken())
            ->acceptJson()
            ->post(
                config('services.document_service.base_url') .
                    '/leave-balances/deduct',
                [
                    'document_uuid' => $documentUuid,
                    'instance_id' => $instanceId,
                    'context' => $context,
                ]
            );

        if (!$response->successful()) {
            throw new Exception(
                'DocumentService error: ' . $response->body()
            );
        }

        return $response->json();
    }

    /**
     * =========================================
     * Génération documents congé
     * =========================================
     */
    public function generateLeaveDocuments(
        string $documentUuid,
        int $instanceId,
        array $config
    ) {
        $response = Http::withToken(request()->bearerToken())
            ->acceptJson()
            ->post(
                config('services.document_service.base_url') .
                    '/leave/generate',
                [
                    'document_uuid' => $documentUuid,
                    'instance_id' => $instanceId,
                    'config' => $config,
                ]
            );

        if (!$response->successful()) {
            throw new Exception(
                'DocumentService error: ' . $response->body()
            );
        }

        return $response->json();
    }

    /**
     * =========================================
     * Récupérer un document
     * =========================================
     */
    public function getDocument(string $documentUuid): array
    {
        $response = Http::withToken(request()->bearerToken())
            ->acceptJson()
            ->get(
                config("services.document_service.base_url") .
                    "/{$documentUuid}"
            );

        if (!$response->successful()) {
            throw new Exception(
                "DocumentService error: " . $response->body()
            );
        }

        return $response->json();
    }

    /**
     * =========================================
     * Apposer les signatures sur les pièces
     * justificatives d'une fiche de régularisation
     * =========================================
     */
    public function applyRegularizationSupportingDocumentSignatures(
        string $documentUuid,
        array $document
    ) {

        // throw new Exception(json_encode($document["document_type"]['slug']), 1);


        $signatureType = $document["document_type"]['slug'] == "achat" ? "SUPPLIER_QUOTE" : "RECEIPT";
        //"fiche-a-regulariser"
        $response = Http::withToken(request()->bearerToken())
            ->acceptJson()
            ->post(
                config("services.document_service.base_url") .
                    "/{$documentUuid}/regularization/supporting-documents/apply-signatures"
            ,["signatureType" => $signatureType]);

        if (!$response->successful()) {
            throw new Exception(
                "DocumentService error: " . $response->body()
            );
        }

        // throw new Exception(json_encode($response->json()), 1);
        

        return $response->json();
    }

    /**
     * =========================================
     * Récupérer les types de documents
     * =========================================
     */
    public function getDocumentTypesByIds(
        array $documentUuids,
        ?string $token = null
    ): array {
        $url = config("services.document_service.base_url");

        $http = Http::timeout(120)
            ->acceptJson();

        if ($token) {

            $http = $http->withHeaders([
                'X-Service-Token' => $token,
            ]);

        } else {

            $http = $http->withToken(
                request()->bearerToken()
            );
        }

        $response = $http->post(
            "{$url}/types-by-ids",
            [
                "ids" => $documentUuids,
                "forVisibility" => true,
            ]
        );

        if (!$response->ok()) {
            throw new Exception(
                "Document service error : " .
                $response->body()
            );
        }

        return $response->json("data") ?? [];
    }

    public function exportExcel(
    array $documentIds,
    string $documentType,
    array $columns,
    array $workflowMetadata,
    Request $request
) {
    $response = Http::withToken(
        $request->bearerToken()
    )
        ->acceptJson()
        ->post(
            config('services.document_service.base_url')
            . '/export/excel',
            [
                'document_ids' => $documentIds,
                'document_type' => $documentType,
                'columns' => $columns,
                'workflow_metadata' => $workflowMetadata,
            ]
        );

    if (!$response->successful()) {
        throw new \Exception(
            $response->body(),
            $response->status()
        );
    }

    return $response;
}

/**
 * =========================================
 * Récupérer les documents dont l'utilisateur
 * est propriétaire ou bénéficiaire
 * =========================================
 */
public function getOwnedOrBeneficiaryDocuments(
    int $userId,
    ?int $employeeId = null
): array {

    $url = config('services.document_service.base_url')
        . '/documents/owned-or-beneficiary';

    $response = Http::withToken(request()->bearerToken())
        ->acceptJson()
        ->asJson()
        ->timeout(60)
        ->post($url, [
            'user_id' => $userId,
            'employee_id' => $employeeId,
        ]);

    if (!$response->successful()) {
        throw new Exception(
            'DocumentService error: ' . $response->body(),
            $response->status()
        );
    }

    return $response->json('data') ?? [];
}



public function fetchDocuments(
    $documentIds,
    array $documentTypes,
    ?array $filters,
    Request $request,
    bool $isStat = false,
    bool $shouldEnrich = true,
    bool $shouldEnrichBatch = false
): array {

    $ids = $documentIds instanceof \Illuminate\Support\Collection
        ? $documentIds->all()
        : (array) $documentIds;

    $url = config("services.document_service.base_url") . "/by-ids";

    $queryParams = [
        "ids" => $ids,
        "documentTypes" => $documentTypes,
        "filters" => $filters,
        "shouldEnrich" => $shouldEnrich,
        "shouldEnrichBatch" => $shouldEnrichBatch,
        "isStat" => $isStat,
    ];

    $response = Http::withToken($request->bearerToken())
        ->acceptJson()
        ->asJson()
        ->timeout(240)
        ->post($url, $queryParams);

    $decodedResponse = $response->json();

    // logger()->info('DOCUMENT SERVICE - RESPONSE STRUCTURE', [
    //     'status' => $response->status(),
    //     'response_type' => get_debug_type($decodedResponse),
    //     'items_count' => is_array($decodedResponse)
    //         ? count($decodedResponse)
    //         : 0,
    //     'first_item_keys' => isset($decodedResponse[0])
    //         && is_array($decodedResponse[0])
    //             ? array_keys($decodedResponse[0])
    //             : [],
    // ]);

    if ($response->ok()) {
        return $decodedResponse;
    }

    throw new Exception(
        json_encode($response->body()),
        1
    );
}


public function StablefetchDocuments(
    $documentIds,
    array $documentTypes,
    ?array $filters,
    Request $request,
    bool $isStat = false,
    bool $shouldEnrich = true
    ): array {

            // Début de la mesure globale de la méthode.
           

            // $ids = $documentIds->toArray();
            $ids = $documentIds instanceof \Illuminate\Support\Collection
            ? $documentIds->all()
            : (array) $documentIds;

            $url = config("services.document_service.base_url") . "/by-ids";

            $queryParams = [
                "ids" => $ids,
                "documentTypes" => $documentTypes,
                "filters" => $filters,
                "shouldEnrich" => $shouldEnrich,
                "shouldEnrichBatch" => true,
                "isStat" => $isStat,
            ];


            /*
            * Étape 1 : mesurer l'appel HTTP.
            *
            * Cette durée comprend notamment l'envoi de la requête,
            * le traitement côté serveur et la réception de la réponse.
            */
         
            $response = Http::withToken($request->bearerToken())
                ->acceptJson()
                    ->asJson()
            ->timeout(240)
                // ->get($url, $queryParams);
                ->post($url, $queryParams);


            /*
            * Étape 2 : mesurer le décodage JSON.
            *
            * On décode la réponse une seule fois afin d'éviter
            * de répéter inutilement cet appel dans les logs et le retour.
            */

            $decodedResponse = $response->json();

            //  throw new Exception(json_encode($response->body()),  1);

//             logger()->info('DOCUMENT SERVICE - RESPONSE STRUCTURE', [
//     'status' => $response->status(),
//     'response_type' => get_debug_type($decodedResponse),
//     'first_item_keys' => isset($decodedResponse[0]) && is_array($decodedResponse[0])
//         ? array_keys($decodedResponse[0])
//         : [],
// ]);
       


            /*
            * Étape 4 : conserver le comportement existant.
            */
            if ($response->ok()) {
                return $decodedResponse;
            }

            throw new Exception(
                json_encode($response->body()),
                1
            );
}

   

}