<?php

return [

    'assignment_rule_categories' => [

        // Actions personnelles
        'OWNER' => 'PERSONAL_ACTION',
        'REQUESTER' => 'PERSONAL_ACTION',
        'BENEFICIARY' => 'PERSONAL_ACTION',
        'MISSION_OWNER' => 'PERSONAL_ACTION',
        'MISSION_EXECUTOR' => 'PERSONAL_ACTION',

        // Validations
        'HEAD_OF_DEPARTMENT' => 'VALIDATION',
        'SIGNATORY' => 'VALIDATION',
        'OLDSIGNATORY' => 'VALIDATION',
        'DIRECT_MANAGER' => 'VALIDATION',
        'PURCHASE_SERVICE' => 'VALIDATION',
        'OPERATOR' => 'VALIDATION'
    ],

];

//  $uuids = $tasks->pluck('workflowInstance.document_uuid');

//         throw new Exception(json_encode($uuids), 1);