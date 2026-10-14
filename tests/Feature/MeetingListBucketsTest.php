<?php

namespace Tests\Feature;

use App\Models\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class MeetingListBucketsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_stale_scheduled_meetings_are_listed_as_past(): void
    {
        $user = User::factory()->create([
            'email' => 'meet-bucket-'.uniqid('', true).'@example.com',
        ]);

        $stale = Meeting::query()->create([
            'user_id' => $user->id,
            'title' => 'Lunch Survey',
            'starts_at' => '2023-10-24 12:00:00',
            'duration_minutes' => 60,
            'status' => 'scheduled',
            'presenter_user_id' => $user->id,
        ]);
        $future = Meeting::query()->create([
            'user_id' => $user->id,
            'title' => 'Next standup',
            'starts_at' => now()->addDay(),
            'duration_minutes' => 30,
            'status' => 'scheduled',
            'presenter_user_id' => $user->id,
        ]);

        $this->assertSame('past', $stale->listBucket());
        $this->assertSame('upcoming', $future->listBucket());

        $rows = $this->actingAs($user, 'sanctum')
            ->getJson('/api/meetings')
            ->assertOk()
            ->json();

        $byId = collect($rows)->keyBy('id');
        $this->assertSame('past', $byId[$stale->id]['bucket']);
        $this->assertSame('upcoming', $byId[$future->id]['bucket']);
    }
}
