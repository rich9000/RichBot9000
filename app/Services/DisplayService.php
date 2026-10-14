<?php

namespace App\Services;

use App\Models\Display;
use App\Models\Parameter;
use App\Models\Tool;
use App\Models\User;
use Illuminate\Support\Str;

class DisplayService
{
    public const MAX_HTML_BYTES = 50000;

    public function listForUser(User $user)
    {
        return Display::query()
            ->where('user_id', $user->id)
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn (Display $row) => $this->present($row, false));
    }

    public function findForUser(User $user, $idOrName): ?Display
    {
        $query = Display::query()->where('user_id', $user->id);
        if (is_numeric($idOrName) && (int) $idOrName > 0) {
            $byId = (clone $query)->where('id', (int) $idOrName)->first();
            if ($byId) {
                return $byId;
            }
        }

        $name = $this->normalizeName((string) $idOrName);

        return $query->where('name', $name)->first();
    }

    public function upsertForUser(User $user, array $arguments): Display
    {
        $name = $this->normalizeName($arguments['display_name'] ?? $arguments['name'] ?? 'main');
        $html = (string) ($arguments['html_content'] ?? $arguments['content'] ?? '');
        if (strlen($html) > self::MAX_HTML_BYTES) {
            throw new \InvalidArgumentException('HTML is too large. Keep the display under 50 KB.');
        }

        $display = Display::query()->firstOrNew([
            'user_id' => $user->id,
            'name' => $name,
        ]);
        $display->content = $html;
        if (array_key_exists('audio_url', $arguments)) {
            $audio = $arguments['audio_url'];
            $display->audio_url = is_string($audio) && $audio !== '' ? $audio : null;
        }
        $display->status = 1;
        $display->save();

        return $display;
    }

    public function present(Display $display, bool $full = true): array
    {
        $content = (string) ($display->content ?? '');
        $payload = [
            'id' => $display->id,
            'name' => $display->name,
            'status' => (int) $display->status,
            'audio_url' => $display->audio_url,
            'updated_at' => optional($display->updated_at)?->toIso8601String(),
            'preview' => $this->previewText($content),
            'empty' => trim($content) === '' || $content === 'No content',
            'app_url' => url('/app/displays/'.$display->id),
            'share_url' => $this->shareUrl($display),
        ];
        if ($full) {
            $payload['content'] = $content;
            $payload['html_document'] = $this->wrapHtml($content);
        }

        return $payload;
    }

    public function shareSignature(Display $display): string
    {
        return substr(hash_hmac('sha256', 'display:'.$display->id, (string) config('app.key')), 0, 32);
    }

    public function shareUrl(Display $display): string
    {
        return url('/d/'.$display->id.'/'.$this->shareSignature($display));
    }

    public function findShared($id, ?string $signature): ?Display
    {
        $display = Display::query()->find($id);
        if (! $display || ! $signature) {
            return null;
        }
        if (! hash_equals($this->shareSignature($display), $signature)) {
            return null;
        }

        return $display;
    }

    public function previewText(string $content): string
    {
        $spaced = preg_replace('/<\\s*br\\s*\\/?>/i', ' ', $content);
        $spaced = preg_replace('/<\\/(?:h\\d|p|li|div|tr|section)>/i', ' ', (string) $spaced);
        $text = trim(preg_replace('/\\s+/', ' ', strip_tags((string) $spaced)) ?: '');
        if ($text === '') {
            return 'Empty';
        }
        if (mb_strlen($text) <= 220) {
            return $text;
        }
        $cut = mb_substr($text, 0, 220);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > 80) {
            $cut = mb_substr($cut, 0, $space);
        }

        return rtrim($cut, " \t.,;:").'…';
    }

    public function wrapHtml(string $html): string
    {
        $html = trim($html);
        if ($html === '' || $html === 'No content') {
            return $this->emptyDocument();
        }
        if (preg_match('/<html[\s>]/i', $html)) {
            return $html;
        }

        $css = $this->defaultCss();

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1">'
            .'<style>'.$css.'</style></head><body>'.$html.'</body></html>';
    }

    public function ensureTools(): void
    {
        $schema = [
            [
                'name' => 'update_display',
                'description' => 'Push live HTML onto this user\'s display screen. Use for scoreboards, checklists, posters, dashboards, forms, or any visual the user should see on a TV, tablet, or the Displays page. Keep HTML self-contained with inline CSS. Do not put the HTML in the chat reply.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'html_content', 'type' => 'string', 'required' => true, 'description' => 'Self-contained HTML fragment or document. Inline CSS. No external scripts. Under 50 KB. Large type, high contrast, good on a TV.'],
                    ['name' => 'display_name', 'type' => 'string', 'required' => false, 'description' => 'Short name for this screen. Default main. Use a new name only if they asked for a second screen.'],
                    ['name' => 'audio_url', 'type' => 'string', 'required' => false, 'description' => 'Optional URL of a short audio clip to play when this content appears.'],
                ],
            ],
            [
                'name' => 'get_display',
                'description' => 'Read the current HTML on one of this user\'s displays.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'display_name', 'type' => 'string', 'required' => false, 'description' => 'Display name. Default main.'],
                ],
            ],
            [
                'name' => 'list_displays',
                'description' => 'List this user\'s live HTML displays.',
                'strict' => true,
                'parameters' => [],
            ],
        ];

        foreach ($schema as $toolData) {
            $tool = Tool::query()->firstOrNew(['name' => $toolData['name']]);
            $tool->fill([
                'description' => $toolData['description'],
                'strict' => $toolData['strict'] ?? true,
                'source' => 'native',
                'executor_class' => \App\Services\Executors\DisplayExecutor::class,
                'executor_method' => $toolData['name'],
            ]);
            $tool->save();
            $keep = [];
            foreach ($toolData['parameters'] as $param) {
                $keep[] = $param['name'];
                Parameter::query()->updateOrCreate(
                    ['tool_id' => $tool->id, 'name' => $param['name']],
                    [
                        'type' => $param['type'] ?? 'string',
                        'description' => $param['description'] ?? '',
                        'required' => (bool) ($param['required'] ?? false),
                    ]
                );
            }
            if ($keep) {
                Parameter::query()->where('tool_id', $tool->id)->whereNotIn('name', $keep)->delete();
            }
        }
    }

    public function normalizeName(?string $name): string
    {
        $name = trim((string) $name);
        $name = preg_replace('/[^\pL\pN _.-]+/u', '', $name) ?: '';
        $name = trim(preg_replace('/\s+/', ' ', $name));
        if ($name === '') {
            return 'main';
        }

        return Str::limit($name, 80, '');
    }

    private function emptyDocument(): string
    {
        $css = $this->defaultCss();
        $body = '<p class="rb-empty">Nothing on this screen yet. Ask the assistant to put something here.</p>';

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1">'
            .'<style>'.$css.'</style></head><body>'.$body.'</body></html>';
    }

    private function defaultCss(): string
    {
        return 'html,body{margin:0;padding:0;min-height:100%;background:#0b0b0c;color:#e8e8ea;'
            .'font-family:Figtree,system-ui,sans-serif;line-height:1.45}'
            .'body{padding:clamp(1rem,3vw,2.5rem);box-sizing:border-box}'
            .'h1,h2,h3{font-family:Orbitron,Figtree,sans-serif;letter-spacing:.03em;margin:0 0 .6rem}'
            .'h1{font-size:clamp(1.8rem,5vw,3.2rem)}h2{font-size:clamp(1.3rem,3vw,2rem)}'
            .'p,li{font-size:clamp(1.05rem,2.2vw,1.35rem)}'
            .'a{color:#5ce1ff}table{width:100%;border-collapse:collapse;margin:1rem 0}'
            .'th,td{border-bottom:1px solid #2a2a2e;padding:.65rem .8rem;text-align:left}'
            .'th{color:#9a9aa3;font-size:.85rem;text-transform:uppercase;letter-spacing:.04em}'
            .'.card,.panel{background:#141416;border:1px solid #2a2a2e;border-radius:12px;padding:1rem 1.1rem;margin:.75rem 0}'
            .'.rb-empty{color:#9a9aa3;font-size:1.15rem}';
    }
}
