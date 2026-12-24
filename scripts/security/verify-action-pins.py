#!/usr/bin/env python3
"""Fail if a workflow uses an unpinned or undocumented external action."""

from __future__ import annotations

import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PINS = json.loads((ROOT / "security/action-pins.json").read_text(encoding="utf-8"))
ALLOWED = {(item["action"], item["sha"]) for item in PINS["actions"]}
SHA_RE = re.compile(r"^[^@]+@[0-9a-f]{40}$")
USES_RE = re.compile(r"^\s*uses:\s*([^\s#]+)")


def main() -> int:
    errors: list[str] = []
    workflow_dir = ROOT / ".github/workflows"
    for path in sorted(workflow_dir.glob("*.yml")):
        for lineno, line in enumerate(path.read_text(encoding="utf-8").splitlines(), 1):
            match = USES_RE.match(line)
            if not match:
                continue
            ref = match.group(1).strip().strip("'\"")
            if ref.startswith("./"):
                continue
            if not SHA_RE.match(ref):
                errors.append(f"{path.name}:{lineno} unpinned action {ref}")
                continue
            action, sha = ref.split("@", 1)
            if (action, sha) not in ALLOWED:
                errors.append(f"{path.name}:{lineno} undocumented pin {ref}")
    if errors:
        print("PIN_FAIL")
        for error in errors:
            print(f" - {error}")
        return 1
    print("PIN_PASS")
    return 0


if __name__ == "__main__":
    sys.exit(main())
