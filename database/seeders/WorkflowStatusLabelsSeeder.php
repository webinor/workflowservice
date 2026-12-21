<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class WorkflowStatusLabelsSeeder extends Seeder
{
    public function run()
    {$statuses = [
    [
        'code' => 'UNDER_REVIEW',
        'label' => 'En attente de validation',
        'emoji' => '🟡',
        'color' => 'warning',
        'is_configurable' => true,
        'status_type' => 'COMMON',
    ],

    [
    'code' => 'RETURNED_FOR_MODIFICATION',
    'label' => 'En attente de modification',
    'emoji' => '✏️',
    'color' => 'warning',
    'is_configurable' => true,
    'status_type' => 'COMMON',
],

        [

        'code' => 'UNDER_APPROBATION',
        'label' => "En attente d'approbation",
        'emoji' => '🔵',
        'color' => 'primary',
        'is_configurable' => true,
        'status_type' => 'COMMON',
    ],

    [
    'code' => 'IN_PROGRESS',
    'label' => 'En cours de traitement',
    'emoji' => '🔄',
    'color' => 'info',
    'is_configurable' => true,
    'status_type' => 'COMMON',
],

    [
        'code' => 'WAITING_REGULARIZATION',
        'label' => 'En attente de régularisation',
        'emoji' => '🛠️',
        'color' => 'info',
        'is_configurable' => true,
        'status_type' => 'COMMON',
    ],

      [
        'code' => 'PAID_WAITING_REGULARIZATION',
        'label' => 'Payé et en attente de régularisation',
        'emoji' => '🛠️',
        'color' => 'info',
        'is_configurable' => true,
        'status_type' => 'COMMON',
    ],
        [
        'code' => 'IN_REGULARIZATION',
        'label' => 'En cours de régularisation',
        'emoji' => '🛠️',
        'color' => 'info',
        'is_configurable' => true,
        'status_type' => 'COMMON',
    ],

    [
    'code' => 'WAITING_PHYSICAL_SUPPORTING_DOCUMENTS',
    'label' => 'En attente des justificatifs physiques',
    'emoji' => '📄',
    'color' => 'warning',
    'is_configurable' => true,
    'status_type' => 'COMMON',
],

[
    'code' => 'RECEIPTS_RECEIVED_WAITING_CLOSURE',
    'label' => 'Justificatifs reçus, en attente de clôture',
    'emoji' => '📄',
    'color' => 'info',
    'is_configurable' => true,
    'status_type' => 'COMMON',
],

    [
        'code' => 'WAITING_PAYMENT',
        'label' => 'En attente de paiement',
        'emoji' => '🟡',
        'color' => 'warning',
        'is_configurable' => true,
        'status_type' => 'INVOICE',
    ],
    [
        'code' => 'PARTIALLY_PAID',
        'label' => 'Partiellement payée',
        'emoji' => '🟠',
        'color' => 'warning',
        'is_configurable' => false,
        'status_type' => 'INVOICE',
    ],
    [
        'code' => 'PAID',
        'label' => 'Payé(e)',
        'emoji' => '✅',
        'color' => 'success',
        'is_configurable' => true,
        'status_type' => 'INVOICE',
    ],

     [
        'code' => 'REGULARIZATION',
        'label' => 'Regularisé(e)',
        'emoji' => '✅',
        'color' => 'success',
        'is_configurable' => true,
        'status_type' => 'INVOICE',
    ],
    
    [
        'code' => 'APPROVED',
        'label' => 'Approuvée',
        'emoji' => '✅',
        'color' => 'success',
        'is_configurable' => true,
        'status_type' => 'DEMAND',
    ],
    [
        'code' => 'REJECTED',
        'label' => 'Rejeté(e)',
        'emoji' => '❌',
        'color' => 'error',
        'is_configurable' => false,
        'status_type' => 'COMMON',
    ],

    [
    'code' => 'CANCELLED',
    'label' => 'Annulée',
    'emoji' => '🚫',
    'color' => 'error',
    'is_configurable' => true,
    'status_type' => 'COMMON',
],

    [
        'code' => 'ARCHIVED',
        'label' => 'Archivée',
        'emoji' => '📦',
        'color' => 'secondary',
        'is_configurable' => true,
        'status_type' => 'COMMON',
    ],

    [
    'code' => 'WAITING_FINALIZATION',
    'label' => 'En attente de finalisation',
    'emoji' => '⏳',
    'color' => 'warning',
    'is_configurable' => true,
    'status_type' => 'COMMON',
],

[
    'code' => 'PAID_WAITING_CLOSURE',
    'label' => 'Payé et en attente de clôture',
    'emoji' => '⏳',
    'color' => 'warning',
    'is_configurable' => true,
    'status_type' => 'COMMON',
],


[
    'code' => 'WAITING_CLOSURE',
    'label' => 'En attente de clôture',
    'emoji' => '⏳',
    'color' => 'warning',
    'is_configurable' => true,
    'status_type' => 'COMMON',
],

[
    'code' => 'CLOSED',
    'label' => 'Clôturée',
    'emoji' => '🔒',
    'color' => 'success',
    'is_configurable' => true,
    'status_type' => 'COMMON',
],


// [
//     'code' => 'PAID_WAITING_MISSION_EXPENSE',
//     'label' => 'Payé et en attente de justificatifs de mission',
//     'emoji' => '🛠️',
//     'color' => 'info',
//     'is_configurable' => true,
//     'status_type' => 'COMMON',
// ],



];foreach ($statuses as $status) {
    DB::table('workflow_status_labels')->updateOrInsert(
        ['code' => $status['code']],
        array_merge($status, [
            'updated_at' => now(),
        ])
    );
}
    }
}