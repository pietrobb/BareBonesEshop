#!/bin/bash
# r59race.sh <tree> : R74 low 20. Copies <tree> to a temp dir, adds R75RacyProbe.php (catalog changed in this second) and
# makes AuditRound59SellerRegression's two first sitemap sends straddle a second boundary (the full-suite flake, forced).
# dbf58e8: "3 builds instead of 2" every run; 17a8ce6: passes (the test waits until the catalog is not racy).
set -e
K=$(cd $(dirname $0) && pwd); T=$(mktemp -d); cp -r "$1" $T/shop; cd $T/shop
cp config.example.php config.php; mkdir -p db cache logs jobs; cp $K/R75RacyProbe.php cli/tests/scenarios/
sed -i 's/\$r59sFirst = \[\$r59sSend(), \$r59sSend()\];/$r59sFirst = [$r59sSend(), (static function (): void { usleep((int)((1 - fmod(microtime(true), 1)) * 1e6) + 50000); })() ?? $r59sSend()];/' cli/tests/scenarios/AuditRound59SellerRegression.php
for i in 1 2 3; do R75_RACY_AHEAD=0 php cli/test.php --only=FoundationScenario.php,R75RacyProbe.php,AuditRound59SellerRegression.php 2>&1 | grep -m1 -E "(PASS|FAIL)\] R59 low: the cached sitemap" | cut -c1-90; done
cd /; rm -rf "${T:?}"
