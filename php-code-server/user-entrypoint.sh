#!/usr/bin/env bash
set -e

# /etc/users.env is written by the panel: USERS="user|placeholder|home|uid \ ..."
#
# The file is parsed strictly as data and never sourced: sourcing it would run
# every field as shell code with root privileges on each container start.
#
# The second field is a constant placeholder (FTP authenticates against MySQL),
# so it must never become a Linux password: with chpasswd every tenant could
# `su` to every other tenant. Accounts are created locked instead; they are only
# ever entered through `docker exec --user`, runuser, PHP-FPM or supervisor.
USERS_ENV_FILE="${USERS_ENV_FILE:-/etc/users.env}"

users_env_entries() {
  [ -f "$USERS_ENV_FILE" ] || return 0
  awk '
    { gsub(/\r/, "") }
    /^[ \t]*#/ { next }
    {
      line = $0
      sub(/^[ \t]*USERS="/, "", line)
      sub(/[ \t]*\\[ \t]*$/, "", line)
      sub(/"[ \t]*$/, "", line)
      n = split(line, parts, /[ \t]+/)
      for (i = 1; i <= n; i++) if (parts[i] != "") print parts[i]
    }
  ' "$USERS_ENV_FILE"
}

# True when "$1" is a directory whose path contains no symlink.
is_canonical_dir() {
  ( cd -P -- "$1" 2>/dev/null && [ "$(pwd -P)" = "$1" ] )
}

sync_user() {
  local user="$1" home="$2" uid="$3" existing_uid stale stale_home group_gid create_home created=0
  local -a group_opts=()

  # Never an option, a "user:group" pair or a bare number: Docker, PHP-FPM and
  # supervisor read a numeric name as a uid.
  case "$user" in
    ''|-*|*:*) echo "users.env: skipping an entry with an invalid user name" >&2; return 0 ;;
  esac
  case "$user" in
    *[\$\`\"\'\\\;\&\|\<\>\(\)\*\?\ ]*)
      echo "users.env: skipping an entry whose user name contains shell characters" >&2; return 0 ;;
  esac
  case "$user" in
    *[!0-9]*) ;;
    *) echo "users.env: skipping $user (numeric user names are not allowed)" >&2; return 0 ;;
  esac
  case "$uid" in
    ''|0*|*[!0-9]*) echo "users.env: skipping $user (invalid uid)" >&2; return 0 ;;
  esac
  if [ "${#uid}" -gt 5 ] || [ "$uid" -lt 1000 ] || [ "$uid" -ge 60000 ]; then
    echo "users.env: skipping $user (uid $uid is outside 1000-59999)" >&2
    return 0
  fi
  case "$home" in
    /*) ;;
    *) echo "users.env: skipping $user (home is not an absolute path)" >&2; return 0 ;;
  esac
  while [ "${home%/}" != "$home" ] && [ -n "${home%/}" ]; do home="${home%/}"; done

  if existing_uid="$(id -u -- "$user" 2>/dev/null)"; then
    # The name already exists. If it is not the account this entry describes
    # (root, www-data, another tenant, ...), leave it alone.
    if [ "$existing_uid" != "$uid" ]; then
      echo "users.env: skipping $user (the name belongs to uid $existing_uid, expected $uid)" >&2
      return 0
    fi
    echo "User $user already exists"
  else
    # A renamed FTP user keeps its uid: drop the stale account that still holds
    # it, unless that account is itself listed in users.env.
    stale="$(getent passwd "$uid" | cut -d: -f1)"
    if [ -n "$stale" ]; then
      case "$USERS_ENV_NAMES" in
        *" $stale "*)
          echo "users.env: skipping $user (uid $uid is already used by $stale)" >&2
          return 0 ;;
      esac
      # Only a tenant account is replaced, never one shipped with the image.
      stale_home="$(getent passwd "$uid" | cut -d: -f6)"
      case "$stale_home" in
        "$home"|/var/www/vhosts/*) ;;
        *)
          echo "users.env: skipping $user (uid $uid belongs to the non-tenant account $stale)" >&2
          return 0 ;;
      esac
      userdel -f "$stale" >/dev/null 2>&1 || true
      groupdel "$stale" >/dev/null 2>&1 || true
    fi

    # useradd must not adopt a system group that happens to share the name
    # (sudo, shadow, docker, ...). A leftover private group of this uid is reused.
    group_gid="$(getent group "$user" | cut -d: -f3)"
    if [ -n "$group_gid" ]; then
      if [ "$group_gid" != "$uid" ]; then
        echo "users.env: skipping $user (a system group already has this name)" >&2
        return 0
      fi
      group_opts=(-g "$user")
    fi

    create_home=-M
    if is_canonical_dir "$(dirname -- "$home")"; then
      create_home=-m
    fi

    if ! useradd -u "$uid" "${group_opts[@]}" -d "$home" "$create_home" -s /bin/bash -G www-data -- "$user"; then
      echo "users.env: could not create $user (UID=$uid)" >&2
      return 0
    fi
    created=1
    echo "Created PHP-FPM user: $user (UID=$uid, HOME=$home) and added to www-data group"
  fi

  # An account created above is in www-data and has no password already. One
  # that existed is only touched when it lacks either: usermod rewrites the
  # account files on every call.
  if [ "$created" != 1 ]; then
    case "$WWW_DATA_MEMBERS" in
      *",$user,"*) ;;
      *) usermod -aG www-data -- "$user" || true ;;
    esac
    case "$LOCKED_ACCOUNTS" in
      *" $user "*) ;;
      *) usermod -p '!' -- "$user" || true ;;
    esac
  fi

  # Home dizininin sahipliğini user:www-data yap. Only for a canonical path: a
  # symlinked component (a tenant replacing "subdomains" with a link to /etc or
  # to another tenant) must not redirect this root-run recursive chown.
  if [ -d "$home" ]; then
    if ( cd -P -- "$home" 2>/dev/null && [ "$(pwd -P)" = "$home" ] && chown -R -- "${user}:www-data" . ); then
      echo "Set ownership of $home to ${user}:www-data"
    else
      echo "users.env: ownership of $home left unchanged (not a canonical directory)" >&2
    fi
  fi
}

WWW_DATA_MEMBERS=",$(getent group www-data | cut -d: -f4),"
LOCKED_ACCOUNTS=" $(awk -F: '$2 ~ /^[!*]/ { printf "%s ", $1 }' /etc/shadow 2>/dev/null || true)"

USERS_ENV_NAMES=" "
mapfile -t USERS_ENV_ENTRIES < <(users_env_entries)
for entry in "${USERS_ENV_ENTRIES[@]}"; do
  USERS_ENV_NAMES+="${entry%%|*} "
done
for entry in "${USERS_ENV_ENTRIES[@]}"; do
  IFS='|' read -r user _placeholder home uid _rest <<< "$entry"
  sync_user "$user" "$home" "$uid" || echo "users.env: failed to sync $user" >&2
done

# supervisord is this container's main process and does not start when one
# program names an account that does not exist. Set such a program aside
# ("<name>.conf.disabled") so that every other site keeps running; the panel
# writes the file again once the account is back.
for program in /etc/supervisor/conf.d/*.conf; do
  [ -f "$program" ] && [ ! -L "$program" ] || continue
  account="$(sed -n 's/^[[:space:]]*user[[:space:]]*=[[:space:]]*\([^[:space:];]*\).*$/\1/p' "$program" | tail -n 1)"
  case "$account" in
    ''|*[!0-9]*) ;;
    *) continue ;;
  esac
  if [ -n "$account" ] && ! id -u -- "$account" >/dev/null 2>&1; then
    if mv -f -- "$program" "$program.disabled"; then
      echo "supervisor: ${program##*/} set aside, its account $account does not exist" >&2
    fi
  fi
done

# php-fpm loads all pools of a PHP version or none: one pool whose web root is
# gone or whose account does not exist would keep every site of that version
# down. The panel runs the same check before it reloads php-fpm. The text below
# is PhpFpmPoolGuard::SCRIPT of the panel; a test there keeps the two identical.
FPM_POOL_GUARD=$(cat <<'GUARD'
bin=$1; conf=$2; pools=$3
[ -x "$bin" ] && [ -f "$conf" ] && [ -d "$pools" ] || exit 0

set_aside() {
  if mv -f -- "$1" "$1.disabled"; then
    echo "DISABLED ${1##*/} $2"
  else
    echo "Could not set $1 aside." >&2
    exit 78
  fi
}

# A pool that names no account, an unknown one or root. The configuration test
# does not report all of these in every PHP version; the start always fails.
set -- "$pools"/*.conf
if [ -f "$1" ]; then
  awk -F: '
    function report() {
      if (file == "" || !pool) return
      if (user == "") print file "|it names no account"
      else if (user ~ /^[0-9]+$/) { if (user + 0 == 0) print file "|it runs as root" }
      else if (!(user in uid)) print file "|its account " user " does not exist"
      else if (uid[user] + 0 == 0) print file "|it runs as root"
    }
    FILENAME == "/etc/passwd" { uid[$1] = $3; next }
    FNR == 1 { report(); file = FILENAME; user = ""; pool = 0 }
    /^[ \t]*\[/ { pool = 1 }
    /^[ \t]*user[ \t]*=/ { user = $0; sub(/^[ \t]*user[ \t]*=[ \t]*/, "", user); sub(/[ \t]*(;.*)?$/, "", user) }
    END { report() }
  ' /etc/passwd "$@" | while IFS='|' read -r file reason; do
    if [ -f "$file" ] && [ ! -L "$file" ]; then set_aside "$file" "$reason"; fi
  done
fi

round=0
while :; do
  out=$("$bin" --test --fpm-config "$conf" 2>&1)
  [ $? -eq 78 ] || exit 0
  round=$((round + 1))
  line=$(printf '%s\n' "$out" | grep -m 1 'ERROR: \[pool ')
  pool=$(printf '%s\n' "$line" | sed -n 's/^.*ERROR: \[pool \([^]]*\)\] .*$/\1/p')
  case "$pool" in ''|.*|*/*) pool= ;; esac
  file="$pools/$pool.conf"
  if [ -z "$pool" ] || [ ! -f "$file" ] || [ -L "$file" ] || [ "$round" -gt 50 ]; then
    printf '%s\n' "$out" | grep 'ERROR' >&2
    exit 78
  fi
  dir=$(printf '%s\n' "$line" | sed -n "s/^.*the chdir path '\(.*\)' does not exist or is not a directory.*$/\1/p")
  user=$(sed -n 's/^[[:space:]]*user[[:space:]]*=[[:space:]]*\([^[:space:];]*\).*$/\1/p' "$file" | tail -n 1)
  if [ -n "$dir" ] && [ ! -e "$dir" ] && [ ! -L "$dir" ] \
    && uid=$(id -u -- "$user" 2>/dev/null) && [ "$uid" -ge 1000 ] && [ "$uid" -lt 60000 ] \
    && runuser -u "$user" -- mkdir -p -- "$dir" 2>/dev/null && [ -d "$dir" ]; then
    echo "REPAIRED ${file##*/} $dir"
    continue
  fi
  set_aside "$file" "${line#*ERROR: }"
done
GUARD
)

for program in /etc/supervisor/conf.d/php-fpm-*.conf; do
  [ -f "$program" ] || continue
  version="${program##*/php-fpm-}"
  version="${version%.conf}"
  sh -c "$FPM_POOL_GUARD" sh "/usr/sbin/php-fpm$version" "/etc/php/$version/fpm/php-fpm.conf" "/etc/php/$version/fpm/pool.d" \
    || echo "PHP-FPM $version: php-fpm still refuses its configuration" >&2
done

# Son olarak supervisord'u başlat
exec "$@"
