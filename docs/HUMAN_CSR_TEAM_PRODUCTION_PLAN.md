# Human CSR team – production deployment plan (NOT approved, NOT executed)

Nothing in this document has been run. Production work needs explicit owner approval, step by step. Local accounts and passwords are never copied to production.

## Preconditions
1. Human Workforce Phase 1 code reviewed and approved (migration 037, resume authorization).
2. Real e-mail addresses for Hira Anwar, Amina Sajjad, Hammad Alam, supplied by the owner.
3. Decision: which production number(s) the team may use (Channel 44 only if the owner explicitly says so).
4. Decision: `agent_see_unassigned` on or off (off = agents cannot see or claim waiting handovers).

## Steps (owner performs; each marked)
| # | Step | Type |
|---|---|---|
| 1 | Database backup (cPanel) | READ ONLY |
| 2 | Upload release files (no `.env`, no tests) | MODIFIES PRODUCTION |
| 3 | `php database/migrate.php` (applies 037 only if pending) | MODIFIES PRODUCTION |
| 4 | Sign in as Super Admin. Agents & Teams → Add user ×3: role Agent, Active, unique real e-mail, strong temporary password, no numbers yet | MODIFIES PRODUCTION |
| 5 | Teams → New team "Customer Support - Human CSR" with the three members | MODIFIES PRODUCTION |
| 6 | Give each person their temporary password over a private channel; they change it at first sign-in | – |
| 7 | After approval, grant only the approved number(s): Edit user → Numbers | MODIFIES PRODUCTION |
| 8 | `/handover` → Preferred Human CSR agent → Hira Anwar → Save | MODIFIES PRODUCTION (one setting) |
| 9 | Check `/handover`: preferred agent, SLA 5/30 min, no warning about unassigned chats (or accept it) | READ ONLY |
| 10 | Controlled test: one test customer chat, Hira online then offline; confirm assignment/queue, AI paused, resume rules | live test |

## Not part of this plan
n8n handover node activation, WhatsApp/e-mail staff notification, Meta templates, supervisor delivery, Channel 44 settings, the Meta webhook, `.env`, AI employee records.

## Rollback
Deactivate the three users (Agents & Teams → Deactivate), clear the preferred agent on `/handover`, delete the team. Chats already paused stay paused: resume them one by one. Migration 037 rollback: `database/rollback/037_handover_phase1_down.sql` (before 033).

## Risks
Polling-only notifications (Inbox must be open); `agent_see_unassigned` default off; presence needs an open browser tab (90 s heartbeat); passwords are handed over manually (no invite e-mail).
