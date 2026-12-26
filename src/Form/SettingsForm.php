<?php

declare(strict_types=1);

namespace Drupal\decionis\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\ConfigTarget;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\ToConfig;
use Drupal\Core\Url;
use Drupal\decionis\Gate\SafeMode;
use Drupal\decionis\Gate\Settings;
use Drupal\decionis\Notification\Digest;
use Drupal\decionis\Report\Plan;
use Drupal\decionis\Report\Protection;
use Drupal\decionis_commerce\Form\LimitsForm;
use Drupal\decionis_commerce\Report\Coverage;

/**
 * Shadow or Enforce, store-wide and per action; failure policy; budget.
 */
final class SettingsForm extends ConfigFormBase {

  public const ACTIONS = [
    'refund_request' => 'Refunds',
    'price_change' => 'Price changes',
    'promotion_change' => 'Promotions and coupons',
    'order_acceptance' => 'Order placement (checkout)',
    'inventory_mutation' => 'Stock adjustments',
    'agent_tool' => 'Agent tool calls',
  ];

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
    /** @var \Drupal\decionis\Gate\Settings $settings */
    $settings = \Drupal::service(Settings::class);
    if (!$form_state->has('decionis_modes')) {
      $form_state->set('decionis_modes', ['connection' => $settings->connectionIdentity(), 'active' => $settings->enforcementAllowed()]);
    }
    $form['mode_token'] = ['#type' => 'hidden', '#default_value' => \Drupal::csrfToken()->get($this->getFormId() . ':' . (string) $settings->connectionIdentity() . ':' . ($settings->enforcementAllowed() ? 'active' : 'shadow'))];
    $form['status'] = [
      '#type' => 'item',
      '#title' => $this->t('Connection'),
      '#markup' => $settings->connected()
        ? $this->t('Connected to workspace @org.', ['@org' => $settings->get('org_id')])
        : $this->t('Not connected. <a href=":url">Connect to Decionis Commerce</a> after exploring your local Store X-ray.', [':url' => Url::fromRoute('decionis.connect')->toString()]),
    ];
    if ($settings->copied()) {
      $form['copy'] = DisconnectForm::copyNotice();
    }
    if ($settings->connected() || $settings->copied()) {
      $form['disconnect'] = ['#type' => 'link', '#title' => $this->t('Disconnect this site'), '#url' => Url::fromRoute('decionis.disconnect')];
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
        '#plain_text' => \Drupal::service(SafeMode::class)->describe(),
        '#description' => $this->t('Set by an owner or administrator in Decionis Commerce. It overrides the modes below while it is set.'),
      ];
    }
    $protection = \Drupal::state()->get('decionis.protection');
    if (is_array($protection)) {
      $form['protection'] = [
        '#type' => 'item',
        '#title' => $this->t('Payment API protection (AgentSafe)'),
        '#markup' => '<span class="' . (($protection['tier'] ?? '') === 'web' ? 'color-warning' : 'color-success') . '">' . htmlspecialchars((string) ($protection['protection'] ?? '')) . '</span>',
      ];
    }
    $storeMode = [self::class, 'storeMode'];
    $actionMode = [self::class, 'actionMode'];
    $requiresSelection = $settings->selectionsRequired();
    $form['mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Store-wide mode'),
      '#options' => ['shadow' => $this->t('Shadow: log what the policy would do, run everything'), 'enforce' => $this->t('Enforce: act on the verdict')],
      '#config_target' => new ConfigTarget('decionis.settings', 'mode', $storeMode, $storeMode),
      '#disabled' => !$settings->enforcementAllowed(),
      '#description' => $settings->trialAvailable() ? $this->t('Start your free enforcement trial by choosing “Enforce this one” on the Decisions page.') : '',
    ];
    if ($requiresSelection) {
      $form['mode']['#default_value'] = 'shadow';
    }
    $form['actions_mode'] = ['#type' => 'details', '#title' => $this->t('Per action'), '#open' => TRUE, '#tree' => TRUE];
    foreach (self::ACTIONS as $key => $label) {
      $form['actions_mode'][$key] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['container-inline']],
        'mode' => [
          '#type' => 'select',
          '#title' => $label,
          '#options' => ['inherit' => $this->t('Store-wide'), 'shadow' => $this->t('Shadow'), 'enforce' => $this->t('Enforce')],
          '#config_target' => new ConfigTarget('decionis.settings', 'actions.' . $key, $actionMode, $actionMode),
          '#disabled' => !$settings->enforcementAllowed(),
        ],
        'failure' => [
          '#type' => 'select',
          '#title' => $this->t('If Decionis Commerce cannot decide'),
          '#options' => ['closed' => $this->t('Hold the action (fail closed)'), 'open' => $this->t('Run it, marked ungoverned (fail open)')],
          '#config_target' => new ConfigTarget('decionis.settings', 'failure.' . $key, [self::class, 'failureMode']),
          '#disabled' => $key === 'order_acceptance' || $key === 'agent_tool',
          '#description' => $key === 'order_acceptance' ? $this->t('Checkout always fails open, so a shopper is never held.') : ($key === 'agent_tool' ? $this->t('Agent tool calls always fail closed in Enforce.') : ''),
        ],
      ];
      if ($requiresSelection) {
        $form['actions_mode'][$key]['mode']['#default_value'] = $settings->mode($key);
      }
    }
    $form['budget_ms'] = [
      '#type' => 'number',
      '#title' => $this->t('Checkout latency budget (ms)'),
      '#min' => 50,
      '#max' => 1000,
      '#config_target' => new ConfigTarget('decionis.settings', 'budget_ms', [self::class, 'checkoutBudget'], [self::class, 'checkoutBudget']),
      '#description' => $this->t('After this, checkout proceeds and the order is marked ungoverned.'),
    ];
    $form['policy_version'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Pinned policy version'),
      '#config_target' => new ConfigTarget('decionis.settings', 'policy_version', toConfig: [self::class, 'pinnedVersion']),
      '#description' => $this->t('Empty uses your active policy.'),
    ];
    if (\Drupal::hasService(LimitsForm::class)) {
      \Drupal::service(LimitsForm::class)->build($form, $form_state);
      $coverage = \Drupal::service(Coverage::class)->totals();
      $form['cost_coverage'] = ['#type' => 'item', '#title' => $this->t('Cost coverage'), '#plain_text' => Protection::coverageText($coverage)];
      $form['replay_concurrency'] = ['#type' => 'number', '#title' => $this->t('Replay requests at once'), '#config_target' => new ConfigTarget('decionis_commerce.settings', 'replay_concurrency', [self::class, 'replayConcurrency'], [self::class, 'replayConcurrency']), '#min' => 1, '#max' => 8, '#required' => TRUE, '#description' => $this->t('Limits background replay concurrency. Checkout keeps its own latency budget.')];
      $form['tools'] = ['#type' => 'details', '#title' => $this->t('Local first-run tools'), '#open' => TRUE];
      foreach (['decionis_commerce.xray' => 'Store X-ray', 'decionis.sandbox' => 'Local sandbox', 'decionis.cost_import' => 'Import variation costs', 'decionis.gateway_preview' => 'AgentSafe dry-run preview', 'decionis.checklist' => 'Protection checklist'] as $route => $label) {
        $form['tools'][$route] = ['#type' => 'link', '#title' => $label, '#url' => Url::fromRoute($route), '#prefix' => '<p>', '#suffix' => '</p>'];
      }
    }
    $form['#cache']['max-age'] = 0;
    return parent::buildForm(Digest::form($form), $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    // These two policies are fixed even if older stored values differ.
    $form_state->setValue(['actions_mode', 'order_acceptance', 'failure'], 'open');
    $form_state->setValue(['actions_mode', 'agent_tool', 'failure'], 'closed');
    parent::validateForm($form, $form_state);
    if (\Drupal::hasService(LimitsForm::class)) {
      \Drupal::service(LimitsForm::class)->validate($form, $form_state);
    }
    Digest::validate($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    /** @var \Drupal\decionis\Gate\Settings $settings */
    $settings = \Drupal::service(Settings::class);
    $built = $form_state->get('decionis_modes');
    $identity = $settings->connectionIdentity();
    $token = $form_state->getValue('mode_token');
    $canChoose = is_array($built) && ($built['active'] ?? FALSE) === TRUE && $identity !== NULL && ($built['connection'] ?? NULL) === $identity && $settings->enforcementAllowed() && is_string($token) && \Drupal::csrfToken()->validate($token, $this->getFormId() . ':' . $identity . ':active');
    // Core copies mapped values during validation too. Only this submission,
    // after checking the original connection and token, may change a mode.
    $form_state->setTemporaryValue('decionis_save_modes', $canChoose);
    parent::submitForm($form, $form_state);
    $form_state->setTemporaryValue('decionis_save_modes', FALSE);
    if ($canChoose) {
      foreach (array_keys(self::ACTIONS) as $key) {
        $settings->selectEnforcement($key, $settings->chosen($key) === 'enforce', $identity);
      }
    }
    if (\Drupal::hasService(LimitsForm::class)) {
      \Drupal::service(LimitsForm::class)->submit($form, $form_state);
    }
  }

  /**
   * Maps the store mode and preserves it until the submit guard succeeds.
   */
  public static function storeMode(?string $value, ?FormStateInterface $state = NULL): string|ToConfig {
    if ($state !== NULL && !$state->getTemporaryValue('decionis_save_modes')) {
      return ToConfig::NoOp;
    }
    return $value === 'enforce' ? 'enforce' : 'shadow';
  }

  /**
   * Maps per-action modes, including absent selections on older sites.
   */
  public static function actionMode(?string $value, ?FormStateInterface $state = NULL): string|ToConfig {
    if ($state !== NULL && !$state->getTemporaryValue('decionis_save_modes')) {
      return ToConfig::NoOp;
    }
    return in_array($value, ['shadow', 'enforce'], TRUE) ? $value : 'inherit';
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
