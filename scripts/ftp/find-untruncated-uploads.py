#!/usr/bin/env python3
"""List files that still carry the end of an older version after an FTP upload.

ProFTPD 1.3.9g without ftp/stor-truncate.patch did not truncate a file when a
shorter one was uploaded over it. ProFTPD logs how many bytes it received, so a
file that is larger than its last upload is a suspect.

    sudo python3 scripts/ftp/find-untruncated-uploads.py

Run it on the host, from the installation directory. It only reads. To repair a
file, upload it again once the server runs the fixed image.

What it cannot see: files whose last upload is no longer in the log.
"""

import argparse
import glob
import gzip
import os
import re
import stat
import sys
from collections import defaultdict
from datetime import datetime, timedelta, timezone

CONTAINER_VHOSTS = "/var/www/vhosts/"

# Thu Dec 24 15:12:26 2026 0 192.0.2.1 4000 /path b _ i r user ftps 0 * c
ENTRY = re.compile(
    r"^\w{3} (\w{3} [ \d]\d \d\d:\d\d:\d\d \d{4}) \d+ \S+ (\d+) (.+) ([ab]) \S+ ([iod]) \S+ (.+) (\S+) \d \S+ ([ci])$"
)


def lines(pattern):
    """Lines of a log and its rotated copies, oldest file first."""
    for name in sorted(glob.glob(pattern), key=os.path.getmtime):
        opener = gzip.open if name.endswith(".gz") else open
        with opener(name, "rt", encoding="utf-8", errors="surrogateescape") as log:
            for line in log:
                yield line.rstrip("\n")


def utc(text, fmt):
    # The container has no time zone data, ProFTPD writes UTC.
    return datetime.strptime(text, fmt).replace(tzinfo=timezone.utc)


def on_disk(path, vhosts):
    """The file behind a log path. The log has "_" for spaces and control characters."""
    if not path.startswith(CONTAINER_VHOSTS):
        return None
    local = os.path.join(vhosts, path[len(CONTAINER_VHOSTS):])
    if os.path.lexists(local):
        return local
    matches = glob.glob(glob.escape(local).replace("_", "?"))
    return matches[0] if len(matches) == 1 else None


def printable(text):
    return "".join(c if c.isprintable() else "?" for c in text)


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--logs", default="ftp-logs", help="default: ftp-logs")
    parser.add_argument("--vhosts", default="vhosts", help="default: vhosts")
    parser.add_argument("--since", default="2026-12-16",
                        help="YYYY-MM-DD, UTC. Default: 2026-12-16, the release of ProFTPD 1.3.9g")
    args = parser.parse_args()

    if not os.path.isdir(args.logs) or not os.path.isdir(args.vhosts):
        sys.exit(f"{args.logs} or {args.vhosts} not found: run this in the installation directory")

    since = utc(args.since, "%Y-%m-%d")
    print(f"Checking the last upload of every file since {since:%Y-%m-%d}\n")

    uploads = {}
    for line in lines(f"{args.logs}/xferlog*"):
        m = ENTRY.match(line)
        if m and m[5] == "i":
            when = utc(m[1], "%b %d %H:%M:%S %Y")
            if when >= since and (m[3] not in uploads or when >= uploads[m[3]][0]):
                uploads[m[3]] = (when, int(m[2]), m[4], m[8])

    suspects, changed, unread = defaultdict(list), [], 0
    for path, (when, received, mode, status) in sorted(uploads.items()):
        local = on_disk(path, args.vhosts)
        try:
            info = os.lstat(local) if local else None
        except OSError:
            info = None
        if info is None or not stat.S_ISREG(info.st_mode):
            unread += 1
            continue
        if info.st_size <= received:
            continue
        row = (path, when, received, info.st_size, mode, status)
        # Written again on the server after the upload (an editor, git, the site
        # itself): the size says nothing about the upload any more.
        if datetime.fromtimestamp(info.st_mtime, timezone.utc) > when + timedelta(seconds=60):
            changed.append(row)
        else:
            suspects[path[len(CONTAINER_VHOSTS):].split("/")[0]].append(row)

    def show(row):
        path, when, received, size, mode, status = row
        notes = (", ASCII mode" if mode == "a" else "") + (", interrupted" if status == "i" else "")
        print(f"  {printable(path)}\n    uploaded {when:%Y-%m-%d %H:%M:%S} UTC, {received} bytes; "
              f"on disk {size}, {size - received} too many{notes}")

    for site in sorted(suspects):
        print(f"{printable(site)}: {len(suspects[site])} file(s)")
        for row in suspects[site]:
            show(row)
    if changed:
        print("\nLarger than the last upload, but written again on the server afterwards. Look at them by hand:")
        for row in changed:
            show(row)

    total = sum(map(len, suspects.values()))
    print(f"\n{len(uploads)} uploaded files checked, {total} suspect, {len(changed)} changed later, "
          f"{unread} gone or not readable")
    return 1 if total else 0


if __name__ == "__main__":
    sys.exit(main())
