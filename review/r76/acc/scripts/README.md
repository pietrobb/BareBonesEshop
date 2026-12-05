# R76 acceptance (acc) — main @ f58cebc
Installs (tests/e2e/prepare.php + cli/migrate.php + cli/seed.php --count=30 + tests/e2e/seed.php, vat_validator=MockVatIdValidator):
`app-sq` SQLite :18901, `app-my` MySQL 8.4 (bbe_r76_acc_my_e2e_test) :18902, `app-ma` MariaDB 11.4 (bbe_r76_acc_ma_e2e_test) :18903.
`../start.sh sq my ma` starts them (PATH with /opt/mariadb-client/bin for backups); `INST=sq|my|ma`. Helpers copied from R75 (lib.js, mkmoney.php, q.php, fsub2.js, forms.js, page.js, bkact.js ...).
NOTE: sq uses config.example's backup_recovery_dir (../bareboneseshop-private/restore-recovery); my/ma were switched to barebones-e2e-<inst>/restore-recovery.
mkmoney.php: env QB=<n> orders P2 x n (cod-open with QB=2 leaves one P2 unshipped).

| script | checks |
|---|---|
| invall.sh (R75) | #8: fully credited unpaid invoice order not listed in Awaiting payments; "taken off what the order owes" flash |
| invstale.sh / invstale.js | #8: stale Awaiting payments tab, return credited meanwhile, "Mark as paid" -> nothing_owed, nothing booked |
| zeropaid.sh | NEW LOW: same order, order page "Change payment -> Paid" with empty amount books Paid 0,00 € (digital_fulfill queued); "0" refused with "leave the field empty for the full order total" |
| overpay.sh (R75) | #9: paid_over / paid_partial name the debt; manual refund prefilled with the overpayment; door cash line |
| langs.sh / langs.js | #8/#9 flashes, prefill and door line in sk cs hu en de pl |
| codmix.sh / rmaui.js | COD parcel 1 delivered, rest cancelled in the admin, parcel 2 refused; shop return of the refused goods + return of a delivered unit. QB=2 (rest unshipped): refused goods taken off the debt (OK). Default (everything shipped): NEW MEDIUM, the refused goods await a payout. MIX=1: one return of both |
| codmix2.sh | same with ST=shipped / returned instead of cancelled (no return possible) |
| bkfloor.sh | R75 #3: pre-restore snapshot download with a legitimate code, floor file real / missing / corrupt / R74 "time only" / 17a8ce6 shape |
| bkmsg.sh | NEW LOW: reused code, 5-digit typo, "123 456", floor lock unavailable -> "only with a code from an app used before that restore (not a recovery code)" |
| bkact.js | backups create/download/restore; path by substring (e.g. 191714.db); codes admin / cur:admin (current step, reuse) / literal:X |
