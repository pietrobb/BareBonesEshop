# R74 review: report and repro scripts (main @ dbf58e8)

Review-only material for the instance that fixes the R74 findings. **Do not merge this folder into main.** It is not
part of the shop, and the scripts carry hard-coded local paths.

- `R74.md`: the full report (Slovak). Each finding names its repro script, relative to this folder.
- `brief.md`: the brief the review agents worked from. `gates.txt`: gate results at dbf58e8.
- `sec/`: backup MFA, My account TOTP rotation, admin users, recovery window, reviews, Referer keys, withdrawal
  statement IBAN / GDPR, staging leftovers, IPv6 /48 (`sec/scripts/lib.sh` holds the helpers).
- `money/`: partial cancellation and debt, concurrency (`conc74.sh`), COD, overpayment, HUF/CZK, property test
  `prop74.php` (`runprop.sh`); the adapted R73 repros sit next to them.
- `ops/`: waiting-SKU index and import performance, mail retries and rate limit (`lab/mailrl.php`, `lab/smtpmock.php`),
  payment link, PHP 8.5 scan probe (`scan/probe.php`), Packeta chain, `Db::lower`; PHP 8.5 suite summaries in
  `ops/logs/`.
- `acc/`: Playwright scripts; `acc/scripts/README.md` describes the installs and every script.
- `suites/`: summaries of the full suites (SQLite, MySQL 8.4, MariaDB 11.4).

## Conventions

- Shop tree: `git archive dbf58e8`, copy `vendor/bbf`, create `config.php` from `config.example.php`, and set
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
  `grep -rl /tmp/claude-0 . | xargs sed -i 's#/tmp/claude-0/[^ "'"'"']*/scratchpad/r74/#'"$PWD"'/#g'`.
- Passwords inside the scripts are test data.
