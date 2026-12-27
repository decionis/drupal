# Decionis Commerce for Drupal changelog

## 0.1.2-beta4

After updating an existing site, run `vendor/bin/drush updb`, then `vendor/bin/drush cr`.
Update 10004 records which Drupal user requested each held action and which user resolved it.

Admin experience pass from a design review of the module.

- Outcomes read in plain words (**Would proceed**, **Would have paused for approval**, **Would have
  halted**, **Paused for approval**, **Halted**, **Ran without a policy check**) instead of
  `ALLOW`, `ESCALATE` and `BLOCK`. The CSV export keeps the machine values. Unknown rule codes read
  as "Your workspace rule … applied."; unknown service codes as "Decionis Commerce reported …".
- One Commerce home: **Commerce → Decionis Commerce** with tabs for Decisions, Pending approvals,
  Store X-ray, Settings and Checklist. Existing paths and the Reports and Web services entries stay.
- The Decisions page opens with a status block: whether Decionis Commerce is answering, safe mode
  and the plan. It says when the plan has not been read yet or could not be reached, instead of
  showing no plan.
- **Enforce this one** is now **Start enforcing**, and its confirmation lists what changes: what is
  halted, whether a paused action waits for approval or has no approval path, and what happens if
  the service cannot answer. **Return to Shadow** undoes it from the Decisions page.
- Connect asks for the store owner's billing email (no longer prefilled), lists what is sent, and
  lets a store defer the 90-day replay; it starts unticked above 1,000 recent orders.
- Disconnect lists its consequences. Verify tells an outage apart from a Dossier that does not
  match. Pending approvals shows the target, reason and state in words.
- Settings groups Shadow and Enforce per action in one table and moves the budget, policy pin and
  replay concurrency under **Advanced**. A help page (`/admin/help/decionis`) explains the terms.
- The decision log is paged, 25 rows at a time, filters by action and outcome, and is ordered
  by date: a replayed action keeps its own date, so row order alone was not newest first.
- The plan line counts this site's enforced governed actions this month and warns at 40 of the
  Free plan's 50; other sites and modules in the workspace count toward the same meter.
- The policy pin is a list: the workspace's active policy, the versions that signed decisions for
  this site, or another version typed in.
- On a phone, the admin top bar no longer pushes the breadcrumb and Commerce's actions off screen
  on this module's pages (a Drupal 11.5 admin theme layout issue).

Second pass, from a re-run of the same review:

- Settings shows each action's mode as an **Enforce** or **Shadow** badge with its own **Start
  enforcing** or **Return to Shadow** link. **Save configuration** no longer changes a mode, and
  the store-wide Enforce option is gone, so every switch to Enforce passes its confirmation. A
  store already set to enforce store-wide keeps that setting. Opening **Start enforcing** for an
  enforced action, or **Return to Shadow** for one in Shadow, says so instead of offering a button.
- Limits save from their own **Review limit changes** step, which lists each change before
  **Save limits** or **Save and publish limits**. **Save configuration** no longer saves or
  publishes limits; it warns when a limit was edited. With no data yet, each limit says so instead
  of "0 of 0".
- A held action is visible wherever the owner looks: the Decisions status block counts what is
  waiting and its value, and the **Pending approvals** tab shows a count. Pending approvals asks
  Decionis Commerce for decisions when it opens, and cron asks every five minutes. Staff whose
  refund is paused are told where it waits, with a link when they can open it.
- Pending approvals stacks each held action on a phone with every field shown, uses full-size
  buttons, names targets by order number or product, and links each approval to its decision.
  A paused row in the decision log links to its approval.
- The decision log filters by halted or paused separately, by date range and by order or item
  number. Dates are shorter and stay on one line; Dossier ids are shown short.
- The Decisions page has headings for **Protection by action** and **Decision log**, lists enforced
  actions first, folds the repeated totals table into one sentence, and shows why an enforced,
  flagged action still ran (for example, the month's enforced actions are used up). The Dossier
  download returns to the page with a reason instead of a plain-text error.
- Cost import checks the file first and shows how many costs are new, replaced or unchanged before
  anything is saved, and offers a template with the store's SKUs and current costs.
- Connect asks for the billing email twice, with a visible warning that the owner cannot change
  later, describes the history check in plain words, and on a connected site offers Disconnect
  instead of a second connection. Disconnect moves to the end of Settings.
- The printable report names the store, the window and when it was generated, shows targets by
  order number or product, and keeps the Dossier list in a collapsed section left out of print.
- Plainer words: "Store checks switched on", "Payment key kept outside Drupal (optional, for
  hosting)", "enforced actions", a short workspace reference instead of its full id, and staff
  messages that say "halted" and "paused for approval". Staff and shopper messages are translatable.
- Sandbox, Import costs and AgentSafe preview are tabs under Settings. The help page links to the
  project documentation. The Largest catch card follows the admin theme's dark mode.

Third pass, from a third run of the review:

- Pending approvals says why each action paused, what is at stake and who decides, and opens the
  approver's link in a new tab. When the approval request could not reach Decionis Commerce, the row
  says approval was not requested yet; the page and cron ask again, and **Request approval again**
  asks now. **Withdraw** cancels a held action before it runs. With two or more approved actions,
  **Run all approved** runs each once.
- Staff whose action is paused are told it has not run and they don't need to try again; a halted
  action tells them to ask a store administrator. A paused refund names its amount.
- **Start enforcing** shows the limits in force for that action, published from this site, or says
  that none are published and the workspace policy decides. Its 90-day line leaves out zero counts.
- Limits say per currency whether they are **Draft, not in force** or **In force** with their
  published version. **Save configuration** with an edited limit saves the other settings and opens
  the limits review.
- The Decisions page keeps what is waiting and what is enforced in view, and folds the connection,
  safe mode and plan into one closed section unless one needs attention. The decision log sorts by
  **When** or **At stake**, shows the order or item, links each action name to its filter, and opens
  each decision in its own view with its rule codes, policy version, full Dossier id and evidence
  links. The "Halted or paused, or would have been" filter shows every flagged decision; a reversed
  date range is swapped. Stock changes show no amount at stake instead of 0.00.
- The page titles are **Decisions** and **Settings**. Dates read "26 Dec 2026, 13:10".
- The Protection checklist leaves out checks that do not apply: payment-key custody counts only on a
  store with a Fincra gateway, and the **AgentSafe preview** tab appears only there.
- Disconnect names the enforced actions and the approvals that would be left waiting, with their
  value, and its button is red.
- Connect explains a wrong, expired or rate-limited email code and an unreachable service, and quotes
  a support reference for anything else.
- The Shadow report and Store X-ray report use plain column names, name each target by order or
  product, and align amounts. The sandbox says what it runs and that its results are not evidence
  about the store.
- Commands in admin messages are written as `vendor/bin/drush`.

Fourth pass, from a fourth run of the review:

- Pending approvals shows who asked for each held action, the approve-by or run-by deadline, and a
  **Decide in** link to Decionis Commerce. **Withdraw…** and **Review and run all approved** each
  open a confirmation page that lists what will happen and says it cannot be undone. **Run once**
  stays one step: the approval is already the second check, and the button names the action it
  runs. Actions that ran, were refused, expired or were withdrawn stay under **Recently settled**
  for 14 days with what happened, who acted and what to do next. Who asked and who acted are kept
  as local user ids (update 10004 adds the two fields); no name leaves the site.
- The decision log tints halted, paused and needs-review outcomes, shows the mode beside each
  outcome, and ends a paused action's row with what happened to it ("Then: withdrawn, …"), or links
  to its approval while it waits. **Sort** and **Per page** (25 or 100) sit with the filters. On a
  phone each decision is a compact card without empty fields.
- Orders at checkout that the policy sends for review read "Proceeded, needs review (checkout never
  waits)" and are counted apart in the 90-day forecast, which says "halted" for what enforcement
  stopped and "would have halted" for Shadow.
- The headline card ranks actions by the total value they flagged, says how many decisions that
  rests on (with a note under 20), names its largest single item and links to all of them.
- Each action in the protection table has a **Show these decisions** link. The 90-day sentence
  leaves out zero counts, and the links row keeps only Shadow report, Export CSV and Help.
- Limits have their own **Limits** tab under Settings. The review shows saved, new, what the new
  value would have flagged and the value in force now, and saves exactly the values it shows.
  **Keep editing** keeps your edits. Each field states the range it accepts. Settings shows where
  the limits stand and links to the tab.
- The connection line says when the last status check, approval request, Dossier check or limits
  publication got no answer, and Settings has **Check connection now**.
- Dossier verification is described in plain words; a decision's own view lists its reasons and
  keeps rule codes and the policy version under **Technical details**.
- The Protection checklist lists gaps first, shows each status as a word in a tinted pill, and
  names each next step ("Import costs", "Review and publish limits"). Reports have a back link, a
  **Print or save as PDF** button, Dossier ids linked to their decision, and no empty totals table.
- The README, Getting Started and project page say publishing tuned limits to your workspace is
  available, and describe the Limits tab and its review.
- Page names match their tabs: **Protection checklist**, **Sandbox**, **Import costs**, **AgentSafe
  preview** and **Shadow report**. Plans read "Your … plan includes enforcement." The help page
  explains the approval steps and publishing limits.

## 0.1.2-beta3

- A live action in Enforce is sent to Decionis as `ENFORCEMENT`, not `SHADOW`. It counts as a
  governed action on the workspace's plan, the same as in every other Decionis module. The
  sandbox, replay and Shadow Mode actions still ask in `SHADOW` and are never metered.
- When Decionis answers an enforced action in Shadow Mode (for example, a Free workspace past
  its 50 enforced governed actions this month), the action runs and the verdict is recorded with
  `PLAN_SHADOW_MODE`.
- Accepts the `plan` entitlement (`{state: plan, enforcement: true, plan: free|build|team|business|enterprise}`)
  that Core reports when enforcement follows the workspace's plan. There is no trial to start,
  and the Decisions page names the plan.
- Sites on beta2 keep receiving safe-mode updates and stay connected in Shadow when the workspace
  uses plan entitlements. Upgrading lets an administrator select individual actions for enforcement.
- Requires `decionis/php-client` 0.1.2, which lets a request state its mode.

## 0.1.2-beta2

Prepared on 2026-11-20. Drupal 12 readiness, from the Project Update Bot report in
[#3637364](https://www.drupal.org/project/decionis/issues/3637364).

- Status report entries use the `RequirementSeverity` enum on Drupal 11.2 and later, and the
  integer severities on earlier cores. Drupal 12 removes the `REQUIREMENT_*` constants and no
  longer converts integers, which also affected the AgentSafe gateway health entry.
- Refunds made outside Decionis Commerce read the previous payment through `getOriginal()` on
  Drupal 11.2 and later, instead of the `original` property that Drupal 12 removes.
- Removed `curl_close()` calls, which have had no effect since PHP 8.0 and are deprecated in
  PHP 8.5, the minimum PHP version for Drupal 12. The module now requires
  `decionis/php-client` 0.1.1, which drops them as well.
- Kernel and functional tests declare `#[RunTestsInSeparateProcesses]`, which Drupal 12
  requires.
- Declared Drupal 12 compatibility (`^10.3 || ^11 || ^12`). The base module is tested on Drupal
  12; `decionis_commerce` also needs a Drupal Commerce release that supports Drupal 12.
- Requirements use the Drupal 11.2 API: an install requirements class and the runtime and update
  requirements hooks. The procedural `hook_requirements()` remains for earlier cores and carries
  `#[LegacyRequirementsHook]`, so Drupal 11.3 and later skip it. Drupal 13 removes the
  unmarked form.
- Transactions that are not rolled back are committed with `Transaction::commitOrRelease()`
  where core has it. Drupal 11.5 deprecated committing by letting the object go out of scope,
  and Drupal 13 removes it.
- Handles already voided by a MySQL schema change are released without attempting another
  commit, so interrupted sandbox runs can remove their synthetic records. Drupal 11 acceptance
  now exercises this cleanup on MySQL as well as the existing Drupal 10 coverage.
- Includes the connection-bound safe-mode integration and updated Decionis Commerce display
  names. The published package and module names remain unchanged.

## 0.1.2-beta1 — first Drupal.org public beta

Prepared on 2026-11-04 with Revision 2. The official full project and public Git mirror contain
the module distribution and all three required Commerce Fincra patches. Beta releases are not
covered by Drupal's security advisory policy.

- Added archive exclusions for development tools and a reproducible module-only export that
  retains the original source commit and per-file hashes in separate release evidence.
- Made DrupalCode's PHPCS, PHPStan, PHPUnit and local sandbox checks blocking, with separate
  Drupal 11/Commerce 3, Drupal 10/Commerce 3 and Drupal 10/Commerce 2 dependency builds.
- Removed the seven doc-comment coding-standard exclusions while preserving runtime behavior
  and PHPStan generic/shape types.
- Documented Drupal Composer installation and migration from the private ZIP repository.
- Added the first-enforcement trial confirmation. Accounts starts the workspace's one 14-day
  trial; each action still needs its own administrator choice. Expired trials and grace periods
  immediately return actions to Shadow.
- Added bounded policy publication when limits are saved. Drupal pins only a confirmed version
  for the same connection and values, shows publication status per currency, and safely resolves
  uncertain requests before publishing another change. Local limits remain available when
  publication is unsupported or needs owner approval.
- Added a status-report warning for Shadow checks queued more than an hour, with scheduled-cron
  guidance. Reading the warning does not process queued work.
- Aligned installation and pricing guidance with the public downloads catalog. Connected
  historical replay is metered; the local Store X-ray uses no governed-action allowance.

Update with `composer require 'drupal/decionis:^0.1@beta' --with-dependencies`, then run
`drush updb -y` and `drush cr`. Review the README's service dependencies, supported hooks and
failure policies before enabling enforcement. Entitlements, policy publication, billing
enrollment and mail need the matching Accounts/Core services and their rollout prerequisites.
The new service authorities are disabled for this beta's initial rollout, pending the required
Account rollout evidence and live staging acceptance. The local Store X-ray and existing
Shadow journey remain available.
The native key retains only decision scopes. Fincra Support confirmed on 4 November 2026 that
refunds cover underpayments (full amount received) and overpayments (excess only). Other customer
refund requests require a separate payout outside Drupal. No ordinary refund API for correctly
paid purchases was confirmed, and these payouts are not automatically reflected as Drupal refunds.

## 0.1.1 — Revision 1 private beta

Prepared on 2026-11-04. The Composer identity remains `drupal/decionis`; this is a
private artifact release, not a Drupal.org project release or a claim of Drupal
security-advisory coverage.

- Added the guided first run, local Store X-ray, cost coverage and CSV import,
  per-currency limit suggestions, action-specific enforcement controls, printable
  reports and local sandbox tools.
- Moved live Shadow evaluations to deferred processing, with completed-result
  nudges, optional digests and a bounded connection replay. Explicit Drush or
  protected-URL cron is required where response completion cannot be confirmed.
- Bound credentials, queued work, entitlements and held approvals to the current
  site and connection. Configuration import preserves managed credentials;
  staging copies cannot use the original site's keys or approvals.
- Hardened AgentSafe setup, redacted previews, service lifetime checks, gateway
  key custody, watchdog alerts and explicit recovery. Rollback keeps raw payment
  keys out of exported Drupal configuration.
- Added this licence text and the governed private prerelease packaging path.

After adding the new ZIP to the site's Composer artifact repository, run
`composer update drupal/decionis --with-dependencies`, `drush updb -y` and
`drush cr`. Run database updates on the original site before making copies. Keep
the existing artifact available until deployment and recovery checks pass.

Local limit drafting does not publish remote policy. Provisioning, mail fallback,
entitlements, replay billing and managed approver delivery remain service-side
dependencies. Fincra has no ordinary Drupal refund operation. AgentSafe's loopback
setup needs a host design for multi-webhead deployments. Outages alert
administrators; key recovery remains explicit. The README describes the supported
hooks, failure policies and complete installation/recovery steps.

## 0.1.0 — earlier private-beta package example

Earlier installation instructions used this artifact version. No public
Drupal.org or Packagist release of `drupal/decionis` was found during the
2026-11-04 distribution audit. Version 0.1.1 avoids replacing a prior private
artifact that may already have been handed to a design partner.
