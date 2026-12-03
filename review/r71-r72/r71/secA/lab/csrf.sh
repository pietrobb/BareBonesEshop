#!/bin/bash
# csrf.sh JAR [page]
curl -s -c $1 -b $1 "http://127.0.0.1:18672/admin.php?p=${2:-backups}" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//'
