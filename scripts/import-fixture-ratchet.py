#!/usr/bin/env python3
"""Require the PHP import fixture expected-fail set to shrink across PRs."""

import json
import os
import re
import subprocess
from pathlib import Path


SOURCE = "tests/Conformance/ImportFixtureKnownFails.php"
# Before the per-format lists, the runner kept one HTML list in the test itself.
LEGACY_SOURCE = "tests/Conformance/ImportFixturesTest.php"
PATTERN = re.compile(r"^\s*'([^']+)' => true,$", re.MULTILINE)
FORMAT = re.compile(r"^        '([^']+)' => (?:\[\]|\[(.*?)^        \]),$", re.MULTILINE | re.DOTALL)
# GFM fixtures that only fail with an older league/commonmark still count.
CONDITIONAL = re.compile(r"GFM_BELOW_COMMONMARK_2_11_2 = \[(.*?)^    \];", re.MULTILINE | re.DOTALL)
# A pull request is measured against the branch it targets, not main (typed-api lags main's fixture fixes).
BASE = "origin/" + (os.environ.get("GITHUB_BASE_REF") or "main")


def failure_ids(source: str) -> dict[str, set[str]]:
    lists = {name: set(PATTERN.findall(body or "")) for name, body in FORMAT.findall(source)}
    if not lists:
        raise SystemExit("import fixture known-fail list is missing")
    for body in CONDITIONAL.findall(source):
        lists.setdefault("gfm", set()).update(PATTERN.findall(body))
    return lists


def legacy_failure_ids(source: str) -> dict[str, set[str]]:
    match = re.search(r"public const KNOWN_FAIL = \[(.*?)\n    \];", source, re.DOTALL)
    if match is None:
        raise SystemExit("import fixture known-fail list is missing")
    return {"html": set(PATTERN.findall(match.group(1)))}


def show(path: str) -> str | None:
    shown = subprocess.run(["git", "show", f"{BASE}:{path}"], capture_output=True, text=True, check=False)
    return shown.stdout if shown.returncode == 0 else None


def base_failure_ids() -> dict[str, set[str]] | None:
    source = show(SOURCE)
    if source is not None:
        return failure_ids(source)
    legacy = show(LEGACY_SOURCE)
    return legacy_failure_ids(legacy) if legacy is not None else None


def base_case_ids() -> set[str] | None:
    """The fixture case ids at the spec pin of the base branch; a case new in a pin move brings its own entries."""
    manifest = subprocess.run(
        ["git", "show", f"{BASE}:spec/conformance/import/manifest.json"], capture_output=True, text=True, check=False
    )
    if manifest.returncode != 0:
        return None
    ids: set[str] = set()
    for entry in json.loads(manifest.stdout)["formats"].values():
        for name in entry["files"]:
            shown = subprocess.run(
                ["git", "show", f"{BASE}:spec/conformance/import/{name}"], capture_output=True, text=True, check=False
            )
            if shown.returncode == 0:
                ids.update(case["id"] for case in json.loads(shown.stdout)["cases"])
    return ids


current = failure_ids(Path(SOURCE).read_text())
base = base_failure_ids()
if base is None:
    print("import fixture ratchet: first runner revision")
else:
    known = base_case_ids()
    added: set[str] = set()
    for name, ids in current.items():
        # A format the runner did not run on the base branch starts its baseline here.
        if name in base:
            added |= ids - base[name]
    if known is not None:
        added &= known
    if added:
        raise SystemExit("import fixture expected failures grew: " + ", ".join(sorted(added)))
    new = sorted(set(current) - set(base))
    print(f"import fixture ratchet: {sum(map(len, current.values()))} failures, none added; first run: {', '.join(new) or 'none'}")
