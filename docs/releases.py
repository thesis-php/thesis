"""Export the documentation of local package tags for one VitePress build."""

import json
from pathlib import Path
import re
import shutil
import subprocess


def git(*args):
    return subprocess.check_output(["git", *args])


archive = Path("docs/.releases")
if archive.exists():
    shutil.rmtree(archive)
archive.mkdir()
packages = {pkg["dir"] for group in json.loads(Path("docs/catalog.json").read_text()).values() for pkg in group}
versions = {name: [] for name in packages}
for tag in git("tag", "--sort=-version:refname", "--list", "*/v*").decode().splitlines():
    name, version = tag.split("/", 1)
    if name not in packages or not re.fullmatch(r"v\d+\.\d+\.\d+(?:-(?:alpha|beta|RC)\d+)?", version):
        continue
    root = f"packages/{name}/"
    paths = git("ls-tree", "-rz", "--name-only", tag, "--",
                root + "README.md", root + "docs", root + "assets")
    for path in paths.decode().split("\0"):
        if path:
            target = archive / tag / path.removeprefix(root)
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(git("show", f"{tag}:{path}"))
    versions[name].append(version)
(archive / "versions.json").write_text(json.dumps(versions))
