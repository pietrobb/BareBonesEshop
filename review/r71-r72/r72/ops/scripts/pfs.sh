#!/bin/bash
# pfs.sh <url-path>: diff performance_schema digest stats around one request
S=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r72/ops
Q="SELECT DIGEST, COUNT_STAR, SUM_TIMER_WAIT, SUM_ROWS_EXAMINED, REPLACE(REPLACE(LEFT(DIGEST_TEXT,300),'\n',' '),'\t',' ') FROM performance_schema.events_statements_summary_by_digest WHERE SCHEMA_NAME='${DB:-bbe_r72_ops_main}'"
echo "$Q" | $S/scripts/mysql -uroot -pupdate-root -N 2>/dev/null > $S/tmp/pfs-a.tsv
$S/scripts/timepages.sh http://127.0.0.1:${PORT:-18801} $S/tmp/cj "$1"
echo "$Q" | $S/scripts/mysql -uroot -pupdate-root -N 2>/dev/null > $S/tmp/pfs-b.tsv
python3 - "$S/tmp/pfs-a.tsv" "$S/tmp/pfs-b.tsv" <<'PY'
import sys
def load(p):
    d={}
    for l in open(p, encoding='utf-8', errors='replace'):
        f=l.rstrip('\n').split('\t')
        if len(f)<5: continue
        d[f[0]]=(int(f[1]),int(f[2]),int(f[3]),f[4])
    return d
a=load(sys.argv[1]); b=load(sys.argv[2])
rows=[]
for k,v in b.items():
    o=a.get(k,(0,0,0,''))
    dc=v[0]-o[0]; dt=(v[1]-o[1])/1e9; dr=v[2]-o[2]
    if dc>0: rows.append((dt,dc,dr,v[3]))
rows.sort(reverse=True)
print("total queries", sum(r[1] for r in rows), "total ms %.0f" % sum(r[0] for r in rows))
for r in rows[:8]: print("%8.0f ms  n=%-5d rows=%-9d %s" % r)
PY
