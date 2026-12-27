<?php

declare(strict_types=1);

namespace Drupal\decionis\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\decionis\Approval\Approvals;
use Drupal\decionis\Entity\Decision;
use Drupal\decionis\Entity\Hold;
use Drupal\decionis\Gate\Gate;
use Drupal\decionis\Gate\Settings;
use Drupal\decionis\Report\Activity;
use Drupal\decionis\Report\Reasons;
use Drupal\decionis\Report\Target;
use Drupal\decionis\Report\Wording;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Pending approvals: approve each held action in Decionis Commerce, then run it once.
 */
final class ApprovalsForm extends FormBase {

  public function __construct(protected Approvals $approvals, protected Gate $gate, protected Settings $settings) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get(Approvals::class), $container->get(Gate::class), $container->get(Settings::class));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'decionis_approvals_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attached']['library'][] = 'decionis/admin';
    // Approvals decided in Decionis Commerce show here without a manual check.
    // Cron asks too; a page view asks at most every 30 seconds.
    if (!$form_state->isRebuilding() && \Drupal::request()->isMethod('GET') && (int) \Drupal::state()->get('decionis.holds_checked', 0) <= time() - 30) {
      \Drupal::state()->set('decionis.holds_checked', time());
      $this->approvals->refreshWaiting(10);
    }
    $storage = \Drupal::entityTypeManager()->getStorage('decionis_hold');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('state', ['pending', 'approved'], 'IN')->sort('id', 'DESC')->range(0, 100)->execute();
    $form['intro'] = ['#markup' => '<p>' . $this->t('Actions your policy paused for approval. An approver decides in Decionis Commerce; this page asks for their decision when it opens, and the site asks again in the background every few minutes. Once an action is approved, run it once from here before its deadline.') . '</p>'];
    $labels = [
      'held' => $this->t('Held'),
      'action' => $this->t('Action'),
      'target' => $this->t('Order or item'),
      'reason' => $this->t('Why it paused'),
      'at_stake' => $this->t('At stake'),
      'state' => $this->t('State'),
      'decision' => $this->t('Decide in'),
      'next' => $this->t('Next step'),
    ];
    $form['holds'] = [
      '#type' => 'table',
      '#header' => array_values($labels),
      '#empty' => $this->t('Nothing is waiting for approval.'),
      // Stacked on a phone, so an approver sees what they are approving.
      '#attributes' => ['class' => ['decionis-stack', 'decionis-holds']],
    ];
    $hidden = 0;
    $waiting = 0;
    $approved = 0;
    $identity = $this->settings->connectionIdentity();
    $decisions = \Drupal::entityTypeManager()->getStorage('decionis_decision');
    foreach ($storage->loadMultiple($ids) as $hold) {
      assert($hold instanceof Hold);
      if (!$this->belongs($hold, $identity)) {
        $hidden++;
        continue;
      }
      $id = (int) $hold->id();
      $url = $hold->value('approval_url');
      $label = Activity::label($hold->value('action'));
      $target = Target::label($hold->value('target_type'), $hold->value('target_id'));
      $state = $hold->value('state');
      $waiting += $state === 'pending' ? 1 : 0;
      $approved += $state === 'approved' ? 1 : 0;
      $logId = (int) $hold->get('log_id')->value;
      // The policy's reason comes from the decision; the hold's own reason
      // field records what went wrong since (an upper-case service code).
      $entry = $logId > 0 ? $decisions->load($logId) : NULL;
      $problem = preg_match('/^[A-Z][A-Z0-9_]*$/', $hold->value('reason')) === 1 ? $hold->value('reason') : '';
      $policy = $entry instanceof Decision ? $entry->reasons() : ($problem === '' && $hold->value('reason') !== '' ? [$hold->value('reason')] : []);
      $unrequested = $state === 'pending' && $problem === 'APPROVAL_UNAVAILABLE';
      $row = [
        '#attributes' => ['id' => 'hold-' . $id],
        'held' => [
          'when' => ['#type' => 'html_tag', '#tag' => 'span', '#attributes' => ['class' => ['decionis-when']], '#value' => Wording::when((int) $hold->get('created')->value)],
          // Held before who-asked was recorded: say nothing rather than "not recorded".
          'by' => self::uid($hold, 'requested_by') === NULL ? [] : ['#type' => 'html_tag', '#tag' => 'span', '#attributes' => ['class' => ['decionis-muted']], '#value' => htmlspecialchars((string) $this->t('Asked by @name', ['@name' => Wording::user(self::uid($hold, 'requested_by'))]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), '#prefix' => '<br>'],
          'record' => $logId > 0 ? ['#type' => 'link', '#title' => $this->t('Decision record'), '#url' => Url::fromRoute('decionis.decisions', [], ['query' => ['decision' => $logId]]), '#prefix' => '<br>'] : [],
        ],
        'action' => ['#plain_text' => $label],
        'target' => Target::link($hold->value('target_type'), $hold->value('target_id')),
        'reason' => ['#plain_text' => Reasons::join($policy)],
        'at_stake' => ['#plain_text' => Activity::stake((float) $hold->value('at_stake'), $hold->value('currency'), $hold->value('action')), '#wrapper_attributes' => ['class' => ['decionis-money']]],
        'state' => [
          'text' => ['#plain_text' => $unrequested ? $this->t('Approval not requested yet') : Wording::hold($state)],
          'deadline' => $this->deadline($hold),
          'problem' => $problem === '' ? [] : ['#type' => 'html_tag', '#tag' => 'p', '#attributes' => ['class' => ['decionis-muted']], '#value' => htmlspecialchars(Reasons::text($problem), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')],
        ],
        'decision' => $url !== '' && str_starts_with($url, 'https://')
          ? ['#type' => 'link', '#title' => $this->t('Decionis Commerce<span class="visually-hidden">: approve or refuse @action, @target (opens in a new tab)</span>', ['@action' => $label, '@target' => $target]), '#url' => Url::fromUri($url), '#attributes' => ['target' => '_blank', 'rel' => 'noopener']]
          : ['#plain_text' => $unrequested ? $this->t('Waiting for the request to reach Decionis Commerce') : $this->t('No approval link yet')],
        'next' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['decionis-actions']],
          'main' => match (TRUE) {
            $state === 'approved' => ['#type' => 'submit', '#value' => $this->t('Run once'), '#name' => 'run_' . $id, '#hold' => $id, '#button_type' => 'primary', '#attributes' => ['aria-label' => $this->t('Run once: @item', ['@item' => Wording::item($hold)])]],
            $unrequested => ['#type' => 'submit', '#value' => $this->t('Request approval again'), '#name' => 'check_' . $id, '#hold' => $id],
            default => ['#type' => 'submit', '#value' => $this->t('Check approval'), '#name' => 'check_' . $id, '#hold' => $id],
          },
          // Irreversible, so it is a separate step with its own confirmation,
          // and a link set apart from the main button.
          'withdraw' => ['#type' => 'link', '#title' => $this->t('Withdraw…<span class="visually-hidden"> @item</span>', ['@item' => Wording::item($hold)]), '#url' => Url::fromRoute('decionis.withdraw', ['hold' => $id]), '#attributes' => ['class' => ['decionis-danger-link']]],
        ],
      ];
      foreach ($labels as $key => $text) {
        $row[$key]['#wrapper_attributes']['data-label'] = $text;
      }
      $form['holds'][$id] = $row;
    }
    if ($approved > 0) {
      $form['ready'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['decionis-waiting']],
        '#weight' => -2,
        'text' => ['#plain_text' => $this->formatPlural($approved, 'One action is approved and ready to run once.', '@count actions are approved and ready to run once.') . ' '],
        'run_all' => $approved > 1 ? ['#type' => 'link', '#title' => $this->t('Review and run all approved'), '#url' => Url::fromRoute('decionis.run_all'), '#attributes' => ['class' => ['button', 'button--primary']]] : [],
      ];
    }
    if ($waiting > 1) {
      $form['check_all'] = ['#type' => 'submit', '#value' => $this->t('Check all approvals'), '#name' => 'check_all', '#weight' => -1];
    }
    if ($identity === NULL && $hidden === 0) {
      $form['connection'] = ['#markup' => '<p>' . $this->t('This site is not connected. Approvals appear here once it is connected and an action you enforce needs one. <a href=":connect">Connect to Decionis Commerce</a>.', [':connect' => Url::fromRoute('decionis.connect')->toString()]) . '</p>'];
    }
    elseif ($identity === NULL || $hidden > 0) {
      $form['connection'] = ['#markup' => '<p>' . $this->t('Approvals from a copied, disconnected or previous connection are hidden. Reconnect this site before requesting new approvals; existing approvals stay with their original connection.') . '</p>'];
    }
    $form['resolved'] = $this->resolved($identity);
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * By when the approver must decide, or the action must run.
   */
  private function deadline(Hold $hold): array {
    $state = $hold->value('state');
    $at = strtotime((string) ($state === 'approved' ? $hold->value('grant_expires') : ($hold->binding()['expires_at'] ?? '')));
    if ($at === FALSE || !in_array($state, ['pending', 'approved'], TRUE)) {
      return [];
    }
    $text = match (TRUE) {
      $at <= time() => $this->t('The deadline has passed; it will not run.'),
      $state === 'approved' => $this->t('Run by @when', ['@when' => Wording::when($at)]),
      default => $this->t('Approve by @when', ['@when' => Wording::when($at)]),
    };
    return ['#type' => 'html_tag', '#tag' => 'p', '#attributes' => ['class' => ['decionis-muted']], '#value' => htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')];
  }

  /**
   * Held actions settled in the last 14 days: what happened, and what next.
   */
  private function resolved(?string $identity): array {
    $storage = \Drupal::entityTypeManager()->getStorage('decionis_hold');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('state', ['executed', 'expired', 'refused'], 'IN')->condition('changed', time() - 14 * 86400, '>=')->sort('changed', 'DESC')->range(0, 50)->execute();
    $labels = [
      'when' => $this->t('Settled'),
      'action' => $this->t('Action'),
      'target' => $this->t('Order or item'),
      'at_stake' => $this->t('At stake'),
      'outcome' => $this->t('Outcome'),
      'next' => $this->t('What next'),
    ];
    $rows = [];
    foreach ($storage->loadMultiple($ids) as $hold) {
      assert($hold instanceof Hold);
      if (!$this->belongs($hold, $identity)) {
        continue;
      }
      $rows[] = [
        'data' => [
          ['data' => Wording::when((int) $hold->get('changed')->value), 'class' => ['decionis-when'], 'data-label' => $labels['when']],
          ['data' => Activity::label($hold->value('action')), 'data-label' => $labels['action']],
          ['data' => Target::link($hold->value('target_type'), $hold->value('target_id')), 'data-label' => $labels['target']],
          ['data' => Activity::stake((float) $hold->value('at_stake'), $hold->value('currency'), $hold->value('action')), 'class' => ['decionis-money'], 'data-label' => $labels['at_stake']],
          ['data' => Wording::resolved($hold), 'data-label' => $labels['outcome']],
          ['data' => Wording::next($hold), 'data-label' => $labels['next']],
        ],
        'id' => 'hold-' . $hold->id(),
      ];
    }
    if ($rows === []) {
      return [];
    }
    return [
      '#weight' => 50,
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Recently settled')],
      'table' => [
        '#type' => 'table',
        '#caption' => $this->t('Held actions that ran, expired, were refused or were withdrawn in the last 14 days, newest first.'),
        '#header' => array_values($labels),
        '#rows' => $rows,
        '#attributes' => ['class' => ['decionis-stack']],
      ],
    ];
  }

  /**
   * TRUE when a hold was captured on this site's current connection.
   */
  private function belongs(Hold $hold, ?string $identity): bool {
    $captured = $hold->value('connection_id');
    return $identity !== NULL && $captured !== '' && hash_equals($identity, $captured);
  }

  /**
   * A stored local user id, or NULL on a hold recorded before it was kept.
   */
  private static function uid(Hold $hold, string $field): ?int {
    $value = $hold->get($field)->value;
    return $value === NULL || $value === '' ? NULL : (int) $value;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $trigger = $form_state->getTriggeringElement();
    $identity = $this->settings->connectionIdentity();
    if (($trigger['#name'] ?? '') === 'check_all') {
      $storage = \Drupal::entityTypeManager()->getStorage('decionis_hold');
      $ready = 0;
      foreach ($storage->loadByProperties(['state' => 'pending']) as $hold) {
        if ($hold instanceof Hold && $this->belongs($hold, $identity)) {
          $ready += $this->approvals->refresh($hold)->value('state') === 'approved' ? 1 : 0;
        }
      }
      $this->messenger()->addStatus($this->formatPlural($ready, 'One action is approved and ready to run once.', '@count actions are approved and ready to run once.'));
      return;
    }
    $hold = \Drupal::entityTypeManager()->getStorage('decionis_hold')->load((int) ($trigger['#hold'] ?? 0));
    if (!$hold instanceof Hold) {
      return;
    }
    if (!$this->belongs($hold, $identity)) {
      $this->messenger()->addError($this->t('This approval belongs to a previous site connection. Request a new approval after reconnecting.'));
      return;
    }
    $item = Wording::item($hold);
    if (str_starts_with((string) ($trigger['#name'] ?? ''), 'run_')) {
      $result = $this->approvals->execute($hold, $this->gate);
      $result === 'executed'
        ? $this->messenger()->addStatus($this->t('Ran once: @item.', ['@item' => $item]))
        : $this->messenger()->addError($this->t('Not run: @item. @reason', ['@item' => $item, '@reason' => Reasons::text($result)]));
      return;
    }
    $fresh = $this->approvals->refresh($hold);
    // These messages start with the item, so it starts with a capital.
    $item = ucfirst($item);
    match (TRUE) {
      $fresh->value('reason') === 'APPROVAL_UNAVAILABLE' => $this->messenger()->addWarning($this->t('@item: Decionis Commerce still could not be reached, so approval was not requested. It will be asked again.', ['@item' => $item])),
      in_array($fresh->value('state'), ['expired', 'refused', 'executed'], TRUE) => $this->messenger()->addWarning($this->t('@item: @outcome. @next It is listed under Recently settled.', ['@item' => $item, '@outcome' => Wording::resolved($fresh), '@next' => Wording::next($fresh)])),
      default => $this->messenger()->addStatus($this->t('@item: @state.', ['@item' => $item, '@state' => Wording::hold($fresh->value('state'))])),
    };
  }

}
