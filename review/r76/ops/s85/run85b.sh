#!/bin/bash
# Full suite on PHP 8.5.13 (bbe-php85) with error_reporting=E_ALL, as CI's 8.5 job; git mounted; non-root (root-only
# Whole suite again with AuditRound7CatalogRegression (imagecreatetruecolor, gd absent) skipped; a resume from index 541 lost earlier state (no such table: gdpr_events).
# bbe-step tests need pcntl, absent in the image). The ops dir is mounted at /r76ops (the scratchpad parent is 0700).
docker run --rm --init --network host -u 65534:65534 -e HOME=/r76ops/s85/tmp -e R76_FROM=0 -e R76_SKIP=AuditRound7CatalogRegression -e TMPDIR=/r76ops/s85/tmp -v /tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r76/ops/s85:/r76ops/s85 -v /usr/bin/git:/usr/bin/git:ro -v /usr/lib/git-core:/usr/lib/git-core:ro -w /r76ops/s85/shop bbe-php85 php -d memory_limit=-1 -d error_reporting=E_ALL cli/test.php > /tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r76/ops/s85/suite85-full-skipgd.log 2>&1
echo "rc=$?" >> /tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r76/ops/s85/suite85-full-skipgd.log
