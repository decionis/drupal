<?php

declare(strict_types=1);

namespace Drupal\decionis_commerce\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\decionis\Controller\ExportController;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A cost CSV to fill in: every SKU with its current cost and currency.
 */
final class CostTemplate implements ContainerInjectionInterface {

  /**
   * The import accepts this many SKUs, so the template stops there too.
   */
  private const LIMIT = 5000;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('entity_type.manager'), $container->get('config.factory'));
  }

  /**
   * Streams sku,cost,currency for the store's variations, in id order.
   */
  public function download(): StreamedResponse {
    $storage = $this->entityTypeManager->getStorage('commerce_product_variation');
    $field = (string) $this->configFactory->get('decionis_commerce.settings')->get('cost_field');
    $ids = $storage->getQuery()->accessCheck(FALSE)->sort('variation_id')->range(0, self::LIMIT)->execute();
    return new StreamedResponse(static function () use ($storage, $ids, $field): void {
      $out = fopen('php://output', 'w');
      if ($out === FALSE) {
        return;
      }
      fputcsv($out, ['sku', 'cost', 'currency'], ',', '"', '\\');
      foreach (array_chunk($ids, 100) as $chunk) {
        foreach ($storage->loadMultiple($chunk) as $variation) {
          if (!$variation instanceof ProductVariationInterface || (string) $variation->getSku() === '') {
            continue;
          }
          $item = $field !== '' && $variation->hasField($field) && !$variation->get($field)->isEmpty() ? $variation->get($field)->first()->getValue() : [];
          $cost = (string) ($item['number'] ?? $item['value'] ?? '');
          fputcsv($out, array_map(static fn (string $cell): string => ExportController::cell($cell), [(string) $variation->getSku(), $cost, (string) $variation->getPrice()?->getCurrencyCode()]), ',', '"', '\\');
        }
        $storage->resetCache($chunk);
      }
      fclose($out);
    }, 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="decionis-costs.csv"', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
  }

}
