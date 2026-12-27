<?php

declare(strict_types=1);

namespace Drupal\decionis\Report;

use Drupal\commerce_payment\Entity\PaymentGatewayInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\decionis\Gate\Settings;
use Drupal\decionis_commerce\Gateway\Custody;
use Drupal\decionis_commerce\Report\Coverage;
use Drupal\decionis_commerce\Report\History;
use Drupal\decionis_commerce\Sandbox\Wiring;

/**
 * Seven named, locally observable setup checks, weighted to 100 points.
 *
 * A check that does not apply to the store is left out, and the score is
 * scaled to 100 over the checks that do.
 *
 * A setup score does not certify a site or authorize a transaction.
 */
final class Protection {

  public const WEIGHTS = ['connected' => 15, 'hooks' => 20, 'costs' => 20, 'limits' => 15, 'enforced' => 15, 'custody' => 10, 'outside' => 5];

  public function __construct(
    private readonly Settings $settings,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly StateInterface $state,
    private readonly Connection $database,
  ) {}

  /**
   * Computes the current score without sending a request or changing a setting.
   *
   * @phpstan-impure
   */
  public function read(?array $coverage = NULL): array {
    $commerce = \Drupal::hasService(Coverage::class);
    $coverage ??= $commerce ? \Drupal::service(Coverage::class)->totals() : ['variations' => ['total' => 0, 'costed' => 0, 'percent' => 0], 'order_lines' => ['total' => 0, 'costed' => 0, 'percent' => 0]];
    $wiring = $commerce ? \Drupal::service(Wiring::class)->check() : ['points' => [], 'overrides' => []];
    $hooked = $wiring['points'] !== [] && !in_array(FALSE, $wiring['points'], TRUE) && $wiring['overrides'] === [];
    $shares = [];
    foreach (['variations', 'order_lines'] as $kind) {
      if ($coverage[$kind]['total'] > 0) {
        $shares[] = $coverage[$kind]['costed'] / $coverage[$kind]['total'];
      }
    }
    $cost = $shares === [] ? 0.0 : min($shares);
    $limits = $this->configFactory->get('decionis_commerce.settings')->get('limits') ?? [];
    $currencies = $commerce ? array_values(array_unique([...\Drupal::service(History::class)->currencies(), ...array_keys($limits), ...array_keys($coverage['by_currency'] ?? [])])) : [];
    $tuned = $currencies !== [];
    foreach ($currencies as $currency) {
      $line = $limits[$currency] ?? [];
      $tuned = $tuned && in_array($line['source'] ?? '', ['history', 'tuned'], TRUE) && ($line['defaults'] ?? []) === [];
    }
    $actions = array_keys(Activity::LABELS);
    if (Enforcement::fincraOnly()) {
      $actions = array_values(array_diff($actions, ['refund_request']));
    }
    $enforced = $this->settings->connected() && in_array('enforce', array_map($this->settings->mode(...), $actions), TRUE);
    $outside = (int) $this->database->select('decionis_decision', 'd')->condition('effect', 'outside')->condition('hook', 'outside_refund')->condition('authority', Summary::DEMO, '<>')->countQuery()->execute()->fetchField() > 0;
    $active = count(array_filter($wiring['points']));
    $total = count($wiring['points']);
    $checks = [
      'connected' => ['label' => new TranslatableMarkup('Connected'), 'share' => $this->settings->connected() ? 1 : 0, 'detail' => new TranslatableMarkup('This site is connected to a Decionis Commerce workspace.'), 'route' => 'decionis.connect'],
      'hooks' => ['label' => new TranslatableMarkup('Store checks switched on'), 'share' => $hooked ? 1 : 0, 'detail' => $wiring['overrides'] === [] ? new TranslatableMarkup('@active of @total store checks are switched on.', ['@active' => $active, '@total' => $total]) : new TranslatableMarkup('@active of @total store checks are switched on; @count custom changes to them need review.', ['@active' => $active, '@total' => $total, '@count' => count($wiring['overrides'])]), 'route' => 'decionis.sandbox'],
      'costs' => ['label' => new TranslatableMarkup('Cost coverage'), 'share' => $cost, 'detail' => self::coverageText($coverage), 'route' => 'decionis.cost_import'],
      'limits' => ['label' => new TranslatableMarkup('Limits tuned'), 'share' => $tuned ? 1 : 0, 'detail' => new TranslatableMarkup('Every store currency has limits from your history or your own edits, none left at the starting default.'), 'route' => $commerce ? 'decionis_commerce.limits' : 'decionis.settings'],
      'enforced' => ['label' => new TranslatableMarkup('At least one action enforced'), 'share' => $enforced ? 1 : 0, 'detail' => new TranslatableMarkup('At least one action is in Enforce, and your plan allows enforcing.'), 'route' => 'decionis.decisions'],
      // Only Fincra's key can be moved to AgentSafe today: without a Fincra
      // gateway the check does not apply and is left out of the score.
      'custody' => ['label' => new TranslatableMarkup('Payment key kept outside Drupal (Fincra hosting, optional)'), 'share' => $this->custody() ? 1 : 0, 'detail' => new TranslatableMarkup('Your Fincra payment key is held by AgentSafe, outside Drupal’s own account.'), 'route' => 'decionis.gateway_preview', 'applies' => Enforcement::fincraEnabled()],
      'outside' => ['label' => new TranslatableMarkup('Outside refunds visible'), 'share' => $outside ? 1 : 0, 'detail' => new TranslatableMarkup('A refund made in your payment provider, outside Drupal, has reached this site. If none has, set up and test your provider’s refund notifications.'), 'route' => 'decionis.checklist', 'fragment' => 'outside-refunds'],
    ];
    $points = 0;
    $possible = 0;
    foreach ($checks as $key => &$check) {
      $check['applies'] ??= TRUE;
      $check['weight'] = self::WEIGHTS[$key];
      $check['points'] = $check['applies'] ? (int) floor(self::WEIGHTS[$key] * max(0.0, min(1.0, $check['share'])) + 0.000001) : 0;
      $points += $check['points'];
      $possible += $check['applies'] ? $check['weight'] : 0;
    }
    unset($check);
    $score = $possible === 0 ? 0 : (int) round($points * 100 / $possible);
    return ['score' => $score, 'checks' => $checks, 'coverage' => $coverage];
  }

  /**
   * Coverage in both denominators; empty data never masquerades as 100%.
   */
  public static function coverageText(array $coverage): string {
    $v = $coverage['variations'];
    $o = $coverage['order_lines'];
    return (string) new TranslatableMarkup('Variations with cost: @v_costed of @v_total (@v_percent%). Order lines with cost: @o_costed of @o_total (@o_percent%).', ['@v_costed' => $v['costed'], '@v_total' => $v['total'], '@v_percent' => $v['percent'], '@o_costed' => $o['costed'], '@o_total' => $o['total'], '@o_percent' => $o['percent']]);
  }

  /**
   * Requires the recorded move and the matching gateway's non-secret flags.
   */
  private function custody(): bool {
    $protection = $this->state->get('decionis.protection');
    if (!is_array($protection) || empty($protection['custody']) || !in_array($protection['tier'] ?? '', ['root', 'separate'], TRUE) || !$this->entityTypeManager->hasDefinition('commerce_payment_gateway') || !\Drupal::hasService(Custody::class) || !\Drupal::service(Custody::class)->valid($protection)) {
      return FALSE;
    }
    $gateway = $this->entityTypeManager->getStorage('commerce_payment_gateway')->load($protection['gateway'] ?? '');
    if (!$gateway instanceof PaymentGatewayInterface) {
      return FALSE;
    }
    $config = $gateway->getPluginConfiguration();
    return ($config['secret_key_held_by_gateway'] ?? FALSE) === TRUE && ($config['secret_key_test'] ?? '') === '' && ($config['secret_key_live'] ?? '') === '' && ($config['api_base_url'] ?? '') === 'http://127.0.0.1:' . ($protection['port'] ?? '');
  }

}
