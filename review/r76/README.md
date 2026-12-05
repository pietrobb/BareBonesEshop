# R76 review: report and repro scripts (main @ f58cebc)

Review-only material for the instance that fixes the R76 findings. **Do not merge this folder into main.** It is not
part of the shop, and the scripts carry hard-coded local paths.

- `R76.md`: the full report (Slovak). Each finding names its repro script, relative to this folder.
- `brief.md`: the brief the review agents worked from. `gates.txt`: gate results at f58cebc.
- `money/`: per-parcel COD returns (`r2_mixed_line.php`, `r1_chrono.php`), upgrade migration (`u2_upgrade.php`, `mig.php`;
  run phase `old` from `money/vdbf/` (dbf58e8) or `money/v17/` (17a8ce6)), HUF/CZK multi-parcel (`h6_multi.php`), races
  (`conc76.sh`), property test `prop76.php` (`runprop76.sh`), plus the adapted R75 repros.
- `ops/`: mail caps and retries (`lab76/incident76.php`, `outage76.php`, `dataclose76.php`, `rmaiban76.php`,
  `resendlogged76.php`, `migup76.sh`), adapted R75 scripts (`lab75/`, `lab/`), PHP 8.5 suite summaries (`s85/`).
- `acc/`: Playwright and shell scripts (`codmix.sh`, `zeropaid.sh`, `bkmsg.sh`, …); `acc/scripts/README.md` describes them.
- `suites/`: summaries of the full suites (SQLite, MySQL 8.4, MariaDB 11.4).

## Conventions

- Shop tree: `git archive f58cebc`, copy `vendor/bbf`, create `config.php` from `config.example.php`, and set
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
  `grep -rl /tmp/claude-0 . | xargs sed -i 's#/tmp/claude-0/[^ "'"'"']*/scratchpad/r76/#'"$PWD"'/#g'`.
- Passwords inside the scripts are test data.
