<?php

namespace App\Http\Controllers;

use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AppDownloadController extends Controller
{
    public function page()
    {
        return view('download', ['apk' => $this->meta()]);
    }

    public function android(): BinaryFileResponse
    {
        $meta = $this->meta();
        if (! $meta['available'] || ! is_file($meta['path'])) {
            abort(404, 'Android package is not published yet.');
        }

        return response()->download(
            $meta['path'],
            $meta['download_name'],
            ['Content-Type' => 'application/vnd.android.package-archive']
        );
    }

    private function meta(): array
    {
        $jsonPath = public_path('downloads/android.json');
        $apkPath = public_path('downloads/richbot-android.apk');
        $data = is_file($jsonPath) ? json_decode((string) file_get_contents($jsonPath), true) : null;
        $data = is_array($data) ? $data : [];

        $version = (string) ($data['version'] ?? $this->gradleVersion('versionName') ?? 'unknown');
        $versionCode = (int) ($data['versionCode'] ?? $this->gradleVersion('versionCode') ?? 0);
        $builtAt = $data['built_at'] ?? (is_file($apkPath) ? date(DATE_ATOM, filemtime($apkPath)) : null);
        $available = is_file($apkPath);

        return [
            'available' => $available,
            'path' => $apkPath,
            'version' => $version,
            'version_code' => $versionCode,
            'built_at' => $builtAt,
            'built_label' => $builtAt ? Carbon::parse($builtAt)->timezone(config('app.timezone'))->toDayDateTimeString() : null,
            'size_bytes' => $available ? filesize($apkPath) : 0,
            'size_label' => $available ? $this->sizeLabel(filesize($apkPath)) : null,
            'download_name' => 'richbot-'.$version.'.apk',
        ];
    }

    private function gradleVersion(string $key): ?string
    {
        $gradle = base_path('native/android/app/build.gradle');
        if (! is_file($gradle)) {
            return null;
        }
        if (! preg_match('/'.preg_quote($key, '/').'\s+(\S+)/', (string) file_get_contents($gradle), $match)) {
            return null;
        }

        return trim($match[1], " \t\"'");
    }

    private function sizeLabel(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        $mb = $bytes / 1048576;

        return number_format($mb, $mb >= 10 ? 0 : 1).' MB';
    }
}
