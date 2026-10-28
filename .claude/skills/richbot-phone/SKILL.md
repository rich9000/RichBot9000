---
name: richbot-phone
description: How RichBot phone calls work (conversation paths, the realtime voice relay, assistant switching, Morgan admin mode and callbacks) and how playbook jobs run. Use before changing anything in calls, voice assistants, phone tools, conversation paths, or playbooks/AI jobs in this repo.
---

# RichBot phone system

This checkout is the live site (php-fpm, no config cache). File edits go live at once. Test before saving.

## Call flow

1. Twilio → `POST /api/conversation-path-call/start/{pathId}` (`ConversationPathCallController`). The Twilio params, including `From`, `To`, `CallSid`, `Direction` and `StirVerstat`, are stored in `conversation.path_state.twilio_call`.
2. `ConversationPathService::continueCallConversation()` walks `ConversationPath.nodes` as a list (`current_node_index++`). Action nodes return TwiML plus a `<Redirect>` back to `/continue/{id}`. A DTMF decision runs `actions[digit-1]` inline.
3. An `assistant` action node (or a `decision/user` node of type `realtime`) starts `bare:assistant-v2 {room} {assistantId} --conversation_id --user_id` in the background and returns `<Connect><Stream wss://domain:9502/twilio/{room}/{callSid}>`.
4. `BareWebsocketRelayV2` bridges the call to OpenAI Realtime. Tool calls go to `ToolDispatcher::execute()`. `updateAssistant()` swaps the prompt and tools in the middle of a call. Things that trigger a swap: orchestrator routes, the success tool, and `verify_admin_caller` (`maybeEnterAdminMode`).
5. Text chat and cronbots use `AssistantChatService` instead (up to 8 tool rounds, then `continueJobTurns` for jobs).

Path 17 "AI Solutions (866) 594-7659" (user 111): press 1 → Morgan Scheduling (119, appointments and callback bookings, public), 2 → transfer to Rich (7852881144), 3 → demo assistant (118). Morgan CEO (117) is no longer on the menu. Admin mode has four assistants, all owned by user 111 and reachable only after verification: Morgan Admin Lean (363, where calls start: surveys, desk tasks, projects, contacts, and every list tool), Business (212: full AI Solutions desk and CRM, appointments), Builder (364: assistants, tools, skills, RichBot playbooks, orchestrators, MCP servers, integrations, paths, cronbots, queues, remote RichBots), and Content (365: surveys, meetings, projects, documents, displays, images). Their tools come from Morgan Admin's desk set plus published MCP server 8, attached directly. Every `*_delete` tool requires approval on them.

## Tools

- A `tools` row with `executor_class` and `executor_method` points at a method in `app/Services/Executors/*`. New executor classes go into `ToolDispatcher::executorClassNames()`. Parameters live in the `parameters` table (not `tool_parameters`).
- The dispatcher requires the tool to be attached to the assistant (`assistant_tool`, pivot `requires_approval`), unless it is a meta tool or a tool lent by a playbook job (`PlaybookToolAccess::scopedTools`).
- Voice tools come from `Assistant::getRealtimeAssistantTools()`, chat tools from `generateTools()`.

## Morgan admin mode

Config is under `services.admin_caller`, set from `.env`: `ADMIN_CALLER_USER_IDS=5`, `ADMIN_CALLER_ASSISTANT_ID=212`, `ADMIN_CALLER_TRUST_ATTESTED`, plus callback delay and cooldown settings. The logic lives in `app/Services/AdminCaller.php`.

- `verify_admin_caller`, on Morgan Scheduling 119 and Morgan CEO 117. It switches to Morgan Admin (212) only when Rich has been reached at the number on file. Either this is an outbound call we placed (`Direction` is `outbound-api`) to an admin's `phone_number`, or the inbound `From` matches and `StirVerstat` is `TN-Validation-Passed-A` *and* `ADMIN_CALLER_TRUST_ATTESTED=true` (it is `false` on purpose). In every other case it returns `needs_callback`. What the caller says never switches the mode. The only admin number is 785-288-1144; 785-548-0022 is not an admin number.
- `admin_callback`, on 119 and 117. It takes no phone number and only calls the number on file. It creates a callback conversation (owned by the line's account, 111) with a one-time token, then runs `admin-callback:place {id} --delay=20` in the background. A cooldown per admin stops repeat calls.
- When the admin picks up, Twilio hits `POST /api/admin-callback/{id}/answer?token=`. That endpoint checks the token, that the call hasn't been answered yet, and that the `CallSid` matches. Then it starts `bare:assistant-v2` with assistant 212 and streams the call.
- Admin mode keeps acting as the line's account (111), because the desk MCP connection and the AI Solutions contacts belong to that account.
- `switch_admin_mode {mode}` (on all four admin assistants) only works when `path_state.admin_verified` is set on the conversation; that is set by `verify_admin_caller` or on callback creation. The relay switches only to ids in `ADMIN_CALLER_MODES` (`AdminCaller::isAdminAssistant`). `ADMIN_CALLER_ASSISTANT_ID=363` is the first admin mode.
- Keep each voice assistant well under 128 tools (OpenAI's cap on tools per request). `PlaybookVoiceSession` adds 4 more to every voice session.
- `twilio.verify` (`ValidateTwilioRequest`) checks `X-Twilio-Signature` against `services.twilio.token` (plus `secondary_token`). The mode is `TWILIO_VERIFY`: `log` (default, never blocks), `enforce` or `off`. It signs the **raw** URL (`getSchemeAndHttpHost().getRequestUri()`), because `fullUrl()` re-sorts the query and breaks GET signatures. It's on every Twilio webhook route. Add it to any new webhook route.

## Gotchas

- An empty realtime parameter schema must be `"properties": {}`, not `[]`. `getRealtimeAssistantTools()` handles that now. OpenAI rejects the whole session otherwise, and the caller hears an error.
- `bare:server` (systemd `richbot-bare-server.service`) loads `.env` into its process environment at boot. Relays it starts (browser voice, web contact calls) inherit that env, and dotenv won't override it. After changing `.env` keys, restart it: `systemctl restart richbot-bare-server`. Check `pgrep -fc bare:assistant-v2` for live calls first. Relays that phone trees start come from php-fpm and read `.env` fresh.

- Phone-tree calls run as the path owner (path 17 → user 111). `ToolDispatcher` refuses every tool if that user may not use the assistant (`CatalogAccess::mayUseAssistant`: owner, public, or `assistant_user`). Morgan Scheduling (119, owned by user 5) is assigned to 111 for this reason.

- Every response to a Twilio webhook must be TwiML. After an assistant stream ends, Twilio follows the `<Redirect>` to `/continue/{id}`. Past the last node, that now returns `<Hangup/>` (it used to return JSON, which caused Twilio error 12300 and the "application error" message). Check Twilio Monitor alerts when a call "crashes".

- Hanging up: `end_call` goes through `requestEndCall()`. It waits until the current response is done and the estimated Twilio playback (`trackPlayback`: bytes ÷ 8000/s for mu-law, ÷ 48000/s for pcm16) has drained, plus 0.7s, with a 20s cap. It does not send another `response.create`. Calling `sendEndCall()` directly cuts off the goodbye.

## Playbooks and jobs

- `AiJobService`: `job_create` (Site Manager, matched by `match_hints`) and `runPlaybook` (cronbot, queue, meeting, survey, API, voice `run_playbook`). `claimNext()` handles waves, gates, joins and `on_fail`.
- An async run (`runPlaybook` with an `assistant_id`) opens a new conversation flagged `path_state.ai_job_headless`. `AiJobRunner::kick()` starts `ai-jobs:run {conversation}`, which runs the turns. It kicks again after an approval resolves. Jobs run from chat keep using the UI's `continue_job`.
- `grant_tools` lends a step's suggested tools to that job's conversation only: rows with `scoped` set, in `ai_jobs.result.granted_tools`. The assistant itself is not changed. `release()` still detaches grants made before this change.
- `make_a_playbook` (on the Playbook expert assistant) is the playbook that writes playbooks.

## Remote RichBots

- Access rules live in `App\Services\RemoteRichbotAccess`, shared by the API and `bare:server`. Only the owner or a device admin (`admin` or `remote_richbot_admin` role) can use a device. An unowned device can only be claimed through register or connect. Anyone else gets a 404.
- Every websocket connection type (device, `dashboard`, `remote-richbot-manager`) needs a Sanctum token. Old dashboards may put the token in the path. `device_command` and `attach_assistant` check device access. The server never starts an admin-mode Morgan (`mayStartAssistant`); anonymous webclients can only start public assistants.
- Senses (`App\Services\RemoteRichbotSenses`, tools `remote_richbot_look`, `remote_richbot_listen` and `remote_richbot_say` on Remote Richbots 47, Lean 363 and Content 365):
  - `bare:server` saves each device's newest camera still to `storage/app/remote-richbot/frames/{uuid}.jpg`, and pushes pending `commands` rows to connected devices every 1s (`workerStart` timer in worker 0), marking them `sent`.
  - look: uses a frame newer than 2s, or queues `start_video` + `capture_image`, waits up to 12s, sends the image to `services.llm.vision_model` (default gpt-4o-mini), then queues `stop_video`.
  - listen: reads `role=user` messages from conversations with `room = remote-{uuid}`, plus `events` of type transcript/whisper.
- Morgan admin modes run as user 111, which owns no devices yet. Give it a device (or a role) before "look out RichBot N" works by phone.
- `bare:server` timers must start in `workerStart`. Timers set before `$server->start()` run outside the workers and can't push to clients.

## Skills (RichBot's own, for assistants)

- `App\Services\AssistantSkills`: active skills attached to an assistant, directly (`assistant_skill`) or through a group (`assistant_skill_group`), reach the model in two ways:
  - a short index (names, ids and summaries) appended to its instructions in chat (`buildMessages`) and voice (`getInstructions`)
  - the `open_skill {skill_id}` tool (`toolsFor`, `realtimeTools`), which only opens skills attached to that assistant, whatever user the call runs as. It's handled before `ToolDispatcher`.
- Assistants with no skills are unchanged.
- MCP servers do not publish skills. They publish attached assistants' tools and system prompts, plus resources. Server 8 reaches skills through its `skill_search`/`skill_get` tools and the dynamic "Skill index" resource.
- Morgan skills (owned by user 111):
  - Remote RichBots (11): on 47, 363, 365, 364
  - Card to contact (94): on 363
  - Show it on a display (95): on 47, 363, 365
  - Admin modes (96): on 363, 212, 364, 365
  - Phone callbacks (97): on 119
- Skills can carry tools (`skill_tool` table, migration `2026_10_14_120000_skill_tools`). `AssistantSkills::lentTools()` lends them at run time; they're never copied to `assistant_tool`, so detaching the skill removes them. Chat `toolsFor`, voice `realtimeTools` and `ToolDispatcher` all honor them. Approval uses the tool's own `requires_approval`.
- Guardrails:
  - the skill owner must be allowed to attach the tool (`CatalogAccess::mayAttachTool`)
  - assistants on an inbound phone line only borrow from skills with `lend_tools_to_public`
  - the total stays under `AssistantSkills::MAX_TOOLS` (120)
  - tool lists are deduped by name.
- `is_public` means "shared in the catalog" (every Site Manager department has it), not "talks to strangers". Anonymous websocket clients may only start public assistants with no tools, because anonymous relays run tools as the assistant's owner.
- `skill_create`/`skill_update` accept `tool_names` (replaces the list) and `lend_tools_to_public`. `skill_get` returns them.
- Skill tools today:
  - Remote RichBots (11): list, get, look, listen, say
  - Card to contact (94): look, contact_search, contact_add
  - Show it on a display (95): list_displays, update_display, look
  - Admin modes (96): switch_admin_mode
  - Phone callbacks (97): appointment_create, verify_admin_caller, admin_callback, end_call (public-ok)
- look, listen and say are in the global "RichBot" tool group. The admin tools must never be global.

## Memory

- Table `memories` (migration `2026_10_14_150000`, model `Memory`): `user_id` is the account, `assistant_id` is 0 for account-wide or else the owning assistant. Unique on (user_id, assistant_id, name).
- `MemoryExecutor` tools:
  - `memory_save`: upsert
  - `memory_get`: the assistant's own memory wins over the account one
  - `memory_list`: newest first, `page`/`per_page` (max 50)
  - `memory_search`: `*` and `?` wildcards over `in` = name, value or both; `%` and `_` are literal
  - `memory_delete`: requires approval
- Delivered through the "Remember things" skill (owner 111) to 363, 212, 364, 365 and Site Manager 60. Not on the public line (119).
- Memories belong to the user the call runs as. Phone admin Morgans run as 111 and chat runs as the signed-in user, so they're separate pools until admin mode acts as Rich.
- Tool groups only grant tools to users **assigned** to them. Type "global" doesn't mean everyone.
- Page `/app/memories` (`Memories.vue`, under Automation next to Skills) uses `MemoryController` at `GET/POST /api/memories` and `PUT/DELETE /api/memories/{id}`. It lists newest first (25 a page), searches with the same `Memory::scopeMatching` wildcards, and filters by scope or a specific assistant. Admins can view another account with `?user_id`. Other users' rows return 404. Rebuild with `./node_modules/.bin/vite build` after Vue changes.

## Testing

- `php artisan test` runs against the live MySQL database inside `DatabaseTransactions`. Every test must use that trait.
- Under tests, `AiJobRunner` and `AdminCaller` skip background processes; `AiJobRunner::$kicked` records the kicks.
- Never trigger `admin_callback` or `placeCallback` from tinker. It places a real call to Rich.
- `php artisan tinker {file}` runs the file and then hangs in the REPL. Use `--execute` instead.
- Relevant tests: `AdminCallerTest`, `AiJobRunnerTest`, `PlaybookToolAccessTest`, `PlaybookRunTest`.
