#!/bin/bash
# f11.sh: legal text + pending/failed jobs + shipping/mail, backup with files, wipe live (new server), restore --files-only, doctor; then move in
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/ops
SH=$W/upd/shop-v212-sqliteA; P=$W/upd/priv-barebones-e2e-v212-sqliteA; cd $SH
doc(){ php cli/setup.php doctor --json | php -r '$d=json_decode(stream_get_contents(STDIN),true); foreach($d["checks"] as $c) if(in_array($c["name"],["backup.set_aside","gdpr.salt","backup.restore_leftovers"])||str_contains($c["name"],"aside")) echo "  [",$c["status"],"] ",$c["name"],": ",str_replace("'$P'","\$P",$c["message"]),"\n";'; }
php -r 'require "src/autoload.php"; Bootstrap::initStoreContext("/","","default"); var_dump(DataOverrides::saveLegal("terms","en","<p>R63 terms</p>","default")); echo JobQueue::push("email.send", ["to"=>"a@example.test","subject"=>"r63"]), "\n"; echo JobQueue::push("email.send", ["to"=>"b@example.test","subject"=>"r63b"]), "\n";'
mkdir -p $P/jobs/failed; echo '{"type":"email.send","payload":{},"error":"x"}' > $P/jobs/failed/r63-failed-1.json
find $P/legal $P/jobs -type f | sed "s#$P#\$P#"
php cli/backup.php --label=manual 2>&1 | tail -1
B=$(php cli/restore.php --list 2>/dev/null | grep -o '[0-9/]*eshop-[0-9-]*\.db' | head -1); echo "backup $B"
rm -rf $P/legal $P/jobs/pending/* $P/jobs/failed $P/stores.json $P/secrets/gdpr_salt $P/shipping-methods.json
php cli/restore.php $B --files-only --yes 2>&1 | grep -E "set aside|written|WARNING" | sed "s#$P#\$P#g" | cut -c1-300
echo "doctor after new-server restore:"; doc
A=$(ls -d $P/restore-recovery/from-backup/*/ | tail -1); echo "aside: $(find $A -type f | sed "s#$A##" | tr '\n' ' ')"
# merchant moves in salt, stores, legal, the pending jobs; not the failed job (it ran on the old server)
mv $A/gdpr_salt $P/secrets/gdpr_salt; mv $A/stores.json $P/stores.json; mkdir -p $P/legal; cp -a $A/legal/. $P/legal/; rm -rf $A/legal; mkdir -p $P/jobs/pending; mv $A/jobs/pending/* $P/jobs/pending/ 2>/dev/null
echo "doctor after moving in all but the old failed job:"; doc
