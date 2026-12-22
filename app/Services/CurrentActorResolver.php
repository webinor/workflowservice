<?php

namespace App\Services;

use Illuminate\Http\Request;
use InvalidArgumentException;

class CurrentActorResolver
{
    public function resolve(
        Request $request,
        array $documentData = [],
        ?array $systemActor = null
    ): array {

        $currentUser = $request->get('user');

        // CAS 1 : Action effectuée par un utilisateur connecté.
        if (is_array($currentUser) && !empty($currentUser)) {
            return $this->resolveUser($currentUser, $request, $documentData);
        }

        // CAS 2 : Action effectuée par un service applicatif.
        if ($systemActor !== null) {
            return $this->resolveSystemActor($systemActor);
        }

        throw new InvalidArgumentException(
            'Impossible d’identifier l’acteur de cette opération.'
        );
    }

    private function resolveUser(
        array $currentUser,
        Request $request,
        array $documentData
    ): array {

        $actorId = filter_var($currentUser['id'] ?? null, FILTER_VALIDATE_INT);
        $employeeId = filter_var($currentUser['employee_id'] ?? null, FILTER_VALIDATE_INT);
        $roleId = filter_var($currentUser['role_id'] ?? null, FILTER_VALIDATE_INT);

        if (!$actorId || $actorId <= 0) {
            throw new InvalidArgumentException('Identifiant utilisateur invalide.');
        }

        if (!$employeeId || $employeeId <= 0) {
            throw new InvalidArgumentException('Identifiant employé invalide.');
        }

        $employee = $currentUser['employee'] ?? [];

        $actorName = trim(
            ($employee['nom'] ?? '') . ' ' .
            ($employee['prenom'] ?? '')
        );

        if ($actorName === '') {
            $actorName = 'Acteur #' . $actorId;
        }

        $activePosition = $currentUser['employeeContext']['active_position'] ?? [];

        $actorRole = $currentUser['role_name'] ?? null;

        $jobTitle = $activePosition['display_job_title'] ?? null;
        $positionName = $activePosition['position']['name'] ?? null;

        $actorRole = !empty($jobTitle)
            ? $jobTitle
            : (!empty($positionName) ? $positionName : $actorRole);

        $actorType = $request->input('actor_type')
            ?? $documentData['actor_type']
            ?? null;

        if (!is_string($actorType) || trim($actorType) === '') {
            throw new InvalidArgumentException('Type de l’acteur manquant.');
        }

        return [
            'id' => $actorId,
            'employee_id' => $employeeId,
            'role_id' => $roleId ?: null,
            'name' => $actorName,
            'type' => trim($actorType),
            'role' => $actorRole,
            'department' => $activePosition['department']['name'] ?? null,
            'actor_source' => 'USER',
        ];
    }

    private function resolveSystemActor(array $systemActor): array
    {
        return [
            'id' => null,
            'employee_id' => null,
            'role_id' => null,
            'name' => $systemActor['name'],
            'type' => $systemActor['type'] ?? 'SYSTEM',
            'role' => $systemActor['role'] ?? 'Service applicatif',
            'department' => null,
            'actor_source' => 'SYSTEM',
        ];
    }
}