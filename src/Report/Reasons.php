<?php

declare(strict_types=1);

namespace Drupal\decionis\Report;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Plain explanations of the Drupal starter rules and local gate outcomes.
 */
final class Reasons {

  /**
   * The merchant explanation for each known code.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Translatable text, keyed by code.
   */
  public static function texts(): array {
    return [
      'refund_over_unattended_limit' => new TranslatableMarkup('This refund is above the limit for refunds without approval.'),
      'refund_exceeds_refundable' => new TranslatableMarkup('This refund exceeds the amount still available to refund.'),
      'serial_refunds_per_customer' => new TranslatableMarkup('The repeat-refund limit has been reached.'),
      'price_below_cost' => new TranslatableMarkup('This price is below the recorded cost.'),
      'unauthorized_coupon_stacking' => new TranslatableMarkup('The combined promotions exceed the stacking ceiling.'),
      'below_margin_floor' => new TranslatableMarkup('This order is below the margin floor.'),
      'oversell' => new TranslatableMarkup('This stock change would leave fewer units than promised.'),
      'COST_BASIS_UNKNOWN' => new TranslatableMarkup('The cost is missing, so the margin check could not cover this action.'),
      'NOT_CONNECTED' => new TranslatableMarkup('The site is not connected, so no policy decision was available.'),
      'GATE_ERROR' => new TranslatableMarkup('Decionis Commerce was unavailable or could not return a usable decision.'),
      'APPROVAL_NOT_AVAILABLE' => new TranslatableMarkup('This action needs approval, but approval is not available.'),
      'REJECTED' => new TranslatableMarkup('The approver refused this action.'),
      'outside_refund' => new TranslatableMarkup('This refund was made outside Drupal and was observed afterwards.'),
      'SHADOW_CONNECTION_CHANGED' => new TranslatableMarkup('The site connection changed before this queued action could be evaluated.'),
      'SHADOW_CAPTURE_FAILED' => new TranslatableMarkup('The action could not be queued for a later policy check.'),
      'AUTHENTICATION_FAILED' => new TranslatableMarkup('The site credential was not accepted by Decionis Commerce.'),
      'AUTHORIZATION_FAILED' => new TranslatableMarkup('The site credential does not allow this policy request.'),
      'NOT_FOUND' => new TranslatableMarkup('The requested policy resource was not found.'),
      'CONFLICT' => new TranslatableMarkup('The policy request conflicted with an existing record.'),
      'RATE_LIMITED' => new TranslatableMarkup('The policy service asked the site to wait before trying again.'),
      'UPSTREAM_UNAVAILABLE' => new TranslatableMarkup('Decionis Commerce was temporarily unavailable.'),
      'UPSTREAM_UNREACHABLE' => new TranslatableMarkup('Decionis Commerce could not be reached within the request budget.'),
      'REQUEST_REJECTED' => new TranslatableMarkup('Decionis Commerce did not accept the policy request.'),
      'RESPONSE_TOO_LARGE' => new TranslatableMarkup('The policy response exceeded the safe size limit.'),
      'EVALUATION_MODE_UNCONFIRMED' => new TranslatableMarkup('The response did not confirm the requested policy mode.'),
      'EVALUATION_RESPONSE_MALFORMED' => new TranslatableMarkup('The response did not contain a usable policy decision.'),
      'EVALUATION_POLICY_VERSION_MISMATCH' => new TranslatableMarkup('The response used a different policy version from the one requested.'),
      'POLICY' => new TranslatableMarkup('The policy requires this action to stop.'),
      'SAFE_MODE_HALT' => new TranslatableMarkup('Decionis Commerce safe mode is halting every checked action, so this one was not run.'),
      'SAFE_MODE_SHADOW' => new TranslatableMarkup('Decionis Commerce safe mode is in Shadow, so this outcome was recorded and not enforced.'),
      'ALREADY_RUN' => new TranslatableMarkup('This approved action has already run.'),
      'NOT_APPROVED' => new TranslatableMarkup('The approver has not approved this action yet.'),
      'EXPIRED' => new TranslatableMarkup('The approval expired before the action ran.'),
      'CONNECTION_CHANGED' => new TranslatableMarkup('The site connection changed after this approval was requested.'),
      'REPLAY_CONNECTION_CHANGED' => new TranslatableMarkup('The site connection changed during the history replay, so this action was not checked.'),
      'PLAN_SHADOW_MODE' => new TranslatableMarkup('Your plan has used this month’s enforced actions, so this outcome was recorded and not enforced. Upgrade to keep enforcing.'),
      'APPROVAL_UNAVAILABLE' => new TranslatableMarkup('Approval could not be requested, because Decionis Commerce could not be reached. This page and cron ask again, or choose Request approval again.'),
      'NO_EXECUTOR' => new TranslatableMarkup('This site has no way to run this kind of action once it is approved. Make the change by hand in Drupal.'),
      'CHANGED' => new TranslatableMarkup('The order or item changed after it was approved, so the approval no longer matches. Make the change again; it will ask for a new approval if it needs one.'),
      'GRANT_EXPIRED' => new TranslatableMarkup('The approval expired before the action ran. Make the change again to ask for a new approval.'),
      'CLAIM_REFUSED' => new TranslatableMarkup('Decionis Commerce did not confirm this approval at run time, so nothing ran. Make the change again to ask for a new approval.'),
      'FAILED' => new TranslatableMarkup('The action was approved but failed when it ran, and nothing was changed. Check the order or item, then make the change again.'),
      'WITHDRAWN' => new TranslatableMarkup('Withdrawn in Drupal before it ran.'),
    ];
  }

  /**
   * Returns plain text. Unknown codes are retained, never treated as markup.
   *
   * A code without merchant text, such as a rule named in the workspace
   * policy, is still shown so the owner can find the rule that fired.
   * Service and gate codes are upper case, so an unknown upper-case code is
   * reported as coming from Decionis Commerce rather than from the policy.
   */
  public static function text(string $code): string {
    $texts = self::texts();
    if (isset($texts[$code])) {
      return (string) $texts[$code];
    }
    // Plain text out, never markup: the code is put in after translation so
    // callers that escape do not escape it twice.
    $pattern = preg_match('/^[A-Z][A-Z0-9_]*$/', $code)
      ? new TranslatableMarkup('Decionis Commerce reported @code.')
      : new TranslatableMarkup('Your workspace rule @code applied.');
    return str_replace('@code', $code, (string) $pattern);
  }

  /**
   * Joins explanations for a decision without exposing its input payload.
   *
   * @param list<string> $codes
   *   The recorded reason codes.
   * @param bool $historicalRefund
   *   Whether refund explanations should describe cumulative history.
   */
  public static function join(array $codes, bool $historicalRefund = FALSE): string {
    $history = [
      'refund_over_unattended_limit' => new TranslatableMarkup('The payment’s cumulative refunded amount is above the limit for refunds without approval.'),
      'refund_exceeds_refundable' => new TranslatableMarkup('The payment’s cumulative refunded amount exceeds the refundable amount in the recorded snapshot.'),
      'serial_refunds_per_customer' => new TranslatableMarkup('The history-based repeat-refund limit has been reached.'),
    ];
    return implode(' ', array_map(static fn (string $code): string => $historicalRefund && isset($history[$code]) ? (string) $history[$code] : self::text($code), $codes));
  }

}
