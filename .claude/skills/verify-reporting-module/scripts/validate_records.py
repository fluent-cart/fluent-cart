#!/usr/bin/env python3
"""Validate coverage and comparison records, compute the coverage summary, and report the completion gate.

The gate checks that each claimed outcome carries evidence that could settle it, not that the evidence is true.
"""

import argparse
import json
from pathlib import Path
import re
from urllib.parse import urlsplit


CHECK_STATUSES = {"verified", "failed", "question", "blocked", "untested"}
TRACKS = {"data", "experience"}
DIMENSIONS = [
    "scope-filter-transitions", "aggregation", "comparisons", "historical-lifecycle",
    "date-boundaries", "exports", "failure-handling", "concurrency", "accessibility",
    "dark-mode", "responsive", "rest-contract", "free-only",
]
COMPARISON_STATUSES = {"verified", "unverified"}
IDENTITY_STATUSES = {"verified", "unverified", "unknown"}
EVIDENCE_KINDS = {
    "ui-observation",
    "runtime-response",
    "source-trace",
    "independent-db-control",
    "edge-seed",
}
EDGE_KINDS = {"missing-partner", "tie", "later-transition", "no-match"}
PINNED_SOURCE = re.compile(r"[^\s@:]+@[0-9a-fA-F]{40}:[^\s:]+:\d+(?:-\d+)?")


class Validator:
    def __init__(self, coverage_base):
        self.errors = []
        self.coverage_base = coverage_base
        self.page_owners = []
        self.repository_names = set()

    def error(self, path, message):
        self.errors.append({"path": path, "message": message})

    def object(self, value, path):
        if not isinstance(value, dict):
            self.error(path, "Must be an object.")
            return False
        return True

    def text(self, value, path):
        if not isinstance(value, str) or not value.strip():
            self.error(path, "Must be a nonempty string.")
            return False
        return True

    def array(self, value, path, nonempty=False):
        if not isinstance(value, list):
            self.error(path, "Must be an array.")
            return False
        if nonempty and not value:
            self.error(path, "Must contain at least one item.")
        return True

    def strings(self, value, path):
        if self.array(value, path):
            for index, item in enumerate(value):
                self.text(item, f"{path}[{index}]")

    def status(self, value, path, allowed):
        if not isinstance(value, str) or value not in allowed:
            self.error(path, "Must be one of: " + ", ".join(sorted(allowed)) + ".")
            return False
        return True

    def evidence(self, value, path):
        """Return the evidence kinds recorded under path."""
        kinds = set()
        if not self.array(value, path):
            return kinds
        for index, item in enumerate(value):
            item_path = f"{path}[{index}]"
            if self.object(item, item_path):
                if self.status(item.get("kind"), item_path + ".kind", EVIDENCE_KINDS):
                    kinds.add(item["kind"])
                if self.text(item.get("reference"), item_path + ".reference"):
                    self.reference(item["reference"], item_path + ".reference")
        return kinds

    def outcome(self, outcomes, name, path):
        value = outcomes.get(name)
        if value is None:
            return None
        if not self.object(value, path):
            return None
        value = dict(value)
        value["kinds"] = self.evidence(value.get("evidence", []), path + ".evidence")
        return value

    def check(self, value, path):
        """Validate one check and return (status, settled, outcome flags)."""
        status = value.get("status")
        self.status(status, path + ".status", CHECK_STATUSES)
        track = value.get("track")
        self.status(track, path + ".track", TRACKS)
        self.status(value.get("dimension"), path + ".dimension", set(DIMENSIONS))
        self.text(value.get("statement"), path + ".statement")
        self.text(value.get("owner"), path + ".owner")
        outcomes = value.get("outcomes") or {}
        if not isinstance(outcomes, dict):
            self.error(path + ".outcomes", "Must be an object.")
            outcomes = {}
        executed = self.outcome(outcomes, "executed", path + ".outcomes.executed")
        reconciled = self.outcome(outcomes, "reconciled", path + ".outcomes.reconciled")
        observed = self.outcome(outcomes, "observed", path + ".outcomes.observed")
        if reconciled is not None:
            self.status(reconciled.get("result"), path + ".outcomes.reconciled.result", {"agree", "disagree"})
        flags = {
            "executed": bool(executed and executed["kinds"] & {"runtime-response", "ui-observation"}),
            "reconciled": bool(reconciled and "independent-db-control" in reconciled["kinds"]),
            "observed": bool(observed and "ui-observation" in observed["kinds"]),
        }
        settled = False
        if status in {"verified", "failed"}:
            expected = "agree" if status == "verified" else "disagree"
            if value.get("settles_on") == "source-trace" and status == "failed":
                reason = "A source trace settles only a source-inventory check. It cannot establish a failed finding."
            elif value.get("settles_on") == "source-trace":
                kinds = set().union(*(o["kinds"] for o in (executed, reconciled, observed) if o))
                settled = "source-trace" in kinds
                reason = "A check that settles on source needs source-trace evidence."
            elif track == "data":
                settled = flags["executed"] and flags["reconciled"] and reconciled.get("result") == expected
                reason = f"A {status} data check needs executed evidence and reconciled.result '{expected}' with independent-db-control evidence. Neither settles it alone."
            else:
                settled = flags["observed"]
                reason = f"A {status} experience check needs observed ui-observation evidence."
            if not settled:
                self.error(path + ".status", reason)
            if status == "failed":
                self.text(value.get("finding"), path + ".finding")
        elif status == "question":
            kinds = set().union(*(o["kinds"] for o in (executed, reconciled, observed) if o))
            settled = self.text(value.get("question"), path + ".question")
            if not kinds & {"ui-observation", "runtime-response"}:
                settled = False
                self.error(path + ".status", "A question check needs ui-observation or runtime-response evidence that the difference exists at runtime.")
        elif status == "blocked":
            self.text(value.get("reason"), path + ".reason")
            attempts = value.get("reassignment")
            if not isinstance(attempts, list) or not attempts:
                self.error(path + ".reassignment", "A blocked check needs at least one reassignment attempt.")
        elif status == "untested":
            self.text(value.get("reason"), path + ".reason")
        return status, settled, flags

    def reference(self, value, path):
        if urlsplit(value).scheme in {"http", "https"} or PINNED_SOURCE.fullmatch(value):
            return
        local = value.split("#", 1)[0]
        if not local or not (self.coverage_base / local).is_file():
            self.error(path, "Must be an http(s) URL, a pinned source location, or an existing local file: " + value)

    def pinned(self, value, path):
        if self.text(value, path) and not PINNED_SOURCE.fullmatch(value):
            self.error(path, "Must be a pinned source location: " + value)

    def page_list(self, page, name, path):
        """Return a page's edges or parity entries. An empty list needs NAME_reason."""
        items = page.get(name)
        if not self.array(items, f"{path}.{name}"):
            return []
        if not items:
            self.text(page.get(name + "_reason"), f"{path}.{name}_reason")
        return items

    def page_check(self, value, path, page_checks):
        if self.text(value, path) and value not in page_checks:
            self.error(path, "Names a check not on this page: " + value)
            return False
        return isinstance(value, str) and bool(value.strip())

    def edges(self, page, path, page_checks, summary):
        for index, edge in enumerate(self.page_list(page, "edges", path)):
            edge_path = f"{path}.edges[{index}]"
            if not self.object(edge, edge_path):
                continue
            summary["edges"] += 1
            self.status(edge.get("kind"), edge_path + ".kind", EDGE_KINDS)
            self.pinned(edge.get("ref"), edge_path + ".ref")
            check_id = edge.get("check")
            if not self.page_check(check_id, edge_path + ".check", page_checks):
                continue
            check = page_checks[check_id][1]
            if check.get("status") not in {"verified", "failed"}:
                continue
            if "live_rows" in edge:
                if self.text(edge["live_rows"], edge_path + ".live_rows"):
                    self.reference(edge["live_rows"], edge_path + ".live_rows")
                continue
            outcomes = check.get("outcomes") if isinstance(check.get("outcomes"), dict) else {}
            kinds = {
                item.get("kind")
                for outcome in outcomes.values() if isinstance(outcome, dict) and isinstance(outcome.get("evidence"), list)
                for item in outcome["evidence"] if isinstance(item, dict)
            }
            if "edge-seed" not in kinds:
                self.error(edge_path, f"Check {check_id} is {check['status']}, so it needs edge-seed evidence, or the edge needs live_rows.")

    def parity(self, page, path, page_checks, summary):
        """Validate parity entries and return the IDs of checks that settle a difference."""
        differing = set()
        for index, entry in enumerate(self.page_list(page, "parity", path)):
            entry_path = f"{path}.parity[{index}]"
            if not self.object(entry, entry_path):
                continue
            summary["parity_entries"] += 1
            self.text(entry.get("capability"), entry_path + ".capability")
            for side in ("baseline", "target"):
                if side not in entry or entry[side] is not None:
                    self.pinned(entry.get(side), f"{entry_path}.{side}")
            if entry.get("baseline") is None and entry.get("target") is None:
                self.error(entry_path, "Needs a baseline or target reference.")
            if not isinstance(entry.get("changed"), bool):
                self.error(entry_path + ".changed", "Must be true or false.")
            if entry.get("changed") is True or entry.get("baseline") is None or entry.get("target") is None:
                summary["parity_differing"] += 1
                if self.page_check(entry.get("check"), entry_path + ".check", page_checks):
                    differing.add(entry["check"])
            elif "check" in entry:
                self.page_check(entry["check"], entry_path + ".check", page_checks)
        return differing

    def coverage(self, value):
        summary = {
            "pages": 0, "cells_applicable": 0, "cells_excluded": 0, "required_checks": 0,
            "by_status": {status: 0 for status in sorted(CHECK_STATUSES)},
            "by_track": {track: 0 for track in sorted(TRACKS)},
            "outcomes": {"executed": 0, "reconciled": 0, "observed": 0, "executed_only": 0},
            "edges": 0, "parity_entries": 0, "parity_differing": 0,
            "settled": 0, "unsettled": [], "questions": [],
        }
        if not self.object(value, "coverage"):
            return summary
        self.text(value.get("scope"), "coverage.scope")
        self.strings(value.get("gaps", []), "coverage.gaps")
        pages = value.get("pages")
        if not self.array(pages, "coverage.pages", nonempty=True):
            return summary
        check_ids = {}
        for page_index, page in enumerate(pages):
            page_path = f"coverage.pages[{page_index}]"
            if not self.object(page, page_path):
                continue
            summary["pages"] += 1
            self.text(page.get("page"), page_path + ".page")
            owners = page.get("repositories")
            if self.array(owners, page_path + ".repositories", nonempty=True):
                for index, owner in enumerate(owners):
                    owner_path = f"{page_path}.repositories[{index}]"
                    if self.text(owner, owner_path):
                        self.page_owners.append((owner_path, owner))
            self.strings(page.get("gaps", []), page_path + ".gaps")
            checks = page.get("checks", [])
            page_checks = {}
            if self.array(checks, page_path + ".checks"):
                for index, check in enumerate(checks):
                    path = f"{page_path}.checks[{index}]"
                    if not self.object(check, path):
                        continue
                    check_id = check.get("id")
                    if self.text(check_id, path + ".id"):
                        if check_id in check_ids:
                            self.error(path + ".id", "Duplicates check ID at " + check_ids[check_id] + ".")
                        else:
                            check_ids[check_id] = path + ".id"
                            page_checks[check_id] = (path, check)
            self.edges(page, page_path, page_checks, summary)
            differing = self.parity(page, page_path, page_checks, summary)
            cells = page.get("cells")
            if not self.object(cells, page_path + ".cells"):
                continue
            for name in cells:
                if name not in DIMENSIONS:
                    self.error(f"{page_path}.cells.{name}", "Unknown dimension.")
            required = set()
            for dimension in DIMENSIONS:
                cell_path = f"{page_path}.cells.{dimension}"
                cell = cells.get(dimension)
                if cell is None:
                    self.error(cell_path, "Every page needs a cell for every dimension.")
                    continue
                if not self.object(cell, cell_path):
                    continue
                state = cell.get("status")
                if not self.status(state, cell_path + ".status", {"applicable", "excluded"}):
                    continue
                if state == "excluded":
                    summary["cells_excluded"] += 1
                    self.text(cell.get("reason"), cell_path + ".reason")
                    continue
                summary["cells_applicable"] += 1
                ids = cell.get("checks")
                if self.array(ids, cell_path + ".checks", nonempty=True):
                    for check_id in ids:
                        if check_id not in page_checks:
                            self.error(cell_path + ".checks", "Names a check not on this page: " + str(check_id))
                        elif page_checks[check_id][1].get("dimension") != dimension:
                            self.error(cell_path + ".checks", "Check " + check_id + " belongs to another dimension.")
                        else:
                            required.add(check_id)
            for check_id, (path, check) in page_checks.items():
                if check_id not in required:
                    self.error(path + ".id", "Check is not listed by an applicable cell.")
                    continue
                status, settled, flags = self.check(check, path)
                if status == "question":
                    if check_id in differing:
                        if settled:
                            summary["questions"].append({"check": check_id, "page": page.get("page"), "question": check.get("question")})
                    else:
                        settled = False
                        self.error(path + ".status", "Only a check named by a differing parity entry can be a question.")
                summary["required_checks"] += 1
                if status in summary["by_status"]:
                    summary["by_status"][status] += 1
                if check.get("track") in summary["by_track"]:
                    summary["by_track"][check["track"]] += 1
                for name in ("executed", "reconciled", "observed"):
                    summary["outcomes"][name] += flags[name]
                if flags["executed"] and not flags["reconciled"] and not flags["observed"]:
                    summary["outcomes"]["executed_only"] += 1
                if settled:
                    summary["settled"] += 1
                else:
                    summary["unsettled"].append({"id": check_id, "status": status, "reason": check.get("reason", "")})
        return summary

    def comparison(self, value):
        if not self.object(value, "comparison"):
            return
        self.strings(value.get("limitations"), "comparison.limitations")
        repositories = value.get("repositories")
        if not self.array(repositories, "comparison.repositories", nonempty=True):
            return
        for index, repository in enumerate(repositories):
            path = f"comparison.repositories[{index}]"
            if not self.object(repository, path):
                continue
            if self.text(repository.get("name"), path + ".name"):
                self.repository_names.add(repository["name"])
            for side in ("baseline", "target"):
                identity = repository.get(side)
                side_path = path + "." + side
                if self.object(identity, side_path):
                    self.text(identity.get("identity"), side_path + ".identity")
                    self.status(identity.get("status"), side_path + ".status", IDENTITY_STATUSES)
            runtime = repository.get("runtime")
            runtime_path = path + ".runtime"
            if self.object(runtime, runtime_path):
                valid_status = self.status(runtime.get("status"), runtime_path + ".status", COMPARISON_STATUSES)
                if valid_status and runtime["status"] == "unverified":
                    self.text(runtime.get("reason"), runtime_path + ".reason")


def load_record(path, label, validator):
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, UnicodeError, json.JSONDecodeError) as error:
        validator.error(label, "Cannot read JSON: " + str(error))
        return None


def main():
    parser = argparse.ArgumentParser(description=__doc__, epilog="Exit 0: valid and gate passes. Exit 1: invalid records. Exit 2: valid records, incomplete audit.")
    parser.add_argument("--coverage", type=Path, required=True)
    parser.add_argument("--comparison", type=Path, required=True)
    args = parser.parse_args()
    validator = Validator(args.coverage.resolve().parent)
    summary = None
    for label, path in (("coverage", args.coverage), ("comparison", args.comparison)):
        before = len(validator.errors)
        value = load_record(path, label, validator)
        if len(validator.errors) == before:
            result = getattr(validator, label)(value)
            if label == "coverage":
                summary = result
    for path, owner in validator.page_owners:
        if validator.repository_names and owner not in validator.repository_names:
            validator.error(path, "Must match a comparison repository name: " + owner)
    gate = "pass" if summary and summary["required_checks"] and not summary["unsettled"] and not validator.errors else "incomplete"
    print(json.dumps({"ok": not validator.errors, "gate": gate, "summary": summary, "errors": validator.errors}, indent=2))
    return 1 if validator.errors else (0 if gate == "pass" else 2)


if __name__ == "__main__":
    raise SystemExit(main())
