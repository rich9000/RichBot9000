<?php

use App\Models\Tool;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Tool::query()
            ->where('name', 'survey_campaign_contacts_add')
            ->update(['requires_approval' => true]);
    }

    public function down(): void
    {
        Tool::query()
            ->where('name', 'survey_campaign_contacts_add')
            ->update(['requires_approval' => false]);
    }
};
