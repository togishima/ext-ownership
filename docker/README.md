# Docker verification image

A self-contained check that the extension builds and passes its suites on the
official `php:8.4-cli-bookworm` image (PHP 8.4 NTS, Debian bookworm), without
installing Rust or PHP headers on the host.

> **Unverified:** this image has **not** been built or run on the authoring
> machine (Docker was not installed there). `docker/verify.sh` itself was run
> locally against host-built `.so` files, but the Dockerfile, the PHP image
> layout assumptions and the in-container results are untested. Please report
> problems.

## Run

From the repository root:

```sh
docker compose run --rm verify
```

or without Compose:

```sh
docker build -f docker/Dockerfile -t ext-ownership-verify .
docker run --rm ext-ownership-verify
```

The container exits `0` only if everything passed; the last lines are a
summary such as `VERIFY: PASS`.

## What it does

[`Dockerfile`](Dockerfile), two stages:

1. **build**: `php:8.4-cli-bookworm` + `build-essential clang libclang-dev pkg-config curl`,
   Rust stable via rustup (override with `--build-arg RUST_TOOLCHAIN=1.100.1`),
   then `cargo build --locked --release -p ownership-php -p ownership-spike` with
   `PHP=/usr/local/bin/php PHP_CONFIG=/usr/local/bin/php-config`.
2. **verify**: a clean `php:8.4-cli-bookworm`. The ownership `.so` is installed as
   `ownership.so` in `php-config --extension-dir` and enabled through
   `conf.d/ownership.ini` (`extension=ownership`). Both `.so` files are also kept
   under `/opt/ext-ownership/lib/`, next to `examples/`, `tests/php/`, `tests/spike/` and `php/`.

[`verify.sh`](verify.sh), the entrypoint:

- prints `php -v`, `php -m` and `php --ri ownership`;
- runs [`examples/run.sh`](../examples/run.sh);
- runs `tests/php/NN_*.php` under the same three ini configurations as
  `tests/php/run.sh` (including OPcache), and `tests/spike/NN_*.php` the same way
  as `tests/spike/run.sh`, but against the prebuilt `.so` files (no cargo in
  this stage);
- prints a per-suite summary and exits non-zero on any failure.

`verify.sh` also works from a checkout, outside Docker:

```sh
OWNERSHIP_SO=target/release/libownership_php.so \
SPIKE_SO=target/release/libownership_spike.so \
PHP=/usr/bin/php8.4 docker/verify.sh
```
