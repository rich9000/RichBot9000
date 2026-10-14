# How AI jobs work

A **job** is a task list hanging off one conversation. Site Manager starts it. Departments execute the steps. The same chat stays open. History stays. `assistant_id` on the conversation flips as the job routes.

Playbooks are **recipes**. They are not conversation paths, not project `Task` rows, and not two AIs talking at once.

Public explainer: `/app/how-it-works?tab=tasks`.

## Vocabulary

| Word | Meaning |
| --- | --- |
| **Playbook** | Named recipe (`ai_playbooks` + steps). Admins author it. Site Manager runs it. |
| **Job** | One run of a recipe (or a freeform fallback) for a user + conversation |
| **Step** | One row on the job. Kind `do`, `wave`, `gate`, or `join` |
| **Wave** | Integer stage. Finish a wave before the next. Same wave = independent group, still one nested turn at a time |
| **Gate** | Pause, route home to Site Manager, wait for the user |
| **Join** | Auto-completes when prior waves are terminal |
| **Site Manager** | Primary orchestrator. Creates jobs. Does not do department work |
| **Department** | Roster assistant (Surveys, Contacts, …). Tools come from that assistant. Executor runs as the conversation owner |
| **Conversation path** | How a call or chat arrived (node graph). Not a playbook |

## What you create

Admins open **Playbooks** (`/admin/playbooks`) or Easy mode on that page (`playbook_list`, `playbook_get`, `playbook_create`, `playbook_update`, `playbook_steps_set`). After `playbook_create`, the app opens the show page.

A playbook has:

- Name, slug, description
- `match_hints` (phrases Site Manager uses to pick it)
- `slot_schema` (expected facts: title, questions, contacts, channels)
- Steps: label, department assistant, brief, suggested tools, `kind`, `wave`, `on_fail`

System playbook `survey_send` is seeded, editable, not deletable. Four sequential Surveys steps (waves 0–3): create survey → questions → named contacts/campaign → start outreach.

Site Manager **runs** playbooks with `job_create`. It does not author them.

## Runtime loop

```
You ask in chat
  → Site Manager job_create(goal, facts, optional playbook slug)
  → copy playbook steps (or one freeform do-step)
  → claim step 1, route to that department
  → inject a system brief
  → nested department turn (same SSE, cap ~6)
  → department job_step_complete
  → next step / gate / join
  → email, SMS, call wait on existing ApprovalPrompt
  → after Approve, continue_job
```

Same conversation. One nested LLM turn at a time. Waves are a stage, not overlap.

### Tools

Site Manager (primary):

- `job_create` — goal required; facts JSON; optional slug like `survey_send`
- `job_status`
- `job_cancel`

Departments, while a job is open:

- `job_step_complete` — note plus optional `survey_id` / `campaign_id` / `contact_id`

Site Manager also gets `job_step_complete` while the job is `waiting_user` (gates).

Meta tools skip the usual tool catalog. They are not user-owned tools.

### Claim / continue

`claimNext`:

1. Auto-complete pending `join` rows when prior waves are terminal
2. A failed step with `on_fail=stop` parks the job at `waiting_user`
3. Finish the current wave before claiming a later wave
4. `join` → mark done, loop
5. `gate` → `waiting_user`, route home, inject brief, stop
6. `do` / `wave` → mark running, route to that assistant, return so chat continues

`AssistantChatService::continueJobTurns` then runs the assigned department in the same stream until approval, failure, done, or the same step repeats. Cap is 6 nested turns.

Frontend: `{ type: 'job' }` snapshots and `{ type: 'assistant' }` when the acting department changes. After Approve, Chat / OrchestratorPanel send `{ continue_job: true }` with no new user message.

### Approvals

Email, SMS, and calls still use the existing `ApprovalPrompt`. A pending approval sets the step to `waiting_approval`.

- Approve → step done (if the tool succeeded) → `claimNext` → `continue_job`
- Reject + `on_fail=continue` → fail that step, claim the next sibling
- Reject + `on_fail=stop` → job `waiting_user`

Do not auto-approve. Do not invent a second approval UI.

### Facts and named people

`job_create` stores `facts` (title, questions, contacts `{name,email,phone}`, channels). Briefs tell the department not to use `all_directory_contacts`. `survey_send` still special-cases a missing phone before create.

If required slots are missing, `job_create` can return `waiting_user` without starting (ask, then call `job_create` again).

## Statuses

**Job:** `planning`, `running`, `waiting_approval`, `waiting_user`, `done`, `failed`

**Step:** `pending`, `running`, `waiting_approval`, `waiting_user`, `done`, `failed`

Cancel (checklist or `job_cancel`) fails the job and every open step. Starting a new job on the same conversation fails the previous open one.

## Seeded recipe: `survey_send`

| Wave | Kind | Label | Suggested tools |
| --- | --- | --- | --- |
| 0 | do | Create the survey | `survey_create` |
| 1 | do | Add the questions | `survey_question_create`, `survey_get` |
| 2 | do | Add named contacts to a campaign | `survey_user_contacts_create`, `survey_campaign_create`, `survey_campaign_contacts_add` |
| 3 | do | Start outreach | campaign start (approval) |

Flagship ask: “Send Ethan a dinner survey by email, then call him.”

## Where it lives in the app

| Who | Page / surface |
| --- | --- |
| Anyone in chat | Checklist on Chat header and OrchestratorPanel (`JobChecklist.vue`) |
| Anyone | Cancel: `POST /conversations/{id}/ai-jobs/{job}/cancel` |
| Anyone | `GET /conversations/{id}` includes `ai_job` |
| Admin | `/admin/playbooks`, `/admin/playbooks/:id` |
| Admin | Easy mode pages `admin-playbooks` / `admin-playbook-show` |
| Public | `/how-it-works` → `/app/how-it-works` |

Playbooks department sits on the Site Manager roster. Catalog admin is required for playbook authoring tools.

## Data

**`ai_playbooks`** — name, slug, description, match_hints, slot_schema, is_system, is_active, user_id

**`ai_playbook_steps`** — position, kind (`do` \| `wave` \| `gate` \| `join`), wave, label, assistant_id, brief, suggested_tools, on_fail (`stop` \| `continue`)

**`ai_jobs`** — user_id, conversation_id, ai_playbook_id, goal, facts, status, current_step_id, result

**`ai_job_steps`** — same step fields plus status, result, tool_approval_id

**`conversations.ai_job_id`** — current job on that chat

## Code map

| Piece | Where |
| --- | --- |
| Runner | `app/Services/AiJobService.php` |
| Nested turns | `AssistantChatService::continueJobTurns` |
| Chat tools | `app/Services/Executors/AiJobExecutor.php` |
| Playbook CRUD tools | `app/Services/Executors/PlaybookBuilderExecutor.php` |
| HTTP | `PlaybookController`, `ConversationController::sendMessageStream` |
| Approvals | `ToolApprovalService` → `onApprovalResolved` |
| Seed | `AiJobService::seedDefaults` (`survey_send`); Site Manager prompt in `SeedSiteManagerOrchestrator` |
| UI | `JobChecklist.vue`, Chat, OrchestratorPanel, `AdminPlaybooks.vue`, `AdminPlaybookShow.vue` |

## What this does not do

- Child conversations for true overlapping LLM turns
- Generic slot-schema gates beyond the `survey_send` missing-phone special case
- Skipping Approve for email / SMS / call
- Blasting the whole contact directory
- Using playbooks as conversation paths
