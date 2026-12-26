<?php

namespace App\Services\Dashboard;

use App\Models\Signature;

class DashboardSignatureService
{
    public function getUserSignatures($actorType, $actorId)
    {
        return Signature::query()
            ->whereActorType($actorType)
            ->whereActorId($actorId)
            ->with('signatureType')
            ->get()
            ->map(function ($signature) {
                return [
                    'code' => optional($signature->signatureType)->code,
                    'signed' => true,
                    'signed_at' => $signature->signed_at,
                ];
            })
            ->values();
    }
}