<?php

namespace App\Services\Workflow;

use App\Models\Signature;
use App\Models\WorkflowInstance;
use Exception;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class WorkflowDocumentDataService
{
    /**
     * Récupération et préparation des données d'un document.
     *
     * @param WorkflowInstance $instance
     * @param string|null $token
     * @param array $user
     * @return array
     *
     * @throws Exception
     */
 
public function getDocumentData(
    WorkflowInstance $instance,
    ?string $token,
    array $user = []
): array {

    $documentData = $this->fetchDocument(
        $instance,
        $token,
        false
    );

    return $this->prepareDocumentData($documentData, $user);
}


/**
 * Récupération des données d'un document pour une tâche en attente.
 *
 * Retourne null si le document n'existe plus.
 *
 * @throws Exception
 */
public function getDocumentDataForPendingTask(
    WorkflowInstance $instance,
    ?string $token,
    array $user = []
): ?array {

    $documentData = $this->fetchDocument(
        $instance,
        $token,
        true
    );

    if ($documentData === null) {
        return null;
    }

    return $this->prepareDocumentData($documentData, $user);
}


/**
 * Récupération HTTP du document.
 *
 * @throws Exception
 */
protected function fetchDocument(
    WorkflowInstance $instance,
    ?string $token,
    bool $ignoreNotFound = false
): ?array {

    $traceId = (string) Str::uuid();

    $baseUrl = rtrim(
        config("services.document_service.base_url"),
        '/'
    );

    try {

        $response = Http::withToken($token)
            ->acceptJson()
             ->retry(3, 200)
    //  function ($exception, $request) {

    //     // Ne pas réessayer si le document n'existe pas.
    //     if (
    //         $exception instanceof \Illuminate\Http\Client\RequestException
    //         && $exception->response
    //         && $exception->response->status() === 404
    //     ) {
    //         return false;
    //     }

    //     return true;
    // }, false)
            ->get($baseUrl . "/" . $instance->document_uuid);

    } catch (RequestException $e) {

    if (
        $e->response
        && $e->response->status() === 404
        && $ignoreNotFound
    ) {
        return null;
    }

    Log::error("Workflow: erreur communication Document Service", [
        "trace_id" => $traceId,
        "workflow_instance_id" => $instance->id,
        "document_uuid" => $instance->document_uuid,
        "error" => $e->getMessage(),
    ]);

    throw new Exception(
        "Impossible de communiquer avec le service Document."
    );

} catch (\Throwable $e) {

    Log::error("Workflow: erreur communication Document Service", [
        "trace_id" => $traceId,
        "workflow_instance_id" => $instance->id,
        "document_uuid" => $instance->document_uuid,
        "error" => $e->getMessage(),
    ]);

    throw new Exception(
        "Impossible de communiquer avec le service Document."
    );
}

    if (!$response->successful()) {

        Log::error("Workflow: échec récupération document", [
            "trace_id" => $traceId,
            "status" => $response->status(),
            "document_uuid" => $instance->document_uuid,
            "response_body" => $response->body(),
        ]);

        throw new Exception(
            "Impossible de récupérer le document (service error {$response->status()})."
        );
    }

    $documentData = $response->json();

    if (
        !is_array($documentData)
        || !isset($documentData["id"])
    ) {

        throw new Exception(
            "Les données retournées par le service Document sont invalides."
        );
    }

    return $documentData;
}


/**
 * Préparation commune des données du document.
 */
protected function prepareDocumentData(
    array $documentData,
    array $user = []
): array {

    $documentId = $documentData["id"];

    $documentData["signatures"] = $this->getSignatures($documentId);

    $roles = collect($user["roles"] ?? [])
        ->pluck("id")
        ->filter()
        ->unique()
        ->values()
        ->toArray();

    $permissions = collect($user["effective_permissions"] ?? [])
        ->map(function ($permission) {

            if (is_array($permission)) {
                return $permission["id"]
                    ?? $permission["name"]
                    ?? null;
            }

            return $permission;
        })
        ->filter()
        ->unique()
        ->values()
        ->toArray();

    $documentData["user"] = [
        "id" => $user["id"] ?? null,
        "roles" => $roles,
        "permissions" => $permissions,
    ];

    return $documentData;
}

    /**
     * Récupère les signatures associées à un document.
     */
    protected function getSignatures($documentId): array
    {
        return Signature::query()
            ->where("document_id", $documentId)
            ->with("signatureType")
            ->get()
            ->map(function ($signature) {

                $signatureType = $signature->signatureType;

                return [
                    "signature_type_id" => $signatureType
                        ? $signatureType->id
                        : null,

                    "type" => $signatureType
                        ? $signatureType->code
                        : "--",

                    "label" => $signatureType
                        ? $signatureType->name
                        : "--",

                    "user_id" => $signature->user_id,

                    "signed_at" => $signature->signed_at,
                ];
            })
            ->toArray();
    }
}