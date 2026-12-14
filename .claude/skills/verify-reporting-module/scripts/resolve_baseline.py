#!/usr/bin/env python3
"""Resolve report-review revisions without changing the repository.

Exit 0: resolved source baseline. Exit 1: invalid input or Git failure.
Exit 2: unresolved baseline or a release artifact is required.
"""

import argparse
import json
import re
import subprocess
from pathlib import Path, PurePosixPath


class ResolutionError(Exception):
    """An input cannot be resolved safely."""


def git(repo, *args, optional=False):
    result = subprocess.run(
        ["git", "-C", str(repo), *args],
        text=True,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
        check=False,
    )
    if result.returncode:
        if optional:
            return None
        raise ResolutionError(result.stderr.strip() or "Git command failed")
    return result.stdout.rstrip("\n")


def commit(repo, ref, optional=False):
    if not ref or not ref.strip():
        raise ResolutionError("Commit references must not be empty")
    return git(repo, "rev-parse", "--verify", "--end-of-options", ref + "^{commit}", optional=optional)


def resolve(args):
    repo = Path(args.repo).expanduser().resolve()
    root = git(repo, "rev-parse", "--show-toplevel")
    target = commit(repo, args.to_ref)
    changes = git(repo, "status", "--porcelain=v1", "--untracked-files=normal")
    result = {
        "repository": root,
        "target": {"ref": args.to_ref, "commit": target},
        "worktree": {"dirty": bool(changes), "status": changes.splitlines()},
        "baseline": {},
        "warnings": [],
    }
    if changes:
        result["warnings"].append("Uncommitted changes are excluded from both resolved revisions.")
    if args.from_ref is not None:
        result["baseline"] = {
            "selection": "explicit-ref",
            "status": "resolved",
            "ref": args.from_ref,
            "commit": commit(repo, args.from_ref),
        }
        return result

    path = PurePosixPath(args.readme)
    if path.is_absolute() or ".." in path.parts or args.readme in ("", "."):
        raise ResolutionError("--readme must be a repository-relative file path without '..'")
    baseline = {
        "selection": "readme-stable-tag",
        "status": "unresolved",
        "readme": str(path),
        "readme_commit": target,
    }
    result["baseline"] = baseline
    readme = git(repo, "show", target + ":" + str(path), optional=True)
    if readme is None:
        baseline["reason"] = "readme-missing-at-target"
        return result
    versions = sorted(set(re.findall(r"^[ \t]*Stable[ \t]+tag[ \t]*:[ \t]*(.*?)[ \t]*$", readme, flags=re.I | re.M)))
    if len(versions) != 1:
        baseline["reason"] = "stable-tag-missing" if not versions else "stable-tag-ambiguous"
        baseline["values"] = versions
        return result
    version = versions[0]
    baseline["version"] = version
    if not re.fullmatch(r"[0-9]+(?:\.[0-9]+)+(?:[-+._][A-Za-z0-9][A-Za-z0-9._+\-]*)?", version):
        baseline["reason"] = "stable-tag-is-not-a-release-version"
        return result

    candidates = []
    for name in (version, "v" + version):
        ref = "refs/tags/" + name
        sha = commit(repo, ref, optional=True)
        if sha:
            candidates.append({"tag": name, "ref": ref, "commit": sha})
    if not candidates:
        baseline.update(status="needs-release-artifact", reason="no-exact-local-release-tag")
        return result
    if len({candidate["commit"] for candidate in candidates}) > 1:
        baseline.update(reason="exact-release-tags-disagree", candidates=candidates)
        return result
    baseline.update(status="resolved", **candidates[0])
    if len(candidates) > 1:
        baseline["equivalent_tags"] = [candidate["tag"] for candidate in candidates]
    result["warnings"].append(
        "An exact local tag resolves the source revision. Verify release-artifact identity separately when comparing installed releases."
    )
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", required=True, help="Repository path")
    parser.add_argument("--from-ref", help="Explicit baseline commit or ref; overrides release discovery")
    parser.add_argument("--to-ref", default="HEAD", help="Target commit or ref (default: HEAD)")
    parser.add_argument("--readme", default="readme.txt", help="Repository-relative readme at the target commit")
    args = parser.parse_args()
    try:
        result = resolve(args)
    except (OSError, ResolutionError) as error:
        print(json.dumps({"status": "error", "error": str(error)}, indent=2))
        return 1
    print(json.dumps(result, indent=2))
    return 0 if result["baseline"]["status"] == "resolved" else 2


if __name__ == "__main__":
    raise SystemExit(main())
