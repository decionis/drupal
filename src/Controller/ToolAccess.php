<?php

declare(strict_types=1);

namespace Drupal\decionis\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Controller\ControllerBase;
use Drupal\decionis\Report\Enforcement;

/**
 * Keeps optional Commerce tools off sites without the integration enabled.
 */
final class ToolAccess extends ControllerBase {

  /**
   * Route permissions are checked separately from this module prerequisite.
   */
  public function commerce(): AccessResult {
    return AccessResult::allowedIf($this->moduleHandler()->moduleExists('decionis_commerce'))->addCacheTags(['config:core.extension']);
  }

  /**
   * The AgentSafe preview moves a Fincra key, so it needs a Fincra gateway.
   */
  public function fincra(): AccessResult {
    return AccessResult::allowedIf($this->moduleHandler()->moduleExists('decionis_commerce') && Enforcement::fincraEnabled())->addCacheTags(['config:core.extension', 'config:commerce_payment_gateway_list']);
  }

}
