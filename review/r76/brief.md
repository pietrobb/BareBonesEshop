# Review round R76: pietrobb/BareBonesEshop main @ f58cebc (merge of PR #331, fixes for R75) — TARGETED round
Do NOT re-review the whole project. Scope:
 (1) the fix diff 17a8ce6..f58cebc (15 commits, 35 files: `git -C /home/user/BareBonesEshop diff 17a8ce6 f58cebc`; commit messages list what each fix claims). Hunt for bugs INTRODUCED BY THE FIXES: regressions, inconsistent fixes, cases a fix did not cover, siblings of the fixed pattern elsewhere in the code (grep for the same pattern!).
 (2) whether each R75 finding assigned to you is really fixed — verify BEHAVIOUR with the original R75 repro (adapted), not the wording of the new test. One line each: VERIFIED FIXED / PARTIAL / NOT FIXED (+ repro if not fully fixed).
R75 report: `cat /home/user/BareBonesEshop/review/r75/R75.md` (Slovak; numbered findings 1-15 and verification table; earlier: review/r74/R74.md). R75 repro scripts: /home/user/BareBonesEshop/review/r75/<area>/ (README.md there) — copy, do not edit in place.

INTENTIONAL DECISIONS — do NOT report as bugs: shipping not refunded on partial cancel (R71 #14) and the "For decision" item of R73 (withdrawal of all delivered goods of a part-cancelled order without delivery refund) unless the diff changed it; the "Gift" promotion removed; a store created in admin hidden by default.

SETUP
Repo checkout /home/user/BareBonesEshop is READ ONLY for you. Your tree: `git -C /tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r76/tree archive HEAD | tar --no-same-permissions -x -C <yourdir>/shop` (clone at f58cebc; do not modify it), then `cp -r /home/user/BareBonesEshop/vendor/bbf <yourdir>/shop/vendor/` (remove vendor/bbf/.git in your copy), config.php from config.example.php. Baseline 17a8ce6: `git -C /home/user/BareBonesEshop archive 17a8ce6`.
Scratchpad: /tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r76/<your area>/ — export TMPDIR into your subdir.
Databases (root/update-root; user bbe_ci/bbe-ci-pass may use `bbe\_%` and `barebones\_%`): MySQL 8.0.46 127.0.0.1:3306 (bbe-mysql), MySQL 8.4.13 :3307 (bbe-mysql84), MariaDB 11.4.14 :3308 (bbe-maria114). Use ONLY databases named bbe_r76_<area>_*; never touch barebones_* (the coordinator's full suites run there concurrently). Drop yours when done. Clients on host: /opt/mariadb-client/bin/mariadb and mariadb-dump (work against all three servers), or `docker exec -i <container> mysql|mariadb ...`.
PHP: host 8.3.6. PHP 8.5.13 = image `bbe-php85` (pdo_sqlite, pdo_mysql, mbstring, dom, sodium; NO gd/intl/pcntl): `docker run --rm --network host -u $(id -u) -v <dir>:<dir> -w <dir> bbe-php85 php ...` (add `-v /usr/bin/git:/usr/bin/git:ro -v /usr/lib/git-core:/usr/lib/git-core:ro` if git is needed).
Playwright: require('playwright') works from any dir; chromium.launch() needs no options.
Machine: 4 CPUs shared with 3 other reviewers and 4 full suites — keep load modest (1 process for fuzzers, small data unless your item is about performance).

HARD RULES:
- Do not modify tracked files or config.php in /home/user/BareBonesEshop or scratchpad/r76/tree; run nothing with cwd inside them except read-only git/grep/cat.
- Never stop/restart dockerd or any container, never `docker volume prune`/rm/`docker system prune`, never change server variables or users/grants. Drop your DBs when done.
- Do not chmod/chown shared directories or anything outside your own subdir; do not sweep /tmp; clean only what you created. Kill servers you started (your port range only).
- No pushes, no GitHub writes, no real external network calls (payment providers, VIES, ECB, SMTP, Packeta, carriers, banks): local mocks only (config `vat_validator => MockVatIdValidator` BEFORE any checkout with a VAT ID; cli/tests has test doubles).
- NEVER chown/chmod anything that may share inodes with a .git dir: use git archive / cp -r; check `find <dir> -links +1` is empty before any chown.
- Use `rm -rf "${VAR:?}/..."` form for any variable-based removal.
- Put your report in your final message only. Keep repro scripts under scratchpad/r76/<area>/ (the coordinator publishes them).

Method: read the fix diff for your items, form a hypothesis, PROVE it on a real install (SQLite and, where SQL differs, MySQL 8.4 and MariaDB 11.4). Report only reproduced or unambiguously code-verified findings; skip cosmetics/style without user or correctness impact. Label anything else "speculative".

Report format (English, concise):
A) NEW findings by severity HIGH / MEDIUM / LOW — each: file:line, impact, who can abuse/trigger it, end-to-end verification, fix proposal, repro script path.
B) Verification table for your assigned R75 items: id | VERIFIED FIXED / PARTIAL / NOT FIXED | one line (+repro path when not fixed).
C) Areas checked, nothing found (one line each).

NOTE for R76: also review the new migration 20261205090000_cod_door_cash_returns_paid_out (upgrade repair) and the npm dependency changes (package.json overrides: minimatch, chrome-launcher for @lhci/cli). Do NOT work on e-mail template secret-link parser bypasses, and do NOT develop attacks against the backup MFA floor or other second-factor checks — verify those only defensively (does the documented fail-closed behaviour happen for missing/corrupt/old files; code review).
