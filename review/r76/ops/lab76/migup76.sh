#!/bin/bash
# migup76.sh <sqlite|m80|m84|maria>: install 17a8ce6, seed pre-R74 rows (migseed76.php), overlay f58cebc, migrate (upgrade),
# migrate again (nothing pending), then forget the migration's row and run it again (idempotency), checksums status.
set -e
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r76/ops
K=$1; N=u$K; I=$W/inst/$N
SEED=5 bash $W/scripts/mkshop.sh $N base $K 18810 | tail -1
php $W/lab76/migseed76.php $I seed
echo -n "before upgrade: "; php $W/lab76/migseed76.php $I show
cp -r $W/shop/. $I/
cd $I
php cli/migrate.php --skip-backup | tail -2
echo -n "after upgrade:  "; php $W/lab76/migseed76.php $I show
php cli/migrate.php --skip-backup | tail -1
echo -n "second migrate: "; php $W/lab76/migseed76.php $I show
php -r 'chdir($argv[1]); require "src/autoload.php"; Db::get()->exec("DELETE FROM schema_migrations WHERE name LIKE '"'"'20261205090000%'"'"'");' $I
php cli/migrate.php --skip-backup | tail -1
echo -n "forced re-run:  "; php $W/lab76/migseed76.php $I show
php cli/migrate.php status 2>&1 | grep -i "2026120509\|mismatch\|pending\|missing" | head -5
