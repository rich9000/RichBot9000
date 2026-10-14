<?php

namespace App\Services;

use App\Models\ConversationPath;
use App\Models\PhoneNumber;

class ConversationPathInboundService
{
    public function findPathIdByTo(?string $to): ?int
    {
        $want = $this->digits($to);
        if ($want === '') {
            return null;
        }
        $last10 = $this->last10($want);

        foreach (ConversationPath::query()->orderBy('id')->get() as $path) {
            foreach ($this->numbersOnPath($path) as $number) {
                $have = $this->digits($number);
                if ($have !== '' && ($have === $want || $this->last10($have) === $last10)) {
                    return (int) $path->id;
                }
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    public function numbersOnPath(ConversationPath $path): array
    {
        $out = [];
        foreach ($this->nodeList($path->nodes) as $node) {
            if (($node['type'] ?? '') !== 'entry') {
                continue;
            }
            $subtype = $node['subtype'] ?? '';
            if ($subtype === 'twilioInbound') {
                $this->collectNumbers($out, $node['content'] ?? []);
            }
            if ($subtype === 'root') {
                $this->collectNumbers($out, $node['options']['twilioInbound'] ?? []);
            }
        }

        return array_values(array_unique(array_filter($out)));
    }

    /**
     * @param  array<int, string>  $out
     * @param  array<string, mixed>  $slot
     */
    private function collectNumbers(array &$out, array $slot): void
    {
        foreach (['phoneNumber', 'phone_number'] as $key) {
            if (! empty($slot[$key])) {
                $out[] = (string) $slot[$key];
            }
        }
        $id = (int) ($slot['phoneNumberId'] ?? $slot['phone_number_id'] ?? 0);
        if ($id < 1) {
            return;
        }
        $line = PhoneNumber::query()->find($id);
        if (! $line) {
            return;
        }
        foreach ($line->dialNumbers() as $number) {
            $out[] = $number;
        }
    }

    /**
     * Enable inbound on the root (or dedicated) entry and set the DID.
     */
    public function setInboundNumber(ConversationPath $path, string $phoneNumber): ConversationPath
    {
        $nodes = $this->nodeList($path->nodes);
        $number = trim($phoneNumber);
        $found = false;
        foreach ($nodes as $i => $node) {
            if (($node['type'] ?? '') !== 'entry') {
                continue;
            }
            $subtype = $node['subtype'] ?? '';
            if ($subtype === 'twilioInbound') {
                $nodes[$i]['content'] = array_merge($node['content'] ?? [], ['phoneNumber' => $number]);
                $found = true;
                break;
            }
            if ($subtype === 'root') {
                $options = $node['options'] ?? [];
                $inbound = $options['twilioInbound'] ?? [];
                $inbound['enabled'] = true;
                $inbound['phoneNumber'] = $number;
                $options['twilioInbound'] = $inbound;
                $nodes[$i]['options'] = $options;
                $found = true;
                break;
            }
        }
        if (! $found) {
            array_unshift($nodes, [
                'id' => 'entry-inbound-'.substr(bin2hex(random_bytes(4)), 0, 8),
                'type' => 'entry',
                'subtype' => 'twilioInbound',
                'content' => ['phoneNumber' => $number],
            ]);
        }
        $path->nodes = $nodes;
        $path->save();

        return $path->fresh();
    }

    public function assignLine(ConversationPath $path, PhoneNumber $line, string $role): ConversationPath
    {
        $key = $role === 'outbound' ? 'twilioOutbound' : 'twilioInbound';
        $subtype = $role === 'outbound' ? 'twilioOutbound' : 'twilioInbound';
        $display = $line->e164 ?: (string) (($line->settings['public_did'] ?? '') ?: $line->number);
        $nodes = $this->nodeList($path->nodes);
        $root = null;
        $dedicated = null;
        foreach ($nodes as $i => $node) {
            if (($node['type'] ?? '') !== 'entry') {
                continue;
            }
            if (($node['subtype'] ?? '') === 'root' && $root === null) {
                $root = $i;
            }
            if (($node['subtype'] ?? '') === $subtype && $dedicated === null) {
                $dedicated = $i;
            }
        }
        if ($root !== null) {
            $options = $nodes[$root]['options'] ?? [];
            $existing = $options[$key] ?? [];
            $options[$key] = array_merge($existing, [
                'enabled' => true,
                'phoneNumberId' => $line->id,
                'phoneNumber' => $display,
            ]);
            $nodes[$root]['options'] = $options;
        } elseif ($dedicated !== null) {
            $content = $nodes[$dedicated]['content'] ?? [];
            $content['phoneNumberId'] = $line->id;
            $content['phoneNumber'] = $display;
            $nodes[$dedicated]['content'] = $content;
        } else {
            array_unshift($nodes, [
                'id' => 'entry-'.$role.'-'.substr(bin2hex(random_bytes(4)), 0, 8),
                'type' => 'entry',
                'subtype' => $subtype,
                'content' => [
                    'phoneNumberId' => $line->id,
                    'phoneNumber' => $display,
                    'initialMessage' => '',
                ],
            ]);
        }
        $path->nodes = $nodes;
        $path->save();

        return $path->fresh();
    }

    public function unassignLine(ConversationPath $path, PhoneNumber $line, string $role): ConversationPath
    {
        $key = $role === 'outbound' ? 'twilioOutbound' : 'twilioInbound';
        $subtype = $role === 'outbound' ? 'twilioOutbound' : 'twilioInbound';
        $nodes = $this->nodeList($path->nodes);
        foreach ($nodes as $i => $node) {
            if (($node['type'] ?? '') !== 'entry') {
                continue;
            }
            if (($node['subtype'] ?? '') === 'root') {
                $options = $node['options'] ?? [];
                $slot = $options[$key] ?? [];
                if ((int) ($slot['phoneNumberId'] ?? 0) === (int) $line->id) {
                    $slot['enabled'] = false;
                    $slot['phoneNumberId'] = null;
                    $slot['phoneNumber'] = '';
                    $options[$key] = $slot;
                    $nodes[$i]['options'] = $options;
                }
            }
            if (($node['subtype'] ?? '') === $subtype) {
                $content = $node['content'] ?? [];
                if ((int) ($content['phoneNumberId'] ?? 0) === (int) $line->id) {
                    $content['phoneNumberId'] = null;
                    $content['phoneNumber'] = '';
                    $nodes[$i]['content'] = $content;
                }
            }
        }
        $path->nodes = $nodes;
        $path->save();

        return $path->fresh();
    }

    /**
     * @return array<int, array{conversation_path_id: int, name: string, role: string}>
     */
    public function assignmentsFor(PhoneNumber $line): array
    {
        $out = [];
        foreach (ConversationPath::query()->orderBy('name')->get() as $path) {
            foreach ($this->nodeList($path->nodes) as $node) {
                if (($node['type'] ?? '') !== 'entry') {
                    continue;
                }
                $subtype = $node['subtype'] ?? '';
                if ($subtype === 'root') {
                    foreach (['twilioInbound' => 'inbound', 'twilioOutbound' => 'outbound'] as $key => $role) {
                        if ((int) ($node['options'][$key]['phoneNumberId'] ?? 0) === (int) $line->id) {
                            $out[] = [
                                'conversation_path_id' => $path->id,
                                'name' => $path->name,
                                'role' => $role,
                            ];
                        }
                    }
                }
                if ($subtype === 'twilioInbound' || $subtype === 'twilioOutbound') {
                    if ((int) ($node['content']['phoneNumberId'] ?? 0) === (int) $line->id) {
                        $out[] = [
                            'conversation_path_id' => $path->id,
                            'name' => $path->name,
                            'role' => $subtype === 'twilioOutbound' ? 'outbound' : 'inbound',
                        ];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function nodeList($nodes): array
    {
        if (! is_array($nodes)) {
            return [];
        }
        if (isset($nodes['nodes']) && is_array($nodes['nodes'])) {
            return array_values($nodes['nodes']);
        }

        return array_is_list($nodes) ? $nodes : array_values($nodes);
    }

    public function digits(?string $number): string
    {
        return preg_replace('/\D+/', '', (string) $number) ?: '';
    }

    public function last10(string $digits): string
    {
        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }
}
