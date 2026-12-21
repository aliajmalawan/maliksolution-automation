# Customer Support – Human CSR team (LOCAL setup)

Local development only. Nothing here touches production, Channel 44, the Meta webhook, `.env`, n8n or the AI employees (the AI "Hira" and Nora are separate records and are not read or written).

## What exists (no new tables, no migration, no new role)
* Accounts: the existing `/agents` screen / `users` table, role **Agent** (holds `conversations.reply` through the existing role matrix).
* Team: the existing `teams` / `team_members` tables ("Agents & Teams → Teams").
* Preferred agent: the existing `/handover` dropdown (setting `handover_preferred_user_id`, stored by id, never in code).
* Number access: the existing `agent_channels` (Edit user → "Numbers this user can access").

## What was added
* `bin/local_human_csr_setup.php` – optional helper that creates the team and the three accounts. Report-only by default.
* `tests/human_csr_team.php` – 60 checks on a throw-away database.

## Missing details (the script will not invent them)
| Member | E-mail | Temporary password |
|---|---|---|
| Hira Anwar | needed | needed |
| Amina Sajjad | needed | needed |
| Hammad Alam | needed | needed |

## Option A – by hand, existing UI (no script)
1. Sign in as Admin or Super Admin. Agents & Teams → **Add user**: name, unique e-mail, temporary password (10+ characters, letters and digits), role **Agent**, status Active. Leave all numbers unticked for now.
2. Teams tab → **New team** "Customer Support - Human CSR" → tick the three members.
3. `/handover` → Preferred Human CSR agent → **Hira Anwar** → Save.

## Option B – the script
```
php bin/local_human_csr_setup.php                 # read only: shows what exists / is missing and the local numbers
```
Provide the inputs through the environment of that one shell (never in a file you commit):
```
set CSR_HIRA_EMAIL=...      set CSR_HIRA_PASSWORD=...
set CSR_AMINA_EMAIL=...     set CSR_AMINA_PASSWORD=...
set CSR_HAMMAD_EMAIL=...    set CSR_HAMMAD_PASSWORD=...
php bin/local_human_csr_setup.php --apply
```
In a terminal it also asks for missing e-mails (a typed password is visible; prefer the variables).
* Refuses to run unless `DB_HOST` is this machine and `APP_ENV` is not production.
* Creates the team only if the name is absent; creates a user only if the e-mail is absent (Agent, active, must change the password at first sign-in).
* Existing accounts are only reported: no password reset, no role/status change. An existing account that is not in the team is added only after you approve and re-run with `--link-existing` (only the team link is written).
* Grants no number access, changes no setting, role, permission, AI agent or channel. Passwords are never printed or logged.

## Number access (needs your approval)
The script lists the local numbers (id, name) and grants nothing. Without a grant an agent sees no chat and cannot reply. To grant: Agents & Teams → Edit user → tick the number. Channel 44 and any production number: not assigned.

## Behaviour verified locally
Sign-in per account; blocked from the inbox until the password is changed; deactivate/reactivate; agents cannot open Agents & Teams; only the permitted number is visible/usable; Hira online → handover assigned to her and AI paused; Hira offline → waits unassigned, Amina is not auto-assigned; another agent cannot resume the AI; the holder resumes only after confirming a customer-asked handover.
