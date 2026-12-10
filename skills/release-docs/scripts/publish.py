"""Publish one immutable documentation revision from the monorepo root."""

import argparse
import re
import subprocess
import sys


def git(*args):
    return subprocess.check_output(["git", *args], text=True).strip()


def publish(package, version, commit):
    if not re.fullmatch(r"[a-z][a-z0-9-]*", package):
        sys.exit("Expected a component directory name.")
    source = git("rev-parse", "--verify", "--end-of-options", commit + "^{commit}")
    remote = git("remote", "get-url", "--push", "origin")
    prefix = f"refs/tags/{package}/"
    refs = git("ls-remote", "--refs", "--tags", "--sort=-version:refname", remote, prefix + "v*")
    tags = {}
    for line in refs.splitlines():
        oid, ref = line.split()
        tags[ref[len(prefix):]] = oid
    stable = [v for v in tags if re.fullmatch(r"v[0-9]+\.[0-9]+\.[0-9]+", v)]
    if not stable:
        sys.exit(f"No stable release of {package} on origin.")
    version = version or stable[0]
    if version not in stable:
        sys.exit(f"Unknown stable release {package}/{version} on origin.")

    docs = version + "-docs-"
    number = max((int(v[len(docs):]) for v in tags if v.startswith(docs)
                  and re.fullmatch(r"[1-9][0-9]*", v[len(docs):])), default=0)
    previous = docs + str(number) if number else version
    git("fetch", "--no-tags", "--no-write-fetch-head", remote, prefix + previous)
    root = f"packages/{package}/"
    git("cat-file", "-e", source + ":" + root + "README.md")
    paths = [root + path for path in ("README.md", "docs", "assets")]
    if not git("diff", "--name-only", tags[previous], source, "--", *paths):
        print(f"Documentation matches {package}/{previous}.")
        return

    tag = f"{package}/{docs}{number + 1}"
    ref = "refs/tags/" + tag
    if git("tag", "--list", tag):
        if git("rev-parse", ref) != source:
            sys.exit(f"Local tag {tag} already points to another commit.")
    else:
        git("tag", "--no-sign", tag, source)
    git("push", "--no-follow-tags", remote, f"{ref}:{ref}")
    print(f"Published {tag} at {source}.", flush=True)

    # GitHub runs push workflows from the tagged commit, which may predate the trigger.
    if not git("ls-tree", "--name-only", source, "--", ".github/workflows/docs-tag.yaml"):
        dispatch = ["gh", "workflow", "run", "docs.yaml", "--repo", remote, "--ref", "main"]
        if subprocess.run(dispatch).returncode:
            sys.exit(f"{tag} is published. Retry the Pages dispatch for origin on main.")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("package")
    parser.add_argument("--version", help="existing stable release, e.g. v0.4.0 (default: newest on origin)")
    parser.add_argument("--commit", default="HEAD", help="documentation source (default: HEAD)")
    args = parser.parse_args()
    publish(args.package, args.version, args.commit)
