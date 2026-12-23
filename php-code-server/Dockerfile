FROM debian:bookworm

ENV DEBIAN_FRONTEND=noninteractive
ENV TZ=Europe/Istanbul

# apt retry + sury.org PHP repo (launchpad dependency yok)
RUN echo 'Acquire::Retries "5";' > /etc/apt/apt.conf.d/80-retries \
 && apt-get update \
 && apt-get install -y --no-install-recommends \
      tzdata \
      ca-certificates \
      apt-transport-https \
      gnupg \
      dirmngr \
      curl \
      unzip \
      supervisor \
      pkg-config \
      wget \
      apache2 \
      apache2-utils \
      ssl-cert \
      vim \
      git \
      e2fsprogs \
      lsb-release \
      ghostscript \
 && curl -fsSL https://packages.sury.org/php/apt.gpg \
    | gpg --dearmor -o /usr/share/keyrings/sury-php.gpg \
 && echo "deb [signed-by=/usr/share/keyrings/sury-php.gpg] https://packages.sury.org/php/ bookworm main" \
    > /etc/apt/sources.list.d/sury-php.list \
 && apt-get update \
 && rm -rf /var/lib/apt/lists/*

# Bump to force a fresh Apache + PHP + Node.js package install on cached builds (security releases).
ARG PHP_PACKAGES_REFRESH=2026-12-22

# Apache comes from the layer above, which this ARG does not invalidate, so a cached
# build kept an old apache2. Upgrade it here from bookworm-security; the version check
# fails the build instead of silently shipping a release older than 2.4.72
# (2.4.72-1~deb12u1, DLA-4978-1: the 14 CVEs fixed in upstream 2.4.72 / 2026-12-09).
RUN apt-get update \
 && apt-get install -y --no-install-recommends --only-upgrade apache2 apache2-bin apache2-data apache2-utils \
 && dpkg --compare-versions "$(dpkg-query -W -f='${Version}' apache2)" ge 2.4.72-1~deb12u1 \
 && rm -rf /var/lib/apt/lists/*

# 2) PHP 7.0–7.4 + core extensions
RUN apt-get update && apt-get install -y --no-install-recommends \
      php7.0-fpm php7.0-cli php7.0-common php7.0-json php7.0-zip php7.0-mysql php7.0-pgsql php7.0-mbstring php7.0-tokenizer php7.0-xml php7.0-gd php7.0-curl php7.0-intl php7.0-bcmath php7.0-gmp php7.0-memcached php7.0-redis php7.0-imagick \
      php7.1-fpm php7.1-cli php7.1-common php7.1-json php7.1-zip php7.1-mysql php7.1-pgsql php7.1-mbstring php7.1-tokenizer php7.1-xml php7.1-gd php7.1-curl php7.1-intl php7.1-bcmath php7.1-gmp php7.1-memcached php7.1-redis php7.1-imagick \
      php7.2-fpm php7.2-cli php7.2-common php7.2-json php7.2-zip php7.2-mysql php7.2-pgsql php7.2-mbstring php7.2-tokenizer php7.2-xml php7.2-gd php7.2-curl php7.2-intl php7.2-bcmath php7.2-gmp php7.2-memcached php7.2-redis php7.2-imagick \
      php7.3-fpm php7.3-cli php7.3-common php7.3-json php7.3-zip php7.3-mysql php7.3-pgsql php7.3-mbstring php7.3-tokenizer php7.3-xml php7.3-gd php7.3-curl php7.3-intl php7.3-bcmath php7.3-gmp php7.3-memcached php7.3-redis php7.3-imagick \
      php7.4-fpm php7.4-cli php7.4-common php7.4-zip php7.4-mysql php7.4-pgsql php7.4-mbstring php7.4-tokenizer php7.4-xml php7.4-gd php7.4-curl php7.4-intl php7.4-bcmath php7.4-gmp php7.4-memcached php7.4-redis php7.4-imagick \
    && rm -rf /var/lib/apt/lists/*

# Optional 7.x extensions (some may not exist for all versions — tolerate failure)
RUN apt-get update && apt-get install -y --no-install-recommends \
      php7.0-mongodb php7.0-raphf php7.0-http php7.0-ftp \
      php7.1-mongodb php7.1-raphf php7.1-http php7.1-ftp \
      php7.2-mongodb php7.2-raphf php7.2-http php7.2-ftp \
      php7.3-mongodb php7.3-raphf php7.3-http php7.3-ftp \
      php7.4-mongodb php7.4-raphf php7.4-http php7.4-ftp \
    ; rm -rf /var/lib/apt/lists/*

# 3) PHP 8.0–8.5
RUN apt-get update && apt-get install -y --no-install-recommends \
      php8.0-fpm php8.0-cli php8.0-common php8.0-zip php8.0-mysql php8.0-pgsql php8.0-mbstring php8.0-tokenizer php8.0-xml php8.0-gd php8.0-curl php8.0-intl php8.0-bcmath php8.0-gmp php8.0-memcached php8.0-redis php8.0-imagick php8.0-mongodb php8.0-raphf php8.0-http php8.0-ftp \
      php8.1-fpm php8.1-cli php8.1-common php8.1-zip php8.1-mysql php8.1-pgsql php8.1-mbstring php8.1-tokenizer php8.1-xml php8.1-gd php8.1-curl php8.1-intl php8.1-bcmath php8.1-gmp php8.1-memcached php8.1-redis php8.1-imagick php8.1-mongodb php8.1-raphf php8.1-http php8.1-ftp \
      php8.2-fpm php8.2-cli php8.2-common php8.2-zip php8.2-mysql php8.2-pgsql php8.2-mbstring php8.2-tokenizer php8.2-xml php8.2-gd php8.2-curl php8.2-intl php8.2-bcmath php8.2-gmp php8.2-memcached php8.2-redis php8.2-imagick php8.2-mongodb php8.2-raphf php8.2-http php8.2-ftp \
      php8.3-fpm php8.3-cli php8.3-common php8.3-zip php8.3-mysql php8.3-pgsql php8.3-mbstring php8.3-tokenizer php8.3-xml php8.3-gd php8.3-curl php8.3-intl php8.3-bcmath php8.3-gmp php8.3-memcached php8.3-redis php8.3-imagick php8.3-mongodb php8.3-raphf php8.3-http php8.3-ftp \
      php8.4-fpm php8.4-cli php8.4-common php8.4-zip php8.4-mysql php8.4-pgsql php8.4-mbstring php8.4-tokenizer php8.4-xml php8.4-gd php8.4-curl php8.4-intl php8.4-bcmath php8.4-gmp php8.4-memcached php8.4-redis php8.4-imagick php8.4-mongodb php8.4-raphf php8.4-http php8.4-ftp \
      php8.5-fpm php8.5-cli php8.5-common php8.5-zip php8.5-mysql php8.5-pgsql php8.5-mbstring php8.5-tokenizer php8.5-xml php8.5-gd php8.5-curl php8.5-intl php8.5-bcmath php8.5-gmp php8.5-memcached php8.5-redis php8.5-imagick php8.5-mongodb php8.5-raphf php8.5-http php8.5-ftp \
    python3 \
    default-mysql-client \
    rsync \
    && rm -rf /var/lib/apt/lists/*

# 4) PHP 8.6 — core packages are required; extensions are installed one by one so a
# PECL build (memcached, imagick, mongodb, http...) that sury has not published for
# 8.6 yet is skipped instead of failing the whole image. Rebuild later to pick it up.
# As of 2026-12-22 sury ships every package in this list for 8.6.
RUN apt-get update \
 && apt-get install -y --no-install-recommends php8.6-fpm php8.6-cli php8.6-common \
 && for ext in zip mysql pgsql mbstring xml gd curl intl bcmath gmp memcached redis imagick mongodb raphf http ftp; do \
      apt-get install -y --no-install-recommends "php8.6-${ext}" || echo "php8.6-${ext} not available, skipped"; \
    done \
 && rm -rf /var/lib/apt/lists/*

# Fail the build instead of silently shipping a supported PHP branch older than the
# 2026-12-17 security releases (15 CVEs, among them CVE-2026-151070 and
# CVE-2026-128988). EOL branches (7.0-8.1) only get sury's backports under an
# unchanged upstream version, so they cannot be checked this way. Raise the floors
# with the next PHP security release.
RUN set -eu; \
    for min in 8.2.37 8.3.38 8.4.29 8.5.14 8.6.1; do \
      pkg="php${min%.*}-fpm"; \
      have="$(dpkg-query -W -f='${Version}' "$pkg")"; \
      dpkg --compare-versions "$have" ge "$min" \
        || { echo "${pkg} is ${have}, expected >= ${min}" >&2; exit 1; }; \
      echo "${pkg} ${have} OK (>= ${min})"; \
    done

# Supervisor konfigürasyonu ve Composer
COPY supervisor.d/ /etc/supervisor/conf.d/
# Composer 2.11.4 (2026-12-09) carries the security fixes of 2.11.2 to 2.11.4
# (GHSA-jhfp-4ppm-crmm, GHSA-w6hj-6587-3jh5, GHSA-374h-4mh9-7rpm, GHSA-9hpw-685q-356f).
# 2.10.x is affected and gets no fixes.
COPY --from=composer:2.11.4 /usr/bin/composer /usr/local/bin/composer

RUN ln -sf /usr/bin/python3 /usr/bin/python

# Django sites run as gunicorn programs from per-domain venvs (created from the panel).
# venv/pip + compiler and common client libs so mysqlclient, psycopg2, Pillow etc. build.
RUN apt-get update && apt-get install -y --no-install-recommends \
      python3-venv python3-pip python3-dev build-essential \
      libpq-dev default-libmysqlclient-dev libjpeg-dev zlib1g-dev libffi-dev libssl-dev \
    && rm -rf /var/lib/apt/lists/*

# uv (Python version + package manager for Django sites), checksum-pinned like Go/Node below.
# To bump: version + sha256 from https://github.com/astral-sh/uv/releases (uv-<arch>-unknown-linux-gnu.tar.gz.sha256).
# Python interpreters are NOT baked in: uv downloads them into <domain>/.python on demand, so an
# image rebuild never breaks a tenant's venv symlinks and tenants stay isolated.
ARG UV_VERSION=0.13.13
RUN set -eu; \
    case "$(dpkg --print-architecture)" in \
      amd64) arch=x86_64;  sha=f5721ccf97321af0b405ca7d615a830a332848e3dfb293bcd93e95c829ab37a9 ;; \
      arm64) arch=aarch64; sha=0fde2c32458c8679c6abfd391a99a3c313527d777859ac2331aa9882bff0aa9e ;; \
      *) echo "Unsupported architecture for uv" >&2; exit 1 ;; \
    esac; \
    curl -fsSLo /tmp/uv.tgz "https://github.com/astral-sh/uv/releases/download/${UV_VERSION}/uv-${arch}-unknown-linux-gnu.tar.gz"; \
    echo "${sha}  /tmp/uv.tgz" | sha256sum -c -; \
    tar -xzf /tmp/uv.tgz -C /usr/local/bin --strip-components=1 --no-same-owner; \
    rm /tmp/uv.tgz; \
    uv --version
ENV UV_NO_CACHE=0 UV_PYTHON_DOWNLOADS=automatic UV_LINK_MODE=copy

# Panel-owned, empty gunicorn config. Every Django program is started with
# `-c /etc/alphapanel/gunicorn.conf.py`, so the tenant-writable ./gunicorn.conf.py in the
# project directory is never auto-loaded. Must stay root:root 0644.
RUN install -d -m 0755 -o root -g root /etc/alphapanel \
 && printf '# Managed by AlphaPanel. Intentionally empty: all settings are passed on the command line.\n' > /etc/alphapanel/gunicorn.conf.py \
 && chown root:root /etc/alphapanel/gunicorn.conf.py \
 && chmod 0644 /etc/alphapanel/gunicorn.conf.py

# Install Go from the official binary, checksum-pinned. 1.26.12 is the 2026-12-08
# security release (six stdlib CVEs: CVE-2026-97044, -97047, -97048, -97049, -97050,
# -97053). To bump: version + sha256 from https://go.dev/dl/?mode=json.
ARG GO_VERSION=1.26.12
ARG GO_SHA256=625e6b3f7170876645a980a9c5813c1bba8b3182ba2d06f002b8dcbb599b9f1f
RUN curl -fsSLo /tmp/go.tar.gz https://go.dev/dl/go${GO_VERSION}.linux-amd64.tar.gz \
    && echo "${GO_SHA256}  /tmp/go.tar.gz" | sha256sum -c - \
    && tar -C /usr/local -xzf /tmp/go.tar.gz \
    && rm /tmp/go.tar.gz \
    && ln -s /usr/local/go/bin/go /usr/local/bin/go \
    && ln -s /usr/local/go/bin/gofmt /usr/local/bin/gofmt

ENV PATH=$PATH:/usr/local/go/bin

# Node.js 26 LTS from the official nodejs.org archive, checksum-pinned.
# Same block as frankenphp/Dockerfile (bump notes there); keep them identical.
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


RUN sed -i '/^\[supervisord\]/a user=root' /etc/supervisor/supervisord.conf

ENV APACHE_RUN_DIR=/run/apache2 \
    APACHE_LOCK_DIR=/var/lock/apache2 \
    APACHE_LOG_DIR=/var/log/apache2 \
    APACHE_PID_FILE=/run/apache2/apache2.pid

RUN npm install -g @anthropic-ai/claude-code @openai/codex

# Apache runtime dirs (systemd yok, elle oluştur)
RUN mkdir -p /run/apache2 /var/lock/apache2 /var/log/apache2 \
 && chown -R root:root /run/apache2 /var/lock/apache2 \
 && chmod 755 /run/apache2 /var/lock/apache2

RUN a2enmod ssl socache_shmcb proxy proxy_fcgi setenvif headers remoteip rewrite

COPY user-entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

WORKDIR /var/www/vhosts
EXPOSE 9000 80 443
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["supervisord", "-n"]
