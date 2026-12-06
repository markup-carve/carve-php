#!/usr/bin/env python3
"""Require the PHP import fixture expected-fail set to shrink across PRs."""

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
if base.returncode == 0:
    current = failure_ids(Path(SOURCE).read_text())
    added = current - failure_ids(base.stdout)
    if added:
        raise SystemExit("import fixture expected failures grew: " + ", ".join(sorted(added)))
    print(f"import fixture ratchet: {len(current)} failures, none added")
else:
    print("import fixture ratchet: first runner revision")
