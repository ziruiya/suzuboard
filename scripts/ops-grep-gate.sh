#!/usr/bin/env bash
# BRC Phase 1 (spec A5): hard-coded ops value grep gate.
#
# Scans the limited directories (app/, config/, theme/suzu/, resources/,
# public/) for:
#   - nopei.com literals
#   - bare suzu.life / suzu.party domain literals
#   - IPv4 literals
# Exclusions: generated artifacts, public/umi.js, this gate's whitelist,
# and the registry template file itself (config/ops-registry.php; since
# FIX-F1 it holds structure only - the real registry values live in the
# untracked deployment file storage/ops-registry.local.json).
#
# Whitelist: scripts/ops-grep-gate.whitelist, one entry per line:
#   <path>:<line-pattern-regex> # reason
# A hit is whitelisted when its path matches and its line content matches
# the pattern. Every whitelist entry must carry a reason.
#
# Modes: --mode=warn (default in phase 1: print hits, exit 0)
#        --mode=block (exit 1 when unlisted hits exist)
set -u
cd "$(dirname "$0")/.."

MODE="warn"
for arg in "$@"; do
  case "$arg" in
    --mode=warn) MODE="warn" ;;
    --mode=block) MODE="block" ;;
    *) echo "unknown argument: $arg" >&2; exit 2 ;;
  esac
done

DIRS="app config theme/suzu resources public"
WHITELIST="scripts/ops-grep-gate.whitelist"
PATTERN='nopei\.com|suzu\.life|suzu\.party|([0-9]{1,3}\.){3}[0-9]{1,3}'

is_excluded_path() {
  case "$1" in
    config/ops-registry.php) return 0 ;;
    config/autoheal_subscription_domains.generated.php) return 0 ;;
    public/runtime-config.js) return 0 ;;
    public/umi.js) return 0 ;;
    */umi.js) return 0 ;;
    *) return 1 ;;
  esac
}

is_whitelisted() {
  local path="$1" line="$2" wpath wpat
  [ -f "$WHITELIST" ] || return 1
  while IFS= read -r entry; do
    case "$entry" in ''|\#*) continue ;; esac
    wpath="${entry%%:*}"
    wpat="${entry#*:}"
    wpat="${wpat%% #*}"
    if [ "$path" = "$wpath" ] && printf '%s' "$line" | grep -Eq "$wpat"; then
      return 0
    fi
  done < "$WHITELIST"
  return 1
}

hits=0
listed=0
while IFS= read -r match; do
  path="${match%%:*}"
  rest="${match#*:}"
  lineno="${rest%%:*}"
  line="${rest#*:}"
  if is_excluded_path "$path"; then
    continue
  fi
  if is_whitelisted "$path" "$line"; then
    listed=$((listed + 1))
    echo "WHITELISTED $path:$lineno: $line"
  else
    hits=$((hits + 1))
    echo "HIT $path:$lineno: $line"
  fi
done < <(grep -RnE "$PATTERN" $DIRS 2>/dev/null || true)

echo "ops-grep-gate: mode=$MODE unlisted_hits=$hits whitelisted=$listed"
if [ "$MODE" = "block" ] && [ "$hits" -gt 0 ]; then
  exit 1
fi
exit 0
