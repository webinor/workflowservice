<?php

namespace App\Http\Controllers;

use App\Services\Dashboard\UserDashboardContextService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class UserDashboardContextController extends Controller
{
    protected $dashboardContextService;

    public function __construct(
        UserDashboardContextService $dashboardContextService
    ) {
        $this->dashboardContextService = $dashboardContextService;
    }

    public function show(Request $request)
    {
        try {
            $user = $request->get('user', []);

            $context = [
                'user_id' => $request->get('user_id') , //$user['id'] ?? null,
                'actor_type' => $request->get('actor_type'),
                'actor_id' => $request->get('actor_id'),
                'roles' => $request->input('roles', []),
                'department_id' => $request->input('department_id'),
                'current_city' => $request->input('current_user_city'),
            ];

        // throw new Exception(json_encode($request->get('current_user_city')), 1);


            $result = $this->dashboardContextService->getContext(
                $context,
                $request
            );

            

            return response()->json($result);

        } catch (\Throwable $e) {

            Log::error(
                'Erreur lors de la récupération du dashboard utilisateur.',
                [
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'user_id' => $request->get('user')['id'] ?? null,
                    'actor_type' => $request->get('actor_type'),
                    'actor_id' => $request->get('actor_id'),
                    'trace' => $e->getTraceAsString(),
                ]
            );

            return response()->json([
                'message' => 'Impossible de récupérer le contexte du dashboard.',
                'error' => config('app.debug')
                    ? $e->getMessage()
                    : null,
            ], 500);
        }
    }
}