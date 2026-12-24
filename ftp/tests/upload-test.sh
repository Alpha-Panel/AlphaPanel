#!/bin/bash
# Uploads over existing files and checks the result byte by byte.
#
#   ./upload-test.sh ftps://HOST[:PORT] USER     explicit FTPS, as PhpStorm uses it
#   ./upload-test.sh sftp://HOST:2222 USER       SFTP
#   ./upload-test.sh ftp://HOST:PORT USER        no TLS, for the image build
#
# The password comes from the environment variable UPLOAD_TEST_PASS or a prompt.
#   --insecure        do not check the certificate or host key (test by IP address)
#   --require-resume  fail when the server refuses REST and APPE. Without it a
#                     refusal passes as long as the existing file is untouched.
#
# Everything happens in one new file in the account's home directory, which is
# removed at the end. Use a test account, not a customer's.
set -u

insecure='' require_resume='' args=()
for arg in "$@"; do
    case "${arg}" in
        --insecure) insecure=1 ;;
        --require-resume) require_resume=1 ;;
        *) args+=("${arg}") ;;
    esac
done
[ "${#args[@]}" -eq 2 ] || { sed -n '2,16s/^# \{0,1\}//p' "$0" >&2; exit 2; }
url="${args[0]%/}" user="${args[1]}"
if [ -z "${UPLOAD_TEST_PASS:-}" ]; then
    read -rsp "Password for ${user}: " UPLOAD_TEST_PASS; echo
fi

work="$(mktemp -d)"
name="upload-test-$$-${RANDOM}.txt"

# In a file, so the password does not show up in the process list.
escape() { printf '%s' "$1" | sed 's/[\\"]/\\&/g'; }
( umask 077; printf 'user = "%s:%s"\n' "$(escape "${user}")" "$(escape "${UPLOAD_TEST_PASS}")" > "${work}/curlrc" )
opts=(--config "${work}/curlrc" --silent --show-error --connect-timeout 15)
[ -n "${insecure}" ] && opts+=(--insecure)
case "${url}" in
    ftps://*) url="ftp://${url#ftps://}"; opts+=(--ssl-reqd) proto=ftp ;;
    ftp://*)  proto=ftp ;;
    # curl takes sftp paths from the root of the server: /~/ is the home directory.
    sftp://*) url="${url}/~" proto=sftp ;;
    *) echo "Unknown scheme: ${url}" >&2; exit 2 ;;
esac

remote() { curl "${opts[@]}" "$@"; }
put()    { remote -T "$1" "${url}/${name}"; }
listing() { remote "${url}/" | awk -v n="${name}" '$NF == n { print $1, $3, $4 }'; }
cleanup() {
    if [ "${proto}" = sftp ]; then
        remote -Q "-rm ${name}" "${url}/" -o /dev/null 2>/dev/null
    else
        remote -Q "-DELE ${name}" "${url}/" -o /dev/null 2>/dev/null
    fi
    rm -rf "${work}"
}
trap cleanup EXIT

failed=0
pass() { echo "ok    $1"; }
fail() { echo "FAIL  $1"; failed=1; }

# same <label> <local file>: the remote file must be identical to the local one.
same() {
    if ! remote "${url}/${name}" -o "${work}/got"; then fail "$1: download failed"; return; fi
    local want got
    want="$(stat -c %s "$2") $(sha256sum < "$2" | cut -c1-16)"
    got="$(stat -c %s "${work}/got") $(sha256sum < "${work}/got" | cut -c1-16)"
    if [ "${want}" = "${got}" ]; then pass "$1 (${got})"; else fail "$1: expected ${want}, got ${got}"; fi
}

fill() { head -c "$2" /dev/zero | tr '\0' "$1"; }
fill A 10000 > "${work}/long"
fill B 4000  > "${work}/short"
fill C 4000  > "${work}/equal"
: > "${work}/empty"
head -c 3000000 /dev/urandom > "${work}/big"
head -c 5000000 /dev/urandom > "${work}/bigger"

put "${work}/long" || { echo "The first upload failed, stopping" >&2; exit 1; }
same "new file" "${work}/long"
before="$(listing)"
put "${work}/short"; same "long to short" "${work}/short"
put "${work}/equal"; same "same length"   "${work}/equal"
put "${work}/long";  same "short to long" "${work}/long"
put "${work}/empty"; same "to 0 bytes"    "${work}/empty"
after="$(listing)"
if [ -n "${before}" ] && [ "${before}" = "${after}" ]; then
    pass "mode, owner and group unchanged (${after})"
else
    fail "mode, owner and group: '${before}' became '${after}'"
fi

# resume <label> <curl options>: 4000 x B on the server, the rest of the file is
# sent. Either the start survives and the rest follows, or the server refuses.
resume() {
    local label="$1"; shift
    put "${work}/short"
    if remote -T "${work}/long" "$@" "${url}/${name}" 2> "${work}/err"; then
        same "${label}" "${work}/resumed"
    elif [ -n "${require_resume}" ]; then
        fail "${label}: $(cat "${work}/err")"
    else
        same "${label} refused by the server, file untouched" "${work}/short"
    fi
}
if [ "${proto}" = ftp ]; then
    cat "${work}/short" "${work}/long" > "${work}/resumed"
    resume "REST 4000 + STOR" -Q '+REST 4000'
    resume "APPE" --append
else
    { cat "${work}/short"; tail -c +4001 "${work}/long"; } > "${work}/resumed"
    resume "resume at 4000" --continue-at 4000
fi

# Cut off an upload over a longer file. The new content is written in place, so
# the start of it is there, but nothing of the old file may be left.
put "${work}/bigger"
remote --limit-rate 500k --max-time 2 -T "${work}/big" "${url}/${name}" 2>/dev/null \
    && fail "interrupted upload: it was not interrupted"
sleep 1
if remote "${url}/${name}" -o "${work}/got"; then
    size="$(stat -c %s "${work}/got")"
    if [ "${size}" -lt 3000000 ] && cmp -s -n "${size}" "${work}/got" "${work}/big"; then
        pass "interrupted upload leaves only new content (${size} of 3000000)"
    else
        fail "interrupted upload: ${size} bytes, old content left"
    fi
else
    fail "interrupted upload: download failed"
fi
put "${work}/short"; same "upload after the interruption" "${work}/short"

[ "${failed}" -eq 0 ] && echo "All upload checks passed" || echo "Upload checks FAILED"
exit "${failed}"
