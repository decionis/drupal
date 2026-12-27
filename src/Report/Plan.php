<?php

declare(strict_types=1);

namespace Drupal\decionis\Report;

use Drupal\Core\Database\Connection;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\decionis\Gate\Settings;

/**
 * Displays the store's Decionis plan as the server reported it.
 *
 * The settings page and Decisions dashboard show the days remaining in a trial
 * or grace period and the link to subscribe.
 */
final class Plan {

  use StringTranslationTrait;

  /**
   * Enforced governed actions the Free plan includes each month.
   */
  private const FREE_ALLOWANCE = 50;

  /**
   * The share of the Free allowance at which the notice warns.
   */
  private const WARN_AT = 0.8;

  public function __construct(
    private readonly Settings $settings,
    private readonly StateInterface $state,
    private readonly Health $health,
    private readonly Connection $database,
  ) {}

  /**
   * The plan as one line of markup.
   */
  public function notice(): string {
    $entitlement = $this->settings->entitlement();
    if ($entitlement === []) {
      return $this->missing();
    }
    $state = (string) ($entitlement['state'] ?? 'unknown');
    $ends = $entitlement['ends_at'] ?? NULL;
    $days = is_string($ends) && strtotime($ends) !== FALSE ? max(0, (int) ceil((strtotime($ends) - time()) / 86400)) : NULL;
    $available = $this->settings->trialAvailable();
    $active = $this->settings->enforcementAllowed();
    if ($active && $state === 'plan') {
      $name = ucfirst((string) ($entitlement['plan'] ?? ''));
      $used = $this->enforcedThisMonth();
      $text = $entitlement['plan'] === 'free'
        ? $this->t('Your free plan includes enforcement for 50 actions a month. After that, actions run in Shadow Mode until next month, or until you upgrade.')
        : $this->t('Your @plan plan includes enforcement.', ['@plan' => $name]);
      if ($entitlement['plan'] === 'free' && $used >= self::FREE_ALLOWANCE * self::WARN_AT) {
        $text = $this->t('Free plan: nearly used. This site has sent @used of the 50 enforced actions included this month, and other sites and modules in your workspace count too. After 50, actions run in Shadow Mode until next month, or until you upgrade.', ['@used' => $used]);
      }
      elseif ($used > 0) {
        $text .= ' ' . $this->formatPlural($used, 'This site has sent 1 enforced action this month.', 'This site has sent @count enforced actions this month.');
      }
      if ($this->allowanceUsed()) {
        // Decionis Commerce answered in Shadow because the month's enforced
        // actions are used: say so where the owner looks, not only per row.
        $text = $this->t('@plan plan: this month’s enforced actions are used up, so actions run in Shadow Mode until next month, or until you upgrade.', ['@plan' => $name]);
      }
      $subscribe = $entitlement['subscribe_url'] ?? NULL;
      if (is_string($subscribe) && str_starts_with($subscribe, 'https://')) {
        $text .= ' <a href="' . htmlspecialchars($subscribe) . '">' . $this->t('Upgrade') . '</a>';
      }
      return (string) $text;
    }
    $text = match ($available ? 'trial_available' : ($active ? $state : 'expired')) {
      'trial_available' => $this->t('Your free 14-day enforcement trial starts when you choose “Start enforcing” for an action on the Decisions page. Actions currently run in Shadow.'),
      'trial' => $this->t('Free enforcement trial: @days days left.', ['@days' => $days ?? '?']),
      'grace' => $this->t('Payment grace period: @days days left before Shadow.', ['@days' => $days ?? '?']),
      'paid' => $this->t('Your paid plan includes enforcement.'),
      default => $this->t('Enforcement inactive: actions run in Shadow.'),
    };
    $subscribe = $entitlement['subscribe_url'] ?? NULL;
    if (is_string($subscribe) && str_starts_with($subscribe, 'https://')) {
      $text .= ' <a href="' . htmlspecialchars($subscribe) . '">' . $this->t('Subscribe') . '</a>';
    }
    return (string) $text;
  }

  /**
   * TRUE when the plan needs the owner's attention.
   *
   * A trial, grace, no plan, or a month's enforced actions used or nearly
   * used. An active paid plan stays quiet.
   */
  public function attention(): bool {
    $entitlement = $this->settings->entitlement();
    if ($entitlement === [] || !$this->settings->enforcementAllowed()) {
      return TRUE;
    }
    $state = (string) ($entitlement['state'] ?? 'unknown');
    if ($state === 'plan') {
      return $this->allowanceUsed() || (($entitlement['plan'] ?? '') === 'free' && $this->enforcedThisMonth() >= self::FREE_ALLOWANCE * self::WARN_AT);
    }
    return $state !== 'paid';
  }

  /**
   * Enforced live actions from this site the service answered this month.
   *
   * The workspace meter also counts other sites and modules, so this is the
   * least the workspace has used, never the whole.
   */
  private function enforcedThisMonth(): int {
    $org = (string) $this->settings->get('org_id');
    if ($org === '') {
      return 0;
    }
    $query = $this->database->select('decionis_decision', 'd')
      ->condition('created', strtotime(gmdate('Y-m-01 00:00:00')), '>=')
      ->condition('mode', 'enforce')
      ->condition('source', 'live')
      ->condition('org_id', $org)
      ->isNotNull('verdict');
    $query->condition($query->orConditionGroup()
      ->isNull('reasons')
      ->condition('reasons', '%' . $this->database->escapeLike('"PLAN_SHADOW_MODE"') . '%', 'NOT LIKE'));
    return (int) $query->countQuery()->execute()->fetchField();
  }

  /**
   * TRUE when the service has answered in Shadow this month for the plan.
   */
  private function allowanceUsed(): bool {
    $month = strtotime(gmdate('Y-m-01 00:00:00'));
    return (bool) $this->database->select('decionis_decision', 'd')
      ->condition('created', $month, '>=')
      ->condition('reasons', '%' . $this->database->escapeLike('"PLAN_SHADOW_MODE"') . '%', 'LIKE')
      ->range(0, 1)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Why no plan is shown: not connected, not read yet, unreachable, or none.
   */
  private function missing(): string {
    if (!$this->settings->connected()) {
      return (string) $this->t('Connect to Decionis Commerce to see your plan. Until then, every action runs in Shadow.');
    }
    $failed = $this->health->statusFailedAt();
    if ($failed !== NULL) {
      return (string) $this->t('Decionis Commerce could not be reached to read this workspace’s plan (last tried @when). Every action runs in Shadow until it answers.', ['@when' => $this->health->when($failed)]);
    }
    if ((int) $this->state->get('decionis.entitlement_checked', 0) === 0) {
      return (string) $this->t('This workspace’s plan has not been read yet. Cron reads it hourly; every action runs in Shadow until then.');
    }
    return (string) $this->t('This workspace has no enforcement plan, so every action runs in Shadow. Choose a plan in your Decionis Commerce workspace to enforce.');
  }

}
