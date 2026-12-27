<?php

declare(strict_types=1);

namespace Drupal\decionis\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\ConfigTarget;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\decionis\Connect\Connector;
use Drupal\decionis\Gate\SafeMode;
use Drupal\decionis\Gate\Settings;
use Drupal\decionis\Controller\DashboardController;
use Drupal\decionis\Notification\Digest;
use Drupal\decionis\Report\Activity;
use Drupal\decionis\Report\Health;
use Drupal\decionis\Report\Plan;
use Drupal\decionis\Report\Protection;
use Drupal\decionis\Report\Versions;
use Drupal\decionis_commerce\Form\LimitsForm;
use Drupal\decionis_commerce\Report\Coverage;

/**
 * Modes, failure policy, budget, policy version and limits.
 *
 * Modes are shown here and changed on their own confirmation pages.
 */
final class SettingsForm extends ConfigFormBase {

  public const ACTIONS = Activity::LABELS;

  /**
   * The policy choice that reads the typed version instead.
   */
  private const OTHER_VERSION = '_other';

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'decionis_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return \Drupal::hasService(LimitsForm::class) ? ['decionis.settings', 'decionis_commerce.settings'] : ['decionis.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attached']['library'][] = 'decionis/admin';
    /** @var \Drupal\decionis\Gate\Settings $settings */
    $settings = \Drupal::service(Settings::class);
    $health = \Drupal::service(Health::class)->read();
    $form['status'] = [
      '#type' => 'item',
      '#title' => $this->t('Connection'),
      '#plain_text' => $health['text'],
      '#wrapper_attributes' => ['class' => $health['level'] === 'warning' ? ['messages', 'messages--warning'] : []],
    ];
    if ($settings->connected() && $this->currentUser()->hasPermission('administer decionis')) {
      $form['check'] = [
        '#type' => 'submit',
        '#value' => $this->t('Check connection now'),
        '#name' => 'check_connection',
        '#submit' => ['::checkConnection'],
        '#limit_validation_errors' => [],
      ];
    }
    if (!$settings->connected()) {
      $form['connect'] = [
        '#type' => 'link',
        '#title' => $this->t('Connect to Decionis Commerce'),
        '#url' => Url::fromRoute('decionis.connect'),
        '#attributes' => ['class' => ['button', 'button--primary']],
        '#prefix' => '<p>' . $this->t('Run Store X-ray first to see what your own history shows. Connecting starts in Shadow Mode: every action still runs.') . '</p>',
      ];
    }
    if ($settings->copied()) {
      $form['copy'] = DisconnectForm::copyNotice();
    }
    $form['entitlement'] = [
      '#type' => 'item',
      '#title' => $this->t('Enforcement'),
      '#markup' => \Drupal::service(Plan::class)->notice(),
    ];
    if ($settings->connected()) {
      $form['safe_mode'] = [
        '#type' => 'item',
        '#title' => $this->t('Safe mode'),
        '#plain_text' => \Drupal::service(SafeMode::class)->describe(FALSE),
        '#description' => $this->t('Set by an owner or administrator in Decionis Commerce. It overrides the modes below while it is set.'),
      ];
    }
    $protection = \Drupal::state()->get('decionis.protection');
    if (is_array($protection)) {
      $weak = ($protection['tier'] ?? '') === 'web';
      $form['protection'] = [
        '#type' => 'item',
        '#title' => $this->t('Payment API protection (AgentSafe)'),
        // The tier is stated in words, not only by colour.
        '#markup' => '<span class="' . ($weak ? 'color-warning' : 'color-success') . '"><strong>' . ($weak ? $this->t('Weaker boundary:') : $this->t('Protected:')) . '</strong> ' . htmlspecialchars((string) ($protection['protection'] ?? '')) . '</span>',
      ];
    }
    // Modes are shown, never edited, here: switching an action to Enforce
    // goes through its confirmation page, with the forecast and what changes.
    $form['modes'] = [
      '#type' => 'details',
      '#title' => $this->t('Shadow and Enforce'),
      '#open' => $settings->connected(),
      '#description' => $this->t('Start or stop enforcing one action at a time. What happens when Decionis Commerce cannot answer applies in Enforce and can be set now.'),
    ];
    if ($settings->get('mode') === 'enforce') {
      $form['modes']['store'] = ['#markup' => '<p>' . $this->t('This store was set to enforce every action that follows the store-wide mode. Return an action to Shadow from its row.') . '</p>'];
    }
    $form['modes']['actions_mode'] = [
      '#type' => 'table',
      '#caption' => $this->t('Per action'),
      '#header' => [$this->t('Action'), $this->t('Mode'), $this->t('If Decionis Commerce cannot answer')],
      '#tree' => TRUE,
      '#attributes' => ['class' => ['decionis-stack']],
    ];
    $admin = $this->currentUser()->hasPermission('administer decionis');
    // The same order as the Decisions page: enforced actions first.
    $actions = self::ACTIONS;
    uksort($actions, static fn (string $a, string $b): int => ($settings->mode($b) === 'enforce') <=> ($settings->mode($a) === 'enforce'));
    foreach ($actions as $key => $label) {
      $note = match ($key) {
        'order_acceptance' => $this->t('Checkout always proceeds, so a shopper is never kept waiting, unless an owner sets safe mode to Halt.'),
        'agent_tool' => $this->t('If Decionis Commerce cannot answer, agent tool calls are always halted.'),
        default => '',
      };
      $mode = $settings->mode($key);
      $change = match (TRUE) {
        !$admin || !$settings->connected() => [],
        $mode === 'enforce' => ['#type' => 'link', '#title' => $this->t('Return to Shadow<span class="visually-hidden"> for @action</span>', ['@action' => mb_strtolower($label)]), '#url' => Url::fromRoute('decionis.shadow', ['action' => $key])],
        default => ['#type' => 'link', '#title' => $this->t('Start enforcing<span class="visually-hidden"> @action</span>', ['@action' => mb_strtolower($label)]), '#url' => Url::fromRoute('decionis.enforce', ['action' => $key])],
      };
      $form['modes']['actions_mode'][$key] = [
        'label' => ['#plain_text' => $label],
        'mode' => [
          'badge' => DashboardController::badge($mode),
          'change' => $change === [] ? [] : $change + ['#prefix' => ' '],
          '#wrapper_attributes' => ['data-label' => $this->t('Mode')],
        ],
        'failure' => [
          '#type' => 'select',
          '#title' => $this->t('If Decionis Commerce cannot answer: @action', ['@action' => $label]),
          '#title_display' => 'invisible',
          '#options' => ['closed' => $this->t('Halt until it can be checked'), 'open' => $this->t('Run, logged as unchecked')],
          '#config_target' => new ConfigTarget('decionis.settings', 'failure.' . $key, [self::class, 'failureMode']),
          '#disabled' => $key === 'order_acceptance' || $key === 'agent_tool',
          '#description' => $note,
          '#wrapper_attributes' => ['data-label' => $this->t('If Decionis Commerce cannot answer')],
        ],
      ];
    }
    $form['advanced'] = [
      '#type' => 'details',
      '#title' => $this->t('Advanced'),
      '#open' => FALSE,
    ];
    $form['advanced']['budget_ms'] = [
      '#type' => 'number',
      '#title' => $this->t('Checkout latency budget (ms)'),
      '#min' => 50,
      '#max' => 1000,
      '#config_target' => new ConfigTarget('decionis.settings', 'budget_ms', [self::class, 'checkoutBudget'], [self::class, 'checkoutBudget']),
      '#description' => $this->t('If Decionis Commerce has not answered by then, checkout proceeds and the order is logged as unchecked. A store far from the service may need more.'),
    ];
    $pin = (string) $settings->get('policy_version');
    $choices = ['' => $this->t('Your workspace’s active policy (recommended)')];
    foreach (\Drupal::service(Versions::class)->recent() as $version => $last) {
      $choices[$version] = $this->t('@version (last answered @when)', ['@version' => $version, '@when' => \Drupal::service('date.formatter')->format($last, 'short')]);
    }
    if ($pin !== '' && !isset($choices[$pin])) {
      $choices[$pin] = $this->t('@version (pinned now; has not answered this site)', ['@version' => $pin]);
    }
    $choices[self::OTHER_VERSION] = $this->t('Another version…');
    $form['advanced']['policy_choice'] = [
      '#type' => 'select',
      '#title' => $this->t('Policy version'),
      '#options' => $choices,
      '#default_value' => $pin,
      '#description' => $this->t('The versions listed have signed decisions for this site. Publishing limits pins the version it publishes.'),
    ];
    $form['advanced']['policy_version'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Version to pin'),
      '#config_target' => new ConfigTarget('decionis.settings', 'policy_version', toConfig: [self::class, 'pinnedVersion']),
      '#description' => $this->t('Copy it exactly from your Decionis Commerce workspace. A version that does not exist makes every check fail, and the action’s failure setting applies.'),
      '#states' => ['visible' => [':input[name="policy_choice"]' => ['value' => self::OTHER_VERSION]]],
    ];
    if (\Drupal::hasService(LimitsForm::class)) {
      // Limits have their own tab and their own review; here, only where they stand.
      $form['limits'] = \Drupal::service(LimitsForm::class)->summary();
      $coverage = \Drupal::service(Coverage::class)->totals();
      $form['cost_coverage'] = ['#type' => 'item', '#title' => $this->t('Cost coverage'), '#plain_text' => Protection::coverageText($coverage)];
      $form['advanced']['replay_concurrency'] = ['#type' => 'number', '#title' => $this->t('Replay requests at once'), '#config_target' => new ConfigTarget('decionis_commerce.settings', 'replay_concurrency', [self::class, 'replayConcurrency'], [self::class, 'replayConcurrency']), '#min' => 1, '#max' => 8, '#required' => TRUE, '#description' => $this->t('Limits background replay concurrency. Checkout keeps its own latency budget.')];
      $steps = [];
      foreach (['decionis.cost_import' => $this->t('Import costs, so margin can be checked'), 'decionis_commerce.xray' => $this->t('Run Store X-ray on your own history'), 'decionis.sandbox' => $this->t('Try every hook point in the sandbox'), 'decionis.checklist' => $this->t('Review the protection checklist')] as $route => $label) {
        $steps[] = ['#type' => 'link', '#title' => $label, '#url' => Url::fromRoute($route)];
      }
      $form['tools'] = ['#type' => 'details', '#title' => $this->t('First steps, on this site only'), '#open' => !$settings->connected(), 'steps' => ['#theme' => 'item_list', '#list_type' => 'ol', '#items' => $steps]];
      $form['advanced']['gateway_preview'] = ['#type' => 'link', '#title' => $this->t('AgentSafe preview (Fincra hosting)'), '#url' => Url::fromRoute('decionis.gateway_preview'), '#prefix' => '<p>', '#suffix' => '</p>', '#access' => Url::fromRoute('decionis.gateway_preview')->access()];
    }
    $form['#cache']['max-age'] = 0;
    $form = parent::buildForm(Digest::form($form), $form_state);
    // Destructive, so last: after everything a visitor came here to change.
    if ($settings->connected() || $settings->copied()) {
      $form['disconnect'] = [
        '#type' => 'details',
        '#title' => $this->t('Disconnect'),
        '#open' => FALSE,
        '#weight' => 200,
        'text' => ['#markup' => '<p>' . $this->t('After disconnecting, every action runs without a policy check. The decision log, reports, settings and limits stay on this site.') . '</p>'],
        'link' => ['#type' => 'link', '#title' => $this->t('Disconnect this site'), '#url' => Url::fromRoute('decionis.disconnect'), '#attributes' => ['class' => ['button', 'button--danger']]],
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    // These two policies are fixed even if older stored values differ.
    $form_state->setValue(['actions_mode', 'order_acceptance', 'failure'], 'open');
    $form_state->setValue(['actions_mode', 'agent_tool', 'failure'], 'closed');
    // A listed choice is the pin; "Another version" keeps the typed one.
    $choice = $form_state->getValue('policy_choice');
    if (is_string($choice) && $choice !== self::OTHER_VERSION) {
      $form_state->setValue('policy_version', $choice);
    }
    elseif (trim((string) $form_state->getValue('policy_version')) === '') {
      $form_state->setErrorByName('policy_version', $this->t('Enter the version to pin, or choose your workspace’s active policy.'));
    }
    parent::validateForm($form, $form_state);
    Digest::validate($form, $form_state);
  }

  /**
   * Asks Decionis Commerce for this workspace's status, now.
   *
   * The same call the background check makes, with the same record of it, so
   * the connection line and the plan agree with what this button says.
   */
  public function checkConnection(array &$form, FormStateInterface $form_state): void {
    $state = \Drupal::state();
    try {
      \Drupal::service(Connector::class)->refresh();
      $state->delete(Health::FAILED);
      $state->set('decionis.entitlement_checked', time());
      Health::record('status', TRUE);
      $this->messenger()->addStatus($this->t('Decionis Commerce answered: the connection works, and the plan and safe mode shown here are current.'));
    }
    catch (\Throwable) {
      $state->set(Health::FAILED, time());
      Health::record('status', FALSE);
      $this->messenger()->addError($this->t('Decionis Commerce did not answer. Nothing on this site changed. Check the site’s outbound network access, then try again; actions keep following their “If Decionis Commerce cannot answer” setting meanwhile.'));
    }
  }

  /**
   * Defaults a missing per-action failure policy to closed.
   */
  public static function failureMode(?string $value): string {
    return $value === 'open' ? 'open' : 'closed';
  }

  /**
   * Shows the original default and stores the bounded checkout budget.
   */
  public static function checkoutBudget(mixed $value, ?FormStateInterface $state = NULL): int {
    return $state === NULL ? (int) ($value ?: 120) : max(50, min(1000, (int) $value));
  }

  /**
   * Stores a trimmed, bounded policy version.
   */
  public static function pinnedVersion(?string $value): string {
    return mb_substr(trim((string) $value), 0, 120);
  }

  /**
   * Applies the default for older stores and bounds replay concurrency.
   */
  public static function replayConcurrency(mixed $value, ?FormStateInterface $state = NULL): int {
    return $state === NULL ? (int) ($value ?? 4) : max(1, min(8, (int) $value));
  }

}
