# R74 ops repros (copied from review/r73/ops, paths -> scratchpad/r74/ops, DBs bbe_r74_ops_*)
scripts/mkshop.sh <name> shop|base sqlite|m84|maria [port]   install (shop = dbf58e8, base = ffbe94e)
scripts/seedsq.php / seed100k.sql / seedproducts.php / seedwaiting.php / mkcsv.php   R73 #6 data (100k orders, 20k waiting lines)
lab/importstock.php, writeprobe.php, lockprobe.php   R73 #6 import timing and lock probes
lab/rerunmig.php      run migration 20261204090000 up() again (idempotency, timing)
lab/receipt1.php      +1 receipts of the waiting SKU (timing)
lab/sweeptime.php     BackorderAllocation::sweep() timing
lab/waitflow.php      every path that creates/changes/releases waiting lines; index vs lines after each step
lab/smtpmock.php      local SMTP mock (modes ok | refuse | dataclose) - start: php lab/smtpmock.php 18898 <dir>
lab/mailretry.sh / mailretry2.php   R73 #7 original repro (merchant_notify with SMTP down)
lab/mailrl.php        NEW: requeued mail counts its own failures in the 10/h rate limit -> withdrawal_account_mail and invoice_issue end "completed", never sent (DB queue: setup <port> | tick | status)
lab/paylink.php       NEW: manual order payment link refused inline -> nothing queued, never sent again
lab/mailerase.php     withdrawal_account_mail after a GDPR erasure: mail still sent, fresh iban_token on the erased statement
lab/lower74.php       R73 #24 through the app code (export, warehouse, search fallback, GDPR lookup)
lab/retentionmask.php R71 #18 (run: end to end log line)
lab/packetachain.php  R73 #25 tracking chain: runs, parcels asked once, older ones daily
scan/probe.php        8.5-deprecated patterns the AuditRound73Php85Regression token scan misses
