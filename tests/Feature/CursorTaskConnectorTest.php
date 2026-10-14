<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\ToolExecutor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class CursorTaskConnectorTest extends TestCase
{
    use DatabaseTransactions;

    public function test_list_filters_paging_and_compact_mode(): void
    {
        $creator = User::factory()->create();
        $assignee = User::factory()->create();
        $project = Project::create([
            'user_id' => $creator->id,
            'name' => 'connector-test-'.uniqid('', true),
        ]);
        $open = $this->makeTask($creator, $project, 'Alpha open needle', 'open');
        $done = $this->makeTask($creator, $project, 'Beta done', 'done');
        $open->users()->sync([$assignee->id]);

        $executor = new ToolExecutor($creator);

        $byStatus = $executor->list_tasks([
            'project_id' => $project->id,
            'status' => 'open',
        ]);
        $this->assertTrue($byStatus['success']);
        $this->assertSame(1, $byStatus['total']);
        $this->assertSame($open->id, $byStatus['data'][0]->id);

        $byAssignee = $executor->list_tasks([
            'project_id' => $project->id,
            'assigned_user_id' => $assignee->id,
        ]);
        $this->assertSame(1, $byAssignee['total']);
        $this->assertSame($open->id, $byAssignee['data'][0]->id);

        $byCreator = $executor->list_tasks([
            'project_id' => $project->id,
            'user_id' => $creator->id,
        ]);
        $this->assertSame(2, $byCreator['total']);

        $byQuery = $executor->list_tasks([
            'project_id' => $project->id,
            'q' => 'needle',
        ]);
        $this->assertSame(1, $byQuery['total']);
        $this->assertSame($open->id, $byQuery['data'][0]->id);

        $page = $executor->list_tasks([
            'project_id' => $project->id,
            'limit' => 1,
            'offset' => 1,
        ]);
        $this->assertSame(2, $page['total']);
        $this->assertCount(1, $page['data']);
        $this->assertSame($done->id, $page['data'][0]->id);

        $compact = $executor->list_tasks([
            'project_id' => $project->id,
            'compact' => true,
        ]);
        $row = $compact['data'][0];
        $this->assertSame(['id', 'title', 'status', 'project_id', 'user_id', 'order', 'updated_at'], array_keys($row));
        $this->assertArrayNotHasKey('description', $row);
    }

    public function test_append_note_and_nested_update_and_null_guards(): void
    {
        $creator = User::factory()->create();
        $project = Project::create([
            'user_id' => $creator->id,
            'name' => 'connector-notes-'.uniqid('', true),
        ]);
        $task = $this->makeTask($creator, $project, 'Keep me', 'open');
        $executor = new ToolExecutor($creator);

        $noted = $executor->append_note([
            'task_id' => $task->id,
            'note' => 'Second paragraph',
        ]);
        $this->assertTrue($noted['success']);
        $this->assertStringContainsString("Keep me\n\nSecond paragraph", $noted['data']->description);
        $this->assertStringStartsWith('Keep me', $noted['data']->description);

        $nested = $executor->update_task([
            'task_id' => $task->id,
            'task_data' => ['title' => 'Nested title'],
        ]);
        $this->assertTrue($nested['success']);
        $this->assertSame('Nested title', $nested['data']->title);

        $empty = $executor->update_task(['task_id' => $task->id]);
        $this->assertFalse($empty['success']);
        $this->assertSame('Nothing was changed', $empty['error']);

        $nullProject = $executor->update_task([
            'task_id' => $task->id,
            'project_id' => null,
        ]);
        $this->assertFalse($nullProject['success']);
        $this->assertSame('project_id cannot be null', $nullProject['error']);

        $nullAssignee = $executor->update_task([
            'task_id' => $task->id,
            'assigned_user_id' => null,
        ]);
        $this->assertFalse($nullAssignee['success']);
        $this->assertSame('assignee cannot be null', $nullAssignee['error']);
        $this->assertSame($project->id, $task->fresh()->project_id);
    }

    public function test_get_task_and_soft_delete(): void
    {
        $creator = User::factory()->create();
        $project = Project::create([
            'user_id' => $creator->id,
            'name' => 'connector-delete-'.uniqid('', true),
        ]);
        $task = $this->makeTask($creator, $project, 'Hide me', 'open');
        $executor = new ToolExecutor($creator);

        $one = $executor->get_task(['task_id' => $task->id]);
        $this->assertTrue($one['success']);
        $this->assertSame('Hide me', $one['data']->description);

        $missing = $executor->get_task([]);
        $this->assertFalse($missing['success']);

        $deleted = $executor->delete_task(['task_id' => $task->id]);
        $this->assertTrue($deleted['success']);
        $this->assertNotNull(Task::withTrashed()->find($task->id)->deleted_at);

        $hidden = $executor->list_tasks(['project_id' => $project->id]);
        $this->assertSame(0, $hidden['total']);

        $shown = $executor->list_tasks([
            'project_id' => $project->id,
            'include_deleted' => true,
        ]);
        $this->assertSame(1, $shown['total']);
    }

    private function makeTask(User $creator, Project $project, string $title, string $status): Task
    {
        return Task::create([
            'title' => $title,
            'description' => $title,
            'user_id' => $creator->id,
            'project_id' => $project->id,
            'order' => 1,
            'status' => $status,
        ]);
    }
}
