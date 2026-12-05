#!/bin/bash
# R76 R75#3 defensive: download of the pre-restore snapshot with a legitimate admin code, the floor file missing / corrupt /
# R74 "time only" / 17a8ce6 shape (restores without open). INST=sq SNAP=191714.db OLD=191709.db FLOOR=<restore-recovery dir> ./bkfloor.sh
cd "$(dirname "$0")"; INST=${INST:-sq}; export INST TMPDIR=$(cd ../tmp && pwd); R=${FLOOR:?}; RL() { (cd ../app-$INST && php tests/e2e/reset-rate-limits.php >/dev/null); }
[ -f ../tmp/floor-real-$INST.json ] || cp $R/mfa-floor.json ../tmp/floor-real-$INST.json
put() { case $1 in
  missing) rm -f "$R/mfa-floor.json";;
  corrupt) echo '{"time": 17964' > $R/mfa-floor.json;;
  timeonly) python3 -c "import json;d=json.load(open('../tmp/floor-real-$INST.json'));print(json.dumps({'time':d['time']}))" > $R/mfa-floor.json;;
  r75shape) python3 -c "import json;d=json.load(open('../tmp/floor-real-$INST.json'));print(json.dumps({'time':d['time'],'restores':[{'time':r['time'],'secrets':r['secrets']} for r in d['restores']]}))" > $R/mfa-floor.json;;
  real) python3 -c "import json;d=json.load(open('../tmp/floor-real-$INST.json'));d.update(mfa_failures=0,mfa_locked_until=0);print(json.dumps(d))" > $R/mfa-floor.json;;
 esac; }
for s in ${CASES:-real missing corrupt timeonly r75shape real}; do RL; put $s; echo "--- $s"
  node bkact.js download ${SNAP:?} admin 2>&1 | grep -E "DOWNLOAD|Error|error" | head -3; [ -n "$OLD" ] && node bkact.js download $OLD admin 2>&1 | grep -E "DOWNLOAD|Error|error" | head -3
  [ -n "$LG" ] && node bkact.js download $SNAP admin 2>&1 | grep -E "DOWNLOAD|Error|error" | head -3
done
