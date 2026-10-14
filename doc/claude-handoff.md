# Claude handoff: RichBot open work

Last updated: 2026-10-13 (Tue). Owner: Rich Carroll.

This folder is the **live site** (php-fpm, no config cache). Edits go live immediately.
Read `.claude/skills/richbot-phone/SKILL.md` first. It maps calls, admin modes, remote RichBots, skills, and playbooks.

## Rules for picking this up

- Run `php artisan test` before and after any change. It uses the live MySQL inside DatabaseTransactions. Expect 122 passing tests (as of 2026-10-13).
- Back up DB rows (JSON in `storage/app/`) before changing them.
- Never place real calls or SMS from tinker (`admin_callback` and `placeCallback` ring Rich's phone).
- `bare:server` (`systemctl restart richbot-bare-server`) only reloads on restart. Check there are no live calls first with `ps -eo cmd | grep -c "^/usr/bin/php .*artisan bare:assistant-v2"`, and ask Rich before restarting.
- Do not commit, push, or delete without Rich saying so.
- Do not use Morgan's desk token (in RichBot) or Cursor's tokens (`.cursor/mcp.json`) as your own identity.

## Checks to run first (safe to do alone)

1. `php artisan test`, which must be all green.
2. `systemctl is-active richbot-bare-server`, and confirm port 9502 is listening.
3. Errors since the last check: `grep -n "local.ERROR" storage/logs/laravel.log | tail -40`. Look especially for `[AdminCaller]`, `[OPENAI RELAY V2]`, `[SERVER]`, `[ai-jobs:run]`, `[AssistantSkills]`, and `[RemoteRichbotSenses]`.
4. Twilio alerts in the last day (read-only, via `Twilio\Rest\Client` monitor alerts). Error 12300 means a webhook returned something other than TwiML.
5. Headless playbook runs: `ls -t storage/logs/ai_job_*.log | head` and check for failures.

Report what you found. Fix only clear, small breakages that the tests cover. Leave everything else for Rich.

## Ready to do (no decision needed)

- [ ] Nothing ready right now. Everything below needs Rich.

## Needs Rich (ask, don't do)

- [x] **Committed** on branch `claude/checkpoint-2026-10-13` (not pushed): `02b4c25` holds the earlier uncommitted work plus shared files with 10-13 edits, and `704f55a` holds the files new on 10-13. DB backup: `/var/www/html/backups/db/richbot9000_db_2026-10-14_013634.sql.gz`. Next: decide whether to push and merge.
- [ ] **Live test:** callback, then "switch to builder mode", then "list the phone menus".
- [ ] **Live test:** open `/app/remote-richbot` on a device and ask "look out RichBot N".
- [ ] **AI Solutions account (user 111) needs its own remote RichBot.** Phone Morgan acts as 111 and owns no devices.
- [ ] **Desk token (Morgan, token #56)** has `crm:read` only. CRM writes and desk playbook runs are refused. Widen the scope on aisolutionskc.com, or remove those tools.
- [ ] **Claude Code's own desk login:** a "Claude Code RichBot" token plus a project `.mcp.json` that reads the env var `AISKC_TASKS_TOKEN`.
- [ ] **Public 866 line:** Morgan Scheduling (119) can list and update any appointment on account 111. Consider a book-only public copy.
- [ ] **Morgan CEO (117)** still has 56 desk tools with no approval. It's off the menu; remove them?
- [ ] **Which account admin mode acts as:** 111 now, or switch to Rich (5) for real site control.
- [ ] **Delete the test skills** 14 "MCP skill test" and 16 "Test QA Skill".
- [ ] **Optional:** publish attached skills on MCP servers as resources.
- [ ] **Optional:** playbooks for Rich's repeat jobs (he'll name them).

## Bug sweep 2026-10-14: still open

Fixed on 10-14 (uncommitted):
- the executor endpoint is admin-only
- the file sandbox moved out of the app folder
- file and code tools are admin-only
- call start and text-to-speech need a login, with a TTS length cap
- the request-approval and file-browser endpoints are admin-only
- tokens are redacted from logs
- ping host check, ffmpeg escaping, a null check in bare:server
Tests are in `SecurityHardeningTest`.

- [ ] **Restart bare:server** to load its log-redaction fix (ask Rich, check for live calls first).
- [ ] **High: Twilio webhooks aren't signature-checked.** `twilio.verify` reads `services.twilio.auth_token`, which is commented out. Plan: point it at `services.twilio.token`, run log-only for a day of real calls, then enforce on `/api/conversation-path-call/*`, `/api/voice/*` and `/api/bare/call/conversation/*/handle`.
- [ ] Audio file links (`/api/audio-files/{id}/serve`) are public with guessable ids. Twilio needs them, so switch to signed URLs.
- [ ] `/api/bare/call/{id}/end` and `/status` need no login (they need a Twilio CallSid). The public survey page uses them.
- [ ] `.env` on production has `APP_ENV=local` and `LOG_LEVEL=debug`. `laravel.log` is about 130 MB with personal data. Rotate or trim it, and consider `production`/`info`.
- [ ] Open registration (`/api/register`). Intended?
- [ ] The file sandbox (`storage/app/sandbox`) is shared by all admins.
- [ ] Another worker is editing usage tracking (UsageContext and others, uncommitted). Don't commit their files with ours.

## Done on 2026-10-13 (for context)

Headless playbook runner (`ai-jobs:run`), job-scoped tool grants, Morgan admin mode (verify, callback, four modes, `switch_admin_mode`), call hang-up waits for the goodbye, the voice tool-schema fix, the TwiML hang-up at the end of a path, remote RichBot security (API plus websocket), look/listen/say tools, skills reaching assistants (`open_skill` plus an index), skills carrying tools (`skill_tool`), and anonymous websocket starts limited to tool-less public assistants.
