<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use Illuminate\Http\Request;

class ProjectController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = Project::query()->withCount('tasks')->orderByDesc('id');
        if ($user) {
            $query->where(function ($q) use ($user) {
                $q->where('user_id', $user->id)->orWhereNull('user_id');
            });
        }

        $projects = $query->get();

        if ($request->wantsJson()) {
            return response()->json($projects);
        }

        return view('projects.index', compact('projects'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);
        $validated['user_id'] = $request->user()?->id;
        $project = Project::create($validated);

        if ($request->wantsJson()) {
            return response()->json($project->loadCount('tasks'), 201);
        }

        return redirect()->route('projects.index')->with('success', 'Project created successfully.');
    }

    public function show(Request $request, Project $project)
    {
        $this->assertCanAccess($request, $project);
        $project->load(['tasks' => fn ($q) => $q->orderBy('order')->orderBy('id')]);
        $project->tasks_count = $project->tasks->count();
        $project->open_tasks_count = $project->tasks->where('status', '!=', 'done')->count();

        if ($request->wantsJson()) {
            return response()->json($project);
        }

        return view('projects.show', compact('project'));
    }

    public function update(Request $request, Project $project)
    {
        $this->assertCanAccess($request, $project);
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
        ]);
        $project->update($validated);

        if ($request->wantsJson()) {
            return response()->json($project->fresh()->load(['tasks' => fn ($q) => $q->orderBy('order')->orderBy('id')]));
        }

        return redirect()->route('projects.index')->with('success', 'Project updated successfully.');
    }

    public function destroy(Request $request, Project $project)
    {
        $this->assertCanAccess($request, $project);
        $project->delete();

        if ($request->wantsJson()) {
            return response()->json(['message' => 'Project deleted.']);
        }

        return redirect()->route('projects.index')->with('success', 'Project deleted successfully.');
    }

    public function storeTask(Request $request, Project $project)
    {
        $this->assertCanAccess($request, $project);
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:open,done',
        ]);
        $order = ((int) $project->tasks()->max('order')) + 1;
        $task = Task::create([
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'user_id' => $request->user()->id,
            'project_id' => $project->id,
            'order' => $order,
            'status' => $validated['status'] ?? 'open',
        ]);

        return response()->json($task, 201);
    }

    public function updateTask(Request $request, Project $project, Task $task)
    {
        $this->assertCanAccess($request, $project);
        if ((int) $task->project_id !== (int) $project->id) {
            abort(404);
        }
        $validated = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:open,done',
            'order' => 'nullable|integer',
        ]);
        $task->update($validated);

        return response()->json($task->fresh());
    }

    public function destroyTask(Request $request, Project $project, Task $task)
    {
        $this->assertCanAccess($request, $project);
        if ((int) $task->project_id !== (int) $project->id) {
            abort(404);
        }
        $task->delete();

        return response()->json(['message' => 'Task deleted.']);
    }

    private function assertCanAccess(Request $request, Project $project): void
    {
        $user = $request->user();
        if (! $user) {
            abort(403);
        }
        if ($project->user_id === null) {
            return;
        }
        if ((int) $project->user_id === (int) $user->id) {
            return;
        }
        abort(403, 'You can only open projects you own.');
    }
}
