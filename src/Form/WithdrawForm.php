<?php

declare(strict_types=1);

namespace Drupal\decionis\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\decionis\Approval\Approvals;
use Drupal\decionis\Entity\Hold;
use Drupal\decionis\Gate\Settings;
use Drupal\decionis\Report\Activity;
use Drupal\decionis\Report\Target;
use Drupal\decionis\Report\Wording;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Withdraws one held action, after saying exactly which one.
 *
 * Withdrawing cannot be undone and discards an approval already given, so it
 * is never one click from the approvals table.
 */
final class WithdrawForm extends ConfirmFormBase {

  /**
   * The held action, when it can still be withdrawn here.
   */
  protected ?Hold $hold = NULL;

  public function __construct(protected Approvals $approvals, protected Settings $settings) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get(Approvals::class), $container->get(Settings::class));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'decionis_withdraw_hold';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $hold = NULL): array {
    $loaded = \Drupal::entityTypeManager()->getStorage('decionis_hold')->load((int) $hold);
    $identity = $this->settings->connectionIdentity();
    if ($loaded instanceof Hold && in_array($loaded->value('state'), ['pending', 'approved'], TRUE) && $identity !== NULL && $loaded->value('connection_id') !== '' && hash_equals($identity, $loaded->value('connection_id'))) {
      $this->hold = $loaded;
    }
    $form = parent::buildForm($form, $form_state);
    $form['#attached']['library'][] = 'decionis/admin';
    if ($this->hold === NULL) {
      $form['description'] = ['#markup' => '<p>' . $this->t('There is nothing to withdraw: this action already ran, expired, was refused or withdrawn, or belongs to a previous site connection.') . '</p>'];
      $form['actions']['submit']['#access'] = FALSE;
      $form['actions']['cancel']['#title'] = $this->t('Back to Pending approvals');
      return $form;
    }
    $form['item'] = [
      '#theme' => 'item_list',
      '#weight' => -5,
      '#items' => [
        $this->t('Action: @action', ['@action' => Activity::label($this->hold->value('action'))]),
        $this->t('Order or item: @target', ['@target' => Target::label($this->hold->value('target_type'), $this->hold->value('target_id'))]),
        $this->t('At stake: @amount', ['@amount' => Activity::stake((float) $this->hold->value('at_stake'), $this->hold->value('currency'), $this->hold->value('action'))]),
        $this->t('State: @state', ['@state' => Wording::hold($this->hold->value('state'))]),
      ],
    ];
    $form['actions']['submit']['#attributes']['class'][] = 'decionis-danger';
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): mixed {
    return $this->hold === NULL ? $this->t('Nothing to withdraw') : $this->t('Withdraw this @thing?', ['@thing' => Wording::thing($this->hold->value('action'))]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): mixed {
    return $this->hold?->value('state') === 'approved'
      ? $this->t('It will not run, and the approval already given is discarded. This cannot be undone: if it is needed later, make the change again, which asks for a new approval.')
      : $this->t('It will not run, and the approver no longer needs to decide. This cannot be undone: if it is needed later, make the change again, which asks for a new approval.');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('decionis.approvals');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): mixed {
    return $this->t('Withdraw');
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $form_state->setRedirectUrl($this->getCancelUrl());
    if ($this->hold === NULL) {
      return;
    }
    $item = Wording::item($this->hold);
    $this->approvals->withdraw($this->hold)
      ? $this->messenger()->addStatus($this->t('Withdrawn: @item. It will not run.', ['@item' => $item]))
      : $this->messenger()->addWarning($this->t('Not withdrawn: @item had already run, expired or been refused.', ['@item' => $item]));
  }

}
