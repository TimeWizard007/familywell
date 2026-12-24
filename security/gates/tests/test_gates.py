#!/usr/bin/env python3
"""Negative and positive controls for the security gate. Fixtures contain no real secrets."""

from __future__ import annotations

import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[3]
EVALUATE = ROOT / "security/gates/evaluate.py"


def write(path: Path, payload) -> None:
    path.write_text(json.dumps(payload, indent=2) + "\n", encoding="utf-8")


class GateTests(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        self.dir = Path(self.tmp.name)
        self.policy = self.dir / "policy"
        self.findings = self.dir / "findings"
        self.policy.mkdir()
        self.findings.mkdir()
        write(self.policy / "exceptions.json", {"exceptions": []})
        write(
            self.policy / "known-open.json",
            {
                "findings": [
                    {
                        "id": "CVE-KNOWN-1",
                        "package": "knownpkg",
                        "installed": "1.0",
                        "severity": "HIGH",
                    }
                ]
            },
        )
        write(
            self.policy / "release-readiness.json",
            {"status": "BLOCKED", "operator_decisions_required": True},
        )
        self._write_clean_findings()

    def tearDown(self) -> None:
        self.tmp.cleanup()

    def _write_clean_findings(self) -> None:
        write(
            self.findings / "trivy-vuln.json",
            {
                "Results": [
                    {
                        "Class": "os-pkgs",
                        "Vulnerabilities": [
                            {
                                "VulnerabilityID": "CVE-KNOWN-1",
                                "PkgName": "knownpkg",
                                "InstalledVersion": "1.0",
                                "Severity": "HIGH",
                            }
                        ],
                    }
                ]
            },
        )
        write(self.findings / "grype.json", {"matches": []})
        write(self.findings / "trivy-secret.json", {"Results": []})
        write(self.findings / "composer-audit-complete.json", {"advisories": {}})
        write(self.findings / "composer-audit-production.json", {"advisories": {}})
        write(self.findings / "npm-audit-complete.json", {"vulnerabilities": {}})
        write(self.findings / "npm-audit-production.json", {"vulnerabilities": {}})
        write(self.findings / "integrity-status.json", {"ok": True})
        write(self.findings / "scanner-status.json", {"exits": {"trivy": 0, "grype": 0}})

    def run_gate(self, mode: str) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            [
                sys.executable,
                str(EVALUATE),
                "--mode",
                mode,
                "--findings-dir",
                str(self.findings),
                "--policy-dir",
                str(self.policy),
                "--today",
                "2026-12-23",
            ],
            check=False,
            capture_output=True,
            text=True,
        )

    def test_ci_allows_known_open_and_keeps_it_visible(self) -> None:
        result = self.run_gate("ci")
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        report = json.loads((self.findings / "gate-report.json").read_text(encoding="utf-8"))
        self.assertEqual(report["counts"]["known_open_blocking"], 1)
        self.assertTrue(any(item["state"] == "known-open" for item in report["visible"]))

    def test_new_unapproved_critical_high_fails(self) -> None:
        write(
            self.findings / "trivy-vuln.json",
            {
                "Results": [
                    {
                        "Class": "os-pkgs",
                        "Vulnerabilities": [
                            {
                                "VulnerabilityID": "CVE-KNOWN-1",
                                "PkgName": "knownpkg",
                                "InstalledVersion": "1.0",
                                "Severity": "HIGH",
                            },
                            {
                                "VulnerabilityID": "CVE-SYNTH-NEW",
                                "PkgName": "synthpkg",
                                "InstalledVersion": "9.9",
                                "FixedVersion": "9.10",
                                "Severity": "CRITICAL",
                            },
                        ],
                    }
                ]
            },
        )
        result = self.run_gate("ci")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("new unapproved Critical/High", result.stdout)

    def test_expired_exception_fails(self) -> None:
        write(
            self.policy / "exceptions.json",
            {
                "exceptions": [
                    {
                        "id": "CVE-KNOWN-1",
                        "package": "knownpkg",
                        "installed": "1.0",
                        "rationale": "synthetic expired exception",
                        "owner": "sec001-test",
                        "review_date": "2026-01-01",
                        "expires": "2026-01-02",
                    }
                ]
            },
        )
        result = self.run_gate("ci")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("expired exception", result.stdout)

    def test_scanner_failure_fails(self) -> None:
        write(self.findings / "scanner-status.json", {"exits": {"trivy": 2, "grype": 0}})
        result = self.run_gate("ci")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("scanner failure", result.stdout)

    def test_missing_scanner_output_fails_closed(self) -> None:
        (self.findings / "trivy-vuln.json").unlink()
        result = self.run_gate("ci")
        self.assertNotEqual(result.returncode, 0)

    def test_credible_synthetic_secret_fails(self) -> None:
        write(
            self.findings / "trivy-secret.json",
            {
                "Results": [
                    {
                        "Target": "synthetic",
                        "Secrets": [
                            {
                                "RuleID": "synthetic-aws-key",
                                "Severity": "HIGH",
                                "Title": "Synthetic fixture secret",
                            }
                        ],
                    }
                ]
            },
        )
        result = self.run_gate("ci")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("secret", result.stdout)

    def test_integrity_violation_fails(self) -> None:
        write(self.findings / "integrity-status.json", {"ok": False, "reason": "synthetic"})
        result = self.run_gate("ci")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("integrity", result.stdout)

    def test_release_blocked_while_operator_decisions_remain(self) -> None:
        result = self.run_gate("release")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("operator decisions required", result.stdout)

    def test_fixable_finding_invalidates_exception(self) -> None:
        write(
            self.policy / "exceptions.json",
            {
                "exceptions": [
                    {
                        "id": "CVE-KNOWN-1",
                        "package": "knownpkg",
                        "installed": "1.0",
                        "rationale": "synthetic temporary exception",
                        "owner": "sec001-test",
                        "review_date": "2026-12-23",
                        "expires": "2027-01-23",
                    }
                ]
            },
        )
        write(
            self.findings / "trivy-vuln.json",
            {
                "Results": [
                    {
                        "Class": "os-pkgs",
                        "Vulnerabilities": [
                            {
                                "VulnerabilityID": "CVE-KNOWN-1",
                                "PkgName": "knownpkg",
                                "InstalledVersion": "1.0",
                                "FixedVersion": "1.1",
                                "Severity": "HIGH",
                            }
                        ],
                    }
                ]
            },
        )
        result = self.run_gate("ci")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("invalidated by compatible fix", result.stdout)

    def test_release_passes_with_unexpired_exception_and_readiness_pass(self) -> None:
        write(
            self.policy / "exceptions.json",
            {
                "exceptions": [
                    {
                        "id": "CVE-KNOWN-1",
                        "package": "knownpkg",
                        "installed": "1.0",
                        "rationale": "synthetic temporary exception",
                        "owner": "sec001-test",
                        "review_date": "2026-12-23",
                        "expires": "2027-01-23",
                    }
                ]
            },
        )
        write(
            self.policy / "release-readiness.json",
            {"status": "PASS", "operator_decisions_required": False},
        )
        result = self.run_gate("release")
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)


if __name__ == "__main__":
    unittest.main()
