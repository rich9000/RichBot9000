<?php

namespace App\Services;

use App\Models\Assistant;
use App\Models\RemoteRichbot;
use App\Models\User;
use App\Services\Tools\CatalogAccess;

/**
 * Who may use a remote RichBot, and which assistants a websocket client may start.
 * Shared by the HTTP API and the bare websocket server so both enforce the same rules.
 */
class RemoteRichbotAccess
{
    public function isDeviceAdmin(?User $user): bool
    {
        return $user !== null && ($user->isAdmin() || $user->hasRole('remote_richbot_admin'));
    }

    /**
     * Owner or device admin. An unowned device is only usable by admins until it is claimed.
     */
    public function canUse(?User $user, ?RemoteRichbot $device): bool
    {
        if (! $user || ! $device) {
            return false;
        }
        if ($this->isDeviceAdmin($user)) {
            return true;
        }

        return $device->user_id !== null && (int) $device->user_id === (int) $user->id;
    }

    /**
     * Registering or connecting with a device id: allowed for its owner, an admin,
     * or anyone when the device has no owner yet (they claim it).
     */
    public function canClaim(?User $user, ?RemoteRichbot $device): bool
    {
        if (! $user) {
            return false;
        }

        return ! $device || $device->user_id === null || $this->canUse($user, $device);
    }

    public function findByDeviceId(?string $deviceId): ?RemoteRichbot
    {
        $deviceId = trim((string) $deviceId);

        return $deviceId === '' ? null : RemoteRichbot::query()->where('remote_richbot_id', $deviceId)->first();
    }

    /**
     * Assistants a websocket client may start. Admin-mode assistants are only reachable
     * through a verified phone call. Anonymous clients may only start public assistants that have no tools.
     */
    public function mayStartAssistant(?User $user, $assistantId): bool
    {
        if (! is_numeric($assistantId)) {
            return false;
        }
        $assistant = Assistant::query()->find((int) $assistantId);
        if (! $assistant) {
            return false;
        }
        if (app(AdminCaller::class)->isAdminAssistant((int) $assistant->id)) {
            return false;
        }
        if ($user) {
            return CatalogAccess::mayUseAssistant($user, $assistant);
        }

        // Anonymous relays run tools as the assistant's owner, so strangers only get
        // public assistants with no tools at all (attached or lent by skills).
        return (bool) $assistant->is_public
            && $assistant->tools()->doesntExist()
            && app(AssistantSkills::class)->lentTools($assistant)->isEmpty();
    }
}
