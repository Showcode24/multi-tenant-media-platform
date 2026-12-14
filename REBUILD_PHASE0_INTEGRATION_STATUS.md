# Backend rebuild, Phase 0: integration status

Date: 2026-12-14. This note records what is merged into `main` with this change, how it was verified, and what is
still open. Design: `BACKEND_REBUILD_DESIGN.md`.

## Branches merged

Each major piece of the rebuild has its own branch. Each branch is stacked on the one before it, so merging
`rebuild/ci` brings in all of them.

| Branch | Content |
|---|---|
| `chore/legacy-credentials` | `test_login.php` reads its test login from the git-ignored `.env.legacy-credentials`. `.gitignore` covers that file and the local backup folder. |
| `docs/backend-rebuild-design` | The rebuild design. Decided: D1 Laravel Control API and Workers + Go Edge, D3 MySQL, D6 keep this repository. |
| `rebuild/base` | The two branches above, plus `main` (PRs #1 and #2). |
| `rebuild/fake-provider-selftest` | The fake provider answers any `player_api` action from catalogue files. `selftest.py` has 18 checks. `.gitignore` now allows Python files under `tools/`. |
| `rebuild/contract-tests` | `tools/contract/`: the subscriber-facing contract (16 endpoints) of the current backend, recorded against two local fake providers. |
| `rebuild/ci` | GitHub Actions: secret scan of the full history, PHPUnit on SQLite and MySQL 8.4, the harness self-test, the contract test, and the admin console build. |

No application code changed. Apart from the tooling, CI and documents, the only changed files are `test_login.php`,
`.gitignore` and `.gitleaksignore`.

## Verification

| Check | Result |
|---|---|
| PHPUnit, local (SQLite) | 123/123 tests, 560 assertions |
| Fake-provider self-test, local | 18/18 |
| Contract test, local (two independent runs) | 16/16 |
| GitHub Actions run 49273643686 (commit `cbf458a`) | All 5 jobs passed: secret scan, PHPUnit SQLite, PHPUnit MySQL, self-test + contract, admin build |
| Secret scan (gitleaks 8.30.1, every commit) | Clean. Four reviewed false positives are listed by fingerprint in `.gitleaksignore`: dummy passwords in `AuthTest` and a documentation example. |

The first CI run failed: the workflow file was invalid, because environment variable names in a workflow are
case-insensitive. This was fixed in `cbf458a`.

## Not done, still open

- Decisions D2 (hosting), D4 (provider accounts) and D5 (catalogue matching).
- Rotate the legacy credentials. They were stored in plain text in local scripts; the git history is clean.
- Delete the local `.legacy-backup/` folder once the moved scripts are confirmed to work.
- If `public/db_test.php`, `public/seed_admin.php`, `public/migrate.php` or `public/test.php` were ever uploaded to a
  server, delete them there.
- The contract records current behaviours that may be bugs. The M3U and XMLTV list only local channels, and local
  channels are missing from `get_live_streams` while the shared catalogue is active. Decide each before phase 4.
- The Phase 2D harness scripts still contain a scratch path (see their README). The new self-test and the contract
  test do not.
- Nothing was deployed. No production system, DNS entry or real provider was contacted.

## Next

Phase 1 (design §14): the data model and the Laravel Control API, on its own branch. Phase 2: the Go Edge in `edge/`,
on its own branch.
