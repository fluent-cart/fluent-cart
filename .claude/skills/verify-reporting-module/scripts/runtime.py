#!/usr/bin/env python3
"""Build, query, and remove the isolated runtimes for one reporting review.

Subcommands: find-site, init, setup, sql, rollback, wp, phase, timing, down.
Every subcommand prints JSON. Exit 0: done. Exit 1: failure with a message.
Exit 2: init needs answers from the user (see "questions").
"""

import argparse
import concurrent.futures
import contextlib
import datetime
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import shlex
import shutil
import socket
import subprocess
import sys
import threading
import time
import urllib.request
import zipfile

SKILL_DIR = Path(__file__).resolve().parent.parent
SCRIPT = Path(__file__).resolve()
FREE_SLUG = "fluent-cart"
PRO_SLUG = "fluent-cart-pro"
ADMIN_USER = "fc-audit-admin"
GATEWAY_IMAGE = "alpine/socat"
PREREQUISITES = ["docker", "git", "node", "pnpm", "wp"]
SETUP_STAGES = ["snapshot", "target-build", "baseline-build", "database", "wordpress", "admins", "browser-check", "freeze"]
STAGE_DEPENDENCIES = {
    "snapshot": [],
    "target-build": [],
    "baseline-build": [],
    "database": ["snapshot"],
    "wordpress": ["database", "target-build", "baseline-build"],
    "admins": ["wordpress"],
    "browser-check": ["admins"],
    "freeze": ["browser-check"],
}


class Failure(Exception):
    """A step failed; the message names what is missing or what broke."""


class NeedsInput(Exception):
    def __init__(self, questions):
        super().__init__("needs input")
        self.questions = questions


def now():
    return datetime.datetime.now(datetime.timezone.utc).isoformat(timespec="seconds").replace("+00:00", "Z")


def emit(value, code=0):
    print(json.dumps(value, indent=2))
    raise SystemExit(code)


def run(cmd, cwd=None, env=None, log=None, input=None, capture=False, what=None):
    """Run a command. Its output goes to the log file, or is returned when capture is set."""
    label = what or Path(str(cmd[0])).name
    stdout = subprocess.PIPE if capture else (log or subprocess.DEVNULL)
    try:
        result = subprocess.run(
            [str(part) for part in cmd], cwd=cwd, env=env, input=input,
            stdout=stdout, stderr=subprocess.PIPE if capture or not log else log,
            text=isinstance(input, str) or capture or input is None,
        )
    except FileNotFoundError as error:
        raise Failure(f"{label}: command not found ({error.filename}).") from error
    if result.returncode:
        detail = (result.stderr or "").strip()[-1500:] if capture or not log else ""
        where = f" See {log.name}." if log else ""
        raise Failure(f"{label} exited {result.returncode}.{where} {detail}".strip())
    return result.stdout if capture else None


def command(name, folder):
    return shlex.join(["python3", str(SCRIPT), name, "--run", str(folder)])


def git(repo, *args):
    return run(["git", "-C", repo, *args], capture=True, what="git " + args[0]).strip()


def sha256_file(path):
    digest = hashlib.sha256()
    with open(path, "rb") as handle:
        for block in iter(lambda: handle.read(1 << 20), b""):
            digest.update(block)
    return digest.hexdigest()


def write_private(path, value):
    path.parent.mkdir(parents=True, exist_ok=True)
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w") as handle:
        handle.write(value)
    os.chmod(path, 0o600)


def require_tools(names):
    missing = [name for name in names if not shutil.which(name)]
    if missing:
        raise Failure("Missing prerequisite: " + ", ".join(missing) + ". Install it, then run the command again.")


def require_docker():
    require_tools(["docker"])
    if subprocess.run(["docker", "info"], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode:
        raise Failure("Docker is installed but its daemon is not reachable. Start Docker, then run the command again.")
    if subprocess.run(["docker", "compose", "version"], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode:
        raise Failure("Missing prerequisite: the Docker Compose plugin (`docker compose`).")


# ---------------------------------------------------------------- run state

@contextlib.contextmanager
def state_lock(runtime):
    with open(runtime / "run.lock", "w") as handle:
        fcntl.flock(handle, fcntl.LOCK_EX)
        yield


def write_state(path, state):
    tmp = path.with_name(f"run.{os.getpid()}.{threading.get_ident()}.tmp")
    tmp.write_text(json.dumps(state, indent=2))
    tmp.replace(path)


class Run:
    def __init__(self, folder):
        folder = Path(folder).expanduser().resolve()
        if folder.name == "runtime":
            folder = folder.parent
        self.folder = folder
        self.runtime = folder / "runtime"
        self.state_path = self.runtime / "run.json"
        self.lock = threading.Lock()
        if not self.state_path.exists():
            raise Failure(f"No run state at {self.state_path}. Run `runtime.py init` first.")
        self.state = json.loads(self.state_path.read_text())

    @contextlib.contextmanager
    def update(self):
        with self.lock, state_lock(self.runtime):
            self.state = json.loads(self.state_path.read_text())
            yield self.state
            write_state(self.state_path, self.state)

    def secrets(self):
        return json.loads((self.runtime / "credentials.json").read_text())

    def compose(self, *args):
        return ["docker", "compose", "-p", self.state["compose_project"], "-f", self.runtime / "compose.json",
                "--env-file", self.runtime / ".env", *args]

    def sides(self):
        return [side for side in ("target", "baseline") if self.state["sides"].get(side)]

    def phase(self, name, event, status=None):
        with self.update() as state:
            phases = state["timing"]["phases"]
            if event == "start":
                phases.append({"name": name, "started_at": now()})
            else:
                open_phase = next((p for p in reversed(phases) if p["name"] == name and "finished_at" not in p), None)
                if open_phase is None:
                    raise Failure(f"Phase {name!r} has no recorded start.")
                open_phase["finished_at"] = now()
                if status:
                    open_phase["status"] = status


# ---------------------------------------------------------------- discovery

def is_free_repo(path):
    return path is not None and (path / "fluent-cart.php").is_file() and (path / ".git").exists()


def toplevel(path):
    result = subprocess.run(["git", "-C", str(path), "rev-parse", "--show-toplevel"], capture_output=True, text=True)
    return Path(result.stdout.strip()).resolve() if result.returncode == 0 else None


def resolve_free(explicit):
    if explicit:
        repo = toplevel(Path(explicit).expanduser())
        if not is_free_repo(repo):
            raise Failure(f"{explicit} is not a FluentCart Free git repository (no fluent-cart.php at its top level).")
        return repo
    for start in (Path.cwd(), SKILL_DIR):
        repo = toplevel(start)
        if is_free_repo(repo):
            return repo
    raise NeedsInput([{"id": "free", "question": "Which folder is the FluentCart Free repository?", "answer_with": "--free PATH"}])


def link_target(entry):
    """The path an entry points at, one hop only, with its parent folders resolved."""
    if not entry.is_symlink():
        return entry.resolve()
    target = Path(os.readlink(entry))
    if not target.is_absolute():
        target = entry.parent / target
    return Path(os.path.realpath(target.parent)) / target.name


def find_sites(free, levels=4, depth=2):
    skip = {"node_modules", "vendor", "wp-content", "wp-admin", "wp-includes"}
    roots = set()
    if free.parent.name == "plugins" and free.parent.parent.name == "wp-content":
        roots.add(free.parent.parent.parent)
    for ancestor in list(free.parents)[:levels]:
        stack = [(ancestor, 0)]
        while stack:
            folder, level = stack.pop()
            if (folder / "wp-load.php").is_file():
                roots.add(folder.resolve())
                continue
            if level >= depth:
                continue
            try:
                children = [entry for entry in os.scandir(folder) if entry.is_dir(follow_symlinks=False)]
            except OSError:
                continue
            for child in children:
                if not child.name.startswith(".") and child.name not in skip:
                    stack.append((Path(child.path), level + 1))
    candidates = []
    for root in sorted(roots):
        entry = root / "wp-content" / "plugins" / free.name
        if not entry.exists() or entry.resolve() != free:
            continue
        config = root / "wp-config.php" if (root / "wp-config.php").is_file() else root.parent / "wp-config.php"
        pro_entry = root / "wp-content" / "plugins" / PRO_SLUG
        pro_repo = free.parent / PRO_SLUG
        candidates.append({
            "root": str(root),
            "wp_config": str(config) if config.is_file() else None,
            "direct": link_target(entry) == free,
            "pro_linked": pro_entry.exists() and pro_entry.resolve() == pro_repo.resolve(),
        })
    direct = [c for c in candidates if c["direct"] and c["wp_config"]]
    return {"free": str(free), "candidates": candidates, "selected": direct[0]["root"] if len(direct) == 1 else None}


def free_port():
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


def pin(repo, ref):
    sha = git(repo, "rev-parse", "--verify", "--end-of-options", ref + "^{commit}")
    status = run(["git", "-C", repo, "status", "--porcelain=v1", "--untracked-files=normal"], capture=True, what="git status")
    return {"repository": str(repo), "ref": ref, "commit": sha, "uncommitted": status.splitlines()}


def baseline_for(free, pro, args):
    resolver = [sys.executable, Path(__file__).with_name("resolve_baseline.py"), "--repo", free, "--to-ref", args.to_ref]
    if args.from_ref:
        resolver += ["--from-ref", args.from_ref]
    result = subprocess.run([str(part) for part in resolver], capture_output=True, text=True)
    resolved = json.loads(result.stdout)
    if resolved.get("status") == "error":
        raise Failure("Baseline resolution failed: " + resolved["error"])
    base = resolved["baseline"]
    if base["status"] != "resolved":
        raise NeedsInput([{
            "id": "baseline",
            "question": f"The baseline did not resolve ({base.get('reason')}). Which release version or commit is the baseline?",
            "answer_with": "--from-ref REF (and --pro-from-ref REF when Pro is reviewed)",
        }])
    side = {"selection": base["selection"], "free": {"repository": str(free), "ref": base.get("tag") or base["ref"], "commit": base["commit"]}}
    if base["selection"] == "readme-stable-tag":
        side["kind"] = "release"
        side["version"] = base["version"]
    else:
        side["kind"] = "commit"
    if pro:
        pro_ref = args.pro_from_ref or (base.get("tag") if side["kind"] == "release" else None)
        if not pro_ref:
            raise NeedsInput([{"id": "pro-baseline", "question": "Which Pro commit pairs with the Free baseline commit?", "answer_with": "--pro-from-ref REF"}])
        try:
            side["pro"] = {"repository": str(pro), "ref": pro_ref, "commit": git(pro, "rev-parse", "--verify", "--end-of-options", pro_ref + "^{commit}")}
        except Failure as error:
            raise NeedsInput([{"id": "pro-baseline", "question": f"Pro has no ref {pro_ref!r}. Which Pro commit pairs with the Free baseline?", "answer_with": "--pro-from-ref REF"}]) from error
    return side


def cmd_find_site(args):
    emit(find_sites(resolve_free(args.free)))


def cmd_init(args):
    started_at = now()
    questions = []
    free = resolve_free(args.free)
    out = Path(args.out).expanduser().resolve() if args.out else free.parent / "audits"
    target_free = pin(free, args.to_ref)
    short = target_free["commit"][:7]
    folder = out / f"reports-{started_at[:10]}-{short}"
    previous = folder / "runtime" / "run.json"
    if previous.exists():
        earlier = json.loads(previous.read_text())
        if earlier.get("status") == "needs-input":
            started_at = earlier["timing"]["started_at"]
        else:
            folder = out / f"reports-{started_at[:10]}-{short}-{started_at[11:19].replace(':', '')}"

    pro = None
    if not args.free_alone:
        candidate = Path(args.pro).expanduser().resolve() if args.pro else free.parent / PRO_SLUG
        pro = toplevel(candidate) if candidate.is_dir() else None
        if pro is None or not (pro / "fluent-cart-pro.php").is_file():
            pro = None
            questions.append({"id": "pro", "question": f"FluentCart Pro is not a git repository at {candidate}. Where is it, or should the review cover Free alone?", "answer_with": "--pro PATH or --free-alone"})

    site = None
    if args.site:
        site = {"root": str(Path(args.site).expanduser().resolve()), "selection": "user"}
    else:
        found = find_sites(free)
        if found["selected"]:
            site = {"root": found["selected"], "selection": "discovered", "candidates": found["candidates"]}
        else:
            reason = "none" if not found["candidates"] else "several"
            questions.append({"id": "site", "question": f"Found {reason} local WordPress site loading {free}. Which site's database is the snapshot?", "candidates": found["candidates"], "answer_with": "--site WORDPRESS_ROOT"})

    baseline = None
    try:
        baseline = baseline_for(free, pro, args)
    except NeedsInput as needs:
        questions.extend(needs.questions)

    runtime = folder / "runtime"
    runtime.mkdir(parents=True, exist_ok=True)
    os.chmod(runtime, 0o700)
    stamp = started_at[11:19].replace(":", "")
    state = {
        "status": "needs-input" if questions else "initialized",
        "skill": "verify-reporting-module",
        "folder": str(folder),
        "compose_project": f"fc-reports-{short}-{stamp}",
        "timing": {"started_at": started_at, "phases": []},
        "questions": questions,
        "site": site,
        "sides": {
            "target": {"free": target_free, "pro": pin(pro, args.pro_to_ref) if pro else None, "port": free_port()},
            "baseline": dict(baseline, port=free_port()) if baseline else None,
        },
        "stages": {},
    }
    for side in ("target", "baseline"):
        if state["sides"][side]:
            state["sides"][side]["url"] = f"http://127.0.0.1:{state['sides'][side]['port']}"
    with state_lock(runtime):
        write_state(runtime / "run.json", state)
    if questions:
        emit({"status": "needs-input", "run": str(folder), "questions": questions}, 2)
    credentials = {
        "database": {"root_password": secrets.token_hex(16), "readonly_user": "fc_ro", "readonly_password": secrets.token_hex(16)},
        "admins": {side: {"username": ADMIN_USER, "password": secrets.token_urlsafe(18)} for side in ("target", "baseline")},
    }
    write_private(runtime / "credentials.json", json.dumps(credentials, indent=2))
    write_private(runtime / ".env", f"FC_DB_ROOT_PASSWORD={credentials['database']['root_password']}\nFC_DB_RO_PASSWORD={credentials['database']['readonly_password']}\n")
    emit({
        "status": "initialized",
        "run": str(folder),
        "started_at": started_at,
        "target": {"free": target_free["commit"], "pro": state["sides"]["target"]["pro"] and state["sides"]["target"]["pro"]["commit"]},
        "uncommitted_excluded": {"free": target_free["uncommitted"], "pro": state["sides"]["target"]["pro"] and state["sides"]["target"]["pro"]["uncommitted"]},
        "baseline": baseline,
        "site": site["root"],
        "urls": {side: state["sides"][side]["url"] for side in ("target", "baseline") if state["sides"][side]},
        "next": command("setup", folder),
    })


# ---------------------------------------------------------------- setup stages

def wp_host(site, *args):
    output = run(["wp", *args, "--path=" + site, "--skip-plugins", "--skip-themes"], capture=True, what="wp " + args[0])
    lines = [line for line in output.splitlines() if line.strip()]
    return lines[-1] if lines else ""


def stage_snapshot(r, log):
    site = r.state["site"]["root"]
    os.chmod(r.runtime, 0o700)
    folder = r.runtime / "snapshot"
    folder.mkdir(mode=0o700, exist_ok=True)
    os.chmod(folder, 0o700)
    dump = folder / "source.sql"
    prefix = wp_host(site, "config", "get", "table_prefix")
    server = wp_host(site, "db", "query", "SELECT VERSION(), @@GLOBAL.sql_mode, @@GLOBAL.time_zone, @@system_time_zone", "--skip-column-names", "--batch").split("\t")
    run(["wp", "db", "export", dump, "--path=" + site, "--single-transaction", "--quick"], log=log, what="wp db export")
    os.chmod(dump, 0o600)
    header = []
    with open(dump, "r", errors="replace") as handle:
        for line in handle:
            if not line.startswith("--") and header:
                break
            header.append(line.rstrip("\n"))
    wordpress = wp_host(site, "core", "version")
    php = json.loads(run(["wp", "cli", "info", "--format=json"], capture=True, what="wp cli info").strip().splitlines()[-1])["php_version"]
    php_minor = ".".join(php.split(".")[:2])
    version = server[0]
    family = "mariadb" if "mariadb" in version.lower() else "mysql"
    major = ".".join(re.match(r"(\d+)\.(\d+)", version).groups())
    snapshot = {
        "site": site,
        "database": wp_host(site, "config", "get", "DB_NAME"),
        "wordpress": wordpress,
        "php": php,
        "method": "wp db export --single-transaction --quick (WordPress not loaded; one consistent read)",
        "file": str(dump.relative_to(r.folder)),
        "size_bytes": dump.stat().st_size,
        "sha256": sha256_file(dump),
        "server_version": version,
        "server_sql_mode": server[1] if len(server) > 1 else None,
        "server_time_zone": server[2:] if len(server) > 2 else None,
        "table_prefix": prefix,
        "header": header,
        "exported_at": now(),
    }
    with r.update() as state:
        state["snapshot"] = snapshot
        state["database"] = {"family": family, "image": f"{family}:{major}"}
        state["images"] = {"wordpress": f"wordpress:{wordpress}-php{php_minor}-apache", "cli": f"wordpress:cli-php{php_minor}"}


def export_tree(repo, sha, dest, scratch):
    """Write the commit's full tree. git archive would honour export-ignore, which drops build sources."""
    if dest.exists():
        shutil.rmtree(dest)
    dest.mkdir(parents=True)
    env = dict(os.environ, GIT_INDEX_FILE=str(scratch))
    run(["git", "-C", repo, "read-tree", sha], env=env, what="git read-tree")
    run(["git", "-C", repo, "--work-tree=" + str(dest), "checkout-index", "--all", "--force"], env=env, what="git checkout-index")
    scratch.unlink(missing_ok=True)
    return git(repo, "rev-parse", sha + "^{tree}")


def manifest(plugin_dir, out_path):
    rows = []
    for path in sorted(plugin_dir.rglob("*")):
        rel = path.relative_to(plugin_dir).as_posix()
        if path.is_file() and not rel.startswith("node_modules/") and "/node_modules/" not in rel:
            rows.append(f"{sha256_file(path)}  {rel}")
    text = "\n".join(rows) + "\n"
    out_path.parent.mkdir(parents=True, exist_ok=True)
    out_path.write_text(text)
    assets = "\n".join(row for row in rows if row.split("  ", 1)[1].startswith("assets/")) + "\n"
    return {
        "files": len(rows),
        "tree_sha256": hashlib.sha256(text.encode()).hexdigest(),
        "assets_sha256": hashlib.sha256(assets.encode()).hexdigest(),
        "manifest": str(out_path),
    }


def build(plugin_dir, log, repo):
    build_inputs = {}
    local_workspace = Path(repo) / "pnpm-workspace.yaml"
    if (plugin_dir / "pnpm-lock.yaml").exists() and not (plugin_dir / "pnpm-workspace.yaml").exists() and local_workspace.is_file():
        # Without the checkout's uncommitted allowBuilds list, pnpm refuses dependency build scripts (ERR_PNPM_IGNORED_BUILDS).
        shutil.copyfile(local_workspace, plugin_dir / "pnpm-workspace.yaml")
        build_inputs["pnpm-workspace.yaml"] = {"source": "uncommitted file in the checkout", "sha256": sha256_file(local_workspace)}
    workspace = plugin_dir / "pnpm-workspace.yaml"
    if workspace.is_file() and "publicHoistPattern" not in workspace.read_text():
        # Pro at HEAD and at the 2.2.0 tag imports postcss without declaring it; pnpm 12 reads the hoist only from this file.
        with workspace.open("a") as handle:
            handle.write("\npublicHoistPattern:\n  - postcss\n")
        build_inputs["publicHoistPattern"] = ["postcss"]
    if (plugin_dir / "pnpm-lock.yaml").exists():
        manager = "pnpm"
    elif (plugin_dir / "yarn.lock").exists():
        manager = "yarn"
    elif (plugin_dir / "package-lock.json").exists():
        manager = "npm"
    else:
        raise Failure(f"{plugin_dir.name}: no lockfile names a package manager.")
    lockfile = {"pnpm": "pnpm-lock.yaml", "yarn": "yarn.lock", "npm": "package-lock.json"}[manager]
    before = sha256_file(plugin_dir / lockfile)
    scripts = json.loads((plugin_dir / "package.json").read_text()).get("scripts", {})
    if "build" not in scripts:
        raise Failure(f"{plugin_dir.name}: package.json has no build script.")
    env = {key: value for key, value in os.environ.items() if key != "CI"}
    install = {"pnpm": ["pnpm", "install", "--no-frozen-lockfile"], "yarn": ["yarn", "install"], "npm": ["npm", "install"]}[manager]
    log.write(f"\n### {plugin_dir.name}: {' '.join(install)}\n".encode())
    log.flush()
    try:
        run(install, cwd=plugin_dir, env=env, log=log, what=f"{plugin_dir.name} {manager} install")
    except Failure as error:
        if manager == "pnpm" and not (plugin_dir / "pnpm-workspace.yaml").exists():
            raise Failure(f"{error} Neither the pinned commit nor the checkout has a pnpm-workspace.yaml, so pnpm may refuse "
                          "dependency build scripts (ERR_PNPM_IGNORED_BUILDS). Ask the user for one with an allowBuilds list.") from error
        raise
    log.write(f"\n### {plugin_dir.name}: {manager} run build\n".encode())
    log.flush()
    run([manager, "run", "build"], cwd=plugin_dir, env=env, log=log, what=f"{plugin_dir.name} {manager} run build")
    return {"package_manager": manager, "build_script": scripts["build"], "build_inputs": build_inputs,
            "lockfile_changed_by_install": sha256_file(plugin_dir / lockfile) != before}


def build_side(r, log, side, sources):
    """sources: list of (slug, repository, commit, folder, build?) built in parallel after export."""
    record = {}
    for slug, repo, sha, folder, _ in sources:
        record[slug] = {"commit": sha, "tree": export_tree(repo, sha, folder, r.runtime / f".index-{side}-{slug}"), "path": str(folder.relative_to(r.folder))}
    with concurrent.futures.ThreadPoolExecutor() as pool:
        jobs = {slug: pool.submit(build, folder, log, repo) for slug, repo, _, folder, wanted in sources if wanted}
        for slug, job in jobs.items():
            record[slug]["build"] = job.result()
    return record


def stage_target_build(r, log):
    side = r.state["sides"]["target"]
    sources = [(FREE_SLUG, side["free"]["repository"], side["free"]["commit"], r.runtime / "target" / FREE_SLUG, True)]
    if side["pro"]:
        sources.append((PRO_SLUG, side["pro"]["repository"], side["pro"]["commit"], r.runtime / "target" / PRO_SLUG, True))
    record = build_side(r, log, "target", sources)
    with r.update() as state:
        state["sides"]["target"]["plugins"] = {slug: {**record[slug], "mount": f"./target/{slug}"} for slug in record}


def fetch(url, dest):
    request = urllib.request.Request(url, headers={"User-Agent": "verify-reporting-module"})
    with urllib.request.urlopen(request, timeout=120) as response, open(dest, "wb") as handle:
        shutil.copyfileobj(response, handle)


def wordpress_org_free(r, version, log):
    downloads = r.runtime / "downloads"
    downloads.mkdir(exist_ok=True)
    url = f"https://downloads.wordpress.org/plugin/{FREE_SLUG}.{version}.zip"
    checksums_url = f"https://downloads.wordpress.org/plugin-checksums/{FREE_SLUG}/{version}.json"
    archive = downloads / f"{FREE_SLUG}.{version}.zip"
    try:
        fetch(url, archive)
        fetch(checksums_url, downloads / "checksums.json")
    except OSError as error:
        raise Failure(f"Download from wordpress.org failed: {error}") from error
    published = json.loads((downloads / "checksums.json").read_text())
    if published.get("version") != version:
        raise Failure(f"wordpress.org checksums describe version {published.get('version')}, not {version}.")
    expected = published["files"]
    dest = r.runtime / "baseline" / FREE_SLUG
    if dest.exists():
        shutil.rmtree(dest)
    mismatched, unlisted = [], []
    with zipfile.ZipFile(archive) as bundle:
        names = [info for info in bundle.infolist() if not info.is_dir()]
        seen = set()
        for info in names:
            if not info.filename.startswith(FREE_SLUG + "/") or ".." in Path(info.filename).parts:
                raise Failure(f"Unexpected path in the release zip: {info.filename}")
            rel = info.filename[len(FREE_SLUG) + 1:]
            data = bundle.read(info)
            entry = expected.get(rel)
            if entry is None:
                unlisted.append(rel)
                continue
            allowed = entry["sha256"] if isinstance(entry["sha256"], list) else [entry["sha256"]]
            if hashlib.sha256(data).hexdigest() not in allowed:
                mismatched.append(rel)
            seen.add(rel)
            target = dest / rel
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(data)
        missing = sorted(set(expected) - seen)
    if mismatched or unlisted or missing:
        raise Failure(f"The release zip does not match wordpress.org checksums: {len(mismatched)} differ, {len(unlisted)} unlisted, {len(missing)} missing.")
    header = (dest / "fluent-cart.php").read_text(errors="replace")
    declared = re.search(r"^[ \t*]*Version:\s*(\S+)", header, re.M)
    if not declared or declared.group(1) != version:
        raise Failure(f"The release zip declares version {declared and declared.group(1)}, not {version}.")
    return {
        "source": "wordpress.org release package",
        "url": url,
        "sha256": sha256_file(archive),
        "checksums_url": checksums_url,
        "files_verified": len(seen),
        "path": str(dest.relative_to(r.folder)),
        "mount": f"./baseline/{FREE_SLUG}",
    }


def stage_baseline_build(r, log):
    side = r.state["sides"].get("baseline")
    if not side:
        return
    plugins = {}
    if side["kind"] == "release":
        plugins[FREE_SLUG] = wordpress_org_free(r, side["version"], log)
        if side.get("pro"):
            # Pro's module build reads ../fluent-cart, so Free source at the same tag sits beside it for the build only.
            folder = r.runtime / "baseline-build"
            record = build_side(r, log, "baseline", [
                (FREE_SLUG, side["free"]["repository"], side["free"]["commit"], folder / FREE_SLUG, False),
                (PRO_SLUG, side["pro"]["repository"], side["pro"]["commit"], folder / PRO_SLUG, True),
            ])
            plugins[PRO_SLUG] = {**record[PRO_SLUG], "mount": f"./baseline-build/{PRO_SLUG}",
                                 "identity": "Built from the release tag: source identity only, not the released Pro package."}
    else:
        sources = [(FREE_SLUG, side["free"]["repository"], side["free"]["commit"], r.runtime / "baseline" / FREE_SLUG, True)]
        if side.get("pro"):
            sources.append((PRO_SLUG, side["pro"]["repository"], side["pro"]["commit"], r.runtime / "baseline" / PRO_SLUG, True))
        record = build_side(r, log, "baseline", sources)
        plugins = {slug: {**record[slug], "mount": f"./baseline/{slug}"} for slug in record}
    with r.update() as state:
        state["sides"]["baseline"]["plugins"] = plugins


def compose_document(r, with_wordpress):
    db = r.state["database"]
    prefix = r.state["snapshot"]["table_prefix"]
    mysql = db["family"] == "mysql"
    admin = "mysqladmin" if mysql else "mariadb-admin"
    command = ["--innodb-flush-log-at-trx-commit=2", "--innodb-buffer-pool-size=1G", "--max-allowed-packet=1G"]
    if mysql:
        command.append("--skip-log-bin")
    services = {
        "db": {
            "image": db["image"],
            "command": command,
            "environment": {
                ("MYSQL_ROOT_PASSWORD" if mysql else "MARIADB_ROOT_PASSWORD"): "${FC_DB_ROOT_PASSWORD}",
                "FC_DB_ROOT_PASSWORD": "${FC_DB_ROOT_PASSWORD}",
                "FC_DB_RO_PASSWORD": "${FC_DB_RO_PASSWORD}",
            },
            "volumes": ["db:/var/lib/mysql", "./snapshot:/snapshot:ro"],
            "networks": ["internal"],
            "healthcheck": {
                "test": ["CMD-SHELL", f'MYSQL_PWD="$$FC_DB_ROOT_PASSWORD" {admin} ping -h 127.0.0.1 -uroot --silent'],
                "interval": "3s", "timeout": "5s", "retries": 100,
            },
        },
    }
    volumes = {"db": {}}
    for side in r.sides() if with_wordpress else []:
        info = r.state["sides"][side]
        mounts = [f"wp-{side}:/var/www/html", "./mu-plugins:/var/www/html/wp-content/mu-plugins:ro"]
        mounts += [f"{plugin['mount']}:/var/www/html/wp-content/plugins/{slug}:ro" for slug, plugin in info["plugins"].items()]
        environment = {
            "WORDPRESS_DB_HOST": "db",
            "WORDPRESS_DB_USER": "root",
            "WORDPRESS_DB_PASSWORD": "${FC_DB_ROOT_PASSWORD}",
            "WORDPRESS_DB_NAME": f"fc_{side}",
            "WORDPRESS_TABLE_PREFIX": prefix,
            "FC_AUDIT_FREE_ONLY": "0",
            "WORDPRESS_CONFIG_EXTRA": "\n".join([
                f"define('WP_HOME', '{info['url']}');",
                f"define('WP_SITEURL', '{info['url']}');",
                "define('DISABLE_WP_CRON', true);",
                "define('AUTOMATIC_UPDATER_DISABLED', true);",
                "define('WP_HTTP_BLOCK_EXTERNAL', true);",
            ]),
        }
        services[f"wp-{side}"] = {"image": r.state["images"]["wordpress"], "environment": environment, "volumes": mounts,
                                  "networks": ["internal"], "depends_on": {"db": {"condition": "service_healthy"}}}
        services[f"cli-{side}"] = {"image": r.state["images"]["cli"], "user": "33:33", "environment": environment, "volumes": mounts,
                                   "networks": ["internal"], "profiles": ["tools"]}
        services[f"gw-{side}"] = {"image": GATEWAY_IMAGE, "command": ["TCP-LISTEN:80,fork,reuseaddr", f"TCP:wp-{side}:80"],
                                  "ports": [f"127.0.0.1:{info['port']}:80"], "networks": ["internal", "ingress"],
                                  "depends_on": [f"wp-{side}"]}
        volumes[f"wp-{side}"] = {}
    return {"name": r.state["compose_project"], "services": services, "volumes": volumes,
            "networks": {"internal": {"internal": True}, "ingress": {}}}


def db_exec(r, script, log=None, capture=False, input=None, what="database command"):
    return run(r.compose("exec", "-T", "db", "sh", "-c", script), cwd=r.runtime, log=log, capture=capture, input=input, what=what)


def client(r):
    return "mysql" if r.state["database"]["family"] == "mysql" else "mariadb"


def stage_database(r, log):
    mu = r.runtime / "mu-plugins"
    mu.mkdir(exist_ok=True)
    for source in (SKILL_DIR / "assets" / "runtime" / "mu-plugins").glob("*.php"):
        shutil.copy2(source, mu / source.name)
    (r.runtime / "compose.json").write_text(json.dumps(compose_document(r, False), indent=2))
    run(r.compose("up", "-d", "--wait", "db"), cwd=r.runtime, log=log, what="docker compose up db")
    root = f'MYSQL_PWD="$FC_DB_ROOT_PASSWORD" {client(r)} -uroot --max-allowed-packet=1G'
    names = [f"fc_{side}" for side in r.sides()]
    # Recreated, not IF NOT EXISTS, so a rerun after a failed import never keeps a partial clone.
    db_exec(r, root + ' -e "' + " ".join(f"DROP DATABASE IF EXISTS {name}; CREATE DATABASE {name};" for name in names) + '"', log=log, what="recreate databases")
    with concurrent.futures.ThreadPoolExecutor() as pool:
        imports = [pool.submit(db_exec, r, f"{root} {name} < /snapshot/source.sql", log, False, None, f"import into {name}") for name in names]
        for job in imports:
            job.result()
    grants = " ".join(f"GRANT SELECT, SHOW VIEW, CREATE TEMPORARY TABLES ON {name}.* TO 'fc_ro'@'%';" for name in names)
    db_exec(r, root + " -e \"CREATE USER IF NOT EXISTS 'fc_ro'@'%' IDENTIFIED BY '$FC_DB_RO_PASSWORD'; " + grants + '"', log=log, what="create read-only user")


def wp_cli(r, side, args, input=None, free_only=False, secret_env=None, capture=True, log=None, shell=None):
    cmd = r.compose("run", "--rm", "-T", "--no-deps", "-e", f"FC_AUDIT_FREE_ONLY={1 if free_only else 0}")
    for name in secret_env or {}:
        cmd += ["-e", name]
    cmd.append(f"cli-{side}")
    cmd += ["sh", "-c", shell] if shell else ["wp", *args]
    env = dict(os.environ, **secret_env) if secret_env else None
    return run(cmd, cwd=r.runtime, env=env, input=input, capture=capture, log=log, what="wp " + (args[0] if args else "shell"))


def wait_http(url, seconds=300):
    deadline = time.time() + seconds
    while time.time() < deadline:
        try:
            with urllib.request.urlopen(url + "/wp-login.php", timeout=10) as response:
                if response.status == 200:
                    return
        except OSError:
            pass
        time.sleep(2)
    raise Failure(f"{url} did not answer within {seconds} seconds.")


def stage_wordpress(r, log):
    (r.runtime / "compose.json").write_text(json.dumps(compose_document(r, True), indent=2))
    services = [f"{kind}-{side}" for side in r.sides() for kind in ("wp", "gw")]
    run(r.compose("up", "-d", "--wait", *services), cwd=r.runtime, log=log, what="docker compose up wordpress")
    for side in r.sides():
        wait_http(r.state["sides"][side]["url"])
        code_version = wp_cli(r, side, [], shell="php -r 'require \"/var/www/html/wp-includes/version.php\"; echo $wp_db_version;'").strip().splitlines()[-1]
        stored = wp_cli(r, side, ["option", "get", "db_version"]).strip().splitlines()[-1]
        db_update = None
        if int(stored) < int(code_version):
            wp_cli(r, side, ["core", "update-db"], log=log, capture=False)
            db_update = {"from": int(stored), "to": int(code_version)}
        with r.update() as state:
            state["sides"][side]["wordpress_db_update"] = db_update


def stage_admins(r, log):
    credentials = r.secrets()["admins"]
    script = (f"if wp user get {ADMIN_USER} --field=ID >/dev/null 2>&1; then "
              f"wp user update {ADMIN_USER} --user_pass=\"$FC_AUDIT_ADMIN_PASSWORD\" --role=administrator --skip-email; else "
              f"wp user create {ADMIN_USER} {ADMIN_USER}@example.invalid --role=administrator --user_pass=\"$FC_AUDIT_ADMIN_PASSWORD\" --porcelain; fi")
    for side in r.sides():
        wp_cli(r, side, [], secret_env={"FC_AUDIT_ADMIN_PASSWORD": credentials[side]["password"]}, shell=script, capture=False, log=log)


def browser(r, *args):
    env = dict(os.environ, FC_PLAYWRIGHT_FROM=str(r.runtime / "target" / FREE_SLUG))
    return run(["node", Path(__file__).with_name("browser.mjs"), *args], env=env, capture=True, what="browser.mjs " + args[0])


def stage_browser_check(r, log):
    checks = {}
    folder = r.runtime / "browser"
    folder.mkdir(exist_ok=True)
    for side in r.sides():
        info = r.state["sides"][side]
        storage = folder / f"{side}.json"
        browser(r, "login", info["url"], r.runtime / "credentials.json", side, storage)
        modes = ["pro", "free-only"] if PRO_SLUG in info["plugins"] else ["free"]
        for mode in modes:
            shot = folder / f"{side}-{mode}-reports.png"
            result = json.loads(browser(r, "check", info["url"], storage, shot, mode).strip().splitlines()[-1])
            checks[f"{side}/{mode}"] = result
            if not result["ok"]:
                raise Failure(f"The {side} reports page did not load as expected in {mode} mode: {result['problems']}")
    with r.update() as state:
        state["browser_checks"] = checks


def image_identity(tag):
    out = run(["docker", "image", "inspect", tag, "--format", "{{json .RepoDigests}}|{{.Id}}"], capture=True, what="docker image inspect")
    digests, image_id = out.strip().split("|", 1)
    return {"tag": tag, "repo_digests": json.loads(digests), "id": image_id}


def stage_freeze(r, log):
    facts_php = (SKILL_DIR / "assets" / "runtime" / "facts.php").read_text()
    runtimes, assets = {}, {}
    for side in r.sides():
        info = r.state["sides"][side]
        modes = {"pro": False, "free-only": True} if PRO_SLUG in info["plugins"] else {"free": False}
        runtimes[side] = {mode: json.loads(wp_cli(r, side, ["eval-file", "-"], input=facts_php, free_only=free).strip().splitlines()[-1])
                          for mode, free in modes.items()}
        assets[side] = {slug: manifest(r.runtime / plugin["mount"][2:], r.runtime / "manifests" / f"{side}-{slug}.sha256")
                        for slug, plugin in info["plugins"].items()}
    tags = [r.state["database"]["image"], r.state["images"]["wordpress"], r.state["images"]["cli"], GATEWAY_IMAGE]
    environment = {
        "frozen_at": now(),
        "compose_project": r.state["compose_project"],
        "urls": {side: r.state["sides"][side]["url"] for side in r.sides()},
        "admin_user": ADMIN_USER,
        "credentials_file": "runtime/credentials.json",
        "free_only": {"cookie": "fc_audit_free_only=1", "env": "FC_AUDIT_FREE_ONLY=1", "response_header": "X-FC-Audit-Free-Only: 1"},
        "sides": {side: {key: value for key, value in r.state["sides"][side].items() if key != "port"} for side in r.sides()},
        "snapshot": r.state["snapshot"],
        "database_clones": {side: f"fc_{side}" for side in r.sides()},
        "runtimes": runtimes,
        "assets": assets,
        "images": {tag: image_identity(tag) for tag in tags},
        "browser_checks": r.state.get("browser_checks"),
        "writes_to_clones": ["audit admin user and its session tokens", "WordPress db upgrade when wordpress_db_update is set"],
    }
    (r.runtime / "environment.json").write_text(json.dumps(environment, indent=2))
    with r.update() as state:
        state["status"] = "frozen"


STAGE_FUNCTIONS = {
    "snapshot": stage_snapshot, "target-build": stage_target_build, "baseline-build": stage_baseline_build,
    "database": stage_database, "wordpress": stage_wordpress, "admins": stage_admins,
    "browser-check": stage_browser_check, "freeze": stage_freeze,
}


def cmd_setup(args):
    r = Run(args.run)
    if r.state["status"] == "needs-input":
        raise Failure("The run still needs answers. Run init again with them.")
    require_tools(PREREQUISITES)
    require_docker()
    (r.runtime / "logs").mkdir(exist_ok=True)
    done = {name for name, stage in r.state["stages"].items() if stage.get("status") == "done"}
    events = {name: threading.Event() for name in SETUP_STAGES}
    for name in done:
        events[name].set()
    failed = {}

    def work(name):
        for dependency in STAGE_DEPENDENCIES[name]:
            events[dependency].wait()
            if dependency in failed:
                failed[name] = f"blocked by {dependency}"
                with r.update() as state:
                    state["stages"][name] = {"status": "blocked", "reason": failed[name]}
                events[name].set()
                return
        with r.update() as state:
            state["stages"][name] = {"status": "running"}
        r.phase("setup: " + name, "start")
        print(json.dumps({"stage": name, "event": "start", "at": now()}), flush=True)
        try:
            with open(r.runtime / "logs" / f"{name}.log", "ab") as log:
                STAGE_FUNCTIONS[name](r, log)
            with r.update() as state:
                state["stages"][name] = {"status": "done"}
            r.phase("setup: " + name, "end", "done")
        except Exception as error:
            failed[name] = str(error) if isinstance(error, Failure) else f"{type(error).__name__}: {error}"
            with r.update() as state:
                state["stages"][name] = {"status": "failed", "error": failed[name]}
            r.phase("setup: " + name, "end", "failed")
        print(json.dumps({"stage": name, "event": "end", "at": now(), "status": r.state["stages"][name]["status"]}), flush=True)
        events[name].set()

    threads = [threading.Thread(target=work, args=(name,)) for name in SETUP_STAGES if name not in done]
    for thread in threads:
        thread.start()
    for thread in threads:
        thread.join()
    if failed:
        emit({"status": "failed", "run": str(r.folder), "stages": r.state["stages"]}, 1)
    emit({"status": "frozen", "run": str(r.folder), "environment": str(r.runtime / "environment.json"),
          "urls": {side: r.state["sides"][side]["url"] for side in r.sides()},
          "remove_with": command("down", r.folder)})


# ---------------------------------------------------------------- helpers after freeze

def side_arg(r, side):
    if side not in r.sides():
        raise Failure(f"This run has no {side} side.")
    return side


def cmd_sql(args):
    r = Run(args.run)
    sql = args.execute if args.execute is not None else sys.stdin.read()
    out = db_exec(r, f'MYSQL_PWD="$FC_DB_RO_PASSWORD" exec {client(r)} -ufc_ro --batch fc_{side_arg(r, args.side)}', capture=True, input=sql, what="read-only sql")
    sys.stdout.write(out)


def cmd_rollback(args):
    r = Run(args.run)
    prologue = ('<?php global $wpdb; $wpdb->query("SET autocommit=0"); $wpdb->query("START TRANSACTION");\n'
                'register_shutdown_function(function () { global $wpdb; $wpdb->query("ROLLBACK"); fwrite(STDERR, "[rollback] rolled back\\n"); });\n?>')
    code = prologue + Path(args.file).read_text()
    sys.stdout.write(wp_cli(r, side_arg(r, args.side), ["--user=" + ADMIN_USER, "eval-file", "-"], input=code, free_only=args.free_only))


def cmd_wp(args):
    r = Run(args.run)
    sys.stdout.write(wp_cli(r, side_arg(r, args.side), args.args, free_only=args.free_only))


def cmd_phase(args):
    r = Run(args.run)
    r.phase(args.name, args.event)
    emit({"phase": args.name, "event": args.event, "at": now()})


def cmd_timing(args):
    r = Run(args.run)
    emit({**r.state["timing"], "remove_with": command("down", r.folder)})


def cmd_down(args):
    r = Run(args.run)
    require_docker()
    project = r.state["compose_project"]
    run(r.compose("--profile", "tools", "down", "--volumes", "--remove-orphans"), cwd=r.runtime, capture=True, what="docker compose down")
    left = {}
    for kind in ("container", "volume", "network"):
        listing = ["docker", kind, "ls", "-q", "--filter", f"label=com.docker.compose.project={project}"]
        if kind == "container":
            listing = ["docker", "ps", "-aq", "--filter", f"label=com.docker.compose.project={project}"]
        left[kind] = run(listing, capture=True, what=f"docker {kind} ls").split()
    with r.update() as state:
        state["status"] = "removed"
    emit({"project": project, "removed": not any(left.values()), "remaining": left}, 0 if not any(left.values()) else 1)


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = parser.add_subparsers(dest="command", required=True)

    find = sub.add_parser("find-site", help="List local WordPress sites that load the Free repository")
    find.add_argument("--free")
    find.set_defaults(func=cmd_find_site)

    init = sub.add_parser("init", help="Start the clock, pin the comparison, and create the run folder")
    init.add_argument("--free", help="Free repository (default: git toplevel of the working directory, else the repository holding this skill)")
    init.add_argument("--pro", help="Pro repository (default: fluent-cart-pro beside Free)")
    init.add_argument("--free-alone", action="store_true", help="Review Free without Pro")
    init.add_argument("--site", help="WordPress root whose database is the snapshot")
    init.add_argument("--out", help="Parent folder for run folders (default: audits beside Free)")
    init.add_argument("--to-ref", default="HEAD")
    init.add_argument("--pro-to-ref", default="HEAD")
    init.add_argument("--from-ref", help="Explicit Free baseline ref; overrides the Stable tag")
    init.add_argument("--pro-from-ref", help="Explicit Pro baseline ref")
    init.set_defaults(func=cmd_init)

    setup = sub.add_parser("setup", help="Build, start, check, and freeze both runtimes; resumes unfinished stages")
    setup.add_argument("--run", required=True)
    setup.set_defaults(func=cmd_setup)

    sql = sub.add_parser("sql", help="Read-only SQL on one side's clone (stdin, or -e)")
    sql.add_argument("--run", required=True)
    sql.add_argument("--side", choices=["target", "baseline"], default="target")
    sql.add_argument("-e", "--execute")
    sql.set_defaults(func=cmd_sql)

    rollback = sub.add_parser("rollback", help="Run a PHP file inside WordPress in a transaction that is rolled back")
    rollback.add_argument("--run", required=True)
    rollback.add_argument("--side", choices=["target", "baseline"], default="target")
    rollback.add_argument("--free-only", action="store_true")
    rollback.add_argument("file")
    rollback.set_defaults(func=cmd_rollback)

    wp = sub.add_parser("wp", help="Run WP-CLI on one side's clone")
    wp.add_argument("--run", required=True)
    wp.add_argument("--side", choices=["target", "baseline"], default="target")
    wp.add_argument("--free-only", action="store_true")
    wp.add_argument("args", nargs=argparse.REMAINDER)
    wp.set_defaults(func=cmd_wp)

    phase = sub.add_parser("phase", help="Record the start or end of a review phase")
    phase.add_argument("--run", required=True)
    phase.add_argument("name")
    phase.add_argument("event", choices=["start", "end"])
    phase.set_defaults(func=cmd_phase)

    timing = sub.add_parser("timing", help="Print the timing object for the report input")
    timing.add_argument("--run", required=True)
    timing.set_defaults(func=cmd_timing)

    down = sub.add_parser("down", help="Remove this run's containers, volumes, and networks")
    down.add_argument("--run", required=True)
    down.set_defaults(func=cmd_down)

    args = parser.parse_args()
    if getattr(args, "args", None) and args.args[0] == "--":
        args.args = args.args[1:]
    try:
        if args.command in ("find-site", "init"):
            require_tools(["git"])
        args.func(args)
    except NeedsInput as needs:
        emit({"status": "needs-input", "questions": needs.questions}, 2)
    except Failure as error:
        emit({"status": "failed", "error": str(error)}, 1)


if __name__ == "__main__":
    main()
