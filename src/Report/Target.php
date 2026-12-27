<?php

declare(strict_types=1);

namespace Drupal\decionis\Report;

use Drupal\Core\Entity\EntityInterface;

/**
 * Names the thing an action changed, as a merchant knows it.
 *
 * Decisions store an entity type and id; merchants know an order number, a
 * product title or a SKU. The raw reference stays in the CSV and the Dossier.
 */
final class Target {

  /**
   * A readable name, or the stored reference when the entity is gone.
   */
  public static function label(string $type, string $id): string {
    $entity = self::load($type, $id);
    if ($entity !== NULL) {
      return self::name($entity);
    }
    // Gone, or never on this site: still name its kind, not its machine name.
    $manager = \Drupal::entityTypeManager();
    if ($type !== '' && $manager->hasDefinition($type)) {
      return trim($manager->getDefinition($type)->getLabel() . ' ' . $id);
    }
    return trim($type . ' ' . $id);
  }

  /**
   * A link to the entity's page when the viewer may open it, else its name.
   */
  public static function link(string $type, string $id): array {
    $entity = self::load($type, $id);
    if ($entity === NULL) {
      return ['#plain_text' => self::label($type, $id)];
    }
    $name = self::name($entity);
    // A payment's own page is its order's payment tab.
    $page = $type === 'commerce_payment' && method_exists($entity, 'getOrder') ? $entity->getOrder() : $entity;
    if ($page instanceof EntityInterface && $page->hasLinkTemplate('canonical') && $page->access('view')) {
      return ['#type' => 'link', '#title' => $name, '#url' => $page->toUrl()];
    }
    return ['#plain_text' => $name];
  }

  /**
   * Loads the entity, or NULL when its type or record no longer exists.
   */
  private static function load(string $type, string $id): ?EntityInterface {
    $manager = \Drupal::entityTypeManager();
    if ($type === '' || $id === '' || !$manager->hasDefinition($type)) {
      return NULL;
    }
    return $manager->getStorage($type)->load($id);
  }

  /**
   * Order number, payment's order, or product title with its SKU.
   */
  private static function name(EntityInterface $entity): string {
    if (method_exists($entity, 'getOrderNumber')) {
      return (string) t('Order @number', ['@number' => $entity->getOrderNumber() ?: $entity->id()]);
    }
    if ($entity->getEntityTypeId() === 'commerce_payment' && method_exists($entity, 'getOrder') && $entity->getOrder() !== NULL) {
      $order = $entity->getOrder();
      return (string) t('Payment on order @number', ['@number' => $order->getOrderNumber() ?: $order->id()]);
    }
    $label = (string) $entity->label();
    if (method_exists($entity, 'getSku') && $entity->getSku() !== '' && $entity->getSku() !== NULL && !str_contains($label, (string) $entity->getSku())) {
      return (string) t('@label (SKU @sku)', ['@label' => $label, '@sku' => $entity->getSku()]);
    }
    return $label !== '' ? $label : $entity->getEntityType()->getLabel() . ' ' . $entity->id();
  }

}
