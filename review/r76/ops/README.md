# R76 ops repros (scratchpad/r76/ops; DBs bbe_r76_ops_*, dropped; SMTP mock port 18898)
Setup as R75: scripts/mkshop.sh <name> shop|base sqlite|m80|m84|maria [port] (shop = f58cebc, base = 17a8ce6);
scripts/setq.php <inst> database; php lab/smtpmock.php 18898 ./smtp (mode file ./smtp/mode: ok|refuse|dataclose).
R75 originals: lab75/*.php (rmaiban, wdinline fellback|ratelimit, rmaerase, dataclose).
New (lab76/):
  rmaiban76.php <inst> 18898 ./smtp refuse|fellback|ratelimit|erase|reject|dataclose   R75 #2 variants (rma_account_mail)
  dataclose76.php <inst> 18898 ./smtp     R75 #13 with the day-long wait simulated (ages email_log): 43 copies over 3 days (base 39)
  outage76.php <inst> 18898 ./smtp        SMTP refused for 20 tries then back: digital_fulfill dies, order mail waits a day (base: delivered)
  incident76.php <inst> 18898 ./smtp      20 refused incident alerts in an outage: the next 24 h of e-mail alerts are rate_limited (base: delivered)
  resendlogged76.php <inst> 18898 ./smtp  admin "send IBAN link" with a fell-back provider: told sent, old link dead, nothing queued
  migseed76.php + migup76.sh <sqlite|m80|m84|maria>   migration 20261205090000 as upgrade 17a8ce6->f58cebc, re-run, forced re-run
s85/run85.sh: full suite on PHP 8.5.13, E_ALL, git mounted.
