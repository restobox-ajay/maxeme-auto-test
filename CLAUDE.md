# Rules for automated agents in this repository

## NO CI: ORG OWNER DECISION (ADR-017). Do not override.
- Do not add, restore or re-enable GitHub Actions or any other hosted CI: nothing under `.github/workflows/` or `.github/actions/`, on any branch. The org does not have the CI minutes.
- This holds for every agent and person (Claude, Ajay or anyone else). Only the org owner can reverse it, in writing.
- Run the regression gates locally before every merge: `php bin/regression-gate`.
- `tests/Architecture/NoCiWorkflowsTest.php` enforces this. Never delete or weaken it.
- Do not suggest CI as a fix or a follow-up.
- Full record: `docs/maxeme/DECISIONS.md` (ADR-017).
