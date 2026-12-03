# Review round R71: pietrobb/BareBonesEshop main @ 8362b95 (diff 83d9afb..8362b95: 94 commits incl. merges #318-#324 — R64..R70 fixes, Packeta integration, staging clone, Admin -> Backups/restore in the web admin, admin restore recovery login, withdrawal/refund IBAN, manual refund payout, scheduled maintenance, structured log; 396 files, +25k lines)
Repo checkout: /home/user/BareBonesEshop (READ ONLY for you). Make your own copy:
  git -C /home/user/BareBonesEshop worktree add <your dir under scratchpad/r71> 8362b95   (remove with `git worktree remove` when done; vendor/bbf: copy /home/user/BareBonesEshop/vendor/bbf; config.php from config.example.php)
  or `git archive 8362b95 | tar --no-same-permissions -x -C <dir>` plus vendor/bbf copy.
Scratchpad: /tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/ (create your own subdir; export TMPDIR into it). Earlier round scripts: scratchpad/r63/{sec,money,ops,acc}/ and scratchpad/r62/{sec,money,ops,acc,lock}/ (repros: scripts/ lab/ out/, money fuzzers fz62/cn_prop61/dl63, acc Playwright helpers; a clone WITH the v2.1.0/v2.1.1/v2.1.2 tags and vendor/bbf is scratchpad/r62/ops/clone (copy it, do not modify it); older R60 repros: an indexed copy with a finding-to-script map is in `git -C /home/user/BareBonesEshop show 9788a2d:review/r60-repro/README.md`, files under review/r60-repro/ of commit 9788a2d) — copy, do not edit.
MySQL 8.0.46 in docker container bbe-mysql at 127.0.0.1:3306: root/update-root, user bbe_ci/bbe-ci-pass (only DBs prefixed bbe_ or barebones_; use bbe_r71_<you>_*). Env: source scratchpad/myenv.sh. No mysql/mysqldump client on the host: scratchpad/bin/dockmysql and dockmysqldump wrap docker exec -i (stdin/stdout only). For the suite they are not enough (defaults-extra-file/result-file): scratchpad/r36/ra/suite/bin/dockwrap.py (if present) handles that — otherwise write a wrapper that turns --defaults-extra-file into args and writes --result-file on the host. MySQL suite: create DBs first, config.php in the tree, run as root in a private mount namespace (unshare -m; bind your tree at /media, not /opt which holds node), 1777 tmpfs TMPDIR so user nobody can traverse it, GIT_CONFIG_GLOBAL=/dev/null, go-w stripped tree, update DB name ending _update_test.
Playwright: require('playwright') works from any dir; chromium.launch() needs no options. Disk is limited: delete big artefacts you no longer need.

HARD RULES:
- Do not modify tracked files or config.php in /home/user/BareBonesEshop; run nothing with cwd inside it except read-only git/grep/cat.
- Never stop/restart dockerd or the bbe-mysql container, never `docker volume prune`/rm, never change MySQL server variables. Drop your DBs when done.
- Do not chmod/chown shared directories or anything outside your own subdir; do not sweep /tmp; clean only what you created. Kill servers you started (unique ports 185xx-189xx).
- No pushes, no GitHub writes, no real external network calls to payment providers, VIES, ECB or SMTP (use local mocks/fixtures; config vat_validator => MockVatIdValidator exists).
- Subagents cannot write report files: put the report in your final message only.

NOTE: R60 scripts are in commit 9788a2d under review/r60-repro/ (git -C /home/user/BareBonesEshop show 9788a2d:review/r60-repro/<path>). A clone WITH tags v2.1.0..v2.1.2 is scratchpad/r62/ops/clone — copy it with `cp -r` (NOT hardlinks) or `git clone --no-hardlinks`; NEVER chown/chmod anything that may share inodes with /home/user/BareBonesEshop/.git (check `find <dir> -links +1` is empty first). External services: Packeta API, carriers, banks, payment providers, VIES, ECB, SMTP — mock them locally only (look for existing test doubles/fixtures in cli/tests).
This diff is large; R64-R70 were reviewed elsewhere. Focus on NEW code paths (see your scope), read the CHANGELOG entries for 2.1.3+/R64-R70 to know what is claimed.

R63 findings found on 83d9afb but never delivered — check quickly whether each still holds on 8362b95 in your area (FIXED / STILL PRESENT):
a) emptied delivery_days falls back to hard-coded legacy '5-7'/'1-2' at checkout (Shipping.php unset + ShippingService::legacyMethodConfig) — shopper promised 1-2 days after shipping-import said "no delivery time";
b) RestoreRecovery::missingLive/absentBelow counts already-run jobs (completed/, failed/) as set-aside jobs -> doctor backup.set_aside FAIL (exit 1) after a routine files restore, invites replaying jobs; never clears;
c) shipping-import on a web-installed shop switches installer-disabled Standard/Express ON without warning (cli/setup.php ~192-202);
d) StoreSettings: domains put in no_dns are not counted as failed -> domains_untested cleared, never probed later;
e) Warehouse::bulkSetStock locks every feed SKU up front -> checkouts wait for whole feed transaction (1205 lock wait timeouts on large feeds); setAvailable vs mixed-cart checkout deadlock (lockSkus idx_wstock_sku vs totalAvailable idx_wstock_store_sku) and no retry of bulkSetStock;
f) CheckoutService::logSafeMessage masks numeric inputs as substrings (garbles amounts in logs); HTML checkout drops correlation_id (CheckoutPages.php);
g) GDPR salt held aside: admin erasure refusal shows raw English exception with absolute paths; customer erasure says only "failed (id)"; BoundedDns::unavailable() reason English inside localized message;
h) UpdaterCompat after_entries missing in this release are skipped silently (no arity check).

Report format: NEW findings first, by severity (HIGH/MEDIUM/LOW): file:line, concrete failure scenario, reproduced or not (repro path). Then the R63 a-h status in your area. Label speculation. English, concise.
