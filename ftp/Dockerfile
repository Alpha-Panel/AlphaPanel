# ProFTPD for the `ftp` service, built from the upstream source.
#
# No stable distribution ships a fixed ProFTPD yet: Ubuntu 24.04 (1.3.8b, the
# package inside serversideup/proftpd:v1.0.2, last built 2025-01) and Debian
# bookworm/trixie are all still open to CVE-2026-143862 (authentication bypass in
# mod_auth, public exploit) and CVE-2026-145552..145555 / CVE-2026-149063.
# 1.3.9g (2026-12-16) is the first release with every fix.
#
# The image keeps what the service already relies on, so ftp-config/proftpd.conf
# and the compose block work unchanged: Ubuntu 24.04 with OpenSSL 3.0 and Oracle's
# libmysqlclient 8.0 (speaks caching_sha2_password to MySQL 9), mod_tls, mod_sql
# and mod_sql_mysql as DSOs for LoadModule, user proftpd_user, /var/ftp/ban.tab
# and `proftpd --nodaemon` as the command. Three deliberate differences:
#   - mod_ban is compiled in. As a DSO it needs symbols (tpl_*) that only end up
#     in the binary when memcache support is built, which this image leaves out.
#   - The run directory is /run/proftpd, so `ftpdctl` finds the ControlsSocket of
#     proftpd.conf without -s.
#   - mod_sftp serves SFTP on port 2222 for the same accounts. The entrypoint
#     creates the SSH host keys and passes `-D SFTP`, which switches on the
#     <IfDefine SFTP> blocks of proftpd.conf. An image from before mod_sftp does
#     not pass it, so it keeps serving FTP with the same file.

# Bump to rebuild both stages and pull Ubuntu's security updates (OpenSSL,
# libmysqlclient) into the image.
ARG PACKAGES_REFRESH=2026-12-22

FROM ubuntu:24.04 AS build

ARG PACKAGES_REFRESH
ARG PROFTPD_VERSION=1.3.9g
# Commit behind the v${PROFTPD_VERSION} tag. The clone is checked against it, so
# a moved tag fails the build. Bump both together.
ARG PROFTPD_COMMIT=d8176df984d2a6dbce8875bc4027de43b0ad2c39
ARG PROFTPD_REPO=https://github.com/proftpd/proftpd.git

RUN set -eux; \
    echo "packages as of ${PACKAGES_REFRESH}"; \
    apt-get update; \
    DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
      build-essential ca-certificates curl gettext git \
      libcap-dev libmysqlclient-dev libpam0g-dev libsodium-dev libssl-dev zlib1g-dev; \
    rm -rf /var/lib/apt/lists/*

RUN set -eux; \
    git clone --depth 1 --branch "v${PROFTPD_VERSION}" "${PROFTPD_REPO}" /usr/src/proftpd; \
    have="$(git -C /usr/src/proftpd rev-parse HEAD)"; \
    [ "${have}" = "${PROFTPD_COMMIT}" ] \
      || { echo "v${PROFTPD_VERSION} is ${have}, expected ${PROFTPD_COMMIT}" >&2; exit 1; }

# 1.3.9 only creates the first missing directory of a home path (CreateHome), the
# login then fails. The patch header has the details. `git apply` stops the build
# when the patch no longer fits, which is the cue to drop it.
COPY createhome-nested-dirs.patch stor-truncate.patch /usr/src/
RUN git -C /usr/src/proftpd apply --verbose /usr/src/createhome-nested-dirs.patch

# 1.3.9g does not truncate an existing file that is overwritten: the end of a
# longer old file stays behind the new content. Same rule: drop the patch when it
# no longer applies.
RUN git -C /usr/src/proftpd apply --verbose /usr/src/stor-truncate.patch

WORKDIR /usr/src/proftpd

# Ubuntu's own hardening flags (stack protector, FORTIFY_SOURCE, relro, bindnow).
# Static modules are ProFTPD's defaults plus mod_ban, mod_ctrls (ftpdctl),
# mod_lang (UTF8) and, picked up from the installed headers, mod_cap and
# mod_auth_pam.
RUN set -eux; \
    export DEB_BUILD_MAINT_OPTIONS="hardening=+all optimize=-lto"; \
    eval "$(dpkg-buildflags --export=sh)"; \
    install_user=root install_group=root ./configure \
      --prefix=/usr \
      --sysconfdir=/etc/proftpd \
      --localstatedir=/run/proftpd \
      --libexecdir=/usr/lib/proftpd \
      --with-includes=/usr/include/mysql \
      --enable-ctrls \
      --enable-dso \
      --enable-nls \
      --enable-openssl \
      --with-modules=mod_ban \
      --with-shared=mod_tls:mod_sql:mod_sql_mysql:mod_sftp; \
    make -j"$(nproc)"; \
    make DESTDIR=/out install; \
    # Not needed at run time: headers, man pages, the module build helper, the
    # perl tools for file-based auth and quotas, libtool archives, and the sample
    # config (the real one is bind-mounted).
    rm -rf /out/usr/include /out/usr/share/man /out/usr/lib/pkgconfig \
      /out/usr/bin/prxs /out/usr/bin/ftpasswd /out/usr/bin/ftpmail /out/usr/bin/ftpquota \
      /out/etc/proftpd/proftpd.conf; \
    find /out/usr/lib/proftpd -name '*.la' -delete -o -name '*.a' -delete

# Real uploads against the new binary: overwrite, resume, append, interruption. A
# release that damages files on upload has to fail here, not on the server.
COPY tests/upload-test.sh /usr/src/
RUN set -eu; \
    useradd --create-home --uid 1500 uploadtest; mkdir -m 755 /check; \
    printf 'uploadtest:%s:1500:1500::/home/uploadtest:/bin/bash\n' "$(openssl passwd -6 build)" > /check/passwd; \
    printf '%s\n' \
      'ServerName "build check"' \
      'Port 2121' \
      'UseIPv6 off' \
      'User nobody' \
      'Group nogroup' \
      'AuthOrder mod_auth_file.c' \
      'AuthUserFile /check/passwd' \
      'DefaultRoot ~' \
      'AllowOverwrite on' \
      'AllowStoreRestart on' \
      'PidFile /check/proftpd.pid' \
      'ScoreboardFile /check/scoreboard' \
      'WtmpLog off' \
      'ControlsEngine off' \
      'DelayEngine off' \
      > /check/check.conf; \
    chmod 600 /check/passwd /check/check.conf; \
    ./proftpd -c /check/check.conf; \
    UPLOAD_TEST_PASS=build bash /usr/src/upload-test.sh --require-resume ftp://127.0.0.1:2121 uploadtest; \
    kill "$(cat /check/proftpd.pid)"


FROM ubuntu:24.04

ARG PACKAGES_REFRESH
ARG PROFTPD_VERSION=1.3.9g

RUN set -eux; \
    echo "packages as of ${PACKAGES_REFRESH}"; \
    apt-get update; \
    DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
      libcap2 libmysqlclient21 libpam0g libsodium23 libssl3t64 openssh-client procps zlib1g; \
    rm -rf /var/lib/apt/lists/*; \
    # proftpd_user runs the daemon (User in proftpd.conf); ftp only exists so the
    # <Anonymous ~ftp> block that denies anonymous logins resolves.
    useradd --system --shell /bin/false proftpd_user; \
    useradd --system --gid nogroup --home-dir /srv/ftp --shell /usr/sbin/nologin ftp; \
    mkdir -p /srv/ftp /var/ftp /var/log/proftpd; \
    touch /var/ftp/ban.tab; \
    chown -R proftpd_user:nogroup /var/ftp

COPY --from=build /out/ /
COPY --chmod=755 docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh

# Fail the build, not the container start, if the binary is not the expected
# release or a module proftpd.conf needs is missing or cannot be loaded. The
# Ed25519 key only loads when mod_sftp was built with libsodium.
RUN set -eu; \
    proftpd -v | grep -F "${PROFTPD_VERSION}"; \
    proftpd -l | grep -F mod_ban.c; \
    ssh-keygen -q -t ed25519 -N '' -f /tmp/check_key; \
    printf '%s\n' \
      'ServerName "build check"' \
      'LoadModule mod_tls.c' \
      'LoadModule mod_sql.c' \
      'LoadModule mod_sql_mysql.c' \
      'SQLBackend mysql' \
      'SQLAuthTypes OpenSSL' \
      'BanEngine on' \
      'LoadModule mod_sftp.c' \
      '<VirtualHost 127.0.0.1>' \
      '  Port 2222' \
      '  SFTPEngine on' \
      '  SFTPHostKey /tmp/check_key' \
      '</VirtualHost>' \
      > /tmp/check.conf; \
    proftpd -t -c /tmp/check.conf; \
    rm /tmp/check.conf /tmp/check_key /tmp/check_key.pub

EXPOSE 21 2222

HEALTHCHECK --interval=30s --timeout=3s --start-period=5s --retries=3 \
  CMD pgrep -x proftpd >/dev/null || exit 1

ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["proftpd", "--nodaemon"]
