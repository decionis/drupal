# Decionis Commerce for Drupal

See what your own store's recent orders, refunds and promotions reveal before connecting an
account. The **Store X-ray** runs on the site, separates currencies and shows where cost data is
missing. It sends nothing off the site and labels its results as estimates.

After connection, Decionis Commerce evaluates commerce actions against your workspace's policy.
Shadow Mode records what your policy would have paused for approval or halted, without holding up
a shopper or an admin save. You can then choose **Start enforcing** for one action at a time when
the server confirms an entitlement, and **Return to Shadow** whenever you want. Remote decisions can carry signed Decision Dossiers; pending checks and local
estimates are identified separately.

[Drupal project](https://www.drupal.org/project/decionis) · [Issue queue](https://www.drupal.org/project/issues/decionis)

## Availability

Local Store X-ray, the Shadow journey, enforcement on your workspace's plan and publishing tuned
limits to your workspace are available. Billing-contact confirmation and workspace ownership claims
are not yet available in this beta.

This module is a public beta. The official [Decionis Commerce project](https://www.drupal.org/project/decionis)
hosts the public release series, with a [module-only GitHub mirror](https://github.com/decionis/drupal).
Use the [downloads page](https://commerce.decionis.com/downloads) for verified package availability,
release files, checksums, provenance and the Getting Started guide.
The machine name remains `decionis` and the Composer identity remains `drupal/decionis`.
Beta releases are not covered by Drupal's security advisory policy. The earlier private **0.1.1**
artifact remains a separate historical release. [Contact Decionis Commerce](https://decionis.com/contact)
for connected-service access and support.

## Requirements

- Drupal 10.3 or later within Drupal 10, Drupal 11, or Drupal 12. Use a PHP version supported
  by your Drupal release. The minimum is PHP 8.1 for Drupal 10, 8.3 for Drupal 11 and 8.5 for Drupal 12.
- The PHP `curl` and `sodium` extensions and the [Key module](https://www.drupal.org/project/key)
  (^1.20). Composer also installs the `decionis/php-client` dependency.
- For the optional `decionis_commerce` submodule, use Drupal Commerce 2.41 or later within
  2.x on Drupal 10, or Commerce 3.3.13 or later within 3.x on a compatible Drupal release.
  Earlier Commerce versions are excluded following the October 28, 2026 security advisories.
- Scheduled Drush cron or Drupal’s protected cron URL for deferred Shadow checks, the remaining replay, optional digests and gateway health. Automatic cron on a page request does no Decionis Commerce network work unless FPM has confirmed that the response ended.

X-ray, limit tuning, cost coverage and the local sandbox work without the API. Connect and remote
replay need the service and its Drupal-provider deployment. Enforcement needs a server-issued
entitlement; the module does not grant a trial itself. The email-code fallback and managed
billing/approver notifications also depend on Core/Accounts mail. Drupal's optional site-local
digest has its own mail configuration.

## Installation

Run this command from your Drupal project root:

```bash
composer require 'drupal/decionis:^0.1@beta'
```

Projects built from `drupal/recommended-project` already use `https://packages.drupal.org/8`. If
yours does not, first run `composer config repositories.drupal composer https://packages.drupal.org/8`.
The [downloads page](https://commerce.decionis.com/downloads) has the ZIP alternative, its checksum
and provenance.

For the base module, enable **Decionis Commerce** on the Extend page (`/admin/modules`), or run
`vendor/bin/drush en decionis -y`. On a Commerce store, also enable **Decionis Commerce for Drupal
Commerce** (`decionis_commerce`) there; enabling it adds the Cost field. The recipe below is
optional: it reapplies the same store configuration and is the repeatable path for scripted
installs.

On Drupal 10 and 11, the Decionis store commands support Drush 12 and 13. For a new Commerce 3
site, run `composer require 'drupal/commerce:^3.3.13' 'drush/drush:^12 || ^13'`. Existing Commerce 2
stores on Drupal 10 can keep Commerce 2.41 or later within 2.x. Then enable the store integration
and apply its recipe:

```bash
vendor/bin/drush en decionis_commerce -y
cd web
php core/scripts/drupal recipe modules/contrib/decionis/recipes/decionis_commerce
cd ..
vendor/bin/drush cr
```

A global `drush` works the same as `vendor/bin/drush` where it is installed.
Substitute your Drupal document root for `web` if it differs. After upgrading an existing
installation, run `vendor/bin/drush updb -y` and `vendor/bin/drush cr` from the project root.

When upgrading from the private ZIP instructions, remove the old Composer artifact repository
entry with `composer config --unset repositories.decionis` before requiring the public beta.
Keep the old ZIP and the previous Composer lock file available for recovery; the package name
has not changed.

## Configuration

Give site administrators the `administer decionis` permission. On a Commerce store, open
**Commerce → Decionis Commerce** (`/admin/commerce/decionis/decisions`). Its tabs are **Decisions**,
**Pending approvals**, **Store X-ray**, **Settings** and **Protection checklist**; **Settings** has its own
tabs for **Limits**, **Import costs**, **Sandbox** and, on a store with a Fincra payment gateway, **AgentSafe
preview**. The **Pending approvals** tab shows
how many held actions need someone. The same settings are also
linked from **Commerce → Configuration** and **Configuration → Web services**. Start with the local
Store X-ray. To enable connected Shadow checks, open `/admin/commerce/config/decionis/connect`.
With the Help module enabled, **Help → Decionis Commerce** explains the terms used on these pages.

### 1. Add variation costs

Installation, the repeatable recipe and the update hook add an editable **Cost** field to every
product variation type, including types added later. Existing values and custom form widgets are
preserved. Under **Cost base** at `/admin/commerce/config/decionis`, you can instead select the
field where your store already records unit costs.

Enter costs in each variation's sale currency. The X-ray, settings and status report show both
variation coverage and order-line coverage. Missing or mismatched costs remain **not covered**.
To import a spreadsheet, use **Import costs** at `/admin/commerce/decionis/cost-import`.
**Download a template with your current SKUs and costs** gives a `sku,cost,currency` file to fill
in; `sku,cost` also works. **Check file** validates every row and shows how many costs are new,
how many replace a different cost and how many are unchanged, with the first ten changes. Nothing is
saved until you choose **Import**, which then saves in a Batch run and reports any save failure. The
UI accepts up to 2 MiB and 5,000 rows. The Drush alternative remains:

```bash
vendor/bin/drush decionis:cost-import costs.csv
```

### 2. Run the Store X-ray

Follow the install message to `/admin/commerce/decionis/x-ray`. Users need the
_administer decionis_ permission. Choose 90 days, or any window from 30 to 365 days, and run the
scan through its progress page. It uses your site's history, without an account or an HTTP call.

The result has one headline per currency: orders below the suggested margin floor and the
estimated value below that floor, cumulative refunded payments over the limit, stacked promotions, observed outside
refunds and cost coverage. It retains totals and the top five safe references per action and
currency in State. It creates no decision rows or Dossiers.

The page says **estimate on your site, using suggested limits** and **nothing left this site**.
Amounts involved in a flagged action are not a claim of money saved. Historical margins use
available current unit costs; promotion estimates use the configuration still present on the
site. Refund history contains each payment’s cumulative refunded amount, not individual refund events. A pair of EUR 300 partial refunds therefore appears as one EUR 600 payment total. Its window uses the available changed time on Commerce 3 or payment completion time on Commerce 2. This is a starting point for review, not a reconstruction of every past policy decision.

### 3. Tune the limits

On the **Limits** tab under Settings (`/admin/commerce/config/decionis/limits`), each currency has a
refund ceiling, margin floor, stacking ceiling and repeat-refund limit. Findings show the
observations behind each suggestion; editing a value updates the counts. **Review limit changes**
lists each changed limit with its saved value, the new value, what the new value would have flagged
and the value in force now. The review holds those values: **Save limits** (or **Save and publish
limits** when connected) saves exactly what was reviewed and keeps it in Drupal configuration, so
normal config sync can deploy it. Each field states the range it accepts. The Settings page shows
where the limits stand and links to the tab. Rerun an existing X-ray after changing limits.

Each signal needs at least 20 observations to draft a percentile. Refunds and stacking use the
95th percentile; the repeat threshold is one above its 95th percentile because reaching it flags
an action. The margin floor uses the 10th percentile and never exceeds the observed median.
Sparse data uses these explicit starting points:

| Currency |                                    Refund ceiling |
| -------- | ------------------------------------------------: |
| EUR      |                                               500 |
| USD      |                                               500 |
| GBP      |                                               400 |
| NGN      |                                           150,000 |
| GHS      |                                             5,000 |
| Other    | 0, until tuned or supported by sufficient history |

The other defaults are a 12% margin floor (capped at the observed median when available), 30%
stacking ceiling and repeat threshold 3. These are starting amounts, not exchange-rate conversions.
The page identifies every fallback and its sample count.

Accepted limits drive the local X-ray and sandbox. When connected, **Save and publish limits**
also requests publication through the bounded Drupal handoff; with nothing changed and every
currency already published, there is nothing to publish. The native key retains only decision
scopes. Each currency is labelled **In force: published as version …** only after the service
confirms publication; that version is pinned for subsequent live checks. Otherwise it remains
**Draft, not in force** and the reason is shown. A 403/404 response keeps limits local. A conflict or owner-review
requirement must be resolved before assuming the local values govern remote decisions.

To change the pin by hand, open **Advanced** in Settings. **Policy version** lists your workspace's
active policy and the versions that have signed decisions for this site, newest first. **Another
version…** accepts a version copied from the workspace; one that does not exist makes every check
fail, and each action's failure setting then applies.

### 4. Connect, then see the first replay results

Open `/admin/commerce/config/decionis/connect`. The form asks for business name, billing email
(typed twice), site URL and acceptance of the terms, and lists what is sent. You do not paste a
key. Enter the store owner's address as the billing email: plan, billing and connection codes go
there, and this beta cannot move a workspace to another owner later. The checkbox to also check
the last 90 days of orders, refunds and promotions in Shadow Mode is on by default; it shows the
recent order count, is off when that is over 1,000 and is not shown when there are no recent
orders, so a large history can be replayed later with `vendor/bin/drush decionis:replay`. On a
connected site the page says so and offers Disconnect instead of a second connection.

The service fetches a signed one-time challenge from `/.well-known/decionis-challenge` or
`/decionis/challenge`. Allow these routes while connecting, including during maintenance mode.
A site behind HTTP authentication or a firewall must allow the challenge routes. The email-code
fallback for an unreachable site requires the external mail sender; while unavailable it reports
the service error instead of claiming a code was sent.

After connecting in Shadow, a progress page evaluates the first bounded replay batches before
opening **Decisions** at `/admin/commerce/decionis/decisions`. Cron continues the remaining
90-day history. Remote concurrency defaults to four requests and is configurable from one to
eight. Repeating the same source/entity/policy replay updates its row instead of doubling counts.
If the API is unavailable, the page says the action ran without a policy check; it cannot promise
a signed catch. **Connected historical replay runs in Shadow Mode, so it is not metered as
governed actions on any plan.** On the free plan it uses the plan's 1,000 Shadow Mode actions a
month, shared with live Shadow checks; once those are used, further Shadow checks are refused until
the 1st (UTC) or until a plan is chosen. Check that allowance before replaying a large history on
the free plan. Local Store X-ray runs on the site and uses no allowance. See
[How replay counts](https://decionis.com/pricing#drupal-replay).

Connection identity and key references live in State; Key stores the credentials. Importing a
pre-connect configuration snapshot does not disconnect the site. Credentials are bound to the
site URL and host. A copied site drops to Shadow, shows a copy banner and offers reconnect or
local disconnect. It cannot use the original site's pending approvals. Run database updates on
the original site before making copies; a legacy unbound installation cannot identify its own
history before the first binding is established.

### 5. Review a catch and enforce one action

The Decisions page opens with a status block: held actions waiting for someone (with their value
and a link to **Pending approvals**) and which actions are enforced. The connection, safe mode and
plan sit in a closed section, and move into view when one needs attention. Then come the largest item your policy paused or halted (or would have) in each
currency, a **Protection by action** table with enforced actions first and an **Enforce** or
**Shadow** badge, and a **Decision log** with plain-language reasons, 25 rows a page, newest first;
select **When** or **At stake** to sort. Filter the log by action (or select an action's name in a
row), outcome (halted or paused, or would have been; halted; paused for approval; without a policy
check; or waiting for one), a date range, or an order or item number; an order number also finds
the refunds on its payments. A paused row links to its approval, and each approval links back to
its decision. Outcomes read as **Would proceed**, **Would have paused for approval**, **Would have
halted**, **Paused for approval** or **Halted**; the CSV export keeps the machine values.
**Details** opens one decision with its rule codes, the workspace policy version and the full
Dossier id. **Verify the signature** displays signature status, key id, signed policy version when
present, and evidence completeness. **Download the Dossier (JSON)** downloads the full Dossier payload; if Decionis Commerce cannot be reached, the
download returns to the Decisions page with the reason. The download preserves the full Dossier payload, including its signed artifacts. An unavailable, incomplete or invalid proof is never labelled verified.

Each action links to **Start enforcing**, showing what would have been halted or paused in the
last 90 days and the amount at stake, the limits in force for that action (or that none are
published from this site, so the workspace policy decides), and listing what changes: what is halted, whether a paused action
waits on **Pending approvals** or is halted because that action has no approval path, and what
happens if Decionis Commerce cannot answer. Only that action changes, through a
permission-checked confirmation form. Enforcement follows the workspace's plan, the same plan ladder every Decionis module uses:
every plan can enforce, and each enforced action counts as a governed action. The Free plan
enforces 50 governed actions a month (the admin pages call them enforced actions); after that Decionis answers in Shadow Mode, so the action
runs and the Decisions page records why (`PLAN_SHADOW_MODE`). The plan line counts the enforced
actions this site has sent this month and warns from 40 on the Free plan. The workspace meter
also counts other sites and modules, so the site's count is the least the workspace has used. Only the selected action is enabled.
The control stays disabled with the server's reason while entitlement is absent or expired. Sites
still on the earlier trial lifecycle keep it: a server-issued **trial available** state lets the
confirmation request the 14-day trial, and trial and payment-grace deadlines return actions to
Shadow locally when they pass. [Pricing](https://decionis.com/pricing) describes the plans.
Settings shows each action's mode with the same **Start enforcing** or **Return to Shadow**
link; it never changes a mode on **Save configuration**, so every switch to Enforce passes this
confirmation. A store set to enforce store-wide before this change keeps that setting; return an
action to Shadow from its row. **Return to Shadow** returns an action to Shadow without deleting
history. Approvals already waiting stay on Pending approvals.

**Pending approvals** shows why each action paused, who asked, what is at stake, its state and its
deadline. An approver decides in Decionis Commerce; the page asks for decisions when it opens and
cron asks every five minutes. A store administrator then selects **Run once**, which runs exactly
the paused action, once: the approval is already the second check. With several ready, **Review and
run all approved** lists them with their total before running. **Withdraw…** opens a confirmation
before a held action is cancelled, which cannot be undone. If the approval request could not reach
Decionis Commerce, the row says approval was not requested yet; the page and cron ask again, or
select **Request approval again**. Actions that ran, were refused, expired or were withdrawn stay
under **Recently settled** for 14 days with what happened and what to do next, and the decision log
shows the same ending on the decision's row. Who asked, and who ran or withdrew an action, are kept
as local user ids; no name leaves the site.

For a Fincra store, start with orders, prices or promotions. Commerce Fincra has no ordinary
refund operation in Drupal. Fincra advises a separate customer payout for refund requests other
than qualifying underpayments or overpayments; the module does not execute those payouts.

## Daily review and reports

Live Shadow checks save a local pending record and send the request after the response has ended,
where FPM supports it, or through a cron queue. They do not spend the synchronous checkout
budget. A completed decision replaces the pending result once. If an admin price, promotion or
refund save would have been refused, its authorized actor gets one nudge on a subsequent page
load after evaluation. No nudge is delivered for a rolled-back save.

The opt-in weekly digest is configured in settings: enabled state, permitted recipients and day.
Drupal sends it only to selected active users who still have _administer decionis_. It contains
aggregate currency totals and links to the per-action controls, without customer data or coupon
codes. Schedule `vendor/bin/drush cron` or the protected cron URL independently of page traffic, and configure Drupal mail for delivery. On hosts where response completion cannot be confirmed, page-triggered automatic cron leaves this work queued so it cannot delay a save or checkout.

**Protection checklist** at `/admin/commerce/decionis/checklist` explains seven weighted checks:
connection, store checks switched on, cost coverage, tuned limits, an enforced action, payment-key
custody (Fincra hosting, optional) and observed outside refunds. Each missing check links to a
fix. A check that does not apply to the store, such as payment-key custody without a Fincra
gateway, shows **Not applicable** and is left out of the score. This setup score is not a safety
certification or transaction authorization.

The **Shadow report** offers X-ray and 90-day Shadow views, CSV exports and browser
printing to PDF. Aggregate reports are unsigned; the X-ray is explicitly an estimate. The Shadow
report names the store, the window and when it was generated, shows each flagged action's target
by order number or product, and keeps the individual Dossier references and verification links in
a collapsed **Evidence** section that is left out of print. No currency conversion or customer
detail is added.

## Enforcement and coverage

| Policy answer      | Refund, price, promotion, stock in Enforce                                                 | Checkout in Enforce                                                   |
| ------------------ | ------------------------------------------------------------------------------------------ | --------------------------------------------------------------------- |
| Proceed            | Runs                                                                                       | Order proceeds                                                        |
| Pause for approval | Refunds/prices wait for an approver; an action with no approval path is halted             | Proceeds; a shopper is never kept waiting                             |
| Halt               | Halted with the policy's reason                                                            | Stopped at review with a neutral message                              |
| No answer          | Halted by default, or runs logged as unchecked under the action's failure setting          | Proceeds within the configured budget, logged as unchecked            |

The CSV export keeps the machine values (`ALLOW`, `ESCALATE`, `BLOCK`,
and the `ungoverned` effect for an unchecked action).

The default synchronous checkout budget remains 120 ms. Shadow permits the action and records
its eventual result separately. Refunds are checked on the refund form before the gateway call;
prices and promotions at their entity-validation hooks; checkout at review before payment; other
orders at their placement hooks; manual stock writes with Commerce Stock before the transaction.
Custom code that skips forms/entity validation or writes directly to the database can bypass
these hook points. Unknown cost prevents a margin-coverage claim.

Held refunds and price changes appear at `/admin/commerce/decionis/approvals`, which asks
Decionis Commerce for decisions each time it opens; cron asks every five minutes too. A user with
_approve decionis holds_ opens the exact proposal in Decionis Commerce to approve or refuse it.
Staff whose refund is paused are told it is waiting on this page. A valid single-use grant can run it
once; changed, expired, already-run or stale-connection proposals are refused. Managed approver
notifications remain dependent on the service's delivery setup.

Refunds issued outside Drupal never pass its preflight. Where a supported provider integration
updates the matching Drupal payment with a refund, Decionis Commerce can show an outside-refund
observation and the decision that would have applied. An empty log does not prove that no refund
occurred.

Fincra Support confirmed on 4 November 2026 that its refund service covers underpayments
(returning the full amount received) and overpayments (returning only the excess). Other refund
requests require a separate customer payout outside Drupal. No ordinary full or partial refund
API for correctly paid purchases has been confirmed. The module does not execute these payouts,
and they are not automatically reflected as Drupal refunds. Review payout authorization in the
separate payment workflow your team uses. Failed Fincra payments recorded as refunded are
excluded from observations; the order check runs before the off-site payment redirect.

## What leaves the site

The X-ray and local limit drafting send nothing. Connecting sends the business name, billing
email, public site URL and consent needed to provision the workspace.

Remote evaluations send bounded commerce facts: amounts, currencies, SKUs, costs, order and
promotion ids, coupon counts and keyed hashes for abuse signals. They exclude customer names,
emails, addresses, coupon codes and payment details. Local recipient user ids support nudges and
mail; they are not added to policy requests. Reports and digests omit customer data and coupon
codes. Keys and site credentials are excluded from configuration exports and logs.

## Optional admin tools and AgentSafe

The **Sandbox** at `/admin/commerce/decionis/sandbox` runs the same synthetic-store report
as `vendor/bin/drush decionis:sandbox --authority=local`, through the Batch API. It checks hook wiring and
labels every result **sandbox, not production evidence**. Its ephemeral signatures prove only
that the local demo path works. The status report also identifies inactive hooks.

The sandbox rolls back its database changes. It prepares Drupal tables first because MySQL schema
changes commit transactions. Other modules' hooks can still perform external work that rollback
cannot undo; use a staging copy if the site's hooks do so. A schema change during a run triggers
cleanup and exit code 2. Exit 0 means the tested boundary holds; exit 1 means exposure.

[AgentSafe](https://github.com/decionis/agentsafe) can hold a supported Fincra gateway's
payment key under a separate service identity. The admin **AgentSafe preview** at
`/admin/commerce/decionis/gateway-preview` shows the plan and file contents with secrets redacted.
Installation and key movement remain Drush/host operations:

```bash
vendor/bin/drush decionis:gateway-setup --dry-run
```

The setup verifies service readiness before changing custody. Root uses the packaged dynamic-user
unit, readable non-secret YAML and a systemd credential. A separate-user setup prints the host's
steps; rerun with `--installed` after they are complete. User services must have proven linger
before the key moves. A service under Drupal's own account remains an amber, weaker boundary.
The plan refuses an ambiguous gateway or two populated test/live keys.

Options remain `--gateway=<id>`, `--approver=<id>`, `--installed`, `--agentsafe-version` and
`--agentsafe-release`. Without an approver, requests needing escalation are not forwarded. The
loopback service is local to its host; multi-webhead deployments need a host design before moving
keys. Readiness alone does not prove provider reachability or policy health.

Cron checks `/_agentsafe/readyz`. An outage after key movement raises a critical status error and
mails administrators through Drupal. It keeps the protected custody until an explicit rollback:

```bash
vendor/bin/drush decionis:gateway-rollback
```

Where Drupal can read the key, rollback restores access through a private Key file provider and
keeps raw secrets out of gateway configuration. Root/separate-user custody prints the precise host
steps. A test key is never silently reused for a live-mode gateway. After a same-site reconnect, the old remote authorization is disabled, but host-bound watchdog checks and explicit rollback remain available. Legacy custody without a stored site binding requires host-assisted recovery; an upgrade cannot infer a safe key path or earlier host identity. Review the dry-run plan before
using setup or rollback on a merchant host.

The package carries three Commerce Fincra compatibility patches pending upstream release. Apply
them in the consuming project before gateway setup:

```bash
composer config allow-plugins.cweagans/composer-patches true
composer require cweagans/composer-patches:^1.7
mkdir -p patches/commerce_fincra
cp web/modules/contrib/decionis/modules/decionis_commerce/gateway/patches/*.patch patches/commerce_fincra/
composer config --json extra.patches.drupal/commerce_fincra '{"API base URL":"patches/commerce_fincra/ApiBaseUrl.patch","Held secret key":"patches/commerce_fincra/HeldSecretKey.patch","Failed status":"patches/commerce_fincra/FailedStatus.patch"}'
composer update --lock
```

Keep `patches/` in the repository. [Commerce Fincra](https://www.drupal.org/project/commerce_fincra)
currently requires Drupal 10. Its supported refunds cover underpayments and overpayments as
described above; ordinary customer refund requests require a separate payout outside Drupal.
AgentSafe cannot expand that refund API scope or make a payout a Drupal refund record.

## Drush and troubleshooting

| Command                                               | Purpose                                                         |
| ----------------------------------------------------- | --------------------------------------------------------------- |
| `vendor/bin/drush decionis:sandbox --authority=local` | Offline synthetic-store check, rolled back; add `--json` for CI |
| `vendor/bin/drush decionis:replay --days=90`          | Remote Shadow replay of existing orders, refunds and promotions |
| `vendor/bin/drush decionis:replay --authority=local`  | Local estimate; creates no dashboard decision rows              |
| `vendor/bin/drush decionis:cost-import FILE.csv`      | Import variation costs from `sku,cost`                          |
| `vendor/bin/drush decionis:gateway-setup --dry-run`   | Print the host plan and redacted files                          |
| `vendor/bin/drush decionis:gateway-rollback`          | Restore supported local key access or print host recovery steps |

The sandbox also supports `--authority=hosted` with `DECIONIS_SANDBOX_API_KEY` and
`DECIONIS_SANDBOX_ORG_ID` (or lower-case Key entries), and `--authority=account` for the site's
workspace in Shadow. `--policy=<version>` pins a published policy for hosted/account runs.

- **Pending Shadow or replay rows:** run `vendor/bin/drush cron` or the protected cron URL and inspect the site queue.
  The status report warns when queued Shadow checks are more than one hour old; reading the report
  does no queue or network work. An unavailable API cannot produce a signed verdict. Local X-ray still works.
- **Copy banner:** reconnect the new site or disconnect its local copy. Do not reuse production
  approvers. URL/proxy configuration changes can also require rebinding.
- **Challenge not readable:** allow the two challenge routes. Public URLs must be HTTPS on the
  default port; configure Drupal's trusted reverse proxy settings when needed.
- **Enforce unavailable:** the server has not granted a current enforcement entitlement. The plan
  notice explains it; changing local config cannot override it. **The plan has not been read yet**
  means cron has not run since connecting; **could not be reached** means the last hourly read
  failed, and the notice shows when it was tried. Run cron and check outbound HTTPS.
- **Decisions say "Ran without a policy check" or "Halted: no policy answer":** Decionis Commerce
  did not answer within the budget, so the action's failure setting applied. The status block at
  the top of Decisions shows whether the service is answering now. **Ran without a margin check**
  means the variation had no usable cost, not an outage.
- **Verify says the service could not be reached:** nothing is wrong with the record; try again
  later. **Verify says the Dossier does not match** is different: the stored action and its signed
  record disagree, so treat it as an evidence problem and keep both copies.
- **Inactive hooks:** rebuild caches (`vendor/bin/drush cr`) and rerun the local sandbox. Check custom overrides.
- **Synchronous DNS warning:** use libcurl with threaded/c-ares resolution or a local caching
  resolver so the Enforce budget covers DNS appropriately.
- **Proof unavailable or invalid:** use the inline result and download. The
  [Dossier verifier](https://www.npmjs.com/package/@decionis/verify) also supports verification
  outside Drupal; keep trusted key material with an offline review.

Before uninstalling, export decision evidence and decide how to retain or remove decision and
approval records; Drupal refuses removal while those entities remain. An existing gateway that
depends on Decionis Commerce's custody or rollback key injection must be removed after a separate replacement gateway has been configured and verified with independent key access. A rollback alone still uses the module's private
key binding. Preserve host recovery files until the replacement gateway has been checked.

Support: [decionis.com/contact](https://decionis.com/contact). Licence: GPL-2.0-or-later; the
`decionis/php-client` dependency is Apache-2.0.

<!--
  Public links checked on 2026-11-04: drupal.org/project/key,
  drupal.org/project/commerce_fincra, decionis.com/contact, decionis.com/pricing,
  github.com/decionis/agentsafe, npmjs.com/package/@decionis/verify
  (registry API), packagist.org/packages/decionis/php-client.
  drupal.org/project/decionis and github.com/decionis/drupal now resolve to the
  official full project and the public module-only distribution mirror.
  Project issue queue verified on 2026-12-26: www.drupal.org/project/issues/decionis.
-->
