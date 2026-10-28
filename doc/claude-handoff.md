# Claude handoff: RichBot open work

Last updated: 2026-10-13 (Tue). Owner: Rich Carroll.

This folder is the **live site** (php-fpm, no config cache). Edits go live immediately.
Read `.claude/skills/richbot-phone/SKILL.md` first. It maps calls, admin modes, remote RichBots, skills, and playbooks.

## Rules for picking this up

- Run `php8.3 artisan test` before and after any change. It uses the live MySQL inside DatabaseTransactions. Expect 144 passing and 16 skipped (as of 2026-10-22).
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

- [x] **2026-10-22: bare:server restored on PHP 8.3.** An `apt upgrade` at 16:22 moved the `php` alternative to php8.4, which had no OpenSwoole, so from 21:57 the relay crash-looped. The unit now runs `/usr/bin/php8.3` (backup `/var/www/html/backups/richbot-bare-server.service.2026-10-22.bak`). Spawned workers use `config('app.php_binary')` = `PHP_CLI_BINARY=/usr/bin/php8.3` in `.env` (backup `storage/app/backup_env_2026-10-22`). `php` on the box is 8.4; use `php8.3 artisan` for anything that touches the relay.
- [ ] **PHP 8.4 relay trial failed (2026-10-22).** `php8.4-openswoole` 25.2.0 is installed and the suite passes on 8.4. On a real call (CA214734e3ff38fdec9a34bfc3a2b1ce56, path 17 to Morgan 119), Twilio dropped the media stream with 31951 (invalid message) as soon as the greeting audio started, so the path ended and hung up. Under 8.3 (hand-built OpenSwoole 22.1.2), calls hold a conversation; 31951 alerts also appear there but aren't fatal. Suspect: the outgoing `media` frame (`streamSid` from the OpenSwoole Table, BareWebsocketServer.php around line 1812) or a push/opcode change in OpenSwoole 25. Rolled back to 8.3. Investigate before trying 8.4 again.
- [x] **2026-10-22: 785 now runs path 17.** +17853699633's Voice URL is `.../conversation-path-call/start/17` in Twilio and in phone_numbers row 7 (was start/3; backup `storage/app/backup_phone_number_7_2026-10-22.json`). Twilio has no record of calls to 785 since 2026-10-16 16:19, so if it still doesn't ring through, the problem is carrier-side.
- [x] **Committed** on branch `claude/checkpoint-2026-10-13` (not pushed): `02b4c25` holds the earlier uncommitted work plus shared files with 10-13 edits, and `704f55a` holds the files new on 10-13. DB backup: `/var/www/html/backups/db/richbot9000_db_2026-10-14_013634.sql.gz`. Next: decide whether to push and merge.
- [ ] **Live test:** callback, then "switch to builder mode", then "list the phone menus".
- [ ] **Live test:** open `/app/remote-richbot` on a device and ask "look out RichBot N".
- [ ] **AI Solutions account (user 111) needs its own remote RichBot.** Phone Morgan acts as 111 and owns no devices.
- [ ] **Desk token (Morgan, token #56)** has `crm:read` only. CRM writes and desk playbook runs are refused. Widen the scope on aisolutionskc.com, or remove those tools.
- [x] **Claude Code's own desk login (2026-10-19):** Sanctum token #68 "claude-code-mcp" on Rich's aisolutionskc.com account (user 3), with scopes tasks read/write/comment and research/crm/board read, no verify. It expires 2027-01-17. The value is in `.claude/settings.local.json` (gitignored, mode 600) as `AISKC_TASKS_TOKEN`, which `.mcp.json` reads. Revoke it by deleting personal_access_tokens id 68.
- [ ] **Public 866 line:** Morgan Scheduling (119) can list and update any appointment on account 111. Consider a book-only public copy.
- [ ] **Morgan CEO (117)** still has 56 desk tools with no approval. It's off the menu; remove them?
- [ ] **Which account admin mode acts as:** 111 now, or switch to Rich (5) for real site control.
- [ ] **Delete the test skills** 14 "MCP skill test" and 16 "Test QA Skill".
- [ ] **Optional:** publish attached skills on MCP servers as resources.
- [ ] **Optional:** playbooks for Rich's repeat jobs (he'll name them).

## Headless RichBot device (2026-10-27): live

- Client in `clients/richbot-pi/` (Python, `install.sh`, systemd `richbot-device`, `display.html` dashboard on :8080). It enrolls with no account (`POST /api/remote-richbots/enroll`), logs in to the websocket with `?device_secret=`, shows and says a pairing code, and is claimed with `POST /api/remote-richbots/claim` (Pair box on `/app/remote-richbots`). Device speech: `POST /api/remote-richbots/device/speech` with `X-Richbot-Device`/`X-Richbot-Secret`.
- Migration `2026_10_27_120000_add_device_pairing_to_remote_richbots` is run (backup `storage/app/backup_remote_richbots_2026-10-27.json`). Tests: `RemoteRichbotPairingTest`.
- `richbot-bare-server` was restarted 2026-10-27 19:33 with the device-secret login (no connections were open). `bare:server --port=` now exists for side test servers.
- Test box: OptiPlex 192.168.0.156, hostname `remote-richbot-002` (root SSH from this server), device row 287, owner user 5, on the live server. look and say passed through `RemoteRichbotSenses` (run tinker tests inside `UsageContext::using(5, ...)` or vision is refused). Its display boots Chromium to `http://127.0.0.1/richbot.html` (autostart and kiosk script backups in `/root`); the kiosk script now clears a stale Chromium profile lock.
- 2026-10-28: the Pair box and Recordings card are live. Built from a copy of the tree with the four 10-19 MCP front-end files at HEAD (so the unfinished MCP screens are not shipped); new assets were added beside the old ones and only `public/build/manifest.json` was swapped (backup `storage/app/backup_build_manifest_2026-10-28.json`). A plain `npm run build` would still ship the MCP screens.
- OptiPlex runs Ubuntu 26.04.1. Its power profile was `power-saver` (CPU pinned at 800 MHz); set to `balanced` 2026-10-28. Whisper models in `/var/lib/whisper/models` (Ubuntu `whisper.cpp` package; Raspberry Pi OS has no package, so a Pi records without transcripts until whisper.cpp is built there).
- Recording (client 0.2.0, 2026-10-28): owner turns it on at `settings.recording` (`PATCH /remote-richbots/{id}/settings`, which now queues a `configure` command for headless devices). One 48 kHz `arecord` feeds the assistant stream (24 kHz) and the recorder (16 kHz). Adaptive-noise VAD cuts speech segments (max 30 s), base.en transcribes at once (`device_transcript` over the websocket runs keyword triggers; live text upserts via `POST /api/remote-richbots/device/recordings`), then small.en-q5_1 (nice, 2 threads) re-transcribes and the Opus file (16 kbps, ~7 MB per hour of speech) uploads. Whisper runs with `-ac` sized to the clip (3-4x faster on short clips). Device keeps `/var/lib/richbot/recordings/<day>/` for `retention_days`; server keeps `storage/app/remote-richbot-recordings/` for `server_retention_days` (`remote-richbots:prune-recordings` daily 03:30). Table `remote_richbot_recordings` (migration run). `listen` reads it. Tests: `RemoteRichbotRecordingTest`.
- Recording on for device 287 (backup `storage/app/backup_remote_richbot_287_2026-10-28.json`). The websocket `device_transcript` handler needs a `richbot-bare-server` restart to load; until then keyword triggers do not fire from device transcripts.
- Not done: motion clips / video retention.

## Remote assistant chat (2026-10-26): live

Uncommitted. Tests: `AssistantAskTest` (4) passes; full suite 147 pass, 16 skipped.

- `POST /api/assistants/{assistant}/ask` `{message, conversation_id?}` returns `{conversation_id, assistant_id, assistant, reply}`. It needs a normal Sanctum token, is limited to 30 requests a minute, and is live now. Code: `AssistantAskService` and `AssistantAskController`.
- `chat_with_assistant` tool (`AssistantChatExecutor`). Over MCP, if no `assistant` is given, it talks to the token's or publishing assistant. An assistant can't chat with itself, and nesting stops at 3 levels.
- [x] **2026-10-26:** ran only the new migration. The tool row is tools.id 731.
- [ ] Then attach `chat_with_assistant` to an assistant or publish it on an MCP server so it appears in `tools/list`.

## MCP push T-639 / T-640 / T-641 (2026-10-26 note: still pending): handoff, unfinished

Everything below is uncommitted and in the live folder. Tests: 143 pass, 16 new ones skip until the migration runs.

**Live now (PHP runs on every request):**
- `RejectMcpTokensOnApi` middleware (bootstrap/app.php, api group): MCP-only tokens (`mcp:*` abilities) get 403 on /api/* except /api/mcp. This closes a hole where an MCP token could call the full REST API, including minting itself new tokens.
- Wrong-path error now names the right URL (`/mcp/{slug}`).
- Everything else falls back to the old behavior until the `mcp_credentials` table exists (`McpCredentialService::enabled()`).

**To do, in order:**
1. [ ] Back up the DB, then run `php artisan migrate --force` (2 new migrations: `2026_10_19_120000_create_mcp_credentials_table`, `2026_10_19_130000_create_mcp_activity_table`). Claude was blocked from running this.
2. [ ] Run `php artisan test --filter=McpCredentialsTest`. All 16 must pass. Fix anything that fails.
3. [ ] T-640 frontend: `npm run build` (writes to public/build, so it goes live). Check /app/mcp-servers/{id} → "Connect & credentials" tab (`components/McpCredentials.vue`), the access choice on /app/mcp-oauth, and the token box on the assistant page. Post screenshots at 1440 and 390 plus request and response pairs on T-640, then mark it done.
4. [ ] T-641 backend, not finished. `McpActivity` model and `Services/Mcp/McpActivityService.php` are written but **not wired in**. Still to do:
   - In `McpInboundController` tools/call: call `snapshot()` before dispatch, then `record()` after it, for refused, ok, error and queued calls.
   - Add a controller and routes for listing activity (filter by credential and agent) and `POST .../undo`.
   - Add `mcp_credential_id` and credential name to `ToolApprovalService::summary()`.
   - Approvals.vue: show the AI app, recipient and full message text, plus a credential filter.
   - Activity page plus nav entry.
   - Try-it panel in McpCredentials.vue: sample prompts per level, a "Test connection" endpoint (read-only check that fails clearly when a credential is revoked), and a link to /connect-ai.
   - Spend: the policy already treats purchase, buy and charge tools as spend that always needs approval. No number-purchase tool exists. The checklist asks for a number-search dry run, which needs a read-only `phone_number_search` tool.
   - Add tests.
5. [ ] T-639 is not started: homepage hero ("Give your AI a phone line"), a demo slot editable from Admin, /connect-ai, the "what your AI can do" list, 8+ example prompts, the trust section, and a /mcp docs page built from the tool registry (`McpToolPolicy::classify()` gives area, read/write and approval for each tool).

**Design (T-640):** `mcp_credentials` sits beside each Sanctum token. It holds the level (read, drafts or full), area scopes (`phone|sms|mail|appointments|contacts|surveys|assistants|general` × `read|write`), auto actions (calls, sms, email, spend; Full only), a mailbox limit, expiry, and last used (time, IP, region via ip-api.com after the response, client). Enforcement is `McpToolPolicy::decide()` in tools/call and tools/list. Drafts sends every write to approval. Full sends calls, texts, email and spending to approval unless auto is on. MCP can never use approval_approve. Tokens from before credentials existed are adopted as Full with everything on, so current connections keep working. An OAuth refresh rotates the same credential.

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
- [ ] **Twilio webhook signatures: in log mode since 2026-10-14.** 29 webhook routes run `twilio.verify`, which logs `[TwilioVerify] Signature ok` or `failed` and never blocks. After a few real calls (inbound 866, outbound app call, admin callback), check the log. If genuine calls are all `ok`, set `TWILIO_VERIFY=enforce` in `.env`. Fake requests then get a 403.
  - **2026-10-15: do not enforce yet.** All 25 real signed requests failed (path calls, admin callback), and none passed. They come from the main account (`AccountSid` matches) and hit https://richbot9000.com directly, with no redirect. A request signed with our `TWILIO_TOKEN` through Apache passes, so the URL, scheme and host are fine. Fixed one cause: the check read fields after `TrimStrings`, so any value with a trailing space failed. It now reads the raw body (test added). Failures now log `url`, `account` and `would_pass_with`. **Next:** after the next real call, read the newest `[TwilioVerify]` line. If it still fails with `account: main` and an empty `would_pass_with`, Twilio is signing with a different auth token than `TWILIO_TOKEN` (for example `.env` holds the secondary token, or the token was rotated). Compare against the primary Auth Token in the Twilio console.
- [ ] Audio file links (`/api/audio-files/{id}/serve`) are public with guessable ids. Twilio needs them, so switch to signed URLs.
- [ ] `/api/bare/call/{id}/end` and `/status` need no login (they need a Twilio CallSid). The public survey page uses them.
- [ ] `.env` on production has `APP_ENV=local` and `LOG_LEVEL=debug`. `laravel.log` is about 130 MB with personal data. Rotate or trim it, and consider `production`/`info`.
- [ ] Open registration (`/api/register`). Intended?
- [ ] The file sandbox (`storage/app/sandbox`) is shared by all admins.
- [ ] Another worker is editing usage tracking (UsageContext and others, uncommitted). Don't commit their files with ours.

## 2026-10-18 (task-list pass)

- `/login` (Breeze) and the other old Blade layouts said "Dashboard - Eyelayer Project Management"; the titles in `layouts/guest`, `layouts/content` and `layouts/pwa` now say "RichBot 9000" (uncommitted).
- RB9K-623 mail tools: create, list, read and delete work (delivery about 8 s). **Deleting a mailbox keeps its mail**: re-creating the same address showed the old messages. No send-as-mailbox tool, and reads need the mailbox password as a tool argument. Details are on the task.
- RB9K-603: remote RichBot review and Raspberry Pi steps are on the task. `php artisan rr:client` is stale (hard-coded device id, no token) and can't connect.

## Done on 2026-10-13 (for context)

Headless playbook runner (`ai-jobs:run`), job-scoped tool grants, Morgan admin mode (verify, callback, four modes, `switch_admin_mode`), call hang-up waits for the goodbye, the voice tool-schema fix, the TwiML hang-up at the end of a path, remote RichBot security (API plus websocket), look/listen/say tools, skills reaching assistants (`open_skill` plus an index), skills carrying tools (`skill_tool`), and anonymous websocket starts limited to tool-less public assistants.
