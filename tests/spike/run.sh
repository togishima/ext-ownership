#!/usr/bin/env bash
# Builds the spike extension and runs every tests/spike/NN_*.php against it.
# Usage: tests/spike/run.sh [--release]
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd)"
profile=debug
cargo_flags=()
if [[ "${1:-}" == "--release" ]]; then profile=release; cargo_flags=(--release); fi
export PATH="$HOME/.cargo/bin:$PATH"
# Pin the PHP the extension is built and tested against (ext-php-rs reads PHP / PHP_CONFIG).
export PHP="${PHP:-/usr/bin/php8.4}" PHP_CONFIG="${PHP_CONFIG:-/usr/bin/php-config8.4}"
cargo build --locked -p ownership-spike "${cargo_flags[@]}" --manifest-path "$root/Cargo.toml"
export SPIKE_SO="$root/target/$profile/libownership_spike.so"
"$PHP" -v | head -1
status=0
for t in "$root"/tests/spike/[0-9][0-9]_*.php; do
    echo "== $(basename "$t")"
    "$PHP" -d extension="$SPIKE_SO" -d zend.assertions=1 "$t" || status=1
done
exit $status
