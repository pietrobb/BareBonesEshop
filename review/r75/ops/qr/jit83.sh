#!/bin/bash
# jit83.sh <tree>: PHP 8.3.6 (host) tracing JIT with opcache.jit_hot_return=1 + jit_hot_side_exit=1 (non-default): most
# version>=7 symbols carry wrong version information (same at dbf58e8: pre-existing). Defaults (8/8) and 2/2, 4/4 are fine.
Q=$(cd $(dirname $0) && pwd)
php -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M -d opcache.jit_hot_return=1 -d opcache.jit_hot_side_exit=1 \
  $Q/gen.php $1 777 1000 $Q/jit83.jsonl && python3 -I $Q/decode.py $Q/jit83.jsonl
