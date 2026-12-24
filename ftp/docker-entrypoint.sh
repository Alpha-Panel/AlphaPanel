#!/bin/sh
# Prepares the SSH host keys of the SFTP server, then runs the command.
set -eu

# Bind mount: SFTP clients remember the host key, so it has to survive a new
# container.
store=/etc/proftpd/sftp-keys
# What proftpd.conf loads. ProFTPD does not start, not even for FTP, with a key
# that others may read, and a bind mount cannot always guarantee the mode (a
# restored backup, Docker Desktop on Windows).
live=/run/sftp-keys

host_key() {
    key="${store}/ssh_host_$1_key"

    if [ ! -s "${key}" ]; then
        # Generated under another name first, so an interrupted start never leaves
        # half a key behind.
        rm -f "${key}.new" "${key}.new.pub"
        ssh-keygen -q -t "$1" -b "$2" -N '' -C alphapanel-sftp -f "${key}.new"
        mv -f "${key}.new.pub" "${key}.pub"
        mv -f "${key}.new" "${key}"
        echo "Created the SFTP host key ${key}"
    fi

    install -m 600 "${key}" "${live}/"
}

if [ "${1:-}" = proftpd ]; then
    install -d -m 700 "${store}" "${live}"
    host_key ed25519 256
    host_key ecdsa 256
    host_key rsa 3072

    # Switches on the <IfDefine SFTP> blocks of proftpd.conf.
    set -- "$@" -D SFTP
fi

exec "$@"
