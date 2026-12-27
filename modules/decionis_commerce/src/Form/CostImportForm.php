<?php

declare(strict_types=1);

namespace Drupal\decionis_commerce\Form;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\decionis_commerce\Import\Costs;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Uploads costs through Form API and saves them in bounded Batch operations.
 */
final class CostImportForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'decionis_commerce_cost_import';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attached']['library'][] = 'decionis/admin';
    $rows = $form_state->get('rows');
    if (is_array($rows)) {
      return $this->preview($form, $rows);
    }
    $form['intro'] = ['#markup' => '<p>' . $this->t('Import variation costs from a CSV with the header sku,cost or sku,cost,currency. An omitted currency uses the variation’s price currency. Maximum 2 MiB and 5,000 unique SKUs.') . '</p>'];
    $form['template'] = ['#type' => 'link', '#title' => $this->t('Download a template with your current SKUs and costs'), '#url' => Url::fromRoute('decionis_commerce.cost_template'), '#prefix' => '<p>', '#suffix' => '</p>'];
    $form['csv'] = ['#type' => 'file', '#title' => $this->t('Cost CSV'), '#required' => TRUE, '#attributes' => ['accept' => '.csv,text/csv'], '#description' => $this->t('The file is checked first. Nothing changes until you confirm the import on the next step.')];
    $form['actions']['#type'] = 'actions';
    $form['actions']['check'] = ['#type' => 'submit', '#value' => $this->t('Check file'), '#button_type' => 'primary', '#validate' => ['::validateForm'], '#submit' => ['::check']];
    return $form;
  }

  /**
   * What the import will change, before anything is saved.
   */
  private function preview(array $form, array $rows): array {
    $replaced = array_filter($rows, static fn (array $row): bool => $row['current'] !== '' && (float) $row['current'] !== (float) $row['cost']);
    $added = array_filter($rows, static fn (array $row): bool => $row['current'] === '');
    $same = count($rows) - count($replaced) - count($added);
    $form['summary'] = ['#markup' => '<p>' . $this->t('This file sets @total costs: @added new, @replaced replacing a different cost, @same unchanged.', ['@total' => count($rows), '@added' => count($added), '@replaced' => count($replaced), '@same' => $same]) . '</p>'];
    $sample = [];
    foreach (array_slice([...array_values($replaced), ...array_values($added)], 0, 10) as $row) {
      $sample[] = [$row['sku'], $row['current'] === '' ? $this->t('None') : $row['current'] . ' ' . $row['currency'], $row['cost'] . ' ' . $row['currency']];
    }
    $form['changes'] = ['#type' => 'table', '#caption' => $this->t('First changes, up to 10'), '#header' => [$this->t('SKU'), $this->t('Current cost'), $this->t('New cost')], '#rows' => $sample, '#empty' => $this->t('Every cost in this file is already set.')];
    $form['actions']['#type'] = 'actions';
    if ($replaced !== [] || $added !== []) {
      $form['actions']['import'] = ['#type' => 'submit', '#value' => $this->formatPlural(count($replaced) + count($added), 'Import 1 cost', 'Import @count costs'), '#button_type' => 'primary', '#submit' => ['::submitForm']];
    }
    $form['actions']['back'] = ['#type' => 'submit', '#value' => $this->t('Choose another file'), '#submit' => ['::back'], '#limit_validation_errors' => []];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (is_array($form_state->get('rows'))) {
      return;
    }
    $files = $this->getRequest()->files->get('files', []);
    $file = is_array($files) ? ($files['csv'] ?? NULL) : NULL;
    if (!$file instanceof UploadedFile || !$file->isValid() || strtolower($file->getClientOriginalExtension()) !== 'csv') {
      $form_state->setErrorByName('csv', $this->t('Choose a valid CSV upload.'));
      return;
    }
    try {
      /** @var \Drupal\decionis_commerce\Import\Costs $costs */
      $costs = \Drupal::service(Costs::class);
      $form_state->set('checked', $costs->prepare($costs->read($file->getPathname())));
    }
    catch (\InvalidArgumentException $error) {
      $form_state->setErrorByName('csv', $this->t('@error', ['@error' => $error->getMessage()]));
    }
  }

  /**
   * Keeps the checked rows, with each variation's current cost, for review.
   */
  public function check(array &$form, FormStateInterface $form_state): void {
    $field = (string) $this->config('decionis_commerce.settings')->get('cost_field');
    $storage = \Drupal::entityTypeManager()->getStorage('commerce_product_variation');
    $rows = [];
    foreach ($form_state->get('checked') ?? [] as $row) {
      $variation = $storage->loadUnchanged($row['id']);
      $item = $variation instanceof ProductVariationInterface && $variation->hasField($field) && !$variation->get($field)->isEmpty() ? $variation->get($field)->first()->getValue() : [];
      $rows[] = $row + ['current' => (string) ($item['number'] ?? $item['value'] ?? '')];
    }
    $form_state->set('rows', $rows);
    $form_state->setRebuild();
  }

  /**
   * Returns to the upload step.
   */
  public function back(array &$form, FormStateInterface $form_state): void {
    $form_state->set('rows', NULL);
    $form_state->setRebuild();
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $rows = array_values(array_filter($form_state->get('rows') ?? [], static fn (array $row): bool => $row['current'] === '' || (float) $row['current'] !== (float) $row['cost']));
    $batch = (new BatchBuilder())->setTitle($this->t('Importing variation costs'))->setFinishCallback([self::class, 'finished']);
    foreach (array_chunk($rows, 50) as $chunk) {
      $batch->addOperation([self::class, 'save'], [array_map(static fn (array $row): array => array_diff_key($row, ['current' => TRUE]), $chunk)]);
    }
    batch_set($batch->toArray());
    $form_state->setRedirect('decionis.cost_import');
  }

  /**
   * Saves at most 50 rows in this request.
   */
  public static function save(array $rows, array &$context): void {
    foreach ($rows as $row) {
      \Drupal::service(Costs::class)->save($row);
      $context['results']['updated'] = ($context['results']['updated'] ?? 0) + 1;
    }
    $context['message'] = t('@count costs saved.', ['@count' => $context['results']['updated']]);
  }

  /**
   * Reports the exact number saved even when a later batch failed.
   */
  public static function finished(bool $success, array $results, array $operations): void {
    if ($success) {
      \Drupal::messenger()->addStatus(t('Cost set on @count variations.', ['@count' => $results['updated'] ?? 0]));
    }
    else {
      \Drupal::messenger()->addError(t('Import stopped after @count saved costs. Review the remaining rows before retrying.', ['@count' => $results['updated'] ?? 0]));
    }
  }

}
