FROM rust:1.98-alpine3.21 AS builder
# hadolint ignore=DL3017,DL3018
RUN apk upgrade --no-cache && apk add --no-cache musl-dev git
WORKDIR /src
# Sparse-fetch only the Rust crate (~200 KiB) instead of cloning large demo/benchmark assets.
RUN mkdir -p /src/tinyasr \
 && cd /src/tinyasr \
 && git init -q \
 && git remote add origin https://github.com/dkaraush/tinyasr.git \
 && git config core.sparseCheckout true \
 && printf 'Cargo.toml\nLICENSE\nsrc/\ninclude/\n' > .git/info/sparse-checkout \
 && git fetch --depth 1 --filter=blob:none origin c2e03f26442ab2e4b9e14c3919a85eede2f86d84 \
 && git checkout -q FETCH_HEAD \
 && rm -rf .git
COPY Cargo.toml ./
COPY src ./src
RUN sed -i 's|git = "[^"]*", rev = "[^"]*"|path = "/src/tinyasr"|' Cargo.toml \
 && cargo build --release

FROM alpine:3.21
# Apply Alpine security updates and bake ONLY the 3 requested languages:
# Arabic (Egyptian ar-EG + MSA ar), English (en), and French (fr) + tinylid + Silero VAD + tinypar.
# hadolint ignore=DL3017,DL3018
RUN apk upgrade --no-cache \
 && apk add --no-cache ffmpeg ca-certificates libgcc curl \
 && mkdir -p /models \
 && BASE="https://huggingface.co/TelegramMessenger/TinyASR/resolve/main/models" \
 && fetch_gz() { curl -fsSL --retry 3 --retry-delay 2 "$BASE/$1" -o "/tmp/$1" && gzip -dc "/tmp/$1" > "/models/$2" && rm -f "/tmp/$1" && test -s "/models/$2"; } \
 && fetch_gz ar.tzf.gz ar.tzf \
 && fetch_gz en-es-it-pt.tzf.gz en.tzf \
 && fetch_gz fr-de.tzf.gz fr.tzf \
 && fetch_gz silero_vad.onnx.gz silero_vad.onnx \
 && fetch_gz tinylid.bin.gz tinylid.bin \
 && fetch_gz tinypar.tpar.gz tinypar.tpar \
 && apk del curl \
 && adduser -D -u 10002 asr \
 && chown -R asr:asr /models

COPY --from=builder /src/target/release/af-asr /usr/local/bin/af-asr
ENV ASR_HOST=0.0.0.0 \
    ASR_PORT=8102 \
    ASR_MODELS_DIR=/models \
    ASR_ARABIC_DIALECT=ar-EG \
    ASR_MAX_LOADED_PACKS=2 \
    ASR_IDLE_UNLOAD_SECONDS=900

USER asr
EXPOSE 8102
HEALTHCHECK --interval=10s --timeout=4s --retries=6 \
  CMD wget -qO- http://127.0.0.1:8102/health >/dev/null || exit 1
CMD ["/usr/local/bin/af-asr"]
