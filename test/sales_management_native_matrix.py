#!/usr/bin/env python3
"""Run simulated sales tests with unmodified native HookManagers from Git refs."""

import argparse
from pathlib import Path
import subprocess
import tempfile


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("dolibarr_repository", type=Path)
    parser.add_argument("--refs", nargs="+", default=[f"{major}.0.0" for major in range(20, 26)])
    args = parser.parse_args()
    test = Path(__file__).with_name("sales_management_test.php")
    missing = False
    for ref in args.refs:
        revision = subprocess.run(
            ["git", "-C", str(args.dolibarr_repository), "rev-parse", "--verify", f"{ref}^{{commit}}"],
            capture_output=True, text=True, check=False,
        )
        if revision.returncode:
            print(f"{ref}: NON VÉRIFIÉ (révision absente)", flush=True)
            missing = True
            continue
        with tempfile.TemporaryDirectory(prefix="dp-native-hooks-") as directory:
            for filename in ("commonhookactions.class.php", "hookmanager.class.php"):
                content = subprocess.check_output([
                    "git", "-C", str(args.dolibarr_repository), "show",
                    f"{revision.stdout.strip()}:htdocs/core/class/{filename}",
                ])
                target = Path(directory) / "core" / "class" / filename
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_bytes(content)
            result = subprocess.run(["php", str(test), directory], capture_output=True, text=True, check=False)
            print(f"{ref} ({revision.stdout.strip()}): {result.stdout.strip()}", flush=True)
            if result.returncode or result.stderr:
                print(result.stderr)
                return result.returncode or 1
    return 2 if missing else 0


if __name__ == "__main__":
    raise SystemExit(main())
