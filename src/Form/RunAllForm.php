<?php

declare(strict_types=1);

namespace Drupal\decionis\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\decionis\Approval\Approvals;
use Drupal\decionis\Entity\Hold;
use Drupal\decionis\Gate\Gate;
use Drupal\decionis\Gate\Settings;
use Drupal\decionis\Report\Activity;
use Drupal\decionis\Report\Reasons;
use Drupal\decionis\Report\Wording;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Runs every approved action once, after listing them and their total.
 */
final class RunAllForm extends ConfirmFormBase {

  /**
   * Approved holds on this connection, newest first.
   *
   * @var list<\Drupal\decionis\Entity\Hold>
   */
  protected array $holds = [];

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
    return 'decionis_run_all_approved';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $this->holds = $this->approved();
    $form = parent::buildForm($form, $form_state);
    $form['#attached']['library'][] = 'decionis/admin';
    $form['#cache']['max-age'] = 0;
    if ($this->holds === []) {
      $form['description'] = ['#markup' => '<p>' . $this->t('No approved action is waiting to run.') . '</p>'];
      $form['actions']['submit']['#access'] = FALSE;
      $form['actions']['cancel']['#title'] = $this->t('Back to Pending approvals');
      return $form;
    }
    $totals = [];
    $items = [];
    foreach ($this->holds as $hold) {
      $items[] = ucfirst(Wording::item($hold));
      if ($hold->value('action') !== 'inventory_mutation' || (float) $hold->value('at_stake') != 0.0) {
        $totals[$hold->value('currency')] = ($totals[$hold->value('currency')] ?? 0.0) + (float) $hold->value('at_stake');
      }
    }
    $form['items'] = ['#theme' => 'item_list', '#items' => $items, '#weight' => -5];
    if ($totals !== []) {
      $money = [];
      foreach ($totals as $currency => $value) {
        $money[] = Activity::money($value, (string) $currency);
      }
      $form['total'] = ['#markup' => '<p>' . $this->t('Total at stake: @total.', ['@total' => implode(', ', $money)]) . '</p>', '#weight' => -4];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): mixed {
    return $this->formatPlural(count($this->holds), 'Run 1 approved action?', 'Run @count approved actions?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): mixed {
    return $this->t('Each runs once, now. An action that changed since it was approved, or whose approval has expired, is not run and is reported.');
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
    return $this->formatPlural(count($this->holds), 'Run 1 action', 'Run @count actions');
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $form_state->setRedirectUrl($this->getCancelUrl());
    $ran = 0;
    foreach ($this->approved() as $hold) {
      $result = $this->approvals->execute($hold, $this->gate);
      if ($result === 'executed') {
        $ran++;
      }
      else {
        $this->messenger()->addError($this->t('Not run: @item. @reason', ['@item' => Wording::item($hold), '@reason' => Reasons::text($result)]));
      }
    }
    $this->messenger()->addStatus($this->formatPlural($ran, 'One approved action ran once.', '@count approved actions ran once.'));
  }

  /**
   * Approved holds captured on this site's current connection.
   *
   * @return list<\Drupal\decionis\Entity\Hold>
   *   Newest first, at most 100.
   */
  private function approved(): array {
    $identity = $this->settings->connectionIdentity();
    if ($identity === NULL) {
      return [];
    }
    $storage = \Drupal::entityTypeManager()->getStorage('decionis_hold');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('state', 'approved')->sort('id', 'DESC')->range(0, 100)->execute();
    $holds = [];
    foreach ($storage->loadMultiple($ids) as $hold) {
      if ($hold instanceof Hold && $hold->value('connection_id') !== '' && hash_equals($identity, $hold->value('connection_id'))) {
        $holds[] = $hold;
      }
    }
    return $holds;
  }

}
