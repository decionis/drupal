<?php

declare(strict_types=1);

namespace Drupal\decionis\Plugin\Menu;

use Drupal\Core\Menu\LocalTaskDefault;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\decionis\Report\Waiting;
use Symfony\Component\HttpFoundation\Request;

/**
 * The Pending approvals tab, with how many held actions need someone.
 */
final class ApprovalsTab extends LocalTaskDefault {

  use StringTranslationTrait;

  /**
   * {@inheritdoc}
   */
  public function getTitle(?Request $request = NULL) {
    $count = \Drupal::service(Waiting::class)->count();
    return (string) ($count > 0
      ? $this->t('Pending approvals (@count)', ['@count' => $count])
      : $this->t('Pending approvals'));
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge() {
    return 0;
  }

}
