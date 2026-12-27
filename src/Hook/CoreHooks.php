<?php

declare(strict_types=1);

namespace Drupal\decionis\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Url;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\decionis\Approval\Approvals;
use Drupal\decionis\Connect\Connector;
use Drupal\decionis\Gate\Settings;
use Drupal\decionis\Gate\Deferred;
use Drupal\decionis\Gate\SafeMode;
use Drupal\decionis\Gate\Background;
use Drupal\decionis\Notification\Digest;
use Drupal\decionis\Report\Environment;
use Drupal\decionis\Report\Health;
use Drupal\decionis\Report\Pending;
use Drupal\decionis\Report\Severity;
use Psr\Log\LoggerInterface;

/**
 * Implements core hooks for Drupal 10 and 11.
 *
 * Drupal 11.1+ uses object-oriented hooks; decionis.module calls the same
 * methods on Drupal 10.
 */
final class CoreHooks {

  use StringTranslationTrait;

  /**
   * How often the server's entitlement is read again. */
  public const REFRESH = 3600;

  public function __construct(
    private readonly Settings $settings,
    private readonly Connector $connector,
    private readonly StateInterface $state,
    private readonly LoggerInterface $logger,
    private readonly Deferred $deferred,
    private readonly Digest $digest,
    private readonly ?SafeMode $safeMode = NULL,
  ) {}

  /**
   * Refreshes entitlement and dispatches deferred work during background cron.
   *
   * The hourly entitlement refresh applies trial ends and grace periods
   * without anyone opening the settings page. The same status read carries
   * Decionis Commerce safe mode, so it runs at least once a minute of cron
   * while the stored posture is older than SafeMode::TTL.
   */
  #[Hook('cron')]
  public function cron(): void {
    if (!Background::allowed()) {
      return;
    }
    $this->deferred->dispatch();
    $this->digest->sendDue();
    // An approval decided in Decionis Commerce is ready here without anyone
    // pressing "Check approval".
    // Looked up here, not injected: hooks are built early, and the approval
    // queue must see the executors and authority registered after them.
    if ((int) $this->state->get('decionis.holds_checked', 0) <= time() - 300 && \Drupal::hasService(Approvals::class)) {
      $this->state->set('decionis.holds_checked', time());
      \Drupal::service(Approvals::class)->refreshWaiting();
    }
    $fetched = (int) ($this->settings->entitlement()['fetched_at'] ?? 0);
    $last = (int) $this->state->get('decionis.entitlement_checked', 0);
    $safeModeDue = $this->safeMode !== NULL && $this->safeMode->due() && (int) $this->state->get('decionis.safe_mode_checked', 0) <= time() - SafeMode::TTL;
    if (!$this->settings->connected() || (max($fetched, $last) > time() - self::REFRESH && !$safeModeDue)) {
      return;
    }
    $this->state->set('decionis.entitlement_checked', time());
    $this->state->set('decionis.safe_mode_checked', time());
    try {
      $this->connector->refresh();
      $this->state->delete(Health::FAILED);
      Health::record('status', TRUE);
    }
    catch (\Throwable $error) {
      Health::record('status', FALSE);
      // Admin pages say the plan and safe mode may be stale until a check
      // succeeds, instead of presenting the last known state as current.
      $this->state->set(Health::FAILED, time());
      $this->logger->warning('Decionis entitlement refresh failed (@class); the last known state stays.', ['@class' => get_class($error)]);
    }
  }

  /**
   * Qualifies a deferred nudge only when its target has actually been saved.
   */
  #[Hook('entity_insert')]
  public function entityInsert(EntityInterface $entity): void {
    $this->deferred->saved($entity);
  }

  /**
   * Qualifies an updated target inside the same successful save transaction.
   */
  #[Hook('entity_update')]
  public function entityUpdate(EntityInterface $entity): void {
    $this->deferred->saved($entity);
  }

  /**
   * Runs network maintenance only for the actual manual cron submit button.
   */
  #[Hook('form_system_cron_settings_alter')]
  public function cronForm(array &$form, FormStateInterface $formState): void {
    Background::alterCronForm($form, $formState);
  }

  /**
   * The module's help page: the journey from estimate to enforcement.
   */
  #[Hook('help')]
  public function help(string $routeName, RouteMatchInterface $routeMatch): ?string {
    if ($routeName !== 'help.page.decionis') {
      return NULL;
    }
    // A generated link is safe markup, so the @ placeholders keep it a link.
    $link = static fn (string $route, string $text): \Stringable|string => Url::fromRoute($route)->access() ? Link::fromTextAndUrl($text, Url::fromRoute($route))->toString() : $text;
    $commerce = \Drupal::moduleHandler()->moduleExists('decionis_commerce');
    $steps = [
      $commerce ? (string) $this->t('@xray: estimate what your policy would have caught in your own history. It runs on this site, needs no account and sends nothing.', ['@xray' => $link('decionis_commerce.xray', (string) $this->t('Run Store X-ray'))]) : NULL,
      $commerce ? (string) $this->t('@import so margin can be checked. Without a cost, margin rules report “not covered”.', ['@import' => $link('decionis.cost_import', (string) $this->t('Import costs'))]) : NULL,
      $commerce ? (string) $this->t('@limits: limits suggested from your own history, each with what it would have flagged. Review a change, then save and publish it; a limit is in force only once your workspace confirms the publication.', ['@limits' => $link('decionis_commerce.limits', (string) $this->t('Review your limits'))]) : NULL,
      (string) $this->t('@connect. The workspace starts in Shadow Mode: Decionis Commerce checks each action and logs what the policy would do, and every action still runs.', ['@connect' => $link('decionis.connect', (string) $this->t('Connect to Decionis Commerce'))]),
      (string) $this->t('Review @decisions: the action that flagged the most value, a forecast per action, and a signed Dossier for each decision.', ['@decisions' => $link('decionis.decisions', (string) $this->t('Decisions'))]),
      (string) $this->t('Choose “Start enforcing” for one action at a time. Return it to Shadow from the same table at any time.'),
    ];
    $terms = [
      (string) $this->t('<strong>Shadow</strong>: the policy is checked and logged; nothing is paused or halted.'),
      (string) $this->t('<strong>Enforce</strong>: the policy outcome is applied. An action can proceed, pause for approval, or be halted.'),
      (string) $this->t('<strong>Pause for approval</strong>: the action waits on @approvals until an approver decides in Decionis Commerce.', ['@approvals' => $link('decionis.approvals', (string) $this->t('Pending approvals'))]),
      (string) $this->t('<strong>If Decionis Commerce cannot answer</strong>: each action is either halted until it can be checked or runs and is logged as unchecked. Checkout always proceeds unless an owner sets safe mode to Halt.'),
      (string) $this->t('<strong>Dossier</strong>: the signed record of one decision: the policy version, the reasons and the facts checked. Verify one with <code>npx -y @decionis/verify --file dossier.json</code>.'),
      (string) $this->t('<strong>Safe mode</strong>: set by an owner in Decionis Commerce; it overrides every mode on this site while set.'),
    ];
    $output = '<h2>' . $this->t('About') . '</h2><p>' . $this->t('Decionis Commerce checks refunds, price changes, promotions, checkout, stock changes and agent tool calls against your policy before they run, and keeps a signed record of each decision.') . '</p>';
    $output .= '<h2>' . $this->t('Getting started') . '</h2><ol><li>' . implode('</li><li>', array_filter($steps)) . '</li></ol>';
    $approvals = [
      (string) $this->t('An enforced action that needs approval pauses, and Decionis Commerce asks your approver. Checkout never waits: an order that needs review proceeds and is marked for review.'),
      (string) $this->t('The approver decides in Decionis Commerce. This site checks for the answer every few minutes; choose Check approval on @approvals to ask now.', ['@approvals' => $link('decionis.approvals', (string) $this->t('Pending approvals'))]),
      (string) $this->t('Once approved, choose Run once before the deadline shown. It runs exactly the action that paused, once; the approval was the second check.'),
      (string) $this->t('Withdraw anything waiting or approved that should no longer run. Withdrawing cannot be undone.'),
      (string) $this->t('Settled actions (run, refused, expired or withdrawn) stay under Recently settled for 14 days, and in the Decision log for good.'),
    ];
    $output .= '<h2>' . $this->t('Approvals, step by step') . '</h2><ol><li>' . implode('</li><li>', $approvals) . '</li></ol>';
    $output .= '<h2>' . $this->t('Terms') . '</h2><ul><li>' . implode('</li><li>', $terms) . '</li></ul>';
    $output .= '<h2>' . $this->t('When something is wrong') . '</h2><p>' . $this->t('The @status shows whether Decionis Commerce is answering, and the @checklist lists what is left to set up. The full guide, with troubleshooting, is on the @guide.', ['@guide' => Link::fromTextAndUrl((string) $this->t('Decionis Commerce project page'), Url::fromUri('https://www.drupal.org/project/decionis'))->toString(), '@status' => $link('decionis.decisions', (string) $this->t('Decisions page')), '@checklist' => $link('decionis.checklist', (string) $this->t('protection checklist'))]) . '</p>';
    return $output;
  }

  /**
   * Builds site-local mail with no customer information.
   */
  #[Hook('mail')]
  public function mail(string $key, array &$message, array $params): void {
    Digest::mail($key, $message, $params);
  }

  /**
   * Status report entries.
   *
   * Drupal 11.2+ calls this hook; decionis_requirements() calls it before.
   *
   * @return array<string, array<string, mixed>>
   *   Requirements keyed by name.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $requirements = Environment::requirements();
    $connected = $this->settings->connected();
    $requirements['decionis_connection'] = [
      'title' => 'Decionis Commerce connection',
      'value' => $connected ? 'Connected' : 'Not connected: actions are logged as ungoverned',
      'severity' => $connected ? Severity::ok() : Severity::warning(),
    ];
    $pending = (new Pending(\Drupal::database(), \Drupal::time()))->read();
    if ($pending !== NULL && $pending['count'] > 0) {
      $requirements['decionis_shadow_pending'] = [
        'title' => 'Decionis Commerce Shadow checks',
        'value' => $this->formatPlural($pending['count'], '1 overdue Shadow check; oldest queued @age seconds ago.', '@count overdue Shadow checks; oldest queued @age seconds ago.', ['@age' => $pending['oldest_age']]),
        'severity' => Severity::warning(),
        'description' => $this->t('Shadow checks have waited more than an hour. Schedule <code>vendor/bin/drush cron</code> for this site to process queued Shadow checks and replays. On PHP-FPM, up to four checks run after each response; the rest need scheduled cron.'),
      ];
    }
    return $requirements;
  }

  /**
   * Requirements checked before database updates run.
   *
   * Drupal 11.2+ calls this hook; decionis_requirements() calls it before.
   *
   * @return array<string, array<string, mixed>>
   *   Requirements keyed by name.
   */
  #[Hook('update_requirements')]
  public function updateRequirements(): array {
    return Environment::requirements();
  }

}
