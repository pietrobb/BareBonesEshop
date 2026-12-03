#!/bin/sh
# R72 #3 verification (API): a key of store "cz" (catalog_scope "default") PATCHes a default-catalog product and adjusts stock.
TOK=$1; P=18500
curl -s -o /dev/stderr -w "GET  %{http_code}\n" -H "Authorization: Bearer $TOK" "http://127.0.0.1:$P/api/v1/products/31" 2>/dev/null
curl -s -w " PATCH %{http_code}\n" -X PATCH -H "Authorization: Bearer $TOK" -H 'Content-Type: application/json' -H 'Idempotency-Key: r73-1' -d '{"price":1}' "http://127.0.0.1:$P/api/v1/products/31"
curl -s -w " INV %{http_code}\n" -X POST -H "Authorization: Bearer $TOK" -H 'Content-Type: application/json' -H 'Idempotency-Key: r73-2' -d '{"sku":"E2E-OSS-MUG","delta":-5}' "http://127.0.0.1:$P/api/v1/inventory/adjustments"
