<?php

declare(strict_types=1);

namespace Drupal\decionis\Report;

use Drupal\decionis\Entity\Hold;

/**
 * Merchant words for recorded outcomes, modes and approval states.
 *
 * Verdict and effect codes stay in the log, the CSV export and the Dossier,
 * where the machine contract is the point. Admin pages describe what happened
 * to the action: it proceeded, paused for approval or halted.
 */
final class Wording {

  /**
   * Local reasons an approved action was not run, as opposed to a refusal.
   */
  private const NOT_RUN = [
    'CONNECTION_CHANGED' => TRUE,
    'NO_EXECUTOR' => TRUE,
    'CHANGED' => TRUE,
    'GRANT_EXPIRED' => TRUE,
    'CLAIM_REFUSED' => TRUE,
    'FAILED' => TRUE,
  ];

  /**
   * What happened to one recorded action, in the merchant's words.
   *
   * @param string $verdict
   *   The recorded verdict code, or an empty string when none was returned.
   * @param string $effect
   *   The recorded local effect.
   * @param string $mode
   *   The recorded mode: shadow or enforce.
   * @param list<string> $reasons
   *   The recorded reason codes, which say why an enforced flag still ran.
   * @param bool $checkout
   *   TRUE for an order at checkout, which never waits for an approver.
   */
  public static function outcome(string $verdict, string $effect, string $mode, array $reasons = [], bool $checkout = FALSE): string {
    $text = match ($effect) {
      'pending', 'evaluating' => t('Waiting for a policy check'),
      'ungoverned' => t('Ran without a policy check'),
      'failed_closed' => t('Halted: no policy answer'),
      'not_covered' => t('Ran without a margin check (no cost)'),
      'outside' => t('Made outside Drupal'),
      'held' => t('Paused for approval'),
      'blocked' => t('Halted'),
      default => NULL,
    };
    if ($text !== NULL) {
      return (string) $text;
    }
    $shadow = $mode !== 'enforce';
    // Checkout never waits: an order the policy would send for review goes
    // through, and the log says it needed review rather than "paused".
    if ($checkout && in_array($verdict, ['ESCALATE', 'HOLD'], TRUE)) {
      return (string) ($shadow ? t('Would proceed, needs review (checkout never waits)') : t('Proceeded, needs review (checkout never waits)'));
    }
    // An enforced action the policy flagged ran anyway: say why.
    if (!$shadow && in_array($verdict, ['BLOCK', 'ESCALATE', 'HOLD'], TRUE)) {
      if (in_array('PLAN_SHADOW_MODE', $reasons, TRUE)) {
        return (string) t('Proceeded: this month’s enforced actions are used up');
      }
      if (in_array('SAFE_MODE_SHADOW', $reasons, TRUE)) {
        return (string) t('Proceeded: safe mode is in Shadow');
      }
    }
    return (string) match ($verdict) {
      'ALLOW' => $shadow ? t('Would proceed') : t('Proceeded'),
      'BLOCK' => $shadow ? t('Would have halted') : t('Proceeded (policy said halt)'),
      'ESCALATE', 'HOLD' => $shadow ? t('Would have paused for approval') : t('Proceeded (the policy asked for approval)'),
      '' => t('No policy answer'),
      default => t('Recorded'),
    };
  }

  /**
   * A mode as a label.
   */
  public static function mode(string $mode): string {
    return (string) ($mode === 'enforce' ? t('Enforce') : t('Shadow'));
  }

  /**
   * Where a logged action came from, for actions not run live on this site.
   */
  public static function source(string $source, string $mode): string {
    return (string) match ($source) {
      'replay' => t('History replay'),
      'webhook' => t('Observed'),
      default => self::mode($mode),
    };
  }

  /**
   * An approval state as a label.
   */
  public static function hold(string $state): string {
    return (string) match ($state) {
      'pending' => t('Waiting for approval'),
      'approved' => t('Approved: ready to run once'),
      'refused' => t('Refused'),
      'expired' => t('Approval expired'),
      'executing' => t('Running'),
      'executed' => t('Ran once after approval'),
      default => t('Unknown (@state)', ['@state' => $state]),
    };
  }

  /**
   * How an outcome should stand out in the log: halt, pause, review or none.
   */
  public static function tone(string $verdict, string $effect, string $mode, bool $checkout = FALSE): string {
    $flagged = in_array($verdict, ['ESCALATE', 'HOLD'], TRUE);
    return match (TRUE) {
      in_array($effect, ['blocked', 'failed_closed'], TRUE) => 'halt',
      $effect === 'held' => 'pause',
      $effect !== 'proceeded' => '',
      $flagged && $checkout => 'review',
      // An enforced action that proceeded despite a flag (plan or safe mode)
      // did not stop anything; only Shadow's "would have" stands out.
      $mode === 'enforce' => '',
      $verdict === 'BLOCK' => 'halt',
      $flagged => 'pause',
      default => '',
    };
  }

  /**
   * One action of a kind, for a sentence about a single held action.
   */
  public static function thing(string $action): string {
    return (string) match ($action) {
      'refund_request' => t('refund'),
      'price_change' => t('price change'),
      'promotion_change' => t('promotion change'),
      'inventory_mutation' => t('stock change'),
      'order_acceptance' => t('order'),
      'agent_tool' => t('agent tool call'),
      default => $action,
    };
  }

  /**
   * One held action in a few words: what, how much and on what.
   */
  public static function item(Hold $hold): string {
    $action = $hold->value('action');
    $parts = [self::thing($action)];
    $stake = Activity::stake((float) $hold->value('at_stake'), $hold->value('currency'), $action);
    if ($stake !== '—') {
      $parts[] = $stake;
    }
    if ($hold->value('target_id') !== '') {
      $parts[] = Target::label($hold->value('target_type'), $hold->value('target_id'));
    }
    return implode(', ', $parts);
  }

  /**
   * What finally happened to a held action that is no longer waiting.
   */
  public static function resolved(Hold $hold): string {
    $reason = $hold->value('reason');
    return (string) match (TRUE) {
      $hold->value('state') === 'executed' => t('Ran once after approval'),
      $hold->value('state') === 'expired' => t('Approval expired'),
      $hold->value('state') === 'refused' && $reason === 'WITHDRAWN' => t('Withdrawn'),
      $hold->value('state') === 'refused' && isset(self::NOT_RUN[$reason]) => t('Approved, but not run'),
      $hold->value('state') === 'refused' => t('Refused by the approver'),
      default => self::hold($hold->value('state')),
    };
  }

  /**
   * What to do about a held action that is no longer waiting.
   */
  public static function next(Hold $hold): string {
    $reason = $hold->value('reason');
    $by = $hold->get('resolved_by')->value;
    return (string) match (TRUE) {
      $hold->value('state') === 'executed' => $by === NULL ? t('Nothing to do: it ran.') : t('Run by @name. Nothing else to do.', ['@name' => self::user((int) $by)]),
      $hold->value('state') === 'expired' => t('Nobody decided in time, so it did not run. If it is still needed, make the change again to ask for a new approval.'),
      $reason === 'WITHDRAWN' => $by === NULL ? t('It will not run. Make the change again if it is still needed.') : t('Withdrawn by @name. It will not run; make the change again if it is still needed.', ['@name' => self::user((int) $by)]),
      isset(self::NOT_RUN[$reason]) => Reasons::text($reason),
      default => t('The approver refused it, so it will not run.'),
    };
  }

  /**
   * Who a local user id is, for the approval queue.
   */
  public static function user(?int $uid): string {
    if ($uid === NULL) {
      return (string) t('Not recorded');
    }
    if ($uid === 0) {
      return (string) t('The site (automated)');
    }
    $account = \Drupal::entityTypeManager()->getStorage('user')->load($uid);
    return $account === NULL ? (string) t('A deleted user') : (string) $account->getDisplayName();
  }

  /**
   * One date format everywhere: day, month, year and time, site time zone.
   */
  public static function when(int $time): string {
    return \Drupal::service('date.formatter')->format($time, 'custom', 'j M Y, H:i');
  }

}
