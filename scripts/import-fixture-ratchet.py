#!/usr/bin/env python3
"""Require the PHP import fixture expected-fail set to shrink across PRs."""

import json
import re
import subprocess
from pathlib import Path


SOURCE = "tests/Conformance/ImportFixturesTest.php"
PATTERN = re.compile(r"^\s*'([^']+)' => true,$", re.MULTILINE)


def failure_ids(source: str) -> set[str]:
    match = re.search(r"public const KNOWN_FAIL = \[(.*?)\n    \];", source, re.DOTALL)
    if match is None:
        raise SystemExit("import fixture known-fail list is missing")
    return set(PATTERN.findall(match.group(1)))


base = subprocess.run(
    ["git", "show", f"origin/main:{SOURCE}"],
    capture_output=True,
    text=True,
    check=False,
)
def base_case_ids() -> set[str] | None:
    """The fixture case ids at the spec pin of origin/main; a case new in a pin move brings its own entries."""
    manifest = subprocess.run(
        ["git", "show", "origin/main:spec/conformance/import/manifest.json"], capture_output=True, text=True, check=False
    )
    if manifest.returncode != 0:
        return None
    ids: set[str] = set()
    for entry in json.loads(manifest.stdout)["formats"].values():
        for name in entry["files"]:
            shown = subprocess.run(
                ["git", "show", f"origin/main:spec/conformance/import/{name}"], capture_output=True, text=True, check=False
            )
            if shown.returncode == 0:
                ids.update(case["id"] for case in json.loads(shown.stdout)["cases"])
    return ids


if base.returncode == 0:
    current = failure_ids(Path(SOURCE).read_text())
    added = current - failure_ids(base.stdout)
    known = base_case_ids()
    if known is not None:
        added &= known
    if added:
        raise SystemExit("import fixture expected failures grew: " + ", ".join(sorted(added)))
    print(f"import fixture ratchet: {len(current)} failures, none added")
else:
    print("import fixture ratchet: first runner revision")
