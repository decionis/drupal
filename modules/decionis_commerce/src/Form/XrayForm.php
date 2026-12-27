<?php

declare(strict_types=1);

namespace Drupal\decionis_commerce\Form;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\decionis\Report\Activity;
use Drupal\decionis\Report\Reasons;
use Drupal\decionis\Report\Target;
use Drupal\decionis_commerce\Report\Coverage;
use Drupal\decionis_commerce\Report\Limits;
use Drupal\decionis_commerce\Report\Xray;
use Drupal\decionis_commerce\Report\XrayBatch;

/**
 * The merchant's first result, on their own site before connecting.
 */
final class XrayForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'decionis_commerce_xray';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attached']['library'][] = 'decionis/admin';
    $form['intro'] = ['#markup' => '<p>' . $this->t('See what your policy would have caught in your own order history: sales under your margin floor, large or repeated refunds, and stacked promotions. It runs on this site with suggested limits; nothing leaves this site and no account is needed.') . '</p>'];
    $coverage = \Drupal::service(Coverage::class)->variations();
    $text = $this->t('Variations with cost: @costed of @total (@percent%).', ['@costed' => $coverage['costed'], '@total' => $coverage['total'], '@percent' => $coverage['percent']]);
    $form['variation_coverage'] = $coverage['costed'] < $coverage['total']
      ? ['#type' => 'container', '#attributes' => ['class' => ['messages', 'messages--warning']], 'heading' => ['#markup' => '<h2 class="visually-hidden">' . $this->t('Warning message') . '</h2>'], 'text' => ['#markup' => '<p>' . $text . ' ' . $this->t('Margin can only be checked where a cost is recorded. <a href=":import">Import variation costs</a> first for a complete estimate.', [':import' => Url::fromRoute('decionis.cost_import')->toString()]) . '</p>']]
      : ['#markup' => '<p>' . $text . '</p>'];
    $form['coverage'] = [
      '#type' => 'details',
      '#title' => $this->t('How this is estimated'),
      '#open' => FALSE,
      'text' => ['#markup' => '<p>' . $this->t('Uses recorded order prices and currently stored variation costs. Refund entries are cumulative refunded payments, not individual refund events; the window uses the available payment changed time (Commerce 3) or completion time (Commerce 2). Promotion checks use current configurations changed in the window. Outside refunds include only observations received locally; refunds your site never saw cannot be counted. These estimates are not signed evidence.') . '</p>'],
    ];
    $report = \Drupal::state()->get(Xray::STATE);
    if (is_array($report)) {
      $form['result'] = self::report($report);
    }
    $form['days'] = [
      '#type' => 'number',
      '#title' => $this->t('Days to review'),
      '#min' => 30,
      '#max' => 365,
      '#default_value' => $report['days'] ?? 90,
      '#required' => TRUE,
    ];
    $form['actions']['#type'] = 'actions';
    $form['actions']['run'] = ['#type' => 'submit', '#value' => $this->t('Run Store X-ray'), '#button_type' => 'primary'];
    $form['settings'] = ['#type' => 'link', '#title' => $this->t('Review limits and settings'), '#url' => Url::fromRoute('decionis.settings')];
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * Totals and safe entity references, shared by the printable report.
   */
  public static function report(array $report): array {
    $changed = isset($report['limits_fingerprint']) && $report['limits_fingerprint'] !== Limits::fingerprint(\Drupal::service(Limits::class)->effective([]));
    if (!empty($report['stale']) || $changed) {
      $build['stale'] = ['#markup' => '<p>' . t('Limits have changed since this estimate. Run Store X-ray again before using it to judge the new limits.') . '</p>'];
    }
    $build['label'] = ['#markup' => '<p>' . t('Last @days days: estimate on your site, using suggested limits; nothing left this site.', ['@days' => $report['days'] ?? 90]) . '</p>'];
    $rows = [];
    foreach ($report['currencies'] ?? [] as $currency => $line) {
      $coverage = $line['order_lines'] > 0 ? round(100 * $line['costed_lines'] / $line['order_lines'], 1) . '%' : 'No order lines';
      // No costed order line means no margin check: never report that as zero.
      $build['headline_' . $currency] = (int) $line['order_lines'] > 0 && (int) $line['costed_lines'] === 0
        ? ['#type' => 'container', '#attributes' => ['class' => ['messages', 'messages--warning']], 'heading' => ['#markup' => '<h2 class="visually-hidden">' . t('Warning message') . '</h2>'], 'text' => ['#markup' => '<p>' . t('@currency: margin could not be checked, because none of the @lines order lines has a recorded cost. <a href=":import">Import variation costs</a>, then run Store X-ray again.', ['@currency' => $currency, '@lines' => $line['order_lines'], ':import' => Url::fromRoute('decionis.cost_import')->toString()]) . '</p>']]
        : ['#markup' => '<p>' . \Drupal::translation()->formatPlural((int) $line['orders_below'], '1 order sold under your margin floor, @currency @value below it, and @outside refunds were observed outside Drupal.', '@count orders sold under your margin floor, @currency @value below it, and @outside refunds were observed outside Drupal.', ['@currency' => $currency, '@value' => number_format($line['value_below'], 2), '@outside' => $line['outside_refunds']]) . ($line['costed_lines'] < $line['order_lines'] ? ' ' . t('Margin was checked on @costed of @lines order lines.', ['@costed' => $line['costed_lines'], '@lines' => $line['order_lines']]) : '') . '</p>'];
      $rows[] = [$currency, $line['orders_below'], number_format($line['value_below'], 2), $line['refunds_over'], number_format($line['refund_value'], 2), $line['stacked_promotions'], $line['outside_refunds'], $coverage . ' (' . $line['costed_lines'] . '/' . $line['order_lines'] . ')'];
    }
    $build['totals'] = [
      '#type' => 'table',
      '#header' => [t('Currency'), t('Orders under the margin floor'), t('Margin shortfall'), t('Refunds over the approval limit'), t('Value of those refunds'), t('Stacked promotions'), t('Refunds made outside Drupal'), t('Order lines with cost')],
      '#rows' => $rows,
      '#empty' => t('No recorded history in this window.'),
    ];
    $top = [];
    foreach ($report['top'] ?? [] as $action => $currencies) {
      foreach ($currencies as $currency => $items) {
        foreach ($items as $item) {
          // Names, not ids: the same labels as the decision log.
          $type = match ((string) $action) {
            'refund_request', 'outside_refund' => 'commerce_payment',
            'promotion_change' => 'commerce_promotion',
            default => 'commerce_order',
          };
          $top[] = [Activity::label((string) $action), Target::label($type, (string) $item['id']), $currency, number_format($item['amount'], 2), number_format($item['below'], 2), Reasons::text((string) $item['reason'])];
        }
      }
    }
    $build['top'] = ['#type' => 'table', '#caption' => t('Top five items per action and currency'), '#header' => [t('Action'), t('Order or item'), t('Currency'), t('Value'), t('Margin shortfall'), t('Why')], '#rows' => $top, '#empty' => t('No items were flagged by these limits.')];
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $days = (int) $form_state->getValue('days');
    $batch = (new BatchBuilder())->setTitle($this->t('Store X-ray'))->addOperation([XrayBatch::class, 'run'], [$days, time()])->setFinishCallback([XrayBatch::class, 'finished']);
    batch_set($batch->toArray());
    $form_state->setRedirect('decionis_commerce.xray');
  }

}
