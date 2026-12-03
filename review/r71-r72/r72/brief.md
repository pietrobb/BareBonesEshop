# Review round R72: pietrobb/BareBonesEshop main @ 8362b95 — SECOND, DEEP pass on the same commit as R71 (main has not moved). R71 already reviewed the 83d9afb..8362b95 diff; this round covers the WHOLE codebase (src/ ~62k lines, cli/, themes/, public/, migrations/) with emphasis on long-standing code that recent rounds did not look at.
Repo checkout: /home/user/BareBonesEshop (READ ONLY for you). Make your own copy:
  git -C /home/user/BareBonesEshop worktree add <your dir under scratchpad/r72> 8362b95   (remove with `git worktree remove` when done; vendor/bbf: copy /home/user/BareBonesEshop/vendor/bbf; config.php from config.example.php)
  or `git archive 8362b95 | tar --no-same-permissions -x -C <dir>` plus vendor/bbf copy.
Scratchpad: /tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r72/ (create your own subdir; export TMPDIR into it). Earlier round scripts: scratchpad/r63/{sec,money,ops,acc}/ and scratchpad/r62/{sec,money,ops,acc,lock}/ (repros: scripts/ lab/ out/, money fuzzers fz62/cn_prop61/dl63, acc Playwright helpers; a clone WITH the v2.1.0/v2.1.1/v2.1.2 tags and vendor/bbf is scratchpad/r62/ops/clone (copy it, do not modify it); older R60 repros: an indexed copy with a finding-to-script map is in `git -C /home/user/BareBonesEshop show 9788a2d:review/r60-repro/README.md`, files under review/r60-repro/ of commit 9788a2d) — copy, do not edit.
MySQL 8.0.46 in docker container bbe-mysql at 127.0.0.1:3306: root/update-root, user bbe_ci/bbe-ci-pass (only DBs prefixed bbe_ or barebones_; use bbe_r72_<you>_*). Env: source scratchpad/myenv.sh. No mysql/mysqldump client on the host: scratchpad/bin/dockmysql and dockmysqldump wrap docker exec -i (stdin/stdout only). For the suite they are not enough (defaults-extra-file/result-file): scratchpad/r36/ra/suite/bin/dockwrap.py (if present) handles that — otherwise write a wrapper that turns --defaults-extra-file into args and writes --result-file on the host. MySQL suite: create DBs first, config.php in the tree, run as root in a private mount namespace (unshare -m; bind your tree at /media, not /opt which holds node), 1777 tmpfs TMPDIR so user nobody can traverse it, GIT_CONFIG_GLOBAL=/dev/null, go-w stripped tree, update DB name ending _update_test.
Playwright: require('playwright') works from any dir; chromium.launch() needs no options. Disk is limited: delete big artefacts you no longer need.

HARD RULES:
- Do not modify tracked files or config.php in /home/user/BareBonesEshop; run nothing with cwd inside it except read-only git/grep/cat.
- Never stop/restart dockerd or the bbe-mysql container, never `docker volume prune`/rm, never change MySQL server variables. Drop your DBs when done.
- Do not chmod/chown shared directories or anything outside your own subdir; do not sweep /tmp; clean only what you created. Kill servers you started (unique ports 185xx-189xx).
- No pushes, no GitHub writes, no real external network calls to payment providers, VIES, ECB or SMTP (use local mocks/fixtures; config vat_validator => MockVatIdValidator exists).
- Subagents cannot write report files: put the report in your final message only.


Gates/suites on 8362b95 were already run in R71 (all green; SQLite 37 env failures; MySQL 1 env failure: no mysqldump). Do NOT rerun the full suites; run targeted tests with `php cli/test.php --only=File.php,...` when useful.

ALREADY REPORTED in R71 (do not re-report; mention only if you find a NEW variant or a different root cause):
- ManualRefundPayout.php:171 `iban_confirmed_at = ''` on MySQL DATETIME -> ERROR 1292;
- StagingClone refresh/purge TOCTOU via db/ symlink; FileSystem::removeTree;
- withdrawal: unconfirmed public-form IBAN before dispatch, form forgets item choice after IBAN error, qty<=0 = whole line, per-unit withdrawal mail flood, shipping not refunded on partial cancel, B2B on-account unpaid withdrawal payout;
- migration 20261129120000_rma_refund_iban slow EXISTS; order_refunds.rma_id no index (RMA list 28 s);
- Packeta: 800/day tracking cap, manager changes API key without re-auth, lost incident on exception, inline pick-up-point refresh, no alerts;
- uploaded backup bundle metadata trusted for retention/label; admin backups UX lows; recovery TOTP reuse; backup download without 2FA;
- structured Logger symlink race; API v1 status change vs order edit reservation drift;
- R63 a) emptied delivery_days -> '5-7'/'1-2', b) RestoreRecovery completed/failed jobs, c) shipping-import enables disabled methods, d) no_dns domains never re-probed, f) logSafeMessage substring masking / correlation_id dropped, g) English GDPR/DNS messages, h) UpdaterCompat after_entries silent skip.

HARD RULES:
- Do not modify tracked files or config.php in /home/user/BareBonesEshop; run nothing with cwd inside it except read-only git/grep/cat.
- Never stop/restart dockerd or the bbe-mysql container, never `docker volume prune`/rm, never change MySQL server variables. Drop your DBs when done.
- Do not chmod/chown shared directories or anything outside your own subdir; do not sweep /tmp; clean only what you created. Kill servers you started (unique ports given in your scope).
- No pushes, no GitHub writes, no real external network calls (payment providers, VIES, ECB, SMTP, Packeta, carriers, banks) — local mocks/fixtures only (config vat_validator => MockVatIdValidator exists; look in cli/tests for test doubles).
- NEVER chown/chmod anything that may share inodes with /home/user/BareBonesEshop/.git: use `git worktree add`, `git archive`, `cp -r` or `git clone --no-hardlinks`; check `find <dir> -links +1` is empty before any chown.
- Subagents cannot write report files: put the report in your final message only.

Method: read code, form a concrete hypothesis, then PROVE it with a small script against a real install (SQLite and, where SQL differs, MySQL). Report only what you reproduced or verified line-by-line in code; label anything else "speculative". Prefer few solid findings over many weak ones.

Report format: NEW findings by severity (HIGH/MEDIUM/LOW): file:line, concrete failure scenario (who, what input, what goes wrong), reproduced or not + repro path under your scratchpad subdir. English, concise. Last section: "Areas checked, nothing found" (one line each) so the coordinator knows coverage.
