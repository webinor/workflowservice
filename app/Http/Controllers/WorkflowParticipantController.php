<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Services\Workflow\Participant\ParticipantService;
use Exception;

class WorkflowParticipantController extends Controller
{
    public function index(
    Request $request,
    int $documentId,
    ParticipantService $service
) {
    // $documentType = $request->query('document_type');

          $documentType = $request->input('document_type');
        $context = $request->input('context',[]);


        // throw new Exception(json_encode($context), 1);
        


    if (!$documentType) {
        return response()->json([
            'success' => false,
            'message' => 'document_type is required'
        ], 422);
    }

    $participants = $service->getParticipants(
        $documentId,
        $documentType,
        $context
    );

    return response()->json(array_merge([
        'success' => true,
        'document_id' => $documentId,
        'document_type' => $documentType,
    ] , $participants  ));
}
}