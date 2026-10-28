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
     * or anyone when a browser device has no owner yet (they claim it).
     * An enrolled headless device is only claimed with its pairing code.
     */
    public function canClaim(?User $user, ?RemoteRichbot $device): bool
    {
        if (! $user) {
            return false;
        }

        return ! $device
            || ($device->user_id === null && ! $device->isHeadless())
            || $this->canUse($user, $device);
    }

    public static function hashSecret(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * A headless device logging in with the secret it got when it enrolled.
     */
    public function deviceFromSecret(?string $deviceId, ?string $secret): ?RemoteRichbot
    {
        $secret = (string) $secret;
        $device = $this->findByDeviceId($deviceId);
        if (! $device || ! $device->isHeadless() || strlen($secret) < 32) {
            return null;
        }

        return hash_equals($device->device_secret_hash, self::hashSecret($secret)) ? $device : null;
    }

    /**
     * What a headless device needs to know about itself: whether it is claimed,
     * its pairing code while it waits, and its name, assistant and settings.
     */
    public function deviceConfig(RemoteRichbot $device): array
    {
        return [
            'device_id' => $device->remote_richbot_id,
            'claimed' => $device->user_id !== null,
            'pairing_code' => $device->user_id === null ? self::formatPairingCode($device->pairing_code) : null,
            'name' => $device->name,
            'location' => $device->location,
            'owner' => $device->user_id ? $device->user?->name : null,
            'assistant_id' => $device->assistant_id,
            'settings' => is_array($device->settings) ? $device->settings : (object) [],
        ];
    }

    /**
     * Recording settings with defaults. Recording is off until the owner turns it on.
     *
     * @return array{enabled: bool, upload_audio: bool, retention_days: int, server_retention_days: int}
     */
    public static function recordingSettings(RemoteRichbot $device): array
    {
        $settings = is_array($device->settings) ? $device->settings : [];
        $recording = is_array($settings['recording'] ?? null) ? $settings['recording'] : [];

        return [
            'enabled' => (bool) ($recording['enabled'] ?? false),
            'upload_audio' => (bool) ($recording['upload_audio'] ?? true),
            'retention_days' => max(1, min(365, (int) ($recording['retention_days'] ?? 30))),
            'server_retention_days' => max(1, min(365, (int) ($recording['server_retention_days'] ?? 30))),
        ];
    }

    public static function formatPairingCode(?string $code): ?string
    {
        return $code ? substr($code, 0, 3).'-'.substr($code, 3) : null;
    }

    public static function normalizePairingCode(?string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $code));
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
