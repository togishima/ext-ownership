#!/usr/bin/env bash
# Runs every examples/NN_*.php against a built ownership extension and reports
# pass/fail per file. Does not build anything.
#
# Usage: examples/run.sh
# Env:   OWNERSHIP_SO  path to the extension (default: target/release/libownership_php.so)
#        PHP           PHP binary (default: php8.4 if on PATH, else php)
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
so="${OWNERSHIP_SO:-$root/target/release/libownership_php.so}"
if [[ -z "${PHP:-}" ]]; then
  PHP="$(command -v php8.4 || command -v php || true)"
fi
if [[ -z "$PHP" ]]; then echo "FAIL  no php binary found (set PHP)"; exit 2; fi
if [[ ! -f "$so" ]]; then
  echo "FAIL  extension not found: $so (build it with: cargo build --release -p ownership-php)"
  exit 2
fi
"$PHP" -v | head -1
echo "extension: $so"

pass=0 fail=0 failed=()
for ex in "$root"/examples/[0-9][0-9]_*.php; do
  name="$(basename "$ex")"
  echo "== $name"
  set +e
  "$PHP" -n -d extension="$so" -d zend.assertions=1 -d memory_limit=512M "$ex"
  rc=$?
  set -e
  if [[ $rc -eq 0 ]]; then
    echo "PASS  $name"; pass=$((pass+1))
  else
    echo "FAIL  $name (exit $rc)"; fail=$((fail+1)); failed+=("$name")
  fi
done
echo "==== examples: $pass passed, $fail failed${failed[*]:+ (${failed[*]})}"
[[ $fail -eq 0 ]]
