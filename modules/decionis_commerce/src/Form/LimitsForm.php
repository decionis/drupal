<?php

declare(strict_types=1);

namespace Drupal\decionis_commerce\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\decionis_commerce\Policy;
use Drupal\decionis_commerce\Replay\Replay;
use Drupal\decionis_commerce\Report\History;
use Drupal\decionis_commerce\Report\Limits;
use Drupal\decionis_commerce\Report\Xray;

/**
 * Per-currency local limits and the findings behind every value.
 */
final class LimitsForm {

  use StringTranslationTrait;

  private const KEYS = ['refund_limit', 'margin_floor', 'stacking_ceiling', 'repeat_limit'];

  /**
   * A limit's label, translated.
   *
   * @param string $key
   *   The limit key.
   * @param bool $unit
   *   FALSE leaves out the unit, for a label followed by a value with its own.
   */
  public static function label(string $key, bool $unit = TRUE): TranslatableMarkup {
    return match ($key) {
      'refund_limit' => new TranslatableMarkup('Refund amount needing approval'),
      'margin_floor' => $unit ? new TranslatableMarkup('Order margin floor (%)') : new TranslatableMarkup('Order margin floor'),
      'stacking_ceiling' => $unit ? new TranslatableMarkup('Stacked discount ceiling (%)') : new TranslatableMarkup('Stacked discount ceiling'),
      default => new TranslatableMarkup('Repeated refunds needing approval'),
    };
  }

  public function __construct(
    private readonly Limits $limits,
    private readonly History $history,
    private readonly Replay $replay,
    private readonly Policy $policy,
  ) {}

  /**
   * Builds the limits page: one save scope, reviewed before it is saved.
   *
   * While the review is open the fields hold the reviewed values and are not
   * editable, so what is saved is exactly what was reviewed.
   */
  public function build(array &$form, FormStateInterface $formState): void {
    if (!$formState->has('decionis_limits_connection')) {
      $formState->set('decionis_limits_connection', $this->policy->identity());
    }
    $samples = $this->samples($formState);
    $values = $this->limits->effective(Limits::draft($samples, $this->history->currencies()));
    $formState->set('decionis_limit_values', $values);
    $review = $formState->get('decionis_limits_review');
    $reviewing = is_array($review);
    $draft = $reviewing ? $review['values'] : $formState->get('decionis_limits_draft');
    $submitted = $reviewing ? $draft : ($formState->getValue('decionis_limits') ?? ($formState->getUserInput()['decionis_limits'] ?? $draft ?? []));
    $notice = $values === []
      ? $this->t('Limits appear here once your store has orders in a currency. They are suggested from the last 90 days of your own history.')
      : $this->t('These limits apply to Store X-ray and the sandbox on this site. Review your changes to save them and publish them to your connected workspace; live checks use the workspace policy until publication is confirmed. Findings use the last 90 days on this site.');
    $form['decionis_limits'] = [
      '#type' => 'container',
      '#tree' => TRUE,
      '#prefix' => '<div id="decionis-limits">',
      '#suffix' => '</div>',
      'notice' => ['#markup' => '<p>' . $notice . '</p>'],
    ];
    $published = $this->policy->published();
    foreach ($values as $currency => $chosen) {
      $preview = $chosen;
      foreach (self::KEYS as $key) {
        $value = $submitted[$currency][$key] ?? NULL;
        if (is_numeric($value) && is_finite((float) $value)) {
          $preview[$key] = (float) $value;
          if ((float) $value !== (float) $chosen[$key]) {
            $preview['defaults'] = array_values(array_diff($preview['defaults'] ?? [], [$key]));
          }
        }
      }
      $findings = Limits::findings($currency, $preview, $samples[$currency] ?? []);
      $id = 'decionis-limits-' . strtolower($currency);
      $form['decionis_limits'][$currency] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['decionis-limits-currency'], 'role' => 'group', 'aria-labelledby' => $id],
        'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#attributes' => ['id' => $id], '#value' => htmlspecialchars($currency, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')],
        'publication' => ['#markup' => '<p>' . $this->publication((string) $currency, $chosen, $published) . '</p>'],
      ];
      foreach (self::KEYS as $key) {
        $field = [
          '#type' => 'number',
          '#title' => self::label($key, FALSE),
          '#default_value' => $draft[$currency][$key] ?? $chosen[$key],
          '#required' => TRUE,
          // Any value is typed freely; the checks below say what is wrong.
          '#step' => 'any',
          '#description' => $findings[$key],
          '#access' => !$reviewing,
          '#ajax' => ['callback' => [self::class, 'refresh'], 'wrapper' => 'decionis-limits', 'event' => 'change'],
        ];
        if ($key === 'refund_limit') {
          $field['#field_prefix'] = $currency;
        }
        if (in_array($key, ['margin_floor', 'stacking_ceiling'], TRUE)) {
          $field['#field_suffix'] = '%';
        }
        $form['decionis_limits'][$currency][$key] = $field;
      }
    }
    if ($values !== []) {
      $form['decionis_limits']['review'] = $this->review($formState, $samples);
    }
  }

  /**
   * The last 90 days of samples, read once per form.
   */
  private function samples(FormStateInterface $formState): array {
    $samples = $formState->get('decionis_limit_samples');
    if (is_array($samples)) {
      return $samples;
    }
    $samples = [];
    $until = time();
    foreach (['order', 'refund', 'promotion'] as $kind) {
      $after = 0;
      do {
        $batch = $this->replay->sample(90, $kind, $after, $until);
        foreach ($batch['samples'] as $currency => $groups) {
          foreach ($groups as $name => $numbers) {
            $samples[$currency][$name] = [...($samples[$currency][$name] ?? []), ...$numbers];
          }
        }
        $after = $batch['after'];
      } while ($after !== NULL);
    }
    $formState->set('decionis_limit_samples', $samples);
    return $samples;
  }

  /**
   * Whether a currency's saved limits are in force, in one sentence.
   */
  private function publication(string $currency, array $chosen, ?array $published): TranslatableMarkup {
    $version = $this->policy->version($currency, $chosen);
    if ($version !== NULL) {
      return $this->t('<strong>In force:</strong> these saved limits are published as version @version.', ['@version' => $version]);
    }
    if (isset($published['limits'][$currency])) {
      return $this->t('<strong>Saved, not in force.</strong> Version @version, published earlier, is in force; the review shows its values.', ['@version' => $published['version']]);
    }
    return $this->policy->identity() === NULL
      ? $this->t('<strong>Draft, not in force.</strong> These limits shape Store X-ray and the sandbox. Connect the site to publish them.')
      : $this->t('<strong>Draft, not in force.</strong> Live checks use your workspace policy until these limits are published.');
  }

  /**
   * Summarises the limits for the Settings page, with a link to change them.
   */
  public function summary(): array {
    $saved = \Drupal::config('decionis_commerce.settings')->get('limits') ?? [];
    $published = $this->policy->published();
    if (!is_array($saved) || $saved === []) {
      $text = $this->t('Not set yet: suggested from your store history once there are orders.');
    }
    else {
      $live = 0;
      foreach ($saved as $currency => $values) {
        $live += is_array($values) && $this->policy->version((string) $currency, $values) !== NULL ? 1 : 0;
      }
      if ($live === count($saved)) {
        $text = $this->t('In force: published as version @version.', ['@version' => $published['version'] ?? '']);
      }
      elseif ($live > 0) {
        $text = $this->t('Partly in force: @live of @count currencies are published.', ['@live' => $live, '@count' => count($saved)]);
      }
      else {
        $text = $this->t('Saved on this site, not in force: live checks use your workspace policy.');
      }
    }
    return [
      '#type' => 'item',
      '#title' => $this->t('Limits'),
      'text' => ['#markup' => '<p>' . $text . '</p>'],
      'link' => ['#type' => 'link', '#title' => $this->t('Review and publish limits'), '#url' => Url::fromRoute('decionis_commerce.limits')],
    ];
  }

  /**
   * The review step: what will change, then save and publish, or go back.
   */
  private function review(FormStateInterface $formState, array $samples): array {
    $only = [['decionis_limits']];
    $review = $formState->get('decionis_limits_review');
    if (!is_array($review)) {
      return [
        '#type' => 'actions',
        '#weight' => 90,
        'review' => ['#type' => 'submit', '#value' => $this->t('Review limit changes'), '#name' => 'limits_review', '#button_type' => 'primary', '#validate' => [[self::class, 'checkLimits']], '#submit' => [[self::class, 'openReview']], '#limit_validation_errors' => $only],
      ];
    }
    $published = $this->policy->published();
    $saved = $formState->get('decionis_limit_values') ?? [];
    $rows = [];
    foreach ($review['changes'] as $change) {
      $currency = $change['currency'];
      $preview = array_replace($saved[$currency] ?? [], [$change['key'] => (float) $review['values'][$currency][$change['key']]]);
      $preview['defaults'] = array_values(array_diff($preview['defaults'] ?? [], [$change['key']]));
      $live = $published['limits'][$currency][$change['key']] ?? NULL;
      $rows[] = [
        ['data' => self::label($change['key'], FALSE) . ' (' . $currency . ')', 'data-label' => $this->t('Limit')],
        ['data' => $change['before'], 'data-label' => $this->t('Saved')],
        ['data' => $change['after'], 'data-label' => $this->t('New')],
        ['data' => Limits::findings($currency, $preview, $samples[$currency] ?? [])[$change['key']], 'data-label' => $this->t('With the new value, last 90 days')],
        ['data' => is_numeric($live) ? self::number((float) $live) : $this->t('Not published'), 'data-label' => $this->t('In force now')],
      ];
    }
    $connected = $this->policy->identity() !== NULL;
    $build = [
      '#type' => 'container',
      '#weight' => 90,
      '#attributes' => ['class' => ['decionis-limits-review']],
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#attributes' => ['tabindex' => '-1', 'data-decionis-focus' => ''], '#value' => $this->t('Review limit changes')],
      'changes' => [
        '#type' => 'table',
        '#caption' => $this->t('Changes from the saved limits'),
        '#header' => [$this->t('Limit'), $this->t('Saved'), $this->t('New'), $this->t('With the new value, last 90 days'), $this->t('In force now')],
        '#rows' => $rows,
        '#attributes' => ['class' => ['decionis-stack']],
        '#empty' => $review['unpublished'] ? $this->t('No changes. The saved limits are not yet published.') : $this->t('No changes. These limits are already saved and published.'),
      ],
      'effect' => ['#markup' => '<p>' . ($connected ? $this->t('Saving publishes these limits to your workspace policy as a new version, and live checks use it once publication is confirmed. Publication may need approval by a workspace owner.') : $this->t('Saving keeps these limits on this site for Store X-ray and the sandbox. They are published when the site is connected.')) . '</p>'],
      'actions' => ['#type' => 'actions'],
    ];
    if ($rows !== [] || $review['unpublished']) {
      $build['actions']['publish'] = ['#type' => 'submit', '#value' => $connected ? $this->t('Save and publish limits') : $this->t('Save limits'), '#name' => 'limits_publish', '#button_type' => 'primary', '#validate' => [[self::class, 'checkLimits']], '#submit' => [[self::class, 'publishLimits']], '#limit_validation_errors' => $only];
    }
    $build['actions']['back'] = ['#type' => 'submit', '#value' => $this->t('Keep editing'), '#name' => 'limits_back', '#submit' => [[self::class, 'closeReview']], '#limit_validation_errors' => []];
    return $build;
  }

  /**
   * Validates limit values for the review and publish buttons.
   */
  public static function checkLimits(array &$form, FormStateInterface $formState): void {
    \Drupal::service(self::class)->validate($form, $formState);
  }

  /**
   * Opens the review with the changes from the saved limits.
   */
  public static function openReview(array &$form, FormStateInterface $formState): void {
    $service = \Drupal::service(self::class);
    $formState->set('decionis_limits_review', ['changes' => $service->changes($formState), 'unpublished' => $service->unpublished($formState), 'values' => $service->typed($formState)]);
    $formState->setRebuild();
  }

  /**
   * Returns to editing without saving, with the reviewed values kept.
   */
  public static function closeReview(array &$form, FormStateInterface $formState): void {
    $review = $formState->get('decionis_limits_review');
    $formState->set('decionis_limits_draft', is_array($review) ? $review['values'] : NULL);
    $formState->set('decionis_limits_review', NULL);
    $formState->setRebuild();
  }

  /**
   * Saves and publishes exactly the reviewed limits, then reloads the page.
   */
  public static function publishLimits(array &$form, FormStateInterface $formState): void {
    $review = $formState->get('decionis_limits_review');
    if (is_array($review)) {
      $formState->setValue('decionis_limits', $review['values']);
    }
    \Drupal::service(self::class)->submit($form, $formState);
    $formState->set('decionis_limits_review', NULL);
    $formState->set('decionis_limits_draft', NULL);
    $formState->setRedirect('decionis_commerce.limits');
  }

  /**
   * The four values per currency as typed, for the review to hold on to.
   *
   * @return array<string, array<string, string>>
   *   Typed values by currency and limit.
   */
  public function typed(FormStateInterface $formState): array {
    $typed = [];
    foreach (array_keys($formState->get('decionis_limit_values') ?? []) as $currency) {
      foreach (self::KEYS as $key) {
        $typed[$currency][$key] = (string) $formState->getValue(['decionis_limits', $currency, $key]);
      }
    }
    return $typed;
  }

  /**
   * Each submitted value that differs from the saved one.
   *
   * @return list<array{currency: string, key: string, before: string, after: string}>
   *   One entry per changed limit.
   */
  public function changes(FormStateInterface $formState): array {
    $changes = [];
    foreach ($formState->get('decionis_limit_values') ?? [] as $currency => $prior) {
      foreach (self::KEYS as $key) {
        $value = $formState->getValue(['decionis_limits', $currency, $key]);
        if (is_numeric($value) && (float) $value !== (float) $prior[$key]) {
          $changes[] = ['currency' => (string) $currency, 'key' => $key, 'before' => self::number((float) $prior[$key]), 'after' => self::number((float) $value)];
        }
      }
    }
    return $changes;
  }

  /**
   * TRUE when limits were edited on the form but not reviewed.
   */
  public function edited(FormStateInterface $formState): bool {
    return $this->changes($formState) !== [];
  }

  /**
   * TRUE when connected and a currency's saved limits have no published version.
   */
  public function unpublished(FormStateInterface $formState): bool {
    if ($this->policy->identity() === NULL) {
      return FALSE;
    }
    foreach ($formState->get('decionis_limit_values') ?? [] as $currency => $values) {
      if ($this->policy->version((string) $currency, $values) === NULL) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * A limit as typed, without trailing zeros.
   */
  private static function number(float $value): string {
    return rtrim(rtrim(number_format($value, 2, '.', ','), '0'), '.');
  }

  /**
   * Refreshes only the limits section when a value changes.
   */
  public static function refresh(array &$form, FormStateInterface $formState): array {
    return $form['decionis_limits'];
  }

  /**
   * Checks each value and says, per field, what range it needs.
   *
   * The ranges are the ones publication accepts, so a value that saves can
   * also be published; unconnected, a margin floor may still be negative.
   */
  public function validate(array &$form, FormStateInterface $formState): void {
    $connected = $this->policy->identity() !== NULL;
    foreach ($formState->get('decionis_limit_values') ?? [] as $currency => $prior) {
      foreach (self::KEYS as $key) {
        $value = $formState->getValue(['decionis_limits', $currency, $key]);
        $number = is_numeric($value) ? (float) $value : NAN;
        [$minimum, $maximum] = match ($key) {
          'refund_limit' => [0, 1.0E12],
          'repeat_limit' => [1, 1000000000],
          'margin_floor' => [$connected ? 0 : -100, 100],
          default => [0, 100],
        };
        $whole = $key !== 'repeat_limit' || floor($number) === $number;
        if (is_finite($number) && $number >= $minimum && $number <= $maximum && $whole) {
          continue;
        }
        $label = self::label($key, FALSE);
        $message = match ($key) {
          'refund_limit' => $this->t('@label (@currency): enter an amount from 0 to 1,000,000,000,000.', ['@label' => $label, '@currency' => $currency]),
          'repeat_limit' => $this->t('@label (@currency): enter a whole number from 1 to 1,000,000,000.', ['@label' => $label, '@currency' => $currency]),
          'margin_floor' => $connected
            ? $this->t('@label (@currency): enter a percentage from 0 to 100. Your workspace accepts no negative floor.', ['@label' => $label, '@currency' => $currency])
            : $this->t('@label (@currency): enter a percentage from -100 to 100.', ['@label' => $label, '@currency' => $currency]),
          default => $this->t('@label (@currency): enter a percentage from 0 to 100.', ['@label' => $label, '@currency' => $currency]),
        };
        $formState->setErrorByName('decionis_limits][' . $currency . '][' . $key, $message);
      }
    }
  }

  /**
   * Stores chosen limits in configuration; only actual edits count as tuned.
   */
  public function submit(array &$form, FormStateInterface $formState): void {
    $chosen = $formState->get('decionis_limit_values') ?? [];
    $samples = $formState->get('decionis_limit_samples') ?? [];
    $changed = FALSE;
    foreach ($chosen as $currency => &$values) {
      $edited = [];
      foreach (self::KEYS as $key) {
        $value = $formState->getValue(['decionis_limits', $currency, $key]);
        if ((float) $value !== (float) $values[$key]) {
          $edited[] = $key;
          $changed = TRUE;
        }
        $values[$key] = $key === 'repeat_limit' ? (int) $value : (float) $value;
      }
      if ($edited !== []) {
        $values['source'] = 'tuned';
        $values['defaults'] = array_values(array_diff($values['defaults'] ?? [], $edited));
      }
      $values['findings'] = Limits::findings($currency, $values, $samples[$currency] ?? []);
    }
    unset($values);
    \Drupal::configFactory()->getEditable('decionis_commerce.settings')->set('limits', $chosen)->save();
    if ($changed) {
      $report = \Drupal::state()->get(Xray::STATE);
      if (is_array($report)) {
        $report['stale'] = TRUE;
        \Drupal::state()->set(Xray::STATE, $report);
      }
      \Drupal::messenger()->addStatus($this->t('Limits updated. Run Store X-ray again to estimate their impact.'));
    }
    $publication = $this->policy->publish($chosen, $formState->get('decionis_limits_connection'));
    if ($publication['status'] === 'published') {
      \Drupal::messenger()->addStatus($this->t('Limits published as version @version.', ['@version' => $publication['version']]));
    }
    elseif ($publication['status'] !== 'local') {
      $message = match ($publication['status']) {
        'unavailable' => $this->t('Limits saved on this site, but not yet published. Publication may need workspace-owner approval or service setup.'),
        'conflict' => $this->t('Limits saved on this site, but not yet published. The workspace policy changed; review its current version before trying again.'),
        'stale' => $this->t('Limits saved on this site, but not yet published. The connection or limits changed while saving; reload this page before trying again.'),
        'invalid' => $this->t('Limits saved on this site, but not yet published. Publication requires non-negative percentages up to 100, refund limits up to 1 trillion, and whole repeat limits up to 1 billion.'),
        'busy' => $this->t('Limits saved on this site, but not yet published. Another publication is in progress or the service is busy; try saving again shortly.'),
        default => $this->t('Limits saved on this site, but publication could not be confirmed. Save again to safely check the same request.'),
      };
      \Drupal::messenger()->addWarning($message);
    }
  }

}
