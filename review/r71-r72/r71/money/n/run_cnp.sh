#!/bin/bash
cd "$(dirname "$0")"; export TMPDIR=$PWD/tmp
for s in "$@"; do php cn_prop.php sqlite $PWD/tmp/cnp_$s.db $s 250 > out/cnp_sqlite_$s.txt 2>&1; rm -f tmp/cnp_$s.db*; done
