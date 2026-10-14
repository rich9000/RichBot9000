<?php

namespace App\Support;

use App\Models\Conversation;

/**
 * Starts `ai-jobs:run` in the background for a headless job conversation
 * (one started by runPlaybook with an assistant_id: cronbot, queue, meeting,
 * survey, API, or a voice call starting a run elsewhere). Nobody has that
 * chat open, so nothing else would run its turns.
 */
class AiJobRunner
{
    public const STATE_KEY = 'ai_job_headless';

    /** @var array<int, string> Conversation ids kicked while running tests. */
    public static array $kicked = [];

    public static function markHeadless(Conversation $conversation): void
    {
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        $state[self::STATE_KEY] = true;
        $conversation->path_state = $state;
        $conversation->save();
    }

    public static function isHeadless(Conversation $conversation): bool
    {
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];

        return ! empty($state[self::STATE_KEY]);
    }

    public static function kick(Conversation $conversation): void
    {
        if (app()->runningUnitTests()) {
            self::$kicked[] = (string) $conversation->id;

            return;
        }

        BackgroundArtisan::start('ai_job_'.$conversation->id, ['ai-jobs:run', (string) $conversation->id]);
    }
}
