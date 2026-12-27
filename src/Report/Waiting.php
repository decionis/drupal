<?php

declare(strict_types=1);

namespace Drupal\decionis\Report;

use Drupal\Core\Database\Connection;
use Drupal\decionis\Gate\Settings;

/**
 * Held actions on this connection that still need someone.
 *
 * Read by the Decisions status block and the Pending approvals tab, so a
 * paused action is visible wherever the owner looks.
 */
final class Waiting {

  public function __construct(
    private readonly Settings $settings,
    private readonly Connection $database,
  ) {}

  /**
   * Counts waiting and approved holds, and their value per currency.
   *
   * @return array{waiting: int, approved: int, value: array<string, float>}
   *   Holds of the current connection only; copied or older ones are hidden.
   */
  public function read(): array {
    $identity = $this->settings->connectionIdentity();
    $result = ['waiting' => 0, 'approved' => 0, 'value' => []];
    if ($identity === NULL) {
      return $result;
    }
    $query = $this->database->select('decionis_hold', 'h')
      ->condition('h.connection_id', $identity)
      ->condition('h.state', ['pending', 'approved'], 'IN')
      ->fields('h', ['state', 'currency']);
    $query->addExpression('COUNT(*)', 'total');
    $query->addExpression('SUM(COALESCE(h.at_stake, 0))', 'value');
    $query->groupBy('h.state')->groupBy('h.currency');
    foreach ($query->execute() as $row) {
      $result[$row->state === 'approved' ? 'approved' : 'waiting'] += (int) $row->total;
      $currency = (string) $row->currency;
      $result['value'][$currency] = ($result['value'][$currency] ?? 0.0) + (float) $row->value;
    }
    return $result;
  }

  /**
   * Holds that need a person: waiting for an approver or ready to run.
   */
  public function count(): int {
    $read = $this->read();
    return $read['waiting'] + $read['approved'];
  }

}
