#!/usr/bin/env python3
"""Render a local reporting review with embedded raster evidence. No network I/O."""

import argparse
import base64
import binascii
import copy
import datetime
import html
import json
from pathlib import Path
import re
import subprocess
import sys
import tempfile
from urllib.parse import urlsplit


MIME_TYPES = {"image/png", "image/jpeg", "image/webp"}
COMMIT_URL = "https://github.com/WPManageNinja/{repository}/commit/{commit}"
PUBLISHED_ATTACHMENT_CHARS = 4000


def image_mime(data):
    if data.startswith(b"\x89PNG\r\n\x1a\n"):
        return "image/png"
    if data.startswith(b"\xff\xd8\xff"):
        return "image/jpeg"
    if data[:4] == b"RIFF" and data[8:12] == b"WEBP":
        return "image/webp"
    raise ValueError("Evidence must be PNG, JPEG, or WebP. SVG and other formats are unsupported.")


def embed_image(value, base):
    if value is None or value == "":
        return None
    if not isinstance(value, str):
        raise ValueError("An evidence image must be a local path or raster data URL.")
    if value.startswith("data:"):
        match = re.fullmatch(r"data:(image/(?:png|jpeg|webp));base64,([A-Za-z0-9+/=\s]+)", value)
        if not match:
            raise ValueError("Unsupported evidence data URL.")
        try:
            data = base64.b64decode(re.sub(r"\s", "", match[2]), validate=True)
        except binascii.Error as exc:
            raise ValueError("Invalid image base64.") from exc
        if image_mime(data) != match[1]:
            raise ValueError("Evidence image MIME type does not match its bytes.")
    else:
        if urlsplit(value).scheme or value.startswith("//"):
            raise ValueError("Evidence images must be local files. Remote images are not fetched.")
        path = Path(value).expanduser()
        if not path.is_absolute():
            path = base / path
        data = path.read_bytes()
    mime = image_mime(data)
    return "data:" + mime + ";base64," + base64.b64encode(data).decode("ascii")



def embed_source(source, base):
    """Keep HTTP links or embed a text attachment from inside the report directory."""
    source.pop("attachment", None)
    url = source.get("url", "")
    if not isinstance(url, str):
        raise ValueError("Source URLs must be strings.")
    if not url:
        return
    parsed = urlsplit(url)
    if parsed.scheme in {"http", "https"} and parsed.netloc:
        return
    if parsed.scheme or parsed.netloc or url.startswith("//"):
        raise ValueError("Source URLs must use http or https, or name a relative local text file.")
    path = Path(url)
    if path.is_absolute() or ".." in path.parts or "\\" in url or parsed.query or parsed.fragment:
        raise ValueError(f"Local source must be a relative path without traversal, query, or fragment: {url}")
    if path.suffix.lower() not in {".sql", ".json", ".csv", ".txt", ".log"}:
        raise ValueError(f"Local source format is unsupported: {url}. Use .sql, .json, .csv, .txt, or .log.")
    resolved_base = base.resolve()
    resolved = (resolved_base / path).resolve()
    try:
        resolved.relative_to(resolved_base)
    except ValueError as exc:
        raise ValueError(f"Local source escapes the report directory: {url}") from exc
    try:
        data = resolved.read_bytes()
    except OSError as exc:
        raise ValueError(f"Cannot read local source {url}: {exc.strerror or str(exc)}") from exc
    try:
        text = data.decode("utf-8-sig")
    except UnicodeDecodeError as exc:
        raise ValueError(f"Local source must contain UTF-8 text: {url}") from exc
    if any(ord(char) < 32 and char not in "\t\n\r" for char in text):
        raise ValueError(f"Local source contains binary control bytes: {url}")
    source["attachment"] = {"name": path.as_posix(), "text": text}
    source["url"] = ""


def require_string(obj, key, context):
    if not isinstance(obj.get(key), str) or not obj[key].strip():
        raise ValueError(f"{context}.{key} must be a nonempty string.")


def parse_time(value, context):
    if not isinstance(value, str):
        raise ValueError(f"{context} must be an ISO 8601 timestamp string.")
    try:
        moment = datetime.datetime.fromisoformat(value.replace("Z", "+00:00"))
    except ValueError as exc:
        raise ValueError(f"{context} is not an ISO 8601 timestamp: {value}") from exc
    if moment.tzinfo is None:
        raise ValueError(f"{context} must include a UTC offset or Z.")
    return moment


def prepare_timing(timing):
    """Check the run timing and compute durations. A missing finish is the render moment."""
    if not isinstance(timing, dict):
        raise ValueError("report.timing must be an object.")
    started = parse_time(timing.get("started_at"), "timing.started_at")
    if timing.get("finished_at") is None:
        timing["finished_at"] = datetime.datetime.now(datetime.timezone.utc).isoformat(timespec="seconds").replace("+00:00", "Z")
    finished = parse_time(timing["finished_at"], "timing.finished_at")
    if finished < started:
        raise ValueError("timing.finished_at is earlier than timing.started_at.")
    timing["wall_seconds"] = int((finished - started).total_seconds())
    if timing.get("remove_with") is not None and not isinstance(timing["remove_with"], str):
        raise ValueError("timing.remove_with must be a string.")
    phases = timing.setdefault("phases", [])
    if not isinstance(phases, list):
        raise ValueError("timing.phases must be an array.")
    for index, phase in enumerate(phases):
        context = f"timing.phases[{index}]"
        if not isinstance(phase, dict):
            raise ValueError(f"{context} must be an object.")
        require_string(phase, "name", context)
        begin = parse_time(phase.get("started_at"), context + ".started_at")
        if phase.get("finished_at") is None:
            phase["seconds"] = None
            continue
        end = parse_time(phase["finished_at"], context + ".finished_at")
        if end < begin:
            raise ValueError(f"{context}.finished_at is earlier than its started_at.")
        phase["seconds"] = int((end - begin).total_seconds())
    return timing


def prepare_report(payload, base):
    if not isinstance(payload, dict):
        raise ValueError("Report input must be a JSON object.")
    result = copy.deepcopy(payload)
    for key in ("title", "reviewed_at", "scope"):
        require_string(result, key, "report")
    comparison = result.get("comparison")
    if not isinstance(comparison, dict):
        raise ValueError("report.comparison must contain baseline and target descriptions.")
    for key in ("baseline", "target"):
        require_string(comparison, key, "comparison")
    try:
        datetime.date.fromisoformat(result["reviewed_at"])
    except ValueError as exc:
        raise ValueError("report.reviewed_at must be a YYYY-MM-DD date.") from exc
    commits = comparison.get("commits")
    if not isinstance(commits, list) or not commits:
        raise ValueError("comparison.commits must list each repository's target commit.")
    for index, entry in enumerate(commits):
        context = f"comparison.commits[{index}]"
        if not isinstance(entry, dict):
            raise ValueError(f"{context} must be an object.")
        if not isinstance(entry.get("repository"), str) or not re.fullmatch(r"[A-Za-z0-9._-]+", entry["repository"]):
            raise ValueError(f"{context}.repository must be a repository name such as fluent-cart.")
        if not isinstance(entry.get("commit"), str) or not re.fullmatch(r"[0-9a-f]{40}", entry["commit"]):
            raise ValueError(f"{context}.commit must be a full 40-character commit SHA.")
    questions = result.setdefault("questions", [])
    if not isinstance(questions, list):
        raise ValueError("report.questions must be an array.")
    for index, question in enumerate(questions):
        if not isinstance(question, dict):
            raise ValueError(f"questions[{index}] must be an object.")
        for key in ("check", "page", "question"):
            require_string(question, key, f"questions[{index}]")
    if result.get("timing") is not None:
        prepare_timing(result["timing"])
    findings = result.get("findings")
    if not isinstance(findings, list):
        raise ValueError("report.findings must be an array.")
    ids = set()
    for index, finding in enumerate(findings):
        context = f"findings[{index}]"
        if not isinstance(finding, dict):
            raise ValueError(f"{context} must be an object.")
        for key in ("id", "page", "title", "severity", "expected", "actual"):
            require_string(finding, key, context)
        if finding["id"] in ids:
            raise ValueError(f"Duplicate finding ID: {finding['id']}")
        ids.add(finding["id"])
        if finding["severity"] not in {"P1", "P2", "P3"}:
            raise ValueError(f"{context}.severity must be P1, P2, or P3.")
        steps = finding.get("steps")
        if not isinstance(steps, list) or not steps or any(not isinstance(s, str) or not s.strip() for s in steps):
            raise ValueError(f"{context}.steps must contain reproduction instructions.")
        release = finding.get("release")
        if not isinstance(release, dict) or release.get("status") not in {"regression", "existing", "new-feature", "unverified"}:
            raise ValueError(f"{context}.release.status is missing or unsupported.")
        require_string(release, "explanation", context + ".release")
        sources = finding.setdefault("sources", [])
        if not isinstance(sources, list):
            raise ValueError(f"{context}.sources must be an array.")
        for source in sources:
            if not isinstance(source, dict):
                raise ValueError(f"{context}.sources entries must be objects.")
            require_string(source, "label", context + ".sources")
            embed_source(source, base)
        visual = finding.setdefault("visual", {})
        if not isinstance(visual, dict):
            raise ValueError(f"{context}.visual must be an object.")
        for side in ("expected", "observed"):
            panel = visual.setdefault(side, {})
            if not isinstance(panel, dict):
                raise ValueError(f"{context}.visual.{side} must be an object.")
            panel["image"] = embed_image(panel.get("image"), base)
            if panel.get("kind") not in {None, "baseline-capture", "verified-control", "illustration", "product-capture", "captured-response", "missing"}:
                raise ValueError(f"{context}.visual.{side}.kind is unsupported.")
            caption = panel.get("caption")
            if panel["image"] is None and (not isinstance(caption, str) or not caption.strip()):
                raise ValueError(f"{context}.visual.{side}.caption must explain why the capture is missing when image is null or empty.")
        if finding.get("evidenceImage"):
            finding["evidenceImage"] = embed_image(finding["evidenceImage"], base)
    return result


def kilobytes(chars):
    return f"{chars / 1024:.0f} KB" if chars >= 1024 else f"{chars} bytes"


def cut_attachment(attachment):
    text = attachment["text"]
    if len(text) <= PUBLISHED_ATTACHMENT_CHARS:
        return
    cut = text.rfind("\n", 0, PUBLISHED_ATTACHMENT_CHARS)
    if cut < PUBLISHED_ATTACHMENT_CHARS // 2:
        cut = PUBLISHED_ATTACHMENT_CHARS
    attachment["text"] = (text[:cut].rstrip() +
                          f"\n\n[Cut for the published page: showing the first {kilobytes(cut)} of {kilobytes(len(text))}. "
                          f"The full file is {attachment['name']} in the audit folder.]")


def lossless_webp(uri):
    if not uri or not uri.startswith("data:image/png;base64,"):
        return uri
    with tempfile.TemporaryDirectory() as tmp:
        png, webp = Path(tmp, "in.png"), Path(tmp, "out.webp")
        png.write_bytes(base64.b64decode(uri.split(",", 1)[1]))
        try:
            subprocess.run(["cwebp", "-quiet", "-lossless", "-z", "9", str(png), "-o", str(webp)], check=True)
        except FileNotFoundError as exc:
            raise ValueError("--publish needs cwebp on PATH (brew install webp).") from exc
        except subprocess.CalledProcessError as exc:
            raise ValueError(f"cwebp could not convert an evidence image: exit {exc.returncode}.") from exc
        converted = "data:image/webp;base64," + base64.b64encode(webp.read_bytes()).decode("ascii")
    return converted if len(converted) < len(uri) else uri


def slim_for_publishing(payload):
    """A public host serves the whole page on every visit, so drop bulk that the local report keeps."""
    for finding in payload["findings"]:
        for source in finding["sources"]:
            if source.get("attachment"):
                cut_attachment(source["attachment"])
        for panel in finding["visual"].values():
            panel["image"] = lossless_webp(panel.get("image"))
        if finding.get("evidenceImage"):
            finding["evidenceImage"] = lossless_webp(finding["evidenceImage"])


def script_json(value):
    return (json.dumps(value, ensure_ascii=False, separators=(",", ":"))
            .replace("&", "\\u0026").replace("<", "\\u003c").replace(">", "\\u003e")
            .replace("\u2028", "\\u2028").replace("\u2029", "\\u2029"))


def questions_html(questions):
    if not questions:
        return ""
    items = "".join(
        f'<li><p class="question-head"><strong>{html.escape(q["page"])}</strong><code>{html.escape(q["check"])}</code></p><p>{html.escape(q["question"])}</p></li>'
        for q in questions
    )
    return ('<section class="questions" aria-labelledby="questionsTitle"><details open id="questionsPanel"><summary>'
            f'<h2 id="questionsTitle">Open questions for the product owner</h2><span class="count">{len(questions)}</span></summary>'
            f'<ol class="question-grid">{items}</ol></details></section>\n')


def commits_html(commits):
    rows = "".join(
        f'<div><dt>{html.escape(c["repository"])}</dt><dd><a href="{html.escape(COMMIT_URL.format(**c))}" target="_blank" rel="noopener noreferrer" title="{c["commit"]}"><code>{c["commit"][:10]}</code></a></dd></div>'
        for c in commits
    )
    return f'<dl class="commits">{rows}</dl>'


def date_html(value):
    day = datetime.date.fromisoformat(value)
    return f'<time class="date" datetime="{day.isoformat()}">{day:%B} {day.day}, {day.year}</time>'


def render(payload, template):
    metadata = {key: payload[key] for key in ("title", "reviewed_at", "scope", "comparison")}
    replacements = {
        "__TITLE_HTML__": html.escape(payload["title"]),
        "__DATE_HTML__": date_html(payload["reviewed_at"]),
        "__COMMITS_HTML__": commits_html(payload["comparison"]["commits"]),
        "__QUESTIONS_HTML__": questions_html(payload["questions"]),
        "__REPORT_META__": script_json(metadata),
        "__REPORT_DATA__": script_json(payload["findings"]),
    }
    # A single substitution pass keeps placeholder-like user text literal.
    pattern = re.compile("|".join(re.escape(key) for key in replacements))
    return pattern.sub(lambda match: replacements[match[0]], template)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("input", type=Path, help="Review JSON file. Relative image paths resolve beside this file.")
    parser.add_argument("output", type=Path, help="Destination HTML file.")
    parser.add_argument("--publish", action="store_true", help=f"Public copy: cut text attachments to {PUBLISHED_ATTACHMENT_CHARS} characters and re-encode PNG evidence as lossless WebP.")
    args = parser.parse_args()
    try:
        payload = prepare_report(json.loads(args.input.read_text()), args.input.resolve().parent)
        if args.publish:
            slim_for_publishing(payload)
        template = Path(__file__).resolve().parent.parent / "assets" / "report.html"
        output = render(payload, template.read_text())
        args.output.parent.mkdir(parents=True, exist_ok=True)
        args.output.write_text(output)
    except (ValueError, OSError) as exc:
        parser.exit(1, f"Report render failed: {exc}\n")
    gaps = sum(not finding["visual"][side].get("image") for finding in payload["findings"] for side in ("expected", "observed"))
    print(json.dumps({"output": str(args.output.resolve()), "findings": len(payload["findings"]), "questions": len(payload["questions"]), "visual_gaps": gaps, "wall_seconds": (payload.get("timing") or {}).get("wall_seconds"), "bytes": len(output.encode())}))


if __name__ == "__main__":
    main()
