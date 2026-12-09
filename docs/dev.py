"""Restart the Docker dev server when its startup inputs change."""

import os
from pathlib import Path
import signal
import subprocess
import sys
import time


def inputs(extra=()):
    files = {}
    for pattern in (
        "Makefile", "compose.yaml", "composer.json", "composer.lock", "monorepo.php",
        "docs/catalog.php", "docs/package*.json", "tools/monorepo/src/**/*.php",
        "packages/*/package.php", "packages/*/README.md", "packages/*/docs/reference.md",
        "packages/*/docs/chapters/*.md", "docs/guides/*.md",
        *extra,
    ):
        for path in Path(".").glob(pattern):
            try:
                # VitePress watches reference contents. The generator checks existence.
                files[path] = None if path.name == "reference.md" else path.stat().st_mtime_ns
            except FileNotFoundError:
                pass
    return files


def serve(make):
    while True:
        previous = inputs()
        server = subprocess.Popen([make, "docs-serve"], stdin=subprocess.DEVNULL, start_new_session=True)
        try:
            while inputs() == previous:
                if server.poll() is not None:
                    print("Documentation server stopped. Waiting for an input change.", flush=True)
                    # When startup fails, VitePress cannot watch its own inputs.
                    native = ("docs/.vitepress/*.mjs", "docs/.vitepress/theme/**/*",
                              "docs/public/**/*", "CONTRIBUTING.md", "SECURITY.md")
                    failed = inputs(native)
                    while inputs() == previous and inputs(native) == failed:
                        time.sleep(0.5)
                    break
                time.sleep(0.5)
        finally:
            if server.poll() is None:
                os.killpg(server.pid, signal.SIGTERM)
                server.wait()


if __name__ == "__main__":
    signal.signal(signal.SIGTERM, signal.default_int_handler)
    try:
        serve(sys.argv[1])
    except KeyboardInterrupt:
        pass
