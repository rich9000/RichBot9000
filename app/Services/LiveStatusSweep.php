<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Meeting;
use App\Models\SurveyCampaign;

class LiveStatusSweep
{
    /**
     * Close work that is still marked live after its time has passed.
     * Status only. This does not send mail or run takeaway assistants.
     */
    public function run(): array
    {
        return [
            'calls_ended' => $this->endStaleCalls(),
            'conversations_idled' => $this->idleStaleConversations(),
            'meetings_ended' => $this->endFinishedMeetings(),
            'campaigns_demoted' => $this->demoteDraftCampaigns(),
            'campaigns_completed' => $this->completePastCampaigns(),
        ];
    }

    private function endStaleCalls(): int
    {
        return Conversation::query()
            ->where('status', 'active')
            ->whereIn('type', ['phone_call', 'survey_call'])
            ->where('updated_at', '<', now()->subHours(2))
            ->update(['status' => 'ended']);
    }

    private function idleStaleConversations(): int
    {
        return Conversation::query()
            ->where('status', 'active')
            ->whereNotIn('type', ['phone_call', 'survey_call'])
            ->where('updated_at', '<', now()->subHours(24))
            ->update(['status' => 'idle']);
    }

    private function endFinishedMeetings(): int
    {
        $count = 0;
        $meetings = Meeting::query()->whereIn('status', ['live', 'scheduled'])->get();
        foreach ($meetings as $meeting) {
            if (! $meeting->scheduleEnded()) {
                continue;
            }
            $endedAt = $meeting->starts_at->copy()->addMinutes((int) ($meeting->duration_minutes ?: 60));
            $meeting->forceFill([
                'status' => 'ended',
                'ended_at' => $meeting->ended_at ?: $endedAt,
            ])->save();
            $count++;
        }

        return $count;
    }

    private function demoteDraftCampaigns(): int
    {
        return SurveyCampaign::query()
            ->where('status', 'active')
            ->whereHas('survey', function ($query) {
                $query->where('status', 'draft');
            })
            ->update(['status' => 'pending']);
    }

    private function completePastCampaigns(): int
    {
        return SurveyCampaign::query()
            ->where('status', 'active')
            ->whereNotNull('end_date')
            ->whereDate('end_date', '<', now()->toDateString())
            ->update(['status' => 'completed']);
    }
}
