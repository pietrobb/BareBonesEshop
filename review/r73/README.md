# R73 review: report and repro scripts (main @ ffbe94e)

Review-only material for the instance that fixes the R73 findings. **Do not merge this folder into main.** It is not
part of the shop, and the scripts carry hard-coded local paths.

- `R73.md`: the full report (Slovak). Each finding names its repro script, relative to this folder.
- `brief.md`: the brief the review agents worked from. `gates.txt`: gate results at ffbe94e.
- `secA/`, `secC/`: security. Staging races, backup MFA bypass, re-auth, cross-store catalog/reviews, GDPR, Referer
  tokens, IPv6 /48.
- `money/`: partial cancellation, refunds, credit notes, B2B exposure, withdrawal, property test `prop73.php`.
- `ops/`: backorder allocation, mail retries, SQL portability (SQLite / MySQL 8.4 / MariaDB 11.4), migrations, PHP 8.5.
  Suite logs are in `ops/logs/`.
- `acc/`: Playwright scripts (`acc/scripts/*.js`) and PHP helpers.
- `verify/`: the coordinator's re-run of the R72 #1 e-mail template repro against ffbe94e.

## Conventions

- Shop tree: `git archive ffbe94e`, copy `vendor/bbf`, create `config.php` from `config.example.php`, and set
  `vat_validator => MockVatIdValidator`.
  - `ops/scripts/mkshop.sh` builds an install.
  - `secA` scripts were run against a shop prepared with `tests/e2e/prepare.php` and the e2e seed.
- Money repros take `sqlite <file>` or `mysql <db>`. Set `MYPORT=3307` for MySQL 8.4 or `MYPORT=3308` for MariaDB 11.4.
- Databases ran in docker; all are local, throwaway test credentials:
  - MySQL 8.0 on 3306, MySQL 8.4 on 3307, MariaDB 11.4 on 3308;
  - root/`update-root`, user `bbe_ci`/`bbe-ci-pass`.
- PHP 8.5 was the `php:8.5-cli` image plus `pdo_mysql`, with no gd or intl. Run the suite with `-d memory_limit=-1`
  and a `git` binary available.
- Replace the hard-coded scratch paths with your own directory:
  `grep -rl /tmp/claude-0 . | xargs sed -i 's#/tmp/claude-0/[^ "'"'"']*/scratchpad/r73/#'"$PWD"'/#g'`.
- Passwords inside the scripts are test data.
