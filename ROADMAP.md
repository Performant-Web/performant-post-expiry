# Roadmap

**Now: v0.1, then v0.2.**

**v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Time\SiteTime`, `Expiry\MetaFields`, `Expiry\Validator`, `Expiry\SpecialPages`, `Expiry\PostTypes` with PHPUnit. Milestone 2: `Schedule\NextDue`, `Run\Lock`, `Run\Expirer`, `Run\BatchRunner`, `Run\RequestCheck`, with the run-once and 20-per-request tests. Milestone 3: `Log\History`, `Undo\Restorer`. Milestone 4: `Editor\BlockPanel`, `Editor\ClassicMetaBox`. Milestone 5: `Rest\Routes`, `Admin\ExpiryScreen`. Milestone 6: `Lifecycle\Uninstaller`, Site Health, Copy diagnostics, the multisite and uninstall suites (§14).

**Next:** feedback from the first users, then the **later** rows of the parity table, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).

**v0.2** (SPEC §7 "In v0.2": quick edit and bulk edit of the date, F10 and F11). v0.2 issues do not wait for a v0.1 release (Mike, 2026-12-25). **Build order, after the v0.1 milestones:** Milestone 7: `Admin\QuickEdit` with its PHPUnit and Playwright tests. Milestone 8: `Admin\BulkEdit`, with the 100-item and list-screen budget tests (§10, §12). **v0.3** (SPEC §7 "In v0.3", flow F12): email notices on expiry, free, opt-in and off by default (Mike and the lead, 2026-12-30, issue #126). Banked at `priority:3`; the planner files the build issue once the SPEC change merges.
