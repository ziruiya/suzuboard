#!/bin/bash
# Jump-layer staging acceptance battery. Runs on UMIDORI. Secrets stay in shell vars only.
# F-O-01-22: fail fast. Any failed step (curl/docker/mysql/python) aborts the
# battery instead of letting empty results flow into the report as passes.
# STAGING GUARD (R2-P1-08): this script writes the DB; it refuses to run unless
# STAGING_OK=1 confirms the staging-only target (staging-mysql / suzuboard_staging).
# Subscription bodies are written only into a private mktemp dir (0700, umask 077)
# that is deleted on exit via trap; MySQL password goes via MYSQL_PWD, never -p.
set -eu
set -o pipefail
: "${STAGING_OK:?refusing to run: set STAGING_OK=1 to confirm the staging-only target (container staging-mysql, database suzuboard_staging)}"
umask 077
TMPD=$(mktemp -d)
chmod 700 "$TMPD"
cleanup(){ rm -rf "$TMPD"; rm -f /tmp/jsub429.yaml /tmp/jsub440.yaml /tmp/dsub429.yaml /tmp/dsub440.yaml /tmp/jsub429.hdr /tmp/jsub440.hdr /tmp/jsb.json /tmp/dsb.json /tmp/usb.yaml /tmp/tb; }
trap cleanup EXIT
PW=$(grep MYSQL_ROOT_PASSWORD /opt/suzuboard-staging/mysql.env | cut -d= -f2)
Q(){ docker exec -e MYSQL_PWD="$PW" staging-mysql mysql -uroot suzuboard_staging -N -e "$1" 2>/dev/null; }
# F-O-01-18 (R2-P2-040): verify the staging schema exists on the
# staging-mysql container before any write.
if [ "$(docker exec -e MYSQL_PWD="$PW" staging-mysql mysql -uroot -N -e "select schema_name from information_schema.schemata where schema_name='suzuboard_staging'" 2>/dev/null)" != "suzuboard_staging" ]; then
  echo "refusing to run: staging schema suzuboard_staging not found on staging-mysql" >&2
  exit 1
fi
# fixture: revive staging-clone user 440 (expired in snapshot) for group-visibility pull
Q "update v2_user set expired_at=1888384784 where id=440;"
T429=$(Q "select token from v2_user where id=429")
T440=$(Q "select token from v2_user where id=440")
STOKEN=$(Q "select value from v2_settings where name='server_token'")
SPATH=$(Q "select value from v2_settings where name='secure_path'")
PKEY=$(cat /root/jump-layer-staging/panel-key.txt)
PHOST=$(cat /root/jump-layer-staging/panel-host.txt)
J=http://127.0.0.1:28090
D=http://127.0.0.1:28080
HD="-H Host:dist.staging.test"
OUT=/root/jump-layer-staging/test-results.txt
: > $OUT
say(){ echo "$@" | tee -a $OUT; }
code(){ curl -s -m 30 -o "$TMPD/tb" -w '%{http_code}' "$@"; }
scan(){ # feature scan on "$TMPD/tb"
  local hits=0 w
  for w in 'xboard' 'Xboard' 'umi' 'swoole' 'Caddy' 'theme/suzu' 'SUZU Proxy' 'www.suzu.party'; do
    local n=$(grep -ci "$w" "$TMPD/tb" 2>/dev/null || true); hits=$((hits+n))
    [ "$n" != "0" ] && say "  SCAN-HIT $w=$n"
  done
  say "  feature-scan total hits=$hits size=$(stat -c%s "$TMPD/tb")"
}
say "== DIST host =="
say "root: $(code $HD $J/)"; scan
say "deeplink /login: $(code $HD $J/login)"; scan
say "deeplink /dashboard/x: $(code $HD $J/dashboard/x)"; scan
say "theme asset umi path: $(code $HD $J/theme/suzu/assets/umi.js)"; scan
say "guest-config: $(code $HD $J/api/v1/guest/comm/config) body=$(cat "$TMPD/tb")"
say "passport-login POST: $(code $HD -X POST $J/api/v1/passport/auth/login -d 'email=a@b.c&password=x') body=$(cat "$TMPD/tb")"
say "user-info: $(code $HD $J/api/v1/user/info)"
say "sub badtoken /s/: $(code $HD -A 'ClashMeta/1.0' $J/s/invalidtoken1234567890) body=$(cat "$TMPD/tb")"
say "sub notoken api: $(code $HD $J/api/v1/client/subscribe) body=$(cat "$TMPD/tb")"
say "app domains.txt: $(code $HD $J/app/domains.txt) body=$(cat "$TMPD/tb")"
say "app version.json: $(code $HD $J/app/version.json) body=$(cat "$TMPD/tb")"
# subscription pulls: jump vs direct
for U in 429 440; do
  T=$(eval echo \$T$U)
  curl -s -m 30 -A 'ClashMeta/1.0' $HD $J/s/$T -o "$TMPD/jsub$U.yaml" -D "$TMPD/jsub$U.hdr" -w '' ; jc=$?
  curl -s -m 30 -A 'ClashMeta/1.0' $D/s/$T -o "$TMPD/dsub$U.yaml" -w ''
  say "sub$U jump-http: $(head -1 "$TMPD/jsub$U.hdr") direct-size=$(stat -c%s "$TMPD/dsub$U.yaml") jump-size=$(stat -c%s "$TMPD/jsub$U.yaml")"
  python3 - "$U" "$TMPD" <<'PY' | tee -a $OUT
import yaml,sys
u=sys.argv[1]
for tag in ('j','d'):
    d=yaml.safe_load(open(f'{sys.argv[2]}/{tag}sub{u}.yaml'))
    ps=d.get('proxies',[])
    from collections import Counter
    print(f"sub{u} {tag}: proxies={len(ps)} {dict(Counter(p['type'] for p in ps))}")
PY
  say "sub$U profile-title: $(grep -i '^profile-title' "$TMPD/jsub$U.hdr" || echo MISSING) via: $(grep -ci '^Via' "$TMPD/jsub$U.hdr") server-hdr: $(grep -i '^Server' "$TMPD/jsub$U.hdr")"
done
# landing IP scan on 429 body
# F-O-01-20: the old scan extracted IPs from the body and grepped the SAME
# body for them, so it always reported 100% hits and proved nothing. The
# real check compares the body against the fleet landing/panel IP list,
# which is operational data kept outside the repo in $FLEET_IPS_FILE.
FLEET_IPS_FILE="${FLEET_IPS_FILE:-/root/jump-layer-staging/fleet-ips.txt}"
if [ ! -s "$FLEET_IPS_FILE" ]; then
  say "landing-IP scan: SKIPPED (fleet IP list $FLEET_IPS_FILE missing) - this check did NOT run"
else
  lh=0; checked=0
  for ip in $(grep -oE "[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+" "$FLEET_IPS_FILE" | sort -u); do
    checked=$((checked+1))
    grep -qF "$ip" "$TMPD/jsub429.yaml" && { say "  LANDING-IP HIT $ip"; lh=$((lh+1)); }
  done
  say "landing-IP scan: checked=$checked hits=$lh"
fi
# sing-box UA segments jump vs direct
for UA in 'sing-box/1.14.10' 'sing-box/1.11.15'; do
  curl -s -m 30 -A "$UA" $HD $J/s/$T429 -o "$TMPD/jsb.json"; curl -s -m 30 -A "$UA" $D/s/$T429 -o "$TMPD/dsb.json"
  say "singbox UA=$UA jump-size=$(stat -c%s "$TMPD/jsb.json") direct-size=$(stat -c%s "$TMPD/dsb.json") outbounds-jump=$(grep -o '\"type\":' "$TMPD/jsb.json" | wc -l) outbounds-direct=$(grep -o '\"type\":' "$TMPD/dsb.json" | wc -l)"
done
# UniProxy agent face
say "uniproxy via jump: $(code $HD "$J/api/v1/server/UniProxy/config?node_id=1&node_type=vless&token=$STOKEN") direct: $(code "$D/api/v1/server/UniProxy/config?node_id=1&node_type=vless&token=$STOKEN")"
say "uniproxy badtoken via jump: $(code $HD "$J/api/v1/server/UniProxy/config?node_id=1&node_type=vless&token=wrong")"
say "== PANEL host ($PHOST) =="
say "panel no-key root: $(code -H "Host:$PHOST" $J/) location=$(curl -s -m 10 -o /dev/null -D - -H "Host:$PHOST" $J/ | grep -ci '^Location') "; scan
say "panel wrong-key root: $(code -H "Host:$PHOST" -H 'X-Panel-Key: wrong' $J/)"
say "panel with-key root: $(code -H "Host:$PHOST" -H "X-Panel-Key:$PKEY" $J/) size=$(stat -c%s "$TMPD/tb") has-theme=$(grep -c 'theme/suzu' "$TMPD/tb")"
say "panel with-key guest-config: $(code -H "Host:$PHOST" -H "X-Panel-Key:$PKEY" $J/api/v1/guest/comm/config) body-head=$(head -c 80 "$TMPD/tb")"
say "panel no-key guest-config: $(code -H "Host:$PHOST" $J/api/v1/guest/comm/config)"
say "panel with-key admin path: $(code -H \"Host:$PHOST\" -H \"X-Panel-Key:$PKEY\" $J/$SPATH) size=$(stat -c%s \"$TMPD/tb\")"
say "== CB host =="
say "cb root: $(code -H 'Host:cb.staging.test' $J/)"; scan
say "cb guest-config: $(code -H 'Host:cb.staging.test' $J/api/v1/guest/comm/config)"
CBJ=$(code -H 'Host:cb.staging.test' -X POST $J/api/v1/guest/payment/notify/epay/testuuid123 -d 'x=1'); CBJB=$(cat "$TMPD/tb")
CBD=$(code -X POST $D/api/v1/guest/payment/notify/epay/testuuid123 -d 'x=1'); CBDB=$(cat "$TMPD/tb")
say "cb notify jump: $CBJ body=$CBJB | direct: $CBD body=$CBDB"
say "== UNKNOWN host =="
say "unknown root: $(code -H 'Host:random-unknown.example' $J/)"
say "unknown sub429: $(curl -s -m 30 -o "$TMPD/usb.yaml" -w '%{http_code}' -A 'ClashMeta/1.0' -H 'Host:random-unknown.example' $J/s/$T429) size=$(stat -c%s "$TMPD/usb.yaml")"
say "DONE"
