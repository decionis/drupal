<?php

declare(strict_types=1);

namespace Drupal\decionis\Form;

use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\decionis\Report\Activity;

/**
 * Narrows the decision log, kept in the page URL so a view can be shared.
 */
final class LogFilterForm extends FormBase {

  /**
   * Outcome filters: query value => verdicts or effects, either matching.
   *
   * Halted covers the policy's halts and the local ones (no policy answer,
   * safe mode, no approval path), as the outcome labels do.
   */
  public const SHOW = [
    'flagged' => ['verdict' => ['BLOCK', 'ESCALATE', 'HOLD'], 'effect' => ['blocked', 'failed_closed']],
    'halted' => ['verdict' => ['BLOCK'], 'effect' => ['blocked', 'failed_closed']],
    'paused' => ['verdict' => ['ESCALATE', 'HOLD']],
    'unchecked' => ['effect' => ['ungoverned', 'failed_closed']],
    'pending' => ['effect' => ['pending', 'evaluating']],
  ];

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'decionis_log_filter_form';
  }

  /**
   * Returns the valid filters in the current request.
   *
   * @return array{action?: string, show?: string, from?: string, to?: string, target?: string, decision?: int, per?: int}
   *   Only well-formed values; anything else is ignored.
   */
  public static function current(): array {
    $query = \Drupal::request()->query;
    $filters = [];
    $action = $query->get('action');
    if (is_string($action) && isset(Activity::LABELS[$action])) {
      $filters['action'] = $action;
    }
    $show = $query->get('show');
    if (is_string($show) && isset(self::SHOW[$show])) {
      $filters['show'] = $show;
    }
    foreach (['from', 'to'] as $key) {
      $date = $query->get($key);
      if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
        $filters[$key] = $date;
      }
    }
    // A range typed backwards still means the days between the two dates.
    if (isset($filters['from'], $filters['to']) && $filters['from'] > $filters['to']) {
      [$filters['from'], $filters['to']] = [$filters['to'], $filters['from']];
    }
    $target = $query->get('target');
    if (is_string($target) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', trim($target)) === 1) {
      $filters['target'] = trim($target);
    }
    $per = $query->get('per');
    if ($per === '100') {
      $filters['per'] = 100;
    }
    $decision = $query->get('decision');
    if (is_string($decision) && ctype_digit($decision) && (int) $decision > 0) {
      $filters['decision'] = (int) $decision;
    }
    return $filters;
  }

  /**
   * The order the log is in, read from the table's own sort parameters.
   */
  public static function sorting(): string {
    $query = \Drupal::request()->query;
    $order = (string) $query->get('order', '');
    $direction = strtolower((string) $query->get('sort', ''));
    if ($order === (string) new TranslatableMarkup('At stake')) {
      return $direction === 'asc' ? 'smallest' : 'largest';
    }
    return $order === (string) new TranslatableMarkup('When') && $direction === 'asc' ? 'oldest' : 'newest';
  }

  /**
   * Applies the filters to a decision query.
   */
  public static function apply(QueryInterface $query, array $filters): void {
    if (isset($filters['decision'])) {
      $query->condition('id', $filters['decision']);
      return;
    }
    if (isset($filters['action'])) {
      $query->condition('action', $filters['action']);
    }
    $show = self::SHOW[$filters['show'] ?? ''] ?? [];
    if ($show !== []) {
      $either = $query->orConditionGroup();
      foreach ($show as $field => $values) {
        $either->condition($field, $values, 'IN');
      }
      $query->condition($either);
    }
    if (isset($filters['from'])) {
      $query->condition('created', (new DrupalDateTime($filters['from'] . ' 00:00:00'))->getTimestamp(), '>=');
    }
    if (isset($filters['to'])) {
      $query->condition('created', (new DrupalDateTime($filters['to'] . ' 00:00:00'))->modify('+1 day')->getTimestamp(), '<');
    }
    if (isset($filters['target'])) {
      $query->condition('target_id', self::targets($filters['target']), 'IN');
    }
  }

  /**
   * The ids a typed reference can mean: itself, an order and its payments.
   *
   * @return list<string>
   *   Candidate target ids, so an order number also finds its refunds.
   */
  private static function targets(string $typed): array {
    $ids = [$typed];
    $manager = \Drupal::entityTypeManager();
    if ($manager->hasDefinition('commerce_order')) {
      $orders = $manager->getStorage('commerce_order')->getQuery()->accessCheck(FALSE)->condition('order_number', $typed)->range(0, 5)->execute();
      $orders = array_values(array_unique([...array_map('strval', $orders), ...(ctype_digit($typed) ? [$typed] : [])]));
      $ids = [...$ids, ...$orders];
      if ($orders !== [] && $manager->hasDefinition('commerce_payment')) {
        $payments = $manager->getStorage('commerce_payment')->getQuery()->accessCheck(FALSE)->condition('order_id', $orders, 'IN')->range(0, 50)->execute();
        $ids = [...$ids, ...array_map('strval', $payments)];
      }
    }
    return array_values(array_unique($ids));
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $current = self::current();
    $form['#attributes']['class'][] = 'decionis-filter';
    $form['action'] = [
      '#type' => 'select',
      '#title' => $this->t('Action'),
      '#options' => ['' => $this->t('All actions')] + Activity::LABELS,
      '#default_value' => $current['action'] ?? '',
    ];
    $form['show'] = [
      '#type' => 'select',
      '#title' => $this->t('Outcome'),
      '#options' => [
        '' => $this->t('All outcomes'),
        'flagged' => $this->t('Halted or paused, or would have been'),
        'halted' => $this->t('Halted, or would have been'),
        'paused' => $this->t('Paused for approval, or would have been'),
        'unchecked' => $this->t('Without a policy check'),
        'pending' => $this->t('Waiting for a policy check'),
      ],
      '#default_value' => $current['show'] ?? '',
    ];
    $form['from'] = ['#type' => 'date', '#title' => $this->t('From'), '#default_value' => $current['from'] ?? ''];
    $form['to'] = ['#type' => 'date', '#title' => $this->t('To'), '#default_value' => $current['to'] ?? ''];
    $form['target'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Order or item'),
      '#size' => 12,
      '#maxlength' => 64,
      '#default_value' => $current['target'] ?? '',
      '#attributes' => ['placeholder' => $this->t('Number or id')],
    ];
    // Sorting, said in words; the headings sort the same way.
    $form['sort'] = [
      '#type' => 'select',
      '#title' => $this->t('Sort'),
      '#options' => [
        'newest' => $this->t('Newest first'),
        'oldest' => $this->t('Oldest first'),
        'largest' => $this->t('Most at stake first'),
      ],
      '#default_value' => self::sorting() === 'smallest' ? 'largest' : self::sorting(),
    ];
    $form['per'] = [
      '#type' => 'select',
      '#title' => $this->t('Per page'),
      '#options' => ['25' => '25', '100' => '100'],
      '#default_value' => (string) ($current['per'] ?? 25),
    ];
    $form['#attached']['library'][] = 'decionis/admin';
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['filter'] = ['#type' => 'submit', '#value' => $this->t('Apply'), '#button_type' => 'primary'];
    if (array_diff_key($current, ['per' => TRUE]) !== []) {
      $form['actions']['reset'] = ['#type' => 'submit', '#value' => $this->t('Show all'), '#name' => 'reset'];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $trigger = $form_state->getTriggeringElement();
    $query = ($trigger['#name'] ?? '') === 'reset' ? [] : array_filter([
      'action' => (string) $form_state->getValue('action'),
      'show' => (string) $form_state->getValue('show'),
      'from' => (string) $form_state->getValue('from'),
      'to' => (string) $form_state->getValue('to'),
      'target' => trim((string) $form_state->getValue('target')),
    ]);
    $sort = match ((string) $form_state->getValue('sort')) {
      'oldest' => ['order' => (string) $this->t('When'), 'sort' => 'asc'],
      'largest' => ['order' => (string) $this->t('At stake'), 'sort' => 'desc'],
      default => [],
    };
    $per = (string) $form_state->getValue('per') === '100' ? ['per' => '100'] : [];
    // Show all clears the filters, not how the log is laid out.
    $form_state->setRedirect('decionis.decisions', [], ['query' => $query + $sort + $per, 'fragment' => 'decionis-log']);
  }

}
