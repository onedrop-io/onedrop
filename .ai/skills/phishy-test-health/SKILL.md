---
name: phishy-test-health
description: 'Keep a growing test suite fast and worth running: measure where its time goes, find tests that wait on the clock or sit at the wrong level, duplicates and tests that prove nothing, then make the useful ones fast (fakes, parallel runs, CI shards, caches). Use when CI or the suite feels slow, when asked about test speed or whether tests are useful, after a burst of new tests, or as a periodic checkup.'
---

# Test health

A suite rots in two ways as it grows: it gets **slow**, and it fills with tests that **cost more than they catch**. Fix value first, then speed. Running a useless test faster is still waste.

## 1. Measure

Don't guess where the time goes.

- **Get real timings.** Prefer CI's: per-step times from the run's jobs, and per-test times from its log or a JUnit report (`--log-junit`). Locally, run each suite with timing on.
- **Add them up** by suite (unit, feature, integration, browser), by file and by test. Watch for summary lines ("Duration: 990s") being counted as a test.
- **Note the fixed costs:** install and setup steps, building the front end, downloading browsers. Note any that are sometimes much slower than usual.
- **Write the baseline down:** total wall time, each suite's share, test counts, and the 15 slowest files and tests.

## 2. Check value

Read the project's instructions first: its critical-flow list, its test levels, and whether deleting tests needs the owner's approval (it usually does).

For each slow file, and for every browser or end-to-end test, read the test and what it asserts, then put it in one class:

- **Keep, critical:** walks the main path of a flow on the project's critical list.
- **Keep, needs a browser:** behavior that can't be checked any other way, such as drag and drop, focus, keyboard or live updates. Say which.
- **Move:** the same bug would be caught by a cheaper test (the props or JSON a page gets, a request and its response, a pure function). Check whether one already exists, and name it.
- **Drop:** duplicates another test (name it); tests the framework, styling, copy or layout; or asserts nothing that could fail.

Also look for:

- **Clock waits:** `sleep`, fixed `wait(n)`, real timers. Wait on the condition instead (an element, an event, a job), shorten the timer in tests through config, or move the clock (time travel, fake timers).
- **Real outside calls:** network, real sandboxes, real AI. Use the project's fakes.
- **Expensive setup repeated per test:** booting a whole app or seeding big data when a factory row would do.
- **Flaky tests:** a test that has been retried or "fixed" more than once is costing more than its runtime.

Report before changing anything. Moving or dropping tests is the owner's call.

## 3. Make the keepers fast

In order of payoff:

1. **Run independent suites at the same time:** unit and feature tests in parallel processes, browser tests in separate CI jobs.
2. **Shard the slowest suite** across CI jobs, balanced by recorded timings, not by file count (Pest `--shard` with `--update-shards`; Playwright `--shard`). Each job brings its own browser, so a "one browser run per machine" rule still holds.
3. **Cache what installs the same way each time:** package managers, browsers, built assets keyed by their inputs.
4. **Fail fast:** run lint, types and static analysis before the long suites, in their own job, and make sure a failure there is reported, not hidden behind one that ran first.
5. **Fix the slowest tests one at a time,** starting from the top of the list. Rerun the timings after each change.

Never make a test faster by loosening what it checks, skipping it or raising a timeout.

## 4. Keep it healthy

- **Set budgets** the project agrees to, for example "CI under 8 minutes" and "browser tests only for the critical list", and write them in the project's instructions.
- **Check again** after a burst of new tests, when CI gets noticeably slower, or every few weeks. Compare against the last baseline.
- **Every new browser test needs a reason:** a critical flow, or something only a browser can check.

## Report

- **Baseline:** wall time, share per suite, counts, slowest files and tests, slow fixed costs.
- **Value:** a table per file (test, class, one-line reason), totals per class, and the time that moving and dropping would save.
- **Waits and waste:** each clock wait, real call and heavy setup, with its fix.
- **Speed plan:** the structural changes and the expected wall time after them.
- **Next:** the 5–10 highest-value changes, in order, marking which need the owner's approval.

Cite real files, tests and timings only.
