W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r75/sec; P=${P:-18500}; B=http://127.0.0.1:$P/admin.php
csrf() { curl -s -c $1 -b $1 "$B?p=${2:-backups}" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//'; }
flash() { curl -s -b $1 "$B?p=${2:-backups}" | grep -o 'flash flash-[a-z]*"[^>]*>[^<]*' | head -3; }
rows() { curl -s -b $1 "$B?p=backups" | tr -d '\n' | grep -o 'data-backup="[^"]*">.\{0,400\}</tr>' | sed 's/data-backup="\([^"]*\)".*<\/label><\/td><td>\([^<]*\)<.*/\1|\2/'; }
login() { # jar user pass [code]
  rm -f $1; T=$(csrf $1 dashboard)
  curl -s -c $1 -b $1 -o /dev/null -w "sign-in $2 %{http_code} %{redirect_url}\n" --data-urlencode "csrf_token=$T" --data-urlencode admin_login=1 --data-urlencode "admin_username=$2" --data-urlencode "admin_password=$3" --data-urlencode "admin_mfa=${4:-}" $B; }
