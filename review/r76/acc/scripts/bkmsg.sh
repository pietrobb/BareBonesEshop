#!/bin/bash
# R76 NEW (LOW): messages for a pre-restore backup download by the honest MFA owner. INST=sq SNAP=191714.db FLOOR=<restore-recovery dir> ./bkmsg.sh
# 1 valid code: downloads; 2 the same code again (same 30 s step): told "only with a code from an app used before that restore (not a recovery code)"
# instead of "wrong or already used"; 3 a 5-digit typo and 4 "123 456": same misleading message; 5 floor lock unavailable + valid code: same.
cd "$(dirname "$0")"; INST=${INST:-sq}; export INST TMPDIR=$(cd ../tmp && pwd); R=${FLOOR:?}; RL() { (cd ../app-$INST && php tests/e2e/reset-rate-limits.php >/dev/null); }
RL; echo "1 valid:   $(node bkact.js download $SNAP admin 2>&1 | tail -1)"
echo "2 reused:  $(node bkact.js download $SNAP cur:admin 2>&1 | tail -1)"
echo "3 12345:   $(node bkact.js download $SNAP literal:12345 2>&1 | tail -1)"
echo "4 123 456: $(node bkact.js download $SNAP 'literal:123 456' 2>&1 | tail -1)"
mv $R/mfa-floor.json.lock $R/lock.bak 2>/dev/null; ln -s /nonexistent-r76 $R/mfa-floor.json.lock
echo "5 no lock: $(node bkact.js download $SNAP admin 2>&1 | tail -1)"
rm -f $R/mfa-floor.json.lock; mv $R/lock.bak $R/mfa-floor.json.lock 2>/dev/null
python3 -c "import json;d=json.load(open('$R/mfa-floor.json'));d.update(mfa_failures=0,mfa_locked_until=0);json.dump(d,open('$R/mfa-floor.json','w'))"
