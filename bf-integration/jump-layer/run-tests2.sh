#!/bin/bash
# Jump-layer staging battery part 2. STAGING GUARD (R2-P1-08): writes the DB;
# refuses to run unless STAGING_OK=1 confirms the staging-only target
# (staging-mysql / suzuboard_staging), and re-checks database() before INSERT.
# MySQL password via MYSQL_PWD (never -p); all bodies go to a private mktemp
# dir (0700, umask 077) deleted on exit; fleet IPs and the test user's
# password/token are injected or generated per run, never committed.
set -u
: "${STAGING_OK:?refusing to run: set STAGING_OK=1 to confirm the staging-only target (container staging-mysql, database suzuboard_staging)}"
umask 077
TMPD=$(mktemp -d)
chmod 700 "$TMPD"
cleanup(){ rm -rf "$TMPD"; rm -f /tmp/j.yaml /tmp/d.yaml /tmp/jf /tmp/df /tmp/tb; }
trap cleanup EXIT
# F-O-01-26: no blanket chmod of the staging static roots (it silently widened
# any non-public file dropped into them). Verify the nginx worker can traverse
# and read what it serves; fail loudly listing offenders so permissions are
# fixed per file instead.
for d in /root/jump-layer-staging/neutral /root/jump-layer-staging/app-static; do
  bad=$(find "$d" \( -type d ! -perm -o=x \) -o \( -type f ! -perm -o=r \) -print 2>/dev/null)
  if [ -n "$bad" ]; then echo "run-tests2: not world-readable/traversable under $d:" >&2; echo "$bad" >&2; exit 1; fi
done
docker exec jump-layer-staging nginx -s reload 2>/dev/null || docker restart jump-layer-staging >/dev/null
sleep 2
PW=$(grep MYSQL_ROOT_PASSWORD /opt/suzuboard-staging/mysql.env | cut -d= -f2)
Q(){ docker exec -e MYSQL_PWD="$PW" staging-mysql mysql -uroot suzuboard_staging -N -e "$1" 2>/dev/null; }
T429=$(Q "select token from v2_user where id=429")
PKEY=$(cat /root/jump-layer-staging/panel-key.txt); PHOST=$(cat /root/jump-layer-staging/panel-host.txt)
J=http://127.0.0.1:28090; D=http://127.0.0.1:28080; HD="-H Host:dist.staging.test"
OUT=/root/jump-layer-staging/test-results2.txt; : > $OUT
say(){ echo "$@" | tee -a $OUT; }
code(){ curl -s -m 30 -o "$TMPD/tb" -w '%{http_code}' "$@"; }
say "root-after-permfix: $(code $HD $J/) size=$(stat -c%s "$TMPD/tb")"
say "app-domains-after-permfix: $(code $HD $J/app/domains.txt) body=$(cat "$TMPD/tb")"
say "panel-nokey-after-permfix: $(code -H "Host:$PHOST" $J/) size=$(stat -c%s "$TMPD/tb")"
say "cb-root-after-permfix: $(code -H 'Host:cb.staging.test' $J/)"
# body diff jump vs direct (host-string only?)
curl -s -m 30 -A 'ClashMeta/1.0' $HD $J/s/$T429 -o "$TMPD/j.yaml"
curl -s -m 30 -A 'ClashMeta/1.0' $D/s/$T429 -o "$TMPD/d.yaml"
say "sub429 body diff lines: $(diff "$TMPD/j.yaml" "$TMPD/d.yaml" | grep -c '^[<>]')"
diff "$TMPD/j.yaml" "$TMPD/d.yaml" | head -6 | tee -a $OUT
# proper landing-IP check: fleet landing/panel IPs are production
# infrastructure data and must never be committed to this repo (F-O-01-24).
# Inject them via FLEET_IPS (space-separated) or a non-repo local file:
#   FLEET_FILE (default /root/jump-layer-staging/fleet-ips.txt, one IP per line)
FLEET_FILE=${FLEET_FILE:-/root/jump-layer-staging/fleet-ips.txt}
if [ -n "${FLEET_IPS:-}" ]; then FLEET="$FLEET_IPS"; elif [ -f "$FLEET_FILE" ]; then FLEET=$(tr '\n' ' ' < "$FLEET_FILE"); else FLEET=""; fi
if [ -z "$FLEET" ]; then
  say "landing-fleet-IP scan: SKIPPED (no fleet list injected via FLEET_IPS or $FLEET_FILE)"
else
  hits=0; for ip in $FLEET; do grep -q "$ip" "$TMPD/j.yaml" && { say "LANDING HIT $ip"; hits=$((hits+1)); }; done
  say "landing-fleet-IP scan: checked=$(echo $FLEET | wc -w) hits=$hits"
fi
# real SPA asset path via dist
ASSET=$(curl -s -H "Host:$PHOST" -H "X-Panel-Key:$PKEY" $J/ | grep -o '/theme/suzu/assets/[^"]*\.js' | head -1)
say "real asset path: $ASSET"
say "asset via panel+key: $(code -H "Host:$PHOST" -H "X-Panel-Key:$PKEY" $J$ASSET) size=$(stat -c%s "$TMPD/tb")"
say "asset via dist: $(code $HD $J$ASSET) size=$(stat -c%s "$TMPD/tb")"
say "asset via panel no-key: $(code -H "Host:$PHOST" $J$ASSET)"
# format UA spot checks jump vs direct
for UA in 'Surge/4.0' 'Shadowrocket/2.2' 'Stash/2.0' 'Quantumult%20X/1.0' 'Loon/2.0'; do
  js=$(curl -s -m 30 -o "$TMPD/jf" -w '%{http_code}/%{size_download}' -A "$UA" $HD $J/s/$T429)
  ds=$(curl -s -m 30 -o "$TMPD/df" -w '%{http_code}/%{size_download}' -A "$UA" $D/s/$T429)
  say "UA $UA jump=$js direct=$ds"
done
# login full flow via panel host: create staging-only user.
# Password/token are random per run unless injected via env (F-O-01-25);
# no known credential values are committed to this repo.
TEST_EMAIL=${JUMP_TEST_EMAIL:-jump-test@staging.local}
TEST_PASS=${JUMP_TEST_PASSWORD:-$(tr -dc 'A-Za-z0-9' < /dev/urandom | head -c 24)}
TEST_TOKEN=${JUMP_TEST_TOKEN:-$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')}
DBNAME=$(Q "select database();")
[ "$DBNAME" = "suzuboard_staging" ] || { say "ABORT: target database is '$DBNAME', not suzuboard_staging"; exit 1; }
HASH=$(docker exec -e JTP="$TEST_PASS" staging-app php -r 'echo password_hash(getenv("JTP"), PASSWORD_BCRYPT);')
Q "delete from v2_user where email='$TEST_EMAIL'; insert into v2_user (email,password,plan_id,group_id,token,transfer_enable,expired_at,created_at,updated_at) values ('$TEST_EMAIL','$HASH',3,1,'$TEST_TOKEN',214748364800,1888384784,unix_timestamp(),unix_timestamp());"
LOGIN=$(curl -s -m 30 -H "Host:$PHOST" -H "X-Panel-Key:$PKEY" -X POST $J/api/v1/passport/auth/login -d "email=$TEST_EMAIL&password=$TEST_PASS")
say "login resp head: $(echo "$LOGIN" | head -c 120)"
AUTH=$(echo "$LOGIN" | python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["auth_data"])' 2>/dev/null)
say "login auth_data len: ${#AUTH}"
say "user-info with auth: $(code -H "Host:$PHOST" -H "X-Panel-Key:$PKEY" -H "Authorization:$AUTH" $J/api/v1/user/info) body-head=$(head -c 100 "$TMPD/tb")"
say "login via dist host: $(code $HD -X POST $J/api/v1/passport/auth/login -d "email=$TEST_EMAIL&password=$TEST_PASS")"
say "DONE2"
