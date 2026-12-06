#!/usr/bin/env bash
# Builds the ownership extension and runs every tests/php/NN_*.php against it,
# once per ini configuration below. Exits non-zero on any FAIL, on a script
# that crashes, or on a script that prints no summary line.
#
# Usage: tests/php/run.sh [--release]
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd)"
profile=debug
cargo_flags=()
if [[ "${1:-}" == "--release" ]]; then profile=release; cargo_flags=(--release); fi
export PATH="$HOME/.cargo/bin:$PATH"
# Pin the PHP the extension is built and tested against (ext-php-rs reads PHP / PHP_CONFIG).
export PHP="${PHP:-/usr/bin/php8.4}" PHP_CONFIG="${PHP_CONFIG:-/usr/bin/php-config8.4}"
cargo build --locked -p ownership-php "${cargo_flags[@]}" --manifest-path "$root/Cargo.toml"
export OWNERSHIP_SO="$root/target/$profile/libownership_php.so"
"$PHP" -v | head -1
echo "extension: $OWNERSHIP_SO"

# ADR 0001 §5.3: run under both zend.exception_ignore_args values; also once
# with opcache enabled for the CLI.
configs=(
  "-d zend.exception_ignore_args=0"
  "-d zend.exception_ignore_args=1"
  "-d zend.exception_ignore_args=0 -d zend_extension=opcache -d opcache.enable_cli=1"
)
status=0 total_pass=0 total_fail=0
for cfg in "${configs[@]}"; do
  echo "#### config: $cfg"
  for t in "$root"/tests/php/[0-9][0-9]_*.php; do
    echo "== $(basename "$t")"
    # shellcheck disable=SC2086
    set +e
    out="$("$PHP" -n -d extension="$OWNERSHIP_SO" -d zend.assertions=1 -d memory_limit=1G $cfg "$t" 2>&1)"
    rc=$?
    set -e
    echo "$out"
    summary="$(grep -E '^-- [0-9]+ passed, [0-9]+ failed$' <<<"$out" | tail -1 || true)"
    if [[ -z "$summary" ]]; then
      echo "FAIL  $(basename "$t") exited $rc without a summary line"; status=1; total_fail=$((total_fail+1)); continue
    fi
    p=$(awk '{print $2}' <<<"$summary"); f=$(awk '{print $4}' <<<"$summary")
    total_pass=$((total_pass+p)); total_fail=$((total_fail+f))
    if [[ $rc -ne 0 || $f -ne 0 ]]; then status=1; fi
  done
done
echo "==== TOTAL: $total_pass passed, $total_fail failed (across ${#configs[@]} configs)"
exit $status
