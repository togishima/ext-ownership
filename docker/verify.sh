#!/usr/bin/env bash
# Verification entrypoint for the docker/Dockerfile image. Runs, against
# PREBUILT extensions (no cargo):
#   1. examples/run.sh
#   2. the PHP integration suite (tests/php/NN_*.php, same 3 ini configs as tests/php/run.sh)
#   3. the P0 spike suite (tests/spike/NN_*.php, same invocation as tests/spike/run.sh)
# Exits non-zero if any step fails, after printing a summary.
#
# Env (defaults are the image layout):
#   OWNERSHIP_SO  ownership extension  (default: /opt/ext-ownership/lib/libownership_php.so)
#   SPIKE_SO      spike extension      (default: /opt/ext-ownership/lib/libownership_spike.so)
#   PHP           PHP binary           (default: php on PATH)
# The repo root is the parent of this script's directory, so it can also be
# run from a checkout: OWNERSHIP_SO=... SPIKE_SO=... docker/verify.sh
set -uo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
export PHP="${PHP:-$(command -v php)}"
export OWNERSHIP_SO="${OWNERSHIP_SO:-/opt/ext-ownership/lib/libownership_php.so}"
export SPIKE_SO="${SPIKE_SO:-/opt/ext-ownership/lib/libownership_spike.so}"

echo "#### environment"
"$PHP" -v
echo "ownership extension: $OWNERSHIP_SO"
echo "spike extension:     $SPIKE_SO"
echo "-- loaded modules (default ini)"
"$PHP" -m
echo "-- php --ri ownership (default ini)"
"$PHP" --ri ownership || echo "(ownership is not enabled in the default ini)"

results=()
overall=0
record() { # name status
  results+=("$(printf '%-28s %s' "$1" "$2")")
  [[ "$2" == PASS* ]] || overall=1
}

for so in "$OWNERSHIP_SO" "$SPIKE_SO"; do
  if [[ ! -f "$so" ]]; then echo "FAIL  missing extension: $so"; exit 2; fi
done

echo
echo "#### 1/3 examples"
if OWNERSHIP_SO="$OWNERSHIP_SO" "$root/examples/run.sh"; then
  record examples PASS
else
  record examples FAIL
fi

echo
echo "#### 2/3 PHP integration suite (mirrors tests/php/run.sh without the cargo build)"
configs=(
  "-d zend.exception_ignore_args=0"
  "-d zend.exception_ignore_args=1"
  "-d zend.exception_ignore_args=0 -d zend_extension=opcache -d opcache.enable_cli=1"
)
php_status=0 total_pass=0 total_fail=0
for cfg in "${configs[@]}"; do
  echo "#### config: $cfg"
  for t in "$root"/tests/php/[0-9][0-9]_*.php; do
    echo "== $(basename "$t")"
    # shellcheck disable=SC2086
    out="$("$PHP" -n -d extension="$OWNERSHIP_SO" -d zend.assertions=1 -d memory_limit=1G $cfg "$t" 2>&1)"
    rc=$?
    echo "$out"
    summary="$(grep -E '^-- [0-9]+ passed, [0-9]+ failed$' <<<"$out" | tail -1)"
    if [[ -z "$summary" ]]; then
      echo "FAIL  $(basename "$t") exited $rc without a summary line"; php_status=1; total_fail=$((total_fail+1)); continue
    fi
    p=$(awk '{print $2}' <<<"$summary"); f=$(awk '{print $4}' <<<"$summary")
    total_pass=$((total_pass+p)); total_fail=$((total_fail+f))
    if [[ $rc -ne 0 || $f -ne 0 ]]; then php_status=1; fi
  done
done
echo "==== tests/php TOTAL: $total_pass passed, $total_fail failed (across ${#configs[@]} configs)"
if [[ $php_status -eq 0 ]]; then
  record "tests/php" "PASS ($total_pass checks)"
else
  record "tests/php" "FAIL ($total_fail failed)"
fi

echo
echo "#### 3/3 spike suite (mirrors tests/spike/run.sh without the cargo build)"
# tests/spike/run.sh does not pass -n, and its child processes re-run PHP_BINARY
# with the default ini. Disable the conf.d scan so the image's ownership.ini
# does not load the ownership extension alongside the spike, as on the dev box.
spike_status=0 spike_pass=0 spike_fail=0
for t in "$root"/tests/spike/[0-9][0-9]_*.php; do
  echo "== $(basename "$t")"
  out="$(PHP_INI_SCAN_DIR= "$PHP" -d extension="$SPIKE_SO" -d zend.assertions=1 "$t" 2>&1)"
  rc=$?
  echo "$out"
  spike_pass=$((spike_pass + $(grep -c '^PASS' <<<"$out")))
  spike_fail=$((spike_fail + $(grep -c '^FAIL' <<<"$out")))
  [[ $rc -eq 0 ]] || spike_status=1
done
echo "==== tests/spike TOTAL: $spike_pass passed, $spike_fail failed"
if [[ $spike_status -eq 0 && $spike_fail -eq 0 ]]; then
  record "tests/spike" "PASS ($spike_pass checks)"
else
  record "tests/spike" "FAIL ($spike_fail failed)"
fi

echo
echo "#### summary"
printf '%s\n' "${results[@]}"
if [[ $overall -eq 0 ]]; then echo "VERIFY: PASS"; else echo "VERIFY: FAIL"; fi
exit $overall
