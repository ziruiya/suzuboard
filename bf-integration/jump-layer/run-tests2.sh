#!/bin/bash
set -u
chmod 755 /root/jump-layer-staging/neutral /root/jump-layer-staging/app-static
chmod 644 /root/jump-layer-staging/neutral/* /root/jump-layer-staging/app-static/*
docker exec jump-layer-staging nginx -s reload 2>/dev/null || docker restart jump-layer-staging >/dev/null
sleep 2
PW=$(grep MYSQL_ROOT_PASSWORD /opt/suzuboard-staging/mysql.env | cut -d= -f2)
Q(){ docker exec staging-mysql mysql -uroot -p$PW suzuboard_staging -N -e "$1" 2>/dev/null; }
T429=$(Q "select token from v2_user where id=429")
PKEY=$(cat /root/jump-layer-staging/panel-key.txt); PHOST=$(cat /root/jump-layer-staging/panel-host.txt)
J=http://127.0.0.1:28090; D=http://127.0.0.1:28080; HD="-H Host:dist.staging.test"
OUT=/root/jump-layer-staging/test-results2.txt; : > $OUT
say(){ echo "$@" | tee -a $OUT; }
code(){ curl -s -m 30 -o /tmp/tb -w '%{http_code}' "$@"; }
say "root-after-permfix: $(code $HD $J/) size=$(stat -c%s /tmp/tb)"
say "app-domains-after-permfix: $(code $HD $J/app/domains.txt) body=$(cat /tmp/tb)"
say "panel-nokey-after-permfix: $(code -H "Host:$PHOST" $J/) size=$(stat -c%s /tmp/tb)"
say "cb-root-after-permfix: $(code -H 'Host:cb.staging.test' $J/)"
# body diff jump vs direct (host-string only?)
curl -s -m 30 -A 'ClashMeta/1.0' $HD $J/s/$T429 -o /tmp/j.yaml
curl -s -m 30 -A 'ClashMeta/1.0' $D/s/$T429 -o /tmp/d.yaml
say "sub429 body diff lines: $(diff /tmp/j.yaml /tmp/d.yaml | grep -c '^[<>]')"
diff /tmp/j.yaml /tmp/d.yaml | head -6 | tee -a $OUT
# proper landing-IP check: fleet landing/panel IPs from servers registry
FLEET="23.175.24.28 86.53.185.217 154.16.183.249 45.149.92.195 81.31.232.204 216.167.55.31 23.94.192.237 85.237.207.145 154.36.174.51 23.175.24.117 107.148.100.25"
hits=0; for ip in $FLEET; do grep -q "$ip" /tmp/j.yaml && { say "LANDING HIT $ip"; hits=$((hits+1)); }; done
say "landing-fleet-IP scan: checked=11 hits=$hits"
# real SPA asset path via dist
ASSET=$(curl -s -H "Host:$PHOST" -H "X-Panel-Key:$PKEY" $J/ | grep -o '/theme/suzu/assets/[^"]*\.js' | head -1)
say "real asset path: $ASSET"
say "asset via panel+key: $(code -H "Host:$PHOST" -H "X-Panel-Key:$PKEY" $J$ASSET) size=$(stat -c%s /tmp/tb)"
say "asset via dist: $(code $HD $J$ASSET) size=$(stat -c%s /tmp/tb)"
say "asset via panel no-key: $(code -H "Host:$PHOST" $J$ASSET)"
# format UA spot checks jump vs direct
for UA in 'Surge/4.0' 'Shadowrocket/2.2' 'Stash/2.0' 'Quantumult%20X/1.0' 'Loon/2.0'; do
  js=$(curl -s -m 30 -o /tmp/jf -w '%{http_code}/%{size_download}' -A "$UA" $HD $J/s/$T429)
  ds=$(curl -s -m 30 -o /tmp/df -w '%{http_code}/%{size_download}' -A "$UA" $D/s/$T429)
  say "UA $UA jump=$js direct=$ds"
done
# login full flow via panel host: create staging-only user
HASH=$(docker exec staging-app php -r "echo password_hash('JumpTest-2026!', PASSWORD_BCRYPT);")
Q "delete from v2_user where email='jump-test@staging.local'; insert into v2_user (email,password,plan_id,group_id,token,transfer_enable,expired_at,created_at,updated_at) values ('jump-test@staging.local','$HASH',3,1,'jumptesttoken2026abcdef123456',214748364800,1888384784,unix_timestamp(),unix_timestamp());"
LOGIN=$(curl -s -m 30 -H "Host:$PHOST" -H "X-Panel-Key:$PKEY" -X POST $J/api/v1/passport/auth/login -d 'email=jump-test@staging.local&password=JumpTest-2026!')
say "login resp head: $(echo "$LOGIN" | head -c 120)"
AUTH=$(echo "$LOGIN" | python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["auth_data"])' 2>/dev/null)
say "login auth_data len: ${#AUTH}"
say "user-info with auth: $(code -H "Host:$PHOST" -H "X-Panel-Key:$PKEY" -H "Authorization:$AUTH" $J/api/v1/user/info) body-head=$(head -c 100 /tmp/tb)"
say "login via dist host: $(code $HD -X POST $J/api/v1/passport/auth/login -d 'email=jump-test@staging.local&password=JumpTest-2026!')"
say "DONE2"
