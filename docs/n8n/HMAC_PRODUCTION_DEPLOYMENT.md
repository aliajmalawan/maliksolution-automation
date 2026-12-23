# HMAC (Inbox → n8n AI tasks) — production deployment, verification and rollback

**Status: prepared only. Nothing in this document has been run on production.** Every step needs the owner's explicit approval first (see §10). Read-only commands are marked `READ-ONLY`.

Package (the one to approve): `C:\Users\MTS\releases\n8n-task-hmac\02-callback-hmac-cumulative.patch` (sha256 in `CHECKSUMS.txt`) — the **cumulative** patch against production commit `cd8f566`. It touches exactly: `app/Services/AiTaskCommandService.php` (modified), `app/Services/AiTaskSignature.php` (new), `app/Services/AiTaskCallbackAuth.php` (new), `app/Controllers/N8nController.php` (modified: one hook in `agentTask()`), `.env.example` (comments + empty/`off` variables; not used at runtime), `database/migrations/039_n8n_callback_replays.php` and `database/rollback/039_n8n_callback_replays_down.sql` (new files; **the migration is not run by applying the patch**). With `N8N_AI_TASKS_HMAC_KEY` and `N8N_AI_TASKS_CALLBACK_HMAC` unset the behaviour is unchanged (callback mode defaults to `off`). No change to `cron/`, WhatsApp/Meta code, `N8nService.php` or the `.env` that production uses. `01-hmac-code.patch` (outbound Inbox → n8n only, 3 files, no callback code, no migration) is kept as a smaller alternative; apply **either** 01 **or** 02, never both. The callback direction is specified in `HMAC_CALLBACK_CONTRACT.md`; §11 below covers its rollout.
Verified: `git apply --check` and `php -l` succeed on a clean export of production commit `cd8f566` (the `AiTaskCommandService.php` of `cd8f566` is byte-identical to the local base).

## 0. Why this is low-risk today, and when it is not

Production has **no `N8N_AI_TASKS_WEBHOOK_URL`** (must stay unset until the n8n gates pass). With no URL, `AiTaskCommandService::config()` answers *missing* before anything else, so the new code path is **inert**: no request is made, tasks keep waiting as *not_configured*. Deploying the patch alone therefore changes nothing visible.

It becomes live only when all of these are true: the URL is set **and** `N8N_AI_TASKS_HMAC_KEY` is set (otherwise tasks keep waiting, nothing is sent unsigned) **and** the n8n workflow is published with the task webhook enabled.

**Hazard to understand before ever enabling the n8n side:** when *Verify HMAC* rejects a request, n8n answers **HTTP 400** (`Respond 400 Invalid`). The Inbox treats 4xx (except 408/425/429) as *permanent*: the task becomes **Failed** at the first attempt, with no retry. A wrong key, Crypto node left on MD5, or the Compute HMAC node disabled therefore fails every task. Prove the whole chain with **one** synthetic task in staging before using real ones, and never enable the URL on production first.

## 1. Preconditions (all must be true)

- [ ] Owner approved this deployment (§10).
- [ ] n8n draft verified in the UI: *Compute HMAC* enabled, **SHA256 / HEX**, credential *Crypto account 2*; secret saved there (see `HMAC_SETUP_GUIDE.md` §3).
- [ ] Production preflight (§2) is green and a fresh backup exists (§3).
- [ ] Deploying code ≠ enabling the integration: this guide stops before setting `N8N_AI_TASKS_WEBHOOK_URL`.

## 2. Production preflight — all READ-ONLY

Run in the production Terminal (cPanel → Terminal) in `/home/maliksol/inbox.maliksolution.com`. None of these print secrets.

```bash
cd /home/maliksol/inbox.maliksolution.com
PHP=/usr/local/bin/ea-php83

# a) PHP version and syntax of the files that will change (READ-ONLY)
$PHP -v | head -1
$PHP -l app/Services/AiTaskCommandService.php

# b) current commit and working-tree state (READ-ONLY) — expected: cd8f566… on main; known local changes: .htaccess, config/database.php (never touched by the patch)
git rev-parse HEAD; git status --short | head -20

# c) the production file is the same one the patch was made against (READ-ONLY) — expected sha256 below
sha256sum app/Services/AiTaskCommandService.php
git diff --stat -- app/Services/AiTaskCommandService.php .env.example      # expected: no output (unmodified)
test ! -e app/Services/AiTaskSignature.php && echo "AiTaskSignature.php not present (expected)"

# d) APP_URL (READ-ONLY; prints only this one line)
grep -E '^APP_URL=' .env

# e) state of the n8n variables WITHOUT printing values (READ-ONLY): SET / not set
for v in N8N_WEBHOOK_URL N8N_WEBHOOK_SECRET N8N_AI_TASKS_WEBHOOK_URL N8N_AI_TASKS_HMAC_KEY; do
  if grep -qE "^$v=.+" .env; then echo "$v: SET"; else echo "$v: not set"; fi; done
# expected today: AI_TASKS_WEBHOOK_URL not set, AI_TASKS_HMAC_KEY not set

# f) migrations 027, 028, 036 applied (READ-ONLY; uses the app's own DB connection, prints names only)
$PHP -r 'require "app/bootstrap.php"; foreach (db()->query("SELECT name, applied_at FROM migrations WHERE name LIKE \"027%\" OR name LIKE \"028%\" OR name LIKE \"036%\" ORDER BY name") as $r) echo $r["name"], "  ", $r["applied_at"], PHP_EOL;'

# g) queued / failed AI-task counts (READ-ONLY)
$PHP -r 'require "app/bootstrap.php"; foreach (db()->query("SELECT status, dispatch_status, COUNT(*) n FROM ai_task_requests GROUP BY status, dispatch_status ORDER BY 1,2") as $r) echo str_pad($r["status"],10), str_pad($r["dispatch_status"],16), $r["n"], PHP_EOL;'
# the Nora agent record is active (READ-ONLY)
$PHP -r 'require "app/bootstrap.php"; foreach (db()->query("SELECT id, slug, status FROM ai_agents WHERE slug IN (\"nora-ai-csr\",\"hira-csr-agent\")") as $r) echo $r["id"], " ", $r["slug"], " ", $r["status"], PHP_EOL;'

# h) file permissions (READ-ONLY): .env must not be world-readable
stat -c '%a %U %n' .env app/Services/AiTaskCommandService.php app/Services
# i) free disk space for the backup (READ-ONLY)
df -h ~ | tail -1
```

Expected sha256 of production `AiTaskCommandService.php`: the same as `git show cd8f566:app/Services/AiTaskCommandService.php | sha256sum` on any clone (the working tree on production may differ only by line endings if `core.autocrlf` is set; if the hash differs, **stop** and compare with `git diff` before continuing).

Stop conditions: wrong commit, `AiTaskCommandService.php` locally modified, 027/028/036 missing, any task in `sending`, `AI_TASKS_WEBHOOK_URL` already set, or `.env` mode wider than 640.

## 3. Backup (before touching anything)

```bash
cd /home/maliksol/inbox.maliksolution.com
STAMP=$(date +%Y%m%d_%H%M%S); BK=/home/maliksol/backups/hmac_$STAMP; mkdir -p "$BK" && chmod 700 "$BK"
# files that will change, and .env (permissions kept)
cp -p app/Services/AiTaskCommandService.php "$BK/"
cp -p .env "$BK/env.copy" && chmod 600 "$BK/env.copy"
git rev-parse HEAD > "$BK/commit.txt"; git status --short > "$BK/status.txt"
# database dump (read-only on the database; asks for the DB password interactively, nothing stored in history)
mysqldump --single-transaction --no-tablespaces -u <DB_USER> -p maliksol_wainbox > "$BK/maliksol_wainbox.sql" && gzip -9 "$BK/maliksol_wainbox.sql"
ls -la "$BK"; echo "BACKUP DIR: $BK"
```
(`<DB_USER>` = the database user from `config`/`.env`; do not paste the password anywhere.) Keep `$BK`; the rollback uses it. The dump is not needed for the code change itself (no schema change) but protects the task queue state.

## 4. Apply the patch (code only)

1. Upload `02-callback-hmac-cumulative.patch` with cPanel **File Manager** to `/home/maliksol/releases/n8n-task-hmac/` (outside the web root). Do **not** use cPanel Git *Update from Remote* / *Deploy HEAD Commit*: that would deploy the whole `main`, not this patch.
2. Verify the upload and that it applies cleanly **without applying it**:
   ```bash
   cd /home/maliksol/inbox.maliksolution.com
   sha256sum /home/maliksol/releases/n8n-task-hmac/02-callback-hmac-cumulative.patch        # must equal CHECKSUMS.txt
   git apply --check --verbose /home/maliksol/releases/n8n-task-hmac/02-callback-hmac-cumulative.patch && echo CHECK-OK
   ```
   If `--check` prints anything other than success: **stop** (never use `--force`, `--reject` or `-3`).
3. Apply and verify:
   ```bash
   git apply /home/maliksol/releases/n8n-task-hmac/02-callback-hmac-cumulative.patch
   /usr/local/bin/ea-php83 -l app/Services/AiTaskSignature.php
   /usr/local/bin/ea-php83 -l app/Services/AiTaskCallbackAuth.php
   /usr/local/bin/ea-php83 -l app/Controllers/N8nController.php
   /usr/local/bin/ea-php83 -l database/migrations/039_n8n_callback_replays.php
   /usr/local/bin/ea-php83 -l app/Services/AiTaskCommandService.php
   git status --short                         # expected additions: M app/Services/AiTaskCommandService.php, M app/Controllers/N8nController.php, M .env.example, ?? app/Services/AiTaskSignature.php, ?? app/Services/AiTaskCallbackAuth.php, ?? database/migrations/039_n8n_callback_replays.php, ?? database/rollback/039_n8n_callback_replays_down.sql (plus the pre-existing local changes)
   ```
4. Opcache: cPanel PHP-FPM revalidates on file change; if `opcache.validate_timestamps=0`, restart PHP-FPM from *MultiPHP Manager* (or wait for the pool to recycle). Do not restart other services.

At this point nothing has changed in behaviour (no URL, no key, callback mode `off`, migration 039 not run).

## 5. Secure `.env` configuration (only after §4 and only when approved to go further)

Never type the key on a command line (it lands in shell history and `ps`), and never pass a secret as an argument to any program (`grep`, `echo`, `curl` …: arguments are visible in `ps`). The block below reads the values into shell variables with built-ins only, compares them with `[ "$K" = "$S" ]`, and prints only fixed messages. Nothing secret is echoed, logged or placed in a process argument. Run it as-is (do not enable `set -x`).

```bash
cd /home/maliksol/inbox.maliksolution.com
set +x                                   # never trace: tracing would print the values
cp -p .env ".env.bak-$(date +%Y%m%d_%H%M%S)"
S=; HAS=
# read the existing values with shell built-ins only (no grep/awk/sed -> nothing secret in any process argument)
while IFS= read -r line || [ -n "$line" ]; do
  line=${line%$'\r'}
  case "$line" in
    N8N_WEBHOOK_SECRET=*) S=${line#N8N_WEBHOOK_SECRET=} ;;
    N8N_AI_TASKS_HMAC_KEY=*) HAS=1 ;;
  esac
done < .env
S=${S#"${S%%[![:space:]\"\']*}"}; S=${S%"${S##*[![:space:]\"\']}"}   # trim spaces/quotes like env() does
if [ -n "$HAS" ]; then echo "key line already present: edit that line instead (do not add a second)"
elif [ -z "$S" ]; then echo "N8N_WEBHOOK_SECRET not found/empty in .env - cannot run the reuse check, stopping"
else
  IFS= read -rsp "Paste the HMAC key (hidden): " K; echo
  K=${K%$'\r'}
  if [ "${#K}" -lt 32 ]; then echo "too short (need >= 32 chars) - nothing written"
  elif [ "$K" = "$S" ]; then echo "SAME AS N8N_WEBHOOK_SECRET - refused, nothing written"
  else
    [ -n "$(tail -c1 .env)" ] && printf '\n' >> .env       # make sure the file ends with a newline
    printf 'N8N_AI_TASKS_HMAC_KEY=%s\n' "$K" >> .env       # printf is a shell built-in: the key is not in any argv
    echo "key line written"
  fi
fi
unset K S HAS line; chmod 640 .env; stat -c '%a %n' .env
grep -c '^N8N_AI_TASKS_HMAC_KEY=.\{32,\}' .env           # prints 1; the value itself is never printed
```
Use exactly the value saved in the n8n credential *Crypto account 2*. A mismatch is not detectable from here; it shows up as HTTP 400 *invalid signature* in staging (see §0). Setting `N8N_AI_TASKS_WEBHOOK_URL` is a **separate, later** approval after the staging evidence (gates G1–G9 in `MASTER_TASK_BRANCH_DEPLOYMENT.md`).

## 6. Verification after deployment (READ-ONLY)

```bash
cd /home/maliksol/inbox.maliksolution.com; PHP=/usr/local/bin/ea-php83
# config state the app computes (no secrets printed): expected "missing" while the URL is not set; "ok" only once URL and key are both valid
$PHP -r 'require "app/bootstrap.php"; [$s,$m] = App\Services\AiTaskCommandService::config(); echo $s, " - ", ($s === "ok" ? "(url hidden)" : $m), PHP_EOL;'
# the signing function works with a throw-away key and the documented example (no production key involved)
$PHP -r 'require "app/bootstrap.php"; $f=["event_id"=>"e1e1e1e1-0000-4000-8000-000000000001","event_type"=>"ai.task.created","external_id"=>"t1","agent_slug"=>"nora-ai-csr","routing_method"=>"selected","decision"=>"","report_url"=>"https://inbox.maliksolution.com/api/n8n/agent-task","text"=>"x"]; echo App\Services\AiTaskSignature::sign(str_repeat("k",32),"1700000000",$f), PHP_EOL;'
# no new errors
tail -n 20 error_log | cut -c1-200
# tasks unchanged (compare with §2g)
```
Site check in a browser: log in, open *AI Employees → Command Center*; the page loads, existing tasks show as before.

## 7. Post-deployment checks (first 24 h, still READ-ONLY)

- `tail -f error_log` shows no `AiTaskSignature` / `AiTaskCommandService` errors.
- §2g counts: `queued/not_configured` unchanged; no task moved to `failed`.
- Cron still runs (`process_webhooks.php` output lines unchanged).
- Meta/WhatsApp inbound and the Master webhook are untouched: nothing in this patch touches them.

## 8. Rollback

Code is the only thing that changed, so rollback is code only.

```bash
cd /home/maliksol/inbox.maliksolution.com
# Preferred: reverse the very same patch (fails closed if the files were edited since)
git apply -R --check /home/maliksol/releases/n8n-task-hmac/02-callback-hmac-cumulative.patch && git apply -R /home/maliksol/releases/n8n-task-hmac/02-callback-hmac-cumulative.patch
# Fallback: restore the backed-up original and remove the new file
#   cp -p $BK/AiTaskCommandService.php app/Services/AiTaskCommandService.php && rm app/Services/AiTaskSignature.php app/Services/AiTaskCallbackAuth.php   # only meaningful for the 01 patch; for 02 always use the reverse patch above
/usr/local/bin/ea-php83 -l app/Services/AiTaskCommandService.php
git status --short                         # back to the pre-existing local changes only
```
If a key was added to `.env`, it is harmless without the code (an unused variable). To remove it: restore the backup (`cp -p .env.bak-<stamp> .env`) or delete that one line in the File Manager editor. Key rotation (suspected leak): new value in *Crypto account 2* **and** `.env` at the same time, with the n8n task webhook disabled in between.
Rolling back **while n8n is already enforcing HMAC** would make every new task fail (old code sends no signature → HTTP 400 → *Failed*). So disable the n8n Task Webhook (or remove `N8N_AI_TASKS_WEBHOOK_URL`) **first**, then roll back the code.
The patch is uncommitted on the production checkout. When the same change is later merged to `main` and deployed, run the reverse patch first (or the deploy will report a conflict on `AiTaskCommandService.php`).

## 9. Recovery of queued tasks

- **Waiting because of config** (`queued` + `not_configured`/`pending`/`retry`): nothing to recover. The cron worker retries every minute; once URL and key are valid the next cron run delivers them (verified by the local test *"once the key is configured the waiting task is delivered by the next cron run"*).
- **Delivered but n8n rejected** (`failed` with *n8n rejected the task … HTTP 400*): permanent by design. Fix the cause (key, Crypto node), then submit the work again from the Command Center (new task). Re-queuing existing rows with SQL is **not** part of this release; ask for a reviewed script and a fresh backup first.
- **Stuck in `sending`**: the worker reclaims it after the stale-lock window automatically.
- Check queue health any time with the READ-ONLY query in §2g.

## 10. Approval required before anything above is run on production

> "Approved: apply `02-callback-hmac-cumulative.patch` (sha256 …) to `/home/maliksol/inbox.maliksolution.com` following §2–§4 and §6–§7 of `HMAC_PRODUCTION_DEPLOYMENT.md`. Do **not** set `N8N_AI_TASKS_WEBHOOK_URL`, `N8N_AI_TASKS_HMAC_KEY` or `N8N_AI_TASKS_CALLBACK_HMAC`, do not run migration 039, do not publish/activate n8n."

Running migration 039, setting `N8N_AI_TASKS_CALLBACK_HMAC=optional`/`required` (§11), setting `N8N_AI_TASKS_HMAC_KEY` (§5), setting `N8N_AI_TASKS_WEBHOOK_URL`, publishing the Master, enabling the Task Webhook / Report nodes and running the first real Nora task are **each a separate approval**.

---

## 11. Phase 2 — callback HMAC (n8n → Inbox) — separate release, separate approval

Everything above is the Inbox → n8n direction plus the (inactive) callback code that ships in the same cumulative patch. The callback direction (`HMAC_CALLBACK_CONTRACT.md`) consists of:

* `app/Services/AiTaskCallbackAuth.php` (new), `app/Services/AiTaskSignature.php` (callback section), `app/Controllers/N8nController.php` (one hook in `agentTask()`), `.env.example`;
* migration `database/migrations/039_n8n_callback_replays.php` + rollback `database/rollback/039_n8n_callback_replays_down.sql`.

With `N8N_AI_TASKS_CALLBACK_HMAC` unset (= `off`) the new code does nothing (no table access, no header read), so deploying the code is safe before the migration. These files are already part of `02-callback-hmac-cumulative.patch` (§4); nothing more is applied for Phase 2 — only the steps below, each a separate approval:

1. Migration 039 — only when moving to `optional`. Use the project's reviewed migration procedure with a fresh database backup and explicit approval (never an unreviewed `migrate.php` run on production). Verify: `SHOW CREATE TABLE n8n_callback_replays` (READ-ONLY).
2. n8n nodes (staging first) — outside this repository, separate approval.
3. `.env`: `N8N_AI_TASKS_CALLBACK_HMAC=optional`, later `required` (one line each, same safe-editing method as §5; the value is not a secret).

Event id rule: every v1 callback (running, completed, needs_approval, failed with execution/workflow ids) needs a valid, non-empty `X-Awan-Event-Id`; an empty id is `401 invalid_event_id`. The *Report Stuck Failed* recovery callback (`status=failed` with empty/absent `execution_id` and `workflow_id`) is **contract v2**: it sends no event id, but `X-Awan-Callback-Version: 2`, `X-Awan-Run-Event-Id` (the event id of the run being recovered; the tenth signed field) and a `v2=` signature. The Inbox answers `409 stale_run` when that run is not the task's current run. In `optional` and `required` mode a recovery callback without a valid run id is refused (`401 missing_run_id` / `invalid_run_id`); in `off` mode (the default) nothing is checked. Update the n8n recovery nodes (Find Stuck Tasks, Still Open, Sign Callback — Stuck Failed, Report Stuck Failed) BEFORE moving the mode from `off` to `optional`. Details: `docs/n8n/HMAC_CALLBACK_CONTRACT.md`, section "Contract v2".

Rollback: set the variable back to `off` (immediate, per request) → `git apply -R` the patch → if the table must go, run the 039 rollback SQL **after** the variable is `off`. The 401 responses n8n would receive in `required` are classified as permanent errors by the Classify nodes, so never switch to `required` before all four Report nodes sign.
