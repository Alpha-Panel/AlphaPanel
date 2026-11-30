# syntax=docker/dockerfile:1

ARG FRANKENPHP_VERSION=1.14.0
ARG CADDY_VERSION=2.11.9
# Stays on 8.5. FrankenPHP 1.14.0 ships PHP 8.6 images, but as of 2026-11-30 the
# PECL releases this image installs do not build on 8.6: memcached 3.4.0 failed
# here (XtOffsetOf/zval_dtor, removed in 8.6; fixed on its master, unreleased), and
# redis 6.3.0 and imagick 3.8.1 still use the same removed APIs. To retry later:
# FRANKENPHP_PHP_VERSION=8.6 in .env, then docker compose build frankenphp.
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
# silently break or change the build.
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
        --with github.com/dunglas/mercure/caddy@v1.1.4 \
        --with github.com/dunglas/vulcain/caddy@v1.4.5 \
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

COPY --from=composer:2.10.3 /usr/bin/composer /usr/local/bin/composer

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

# Node.js 26 LTS from the official nodejs.org archive, checksum-pinned. 26.13.1 is
# the 2026-11-11 security release (HTTP/2, Brotli, undici). To bump: change the
# version in the URL and both hashes from https://nodejs.org/dist/vX.Y.Z/SHASUMS256.txt.
# The same block lives in php-code-server/Dockerfile; keep them identical.
# libatomic1: the official binary links libatomic.so.1 and a tarball brings no
# package dependencies (the NodeSource .deb used to pull it in).
RUN set -eu; \
    apt-get update; \
    apt-get install -y --no-install-recommends libatomic1; \
    rm -rf /var/lib/apt/lists/*; \
    case "$(dpkg --print-architecture)" in \
      amd64) arch=x64;   sha=518674de2b621728a5e4486f5fb3b7d2900bb3cc4aa97969edaa463db99f9778 ;; \
      arm64) arch=arm64; sha=80a330b35415382878df18d41afbd106ea89bfb3be0087d6608e289a14c5cc7d ;; \
      *) echo "Unsupported architecture for Node.js" >&2; exit 1 ;; \
    esac; \
    curl -fsSLo /tmp/node.tar.gz "https://nodejs.org/dist/v26.13.1/node-v26.13.1-linux-${arch}.tar.gz"; \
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