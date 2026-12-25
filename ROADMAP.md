# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Time\SiteTime`, `Expiry\MetaFields`, `Expiry\Validator`, `Expiry\SpecialPages`, `Expiry\PostTypes` with PHPUnit. Milestone 2: `Schedule\NextDue`, `Run\Lock`, `Run\Expirer`, `Run\BatchRunner`, `Run\RequestCheck`, with the run-once and 20-per-request tests. Milestone 3: `Log\History`, `Undo\Restorer`. Milestone 4: `Editor\BlockPanel`, `Editor\ClassicMetaBox`. Milestone 5: `Rest\Routes`, `Admin\ExpiryScreen`. Milestone 6: `Lifecycle\Uninstaller`, Site Health, Copy diagnostics, the multisite and uninstall suites (§14).

**Next:** feedback from the first users, then the **later** rows of the parity table, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).
