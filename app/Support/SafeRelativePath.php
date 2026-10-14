<?php

namespace App\Support;

class SafeRelativePath
{
    public static function blocked(?string $path): bool
    {
        $path = str_replace('\\', '/', (string) $path);
        if ($path === '' || str_contains($path, "\0")) {
            return $path !== '' && str_contains((string) $path, "\0");
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..' || self::secretName($segment)) {
                return true;
            }
        }

        return false;
    }

    private static function secretName(string $segment): bool
    {
        $name = strtolower($segment);
        if ($name === '.env' || str_starts_with($name, '.env.')) {
            return true;
        }

        return in_array($name, [
            '.git',
            'auth.json',
            'id_rsa',
            'id_dsa',
            'id_ecdsa',
            'id_ed25519',
            'oauth-private.key',
            'oauth-public.key',
        ], true);
    }
}
