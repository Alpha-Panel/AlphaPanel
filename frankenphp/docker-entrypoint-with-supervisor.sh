#!/bin/sh
set -eu

rm -f /var/run/supervisor.sock || true

# ---- FTP/domain kullanıcılarını senkronize et (cron exec için gerekli) ----
# /etc/users.env is written by the panel: USERS="user|placeholder|home|uid \ ..."
# It is parsed strictly as data and never sourced: sourcing it would run every
# field as shell code with root privileges each time the container starts.
# Accounts are created without a password and are only ever entered through
# `docker exec --user`, runuser or supervisor.
USERS_ENV_FILE="${USERS_ENV_FILE:-/etc/users.env}"

users_env_entries() {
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

sync_user() {
  entry="$1"
  user="${entry%%|*}"
  rest="${entry#*|}"
  rest2="${rest#*|}"
  home="${rest2%%|*}"
  uid="${rest2#*|}"
  uid="${uid%%|*}"

  # Never an option, a "user:group" pair or a bare number: Docker and supervisor
  # read a numeric name as a uid.
  case "$user" in
    ''|-*|*:*) echo "FrankenPHP: skipping a users.env entry with an invalid user name" >&2; return 0 ;;
  esac
  case "$user" in
    *[\$\`\"\'\\\;\&\|\<\>\(\)\*\?\ ]*)
      echo "FrankenPHP: skipping an entry whose user name contains shell characters" >&2; return 0 ;;
  esac
  case "$user" in
    *[!0-9]*) ;;
    *) echo "FrankenPHP: skipping $user (numeric user names are not allowed)" >&2; return 0 ;;
  esac
  case "$uid" in
    ''|0*|*[!0-9]*) echo "FrankenPHP: skipping $user (invalid uid)" >&2; return 0 ;;
  esac
  if [ "${#uid}" -gt 5 ] || [ "$uid" -lt 1000 ] || [ "$uid" -ge 60000 ]; then
    echo "FrankenPHP: skipping $user (uid $uid is outside 1000-59999)" >&2
    return 0
  fi
  case "$home" in
    /*) ;;
    *) echo "FrankenPHP: skipping $user (home is not an absolute path)" >&2; return 0 ;;
  esac

  if existing_uid="$(id -u -- "$user" 2>/dev/null)"; then
    # The name already exists. If it is not the account this entry describes
    # (root, www-data, another tenant, ...), leave it alone.
    if [ "$existing_uid" != "$uid" ]; then
      echo "FrankenPHP: skipping $user (the name belongs to uid $existing_uid, expected $uid)" >&2
      return 0
    fi
  else
    # A renamed FTP user keeps its uid/gid: drop the stale account and group that
    # still hold them, unless they are themselves listed in users.env.
    stale="$(getent passwd "$uid" | cut -d: -f1)"
    if [ -n "$stale" ]; then
      case "$USERS_ENV_NAMES" in
        *" $stale "*)
          echo "FrankenPHP: skipping $user (uid $uid is already used by $stale)" >&2
          return 0 ;;
      esac
      # Only a tenant account is replaced, never one shipped with the image.
      stale_home="$(getent passwd "$uid" | cut -d: -f6)"
      case "$stale_home" in
        "$home"|/var/www/vhosts/*) ;;
        *)
          echo "FrankenPHP: skipping $user (uid $uid belongs to the non-tenant account $stale)" >&2
          return 0 ;;
      esac
      userdel -f "$stale" >/dev/null 2>&1 || true
    fi
    stale_group="$(getent group "$uid" | cut -d: -f1)"
    if [ -n "$stale_group" ] && [ "$stale_group" != "$user" ]; then
      case "$USERS_ENV_NAMES" in
        *" $stale_group "*)
          echo "FrankenPHP: skipping $user (gid $uid is already used by $stale_group)" >&2
          return 0 ;;
      esac
      groupdel "$stale_group" >/dev/null 2>&1 || true
    fi

    # Never adopt a system group that happens to share the name (sudo, shadow, ...).
    group_gid="$(getent group "$user" | cut -d: -f3)"
    if [ -n "$group_gid" ] && [ "$group_gid" != "$uid" ]; then
      echo "FrankenPHP: skipping $user (a system group already has this name)" >&2
      return 0
    fi

    groupadd -g "$uid" -- "$user" 2>/dev/null || true
    # In www-data from the start, and without a password: useradd leaves the
    # account locked.
    if ! useradd -u "$uid" -g "$user" -G www-data -d "$home" -M -s /bin/bash -- "$user" 2>/dev/null; then
      echo "FrankenPHP: could not create user $user (UID=$uid)" >&2
      return 0
    fi
    echo "FrankenPHP: created user $user (UID=$uid)"
    return 0
  fi

  # An account that existed is only touched when it lacks the group or still
  # has a password: usermod rewrites the account files on every call, which adds
  # up over a few hundred sites each time the web server starts.
  case "$WWW_DATA_MEMBERS" in
    *",$user,"*) ;;
    *) usermod -aG www-data -- "$user" 2>/dev/null || true ;;
  esac
  case "$LOCKED_ACCOUNTS" in
    *" $user "*) ;;
    *) usermod -p '!' -- "$user" 2>/dev/null || true ;;
  esac
}

if [ -f "$USERS_ENV_FILE" ]; then
  USERS_ENV_ENTRIES="$(users_env_entries || true)"
  USERS_ENV_NAMES=" $(printf '%s\n' "$USERS_ENV_ENTRIES" | cut -d'|' -f1 | tr '\n' ' ')"
  WWW_DATA_MEMBERS=",$(getent group www-data | cut -d: -f4 || true),"
  LOCKED_ACCOUNTS=" $(awk -F: '$2 ~ /^[!*]/ { printf "%s ", $1 }' /etc/shadow 2>/dev/null || true)"
  old_ifs="$IFS"
  IFS='
'
  set -f
  for entry in $USERS_ENV_ENTRIES; do
    sync_user "$entry" || true
  done
  set +f
  IFS="$old_ifs"
fi

# conf.d varsa supervisor'ı arkada başlat. Its error output stays visible in
# the container log: supervisord starts no program at all when it refuses one
# of the files, and says which one only there.
if ls /etc/supervisor/conf.d/*.conf >/dev/null 2>&1; then
  /usr/bin/supervisord -c /etc/supervisor/supervisord.conf >/dev/null &
fi

# FrankenPHP'yi PID1 olarak başlat (asıl servis)
exec /usr/local/bin/frankenphp run --config /etc/frankenphp/Caddyfile
