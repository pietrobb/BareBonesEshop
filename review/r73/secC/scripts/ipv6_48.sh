#!/bin/sh
# R71 #18: one IPv6 /48 (here 2001:db8:aa::/48) posts 5 browser-error reports from 5 of its /64s, through a trusted proxy
# (trusted_proxies = ['127.0.0.1']; X-Forwarded-For = the client). Each /64 counts as a different reporter.
B=${1:-http://127.0.0.1:18601}
for n in 1 2 3 4 5 6; do
  curl -s -o /dev/null -w "report from 2001:db8:aa:$n::1 -> %{http_code}\n" -H "X-Forwarded-For: 2001:db8:aa:$n::1" -H 'Content-Type: text/plain' \
    --data-binary "{\"source\":\"$B/themes/default/assets/storefront.js?v=1\",\"line\":42}" "$B/api/v1/storefront/client_error"
done
