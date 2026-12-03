#!/bin/bash
L=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/secA/lab
cd $L/shop && TMPDIR=$L/../tmp php $L/totp.php $L/shop "$@"
