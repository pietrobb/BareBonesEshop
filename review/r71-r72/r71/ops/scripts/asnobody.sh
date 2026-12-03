#!/bin/bash
# asnobody.sh <cmd...> : run in private mount ns with ops dir at /media/ops, as nobody, cwd /media/ops/clone
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/ops
exec unshare -m bash -c '
mount --bind "$0" /media || exit 1
cd /media/clone
export TMPDIR=/media/tmpn HOME=/media/tmpn GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_COUNT=2 GIT_CONFIG_KEY_0=tar.umask GIT_CONFIG_VALUE_0=022 GIT_CONFIG_KEY_1=safe.directory GIT_CONFIG_VALUE_1="*"
exec setpriv --reuid=65534 --regid=65534 --clear-groups "$@"
' "$W" "$@"
