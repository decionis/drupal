# Decionis Commerce for Drupal: project-page source

Source copy for the [Decionis Commerce full project](https://www.drupal.org/project/decionis).
The public beta uses the `decionis` machine name and `drupal/decionis` Composer identity.
The [downloads page](https://commerce.decionis.com/downloads) lists verified release availability,
installation steps, checksums, provenance and the Getting Started guide.

## Short description

See estimates from your store's own history before connecting an account. Then review commerce
policy decisions in Shadow and enforce one action when your workspace entitlement permits it.

## Description

**Beta availability.** Local Store X-ray, the Shadow journey, enforcement on your workspace's
plan and publishing tuned limits to your workspace are available. Billing-contact confirmation and
workspace ownership claims are not yet available in this beta.

**Start with your store.** Store X-ray scans 30–365 days of local orders, refunds and promotions,
with a progress page and a headline for each currency. It shows orders below the suggested margin
floor, cumulative refunded payments over the limit, stacking, observed outside refunds and cost coverage. No account,
HTTP request or decision-log write is needed. Refund amounts are cumulative per payment and use available payment timestamps; they do not reconstruct individual partial-refund events. Every X-ray result is labelled an unsigned estimate.

**Tune limits with findings.** Limits have their own **Limits** tab under Settings. Per-currency
suggestions come from your own history, and sparse data uses explicit defaults. Editing a limit
updates its counts, and each field states the range it accepts. **Review limit changes** shows
each change with its saved value, the new value, what the new value would have flagged in the
last 90 days and the value in force now. The review holds those values: saving stores exactly
what was reviewed in Drupal configuration, and **Keep editing** returns with your edits kept.
These local limits drive the X-ray and sandbox. When connected, saving requests publication
through the bounded Drupal handoff. Each currency shows **In force: published as version …** only
after confirmation; otherwise it remains **Draft, not in force**. The confirmed version is used for
subsequent live checks. Native credentials retain their decision-only scopes.

**Cost coverage you can see.** Installation, updates and the repeatable recipe add an editable
Cost field to every variation type. Map an existing cost field or use the bounded CSV import in
the admin UI. Variation and order-line coverage remain visible; unknown or mismatched costs are
reported as not covered.

**Connect after the first insight.** One form collects business name, the store owner's billing
email, site URL and terms acceptance, says what is sent, and lets a large store defer the 90-day
replay. Credentials use Key and a State-held site/host binding, so config imports do not
disconnect the site and staging copies cannot use production approvers. The connection progress
page runs the first replay batches before landing on Decisions; cron handles the rest. Bounded
concurrency and source/entity/policy upserts prevent repeated replay from doubling its rows.
Service outages are shown honestly. Connect, mail fallback and enforcement depend on the deployed
service contracts; an unavailable entitlement keeps enforcement disabled.

**Shadow without waiting on the network.** Native checkout and admin-save checks record pending
work locally and evaluate after the response or through cron. Enforce keeps its synchronous
checkout budget and failure policy. The Decisions page shows each action's effective mode, the
action that flagged the most value in each currency and readable reasons. Completed remote decisions may link to
signed Dossiers; inline verification shows signature status, key and signed policy version when
available, and offers the complete payload to download. Pending, incomplete or invalid evidence
is never presented as verified.

**Start enforcing, one action at a time.** Each action has a control with its 90-day count, amount
involved and expected approval frequency, and the confirmation lists what will be halted, what
waits for approval and what happens if the service cannot answer. **Return to Shadow** undoes it.
A permission-checked confirmation changes only that action, subject to the
server's current entitlement. Enforcement follows the workspace's plan: each enforced action is a
governed action, the Free plan includes 50 a month, and past that Decionis answers in Shadow Mode
and the action runs, with the reason recorded. A held refund or price change uses an exact-action, single-use
grant; changed, expired or already-run proposals are refused.

**Keep reviewing.** Deferred refusals produce one nudge for the authorized admin after a successful
save. An opt-in weekly digest uses Drupal mail and rechecks recipient permissions. A seven-check
protection score links missing setup steps to their fixes. Printable X-ray and Shadow reports
include CSV, separate currencies, coverage and top items. Aggregate reports are unsigned; Shadow
reports list available individual Dossier references and verification links.

## Installation

In a Drupal project with a supported Commerce version, from the project's root folder:

```bash
composer require 'drupal/decionis:^0.1@beta'
vendor/bin/drush en decionis_commerce -y
cd web
php core/scripts/drupal recipe modules/contrib/decionis/recipes/decionis_commerce
cd ..
vendor/bin/drush cr
```

Projects built from `drupal/recommended-project` already use `https://packages.drupal.org/8`. If
yours does not, first run `composer config repositories.drupal composer https://packages.drupal.org/8`.
`composer require 'drush/drush:^12 || ^13'` adds `vendor/bin/drush` to a project; a global `drush` works the same
where it is installed. Use `docroot` instead of `web` if that is your Drupal root. The [downloads page](https://commerce.decionis.com/downloads)
has the ZIP alternative, its checksum and provenance, and the
[Getting Started guide](https://commerce.decionis.com/downloads/drupal/getting-started).

## Scope and boundaries

The `decionis_commerce` module covers supported refund forms, variation price validation, promotions/coupons,
order review/placement and manual stock writes with Commerce Stock. Custom code that skips those
hooks or writes directly to the database can bypass them. The local sandbox, available through
the admin UI and Drush, checks wiring using rolled-back synthetic records and is labelled sandbox,
not production evidence.

Refunds issued outside Drupal never pass its preflight. A supported provider integration can make
one visible afterward only by updating the matching Drupal payment with a refund.

Fincra Support confirmed on 4 November 2026 that refunds cover underpayments (the full amount
received) and overpayments (the excess). Other refund requests require a separate customer payout
outside Drupal. No ordinary full or partial refund API for correctly paid purchases has been
confirmed. The module does not execute those payouts, and they are not automatically reflected
as Drupal refunds. Fincra stores should start with orders, prices and promotions, and review
payout authorization in their separate payment workflow. Failed Fincra payments recorded as
refunded are excluded from the outside-refund log.

Optional AgentSafe setup can hold a supported payment key under root or a separate service user.
The UI shows redacted file/command previews; installation remains a Drush/host action. Setup
requires readiness and service lifetime checks before moving the key. Cron reports and emails
outages; explicit rollback restores supported key access or prints host steps. A service under
Drupal's own account is a weaker boundary. Fincra compatibility patches remain required until
upstream releases them.

## Data and availability

The X-ray and limit drafting send nothing. Connection sends business name, billing email, site URL
and consent for provisioning. Remote policy requests use bounded commerce facts and keyed abuse
signals, excluding customer names, emails, addresses, coupon codes and payment details. Reports,
nudges and digests contain no customer data or coupon codes. Secrets are excluded from config
exports and logs.

This is a public beta without Drupal security-advisory coverage. **Connected historical replay
runs in Shadow Mode, so it is not metered as governed actions on any plan.** On the free plan it
uses the plan's 1,000 Shadow Mode actions a month, shared with live Shadow checks; once those are
used, further Shadow checks are refused until the 1st (UTC) or until a plan is chosen. The local
Store X-ray runs on the site and uses no allowance. See
[How replay counts](https://decionis.com/pricing#drupal-replay) before sending a large history on
the free plan. Service availability, the Drupal provider deployment,
policy publication, Accounts entitlements and Core/Accounts mail remain required for connected
features. Drupal's optional digest uses its own mail setup. See the packaged README for
installation, defaults, validation scope and current limitations.

## Project images

Upload these to the project's **Images** field, in this order, with the alt text and caption
shown. The files live in `connectors/drupal/screenshots/` in the Decionis Commerce repository and
are not part of the module package. They were captured at 2x on Drupal 11 with Commerce 3 and the
core admin theme, using a synthetic store; retake them when these pages change.

| File | Alt text | Caption |
| ---- | -------- | ------- |
| `decisions.png` | Decisions page: one action waiting for an approver, which actions are enforced, the connection, safe mode and plan folded into one closed section, the action that flagged the most value in USD, with the decisions it rests on and its largest item, and a Protection by action table with a Shadow or Enforce badge and a link to each action's decisions | Decisions: what is waiting for approval, what flagged the most value in each currency, a 90-day forecast for every action, and one control per action |
| `configuration.png` | Settings page: connection with a Check connection now button, plan and safe mode, then each action's Shadow or Enforce badge with a link to change it, and what happens if Decionis Commerce cannot answer | Settings: each action's mode and the link to change it, and what happens when the service cannot answer |
| `start-enforcing.png` | Confirmation titled "Start enforcing promotions and coupons?" with the last 90 days, the published limit in force and a list of what changes | Start enforcing one action at a time: the confirmation shows the last 90 days, the limit in force and exactly what changes |

## Requirements and licence

Drupal 10.3+, 11 or 12, Commerce 3.3.13+ (or 2.41+ on Drupal 10), PHP 8.1+ with `curl`/`sodium`
(PHP 8.3 for Drupal 11, PHP 8.5 for Drupal 12; Commerce on Drupal 12 needs a Commerce release that supports it), Key and separately scheduled Drush/protected-URL cron. Page-triggered automatic cron is skipped when response completion is unconfirmed. Commerce Fincra currently requires Drupal 10.
Earlier Commerce releases with the 2026-10-28 advisories are excluded.

GPL-2.0-or-later. The `decionis/php-client` dependency is Apache-2.0.
