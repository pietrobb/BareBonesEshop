#!/bin/sh
# Recreate the R72 secB lab: worktree at 8362b95, SQLite install on :18601, manager account, verified customer.
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r72/secB; export TMPDIR=$W/tmp; mkdir -p $TMPDIR $W/out
git -C /home/user/BareBonesEshop worktree add $W/tree 8362b95 && cp -r /home/user/BareBonesEshop/vendor/bbf $W/tree/vendor/
cd $W/tree
BBE_ADMIN_PASSWORD='Owner-pass-12345' php cli/setup.php install --app-url=http://127.0.0.1:18601 --admin-email=owner@example.com --admin-username=owner --db-driver=sqlite >/dev/null
php cli/seed.php --count=10 >/dev/null
BBE_ADMIN_PASSWORD='Manager-pass-12345' php cli/admin-user.php create --username=mgr --role=manager --store=default --no-mfa
php -r 'require "src/autoload.php"; Bootstrap::initStoreContext("/", "127.0.0.1"); Customers::register("victim@example.com", "Victim-pass-123", "Victim"); Db::get()->prepare("UPDATE customers SET email_verified_at=CURRENT_TIMESTAMP, locale=? WHERE email=?")->execute(["sk","victim@example.com"]);'
# then: $W/scripts/srv.sh start; python3 -I $W/scripts/attacker.py 18602 $W/out/attacker.log &  W=$W node $W/scripts/email_leak_e2e.js
