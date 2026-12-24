#!/usr/bin/env python3
"""Build known-open.json from raw Trivy and Grype reports. Not an exception list."""

from __future__ import annotations

import argparse
import json
from datetime import datetime, timezone
from pathlib import Path


def add(findings: list[dict], seen: set[tuple], item: dict) -> None:
    key = (item["scanner"], item["id"], item["package"], item["installed"])
    if key in seen:
        return
    seen.add(key)
    findings.append(item)


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--trivy", required=True)
    parser.add_argument("--grype", required=True)
    parser.add_argument("--output", required=True)
    args = parser.parse_args()

    findings: list[dict] = []
    seen: set[tuple] = set()

    trivy = json.loads(Path(args.trivy).read_text(encoding="utf-8"))
    for result in trivy.get("Results") or []:
        for vuln in result.get("Vulnerabilities") or []:
            severity = str(vuln.get("Severity") or "").upper()
            if severity not in {"CRITICAL", "HIGH"}:
                continue
            add(
                findings,
                seen,
                {
                    "scanner": "trivy",
                    "id": vuln.get("VulnerabilityID"),
                    "package": vuln.get("PkgName"),
                    "installed": vuln.get("InstalledVersion"),
                    "severity": severity,
                    "fixable": bool(vuln.get("FixedVersion")),
                    "reachability": "Unknown",
                },
            )

    grype = json.loads(Path(args.grype).read_text(encoding="utf-8"))
    for match in grype.get("matches") or []:
        vuln = match.get("vulnerability") or {}
        artifact = match.get("artifact") or {}
        severity = str(vuln.get("severity") or "").upper()
        if severity not in {"CRITICAL", "HIGH"}:
            continue
        add(
            findings,
            seen,
            {
                "scanner": "grype",
                "id": vuln.get("id"),
                "package": artifact.get("name"),
                "installed": artifact.get("version"),
                "severity": severity,
                "fixable": ((vuln.get("fix") or {}).get("state") == "fixed"),
                "reachability": "Unknown",
            },
        )

    # libxml2 remains potentially reachable because the runtime links it.
    for item in findings:
        if item.get("package") == "libxml2":
            item["reachability"] = "Potentially reachable"

    payload = {
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "note": "Known unresolved findings. These are not approved release exceptions.",
        "findings": findings,
    }
    Path(args.output).write_text(json.dumps(payload, indent=2) + "\n", encoding="utf-8")
    print(f"known_open {len(findings)}")


if __name__ == "__main__":
    main()
