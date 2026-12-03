#!/bin/bash
A=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/acc
cd $A/app-$1 && shift && TMPDIR=$A/tmp INST=$(basename $PWD | sed 's/app-//') php -d auto_prepend_file=$A/scripts/packeta-mock.php cli/worker.php "$@"
