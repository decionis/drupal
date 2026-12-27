<?php

declare(strict_types=1);

namespace Drupal\decionis_commerce\Form;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\decionis_commerce\Sandbox\Local;
use Drupal\decionis_commerce\Sandbox\Sandbox;
use Drupal\decionis_commerce\Report\Limits;

/**
 * Runs the existing synthetic, transaction-isolated local sandbox with Batch.
 */
final class SandboxForm extends FormBase {

  public const STATE = 'decionis_commerce.sandbox_report';

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'decionis_commerce_sandbox';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attached']['library'][] = 'decionis/admin';
    $form['intro'] = ['#markup' => '<p>' . $this->t('Runs example refunds, price changes, promotions, stock changes and orders on a throwaway copy of a store, to show which would proceed, pause for approval or halt in Shadow and in Enforce under your limits. Nothing on your store changes, nothing leaves this site, and every example is rolled back.') . '</p>'];
    $report = \Drupal::state()->get(self::STATE);
    if (is_array($report)) {
      $rows = [];
      foreach ($report['scenarios'] as $row) {
        $rows[] = [$row['scenario'], $row['direct']['text'], $row['shadow']['text'], $row['enforce']['text']];
      }
      // Stated once, where the results start, rather than on every row.
      $form['scope'] = ['#type' => 'container', '#attributes' => ['class' => ['messages', 'messages--warning']], 'heading' => ['#markup' => '<h2 class="visually-hidden">' . $this->t('Warning message') . '</h2>'], 'text' => ['#markup' => '<p>' . $this->t('These results come from the throwaway example store and a local demo signer, not your workspace policy. They are not evidence about your store.') . '</p>']];
      $form['summary'] = [
        '#theme' => 'item_list',
        '#items' => [
          $report['verdict'] . '.',
          $this->t('Store checks: @active of @total switched on.', ['@active' => $report['wiring']['active'], '@total' => $report['wiring']['total']]),
          $this->t('Exposure: @direct risky actions ran directly, @shadow in Shadow, @enforce in Enforce.', ['@direct' => $report['exposure']['direct'], '@shadow' => $report['exposure']['shadow'], '@enforce' => $report['exposure']['enforce']]),
          $this->t('Evidence: @verified of @count sandbox Dossiers verified with the local demo key.', ['@verified' => $report['evidence']['verified'], '@count' => $report['evidence']['count']]),
        ],
      ];
      $form['report'] = ['#type' => 'table', '#caption' => $this->t('Each scenario run directly, in Shadow and in Enforce'), '#header' => [$this->t('Scenario'), $this->t('Direct'), $this->t('Shadow'), $this->t('Enforce')], '#rows' => $rows];
    }
    $form['actions']['#type'] = 'actions';
    $form['actions']['run'] = ['#type' => 'submit', '#value' => $this->t('Run local sandbox'), '#button_type' => 'primary'];
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    batch_set((new BatchBuilder())->setTitle($this->t('Sandbox'))->addOperation([self::class, 'run'])->setFinishCallback([self::class, 'finished'])->toArray());
    $form_state->setRedirect('decionis.sandbox');
  }

  /**
   * The local authority cannot provision, record remotely, or execute a refund.
   */
  public static function run(array &$context): void {
    $context['results']['report'] = \Drupal::service(Sandbox::class)->run(new Local(\Drupal::service(Limits::class)));
    $context['finished'] = 1;
  }

  /**
   * Keeps only the synthetic report after the isolated transaction is gone.
   */
  public static function finished(bool $success, array $results, array $operations): void {
    if ($success && isset($results['report'])) {
      \Drupal::state()->set(self::STATE, $results['report']);
      \Drupal::messenger()->addStatus(t('Sandbox complete: synthetic orders, not production evidence.'));
    }
    else {
      \Drupal::messenger()->addError(t('The local sandbox could not finish. Review the site status report.'));
    }
  }

}
