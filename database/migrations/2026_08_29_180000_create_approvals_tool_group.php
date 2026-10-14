<?php

use App\Models\Tool;
use App\Models\ToolGroup;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $ownerId = User::query()->orderBy('id')->value('id');
        if (! $ownerId) {
            return;
        }

        $group = ToolGroup::withTrashed()->firstOrNew(['name' => 'Approvals']);
        $group->fill([
            'description' => 'Let an assistant list, check, approve, or reject queued tool runs. Attach this separately from gated write tools.',
            'type' => ToolGroup::TYPE_GLOBAL,
            'user_id' => $ownerId,
            'deleted_at' => null,
        ]);
        $group->save();

        $toolIds = Tool::query()
            ->whereIn('name', ['approval_list', 'approval_check', 'approval_approve', 'approval_reject'])
            ->pluck('id');

        foreach ($toolIds as $toolId) {
            DB::table('tool_tool_group')->updateOrInsert(
                ['tool_id' => $toolId, 'tool_group_id' => $group->id],
                ['created_at' => now(), 'updated_at' => now()]
            );
        }
    }

    public function down(): void
    {
        $group = ToolGroup::withTrashed()->where('name', 'Approvals')->first();
        if (! $group) {
            return;
        }
        DB::table('tool_tool_group')->where('tool_group_id', $group->id)->delete();
        $group->forceDelete();
    }
};
