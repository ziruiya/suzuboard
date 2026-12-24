#!/bin/sh
set -e
started=$(php -r 'echo hrtime(true);')

# Resolve the binding scheme based on whether the embedded Caddy is enabled.
#
# When ENABLE_CADDY=true (default), Caddy owns the public port (7001) and
# dispatches traffic internally; Octane and ws-server bind to localhost only
# so they cannot be reached from outside the container.
#
# When ENABLE_CADDY=false (e.g. an external reverse proxy or split mode),
# Octane takes the public port directly to keep behaviour identical to the
# pre-Caddy releases.
# F-O-01-01: fail closed. Only an exact "false" (any case) disables the
# embedded Caddy; every other value - unset, misspelled, "True", "1" -
# keeps the localhost-only binding instead of silently exposing Octane/WS.
case "$(printf '%s' "${ENABLE_CADDY:-true}" | tr '[:upper:]' '[:lower:]')" in
    true)  ENABLE_CADDY=true ;;
    false) ENABLE_CADDY=false ;;
    *)
        echo "[entrypoint] Unrecognised ENABLE_CADDY value; treating as true (fail-closed, localhost binding)." >&2
        ENABLE_CADDY=true
        ;;
esac
export ENABLE_CADDY
if [ "${ENABLE_CADDY}" = "true" ]; then
    : "${OCTANE_HOST:=127.0.0.1}"
    : "${OCTANE_PORT:=7002}"
    : "${WS_HOST:=127.0.0.1}"
    : "${WS_PORT:=8076}"
    : "${CADDY_LISTEN_PORT:=7001}"
else
    : "${OCTANE_HOST:=0.0.0.0}"
    : "${OCTANE_PORT:=7001}"
    : "${WS_HOST:=0.0.0.0}"
    : "${WS_PORT:=8076}"
fi
export OCTANE_HOST OCTANE_PORT WS_HOST WS_PORT CADDY_LISTEN_PORT
export OCTANE_INTERNAL_PORT="${OCTANE_PORT}"

# ---------------------------------------------------------------------------
# Auto-tune worker counts based on the host (CPU + memory).
#
# Heuristic: each PHP worker (Octane/Horizon) costs ~80 MiB. After reserving
# ~300 MiB for the always-on processes (caddy/redis/ws-server/masters), divide
# the remaining budget across roles.  Any user-set ENV wins.
# ---------------------------------------------------------------------------
detect_cpus() {
    if [ -r /sys/fs/cgroup/cpu.max ]; then
        # cgroup v2: "<quota> <period>" or "max <period>"
        read -r q p < /sys/fs/cgroup/cpu.max 2>/dev/null
        if [ "$q" != "max" ] && [ -n "$q" ] && [ -n "$p" ] && [ "$p" -gt 0 ]; then
            echo $(( (q + p - 1) / p ))
            return
        fi
    fi
    nproc 2>/dev/null || echo 1
}

detect_mem_mib() {
    if [ -r /sys/fs/cgroup/memory.max ]; then
        m=$(cat /sys/fs/cgroup/memory.max 2>/dev/null)
        if [ "$m" != "max" ] && [ -n "$m" ]; then
            echo $(( m / 1024 / 1024 ))
            return
        fi
    fi
    # No cgroup limit: avoid over-provisioning on big hosts. Cap the assumed
    # budget to MEM_FALLBACK_MIB (default 1024) unless the user opts out by
    # setting it explicitly. Use whichever is smaller of MemAvailable and cap.
    avail=$(awk '/MemAvailable/ {print int($2/1024)}' /proc/meminfo 2>/dev/null || echo 1024)
    cap=${MEM_FALLBACK_MIB:-1024}
    [ "$avail" -lt "$cap" ] && echo "$avail" || echo "$cap"
}

CPUS=$(detect_cpus)
MEM_MIB=$(detect_mem_mib)

# Resource profile presets. RESOURCE_PROFILE selects ratios for the budget split:
#   minimal     - smallest possible footprint (~250-350 MiB), single octane worker,
#                 horizon capped to 1/1/1. Suitable for VPS with <=512 MiB RAM.
#   balanced    - default; ~80 MiB per worker, octane gets 25% of slots.
#   performance - larger reserves for opcache/caches, more aggressive horizon caps.
#   auto        - same as balanced.
: "${RESOURCE_PROFILE:=auto}"
case "$RESOURCE_PROFILE" in
    minimal)     RESERVED_MIB=200; SLOT_MIB=100; OCT_NUM=1; OCT_DEN=1; OCT_FORCE=1; auto_horizon_mem=128; auto_octane_gc=64 ;;
    performance) RESERVED_MIB=400; SLOT_MIB=70;  OCT_NUM=1; OCT_DEN=3; OCT_FORCE=0; auto_horizon_mem=384; auto_octane_gc=256 ;;
    balanced|auto) RESERVED_MIB=300; SLOT_MIB=80;  OCT_NUM=1; OCT_DEN=4; OCT_FORCE=0; auto_horizon_mem=256; auto_octane_gc=128 ;;
    *) echo "[entrypoint] Unknown RESOURCE_PROFILE: '${RESOURCE_PROFILE}' (expected: minimal|balanced|performance|auto)" >&2; exit 1 ;;
esac

BUDGET=$(( MEM_MIB - RESERVED_MIB ))
[ "$BUDGET" -lt "$SLOT_MIB" ] && BUDGET=$SLOT_MIB
SLOTS=$(( BUDGET / SLOT_MIB ))

clamp() { v=$1; lo=$2; hi=$3; [ "$v" -lt "$lo" ] && v=$lo; [ "$v" -gt "$hi" ] && v=$hi; echo "$v"; }

if [ "$OCT_FORCE" = "1" ]; then
    auto_octane=1
    auto_dp=1; auto_biz=1; auto_notif=1
else
    auto_octane=$(clamp $(( (SLOTS * OCT_NUM) / OCT_DEN )) 1 "$CPUS")
    remaining=$(( SLOTS - auto_octane - 2 ))
    [ "$remaining" -lt 3 ] && remaining=3
    auto_dp=$(clamp $(( remaining / 2 )) 1 $(( CPUS * 2 )))
    auto_biz=$(clamp $(( remaining / 4 )) 1 "$CPUS")
    auto_notif=$(clamp $(( remaining / 4 )) 1 "$CPUS")
fi

# User-set ENV always wins.
: "${OCTANE_WORKERS:=$auto_octane}"
: "${OCTANE_TASK_WORKERS:=1}"
: "${OCTANE_MAX_REQUESTS:=500}"
: "${OCTANE_GARBAGE_MB:=$auto_octane_gc}"
: "${OCTANE_MAX_EXECUTION_TIME:=60}"
: "${HORIZON_DATA_PIPELINE_MAX:=$auto_dp}"
: "${HORIZON_BUSINESS_MAX:=$auto_biz}"
: "${HORIZON_NOTIFICATION_MAX:=$auto_notif}"
: "${HORIZON_WORKER_MEMORY_MB:=$auto_horizon_mem}"
: "${HORIZON_WORKER_MAX_TIME:=0}"
: "${HORIZON_WORKER_MAX_JOBS:=0}"

export OCTANE_WORKERS OCTANE_TASK_WORKERS OCTANE_MAX_REQUESTS \
       OCTANE_GARBAGE_MB OCTANE_MAX_EXECUTION_TIME \
       HORIZON_DATA_PIPELINE_MAX HORIZON_BUSINESS_MAX HORIZON_NOTIFICATION_MAX \
       HORIZON_WORKER_MEMORY_MB HORIZON_WORKER_MAX_TIME HORIZON_WORKER_MAX_JOBS \
       RESOURCE_PROFILE

echo "[entrypoint] Auto-tune (profile=${RESOURCE_PROFILE}): cpus=${CPUS} mem=${MEM_MIB}MiB slots=${SLOTS} -> octane=${OCTANE_WORKERS} horizon(dp/biz/notif)=${HORIZON_DATA_PIPELINE_MAX}/${HORIZON_BUSINESS_MAX}/${HORIZON_NOTIFICATION_MAX} horizon_worker_mem=${HORIZON_WORKER_MEMORY_MB}MB"
echo "[entrypoint] Horizon supervisors use balance=auto with minProcesses=1, so they scale up to the cap on demand and back down when idle."

redis_pid=
data=/www/.docker/.data
[ ! -L "$data" ] && [ -d "$data" ] || exit 1
# SQLite needs sibling journals. Sticky bit protects the root-owned gate.
chown root:www "$data"
chmod 1770 "$data"
for file in "$data"/database.sqlite "$data"/database.sqlite-*; do
    [ -f "$file" ] || continue
    [ ! -L "$file" ] && [ "$(stat -c %h "$file")" = 1 ] || exit 1
    chown www:www "$file"
    chmod 600 "$file"
done

if [ "$ENABLE_REDIS" = true ]; then
    chown redis:redis /data
    if { [ -f /data/dump.rdb ] || [ -d /data/appendonlydir ]; } &&
        [ ! -s /data/appendonlydir/appendonly.aof.manifest ]; then
        echo "[entrypoint] Refusing RDB-only volume; migrate to verified AOF offline first." >&2
        exit 1
    fi
fi

# Bind mounts can replace the image permissions. Refuse writable code.
su -s /bin/sh www -c '
    for path in /www /www/.env /www/artisan /www/bootstrap/cache /www/plugins; do
        if [ -w "$path" ]; then echo "Unsafe writable path: $path" >&2; exit 1; fi
    done
'

install=false
for arg do
    if [ "$arg" = xboard:install ]; then install=true; fi
done
if [ ! -s /www/.env ] || ! grep -qE '^INSTALLED=(1|true)$' /www/.env || [ "$install" = true ]; then
    echo "[entrypoint] Skipping panel update (not yet installed or running panel install)."
else
    # Read effective Laravel configuration, including cached config and REDIS_URL.
    config='
        require "/www/vendor/autoload.php";
        $app = require "/www/bootstrap/app.php";
        (new Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables)->bootstrap($app);
        (new Illuminate\Foundation\Bootstrap\LoadConfiguration)->bootstrap($app);
        if (config("cache.default") === "array" || config("queue.default") === "sync") {
            fwrite(STDERR, "Refusing temporary upgrade drivers\n");
            exit(1);
        }
        $options = config("database.redis");
    '
    host=$(php -r "$config"'echo $options["default"]["url"] ?: $options["default"]["host"];')
    if [ "$host" = /data/redis.sock ] && [ "$ENABLE_REDIS" = true ]; then
        # Supervisor starts only after the upgrade. Hand the same volume back
        # after a clean shutdown, using its exact Redis command both times.
        redis_cmd=$(awk '/^command=redis-server / { sub(/^command=/, ""); active=1 }
            active && /^autostart=/ { exit }
            active { printf "%s ", $0 }' /etc/supervisor/conf.d/supervisord.conf)
        [ -n "$redis_cmd" ] || exit 1
        # F-O-01-02: the extracted string is later handed to "/bin/sh -c
        # exec ...", so it must be a plain redis-server invocation: exact
        # program name and no shell metacharacters at all. Anything else
        # (tampered or reformatted supervisord.conf) aborts the upgrade.
        case "$redis_cmd" in
            "redis-server "*) ;;
            *) echo "[entrypoint] Unexpected redis command in supervisord.conf; aborting." >&2; exit 1 ;;
        esac
        case "$redis_cmd" in
            *';'*|*'|'*|*'&'*|*'$'*|*'`'*|*'"'*|*"'"*|*'<'*|*'>'*|*'('*|*')'*|*'\'*|*'{'*|*'}'*|*'~'*|*'#'*)
                echo "[entrypoint] Redis command contains shell metacharacters; aborting." >&2
                exit 1
                ;;
        esac
        php -r '
            $user = posix_getpwnam("redis");
            if (!$user || !posix_initgroups("redis", $user["gid"]) ||
                !posix_setgid($user["gid"]) || !posix_setuid($user["uid"])) exit(1);
            pcntl_exec("/bin/sh", ["-c", "exec " . $argv[1]]);
            exit(1);
        ' "$redis_cmd" &
        redis_pid=$!
        stop_redis() {
            kill -TERM "$redis_pid" 2>/dev/null || return 1
            wait "$redis_pid"
        }
        trap 'stop_redis || true' EXIT
    fi

    probe="$config"'
        $redis = new Illuminate\Redis\RedisManager($app, $options["client"], $options);
        foreach (["default", "cache"] as $name) {
            $pong = $redis->connection($name)->ping();
            if ($pong !== true && !in_array((string) $pong, ["PONG", "+PONG"], true)) exit(1);
        }
    '
    tries=0
    until timeout 3 php -r "$probe" 2>/dev/null; do
        tries=$((tries + 1))
        if [ "$tries" -ge 10 ]; then
            echo "[entrypoint] Redis unavailable after 10 probes; aborting." >&2
            exit 1
        fi
        sleep 1
    done

    # All split roles mount this directory. Never unlink the lock inode.
    STARTED="$started" php <<'PHP'
<?php
$dir = '/www/.docker/.data/.startup';
if (!@mkdir($dir, 0700) && (!is_dir($dir) || is_link($dir) || fileowner($dir) !== 0 || (fileperms($dir) & 0077))) {
    throw new RuntimeException('Unsafe startup directory');
}
$lock = fopen("$dir/lock", 'c');
$deadline = hrtime(true) + 300_000_000_000;
$waited = false;
while (!flock($lock, LOCK_EX | LOCK_NB, $busy)) {
    if (!$busy || hrtime(true) >= $deadline) {
        throw new RuntimeException('Upgrade lock unavailable');
    }
    $waited = true;
    usleep(200000);
}
$proof = "$dir/result";
$boot = trim(file_get_contents('/proc/sys/kernel/random/boot_id') ?: throw new RuntimeException('Missing boot ID'));
$hash = hash_init('sha256');
foreach (['.env', 'composer.lock', '.docker/entrypoint.sh'] as $file) {
    if (!hash_update_file($hash, "/www/$file")) throw new RuntimeException('Missing upgrade input');
}
foreach (['app', 'config', 'database/migrations'] as $tree) {
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("/www/$tree")) as $file) {
        if ($file->isFile()) $files[] = $file->getPathname();
    }
    sort($files);
    foreach ($files as $path) {
        hash_update($hash, $path . hash_file('sha256', $path));
    }
}
$release = hash_final($hash);
$last = is_file($proof) ? json_decode(file_get_contents($proof), true, 512, JSON_THROW_ON_ERROR) : null;
if ($last && !$last['ok'] && $last['end'] === PHP_INT_MAX) {
    throw new RuntimeException('Interrupted upgrade; reconcile before clearing startup result');
}
if ($waited || ($last && $last['boot'] === $boot && $last['end'] >= (int) getenv('STARTED'))) {
    if (!$last || $last['boot'] !== $boot || $last['release'] !== $release || !$last['ok'] || $last['end'] < (int) getenv('STARTED')) {
        throw new RuntimeException('No matching successful upgrade');
    }
    echo "[entrypoint] Verified successful upgrade by peer.\n";
    exit(0);
}
$publish = static function (bool $ok, int $end) use ($proof, $release, $boot) {
    $record = json_encode(compact('release', 'boot', 'ok', 'end'), JSON_THROW_ON_ERROR);
    if (file_put_contents("$proof.tmp", $record) !== strlen($record) || !rename("$proof.tmp", $proof)) {
        throw new RuntimeException('Cannot publish upgrade result');
    }
};
$publish(false, PHP_INT_MAX);
echo "[entrypoint] Running panel update\n";
$child = proc_open(['php', '/www/artisan', 'xboard:update', '--no-interaction'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', 'php://stdout', 'w'], 2 => ['file', 'php://stderr', 'w'], 3 => $lock], $pipes);
$status = proc_close($child);
$publish($status === 0, hrtime(true));
if ($status !== 0) {
    file_put_contents('php://stderr', "[entrypoint] panel update failed ($status); aborting.\n");
    exit(1);
}
PHP
    if [ -n "${redis_pid:-}" ]; then
        trap - EXIT
        stop_redis
    fi
fi

# Laravel file storage, sessions, compiled views, logs, temporary files and backups.
for path in app framework logs tmp backup theme ops-registry; do
    dir="/www/storage/$path"
    [ ! -L "$dir" ] || exit 1
    mkdir -p "$dir"
    chown -Rh www:www "$dir"
    chmod 750 "$dir"
done
for path in theme plugins; do
    dir="/www/public/$path"
    [ ! -L "$dir" ] || exit 1
    mkdir -p "$dir"
    chown -Rh www:www "$dir"
    chmod 750 "$dir"
done
pending="/www/storage/update_pending"
[ ! -L "$pending" ] || exit 1
if [ ! -e "$pending" ]; then
    touch "$pending"
fi
[ -f "$pending" ] || exit 1
chown www:www "$pending"
rm -f /www/storage/logs/octane-server-state.json /www/storage/logs/xboard-ws-server.pid
echo "[entrypoint] Starting services (caddy=${ENABLE_CADDY} web=${ENABLE_WEB} horizon=${ENABLE_HORIZON} ws=${ENABLE_WS_SERVER})..."
exec "$@"
