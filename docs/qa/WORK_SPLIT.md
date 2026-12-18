# Work split between fix streams (owner decision, 2026-12-18)

Two automated streams fix tickets on the Maxeme board (todo.restobox.ca, project 4) and both
merge to `main`. On 2026-12-17 they fixed the same tickets twice (#915, #922, #924/#926, #934,
#936, #938), and one copy went against an owner decision (#926). This file stops that.

## Who owns what

**Stream A: PR stream** (GitHub `axcelmedia`, branches `fix/<ticket>-...`, merged by PR)
- Every ticket on the board that Stream B did not file: the owner's TO FIX list, earlier
  tickets, and anything filed by people.
- The owner's determinations on each ticket are the spec. Read the ticket's comments first.

**Stream B: fuzz/QA stream** (branch `claude/brave-pasteur-x2sapr`, merged directly)
- Finding bugs on the DEV site (fuzz sprints) and filing them.
- Fixing the tickets it files itself. Those are titled `[FUZZ][...]` with a `[TEST]` twin, from #910 onwards.
- Checking every fix on dev after each deploy (the original attack plus bypass variants).
- Owning the regression-gate registry (`tests/Regression/gates.php`, the `regression` suite in
  `phpunit.dist.xml`, `docs/qa/REGRESSION_GATES.md`) and challenging the tests in it.
- Keeping `main` green: if `bin/regression-gate` is red on main, Stream B fixes it.

## Claim before you start

1. Before writing code for a ticket, read its comments. If it carries a `CLAIMED:` comment from the
   other stream, or an open PR / `fix/<ticket>-` branch exists, do not touch it.
2. Otherwise post a comment `CLAIMED: Stream A` (or `Stream B`) on the ticket, then start.
3. To hand a ticket over, post `RELEASED: Stream X -> Stream Y` with the reason.
4. A fix that touches another stream's open ticket (a shared helper, for example): comment on that
   ticket instead of fixing it.

## Rules both streams keep

- Every fix gets a regression-gate entry with a test proven red with the fix reverted.
- `main` stays green: run `php bin/regression-gate` before merging.
- Migrations: run `ls migrations | tail -3` right before naming one. Never reuse a name.
- Owner decisions on the board override a ticket's original suggested fix.
