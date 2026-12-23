#!/usr/bin/env bash
#
# Upgrade of an installed panel to release 1.8.3.
#
# Release 1.8.3 needs more than new code and new images, and in a fixed order:
#
#   - Vaultwarden 1.38 and n8n 2.50 migrate their database on first start, and
#     going back needs the database as it was. Both are dumped before the
#     containers are recreated.
#   - Portainer and its agent share PORTAINER_AGENT_SECRET, which has to be in
#     .env before they start.
#   - docker-socket-proxy no longer listens on TCP. A Portainer environment that
#     points at tcp://docker-socket-proxy:2375 has to be moved to the socket.
#   - MySQL grants are rewritten so that a database name is not read as a pattern.
#   - The panel refuses some settings it used to accept. panel:apply must not
#     rewrite the site and PHP-FPM files while such settings are stored.
#
# This script runs that sequence on a server where the files of the release are
# already in place (git pull, or uploaded). Use it in place of the panel's own
# updater for this release.
#
#   bash scripts/upgrade/2026-12-23-release-1.8.3.sh --check   # look, change nothing
#   bash scripts/upgrade/2026-12-23-release-1.8.3.sh           # upgrade
#
# Steps of the upgrade:
#
#   1. Checks. It stops before anything is changed if the containers were
#      created from another directory, if Caddy uses the Cloudflare token that
#      the frankenphp service no longer receives, if a customised
#      TRUSTED_PROXIES would stop working unnoticed, or if a database that is to
#      be dumped cannot be read.
#   2. Adds PORTAINER_AGENT_SECRET to .env if it is missing.
#   3. Builds the images and pulls the new ones. Everything keeps running
#      meanwhile.
#   4. Dumps the Vaultwarden and n8n databases to upgrade-backups/1.8.3/, unless
#      the new versions already run.
#   5. Panel in maintenance mode, then the commands of the panel's updater:
#      composer install, migrate, frontend build, caches.
#   6. docker compose up -d. Sites do not answer while frankenphp and
#      php-code-server restart. Maintenance mode off.
#   7. panel:portainer-socket and panel:mysql-exact-grants.
#   8. panel:preflight, and panel:apply only if it lists nothing.
#   9. Reads the start-up log of frankenphp and php-code-server for accounts,
#      programs and PHP-FPM pools that the new entrypoints left out.
#
# It ends with the list of what needs your attention and exits non-zero if
# there is any. After correcting what panel:preflight listed, run
#
#   bash scripts/upgrade/2026-12-23-release-1.8.3.sh --finish
#
# which repeats steps 7 to 9 only.
#
# Options:
#   --check      Run the checks, panel:preflight and the dry run of
#                panel:mysql-exact-grants, change nothing.
#   --finish     Steps 7 to 9 only, for containers that are already upgraded.
#   --yes        Do not ask before starting.
#   --no-dumps   Do not dump the two databases (you have your own backup).
#
# Safe to repeat: nothing here drops, truncates or deletes data, and containers
# that did not change are left alone. A repeated run still runs the panel steps
# in maintenance mode again, and panel:apply restarts frankenphp once. The dumps,
# a copy of .env as it was and the log of every run stay in
# upgrade-backups/1.8.3/, which only its owner can read.
#
set -euo pipefail
umask 077

RELEASE="1.8.3"
PANEL="alpha_panel_web"
PANEL_ENV="alpha-panel/web/httpdocs/.env"
BACKUP_DIR="upgrade-backups/$RELEASE"
STAMP="$(date +%Y%m%d-%H%M%S)"
SELF="bash scripts/upgrade/$(basename "$0")"

CHECK_ONLY=0
FINISH_ONLY=0
ASSUME_YES=0
TAKE_DUMPS=1
MAINTENANCE=0
ATTENTION=()
PROXY_NOTE=""

say()  { printf '==> %s\n' "$*"; }
info() { printf '    %s\n' "$@"; }
die()  {
    printf 'error: %s\n' "$1" >&2
    shift
    [ "$#" -eq 0 ] || printf '%s\n' "$@" | sed 's/^/       /' >&2
    exit 1
}
attention() {
    ATTENTION+=("$1")
    printf '!!  %s\n' "$1"
}

usage() {
    awk 'NR > 1 && /^#/ { sub(/^# ?/, ""); print; next } NR > 1 { exit }' "$0"
}

read_env() {
    # KEY=value from a dotenv file, without surrounding quotes. Last wins.
    tr -d '\r' < "$1" | sed -n -E "s/^$2=[\"']?([^\"']*)[\"']?\$/\1/p" | tail -n1
}

# The way the panel's updater runs commands: as root in the panel container.
in_panel() { docker exec -u root "$PANEL" "$@"; }
artisan()  { in_panel php artisan "$@"; }

# wait_until <seconds> <command...>: true as soon as the command succeeds.
wait_until() {
    local deadline=$(( SECONDS + $1 ))
    shift
    until "$@" >/dev/null 2>&1; do
        [ "$SECONDS" -lt "$deadline" ] || return 1
        sleep 3
    done
}

# True once the entrypoint of a container has handed over to its service: the
# command line of process 1 no longer names the entrypoint script. Gives up
# after ten minutes, or after 30 seconds in which the container is not up.
wait_started() {
    local container="$1" deadline=$(( SECONDS + 600 )) away=0
    until docker exec "$container" sh -c \
        'c="$(tr "\0" " " < /proc/1/cmdline)" && [ -n "$c" ] && case "$c" in *entrypoint*) exit 1 ;; esac' 2>/dev/null; do
        if [ "$(docker inspect -f '{{.State.Status}}' "$container" 2>/dev/null || true)" = "running" ]; then
            away=0
        else
            away=$(( away + 1 ))
        fi
        if [ "$away" -ge 10 ] || [ "$SECONDS" -ge "$deadline" ]; then
            return 1
        fi
        sleep 3
    done
}

# --- Checks ------------------------------------------------------------------

check_release() {
    local file
    for file in docker-compose.yaml .env "$PANEL_ENV" alpha-panel/web/httpdocs/artisan; do
        [ -f "$file" ] || die "$file not found: the script has to stay in scripts/upgrade/ of the installation"
    done

    if ! grep -q 'alphapanel_docker_api' docker-compose.yaml \
        || [ ! -f alpha-panel/web/httpdocs/app/Console/Commands/PanelPreflightCommand.php ]; then
        die "the files here are not release $RELEASE yet: pull or upload the release first"
    fi
}

# Compose resolves ./vhosts, ./mysql/data and every other bind mount against the
# directory it is started from. Started from a different one it would recreate
# the containers on other directories, so the directory recorded on the running
# containers is the only one this script works from.
check_stack() {
    docker info >/dev/null 2>&1 || die "cannot talk to Docker: run this as root or as a member of the docker group"
    docker compose version >/dev/null 2>&1 || die "the Docker Compose plugin (docker compose) is not installed"

    [ "$(docker inspect -f '{{.State.Running}}' "$PANEL" 2>/dev/null || true)" = "true" ] \
        || die "the $PANEL container is not running: this script upgrades a running installation"

    local here project created_from dir advice
    here="$(pwd -P)"
    project="$(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$PANEL")"
    [ -n "$project" ] || die "$PANEL was not created by Docker Compose, so this script cannot tell which project it belongs to"

    # The most used spelling first. Several spellings of this directory (a
    # symlink) are fine, another directory is not.
    created_from="$(docker ps -a --filter "label=com.docker.compose.project=$project" \
        --format '{{.Label "com.docker.compose.project.working_dir"}}' | sort | uniq -c | sort -rn | sed -E 's/^ *[0-9]+ //')"
    while IFS= read -r dir; do
        if [ -n "$dir" ] && [ "$(cd "$dir" 2>/dev/null && pwd -P)" = "$here" ]; then
            continue
        fi
        if printf '%s\n' "$created_from" | grep -qx '/project'; then
            advice="/project is where the panel's update agent sees the installation: the containers
it recreated mount directories below /project of this host, not this installation.
Look at their mounts before anything else (docker inspect mysql)."
        else
            advice="Compose started here would recreate them on other directories.
Run the script from the installation the containers belong to."
        fi
        die "the containers of project '$project' were created from:" \
            "    ${created_from//$'\n'/$'\n'    }" \
            "and this script is in $here." \
            "$advice"
    done <<< "$created_from"

    # The same directory, spelled the way Compose recorded it, and the project
    # name the containers carry (the update agent resolves it the same way).
    cd "$(head -n1 <<< "$created_from")"
    export COMPOSE_PROJECT_NAME="$project"

    docker compose config --quiet \
        || die "docker-compose.yaml does not render with this .env (message above)"
}

# The frankenphp service no longer receives CF_API_TOKEN, because site code runs
# in that container. Caddy needs it there only if its own configuration asks
# Cloudflare for certificates.
check_cloudflare_token() {
    local uses
    uses="$(grep -rnE 'CF_API_TOKEN|dns[[:space:]]+cloudflare|acme_dns' frankenphp/Caddyfile frankenphp/sites-enabled 2>/dev/null \
        | grep -vE '^[^:]+:[0-9]+:[[:space:]]*#' | cut -d: -f1,2 || true)"
    [ -n "$uses" ] || return 0

    if docker compose config | awk '
            /^[^ ]/   { service = "" }
            /^  [^ ]/ { service = $1 }
            service == "frankenphp:" && /^      CF_API_TOKEN: / && $2 != "\"\"" { found = 1 }
            END { exit !found }'; then
        return 0
    fi

    die "Caddy's configuration uses the Cloudflare token, which the frankenphp service no longer receives:" \
        "    ${uses//$'\n'/$'\n'    }" \
        "If Caddy has to keep it, put this line back under 'environment:' of the frankenphp service" \
        "in docker-compose.yaml, then run the script again:" \
        "    CF_API_TOKEN: \${CF_API_TOKEN}"
}

# The panel reads PANEL_TRUSTED_PROXIES now and trusts no proxy without it. The
# old TRUSTED_PROXIES shipped as "*", which says nothing about this server; any
# other value was set by someone who has a proxy in front of the panel.
check_trusted_proxies() {
    grep -qE '^PANEL_TRUSTED_PROXIES=' "$PANEL_ENV" && return 0

    local old
    old="$(read_env "$PANEL_ENV" TRUSTED_PROXIES)"
    case "$old" in
        '' | '*')
            PROXY_NOTE="If the panel is reached through a reverse proxy or a CDN, set PANEL_TRUSTED_PROXIES in $PANEL_ENV (no proxy is trusted by default now), then: docker exec -u root $PANEL php artisan optimize"
            ;;
        *)
            die "$PANEL_ENV has TRUSTED_PROXIES=$old, which the panel no longer reads." \
                "Still behind that proxy: add the line PANEL_TRUSTED_PROXIES=$old to the file." \
                "Reached directly:        add the line PANEL_TRUSTED_PROXIES= (empty)." \
                "Then run the script again."
            ;;
    esac
}

# A dump is of use only if it is taken while the old version still runs: a
# database is dumped on every run until its service runs the new version, each
# time to a new file. Sets VW_PLAN to "dump" or to the reason why none is taken.
plan_vaultwarden_dump() {
    local want have host
    VW_DUMP="$BACKUP_DIR/vaultwarden-before-$RELEASE-$STAMP.sql"
    VW_DB="$(read_env .env VAULTWARDEN_DB_NAME)"

    if [ "$TAKE_DUMPS" = 0 ]; then VW_PLAN="no dump (--no-dumps)"; return 0; fi
    if [ -z "$VW_DB" ]; then VW_PLAN="no dump, VAULTWARDEN_DB_NAME is not set in .env"; return 0; fi

    want="$(docker compose config --images | grep -m1 '^vaultwarden/server:' || true)"
    have="$(docker inspect -f '{{.Config.Image}}' password 2>/dev/null || true)"
    if [ -n "$want" ] && [ "$have" = "$want" ]; then
        VW_PLAN="no dump, Vaultwarden already runs $want"
        return 0
    fi

    host="$(read_env .env VAULTWARDEN_DB_HOST)"
    case "$host" in
        mysql | mysql:3306) ;;
        *)
            VW_PLAN="NOT DUMPED: it is on '$host', not in the mysql container of this stack. Dump it yourself first."
            return 0
            ;;
    esac

    docker exec mysql sh -c 'exec mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -N -e "SELECT 1" "$1"' sh "$VW_DB" >/dev/null 2>&1 \
        || die "cannot read the Vaultwarden database '$VW_DB' as root in the mysql container" \
            "(with the MYSQL_ROOT_PASSWORD the container was started with)." \
            "Check that the container runs and that the database exists," \
            "or pass --no-dumps if you have your own backup."
    VW_PLAN="dump"
}

# Sets N8N_PLAN the same way. The n8n image carries its version as a label,
# which the container keeps whether it runs or not.
plan_n8n_dump() {
    local want have container
    N8N_DUMP="$BACKUP_DIR/n8n-before-$RELEASE-$STAMP.sql"

    if [ "$TAKE_DUMPS" = 0 ]; then N8N_PLAN="no dump (--no-dumps)"; return 0; fi

    want="$(sed -n -E 's/^FROM n8nio\/n8n:([0-9][0-9.]*).*/\1/p' n8n/Dockerfile | head -n1)"
    container="$(docker compose ps -a -q n8n 2>/dev/null | head -n1)"
    have=""
    if [ -n "$container" ]; then
        have="$(docker inspect -f '{{index .Config.Labels "org.opencontainers.image.version"}}' "$container" 2>/dev/null || true)"
    fi
    if [ -n "$want" ] && [ "$have" = "$want" ]; then
        N8N_PLAN="no dump, n8n already runs $want"
        return 0
    fi

    docker exec postgres sh -c 'exec psql -U "$POSTGRES_USER" -d n8n -Atc "SELECT 1"' >/dev/null 2>&1 \
        || die "cannot read the n8n database in the postgres container." \
            "Check that the container runs (docker compose up -d postgres)," \
            "or pass --no-dumps if you have your own backup."
    N8N_PLAN="dump"
}

show_plan() {
    say "Release $RELEASE on ${HOSTNAME:-this server}, installation in $PWD"
    if [ -n "$(read_env .env PORTAINER_AGENT_SECRET)" ]; then
        info "PORTAINER_AGENT_SECRET: already in .env"
    else
        info "PORTAINER_AGENT_SECRET: will be generated and added to .env"
    fi
    if [ "$VW_PLAN" = "dump" ]; then
        info "Vaultwarden database '$VW_DB': will be dumped to $VW_DUMP"
    else
        info "Vaultwarden database: $VW_PLAN"
    fi
    if [ "$N8N_PLAN" = "dump" ]; then
        info "n8n database: will be dumped to $N8N_DUMP"
    else
        info "n8n database: $N8N_PLAN"
    fi
    [ -z "$PROXY_NOTE" ] || info "Note: $PROXY_NOTE"
}

# For --check: the same list the upgrade stops on in step 8, before anything is
# upgraded. The command only reads.
preview_preflight() {
    local out
    say "panel:preflight"
    if out="$(artisan panel:preflight 2>&1)"; then
        printf '%s\n' "$out"
    elif printf '%s\n' "$out" | grep -q 'need attention'; then
        printf '%s\n' "$out"
        info "The upgrade does not run panel:apply while this list is not empty." \
            "The settings can be corrected in the panel before or after the upgrade."
    else
        printf '%s\n' "$out" | tail -n 5
        info "It does not run with what the panel container has now. The upgrade runs it in step 8."
    fi
}

# For --check: the grants that step 7 will replace. The dry run only reads.
preview_grants() {
    local out
    say "panel:mysql-exact-grants --dry-run"
    if out="$(artisan panel:mysql-exact-grants --dry-run 2>&1)" \
        || printf '%s\n' "$out" | grep -q 'grant(s) to replace'; then
        printf '%s\n' "$out"
    else
        printf '%s\n' "$out" | tail -n 5
        info "It does not run with what the panel container has now. The upgrade runs the command in step 7."
    fi
}

confirm() {
    [ "$ASSUME_YES" = 0 ] || return 0
    [ -t 0 ] || die "not started: there is no terminal to ask on. Pass --yes to run without the question."

    local answer
    info "The upgrade builds and pulls the images, takes the dumps, updates the panel in maintenance" \
        "mode and recreates the containers that changed. Sites do not answer while frankenphp" \
        "and php-code-server restart."
    read -r -p "Start the upgrade? [y/N] " answer
    case "$answer" in
        y | Y | yes | YES) ;;
        *) say "Not started. Nothing was changed."; exit 1 ;;
    esac
}

# --- Upgrade -----------------------------------------------------------------

add_agent_secret() {
    if [ -n "$(read_env .env PORTAINER_AGENT_SECRET)" ]; then
        return 0
    fi

    local secret
    secret="$(openssl rand -hex 32 2>/dev/null || head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"
    [ "${#secret}" -eq 64 ] || die "could not generate PORTAINER_AGENT_SECRET (neither openssl nor /dev/urandom worked)"

    [ -e "$BACKUP_DIR/env-before-$RELEASE" ] || cp -p .env "$BACKUP_DIR/env-before-$RELEASE"
    chmod 600 "$BACKUP_DIR/env-before-$RELEASE"

    # Hex only, so it is safe to drop straight into sed.
    if grep -qE '^PORTAINER_AGENT_SECRET=' .env; then
        sed -i -E "s|^PORTAINER_AGENT_SECRET=.*\$|PORTAINER_AGENT_SECRET=${secret}|" .env
    else
        printf '\nPORTAINER_AGENT_SECRET=%s\n' "$secret" >> .env
    fi
    say "added PORTAINER_AGENT_SECRET to .env (the file as it was: $BACKUP_DIR/env-before-$RELEASE)"
}

# What "docker compose up -d" would pull, pulled while everything still runs: a
# registry that does not answer stops the upgrade here, not in maintenance mode.
pull_missing_images() {
    local image
    say "pulling the images that are not on this server yet"
    while IFS= read -r image; do
        [ -n "$image" ] || continue
        docker image inspect "$image" >/dev/null 2>&1 && continue
        docker pull "$image" < /dev/null \
            || die "could not pull $image (message above). No container was touched: run the script again later."
    done < <(docker compose config --images | sort -u)
}

# A dump is written under another name first: a file with the final name is
# always a complete dump.
take_dumps() {
    if [ "$VW_PLAN" = "dump" ]; then
        say "dumping the Vaultwarden database '$VW_DB' to $VW_DUMP"
        # --set-gtid-purged=OFF: the dump is for this server, which would refuse
        # the GTID set of its own history.
        if docker exec mysql sh -c 'exec mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --set-gtid-purged=OFF "$1"' sh "$VW_DB" > "$VW_DUMP.partial" \
            && tail -n 3 "$VW_DUMP.partial" | grep -q 'Dump completed'; then
            mv "$VW_DUMP.partial" "$VW_DUMP"
        else
            rm -f "$VW_DUMP.partial"
            die "the Vaultwarden dump failed (message above). No container was touched."
        fi
    fi

    if [ "$N8N_PLAN" = "dump" ]; then
        say "dumping the n8n database to $N8N_DUMP"
        if docker exec postgres sh -c 'exec pg_dump -U "$POSTGRES_USER" n8n' > "$N8N_DUMP.partial" \
            && tail -n 10 "$N8N_DUMP.partial" | grep -q 'PostgreSQL database dump complete'; then
            mv "$N8N_DUMP.partial" "$N8N_DUMP"
        else
            rm -f "$N8N_DUMP.partial"
            die "the n8n dump failed (message above). No container was touched."
        fi
    fi
}

# The updater brings the panel back when one of its steps fails; so does this.
leave_maintenance_mode() {
    if [ "$MAINTENANCE" = 1 ]; then
        printf '\n'
        say "stopped before the upgrade was complete: taking the panel out of maintenance mode"
        artisan up || info "That failed. Once the panel container runs: docker exec -u root $PANEL php artisan up"
        info "Correct what is reported above and run the script again. Repeating it is safe."
    fi
}

update_panel() {
    say "panel: maintenance mode"
    MAINTENANCE=1
    artisan down --retry=60 || info "Maintenance mode could not be enabled, continuing as the panel's updater does."

    say "panel: composer install"
    in_panel composer install --no-dev --optimize-autoloader --no-interaction \
        || die "composer install failed (message above)."

    say "panel: database migrations"
    artisan migrate --force || die "php artisan migrate failed (message above)."

    say "panel: frontend build"
    in_panel bash -c 'npm ci && npm run build' || die "the frontend build failed (message above)."

    say "panel: caches"
    artisan optimize:clear || attention "php artisan optimize:clear failed (message above)."
    artisan optimize || attention "php artisan optimize failed (message above): the panel runs without its caches."
}

recreate_containers() {
    say "docker compose up -d (sites do not answer while frankenphp and php-code-server restart)"
    docker compose up -d \
        || die "docker compose up -d failed (message above). Containers it had not reached yet are unchanged."

    say "waiting for the panel container"
    if ! wait_started "$PANEL" || ! wait_until 120 in_panel supervisorctl pid; then
        die "$PANEL did not come up (docker logs $PANEL)."
    fi
    in_panel supervisorctl restart all \
        || attention "supervisorctl restart all reported an error in $PANEL (message above)."

    artisan up || die "php artisan up failed (message above)."
    MAINTENANCE=0
    say "panel: maintenance mode off"
}

# --- Steps 7 to 9 ------------------------------------------------------------

move_portainer_environment() {
    local out deadline=$(( SECONDS + 120 ))
    say "panel:portainer-socket"

    # Portainer needs a moment after it was recreated. Only the first request
    # of the command is repeated: until Portainer answers it, nothing changed.
    until out="$(artisan panel:portainer-socket 2>&1)"; do
        if [[ "$out" == *"did not answer"* ]] && [ "$SECONDS" -lt "$deadline" ]; then
            sleep 5
            continue
        fi
        printf '%s\n' "$out"
        attention "panel:portainer-socket failed (message above). What the panel does through Portainer may not work until it succeeds: docker exec -u root $PANEL php artisan panel:portainer-socket"
        return 0
    done
    printf '%s\n' "$out"
}

check_docker_access() {
    local out
    if out="$(in_panel docker version --format '{{.Server.Version}}' 2>&1)"; then
        info "The panel reaches Docker $out through the socket of docker-socket-proxy."
    else
        attention "The panel container does not reach Docker through /run/docker-api/docker.sock: ${out%%$'\n'*}"
    fi

    # 127.0.0.11 is the resolver Docker puts into every container.
    if out="$(docker exec docker-socket-proxy netstat -ltn 2>&1)"; then
        if printf '%s\n' "$out" | grep LISTEN | grep -qv '127\.0\.0\.11:'; then
            attention "docker-socket-proxy still listens on TCP (docker exec docker-socket-proxy netstat -ltn): any container on vhost_network reaches the Docker API there."
        else
            info "docker-socket-proxy has no TCP listener."
        fi
    else
        attention "Could not list the listeners of docker-socket-proxy: ${out%%$'\n'*}"
    fi
}

# What the entrypoints of the new images leave out is only written to the log
# of the container, at its start.
check_startup_logs() {
    local container left_out
    say "start-up log of frankenphp and php-code-server"
    left_out="$(for container in frankenphp php-code-server; do
        docker logs --since "$(docker inspect -f '{{.State.StartedAt}}' "$container")" "$container" 2>&1 \
            | head -n 5000 \
            | grep -E '^(FrankenPHP|users\.env): skipping |^supervisor: .* set aside|^DISABLED |^Could not set .* aside|^PHP-FPM .* still refuses' \
            | sed "s/^/$container: /" || true
    done)"

    if [ -z "$left_out" ]; then
        info "Nothing was left out."
        return 0
    fi
    printf '%s\n' "$left_out"
    attention "The new entrypoints left out the accounts, programs or PHP-FPM pools listed above. Their sites are affected until the cause named in each line is corrected."
}

finish() {
    local container
    say "waiting until frankenphp and php-code-server have started"
    for container in frankenphp php-code-server; do
        wait_started "$container" \
            || die "$container has not finished starting (docker logs $container). When it is up: $SELF --finish"
    done

    move_portainer_environment
    check_docker_access

    say "panel:mysql-exact-grants"
    artisan panel:mysql-exact-grants \
        || attention "panel:mysql-exact-grants could not rewrite every grant (message above). To repeat: docker exec -u root $PANEL php artisan panel:mysql-exact-grants"

    say "panel:preflight"
    if artisan panel:preflight; then
        say "panel:apply"
        artisan panel:apply \
            || attention "panel:apply reported errors (message above). After correcting them: $SELF --finish"
    else
        attention "panel:preflight lists stored settings that the new rules refuse (table above), so panel:apply was NOT run. Correct them in the panel, then: $SELF --finish"
    fi

    check_startup_logs
    report
}

report() {
    local item number=1
    printf '\n'
    if [ "${#ATTENTION[@]}" -eq 0 ]; then
        say "Release $RELEASE is applied. Nothing needs your attention."
    else
        say "Release $RELEASE is applied, and ${#ATTENTION[@]} point(s) need your attention:"
        for item in "${ATTENTION[@]}"; do
            info "$number. $item"
            number=$(( number + 1 ))
        done
    fi

    [ -z "$PROXY_NOTE" ] || info "Note: $PROXY_NOTE"
    if [ -e "$BACKUP_DIR/env-before-$RELEASE" ] || compgen -G "$BACKUP_DIR/*.sql" > /dev/null; then
        info "$BACKUP_DIR/ holds the dumps and a copy of .env as it was: delete it once you no longer need the way back."
    fi
    if [ -n "$(read_env .env CF_API_TOKEN)" ]; then
        info "By hand, once per server: rotate the Cloudflare API token if you have not done so for" \
            "this release (site code in the frankenphp container could read it until now). The new" \
            "token goes into .env (CF_API_TOKEN), $PANEL_ENV" \
            "(CLOUDFLARE_API_TOKEN) and secrets/cloudflare.ini, then:" \
            "    docker compose up -d $PANEL" \
            "    docker exec -u root $PANEL php artisan optimize"
    fi

    [ "${#ATTENTION[@]}" -eq 0 ]
}

upgrade() {
    trap leave_maintenance_mode EXIT

    add_agent_secret

    say "docker compose build (the long part, everything keeps running)"
    docker compose build \
        || die "the image build failed (message above). No container was touched: correct it and run the script again."
    pull_missing_images

    take_dumps
    update_panel
    recreate_containers
    finish
}

main() {
    local arg log
    for arg in "$@"; do
        case "$arg" in
            --check) CHECK_ONLY=1 ;;
            --finish) FINISH_ONLY=1 ;;
            --yes | -y) ASSUME_YES=1 ;;
            --no-dumps) TAKE_DUMPS=0 ;;
            -h | --help) usage; exit 0 ;;
            *) die "unknown option: $arg (see --help)" ;;
        esac
    done
    [ "$CHECK_ONLY" = 0 ] || [ "$FINISH_ONLY" = 0 ] || die "--check and --finish do not go together"

    cd "$(dirname "$0")/../.."
    check_release
    check_stack

    if [ "$FINISH_ONLY" = 1 ]; then
        in_panel test -S /run/docker-api/docker.sock \
            || die "the containers are not upgraded yet ($PANEL has no Docker socket): run the script without --finish"
    else
        check_cloudflare_token
        check_trusted_proxies
        plan_vaultwarden_dump
        plan_n8n_dump
        show_plan

        if [ "$CHECK_ONLY" = 1 ]; then
            preview_preflight
            preview_grants
            say "Nothing was changed."
            exit 0
        fi
        confirm
        [ -w .env ] || die "cannot write to .env: run this as the user who owns the installation (root)"
    fi

    mkdir -p "$BACKUP_DIR"
    log="$BACKUP_DIR/upgrade-$STAMP.log"
    say "log: $log"

    # Last command of the script: its status is the status of the upgrade.
    if [ "$FINISH_ONLY" = 1 ]; then
        finish 2>&1 | tee -ia "$log"
    else
        upgrade 2>&1 | tee -ia "$log"
    fi
}

main "$@"
