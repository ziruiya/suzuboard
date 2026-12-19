#!/bin/bash
# Jump-layer staging acceptance battery. Runs on UMIDORI. Secrets stay in shell vars only.
set -u
PW=$(grep MYSQL_ROOT_PASSWORD /opt/suzuboard-staging/mysql.env | cut -d= -f2)
Q(){ docker exec staging-mysql mysql -uroot -p$PW suzuboard_staging -N -e "$1" 2>/dev/null; }
# fixture: revive staging-clone user 440 (expired in snapshot) for group-visibility pull
Q "update v2_user set expired_at=1888384784 where id=440;"
T429=$(Q "select token from v2_user where id=429")
T440=$(Q "select token from v2_user where id=440")
STOKEN=$(Q "select value from v2_settings where name='server_token'")
PKEY=$(cat /root/jump-layer-staging/panel-key.txt)
PHOST=$(cat /root/jump-layer-staging/panel-host.txt)
J=http://127.0.0.1:28090
D=http://127.0.0.1:28080
HD="-H Host:dist.staging.test"
OUT=/root/jump-layer-staging/test-results.txt
: > $OUT
say(){ echo "$@" | tee -a $OUT; }
code(){ curl -s -m 30 -o /tmp/tb -w '%{http_code}' "$@"; }
scan(){ # feature scan on /tmp/tb
  local hits=0 w
  for w in 'xboard' 'Xboard' 'umi' 'swoole' 'Caddy' 'theme/suzu' 'SUZU Proxy' 'www.suzu.party'; do
    local n=$(grep -ci "$w" /tmp/tb 2>/dev/null || true); hits=$((hits+n))
    [ "$n" != "0" ] && say "  SCAN-HIT $w=$n"
  done
  say "  feature-scan total hits=$hits size=$(stat -c%s /tmp/tb)"
}
say "== DIST host =="
say "root: $(code $HD $J/)"; scan
say "deeplink /login: $(code $HD $J/login)"; scan
say "deeplink /dashboard/x: $(code $HD $J/dashboard/x)"; scan
say "theme asset umi path: $(code $HD $J/theme/suzu/assets/umi.js)"; scan
say "guest-config: $(code $HD $J/api/v1/guest/comm/config) body=$(cat /tmp/tb)"
say "passport-login POST: $(code $HD -X POST $J/api/v1/passport/auth/login -d 'email=a@b.c&password=x') body=$(cat /tmp/tb)"
say "user-info: $(code $HD $J/api/v1/user/info)"
say "sub badtoken /s/: $(code $HD -A 'ClashMeta/1.0' $J/s/invalidtoken1234567890) body=$(cat /tmp/tb)"
say "sub notoken api: $(code $HD $J/api/v1/client/subscribe) body=$(cat /tmp/tb)"
say "app domains.txt: $(code $HD $J/app/domains.txt) body=$(cat /tmp/tb)"
say "app version.json: $(code $HD $J/app/version.json) body=$(cat /tmp/tb)"
# subscription pulls: jump vs direct
for U in 429 440; do
  T=$(eval echo \$T$U)
  curl -s -m 30 -A 'ClashMeta/1.0' $HD $J/s/$T -o /tmp/jsub$U.yaml -D /tmp/jsub$U.hdr -w '' ; jc=$?
  curl -s -m 30 -A 'ClashMeta/1.0' $D/s/$T -o /tmp/dsub$U.yaml -w ''
  say "sub$U jump-http: $(head -1 /tmp/jsub$U.hdr) direct-size=$(stat -c%s /tmp/dsub$U.yaml) jump-size=$(stat -c%s /tmp/jsub$U.yaml)"
  python3 - "$U" <<'PY' | tee -a $OUT
import yaml,sys
u=sys.argv[1]
for tag in ('j','d'):
    d=yaml.safe_load(open(f'/tmp/{tag}sub{u}.yaml'))
    ps=d.get('proxies',[])
    from collections import Counter
    print(f"sub{u} {tag}: proxies={len(ps)} {dict(Counter(p['type'] for p in ps))}")
PY
  say "sub$U profile-title: $(grep -i '^profile-title' /tmp/jsub$U.hdr || echo MISSING) via: $(grep -ci '^Via' /tmp/jsub$U.hdr) server-hdr: $(grep -i '^Server' /tmp/jsub$U.hdr)"
done
# landing IP scan on 429 body
IPS=$(grep -oE "[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+" /tmp/jsub429.yaml | sort -u); say "ipv4-literals-in-429-body: $(echo $IPS | tr "\n" " ")"
lh=0; for ip in $IPS; do grep -q "$ip" /tmp/jsub429.yaml && { say "  LANDING-IP HIT $ip"; lh=$((lh+1)); }; done
say "landing-IP scan: checked=$(echo "$IPS"|grep -c .) hits=$lh"
# sing-box UA segments jump vs direct
for UA in 'sing-box/1.14.10' 'sing-box/1.11.15'; do
  curl -s -m 30 -A "$UA" $HD $J/s/$T429 -o /tmp/jsb.json; curl -s -m 30 -A "$UA" $D/s/$T429 -o /tmp/dsb.json
  say "singbox UA=$UA jump-size=$(stat -c%s /tmp/jsb.json) direct-size=$(stat -c%s /tmp/dsb.json) outbounds-jump=$(grep -o '\"type\":' /tmp/jsb.json | wc -l) outbounds-direct=$(grep -o '\"type\":' /tmp/dsb.json | wc -l)"
done
# UniProxy agent face
say "uniproxy via jump: $(code $HD "$J/api/v1/server/UniProxy/config?node_id=1&node_type=vless&token=$STOKEN") direct: $(code "$D/api/v1/server/UniProxy/config?node_id=1&node_type=vless&token=$STOKEN")"
say "uniproxy badtoken via jump: $(code $HD "$J/api/v1/server/UniProxy/config?node_id=1&node_type=vless&token=wrong")"
say "== PANEL host ($PHOST) =="
say "panel no-key root: $(code -H "Host:$PHOST" $J/) location=$(curl -s -m 10 -o /dev/null -D - -H "Host:$PHOST" $J/ | grep -ci '^Location') "; scan
say "panel wrong-key root: $(code -H "Host:$PHOST" -H 'X-Panel-Key: wrong' $J/)"
say "panel with-key root: $(code -H "Host:$PHOST" -H "X-Panel-Key:$PKEY" $J/) size=$(stat -c%s /tmp/tb) has-theme=$(grep -c 'theme/suzu' /tmp/tb)"
say "panel with-key guest-config: $(code -H "Host:$PHOST" -H "X-Panel-Key:$PKEY" $J/api/v1/guest/comm/config) body-head=$(head -c 80 /tmp/tb)"
say "panel no-key guest-config: $(code -H "Host:$PHOST" $J/api/v1/guest/comm/config)"
say "panel with-key admin path: $(code -H "Host:$PHOST" -H "X-Panel-Key:$PKEY" $J/9a2d600a) size=$(stat -c%s /tmp/tb)"
say "== CB host =="
say "cb root: $(code -H 'Host:cb.staging.test' $J/)"; scan
say "cb guest-config: $(code -H 'Host:cb.staging.test' $J/api/v1/guest/comm/config)"
CBJ=$(code -H 'Host:cb.staging.test' -X POST $J/api/v1/guest/payment/notify/epay/testuuid123 -d 'x=1'); CBJB=$(cat /tmp/tb)
CBD=$(code -X POST $D/api/v1/guest/payment/notify/epay/testuuid123 -d 'x=1'); CBDB=$(cat /tmp/tb)
say "cb notify jump: $CBJ body=$CBJB | direct: $CBD body=$CBDB"
say "== UNKNOWN host =="
say "unknown root: $(code -H 'Host:random-unknown.example' $J/)"
say "unknown sub429: $(curl -s -m 30 -o /tmp/usb.yaml -w '%{http_code}' -A 'ClashMeta/1.0' -H 'Host:random-unknown.example' $J/s/$T429) size=$(stat -c%s /tmp/usb.yaml)"
say "DONE"
