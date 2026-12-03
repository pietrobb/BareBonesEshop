# Review round R73: pietrobb/BareBonesEshop main @ ffbe94e (merge of PR #325, fixes for R71+R72) — TARGETED round
Do NOT re-review the whole project. Scope:
 (1) the diff 49d43c2c..ffbe94e (fix rounds R69..R72: `git -C /home/user/BareBonesEshop diff 49d43c2c ffbe94e`, 236 files; the R71/R72 part alone is `8362b95..ffbe94e`, 165 files). Hunt for bugs INTRODUCED BY THE FIXES: regressions, fixes applied in one place but not in its siblings, cases a fix did not cover.
 (2) whether each R71/R72 finding assigned to you is really fixed — verify BEHAVIOUR with the original repro (adapted), not the wording of the new test. One line each: VERIFIED FIXED / PARTIAL / NOT FIXED (+ repro if not fully fixed).
 (3) depth in your recurring-problem areas (see your scope).
Full reports: /home/user/BareBonesEshop is on branch claude/gifted-ramanujan-xttiuj; read `review/r71-r72/R71.md` and `review/r71-r72/R72.md` there (cat them). Original repro scripts: scratchpad/pkg/r71/ and scratchpad/pkg/r72/ (README in /home/user/BareBonesEshop/review/r71-r72/README.md). CHANGELOG.md at ffbe94e lists what the fix round claims.

INTENTIONAL DECISIONS — do NOT report as bugs: R71 #14 shipping not refunded on partial cancel (open legal decision; if you have a legal argument SK/CZ/EU, put it under a separate "For decision" heading); the "Gift" promotion was removed on purpose; a store created in admin is hidden by default on purpose.

SETUP
Repo checkout /home/user/BareBonesEshop is READ ONLY for you. Make your own tree: `git -C /tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r73/tree archive HEAD | tar --no-same-permissions -x -C <yourdir>/shop` (that clone is at ffbe94e; do not modify it, the coordinator runs suites in it), then `cp -r /home/user/BareBonesEshop/vendor/bbf <yourdir>/shop/vendor/` (remove vendor/bbf/.git in your copy), config.php from config.example.php. For an 8362b95 baseline: `git -C /home/user/BareBonesEshop archive 8362b95`.
Scratchpad: /tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r73/<your area>/ — export TMPDIR into your subdir.
Databases (all root/update-root; user bbe_ci/bbe-ci-pass may use DBs `bbe\_%` and `barebones\_%`):
 - MySQL 8.0.46: 127.0.0.1:3306 (container bbe-mysql)
 - MySQL 8.4.13: 127.0.0.1:3307 (container bbe-mysql84)
 - MariaDB 11.4.14: 127.0.0.1:3308 (container bbe-maria114)
 Use ONLY databases named bbe_r73_<area>_*; never touch barebones_* (the coordinator's full suites run there concurrently) or anything else. Drop yours when done.
 No mysql client on host: `docker exec -i <container> mysql|mariadb -uroot -pupdate-root ...`; dumps: `docker exec -i bbe-mysql84 mysqldump ...` / `docker exec -i bbe-maria114 mariadb-dump ...`.
PHP: host php is 8.3.6. PHP 8.5.13 is image `bbe-php85` (pdo_sqlite, pdo_mysql, mbstring, dom, sodium; NO gd, NO intl): `docker run --rm --network host -u $(id -u) -v <dir>:<dir> -w <dir> bbe-php85 php ...`.
Playwright: require('playwright') works from any dir; chromium.launch() needs no options.
Machine: 4 CPUs, shared with 4 other reviewers and 3 full test suites — keep load modest (no parallel fuzzers > 1 process, no 200k-order seeds unless your scope needs performance; reuse small data).

HARD RULES:
- Do not modify tracked files or config.php in /home/user/BareBonesEshop or in scratchpad/r73/tree; run nothing with cwd inside them except read-only git/grep/cat.
- Never stop/restart dockerd or any container, never `docker volume prune`/rm/`docker system prune`, never change server variables or users/grants. Drop your DBs when done.
- Do not chmod/chown shared directories or anything outside your own subdir; do not sweep /tmp; clean only what you created. Kill servers you started (your port range only).
- No pushes, no GitHub writes, no real external network calls (payment providers, VIES, ECB, SMTP, Packeta, carriers, banks): local mocks only (config `vat_validator => MockVatIdValidator`; cli/tests has test doubles). Set the mock BEFORE any checkout with a VAT ID.
- NEVER chown/chmod anything that may share inodes with a .git dir: use git archive / cp -r; check `find <dir> -links +1` is empty before any chown.
- Subagents cannot write report files for the coordinator: put the report in your final message only. Repro scripts go under scratchpad/r73/<area>/ (keep them; the coordinator publishes them).

Method: read the fix diff for your items, form a hypothesis, PROVE it on a real install (SQLite and, where SQL differs, MySQL 8.4 and MariaDB 11.4). Report only reproduced or unambiguously code-verified findings; skip cosmetics/style without user or correctness impact. Label anything else "speculative".

Report format (English, concise):
A) NEW findings by severity HIGH / MEDIUM / LOW — each: file:line, impact, who can abuse/trigger it, end-to-end verification, fix proposal, repro script path.
B) Verification table for your assigned R71/R72/R63 items: id | VERIFIED FIXED / PARTIAL / NOT FIXED | one line (+repro path when not fixed).
C) "For decision" (only if applicable). D) Areas checked, nothing found (one line each).
