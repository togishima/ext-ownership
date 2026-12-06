# Verification image for ext-ownership: builds the extension (and the P0 spike)
# against the official PHP 8.4 CLI image, then runs examples + test suites.
#
#   docker compose run --rm verify
#   # or
#   docker build -f docker/Dockerfile -t ext-ownership-verify .
#   docker run --rm ext-ownership-verify
#
# Build context: the repository root.

ARG PHP_IMAGE=php:8.4-cli-bookworm

########## Stage 1: build ##########
FROM ${PHP_IMAGE} AS build

# ext-php-rs needs PHP headers (shipped in the official image under
# /usr/local/include/php) and libclang for bindgen.
RUN apt-get update \
 && apt-get install -y --no-install-recommends \
        build-essential clang libclang-dev pkg-config curl ca-certificates \
 && rm -rf /var/lib/apt/lists/*

ARG RUST_TOOLCHAIN=stable
ENV RUSTUP_HOME=/usr/local/rustup \
    CARGO_HOME=/usr/local/cargo \
    PATH=/usr/local/cargo/bin:$PATH
RUN curl --proto '=https' --tlsv1.2 -sSf https://sh.rustup.rs \
      | sh -s -- -y --no-modify-path --profile minimal --default-toolchain "${RUST_TOOLCHAIN}" \
 && rustc --version && cargo --version

WORKDIR /src
COPY Cargo.toml Cargo.lock ./
COPY crates ./crates

# Pin the PHP that ext-php-rs builds against (the image's own php / php-config).
ENV PHP=/usr/local/bin/php \
    PHP_CONFIG=/usr/local/bin/php-config
RUN cargo build --locked --release -p ownership-php -p ownership-spike \
 && ls -l target/release/libownership_php.so target/release/libownership_spike.so

########## Stage 2: verify ##########
FROM ${PHP_IMAGE}

WORKDIR /opt/ext-ownership

COPY --from=build /src/target/release/libownership_php.so   lib/libownership_php.so
COPY --from=build /src/target/release/libownership_spike.so lib/libownership_spike.so

# Install the extension under its module name and enable it in the default ini,
# the same way an end user would (README: "Requirements and build").
RUN cp lib/libownership_php.so "$(php-config --extension-dir)/ownership.so" \
 && echo 'extension=ownership' > "$PHP_INI_DIR/conf.d/ownership.ini" \
 && php --ri ownership

# Only what docker/verify.sh runs.
COPY examples ./examples
COPY tests/php ./tests/php
COPY tests/spike ./tests/spike
COPY php ./php
COPY docker/verify.sh ./docker/verify.sh
RUN chmod +x docker/verify.sh examples/run.sh

ENV OWNERSHIP_SO=/opt/ext-ownership/lib/libownership_php.so \
    SPIKE_SO=/opt/ext-ownership/lib/libownership_spike.so

ENTRYPOINT ["/opt/ext-ownership/docker/verify.sh"]
