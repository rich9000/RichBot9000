<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SignalServer extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'audience',
        'group_name',
        'group_id',
        'listener',
        'easy_mode_page',
        'assistant_id',
        'conversation_path_id',
        'sender_name',
        'status',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assistant(): BelongsTo
    {
        return $this->belongsTo(Assistant::class);
    }

    public function conversationPath(): BelongsTo
    {
        return $this->belongsTo(ConversationPath::class);
    }

    public function shouldHandle(string $message): bool
    {
        $message = trim($message);
        if ($message === '' || $this->status !== 'active') {
            return false;
        }

        foreach (array_unique(array_filter([
            $this->sender_name,
            'Richbot',
            'Easy mode',
        ])) as $name) {
            if (str_starts_with($message, $name.':')) {
                return false;
            }
        }

        return true;
    }
}
