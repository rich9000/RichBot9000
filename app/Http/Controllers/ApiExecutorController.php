<?php




namespace App\Http\Controllers;

use App\Services\ToolExecutor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Services\CodingExecutor;
use Illuminate\Support\Facades\Log;

class ApiExecutorController extends Controller
{
    public function execute(Request $request, $executor, $method)
    {
        // Step 1: Authenticate the user via Sanctum
        $user = $request->user();

        Log::info('Executor request', [
            'executor' => $executor,
            'method' => $method,
            'user_id' => $user?->id,
        ]);

        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        // These executors read and write files and generate code in the app. Admins only.
        if (! \App\Services\Tools\CatalogAccess::isCatalogAdmin($user)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        // Step 2: Validate the executor and method
        $allowedExecutors = [

            'coding' => CodingExecutor::class,
            'tools' => ToolExecutor::class,
            'apiex' => ToolExecutor::class,
            // Add other executors like 'tools' => ToolExecutor::class here

        ];

        if (!array_key_exists($executor, $allowedExecutors)) {
            return response()->json(['error' => 'Executor not found'], 404);
        }

        $executorClass = $allowedExecutors[$executor];
        $executorInstance = new $executorClass($user);

        if (!method_exists($executorInstance, $method)) {
            return response()->json(['error' => 'Method not found'], 404);
        }

        // Step 3: Execute the method
        try {
            $arguments = $request->all();
            $executorInstance->auth_user_id = $user->id; // Pass authenticated user ID
            $response = $executorInstance->$method($arguments);
            return response()->json($response);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }
}
