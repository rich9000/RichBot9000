<?php

namespace App\Support;

class SignalRoomGuard
{
    /**
     * @param  array<int, string>  $blockedNames
     */
    public static function allows(?string $groupId, ?string $groupName, string $expectedId, string $expectedName, array $blockedNames): bool
    {
        $groupId = trim((string) $groupId);
        $groupName = trim((string) $groupName);
        $expectedId = trim($expectedId);
        $expectedName = trim($expectedName);

        if ($expectedId === '' || $expectedName === '') {
            return false;
        }

        if (in_array($expectedName, $blockedNames, true) || in_array($groupName, $blockedNames, true)) {
            return false;
        }

        if (! hash_equals($expectedId, $groupId)) {
            return false;
        }

        if ($groupName !== '' && $groupName !== $expectedName) {
            return false;
        }

        return true;
    }
}
