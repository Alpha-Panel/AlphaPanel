#!/usr/bin/env bash
# AlphaPanel-Docker Installer Bootstrap
# Start the Flask wizard, or use --restore inside an extracted installation.
set -euo pipefail

REPO_URL="${ALPHAPANEL_REPO_URL:-https://github.com/Alpha-Panel/AlphaPanel.git}"
INSTALL_DIR="${ALPHAPANEL_INSTALL_DIR:-/opt/alphapanel-docker}"
INSTALLER_PORT="${ALPHAPANEL_INSTALLER_PORT:-5000}"
MIN_DISK_GB="${ALPHAPANEL_MIN_DISK_GB:-50}"
MIN_COMPOSE="2.20.3"
MIN_PY_MAJOR=3
MIN_PY_MINOR=10

say()  { echo -e "\033[0;36m=>\033[0m $*"; }
ok()   { echo -e "  \033[0;32m✓\033[0m $*"; }
warn() { echo -e "  \033[0;33m!\033[0m $*" >&2; }
die()  { echo -e "\033[0;31m✗ ERROR:\033[0m $*" >&2; exit 1; }

semver_ge() {
    # returns 0 if $1 >= $2
    [ "$(printf '%s\n%s\n' "$2" "$1" | sort -V | head -1)" = "$2" ]
}

usage() {
    echo "Usage: sudo bash install.sh [--restore]"
    echo "  No arguments: start the web installer."
    echo "  --restore: git pull and start the existing installation next to this script."
}

MODE=install
case "$#:${1:-}" in
    0:) ;;
    1:--restore) MODE=restore ;;
    1:-h|1:--help) usage; exit 0 ;;
    *) usage >&2; exit 2 ;;
esac

[ "$(id -u)" -eq 0 ] || die "Run as root with sudo bash install.sh ${1:-}"

if [ "$MODE" = restore ]; then
    cd -- "$(dirname -- "${BASH_SOURCE[0]}")"
    INSTALL_DIR="$PWD"
    say "Checking restored installation at ${INSTALL_DIR}..."
    [ -d .git ] || die "Missing .git directory. Include the Git checkout in the archive."
    for file in docker-compose.yaml .env alpha-panel/web/httpdocs/.env mysql/data/ibdata1; do
        [ -f "$file" ] && [ -s "$file" ] || die "Missing or empty $file. Check the extracted archive."
    done
    for file in ftp-config/users.env secrets/cloudflare.ini frankenphp/php.ini; do
        [ -f "$file" ] || die "Missing bind-mounted file: $file. Check the extracted archive."
    done
    [ -d mysql/data/mysql ] || die "Missing MySQL system directory: mysql/data/mysql."
fi

# IG5 — warn if repo URL still points at the placeholder.
case "$MODE:$REPO_URL" in
    install:*YOUR_USERNAME*|install:*your-username*)
        die "ALPHAPANEL_REPO_URL still contains the YOUR_USERNAME placeholder. Set it to your real fork before running."
        ;;
esac

# IG3 — disk space sanity check.
TARGET_FOR_DF="$(dirname "${INSTALL_DIR}")"
if [ "$MODE" = restore ]; then
    TARGET_FOR_DF="$INSTALL_DIR"
fi
[ -d "$TARGET_FOR_DF" ] || TARGET_FOR_DF="/"
AVAIL_KB="$(df -Pk "$TARGET_FOR_DF" | awk 'NR==2 {print $4}')"
AVAIL_GB=$(( AVAIL_KB / 1024 / 1024 ))
if [ "${AVAIL_GB}" -lt "${MIN_DISK_GB}" ]; then
    die "Insufficient disk space at ${TARGET_FOR_DF}: ${AVAIL_GB}G available, ${MIN_DISK_GB}G required."
fi
ok "Disk space OK (${AVAIL_GB}G available at ${TARGET_FOR_DF})."

if [ ! -f /etc/os-release ]; then
    die "Cannot detect OS. /etc/os-release missing."
fi
# shellcheck source=/dev/null
. /etc/os-release
OS_ID="${ID:-unknown}"
say "Detected OS: ${PRETTY_NAME:-$OS_ID}"

case "$OS_ID" in
    ubuntu|debian)
        install_packages() { apt-get update -qq && apt-get install -y "$@" >/dev/null; }
        ;;
    centos|rhel|rocky|almalinux|fedora)
        install_packages() { dnf install -y "$@" >/dev/null; }
        ;;
    *)
        die "Unsupported OS: $OS_ID"
        ;;
esac

if [ "$MODE" = install ]; then
    say "Installing wizard prerequisites..."
    packages=(curl git python3 python3-pip openssl)
    case "$OS_ID" in ubuntu|debian) packages+=(python3-venv) ;; esac
    install_packages "${packages[@]}"
    ok "Prerequisites installed."

    # IG6 — re-verify CLI tools after package install (defensive).
    for tool in curl git python3 openssl; do
        command -v "$tool" >/dev/null 2>&1 || die "Required tool '$tool' not on PATH after install."
    done

    # IG4 — Python 3.10+ check.
    PY_VER="$(python3 -c 'import sys; print(f"{sys.version_info[0]}.{sys.version_info[1]}")')"
    PY_MAJOR="${PY_VER%%.*}"
    PY_MINOR="${PY_VER##*.}"
    if [ "$PY_MAJOR" -lt "$MIN_PY_MAJOR" ] || { [ "$PY_MAJOR" -eq "$MIN_PY_MAJOR" ] && [ "$PY_MINOR" -lt "$MIN_PY_MINOR" ]; }; then
        die "Python ${MIN_PY_MAJOR}.${MIN_PY_MINOR}+ required (installer uses type hints). Found: ${PY_VER}."
    fi
    ok "Python ${PY_VER} OK."
elif ! command -v git >/dev/null 2>&1; then
    say "Installing Git..."
    install_packages git ca-certificates
fi

if ! command -v docker >/dev/null 2>&1; then
    say "Installing Docker via get.docker.com..."
    command -v curl >/dev/null 2>&1 || install_packages curl ca-certificates
    curl -fsSL https://get.docker.com | sh
    systemctl enable --now docker
    ok "Docker installed."
else
    ok "Docker already installed: $(docker --version)"
    if [ "$MODE" = restore ]; then
        systemctl enable --now docker
    fi
fi

# DG2 — log rotation defaults so json-file logs don't grow unbounded.
DOCKER_DAEMON_JSON="/etc/docker/daemon.json"
if [ ! -f "$DOCKER_DAEMON_JSON" ]; then
    say "Writing Docker daemon log rotation defaults..."
    mkdir -p /etc/docker
    cat > "$DOCKER_DAEMON_JSON" <<'EOF'
{
  "live-restore": true,
  "userland-proxy": false,
  "log-driver": "json-file",
  "log-opts": {
    "max-size": "10m",
    "max-file": "3"
  }
}
EOF
    if ! systemctl restart docker; then
        [ "$MODE" = install ] || die "Docker restart failed. Check systemctl status docker."
        warn "Docker restart failed — apply daemon.json manually."
    fi
    ok "Docker daemon.json log rotation configured."
else
    ok "Docker daemon.json already present (not overwritten)."
fi

# IG2 — wait for the Docker daemon to actually accept connections before probing version.
say "Waiting for Docker daemon..."
for _ in $(seq 1 30); do
    if docker ps >/dev/null 2>&1; then
        break
    fi
    sleep 1
done
docker ps >/dev/null 2>&1 || die "Docker daemon failed to become ready within 30s."
ok "Docker daemon ready."

# IG1 — Compose plugin + version ≥ 2.20.3 (required for `include:`).
if ! docker compose version >/dev/null 2>&1; then
    [ "$MODE" = restore ] || die "Docker Compose plugin missing. Install: https://docs.docker.com/compose/install/"
    say "Installing Docker Compose plugin..."
    install_packages docker-compose-plugin
fi
COMPOSE_VERSION="$(docker compose version --short 2>/dev/null || true)"
COMPOSE_VERSION="${COMPOSE_VERSION#v}"
if [ -z "$COMPOSE_VERSION" ]; then
    die "Could not read Docker Compose version."
fi
if ! semver_ge "$COMPOSE_VERSION" "$MIN_COMPOSE"; then
    die "Docker Compose ${MIN_COMPOSE}+ required (for include:). Current: ${COMPOSE_VERSION}."
fi
ok "Docker Compose ${COMPOSE_VERSION} OK."

say "Cloning/updating repo at ${INSTALL_DIR}..."
if [ -d "${INSTALL_DIR}/.git" ]; then
    git -C "${INSTALL_DIR}" pull --ff-only
elif [ -d "${INSTALL_DIR}" ] && [ -n "$(ls -A "${INSTALL_DIR}" 2>/dev/null || true)" ]; then
    # IG7 — directory exists but is not a git checkout. Bail instead of corrupting state.
    die "${INSTALL_DIR} exists and is not empty but is not a git checkout. Remove it or pick another ALPHAPANEL_INSTALL_DIR."
else
    git clone "${REPO_URL}" "${INSTALL_DIR}"
fi
cd "${INSTALL_DIR}"
ok "Repo ready."

# A pull can introduce new PHP bind mounts. Keep existing tuning intact.
say "Materializing stub files (php.ini, supervisor confs)..."
for stub in frankenphp/php.ini.stub php-code-server/*/php.ini.stub php-code-server/supervisor.d/php-fpm-*.conf.stub; do
    target="${stub%.stub}"
    if [ -f "$stub" ] && [ ! -e "$target" ]; then
        cp "$stub" "$target"
    fi
done
ok "Stub files materialized."

if [ "$MODE" = restore ]; then
    docker compose config --quiet

    # The postgres service mounts ./postgres at /var/lib/postgresql.
    # Refuse to initialize an empty cluster next to data from a different major.
    pg_image="$(docker compose config --images postgres)"
    [[ "$pg_image" =~ :([0-9]+)- ]] || die "Cannot determine PostgreSQL major version from $pg_image."
    pg_major="${BASH_REMATCH[1]}"
    pg_data=postgres/data
    if (( pg_major >= 18 )); then
        pg_data="postgres/$pg_major/docker"
    fi
    if [ ! -f "$pg_data/PG_VERSION" ] || [ "$(<"$pg_data/PG_VERSION")" != "$pg_major" ]; then
        die "Expected PostgreSQL $pg_major data at $pg_data. Check the archive, POSTGRESQL_VERSION and the postgres mount."
    fi

    # This host directory is outside the project archive. Preserve existing backups.
    if [ ! -d /root/backup ]; then
        install -d -m 0770 -o 1000 -g 1000 /root/backup
    fi

    # Match the wizard's build step, including the shared FrankenPHP image.
    say "Building and starting restored services..."
    exec docker compose up -d --build
fi

say "Creating installer virtualenv..."
if [ ! -x ".installer-venv/bin/python" ]; then
    python3 -m venv .installer-venv
fi
.installer-venv/bin/pip install --quiet --upgrade pip
.installer-venv/bin/pip install --quiet -r installer/requirements.txt
ok "Virtualenv ready."

if [ ! -f "${INSTALL_DIR}/external-services/local-services.yaml" ]; then
    say "Creating external-services/local-services.yaml..."
    printf '# Local extra services (git-ignored). Add your own compose services here.\n' \
        > "${INSTALL_DIR}/external-services/local-services.yaml"
    ok "external-services/local-services.yaml created."
fi

if [ ! -f "${INSTALL_DIR}/ftp-config/users.env" ]; then
    say "Creating ftp-config/users.env..."
    printf 'USERS=""\n' > "${INSTALL_DIR}/ftp-config/users.env"
    ok "ftp-config/users.env created."
fi

say "Preparing data directories and permissions..."
# n8n runs as the unprivileged `node` user (UID/GID 1000) inside the container.
# Its bind-mounted dirs must be owned by 1000:1000, otherwise n8n cannot create
# /home/node/.n8n ("mkdir: permission denied") and the container crash-loops.
# deploy_cache and the backup target share the same UID for the same reason.
# pgAdmin4 runs as UID/GID 5050 inside the container; its data dir must match.
mkdir -p \
    "${INSTALL_DIR}/n8n/data" \
    "${INSTALL_DIR}/n8n/files" \
    "${INSTALL_DIR}/deploy_cache" \
    "${INSTALL_DIR}/pgadmin/data" \
    /root/backup
if [ "$(id -u)" = "0" ]; then
    chmod -R u+rwX,g+rwX "${INSTALL_DIR}/n8n" "${INSTALL_DIR}/deploy_cache" /root/backup
    chown -R 1000:1000  "${INSTALL_DIR}/n8n" "${INSTALL_DIR}/deploy_cache" /root/backup
    chown -R 5050:5050  "${INSTALL_DIR}/pgadmin/data"
    ok "Data directories ready (owned by 1000:1000 / pgadmin 5050:5050)."
else
    warn "Not root — skipped chown. Run: sudo chown -R 1000:1000 n8n deploy_cache /root/backup && sudo chown -R 5050:5050 pgadmin/data"
fi

# The installer is a plain Python process. The `git pull` above changes files on disk,
# but a running instance keeps the old modules in memory — and the browser's "Reload
# and resume" only reloads the page, not the server. It also still holds the port, so a
# new instance could not bind anyway. Re-running this script must take over.
installer_pids() { pgrep -f 'installer\.app' 2>/dev/null || true; }
stale="$(installer_pids)"
if [ -n "${stale}" ]; then
    say "Stopping previous installer process to load the current code..."
    kill ${stale} 2>/dev/null || true
    for _ in $(seq 1 10); do
        [ -z "$(installer_pids)" ] && break
        sleep 1
    done
    remaining="$(installer_pids)"
    [ -n "${remaining}" ] && kill -9 ${remaining} 2>/dev/null || true
    ok "Previous installer stopped."
fi

HOST_IP=$(ip route get 1.1.1.1 2>/dev/null \
    | awk '/src/ {for(i=1;i<=NF;i++) if($i=="src") print $(i+1); exit}' \
    || echo "localhost")

echo ""
echo "─────────────────────────────────────────────"
echo "  Installer running at:"
echo "    http://${HOST_IP:-localhost}:${INSTALLER_PORT}"
echo ""
echo "  Open the URL in your browser to continue."
echo "  A previous run is resumed automatically."
echo ""
echo "  After pulling new code, re-run this script — the browser's"
echo "  \"Reload and resume\" restarts the page, not the installer."
echo "─────────────────────────────────────────────"
echo ""

export ALPHAPANEL_PROJECT_DIR="${INSTALL_DIR}"
export ALPHAPANEL_INSTALLER_PORT="${INSTALLER_PORT}"
exec .installer-venv/bin/python -m installer.app
