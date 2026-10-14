<?php

namespace Tests\Feature;

use App\Models\Assistant;
use App\Models\Role;
use App\Models\Tool;
use App\Models\User;
use App\Services\Tools\ToolDispatcher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use DatabaseTransactions;

    public function test_executor_endpoint_is_admin_only(): void
    {
        Sanctum::actingAs($this->user());
        $this->getJson('/api/apiex/read_file?filePath=.env')->assertForbidden();
        $this->getJson('/api/coding/create_controller?modelName=X')->assertForbidden();

        Sanctum::actingAs($this->user(true));
        $response = $this->getJson('/api/apiex/read_file?filePath=.env')->assertOk();
        $this->assertFalse($response->json('success'), 'The sandbox must not contain the app .env.');
    }

    public function test_file_tools_are_admin_only_through_assistants(): void
    {
        $user = $this->user();
        $assistant = Assistant::query()->create(['user_id' => $user->id, 'name' => 'Files', 'system_message' => 'x']);
        $tool = Tool::query()->where('name', 'read_file')->first();
        $assistant->tools()->attach($tool->id);

        try {
            app(ToolDispatcher::class)->execute('read_file', $user, ['filePath' => 'x.txt'], $assistant);
            $this->fail('A non-admin read a file through an assistant.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Only admins', $e->getMessage());
        }
        $this->assertContains('create_api_routes', ToolDispatcher::ADMIN_ONLY_METHODS);
    }

    public function test_calls_and_speech_need_a_login(): void
    {
        $this->postJson('/api/bare/call/start', ['phone_number' => '5550000000'])->assertUnauthorized();
        $this->postJson('/api/text-to-speech', ['text' => 'hi'])->assertUnauthorized();
        $this->postJson('/api/text-to-speech/stream', ['text' => 'hi'])->assertUnauthorized();

        $user = $this->user();
        $private = Assistant::query()->create(['user_id' => $this->user()->id, 'name' => 'Not yours', 'system_message' => 'x']);
        Sanctum::actingAs($user);
        $this->postJson('/api/bare/call/start', ['assistant_id' => $private->id])->assertForbidden();
        $this->postJson('/api/text-to-speech', ['text' => str_repeat('a', 5000)])->assertStatus(422);
    }

    private function user(bool $admin = false): User
    {
        $user = User::factory()->create(['email' => 'sec-'.uniqid('', true).'@example.com']);
        if ($admin) {
            $user->roles()->attach(Role::query()->where('name', 'admin')->value('id'));
        }

        return $user->fresh();
    }
}
