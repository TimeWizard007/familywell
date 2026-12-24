# Security gates

This file describes the fork's source and image security gates. It does not describe a hosting environment.

## What runs

| Workflow | When | Publishes |
|---|---|---|
| `tests.yml` | Push and pull request to `main` and `dev` | No |
| `lint.yml` | Push and pull request to `main` and `dev` | No |
| `security.yml` | Push and pull request; also called by publication workflows | No |
| `build-image.yml` | Manual `workflow_dispatch` only | Yes, after validation |
| `release.yml` | Push of a `v*.*.*` tag | Yes, after validation |

Ordinary branch pushes and pull requests do not publish an image and do not deploy an environment.

## Gate rules

- External GitHub Actions are pinned to full commit SHAs.
- `GITHUB_TOKEN` defaults to `contents: read`. Package write is granted only to the publication job.
- Composer and npm audits run against the complete tree and the production subset.
- Candidate images are checked for integrity, secrets, misconfiguration, Trivy findings, Grype findings, and SBOM output.
- Trivy and Grype totals are reported separately. They are not added together as unique vulnerabilities.
- New unapproved Critical or High findings fail the gate.
- Known unresolved findings stay listed in `security/gates/known-open.json`. They are not approved exceptions.
- Approved exceptions, if any, live in `security/gates/exceptions.json` and must name one advisory and package identity, with rationale, owner, review date, and expiry or reassessment condition.
- Expired exceptions fail the gate.
- A compatible fix invalidates the corresponding temporary exception and requires remediation or a new explicit operator decision.
- Unknown reachability stays Unknown. Scanner output is not suppressed.
- Scanner execution failures fail the gate.
- Credible secret findings fail the gate.
- Image integrity violations fail the gate.
- Release publication also requires `security/gates/release-readiness.json` to be `PASS` with no remaining operator decisions.

Local acceptance of an unpublished candidate is not production risk acceptance.

## Publication boundaries

`build-image.yml` remains manual. `release.yml` remains tag-triggered. Reserved tags `stable`, `latest`, and `dev` stay rejected. There is no automatic production deployment workflow.
