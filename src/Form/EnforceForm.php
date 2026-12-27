<?php

declare(strict_types=1);

namespace Drupal\decionis\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\decionis\Connect\Connector;
use Drupal\decionis\Gate\Holds;
use Drupal\decionis\Gate\Settings;
use Drupal\decionis\Report\Activity;
use Drupal\decionis\Report\Enforcement;
use Drupal\decionis\Report\Plan;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Enables one action through a permission-checked, CSRF-protected POST.
 */
final class EnforceForm extends ConfirmFormBase {

  /**
   * Action key whose enforcement setting is being confirmed.
   */
  protected string $action = '';

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'decionis_enforce_action';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): mixed {
    return $this->t('Start enforcing @action?', ['@action' => mb_strtolower(Activity::LABELS[$this->action] ?? $this->action)]);
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('decionis.decisions');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): mixed {
    return $this->t('Start enforcing');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): mixed {
    return $this->t('From now on, your workspace policy decides each of these actions before it runs.');
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $action = ''): array {
    $form['#attached']['library'][] = 'decionis/admin';
    if (!isset(Activity::LABELS[$action])) {
      throw new NotFoundHttpException();
    }
    $this->action = $action;
    /** @var \Drupal\decionis\Gate\Settings $current */
    $current = \Drupal::service(Settings::class);
    if ($current->mode($action) === 'enforce') {
      // Nothing to confirm: say so, and offer the way back instead.
      return [
        '#attached' => ['library' => ['decionis/admin']],
        '#cache' => ['max-age' => 0],
        'already' => ['#markup' => '<p>' . $this->t('@action is already enforced.', ['@action' => Activity::LABELS[$action]]) . '</p>'],
        'links' => [
          '#theme' => 'item_list',
          '#attributes' => ['class' => ['decionis-links']],
          '#items' => [
            ['#type' => 'link', '#title' => $this->t('Return @action to Shadow', ['@action' => mb_strtolower(Activity::LABELS[$action])]), '#url' => Url::fromRoute('decionis.shadow', ['action' => $action])],
            ['#type' => 'link', '#title' => $this->t('Back to Decisions'), '#url' => Url::fromRoute('decionis.decisions')],
          ],
        ],
      ];
    }
    $form = parent::buildForm($form, $form_state);
    $activity = \Drupal::service(Activity::class)->window(time() - 90 * 86400);
    $form['impact'] = ['#type' => 'item', '#title' => $this->t('Last 90 days'), '#plain_text' => Enforcement::impact($activity['by_action'][$action] ?? [], $action), '#description' => $this->t('From completed decisions under the current policy: an estimate, not a guarantee.')];
    // The rule being enforced, as far as this site published it.
    $rule = \Drupal::moduleHandler()->moduleExists('decionis_commerce') ? \Drupal::service('Drupal\decionis_commerce\Policy')->rule($action) : NULL;
    $settingsUrl = Url::fromRoute(\Drupal::moduleHandler()->moduleExists('decionis_commerce') ? 'decionis_commerce.limits' : 'decionis.settings')->toString();
    $form['rule'] = match (TRUE) {
      $rule === NULL => ['#type' => 'item', '#title' => $this->t('Limits in force'), '#markup' => $this->t('None published from this site: the workspace policy in Decionis Commerce decides. <a href=":settings">Review and publish your limits</a>.', [':settings' => $settingsUrl])],
      $rule === [] => ['#type' => 'item', '#title' => $this->t('Limits in force'), '#markup' => $this->t('No limit from this site applies to this action: the workspace policy’s own rules decide.')],
      default => ['#type' => 'item', '#title' => $this->t('Limits in force'), 'list' => ['#theme' => 'item_list', '#items' => $rule], 'link' => ['#markup' => '<p>' . $this->t('<a href=":settings">Change limits</a>.', [':settings' => $settingsUrl]) . '</p>']],
    };
    // A heading of its own level under the page title, not the list's h3.
    $form['changes_heading'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('What changes')];
    $form['changes'] = ['#theme' => 'item_list', '#items' => $this->changes($action)];
    if ($action === 'refund_request' && $activity['has_replay']) {
      $form['refund_basis'] = ['#type' => 'item', '#title' => $this->t('Historical refund basis'), '#plain_text' => Activity::REPLAY_CAVEAT];
    }
    $form['plan'] = ['#markup' => '<p>' . \Drupal::service(Plan::class)->notice() . '</p>'];
    if ($action === 'refund_request' && Enforcement::fincraOnly()) {
      $form['fincra'] = ['#markup' => '<p>' . $this->t('Fincra only offers refunds for underpayments and overpayments. Other refund requests require a separate customer payout outside Drupal. These payouts are not automatically reflected as Drupal refunds and cannot be stopped here. Start with orders, prices or promotions.') . '</p>'];
    }
    /** @var \Drupal\decionis\Gate\Settings $settings */
    $settings = \Drupal::service(Settings::class);
    if (!$form_state->has('decionis_connection')) {
      $form_state->set('decionis_connection', $settings->connectionIdentity());
    }
    // Bind this confirmation to its action and connection without persisting
    // form state during a GET. The normal form token still protects the POST.
    $form['connection'] = ['#type' => 'hidden', '#default_value' => \Drupal::csrfToken()->get($this->scope($form_state))];
    if ($settings->trialAvailable()) {
      $form['trial'] = ['#markup' => '<p>' . $this->t('Confirming starts your workspace’s free 14-day enforcement trial and enforces this action. Other actions stay in Shadow until you choose them.') . '</p>'];
    }
    $form['actions']['submit']['#disabled'] = !$this->allowed($form_state);
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (!$this->allowed($form_state, TRUE)) {
      $form_state->setErrorByName('confirm', $this->t('Enforcement is not available for this action. The Decisions page shows the connection and plan; fix what it reports, then try again.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Recheck at the write boundary as trial expiry may follow validation.
    if (!$this->allowed($form_state, TRUE)) {
      $this->messenger()->addError($this->t('Enforcement is no longer available. No mode was changed.'));
      return;
    }
    /** @var \Drupal\decionis\Gate\Settings $settings */
    $settings = \Drupal::service(Settings::class);
    $identity = (string) $form_state->get('decionis_connection');
    try {
      if ($settings->trialAvailable() && !\Drupal::service(Connector::class)->startTrial($identity)) {
        throw new \UnexpectedValueException('DECIONIS_TRIAL_UNAVAILABLE');
      }
    }
    catch (\Throwable) {
      $this->messenger()->addError($this->t('Decionis Commerce could not activate enforcement. This action remains in Shadow. Check your connection and plan, then try again.'));
      return;
    }
    // A response can arrive after a reconnect, expiry, or coverage change.
    if (!$this->allowed($form_state, TRUE) || !$settings->enforcementAllowed()) {
      $this->messenger()->addError($this->t('Enforcement is no longer available. No mode was changed.'));
      return;
    }
    $this->configFactory()->getEditable('decionis.settings')->set('actions.' . $this->action, 'enforce')->save();
    if (!$settings->selectEnforcement($this->action, TRUE, $identity)) {
      $this->messenger()->addError($this->t('Enforcement is no longer available. This action remains in Shadow.'));
      return;
    }
    $this->messenger()->addStatus($this->t('@action now uses Enforce.', ['@action' => Activity::LABELS[$this->action]]));
    $form_state->setRedirect('decionis.decisions');
  }

  /**
   * What enforcing this action means, in the order an operator asks.
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Plain statements: outcome, approval path, outage, staff view, undo.
   */
  private function changes(string $action): array {
    /** @var \Drupal\decionis\Gate\Settings $settings */
    $settings = \Drupal::service(Settings::class);
    $holds = \Drupal::hasService(Holds::class) ? \Drupal::service(Holds::class) : NULL;
    $items = [$this->t('When the policy says halt, the action does not run.')];
    $items[] = match (TRUE) {
      $action === 'order_acceptance' => $this->t('Checkout never waits for an approver: an order that needs approval proceeds and is logged.'),
      $holds instanceof Holds && $holds->supports($action) => $this->t('When it needs approval, the action waits on the Pending approvals page until an approver decides in Decionis Commerce.'),
      default => $this->t('This action has no approval path in Drupal, so an outcome that needs approval halts it instead.'),
    };
    $items[] = match (TRUE) {
      $action === 'order_acceptance' => $this->t('If Decionis Commerce cannot answer in time, checkout proceeds and the order is logged as unchecked, unless an owner has set safe mode to Halt.'),
      $action === 'agent_tool' => $this->t('If Decionis Commerce cannot answer, the agent tool call is halted.'),
      $settings->failure($action) === 'open' => $this->t('If Decionis Commerce cannot answer, the action runs and is logged as unchecked. <a href=":settings">Change this under Shadow and Enforce on the settings page</a>.', [':settings' => Url::fromRoute('decionis.settings', [], ['fragment' => 'edit-modes'])->toString()]),
      default => $this->t('If Decionis Commerce cannot answer, the action is halted. <a href=":settings">Change this under Shadow and Enforce on the settings page</a>.', [':settings' => Url::fromRoute('decionis.settings', [], ['fragment' => 'edit-modes'])->toString()]),
    };
    $items[] = $this->t('Staff who are stopped see “Halted by your Decionis Commerce policy” with the reason, or “This action is paused for approval and has not run.”');
    $items[] = $this->t('To undo, choose Return to Shadow on the <a href=":decisions">Decisions</a> or <a href=":settings">Settings</a> page. Other actions keep their current mode.', [':decisions' => Url::fromRoute('decionis.decisions')->toString(), ':settings' => Url::fromRoute('decionis.settings')->toString()]);
    return $items;
  }

  /**
   * The server entitlement, site binding, and actual refund coverage apply.
   *
   * @phpstan-impure
   */
  private function allowed(FormStateInterface $formState, bool $submitted = FALSE): bool {
    /** @var \Drupal\decionis\Gate\Settings $settings */
    $settings = \Drupal::service(Settings::class);
    $token = $formState->getValue('connection');
    return (!$submitted || (is_string($token) && \Drupal::csrfToken()->validate($token, $this->scope($formState)))) && isset(Activity::LABELS[$this->action]) && $this->currentUser()->hasPermission('administer decionis') && $settings->connected() && $formState->get('decionis_connection') === $settings->connectionIdentity() && ($settings->enforcementAllowed() || $settings->trialAvailable()) && !($this->action === 'refund_request' && Enforcement::fincraOnly());
  }

  /**
   * The exact action and local connection confirmed by the administrator.
   */
  private function scope(FormStateInterface $formState): string {
    return $this->getFormId() . ':' . $this->action . ':' . (string) $formState->get('decionis_connection');
  }

}
