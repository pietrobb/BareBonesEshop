#!/bin/sh
echo "$1" | /tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/bin/dockmysql -ubbe_ci -pbbe-ci-pass bbe_r72_acc_cs 2>&1 | grep -v Warning
