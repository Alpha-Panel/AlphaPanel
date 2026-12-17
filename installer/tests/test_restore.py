"""Exercise the real Bash entry point with isolated host paths and command doubles."""

import json
import os
import subprocess
from pathlib import Path

import pytest


@pytest.fixture
def restored(tmp_path):
    root = tmp_path / "extracted panel"
    root.mkdir()
    script = (Path(__file__).parents[2] / "install.sh").read_text(encoding="utf-8")
    script = script.replace("/etc/", "../etc/").replace("/root/backup", "../backup")
    (root / "install.sh").write_text(script, encoding="utf-8", newline="\n")
    for name in (
        ".env", "docker-compose.yaml", "alpha-panel/web/httpdocs/.env",
        "ftp-config/users.env", "frankenphp/php.ini", "secrets/cloudflare.ini",
        "mysql/data/ibdata1", "postgres/18/docker/PG_VERSION",
    ):
        path = root / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text("18\n" if path.name == "PG_VERSION" else "original\n", newline="\n")
    (root / "mysql/data/mysql").mkdir()
    (root / ".git").mkdir()
    (tmp_path / "etc").mkdir()
    (tmp_path / "etc/os-release").write_text("ID=debian\n")

    # Only these commands are on PATH. No real Docker, systemd, network or Git.
    commands = tmp_path / "bin"
    commands.mkdir()
    for tool in ("dirname", "awk", "head", "sort", "seq", "mkdir", "cat", "cp"):
        stub = commands / tool
        stub.write_text(f'#!/bin/bash\nexec /usr/bin/{tool} "$@"\n', newline="\n")
        stub.chmod(0o755)
    for tool in ("id", "df", "systemctl", "install", "curl", "sh", "apt-get", "git"):
        stub = commands / tool
        stub.write_text(
            """#!/bin/bash
tool=${0##*/}
echo "$tool $*" >> ../calls
case "$tool $*" in
    "id -u") echo 0 ;;
    df*) printf 'header\\nfs 0 0 100000000\\n' ;;
    sh*) /usr/bin/cp ../docker ../bin/docker ;;
    "apt-get install -y git ca-certificates") /usr/bin/cp ../git ../bin/git ;;
    "git -C $PWD pull --ff-only")
        /usr/bin/mkdir -p php-code-server/8.6
        echo new > php-code-server/8.6/php.ini.stub
        echo default > frankenphp/php.ini.stub
        exit "${GIT_RC:-0}" ;;
    git*) exit 99 ;;
    "systemctl restart docker") exit "${RESTART_RC:-0}" ;;
esac
""",
            newline="\n",
        )
        stub.chmod(0o755)
    docker = tmp_path / "docker"
    docker.write_text(
        """#!/bin/bash
echo "docker $*" >> ../calls
case "$*" in
    "compose version --short") echo v2.20.3 ;;
    "compose config --images postgres") echo postgis/postgis:18-3.6-alpine ;;
    "compose config --quiet") exit "${CONFIG_RC:-0}" ;;
    "compose up -d --build") exit "${UP_RC:-0}" ;;
esac
""",
        newline="\n",
    )
    docker.chmod(0o755)
    return root


def run_script(root, *args, **env):
    return subprocess.run(
        [os.getenv("TEST_BASH", "bash"), "-c",
         'export PATH="$PWD/bin"; exec /bin/bash "extracted panel/install.sh" "$@"',
         "test", *args],
        cwd=root.parent,
        env={**os.environ, "ALPHAPANEL_INSTALL_DIR": "/unused", **env},
        capture_output=True, text=True, encoding="utf-8",
    )


def test_restore_new_host_then_repeat(restored):
    (restored.parent / "bin/git").rename(restored.parent / "git")
    result = run_script(restored, "--restore")
    assert result.returncode == 0, result.stderr
    calls = restored.parent / "calls"
    log = calls.read_text()
    assert "apt-get install -y git ca-certificates" in log
    assert "curl -fsSL https://get.docker.com" in log
    assert "systemctl enable --now docker" in log
    assert "systemctl restart docker" in log
    assert log.index("pull --ff-only") < log.index("docker compose config --quiet")
    assert log.endswith("docker compose up -d --build\n")
    assert (restored / "frankenphp/php.ini").read_text() == "original\n"
    assert (restored / "php-code-server/8.6/php.ini").read_text() == "new\n"
    daemon = restored.parent / "etc/docker/daemon.json"
    assert json.loads(daemon.read_text())["live-restore"] is True

    daemon.write_text('{"custom": true}')
    calls.write_text("")
    result = run_script(restored, "--restore", UP_RC="7")
    assert result.returncode == 7, result.stderr
    assert daemon.read_text() == '{"custom": true}'
    assert (restored / ".env").read_text() == "original\n"
    log = calls.read_text()
    assert "pull --ff-only" in log
    assert log.endswith("docker compose up -d --build\n")
    assert all(cmd not in log for cmd in ("curl", "restart", "apt-get"))


@pytest.mark.parametrize(
    "failure", ["archive", "checkout", "git", "postgres", "config", "restart", "typo"]
)
def test_restore_fails_before_up(restored, failure):
    env = {}
    if failure == "archive":
        (restored / ".env").unlink()
    if failure == "checkout":
        (restored / ".git").rmdir()
    if failure == "postgres":
        (restored / "postgres/18/docker/PG_VERSION").write_text("16")
    if failure in ("restart", "config", "git"):
        env[f"{failure.upper()}_RC"] = "1"
    result = run_script(restored, "--restor" if failure == "typo" else "--restore", **env)
    assert result.returncode != 0
    calls = restored.parent / "calls"
    log = calls.read_text() if calls.exists() else ""
    assert "compose up" not in log
    if failure == "git":
        assert "pull --ff-only" in log and "compose config" not in log
    if failure in ("archive", "checkout", "typo"):
        assert "systemctl" not in log


def test_default_mode_still_starts_wizard(restored):
    commands = restored.parent / "bin"
    for tool in ("python3", "openssl", "chmod", "chown", "pgrep", "ip"):
        stub = commands / tool
        stub.write_text("#!/bin/bash\necho 3.12\n" if tool == "python3" else
                        "#!/bin/bash\nexit 0\n", newline="\n")
        stub.chmod(0o755)
    (restored / "external-services").mkdir()
    venv = restored / ".installer-venv/bin"
    venv.mkdir(parents=True)
    for tool in ("python", "pip"):
        stub = venv / tool
        stub.write_text('#!/bin/bash\necho "$*" >> ../calls\n', newline="\n")
        stub.chmod(0o755)
    # The default installer runs from the current directory until git pull.
    result = subprocess.run(
        [os.getenv("TEST_BASH", "bash"), "-c",
         'export PATH="$PWD/bin"; cd "extracted panel"; '
         'ALPHAPANEL_INSTALL_DIR="$PWD" /bin/bash install.sh'],
        cwd=restored.parent, capture_output=True, text=True, encoding="utf-8",
    )
    assert result.returncode == 0, result.stderr
    log = (restored.parent / "calls").read_text()
    assert log.endswith("-m installer.app\n")
    assert "compose up" not in log
