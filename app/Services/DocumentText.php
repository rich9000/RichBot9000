<?php

namespace App\Services;

class DocumentText
{
    public static function extract(string $path, string $mime = '', string $originalName = ''): string
    {
        $ext = strtolower(pathinfo($originalName ?: $path, PATHINFO_EXTENSION));
        $mime = strtolower($mime);

        if (in_array($ext, ['txt', 'md', 'csv', 'json', 'xml', 'html', 'htm', 'log'], true)
            || str_starts_with($mime, 'text/')
            || in_array($mime, ['application/json', 'application/xml'], true)) {
            $raw = (string) file_get_contents($path);
            if ($ext === 'html' || $ext === 'htm' || $mime === 'text/html') {
                return trim(html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }

            return self::clip($raw);
        }

        if ($ext === 'pdf' || $mime === 'application/pdf') {
            return self::clip(self::fromPdf($path));
        }

        if ($ext === 'docx' || $mime === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document') {
            return self::clip(self::fromDocx($path));
        }

        return '';
    }

    private static function fromPdf(string $path): string
    {
        $bin = trim((string) shell_exec('command -v pdftotext'));
        if ($bin !== '') {
            $out = sys_get_temp_dir().'/rb-pdf-'.uniqid('', true).'.txt';
            $cmd = escapeshellarg($bin).' -layout '.escapeshellarg($path).' '.escapeshellarg($out).' 2>/dev/null';
            shell_exec($cmd);
            $text = is_file($out) ? (string) file_get_contents($out) : '';
            @unlink($out);

            return $text;
        }

        return '';
    }

    private static function fromDocx(string $path): string
    {
        if (! class_exists(\ZipArchive::class)) {
            return '';
        }
        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            return '';
        }
        $xml = $zip->getFromName('word/document.xml') ?: '';
        $zip->close();
        if ($xml === '') {
            return '';
        }
        $xml = preg_replace('/<\/w:p>/', "\n", $xml) ?? $xml;

        return trim(html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private static function clip(string $text): string
    {
        $text = trim(preg_replace("/[ \t]+/u", ' ', str_replace("\r\n", "\n", $text)) ?? $text);
        if (strlen($text) > 400000) {
            return substr($text, 0, 400000)."\n\n[truncated]";
        }

        return $text;
    }
}
