<?php

declare(strict_types=1);

namespace Drupal\decionis\Report;

use Drupal\Core\StringTranslation\PluralTranslatableMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\commerce_payment\Entity\PaymentGatewayInterface;

/**
 * Presentation of an action's observed impact and payment-plugin coverage.
 */
final class Enforcement {

  /**
   * Explains counts without adding unlike currencies together.
   *
   * Halted and paused are counted separately, in the words staff see; a
   * stock change shows no money, because units are what it risks.
   */
  public static function impact(array $currencies, string $action = ''): string {
    $lines = [];
    foreach ($currencies as $currency => $line) {
      $line += ['reviews' => 0, 'halted_real' => 0, 'paused_real' => 0];
      $halted = $line['flagged'] - $line['approvals'];
      // Only the outcomes that happened: "0 would have paused" is noise. An
      // enforced period says what was stopped; Shadow says what would have
      // been; a window with both says so.
      $parts = [];
      if ($halted > 0) {
        $real = min($halted, $line['halted_real']);
        $parts[] = match (TRUE) {
          $real === 0 => new TranslatableMarkup('@count would have halted', ['@count' => $halted]),
          $real === $halted => new TranslatableMarkup('@count halted', ['@count' => $halted]),
          default => new TranslatableMarkup('@count halted or would have', ['@count' => $halted]),
        };
      }
      if ($line['approvals'] > 0) {
        $real = min($line['approvals'], $line['paused_real']);
        $parts[] = match (TRUE) {
          $real === 0 => new TranslatableMarkup('@count would have paused for approval', ['@count' => $line['approvals']]),
          $real === $line['approvals'] => new TranslatableMarkup('@count paused for approval', ['@count' => $line['approvals']]),
          default => new TranslatableMarkup('@count paused for approval or would have', ['@count' => $line['approvals']]),
        };
      }
      if ($line['reviews'] > 0) {
        $parts[] = new PluralTranslatableMarkup($line['reviews'], '1 needed review (checkout never waits, so it proceeded)', '@count needed review (checkout never waits, so they proceeded)');
      }
      $text = $parts === []
        ? new TranslatableMarkup('Of @count: none would have been halted or paused.', ['@count' => $line['count']])
        : new TranslatableMarkup('Of @count: @parts', ['@count' => $line['count'], '@parts' => implode(', ', array_map('strval', $parts))]);
      if ($line['flagged'] > 0 && !($action === 'inventory_mutation' && $line['value'] == 0.0)) {
        $text = new TranslatableMarkup('@text (@amount at stake)', ['@text' => $text, '@amount' => Activity::money($line['value'], (string) $currency)]);
      }
      $lines[] = rtrim((string) $text, '.') . '.';
    }
    return $lines === [] ? (string) new TranslatableMarkup('No completed decisions in the last 90 days, so the effect is not known yet.') : implode(' ', $lines);
  }

  /**
   * TRUE when any enabled gateway is Fincra, whose key AgentSafe can hold.
   */
  public static function fincraEnabled(): bool {
    if (!\Drupal::entityTypeManager()->hasDefinition('commerce_payment_gateway')) {
      return FALSE;
    }
    foreach (\Drupal::entityTypeManager()->getStorage('commerce_payment_gateway')->loadByProperties(['status' => TRUE]) as $gateway) {
      if ($gateway instanceof PaymentGatewayInterface && $gateway->getPluginId() === 'fincra_standard') {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * TRUE only when every enabled gateway is the observation-only Fincra one.
   */
  public static function fincraOnly(): bool {
    if (!\Drupal::entityTypeManager()->hasDefinition('commerce_payment_gateway')) {
      return FALSE;
    }
    $gateways = \Drupal::entityTypeManager()->getStorage('commerce_payment_gateway')->loadByProperties(['status' => TRUE]);
    if ($gateways === []) {
      return FALSE;
    }
    foreach ($gateways as $gateway) {
      if (!$gateway instanceof PaymentGatewayInterface || $gateway->getPluginId() !== 'fincra_standard') {
        return FALSE;
      }
    }
    return TRUE;
  }

}
