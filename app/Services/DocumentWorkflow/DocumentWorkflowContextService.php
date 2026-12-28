<?php

namespace App\Services\DocumentWorkflow;

use App\Services\DepartmentContextService;
use App\Services\EffectiveResponsibilityService;

class DocumentWorkflowContextService
{
    protected EffectiveResponsibilityService $effectiveResponsibilityService;

    protected DepartmentContextService $departmentContextService;

    public function __construct(
        EffectiveResponsibilityService $effectiveResponsibilityService,
        DepartmentContextService $departmentContextService
    ) {
        $this->effectiveResponsibilityService = $effectiveResponsibilityService;
        $this->departmentContextService = $departmentContextService;
    }

    /**
     * Récupère le contexte complet de l'employé.
     */
    public function getEmployeeContext(int $employeeId): array
    {
        return $this->effectiveResponsibilityService
            ->getContext($employeeId);
    }

    /**
     * Récupère le contexte utilisateur associé à l'employé.
     */
    public function getUserContext(int $employeeId): array
    {
        return $this->effectiveResponsibilityService
            ->getUserContext($employeeId);
    }

    /**
     * Récupère les responsabilités effectives de l'employé.
     */
    public function getResponsibilities(
        int $employeeId,
        $employeeContext = null
    ): array {
        return $this->effectiveResponsibilityService
            ->getForEmployee($employeeId, $employeeContext);
    }

    /**
     * Indique si chaque employé appartient au même département
     * que le département courant.
     */
    public function getSameDepartmentMap(
        array $employeeIds,
        int $currentDepartmentId
    ): array {
        $employeeIds = array_values(array_unique(
            array_filter($employeeIds)
        ));

        if (empty($employeeIds)) {
            return [];
        }

        $contexts = $this->departmentContextService
            ->getEmployeeContextMap($employeeIds);

        $result = [];

        foreach ($contexts as $employeeId => $context) {
            $departmentId = data_get(
                $context,
                'active_position.department_id'
            );

            $result[$employeeId] =
                $departmentId !== null &&
                (int) $departmentId === (int) $currentDepartmentId;
        }

        return $result;
    }
}
