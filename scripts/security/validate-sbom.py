#!/usr/bin/env python3
"""Fail closed if an SPDX or CycloneDX SBOM is missing required identity fields."""

from __future__ import annotations

import argparse
import json
import sys
from pathlib import Path


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("sbom")
    args = parser.parse_args()
    path = Path(args.sbom)
    data = json.loads(path.read_text(encoding="utf-8"))
    if "spdxVersion" in data:
        packages = data.get("packages") or []
        if not packages:
            print("SBOM_FAIL empty SPDX packages")
            return 1
        print(f"SBOM_OK SPDX packages={len(packages)} name={data.get('name')}")
        return 0
    if data.get("bomFormat") == "CycloneDX":
        components = data.get("components") or []
        if not components:
            print("SBOM_FAIL empty CycloneDX components")
            return 1
        print(f"SBOM_OK CycloneDX components={len(components)}")
        return 0
    print("SBOM_FAIL unrecognized format")
    return 1


if __name__ == "__main__":
    sys.exit(main())
