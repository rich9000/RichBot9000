<?php

use App\Models\Parameter;
use App\Models\Tool;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tools', function (Blueprint $table) {
            $table->boolean('requires_approval')->default(false)->after('strict');
        });

        Schema::table('assistant_tool', function (Blueprint $table) {
            $table->boolean('requires_approval')->nullable()->after('tool_id');
        });

        Schema::create('tool_approvals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->uuid('conversation_id')->nullable();
            $table->unsignedBigInteger('assistant_id')->nullable();
            $table->unsignedBigInteger('tool_id')->nullable();
            $table->string('tool_name');
            $table->json('arguments')->nullable();
            $table->string('path_state_key')->nullable();
            $table->string('status')->default('pending');
            $table->json('result')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->string('reject_reason')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['conversation_id', 'status']);
        });

        $this->ensureApprovalTools();

        Tool::query()
            ->whereIn('name', [
                'send_email',
                'send_sms',
                'email_user',
                'email_self',
                'email_rich',
                'survey_start',
                'survey_campaign_update',
                'survey_campaign_delete',
                'survey_oneshot_send',
            ])
            ->update(['requires_approval' => true]);
    }

    public function down(): void
    {
        Schema::dropIfExists('tool_approvals');
        Schema::table('assistant_tool', function (Blueprint $table) {
            $table->dropColumn('requires_approval');
        });
        Schema::table('tools', function (Blueprint $table) {
            $table->dropColumn('requires_approval');
        });
    }

    private function ensureApprovalTools(): void
    {
        $defs = [
            [
                'name' => 'approval_list',
                'description' => 'List pending tool approvals for this user or conversation. Use before approving or to tell the user what is waiting.',
                'params' => [
                    ['name' => 'conversation_only', 'type' => 'boolean', 'required' => false, 'description' => 'If true, only show items from this conversation'],
                ],
            ],
            [
                'name' => 'approval_check',
                'description' => 'Check whether a queued tool approval is still pending, approved, or rejected. If approval_id is omitted, checks the latest pending item for this conversation or user.',
                'params' => [
                    ['name' => 'approval_id', 'type' => 'integer', 'required' => false, 'description' => 'ID of the approval to check'],
                ],
            ],
            [
                'name' => 'approval_approve',
                'description' => 'Approve a queued tool and run it for real. Call this when the user says to approve, send, or confirm the pending action. If approval_id is omitted, approves the latest pending item for this conversation.',
                'params' => [
                    ['name' => 'approval_id', 'type' => 'integer', 'required' => false, 'description' => 'ID of the approval to run'],
                ],
            ],
            [
                'name' => 'approval_reject',
                'description' => 'Reject a queued tool so it will not run. Call this when the user says to cancel or reject the pending action.',
                'params' => [
                    ['name' => 'approval_id', 'type' => 'integer', 'required' => false, 'description' => 'ID of the approval to reject'],
                    ['name' => 'reason', 'type' => 'string', 'required' => false, 'description' => 'Optional reason'],
                ],
            ],
        ];

        foreach ($defs as $def) {
            $tool = Tool::query()->firstOrCreate(
                ['name' => $def['name']],
                [
                    'description' => $def['description'],
                    'summary' => $def['description'],
                    'strict' => false,
                    'method' => 'post',
                    'source' => 'native',
                    'executor_class' => \App\Services\Executors\ApprovalExecutor::class,
                    'executor_method' => $def['name'],
                    'requires_approval' => false,
                ]
            );
            $tool->update([
                'description' => $def['description'],
                'source' => 'native',
                'executor_class' => \App\Services\Executors\ApprovalExecutor::class,
                'executor_method' => $def['name'],
                'requires_approval' => false,
            ]);
            foreach ($def['params'] as $param) {
                Parameter::query()->updateOrCreate(
                    ['tool_id' => $tool->id, 'name' => $param['name']],
                    [
                        'type' => $param['type'],
                        'required' => $param['required'],
                        'description' => $param['description'],
                    ]
                );
            }
        }
    }
};
