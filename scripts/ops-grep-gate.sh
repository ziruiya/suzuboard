#!/usr/bin/env bash
# BRC Phase 1 (spec A5): hard-coded ops value grep gate.
#
# Scans the limited directories (app/, config/, theme/suzu/, resources/,
# public/) for:
#   - nopei.com literals
#   - bare suzu.life / suzu.party domain literals
#   - IPv4 literals
# Exclusions: generated artifacts, the single generated bundle at
# public/umi.js (exact path only - F-O-01-46: a umi.js at any other path is scanned,
# so a same-named file elsewhere cannot smuggle literals past the gate),
# and the registry template file itself (config/ops-registry.php; since
# FIX-F1 it holds structure only - the real registry values live in the
# untracked deployment file storage/ops-registry.local.json).
#
# Whitelist: scripts/ops-grep-gate.whitelist, one entry per line:
#   <path>:<line-pattern-regex> # reason
# A hit is whitelisted when its path matches and its line content matches
# the pattern. Every whitelist entry must carry a reason.
#
# Modes: --mode=block (default, F-O-01-44: exit 1 when unlisted hits exist)
#        --mode=warn (print hits, exit 0; explicit opt-in only)
set -u
cd "$(dirname "$0")/.."

MODE="block"
for arg in "$@"; do
  case "$arg" in
    --mode=warn) MODE="warn" ;;
    --mode=block) MODE="block" ;;
    *) echo "unknown argument: $arg" >&2; exit 2 ;;
  esac
done

DIRS="app config theme/suzu resources public"
WHITELIST="scripts/ops-grep-gate.whitelist"
PATTERN='nopei\.com|suzu\.life|suzu\.party|suzu\.club|cilipay\.com|([0-9]{1,3}\.){3}[0-9]{1,3}'

is_excluded_path() {
  case "$1" in
    config/ops-registry.php) return 0 ;;
    public/runtime-config.js) return 0 ;;
    public/umi.js) return 0 ;;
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

# F-O-01-45: a failed scan must never look like a clean scan. Missing
# directories and grep errors (exit >= 2) abort the gate with exit 2.
for d in $DIRS; do
  if [ ! -d "$d" ]; then
    echo "ops-grep-gate: scan directory missing: $d" >&2
    exit 2
  fi
done
MATCH_FILE="$(mktemp)"
trap 'rm -f "$MATCH_FILE"' EXIT
grep -RnE "$PATTERN" $DIRS > "$MATCH_FILE" 2>/dev/null
grep_rc=$?
if [ "$grep_rc" -ge 2 ]; then
  echo "ops-grep-gate: grep failed (exit $grep_rc); scan incomplete, refusing to pass" >&2
  exit 2
fi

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
done < "$MATCH_FILE"

echo "ops-grep-gate: mode=$MODE unlisted_hits=$hits whitelisted=$listed"
if [ "$MODE" = "block" ] && [ "$hits" -gt 0 ]; then
  exit 1
fi
exit 0
