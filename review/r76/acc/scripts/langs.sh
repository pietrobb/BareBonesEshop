#!/bin/bash
# R76 #8/#9 messages in sk cs hu en de pl (es). INST=sq|my|ma ./langs.sh [langs]
set -e; cd "$(dirname "$0")"; INST=${INST:-sq}; export INST TMPDIR=$(cd ../tmp && pwd); LANGS=${1:-sk,cs,hu,en,de,pl}
mkrma() { php -r 'chdir($argv[1]); require "src/autoload.php"; Bootstrap::initStoreContext("/","","default"); $u=[]; foreach(Orders::items((int)$argv[2]) as $it) $u[(int)$it["id"]]=(int)$it["quantity"]; echo Rma::create((int)$argv[2], null, "all back", $u, "")[1];' ../app-$INST $1; }
PLAN="{"
for l in ${LANGS//,/ }; do
 A=$(php mkmoney.php ../app-$INST inv-open la$RANDOM@example.test 2>&1 | tail -1 | awk '{print $2}'); R=$(mkrma $A)
 B=$(php mkmoney.php ../app-$INST inv-return lb$RANDOM@example.test 2>&1 | tail -1); BID=$(echo $B | awk '{print $2}'); T=$(echo $B | awk '{print $7}')
 PLAN="$PLAN\"$l\":{\"inv\":$A,\"rma\":$R,\"ret\":$BID,\"total\":\"$(python3 -c "print('%d,%02d' % divmod($T,100))")\"},"
done
PLAN="${PLAN%,}}"; C=$(php mkmoney.php ../app-$INST cod-open lc$RANDOM@example.test 2>&1 | tail -1); echo "$C"; CID=$(echo $C | awk '{print $2}')
node langs.js "$PLAN" $CID
