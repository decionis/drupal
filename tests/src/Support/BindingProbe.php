<?php

declare(strict_types=1);

namespace Drupal\Tests\decionis\Support;

use Drupal\decionis\Connect\Binding;

/**
 * Supplies a site URL and counts reads of the real connection record.
 */
final class BindingProbe extends Binding {

  /**
   * The site URL reported to connection-binding checks.
   */
  public ?string $url = 'https://shop.example';

  /**
   * Number of binding record reads.
   */
  public int $reads = 0;

  /**
   * {@inheritdoc}
   */
  public function record(): array {
    $this->reads++;
    return parent::record();
  }

  /**
   * {@inheritdoc}
   */
  public function currentUrl(): ?string {
    return $this->url;
  }

}
