<?php

namespace App\Http\Controllers;

use App\Models\Integration;
use App\Http\Requests\IntegrationRequest;
use Illuminate\Http\Request;

class IntegrationController extends Controller
{
    public function index(Request $request)
    {
        $integrations = Integration::when($request->user()?->isAdmin() || $request->user()?->id === 1, function ($query) {
            return $query;
        }, function ($query) {
            return $query->where('user_id', auth()->id());
        })->get();

        return response()->json($integrations);
    }

    public function create()
    {
        return view('integrations.create');
    }

    public function store(IntegrationRequest $request)
    {
        $data = $request->validated();
        $data['user_id'] = auth()->id();
        
        $integration = Integration::create($data);

        if ($request->wantsJson() || $request->expectsJson()) {
            return response()->json($integration, 201);
        }

        return redirect()->route('integrations.index')
            ->with('success', 'Integration created successfully.');
    }

    public function show(Integration $integration)
    {
        $user = request()->user();
        if ($user && ! $user->isAdmin() && $user->id !== 1 && (int) $integration->user_id !== (int) $user->id) {
            abort(403);
        }

        return response()->json($integration);
    }

    public function edit(Integration $integration)
    {
        return view('integrations.edit', compact('integration'));
    }

    public function update(IntegrationRequest $request, Integration $integration)
    {
        $integration->update($request->validated());

        if ($request->wantsJson() || $request->expectsJson()) {
            return response()->json($integration);
        }

        return redirect()->route('integrations.index')
            ->with('success', 'Integration updated successfully.');
    }

    public function destroy(Request $request, Integration $integration)
    {
        $integration->delete();

        if ($request->wantsJson() || $request->expectsJson()) {
            return response()->json(['message' => 'Integration deleted.']);
        }

        return redirect()->route('integrations.index')
            ->with('success', 'Integration deleted successfully.');
    }
} 