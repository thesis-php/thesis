"""Export package documentation for exact releases and maintained minor series."""

import json
from pathlib import Path
import re
import shutil
import subprocess


def git(*args):
    return subprocess.check_output(["git", *args])


def series_source(tag):
    prefix = tag + "-docs-"
    tags = git("tag", "--list", prefix + "*").decode().splitlines()
    revisions = [int(t[len(prefix):]) for t in tags if re.fullmatch(r"[1-9][0-9]*", t[len(prefix):])]
    return prefix + str(max(revisions)) if revisions else tag


def export(name, version, ref):
    root = f"packages/{name}/"
    paths = git("ls-tree", "-rz", "--name-only", ref, "--",
                root + "README.md", root + "docs", root + "assets")
    for path in paths.decode().split("\0"):
        if path:
            target = archive / name / version / path.removeprefix(root)
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(git("show", f"{ref}:{path}"))


archive = Path("docs/.releases")
if archive.exists():
    shutil.rmtree(archive)
archive.mkdir()
packages = {pkg["dir"] for group in json.loads(Path("docs/catalog.json").read_text()).values() for pkg in group}
versions = {name: {} for name in packages}
for tag in git("tag", "--sort=-version:refname", "--list", "*/v*").decode().splitlines():
    name, version = tag.split("/", 1)
    match = re.fullmatch(r"v(\d+\.\d+)\.\d+(-(alpha|beta|RC)\d+)?", version)
    if name not in packages or not match:
        continue
    export(name, version, tag)
    series = match[1] + ".x"
    if not match[2] and series not in versions[name]:
        ref = series_source(tag)
        versions[name][series] = ref
        if ref == tag:
            (archive / name / series).symlink_to(version, target_is_directory=True)
        else:
            export(name, series, ref)
    versions[name][version] = tag
(archive / "versions.json").write_text(json.dumps(versions))
