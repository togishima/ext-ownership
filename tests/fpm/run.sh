#!/usr/bin/env bash
# php-fpm smoke test (design §9.3 release gate). Starts a private php-fpm 8.4
# master with a static 2-worker pool on a unix socket, drives it with
# tests/fpm/smoke.php over FastCGI, then stops it and keeps the logs.
#
# Usage: tests/fpm/run.sh [--debug]   (default: release build of the extension)
# Requires: php8.4-fpm (apt-get install -y php8.4-fpm).
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd)"
profile=release
cargo_flags=(--release)
if [[ "${1:-}" == "--debug" ]]; then profile=debug; cargo_flags=(); fi
export PATH="$HOME/.cargo/bin:$PATH"
export PHP="${PHP:-/usr/bin/php8.4}" PHP_CONFIG="${PHP_CONFIG:-/usr/bin/php-config8.4}"
FPM="${FPM:-/usr/sbin/php-fpm8.4}"
cargo build --locked -p ownership-php "${cargo_flags[@]}" --manifest-path "$root/Cargo.toml"
so="$root/target/$profile/libownership_php.so"

run="$(mktemp -d /tmp/ownership-fpm.XXXXXX)"
cat >"$run/php-fpm.conf" <<EOF
[global]
pid = $run/fpm.pid
error_log = $run/fpm.log
log_level = notice
daemonize = no

[smoke]
listen = $run/fpm.sock
pm = static
pm.max_children = 2
pm.max_requests = 0
request_terminate_timeout = 60s
catch_workers_output = yes
access.log = $run/access.log
access.format = "%t %P %{REQUEST_URI}e %s %{mili}dms %{kilo}MKB"
EOF

"$FPM" -v | head -1
echo "extension: $so"
echo "runtime dir: $run"
# -n: no php.ini; the ini below is the complete configuration of the workers.
# -R: this container runs as root; FPM refuses root workers without it.
"$FPM" -F -R -n -y "$run/php-fpm.conf" \
  -d "extension=$so" -d zend_extension=opcache -d opcache.enable=1 -d opcache.jit=disable \
  -d memory_limit=128M -d display_errors=0 -d log_errors=1 -d zend.assertions=-1 &
master=$!
cleanup() { kill -QUIT "$master" 2>/dev/null || true; wait "$master" 2>/dev/null || true; }
trap cleanup EXIT

for _ in $(seq 50); do [[ -S "$run/fpm.sock" ]] && break; sleep 0.1; done
[[ -S "$run/fpm.sock" ]] || { echo "php-fpm did not create its socket"; cat "$run/fpm.log"; exit 1; }
sleep 0.3   # let the static pool fork its workers

set +e
"$PHP" -n "$root/tests/fpm/smoke.php" "$run/fpm.sock" "$root/tests/fpm/app.php" "$master" "$run/fpm.log"
status=$?
set -e
cleanup
trap - EXIT
echo "---- fpm.log"
cat "$run/fpm.log"
echo "---- access.log: $(wc -l <"$run/access.log") requests"
exit $status
