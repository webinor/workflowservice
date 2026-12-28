<?php

namespace App\Services\DocumentWorkflow;

use App\Services\ResponsibilityService;
use App\Services\WorkflowPermissionService;
use Illuminate\Http\Request;

class DocumentWorkflowPermissionService
{
    protected ResponsibilityService $responsibilityService;

    public function __construct(
        ResponsibilityService $responsibilityService
    ) {
        $this->responsibilityService = $responsibilityService;
    }

    /**
     * Récupère les permissions par type de document.
     */
    public function getPermissions(
        array $documents,
        int $userId,
        int $roleId,
        Request $request,
        WorkflowPermissionService $workflowPermissionService
    ) {
        $data = [
            "user_id" => $userId,
            "count" => count($documents),
            "documents" => $documents,
        ];

        $permissions = $workflowPermissionService->checkPermissions2(
            $data,
            $request
        );

        return collect($permissions)->keyBy("document_type_id");
    }

    /**
     * Vérifie si l'utilisateur possède une responsabilité financière liée
     * à une ville.
     */
    public function hasFinancialDocumentCityResponsibility(
        array $currentUserContext
    ): bool {
        $cityResponsibilities = [
            'VIEW_ALL_FINANCIAL_DOCUMENT_YAOUNDE',
            'VIEW_ALL_FINANCIAL_DOCUMENT_KRIBI',
        ];

        return $this->responsibilityService->hasAnyCode(
            $currentUserContext['employeeContext']['responsibilities'] ?? [],
            $cityResponsibilities
        );
    }

    /**
     * Vérifie la visibilité financière selon le lieu d'affectation.
     */
    public function canViewFinancialDocumentForAssignmentPlace(
        array $doc,
        array $currentUserContext
    ): bool {
        $assignmentPlace = strtoupper(
            trim((string) data_get(
                $doc,
                'actor_details.assignment_place',
                ''
            ))
        );

        switch ($assignmentPlace) {
            case 'YAOUNDE':
                return (bool) data_get(
                    $currentUserContext,
                    'assignmentContext.canViewFinancialDocYaounde',
                    false
                );

            case 'KRIBI':
                return (bool) data_get(
                    $currentUserContext,
                    'assignmentContext.canViewFinancialDocKribi',
                    false
                );

            default:
                return false;
        }
    }

    /**
     * Contrôle la visibilité d'un document pour l'utilisateur courant.
     *
     * La logique métier et l'ordre des contrôles sont conservés.
     */
    public function canView(
        array $doc,
        object $permissionsByDocType,
        int $employeeId,
        int $userId,
        string $context,
        array $currentDocTypeSlug,
        array $responsibilities,
        $workflowInstances,
        $workflowSteps,
        $sameDepartmentMap,
        $currentUserContext
    ): bool {
        $perm = $permissionsByDocType[
            $doc["document_type_id"]
        ] ?? null;

        if (!$perm) {
            return false;
        }

        /*
        |--------------------------------------------------------------------------
        | Owner / Actor
        |--------------------------------------------------------------------------
        */

        $isOwner = $doc["created_by"] === $userId;

        $isActor =
            $doc["actor_type"] === "EMPLOYEE" &&
            $doc["actor_id"] === $employeeId;

        /*
        |--------------------------------------------------------------------------
        | MY DOCUMENTS
        |--------------------------------------------------------------------------
        */

        if ($context === "MY_DOCUMENTS") {
            return $isOwner || $isActor;
        }

        /*
        |--------------------------------------------------------------------------
        | Document type
        |--------------------------------------------------------------------------
        */

        if (
            !in_array(
                $doc["document_type"]["relation_name"],
                $currentDocTypeSlug
            )
        ) {
            return false;
        }

        $isDocAssistance = isset($doc['child_type'])
            && $doc['child_type'] == "ASSISTANCE";

        /*
        |--------------------------------------------------------------------------
        | Workflow
        |--------------------------------------------------------------------------
        */

        $workflowInstance = $workflowInstances->get($doc["id"]);

        if (!$workflowInstance) {
            return false;
        }

        $steps = $workflowSteps->get(
            $workflowInstance->id,
            collect()
        );

        /*
        |--------------------------------------------------------------------------
        | Signatures
        |--------------------------------------------------------------------------
        */

        $hasSignStep = false;
        $hasCompletedSignStep = false;

        foreach ($steps as $instanceStep) {
            $actionSteps =
                $instanceStep->workflowStep->workflowActionSteps ?? [];

            foreach ($actionSteps as $actionStep) {
                if (
                    ($actionStep->permission_required ?? null) !== "sign"
                ) {
                    continue;
                }

                $hasSignStep = true;

                if ($instanceStep->status === "COMPLETE") {
                    $hasCompletedSignStep = true;
                }

                if ($hasSignStep && $hasCompletedSignStep) {
                    break 2;
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Responsibilities
        |--------------------------------------------------------------------------
        */

        $isAccounting = in_array(
            "ACCOUNTING",
            $responsibilities
        );

        $isSignatory = in_array(
            "SIGNATORY",
            $responsibilities
        );

        $canViewAllAssistance = in_array(
            "VIEW_ALL_ASSISTANCE_REGULARIZATION",
            $responsibilities
        );

        /*
        |--------------------------------------------------------------------------
        | Accounting visibility rule
        |--------------------------------------------------------------------------
        */

        if (
            $hasSignStep &&
            !$hasCompletedSignStep &&
            $isAccounting &&
            !$isSignatory
        ) {
            return false;
        }

        /*
        |--------------------------------------------------------------------------
        | Financial document visibility
        |--------------------------------------------------------------------------
        */

        if (
            $this->hasFinancialDocumentCityResponsibility(
                $currentUserContext
            ) &&
            !in_array(
                $doc["document_type"]["relation_name"],
                $currentDocTypeSlug
            )
        ) {
            $assignmentPlace = strtoupper(
                trim((string) data_get(
                    $doc,
                    'actor_details.assignment_place',
                    ''
                ))
            );

            if ($assignmentPlace == "YAOUNDE") {
                // Comportement existant conservé.
            }

            if (
                $this->canViewFinancialDocumentForAssignmentPlace(
                    $doc,
                    $currentUserContext
                )
            ) {
                return true;
            } else {
                return false;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Assistance regularization visibility
        |--------------------------------------------------------------------------
        */

        if ($canViewAllAssistance && $isDocAssistance) {
            return true;
        }

        /*
        |--------------------------------------------------------------------------
        | Purchase visibility
        |--------------------------------------------------------------------------
        */

        $permissions = $perm["permissions"];

        $isUserFromPurchaseService = in_array(
            "PURCHASE_SERVICE",
            $responsibilities
        );

        $isPurchaseDoc =
            $doc['document_type']['code'] == 'PURCHASE_REQUEST';

        if (
            $isPurchaseDoc &&
            (
                !$isUserFromPurchaseService &&
                !$permissions["view_all"] &&
                !$permissions["view_department"]
            )
        ) {
            return false;
        }

        /*
        |--------------------------------------------------------------------------
        | Department visibility
        |--------------------------------------------------------------------------
        */

        $actorId = $doc["actor_id"] ?? null;

        $isSameDepartment = $actorId !== null
            ? ($sameDepartmentMap[$actorId] ?? false)
            : false;

        /*
        |--------------------------------------------------------------------------
        | TO VALIDATE / IN PROGRESS / COMPLETE
        |--------------------------------------------------------------------------
        */

        if (
            $context === "TO_VALIDATE" ||
            $context === "IN_PROGRESS" ||
            $context === "COMPLETE"
        ) {
            return
                ($permissions["view_department"] && $isSameDepartment)
                ||
                $permissions["view_all"];
        }

        /*
        |--------------------------------------------------------------------------
        | ALL DOCUMENTS
        |--------------------------------------------------------------------------
        */

        if ($context === "ALL_DOCUMENTS") {
            return
                $permissions["view_all"]
                ||
                (
                    $permissions["view_department"]
                    && $isSameDepartment
                )
                ||
                (
                    $permissions["view_own"]
                    && $isOwner
                );
        }

        return false;
    }
}
