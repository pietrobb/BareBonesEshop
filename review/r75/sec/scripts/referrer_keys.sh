#!/bin/bash
# R73 #11 re-check: Referrer-Policy for every bearer query key (old list + confirm) and controls.
P=${P:-18500}; H=http://127.0.0.1:$P
for u in "/?page=stock-notify&confirm=abc123" "/account.php?p=reset&token=abc" "/account.php?p=verify&token=abc" "/?cart_recover=abc" "/?cart_unsubscribe=abc" \
         "/?page=refund-account&t=abc" "/?page=order-confirmation&order=X&confirmation_token=abc" "/?page=pay&token=abc" "/?page=claim&token=abc" "/download.php?token=abc" \
         "/?page=stock-notify" "/?q=mug" "/admin.php?p=orders&token=x"; do
  printf '%-62s %s\n' "$u" "$(curl -s -o /dev/null -D - "$H$u" | grep -i '^referrer-policy' | tr -d '\r')"
done
