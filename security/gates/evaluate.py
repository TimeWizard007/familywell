#!/usr/bin/env python3
"""Evaluate FamilyWell security-gate inputs. Fail closed on scanner errors."""

from __future__ import annotations

import argparse
import json
import sys
from datetime import date, datetime, timezone
from pathlib import Path
from typing import Any


BLOCKING = {"CRITICAL", "HIGH"}


def load_json(path: Path) -> Any:
    if not path.is_file():
        raise FileNotFoundError(f"missing required file: {path}")
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except json.JSONDecodeError as exc:
        raise ValueError(f"invalid JSON in {path}: {exc}") from exc


def parse_day(value: str | None) -> date | None:
    if not value:
        return None
    return date.fromisoformat(value[:10])


def identity(finding: dict[str, Any]) -> tuple[str, str, str]:
    return (
        str(finding.get("id") or "").strip(),
        str(finding.get("package") or "").strip(),
        str(finding.get("installed") or "").strip(),
    )


def load_exceptions(path: Path, today: date) -> tuple[list[dict[str, Any]], list[str]]:
    data = load_json(path)
    exceptions = data.get("exceptions")
    if not isinstance(exceptions, list):
        raise ValueError("exceptions.json must contain an exceptions list")
    errors: list[str] = []
    valid: list[dict[str, Any]] = []
    required = ("id", "package", "installed", "rationale", "owner", "review_date")
    for idx, item in enumerate(exceptions):
        if not isinstance(item, dict):
            errors.append(f"exception[{idx}] is not an object")
            continue
        missing = [key for key in required if not str(item.get(key) or "").strip()]
        if missing:
            errors.append(f"exception[{idx}] missing {', '.join(missing)}")
            continue
        if not item.get("expires") and not item.get("reassess_when"):
            errors.append(f"exception[{idx}] needs expires or reassess_when")
            continue
        expires = parse_day(item.get("expires"))
        if expires and expires < today:
            errors.append(
                f"expired exception {item.get('id')} {item.get('package')} expired {expires.isoformat()}"
            )
            continue
        valid.append(item)
    return valid, errors


def exception_covers(exceptions: list[dict[str, Any]], finding: dict[str, Any]) -> bool:
    fid, pkg, installed = identity(finding)
    for item in exceptions:
        if (
            str(item.get("id")) == fid
            and str(item.get("package")) == pkg
            and str(item.get("installed")) == installed
        ):
            return True
    return False


def known_open_covers(known: list[dict[str, Any]], finding: dict[str, Any]) -> bool:
    fid, pkg, installed = identity(finding)
    for item in known:
        if (
            str(item.get("id")) == fid
            and str(item.get("package")) == pkg
            and str(item.get("installed") or "") == installed
        ):
            return True
    return False


def normalize_severity(value: Any) -> str:
    text = str(value or "UNKNOWN").strip().upper()
    if text in {"MODERATE", "MEDIUM"}:
        return "MEDIUM"
    return text or "UNKNOWN"


def collect_trivy(data: dict[str, Any]) -> list[dict[str, Any]]:
    findings: list[dict[str, Any]] = []
    for result in data.get("Results") or []:
        klass = result.get("Class") or ""
        for vuln in result.get("Vulnerabilities") or []:
            findings.append(
                {
                    "scanner": "trivy",
                    "class": klass,
                    "id": vuln.get("VulnerabilityID"),
                    "package": vuln.get("PkgName"),
                    "installed": vuln.get("InstalledVersion"),
                    "fixed": vuln.get("FixedVersion") or "",
                    "severity": normalize_severity(vuln.get("Severity")),
                    "fixable": bool(vuln.get("FixedVersion")),
                }
            )
    return findings


def collect_grype(data: dict[str, Any]) -> list[dict[str, Any]]:
    findings: list[dict[str, Any]] = []
    for match in data.get("matches") or []:
        vuln = match.get("vulnerability") or {}
        artifact = match.get("artifact") or {}
        fix = vuln.get("fix") or {}
        versions = fix.get("versions") or []
        findings.append(
            {
                "scanner": "grype",
                "class": artifact.get("type") or "",
                "id": vuln.get("id"),
                "package": artifact.get("name"),
                "installed": artifact.get("version"),
                "fixed": ",".join(versions),
                "severity": normalize_severity(vuln.get("severity")),
                "fixable": bool(versions) and (fix.get("state") == "fixed"),
            }
        )
    return findings


def collect_composer(data: dict[str, Any]) -> list[dict[str, Any]]:
    findings: list[dict[str, Any]] = []
    advisories = data.get("advisories") or {}
    if isinstance(advisories, list):
        iterable = []
        for item in advisories:
            iterable.append(item)
        advisories = {"_": iterable}
    if not isinstance(advisories, dict):
        raise ValueError("composer audit advisories must be an object or list")
    for package, items in advisories.items():
        for item in items or []:
            findings.append(
                {
                    "scanner": "composer",
                    "class": "composer",
                    "id": item.get("cve") or item.get("advisoryId") or item.get("advisory_id"),
                    "package": item.get("packageName") or package,
                    "installed": item.get("affectedVersions") or "",
                    "fixed": "",
                    "severity": normalize_severity(item.get("severity")),
                    "fixable": True,
                    "title": item.get("title"),
                }
            )
    return findings


def collect_npm(data: dict[str, Any]) -> list[dict[str, Any]]:
    if data.get("error"):
        raise ValueError(f"npm audit error: {data.get('error')}")
    findings: list[dict[str, Any]] = []
    vulns = data.get("vulnerabilities") or {}
    if not isinstance(vulns, dict):
        raise ValueError("npm audit vulnerabilities must be an object")
    for name, item in vulns.items():
        via = item.get("via") or []
        ids: list[str] = []
        for entry in via:
            if isinstance(entry, dict):
                ids.append(str(entry.get("url") or entry.get("title") or name))
            else:
                ids.append(str(entry))
        findings.append(
            {
                "scanner": "npm",
                "class": "npm",
                "id": ids[0] if ids else name,
                "package": name,
                "installed": str((item.get("range") or "")),
                "fixed": "",
                "severity": normalize_severity(item.get("severity")),
                "fixable": bool(item.get("fixAvailable")),
            }
        )
    return findings


def collect_secrets(data: dict[str, Any]) -> list[dict[str, Any]]:
    secrets: list[dict[str, Any]] = []
    for result in data.get("Results") or []:
        for secret in result.get("Secrets") or []:
            secrets.append(
                {
                    "target": result.get("Target"),
                    "rule": secret.get("RuleID") or secret.get("Category"),
                    "severity": normalize_severity(secret.get("Severity")),
                    "title": secret.get("Title"),
                }
            )
    return secrets


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--mode", choices=("ci", "release"), required=True)
    parser.add_argument("--findings-dir", required=True)
    parser.add_argument("--policy-dir", required=True)
    parser.add_argument("--today", default=date.today().isoformat())
    args = parser.parse_args()

    findings_dir = Path(args.findings_dir)
    policy_dir = Path(args.policy_dir)
    today = date.fromisoformat(args.today)
    report: dict[str, Any] = {
        "mode": args.mode,
        "today": today.isoformat(),
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "failures": [],
        "visible": [],
        "counts": {},
    }

    try:
        exceptions, exception_errors = load_exceptions(policy_dir / "exceptions.json", today)
        report["failures"].extend(exception_errors)
        known_doc = load_json(policy_dir / "known-open.json")
        known = known_doc.get("findings")
        if not isinstance(known, list):
            raise ValueError("known-open.json must contain a findings list")
        readiness = load_json(policy_dir / "release-readiness.json")
    except Exception as exc:  # fail closed
        print(f"GATE_FAIL policy load: {exc}", file=sys.stderr)
        return 2

    scanner_files = {
        "trivy": findings_dir / "trivy-vuln.json",
        "grype": findings_dir / "grype.json",
        "trivy-secret": findings_dir / "trivy-secret.json",
        "composer-complete": findings_dir / "composer-audit-complete.json",
        "composer-production": findings_dir / "composer-audit-production.json",
        "npm-complete": findings_dir / "npm-audit-complete.json",
        "npm-production": findings_dir / "npm-audit-production.json",
        "integrity": findings_dir / "integrity-status.json",
        "scanner-status": findings_dir / "scanner-status.json",
    }

    collected: list[dict[str, Any]] = []
    secrets: list[dict[str, Any]] = []
    try:
        status = load_json(scanner_files["scanner-status"])
        for name, code in (status.get("exits") or {}).items():
            if int(code) != 0:
                report["failures"].append(f"scanner failure: {name} exit {code}")
        collected.extend(collect_trivy(load_json(scanner_files["trivy"])))
        collected.extend(collect_grype(load_json(scanner_files["grype"])))
        collected.extend(collect_composer(load_json(scanner_files["composer-complete"])))
        collected.extend(collect_composer(load_json(scanner_files["composer-production"])))
        collected.extend(collect_npm(load_json(scanner_files["npm-complete"])))
        collected.extend(collect_npm(load_json(scanner_files["npm-production"])))
        secrets = collect_secrets(load_json(scanner_files["trivy-secret"]))
        integrity = load_json(scanner_files["integrity"])
        if integrity.get("ok") is not True:
            report["failures"].append("image integrity violation")
    except Exception as exc:
        print(f"GATE_FAIL scanner input: {exc}", file=sys.stderr)
        return 2

    if secrets:
        report["failures"].append(f"credible secret findings: {len(secrets)}")
        report["secrets"] = secrets

    new_blocking: list[dict[str, Any]] = []
    known_blocking: list[dict[str, Any]] = []
    excepted: list[dict[str, Any]] = []
    for finding in collected:
        severity = finding["severity"]
        visible = {
            "scanner": finding["scanner"],
            "id": finding["id"],
            "package": finding["package"],
            "installed": finding["installed"],
            "severity": severity,
            "fixable": finding.get("fixable"),
            "class": finding.get("class"),
        }
        if severity not in BLOCKING:
            if severity in {"MEDIUM", "UNKNOWN"}:
                report["visible"].append(visible | {"state": "visible-nonblocking"})
            continue
        if exception_covers(exceptions, finding):
            excepted.append(visible)
            if finding.get("fixable"):
                report["failures"].append(
                    "approved exception invalidated by compatible fix: "
                    f"{finding.get('id')} {finding.get('package')} {finding.get('installed')}"
                )
                report["visible"].append(visible | {"state": "exception-invalidated-fixable"})
            else:
                report["visible"].append(visible | {"state": "approved-exception"})
            continue
        if known_open_covers(known, finding):
            known_blocking.append(visible)
            report["visible"].append(visible | {"state": "known-open"})
            continue
        new_blocking.append(visible)
        report["visible"].append(visible | {"state": "new-unapproved"})

    if new_blocking:
        report["failures"].append(
            f"new unapproved Critical/High findings: {len(new_blocking)}"
        )
        if any(item.get("fixable") for item in new_blocking):
            report["failures"].append("newly introduced fixable Critical/High findings")

    if args.mode == "release":
        unresolved = [
            item
            for item in known_blocking
            if not exception_covers(exceptions, item)
        ]
        if unresolved:
            report["failures"].append(
                f"known-open Critical/High findings without approved exception: {len(unresolved)}"
            )
        if readiness.get("operator_decisions_required") is True:
            report["failures"].append("release readiness blocked: operator decisions required")
        if str(readiness.get("status") or "").upper() != "PASS":
            report["failures"].append(
                f"release readiness status is {readiness.get('status')!r}, not PASS"
            )

    report["counts"] = {
        "trivy_findings": sum(1 for item in collected if item["scanner"] == "trivy"),
        "grype_findings": sum(1 for item in collected if item["scanner"] == "grype"),
        "composer_findings": sum(1 for item in collected if item["scanner"] == "composer"),
        "npm_findings": sum(1 for item in collected if item["scanner"] == "npm"),
        "new_blocking": len(new_blocking),
        "known_open_blocking": len(known_blocking),
        "approved_exceptions_matched": len(excepted),
        "secrets": len(secrets),
        "note": "Trivy and Grype counts are independent scanner totals, not unique combined vulnerabilities.",
    }

    out = findings_dir / "gate-report.json"
    out.write_text(json.dumps(report, indent=2) + "\n", encoding="utf-8")

    if report["failures"]:
        print("GATE_FAIL")
        for failure in report["failures"]:
            print(f" - {failure}")
        print(
            "counts trivy={trivy_findings} grype={grype_findings} "
            "new={new_blocking} known_open={known_open_blocking}".format(**report["counts"])
        )
        return 1

    print("GATE_PASS")
    print(
        "counts trivy={trivy_findings} grype={grype_findings} "
        "new={new_blocking} known_open={known_open_blocking}".format(**report["counts"])
    )
    return 0


if __name__ == "__main__":
    sys.exit(main())
