"""
Folder locations for the import scripts. Each comes from an environment variable, or from
~/.config/health-import.env (KEY=value lines), so that no machine's own paths are in the code.
"""
import os
import sys
from pathlib import Path

ENV_FILE = Path(os.environ.get("XDG_CONFIG_HOME", str(Path.home() / ".config"))) / "health-import.env"


def folder(name):
    value = os.environ.get(name)
    if not value and ENV_FILE.is_file():
        for line in ENV_FILE.read_text().splitlines():
            key, sep, val = line.partition("=")
            if sep and key.strip() == name:
                value = val.strip().strip('"')
    if not value:
        sys.exit(f"{name} is not set - export it, or add it to {ENV_FILE}")
    return Path(value)
