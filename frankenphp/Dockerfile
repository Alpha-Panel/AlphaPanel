# syntax=docker/dockerfile:1

ARG FRANKENPHP_VERSION=1.14.2
ARG CADDY_VERSION=2.11.9
# Stays on 8.5. FrankenPHP 1.14.x ships PHP 8.6 images (1.14.2 = PHP 8.6.1), but three
# PECL extensions this image installs still have no stable release that builds on 8.6
# (XtOffsetOf/zval_dtor were removed). Re-checked 2026-12-22: memcached 3.4.0 and
# imagick 3.8.1 are still the latest releases (fixed on master only), redis has the
# fix only in 6.4.0RC3 (pre-release), and install-php-extensions lists all three as
# supported up to PHP 8.5. To retry later: FRANKENPHP_PHP_VERSION=8.6 in .env, then
# docker compose build frankenphp. Expect a longer build on bookworm: for 8.6 the
# installer compiles libavif (>= 1.0 needed by gd, bookworm has 0.11) from source.
ARG PHP_VERSION=8.5
FROM dunglas/frankenphp:${FRANKENPHP_VERSION}-builder-php${PHP_VERSION}-bookworm AS builder
ARG FRANKENPHP_VERSION
ARG CADDY_VERSION

# xcaddy
COPY --from=caddy:2.11.9-builder /usr/bin/xcaddy /usr/bin/xcaddy

# git + ca-certs lazım (repo çekeceğiz)
RUN apt-get update && apt-get install -y --no-install-recommends \
      git ca-certificates \
      openssh-client \
      vim \
    && rm -rf /var/lib/apt/lists/*

# FrankenPHP kaynaklarını sabitlenmiş sürümden çek (supply chain güvenliği)
RUN git clone --depth=1 --branch v${FRANKENPHP_VERSION} https://github.com/php/frankenphp.git /src/frankenphp

# Build: Caddy + FrankenPHP. Plugins are pinned so a new upstream release
# (e.g. mercure/caddy requiring a newer Go than the builder ships) can't
# silently break or change the build. mercure/caddy and vulcain/caddy follow what
# frankenphp/caddy's go.mod requires for this FRANKENPHP_VERSION: Go selects the
# higher of the two versions, so an older pin here is silently overridden.
RUN CGO_ENABLED=1 \
    XCADDY_SETCAP=1 \
    XCADDY_GO_BUILD_FLAGS="-ldflags='-w -s' -tags=nobadger,nomysql,nopgx" \
    CGO_CFLAGS=$(php-config --includes) \
    CGO_LDFLAGS="$(php-config --ldflags) $(php-config --libs)" \
    xcaddy build v${CADDY_VERSION} \
        --output /usr/local/bin/frankenphp \
        --with github.com/dunglas/frankenphp=/src/frankenphp \
        --with github.com/dunglas/frankenphp/caddy=/src/frankenphp/caddy \
        --with github.com/dunglas/caddy-cbrotli@v1.0.1 \
        --with github.com/dunglas/mercure/caddy@v1.1.9 \
        --with github.com/dunglas/vulcain/caddy@v1.4.6 \
        --with github.com/caddy-dns/cloudflare@v0.2.4 \
        --with github.com/WeidiDeng/caddy-cloudflare-ip@v0.0.0-20231130002422-f53b62aa13cb \
        --with github.com/Javex/caddy-fail2ban@v0.0.0-20250425042450-c4139952edef \
        --with github.com/lanrat/caddy-dynamic-remoteip@v0.0.0-20231007025615-f72ed4fc7b9c \
        --with github.com/corazawaf/coraza-caddy/v2@v2.6.2

FROM dunglas/frankenphp:${FRANKENPHP_VERSION}-php${PHP_VERSION}-bookworm

COPY --from=builder /usr/local/bin/frankenphp /usr/local/bin/frankenphp

# Refresh install-php-extensions to the latest 2.x. The copy bundled in the base
# image resolves `memcached` to a PECL version with no REST metadata on PHP 8.5+
# ("Package memcached Version 3.4.0 does not have REST xml available" → install
# failed). The current 2.x installer builds memcached from source.
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/

# pecl_http (`http` + `raphf`) is deliberately not installed in this image. With it
# loaded, FrankenPHP >= 1.12.5 deadlocks or corrupts the heap every time it restarts
# its PHP threads: a worker restart, a config reload, even opcache's own scheduled
# restart (https://github.com/php/frankenphp/issues/2568, unfixed upstream). That
# is the most likely cause of the "container stops answering after a worker
# restart" failure seen here. A site that needs ext-http runs on PHP-FPM
# (php-code-server), where it is still installed.
RUN install-php-extensions \
        pdo_mysql \
        pdo_pgsql \
        pgsql \
        gd \
        intl \
        zip \
        opcache \
        mbstring \
        memcached \
        redis \
        imagick \
        bcmath \
        mongodb \
        mysqli \
        pcntl \
        sockets \
        exif \
        ftp \
    && rm -rf /var/lib/apt/lists/*

# Composer 2.11.4 (2026-12-09) carries the security fixes of 2.11.2 to 2.11.4
# (GHSA-jhfp-4ppm-crmm, GHSA-w6hj-6587-3jh5, GHSA-374h-4mh9-7rpm, GHSA-9hpw-685q-356f).
# 2.10.x is affected and gets no fixes.
COPY --from=composer:2.11.4 /usr/bin/composer /usr/local/bin/composer

RUN apt-get update \
 && apt-get install -y --no-install-recommends \
      libgcrypt20 \
      libgnutls30 \
      libnghttp2-14 \
 && rm -rf /var/lib/apt/lists/*

# ---- Supervisor + e2fsprogs (chattr for .user.ini immutable lock) + tzdata ----
RUN apt-get update \
 && apt-get install -y --no-install-recommends supervisor e2fsprogs tzdata ghostscript \
 && rm -rf /var/lib/apt/lists/*

# Docker CLI (Docker resmi repo) + PostgreSQL 18 client (PGDG repo)
RUN apt-get update \
 && apt-get install -y --no-install-recommends ca-certificates curl gnupg \
 && install -m 0755 -d /etc/apt/keyrings \
 && curl -fsSL https://download.docker.com/linux/debian/gpg \
    | gpg --dearmor -o /etc/apt/keyrings/docker.gpg \
 && chmod a+r /etc/apt/keyrings/docker.gpg \
 && echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/debian bookworm stable" \
    > /etc/apt/sources.list.d/docker.list \
 && curl -fsSL https://www.postgresql.org/media/keys/ACCC4CF8.asc \
    | gpg --dearmor -o /etc/apt/keyrings/pgdg.gpg \
 && echo "deb [signed-by=/etc/apt/keyrings/pgdg.gpg] https://apt.postgresql.org/pub/repos/apt bookworm-pgdg main" \
    > /etc/apt/sources.list.d/pgdg.list \
 && apt-get update \
 && apt-get install -y --no-install-recommends docker-ce-cli vim openssh-client git default-mysql-client postgresql-client-18 \
 && rm -rf /var/lib/apt/lists/*

# Node.js 26 LTS from the official nodejs.org archive, checksum-pinned. 26.15.1 is
# the 2026-12-17 security release (CVE-2026-143945, JSON.parse). To bump: change the
# version in the URL and both hashes from https://nodejs.org/dist/vX.Y.Z/SHASUMS256.txt.
# The same block lives in php-code-server/Dockerfile; keep them identical.
# libatomic1: the official binary links libatomic.so.1 and a tarball brings no
# package dependencies (the NodeSource .deb used to pull it in).
RUN set -eu; \
    apt-get update; \
    apt-get install -y --no-install-recommends libatomic1; \
    rm -rf /var/lib/apt/lists/*; \
    case "$(dpkg --print-architecture)" in \
      amd64) arch=x64;   sha=1866b4e5a0116e006cdffd40c32980429760613406df18fa5e8900efd0a662cd ;; \
      arm64) arch=arm64; sha=445cbe20f8dd106dabd470c81bcb0f7758684dac81dc2b68dffcb8af6de927b5 ;; \
      *) echo "Unsupported architecture for Node.js" >&2; exit 1 ;; \
    esac; \
    curl -fsSLo /tmp/node.tar.gz "https://nodejs.org/dist/v26.15.1/node-v26.15.1-linux-${arch}.tar.gz"; \
    echo "${sha}  /tmp/node.tar.gz" | sha256sum -c -; \
    tar -xzf /tmp/node.tar.gz -C /usr/local --strip-components=1 --no-same-owner \
        --exclude CHANGELOG.md --exclude LICENSE --exclude README.md; \
    rm /tmp/node.tar.gz; \
    node --version; npm --version

RUN mkdir -p /etc/supervisor/conf.d /var/log/supervisor /var/run

RUN cat > /etc/supervisor/supervisord.conf <<'EOF'
[unix_http_server]
file=/var/run/supervisor.sock
chmod=0700

[supervisord]
nodaemon=true
user=root
logfile=/var/log/supervisor/supervisord.log
pidfile=/var/run/supervisord.pid

[rpcinterface:supervisor]
supervisor.rpcinterface_factory = supervisor.rpcinterface:make_main_rpcinterface

[supervisorctl]
serverurl=unix:///var/run/supervisor.sock

[include]
files = /etc/supervisor/conf.d/*.conf
EOF

COPY docker-entrypoint-with-supervisor.sh /usr/local/bin/docker-entrypoint-with-supervisor.sh
RUN chmod +x /usr/local/bin/docker-entrypoint-with-supervisor.sh

RUN npm install -g @anthropic-ai/claude-code @openai/codex

ENTRYPOINT ["/usr/local/bin/docker-entrypoint-with-supervisor.sh"]