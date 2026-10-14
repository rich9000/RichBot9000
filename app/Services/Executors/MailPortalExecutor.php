<?php

namespace App\Services\Executors;

use App\Services\MailPortalService;
use Exception;
use Illuminate\Support\Facades\Validator;

class MailPortalExecutor
{
    private $user;
    private $conversation;

    public function __construct($user = null)
    {
        $this->user = $user;
    }

    public function setConversation($conversation)
    {
        $this->conversation = $conversation;
    }

    public function mail_domains_list($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        try {
            $overview = app(MailPortalService::class)->overview();
            $domains = array_map(function (array $row) {
                unset($row['addresses']);

                return $row;
            }, $overview['domains'] ?? []);

            return [
                'success' => true,
                'data' => [
                    'managed_domains' => $overview['managed_domains'] ?? [],
                    'domains' => $domains,
                ],
            ];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function mail_mailboxes_list($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        try {
            $domain = trim((string) ($arguments['domain'] ?? ''));
            $rows = app(MailPortalService::class)->listMailboxes($domain !== '' ? $domain : null);

            return ['success' => true, 'data' => $rows];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function mail_mailbox_create($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        $validator = Validator::make($arguments, [
            'domain' => 'required|string|max:255',
            'local_part' => 'required|string|max:64',
            'password' => 'nullable|string|min:8|max:128',
            'name' => 'nullable|string|max:255',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            return ['success' => true, 'data' => app(MailPortalService::class)->createMailbox($arguments)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function mail_mailbox_delete($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        $validator = Validator::make($arguments, [
            'email' => 'required|email',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            return ['success' => true, 'data' => app(MailPortalService::class)->deleteMailbox($arguments['email'])];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function mail_mailbox_reset_password($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        $validator = Validator::make($arguments, [
            'email' => 'required|email',
            'password' => 'nullable|string|min:8|max:128',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            return [
                'success' => true,
                'data' => app(MailPortalService::class)->resetMailboxPassword(
                    $arguments['email'],
                    $arguments['password'] ?? null
                ),
            ];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function mail_messages_list($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        $validator = Validator::make($arguments, [
            'email' => 'required|email',
            'password' => 'required|string',
            'limit' => 'nullable|integer|min:1|max:100',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $rows = app(MailPortalService::class)->listMessages(
                $arguments['email'],
                $arguments['password'],
                isset($arguments['limit']) ? (int) $arguments['limit'] : 25
            );

            return ['success' => true, 'data' => $rows];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function mail_message_get($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        $validator = Validator::make($arguments, [
            'email' => 'required|email',
            'password' => 'required|string',
            'id' => 'required|string',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $row = app(MailPortalService::class)->getMessage(
                $arguments['email'],
                $arguments['password'],
                $arguments['id']
            );

            return ['success' => true, 'data' => $row];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'mail_domains_list',
                'description' => 'List managed mail domains and their live status from the mail server (MX, SPF, DKIM, DMARC). Only configured managed domains are returned.',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'mail_mailboxes_list',
                'description' => 'List mailboxes on a managed domain. Omit domain to list every managed domain.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'domain', 'type' => 'string', 'required' => false, 'description' => 'Domain such as richbot9000.com'],
                ],
            ],
            [
                'name' => 'mail_mailbox_create',
                'description' => 'Create a mailbox on a managed domain. Applies immediately on the mail server. If password is omitted, a random password is generated and returned once.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'domain', 'type' => 'string', 'required' => true, 'description' => 'Managed domain, e.g. richbot9000.com'],
                    ['name' => 'local_part', 'type' => 'string', 'required' => true, 'description' => 'Mailbox name before @'],
                    ['name' => 'password', 'type' => 'string', 'required' => false, 'description' => 'Mailbox password, min 8 characters. Random if omitted.'],
                    ['name' => 'name', 'type' => 'string', 'required' => false, 'description' => 'Display name'],
                ],
            ],
            [
                'name' => 'mail_mailbox_delete',
                'description' => 'Delete a mailbox on a managed domain. Applies immediately. Only delete when the user clearly asks.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'email', 'type' => 'string', 'required' => true, 'description' => 'Full mailbox address'],
                ],
            ],
            [
                'name' => 'mail_mailbox_reset_password',
                'description' => 'Reset a mailbox password on a managed domain. Applies immediately. If password is omitted, a random password is generated and returned once. Only reset when the user clearly asks.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'email', 'type' => 'string', 'required' => true, 'description' => 'Full mailbox address'],
                    ['name' => 'password', 'type' => 'string', 'required' => false, 'description' => 'New password, min 8 characters. Random if omitted.'],
                ],
            ],
            [
                'name' => 'mail_messages_list',
                'description' => 'List recent messages in a mailbox via IMAP on the mail server. Requires the mailbox password.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'email', 'type' => 'string', 'required' => true, 'description' => 'Full mailbox address'],
                    ['name' => 'password', 'type' => 'string', 'required' => true, 'description' => 'Mailbox password'],
                    ['name' => 'limit', 'type' => 'integer', 'required' => false, 'description' => 'Max messages to return, default 25'],
                ],
            ],
            [
                'name' => 'mail_message_get',
                'description' => 'Read one message from a mailbox via IMAP. Requires the mailbox password and message id from mail_messages_list.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'email', 'type' => 'string', 'required' => true, 'description' => 'Full mailbox address'],
                    ['name' => 'password', 'type' => 'string', 'required' => true, 'description' => 'Mailbox password'],
                    ['name' => 'id', 'type' => 'string', 'required' => true, 'description' => 'Message id or uid from mail_messages_list'],
                ],
            ],
        ];
    }

    private function admin(): bool
    {
        return $this->user && method_exists($this->user, 'isAdmin') && $this->user->isAdmin();
    }
}
