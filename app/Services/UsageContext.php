<?php

namespace App\Services;

use Illuminate\Support\Facades\Auth;

class UsageContext
{
    private static ?int $userId = null;

    private static ?string $conversationId = null;

    private static int $depth = 0;

    public static function set(?int $userId, ?string $conversationId): void
    {
        self::$userId = $userId;
        self::$conversationId = $conversationId;
    }

    public static function clear(): void
    {
        self::$userId = null;
        self::$conversationId = null;
        self::$depth = 0;
    }

    public static function using(?int $userId, ?string $conversationId, callable $callback): mixed
    {
        $prevUser = self::$userId;
        $prevConversation = self::$conversationId;
        self::$userId = $userId ?? $prevUser;
        self::$conversationId = $conversationId ?? $prevConversation;
        self::$depth++;
        try {
            return $callback();
        } finally {
            self::$depth--;
            if (self::$depth <= 0) {
                self::$userId = null;
                self::$conversationId = null;
                self::$depth = 0;
            } else {
                self::$userId = $prevUser;
                self::$conversationId = $prevConversation;
            }
        }
    }

    public static function userId(): ?int
    {
        if (self::$userId) {
            return self::$userId;
        }
        $id = Auth::id();

        return $id ? (int) $id : null;
    }

    public static function conversationId(): ?string
    {
        return self::$conversationId;
    }
}
