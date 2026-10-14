<?php

namespace App\Http\Controllers;

use App\Models\Tool;
use App\Models\Parameter;
use App\Services\Tools\CatalogAccess;
use App\Services\Tools\ToolDispatcher;
use Illuminate\Http\Request;

class ToolController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        if ($request->boolean('picker')) {
            $tools = CatalogAccess::isCatalogAdmin($user)
                ? Tool::query()->orderBy('name')->get(['id', 'name', 'description', 'source', 'executor_class', 'executor_method'])
                : CatalogAccess::accessibleTools($user)->get(['id', 'name', 'description', 'source', 'executor_class', 'executor_method']);
            $tools->load(['parameters' => function ($query) {
                $query->select('id', 'tool_id', 'name', 'type', 'description', 'required');
            }]);

            return response()->json($tools->map(function (Tool $tool) {
                return [
                    'id' => $tool->id,
                    'name' => $tool->name,
                    'description' => $tool->description,
                    'source' => $tool->source ?: 'native',
                    'executor_class' => $tool->executor_class,
                    'executor_method' => $tool->executor_method,
                    'parameters' => $tool->parameterRows()->map(fn ($param) => [
                        'name' => $param->name,
                        'type' => $param->type,
                        'description' => $param->description,
                        'required' => (bool) $param->required,
                    ])->values(),
                ];
            })->values());
        }

        if (CatalogAccess::isCatalogAdmin($user)) {
            $tools = Tool::with(['parameters', 'groups', 'assistants'])->get();
        } else {
            $tools = CatalogAccess::accessibleTools($user)->with('assistants')->get();
        }

        return response()->json($tools);
    }

    public function show(Request $request, $id)
    {
        $user = $request->user();
        $allowed = CatalogAccess::isCatalogAdmin($user)
            || CatalogAccess::mayAttachTool($user, (int) $id)
            || CatalogAccess::usableAssistantsQuery($user)->whereHas('tools', fn ($q) => $q->where('tools.id', $id))->exists();
        if (! $allowed) {
            abort(404);
        }
        $tool = Tool::with(['parameters', 'groups', 'assistants:id,name'])->findOrFail($id);
        if (! CatalogAccess::isCatalogAdmin($user)) {
            $usableIds = CatalogAccess::usableAssistantsQuery($user)->pluck('id');
            $tool->setRelation('assistants', $tool->assistants->whereIn('id', $usableIds)->values());
        }

        return response()->json($tool);
    }

    public function store(Request $request)
    {
        $this->ensureCatalogAdmin($request);
        $validatedData = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'required|string',
            'strict' => 'required|boolean',
            'parameters' => 'required|array',
            'parameters.*.name' => 'required|string|max:255',
            'parameters.*.type' => 'required|string|max:255',
            'parameters.*.description' => 'nullable|string',
            'parameters.*.required' => 'required|boolean',
            'group_ids' => 'nullable|array',
            'group_ids.*' => 'exists:tool_groups,id',
        ]);

        $tool = Tool::create([
            'name' => $validatedData['name'],
            'description' => $validatedData['description'],
            'strict' => $validatedData['strict'],
            'source' => 'native',
        ]);

        foreach ($validatedData['parameters'] as $paramData) {
            $tool->parameters()->create([
                'name' => $paramData['name'],
                'type' => $paramData['type'],
                'description' => $paramData['description'] ?? null,
                'required' => $paramData['required'],
            ]);
        }

        if (isset($validatedData['group_ids'])) {
            $tool->groups()->sync($validatedData['group_ids']);
        }

        return response()->json(['message' => 'Tool created successfully', 'tool' => $tool->load(['parameters', 'groups'])], 201);
    }

    public function update(Request $request, $id)
    {
        $this->ensureCatalogAdmin($request);
        $tool = Tool::findOrFail($id);

        $validatedData = $request->validate([
            'name' => 'sometimes|string|max:255',
            'description' => 'sometimes|string',
            'strict' => 'sometimes|boolean',
            'parameters' => 'sometimes|array',
            'parameters.*.id' => 'nullable|exists:parameters,id',
            'parameters.*.name' => 'required|string|max:255',
            'parameters.*.type' => 'required|string|max:255',
            'parameters.*.description' => 'nullable|string',
            'parameters.*.required' => 'required|boolean',
            'group_ids' => 'nullable|array',
            'group_ids.*' => 'exists:tool_groups,id',
            'requires_approval' => 'sometimes|boolean',
        ]);

        $tool->update(collect($validatedData)->except(['parameters', 'group_ids'])->all());

        if (isset($validatedData['parameters'])) {
            $tool->parameters()->delete();
            foreach ($validatedData['parameters'] as $paramData) {
                $tool->parameters()->create([
                    'name' => $paramData['name'],
                    'type' => $paramData['type'],
                    'description' => $paramData['description'] ?? null,
                    'required' => $paramData['required'],
                ]);
            }
        }

        if (isset($validatedData['group_ids'])) {
            $tool->groups()->sync($validatedData['group_ids']);
        }

        return response()->json(['message' => 'Tool updated successfully', 'tool' => $tool->load(['parameters', 'groups'])]);
    }

    public function destroy($id)
    {
        $this->ensureCatalogAdmin(request());
        $tool = Tool::findOrFail($id);
        $tool->delete();

        return response()->json(['message' => 'Tool deleted successfully']);
    }

    public function deleteParameter($toolId, $paramId)
    {
        $this->ensureCatalogAdmin(request());
        $parameter = Parameter::where('tool_id', $toolId)->findOrFail($paramId);
        $parameter->delete();

        return response()->json(['message' => 'Parameter deleted successfully']);
    }

    public function testTool(Request $request, $id)
    {
        $this->ensureCatalogAdmin($request);
        $tool = Tool::with(['parameters'])->findOrFail($id);

        $validationRules = [];
        foreach ($tool->parameters as $parameter) {
            $rule = $parameter->required ? 'required' : 'nullable';
            $validationRules["parameters.{$parameter->name}"] = $rule;
        }
        $validatedData = $validationRules
            ? $request->validate($validationRules)
            : ['parameters' => $request->input('parameters', [])];

        try {
            $dispatcher = app(ToolDispatcher::class);
            $result = $dispatcher->execute(
                $tool->executor_method ?: $tool->name,
                $request->user(),
                $validatedData['parameters'] ?? [],
                null,
                null,
                null,
                true
            );

            return response()->json([
                'success' => true,
                'result' => $result,
                'tool_name' => $tool->name,
                'method_name' => $dispatcher->methodNameForTool($tool),
                'parameters_used' => $validatedData['parameters'] ?? [],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    private function ensureCatalogAdmin(Request $request): void
    {
        if (! CatalogAccess::isCatalogAdmin($request->user())) {
            abort(403, 'Catalog admin required.');
        }
    }
}
