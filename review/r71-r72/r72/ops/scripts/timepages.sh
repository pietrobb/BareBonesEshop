#!/bin/bash
# timepages.sh <base> <cookiejar> <path>...
B=$1; J=$2; shift 2
for p in "$@"; do
  curl -s -b $J -c $J -o /tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r72/ops/tmp/last.html -m 300 -w "%{http_code} %{time_total}s %{size_download}B  $p\n" "$B/$p"
done
