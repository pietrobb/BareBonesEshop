# R75 review: report and repro scripts (main @ 17a8ce6)

Review-only material for the instance that fixes the R75 findings. **Do not merge this folder into main.** It is not
part of the shop, and the scripts carry hard-coded local paths.

- `R75.md`: the full report (Slovak). Each finding names its repro script, relative to this folder.
- `brief.md`: the brief the review agents worked from. `gates.txt`: gate results at 17a8ce6.
- `npm-audit.txt`: the npm audit output behind finding 15.
- `sec/`: R74 security repros with adapted paths (`sec/scripts/`), the MFA floor checks.
- `money/`: COD refused parcel (`n1_cod_refused.php`), upgrade gap (`u1_upgrade.php`), races (`conc75.sh`), HUF split
  (`h5_huf_split.php`), property test `prop75.php` (`runprop75.sh`); adapted R74 repros in `money/r74/`.
- `ops/`: mail retry (`lab75/rmaiban.php`, `wdinline.php`, `rmaerase.php`, `dataclose.php`, `rl75.php`), QR under the
  JIT (`qr/gen.php`, `qr/decode.py`, `qr/jit83.sh`), source scan probes (`scan/`), R59 race kit (`r59kit/`), PHP 8.5
  suite summaries (`s85/`).
- `acc/`: Playwright scripts; `acc/scripts/README.md` describes the installs and every script.
- `verify/`: the coordinator's attempt at the R74 GDPR repros (they need a seeded shop).
- `suites/`: summaries of the full suites (SQLite, MySQL 8.4, MariaDB 11.4).

## Conventions

- Shop tree: `git archive 17a8ce6`, copy `vendor/bbf`, create `config.php` from `config.example.php`, and set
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
  `grep -rl /tmp/claude-0 . | xargs sed -i 's#/tmp/claude-0/[^ "'"'"']*/scratchpad/r75/#'"$PWD"'/#g'`.
- Passwords inside the scripts are test data.
