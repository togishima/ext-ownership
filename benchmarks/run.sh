#!/usr/bin/env bash
# Runs every benchmark end-to-end and regenerates benchmarks/RESULTS.md.
#
#   benchmarks/run.sh            # full run: N = 10k, 100k, 1M
#   SIZES="10000" RUNS=5 WARMUP=1 benchmarks/run.sh   # quick run
#
# Each measured run is a fresh `php -n` process (bench.php) with a pinned ini:
# OPcache on for the CLI, JIT disabled, memory_limit=2G, extension loaded for
# every implementation (so A/B/C processes are identical except for the code
# path). Processes are pinned to one CPU with taskset when available.
# Order is interleaved (for each repetition: A, B, C) to spread drift evenly.
# Any verification failure aborts the whole run; nothing is reported from it.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
bench="$root/benchmarks"
out="$bench/results"
export PATH="$HOME/.cargo/bin:$PATH"
export PHP="${PHP:-/usr/bin/php8.4}" PHP_CONFIG="${PHP_CONFIG:-/usr/bin/php-config8.4}"

SIZES="${SIZES:-10000 100000 1000000}"
WORKLOADS="${WORKLOADS:-read write mixed}"
RUNS="${RUNS:-7}"         # measured runs per (impl, workload, N); the report uses the median
WARMUP="${WARMUP:-2}"     # discarded runs per (impl, workload, N)
CPU="${CPU:-3}"
# Secondary pass: the same workloads with OPcache off, at these sizes only.
OPCACHE_OFF_SIZES="${OPCACHE_OFF_SIZES:-100000}"

cargo build --locked --release -p ownership-php --manifest-path "$root/Cargo.toml"
so="$root/target/release/libownership_php.so"

base_ini=(-n -d "extension=$so" -d memory_limit=2G -d zend.assertions=-1)
opcache_on=(-d zend_extension=opcache -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.jit=disable -d opcache.jit_buffer_size=0)
opcache_off=(-d zend_extension=opcache -d opcache.enable=0 -d opcache.enable_cli=0 -d opcache.jit=disable -d opcache.jit_buffer_size=0)

pin=()
if command -v taskset >/dev/null; then pin=(taskset -c "$CPU"); fi

mkdir -p "$out"
raw="$out/raw.jsonl"
: >"$raw"

"$PHP" "${base_ini[@]}" "${opcache_on[@]}" "$bench/env.php" "$so" "opcache_on" "${pin[*]:-none}" >"$out/env-opcache-on.json"
"$PHP" "${base_ini[@]}" "${opcache_off[@]}" "$bench/env.php" "$so" "opcache_off" "${pin[*]:-none}" >"$out/env-opcache-off.json"

run_one() { # config impl workload n tag
  local cfg="$1" impl="$2" w="$3" n="$4" tag="$5" ini line
  if [[ "$cfg" == opcache_on ]]; then ini=("${opcache_on[@]}"); else ini=("${opcache_off[@]}"); fi
  if ! line="$("${pin[@]}" "$PHP" "${base_ini[@]}" "${ini[@]}" "$bench/bench.php" "$impl" "$w" "$n")"; then
    echo "ABORT: run failed or did not verify: config=$cfg impl=$impl workload=$w n=$n" >&2
    exit 1
  fi
  if [[ "$tag" == measured ]]; then
    # add the config name to the JSON line
    echo "${line%\}},\"config\":\"$cfg\"}" >>"$raw"
  fi
}

run_matrix() { # config sizes
  local cfg="$1" sizes="$2"
  for n in $sizes; do
    for w in $WORKLOADS; do
      echo "[$cfg] $w N=$n: warm-up $WARMUP, measured $RUNS (A,B,C interleaved)"
      for ((i = 0; i < WARMUP; i++)); do for impl in A B C; do run_one "$cfg" "$impl" "$w" "$n" warmup; done; done
      for ((i = 0; i < RUNS; i++)); do for impl in A B C; do run_one "$cfg" "$impl" "$w" "$n" measured; done; done
    done
  done
}

started="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
run_matrix opcache_on "$SIZES"
if [[ -n "$OPCACHE_OFF_SIZES" ]]; then run_matrix opcache_off "$OPCACHE_OFF_SIZES"; fi
finished="$(date -u +%Y-%m-%dT%H:%M:%SZ)"

"$PHP" -n "$bench/report.php" "$out" "$started" "$finished" "$RUNS" "$WARMUP" >"$bench/RESULTS.md"
echo "wrote $bench/RESULTS.md, $out/raw.jsonl, $out/summary.csv, $out/summary.json"
