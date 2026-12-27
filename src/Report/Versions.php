<?php

declare(strict_types=1);

namespace Drupal\decionis\Report;

use Drupal\Core\Database\Connection;
use Drupal\decionis\Gate\Settings;

/**
 * Policy versions that have answered this workspace, newest first.
 *
 * The service has no list of published versions, so the settings page offers
 * the versions recorded on signed decisions from the connected workspace.
 */
final class Versions {

  public function __construct(
    private readonly Settings $settings,
    private readonly Connection $database,
  ) {}

  /**
   * Returns version => time it last answered.
   *
   * @return array<string, int>
   *   At most $limit versions, the most recently used first.
   */
  public function recent(int $limit = 10): array {
    $org = (string) $this->settings->get('org_id');
    if ($org === '') {
      return [];
    }
    $query = $this->database->select('decionis_decision', 'd');
    $query->addField('d', 'policy_version');
    $query->addExpression('MAX(d.created)', 'last');
    $query->condition('d.org_id', $org)
      ->isNotNull('d.dossier_id')
      ->isNotNull('d.policy_version')
      ->condition('d.policy_version', '', '<>')
      ->groupBy('d.policy_version')
      ->orderBy('last', 'DESC')
      ->range(0, $limit);
    $versions = [];
    foreach ($query->execute() as $row) {
      $versions[(string) $row->policy_version] = (int) $row->last;
    }
    return $versions;
  }

}
