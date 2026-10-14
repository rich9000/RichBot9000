# RichBot 9000 — Design

AI-operated ops platform: assistants with tools, scheduled bots, remote devices, voice/SMS, and CRM-ish data (contacts, surveys, appointments, projects).

**Stack:** Laravel 11, PHP 8.2, Sanctum, OpenSwoole, Twilio, OpenAI / Ollama.

**UIs:** Classic Blade shell at `/webapp` (HTML fragments over `/api/content/{view}` + Bearer token). New Vue 3 app at `/app`. Do not replace `/webapp` until `/app` is at parity.

GitHub start point: commit `90abf9a` on `master`. Work happens on `feat/vue-spa`. Do not run migrations as part of this modernization unless a new table is explicitly required.

## Domain

| Concept | Meaning |
|---|---|
| **Assistant** | System message + model + tools |
| **Tool** | Function the model can call (CRM, SMS, files, etc.) |
| **Conversation** | One session: messages (+ optional `path_state`, `room`) |
| **Conversation path** | Node graph (phone tree or other tree). Runtime: `ConversationPathService` |
| **Pipeline / stage** | Older linear workflow still used by some menus |
| **Cronbot** | Scheduled assistant (and optional path). `cronbots:run` hourly |
| **Remote Richbot** | Device that checks in, polls commands, uploads media |
| **Contacts / surveys / appointments / projects** | Data tools need to act |

## Realtime

- **:9502** `bare:server` + `bare:assistant-v2` — production calls (`/twilio-inbound`, `/webclient`, `/openai`)
- **:9501** older Richbot websocket (`/app/{token}`)

Voice: Twilio TwiML `<Connect><Stream>` → 9502 → OpenAI Realtime relay.

## Auth / security

- Sanctum Bearer tokens (SPA and devices)
- Roles on users; menu hiding is not authorization
- `CheckRole` middleware aliased as `role`
- Tool groups gate which tools a user may attach
- Twilio webhooks stay signature-checked
- Do not put tokens in websocket query strings in new code
- `ToolExecutor` must use the real user (never a hardcoded id)

## UI modernization

0. Keep Blade sections alive; persistent chat/call dock on `/webapp`
1. JSON API + authz cleanup (no DB schema changes)
2. Vue 3 + Vue Router + Pinia shell at `/app`
3. User screens on Vue
4. Live docks wired to `RichbotClient` / 9502
5. Wrap admin JS (path builder, phone tree, bare dashboard); `/webapp` remains fallback
6. Later: Capacitor wrap
7. Later: React Native only if lock-screen calling is required

Do not rewrite: path runtime, Twilio, `bare:server`, tool executor internals (except user id). No Next.js. No second backend.

## New UI conventions

- Vue 3 `<script setup>` only
- Chat and call live in Pinia + dock components that never `v-if` away
- One API module: `resources/js/spa/api/client.js`
- Existing JSON shapes stay (do not blanket-wrap all endpoints)
