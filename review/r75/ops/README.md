# R75 ops repros (scratchpad/r75/ops; DBs bbe_r75_ops_*; SMTP mock port 18898)
Setup: scripts/mkshop.sh <name> shop|base sqlite|m84|maria [port] (shop = 17a8ce6 tree in ./shop, base = dbf58e8 in ./base);
scripts/setq.php <inst> database   switch an install to the DB queue;  php lab/smtpmock.php 18898 ./smtp  (mode file ./smtp/mode: ok|refuse|dataclose)
All lab75 scripts: php lab75/<x>.php <inst dir> 18898 ./smtp [...]; they time-travel queued jobs (file and DB backends) and run cli/worker.php --once.

R74 items (adapted R74 scripts in lab/):
  lab/mailrl.php (#6 failed half, DB queue), lab75/rl75.php (#6 rate_limited half), lab/paylink.php (#7),
  lab75/wdjoblogged.php (#19 job path: IBAN link logged for a misconfigured provider -> requeued -> sent)
  r59kit/r59race.sh <tree> (#20: forces the second boundary between the two sitemap sends; base FAIL 3/3, fix PASS 3/3)
  scan/runscan.php <tree> scan/probe.php scan/probe2.php (#21: runs the tree's own $r73pScan over the probes)
New findings:
  lab75/rmaiban.php      return's IBAN link (Withdrawal::refundAccountMail) refused -> never retried
  lab75/wdinline.php fellback|ratelimit   statement IBAN link sent inline by Withdrawal::submit: logged/rate_limited -> never queued
  lab75/rmaerase.php     rma_received_mail (and complaint_mail) sent after the customer's GDPR erasure, with the erasure marker as reason
  lab75/dataclose.php    SMTP delivers but drops the 250: 39 invoice copies (dbf58e8: 10)
QR / JIT (qr/): gen.php <tree> <seed> <count> <out.jsonl> (run under any PHP/JIT ini), decode.py (independent decoder:
  patterns, format/version BCH, level M, RS syndromes, payload); jit83.sh <tree> (8.3.6 hot_return=1+hot_side_exit=1).
PHP 8.5 suite: s85/run85.sh (+ run85b.sh resume after the gd abort), logs s85/suite85-*.log
