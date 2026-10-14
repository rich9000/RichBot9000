<?php

namespace Tests\Feature;

use App\Models\Assistant;
use App\Models\Orchestrator;
use App\Models\Role;
use App\Models\Tool;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class McpOrchestratorTest extends TestCase
{
    use DatabaseTransactions;

    private function user(): User
    {
        $user = User::factory()->create([
            'email' => 'mcp-orch-'.uniqid('', true).'@example.com',
        ]);
        $user->setRelation('roles', collect());
        $user->setRelation('toolGroups', collect());

        return $user;
    }

    private function admin(): User
    {
        $user = $this->user();
        $role = Role::query()->where('name', 'admin')->first();
        if (! $role) {
            $role = new Role();
            $role->name = 'admin';
            $role->save();
        }
        $user->roles()->syncWithoutDetaching([$role->id]);
        $user->setRelation('roles', collect([$role]));

        return $user->fresh(['roles', 'toolGroups']);
    }

    private function tool(string $suffix): Tool
    {
        return Tool::query()->create([
            'name' => 'mcp_orch_'.$suffix.'_'.Str::lower(Str::random(8)),
            'method' => 'post',
            'source' => 'native',
            'description' => 'orchestrator mcp test',
        ]);
    }

    private function assistant(User $user, string $name, array $toolIds): Assistant
    {
        $assistant = Assistant::query()->create([
            'user_id' => $user->id,
            'name' => $name,
            'system_message' => $name.' prompt',
            'model_id' => 1,
            'interactive' => true,
            'is_public' => true,
        ]);
        $assistant->tools()->sync($toolIds);

        return $assistant;
    }

    public function test_create_mcp_server_from_orchestrator_publishes_roster_tools(): void
    {
        $user = $this->admin();
        $primaryTool = $this->tool('primary');
        $deptTool = $this->tool('dept');
        $primary = $this->assistant($user, 'Front desk '.$primaryTool->id, [$primaryTool->id]);
        $dept = $this->assistant($user, 'Contacts desk '.$deptTool->id, [$deptTool->id]);

        $orchestrator = Orchestrator::query()->create([
            'name' => 'Test desk',
            'slug' => 'test-desk-'.Str::lower(Str::random(6)),
            'description' => 'MCP orchestrator test',
            'primary_assistant_id' => $primary->id,
            'user_id' => $user->id,
            'is_default' => false,
            'is_active' => true,
        ]);
        $orchestrator->assistants()->sync([
            $dept->id => [
                'label' => 'Contacts',
                'handles' => 'People',
                'default_path' => '/contacts',
                'sort_order' => 0,
                'is_active' => true,
            ],
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/me/mcp-servers', [
                'name' => 'Site MCP',
                'orchestrator_id' => $orchestrator->id,
            ])
            ->assertCreated();

        $response
            ->assertJsonPath('orchestrator.id', $orchestrator->id)
            ->assertJsonPath('orchestrator.name', 'Test desk');

        $toolIds = collect($response->json('tools'))->pluck('id')->all();
        $this->assertContains($primaryTool->id, $toolIds);
        $this->assertContains($deptTool->id, $toolIds);

        $assistantIds = collect($response->json('assistants'))->pluck('id')->all();
        $this->assertContains($primary->id, $assistantIds);
        $this->assertContains($dept->id, $assistantIds);

        $promptNames = collect($response->json('prompts'))->pluck('name')->all();
        $primarySlug = \Illuminate\Support\Str::slug($primary->name, '_');
        $deptSlug = \Illuminate\Support\Str::slug($dept->name, '_');
        $orchPrompt = 'orchestrator_'.\Illuminate\Support\Str::slug($orchestrator->slug, '_');
        $this->assertContains($primarySlug, $promptNames);
        $this->assertContains($deptSlug, $promptNames);
        $this->assertContains($orchPrompt, $promptNames);
        $this->assertContains('all_prompts', $promptNames);

        $bodies = collect($response->json('prompts'))->pluck('body', 'name');
        $this->assertStringContainsString($primary->system_message, $bodies[$primarySlug]);
        $this->assertStringContainsString($dept->system_message, $bodies[$deptSlug]);
        $this->assertStringContainsString($dept->system_message, $bodies['all_prompts']);
        $this->assertStringContainsString('People', $bodies[$orchPrompt]);

        $serverId = $response->json('id');
        $token = $this->actingAs($user, 'sanctum')
            ->postJson('/api/me/mcp-servers/'.$serverId.'/tokens', ['name' => 'mcp-prompt-test'])
            ->assertOk()
            ->json('token');

        $listed = $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'prompts/list',
            'params' => new \stdClass(),
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->json('result.prompts');
        $listedNames = collect($listed)->pluck('name')->all();
        $this->assertContains($deptSlug, $listedNames);
        $this->assertContains('all_prompts', $listedNames);

        $toolsResponse = $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/list',
            'params' => new \stdClass(),
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk();
        $toolsRaw = $toolsResponse->getContent();
        $this->assertStringNotContainsString('"properties":[]', $toolsRaw);
        $decodedTools = json_decode($toolsRaw);
        $this->assertIsObject($decodedTools->result);
        foreach ($decodedTools->result->tools as $listedTool) {
            $this->assertIsObject($listedTool->inputSchema->properties, $listedTool->name.' properties must be a JSON object');
        }
        $toolNames = collect($toolsResponse->json('result.tools'))->pluck('name')->all();
        $this->assertContains($primaryTool->executor_method ?: $primaryTool->name, $toolNames);
        $this->assertContains($deptTool->executor_method ?: $deptTool->name, $toolNames);

        $this->call('GET', '/mcp', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ])->assertStatus(405);

        $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'method' => 'notifications/initialized',
            'params' => new \stdClass(),
        ], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(202);

        $got = $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'prompts/get',
            'params' => ['name' => $deptSlug],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->json('result.messages.0.content.text');
        $this->assertStringContainsString($dept->system_message, $got);

        $resources = $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'resources/list',
            'params' => new \stdClass(),
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->json('result.resources');
        $uris = collect($resources)->pluck('uri')->all();
        $this->assertContains('richbot://prompts/all_prompts', $uris);
    }

    public function test_inactive_orchestrator_cannot_be_attached(): void
    {
        $user = $this->admin();
        $primary = $this->assistant($user, 'Inactive front '.Str::random(4), []);
        $orchestrator = Orchestrator::query()->create([
            'name' => 'Off desk',
            'slug' => 'off-desk-'.Str::lower(Str::random(6)),
            'primary_assistant_id' => $primary->id,
            'is_active' => false,
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/me/mcp-servers', [
                'name' => 'Blocked MCP',
                'orchestrator_id' => $orchestrator->id,
            ])
            ->assertStatus(422);
    }
}
