<?php

declare(strict_types=1);

namespace Drupal\decionis\Report;

use Drupal\Core\Database\Connection;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\decionis\Gate\Settings;

/**
 * Whether Decionis Commerce is answering this site, from local records only.
 *
 * Reads the decision log and the background status check. It never calls the
 * service, so an admin page cannot be slowed by an outage it reports.
 */
final class Health {

  use StringTranslationTrait;

  /**
   * State key: when the last background status check failed.
   */
  public const FAILED = 'decionis.status_failed';

  /**
   * State key: the last call this site made, and whether it was answered.
   */
  public const LAST = 'decionis.last_call';

  /**
   * Reason codes that mean the service did not give a usable answer.
   */
  public const SERVICE = [
    'GATE_ERROR',
    'UPSTREAM_UNAVAILABLE',
    'UPSTREAM_UNREACHABLE',
    'AUTHENTICATION_FAILED',
    'AUTHORIZATION_FAILED',
    'RATE_LIMITED',
    'REQUEST_REJECTED',
    'RESPONSE_TOO_LARGE',
    'EVALUATION_MODE_UNCONFIRMED',
    'EVALUATION_RESPONSE_MALFORMED',
    'EVALUATION_POLICY_VERSION_MISMATCH',
  ];

  public function __construct(
    private readonly Settings $settings,
    private readonly StateInterface $state,
    private readonly Connection $database,
    private readonly DateFormatterInterface $dates,
  ) {}

  /**
   * The connection state as a level and one sentence.
   *
   * @return array{level: string, text: string}
   *   Level is 'off', 'ok', 'waiting' or 'warning'.
   */
  public function read(): array {
    if (!$this->settings->connected()) {
      return ['level' => 'off', 'text' => (string) $this->t('Not connected. Actions run without a policy check.')];
    }
    // The first block of the workspace id is enough to tell workspaces apart.
    $org = strtok((string) $this->settings->get('org_id'), '-') ?: (string) $this->settings->get('org_id');
    $answered = $this->latest(FALSE);
    $failed = $this->latest(TRUE);
    $pending = $this->pending();
    $queued = $pending > 0 ? ' ' . $this->formatPlural($pending, 'One check is queued and runs on cron.', '@count checks are queued and run on cron.') : '';
    if ($failed !== NULL && ($answered === NULL || $failed['created'] > $answered['created'])) {
      return ['level' => 'warning', 'text' => $this->t('Connected to your Decionis Commerce workspace (@org), but Decionis Commerce did not answer the last check, at @when. @reason Shadow actions ran without a check; enforced actions followed their “If Decionis Commerce cannot answer” setting.', ['@org' => $org, '@when' => $this->when($failed['created']), '@reason' => Reasons::text($failed['reason'])]) . $queued];
    }
    $last = $this->state->get(self::LAST);
    if (is_array($last) && ($last['ok'] ?? TRUE) === FALSE && (int) ($last['at'] ?? 0) > (int) ($answered['created'] ?? 0)) {
      $call = match ($last['call'] ?? '') {
        'approval' => $this->t('approval request'),
        'verify' => $this->t('Dossier check'),
        'publish' => $this->t('limits publication'),
        default => $this->t('status check'),
      };
      return ['level' => 'warning', 'text' => $this->t('Connected to your Decionis Commerce workspace (@org), but Decionis Commerce did not answer this site’s last @call (@when). Choose Check connection now on the Settings page to try again.', ['@org' => $org, '@call' => $call, '@when' => $this->when((int) $last['at'])]) . $queued];
    }
    $status = (int) $this->state->get(self::FAILED, 0);
    if ($status > 0) {
      return ['level' => 'warning', 'text' => $this->t('Connected to your Decionis Commerce workspace (@org), but the last status check could not reach Decionis Commerce (@when). The plan and safe mode shown here may be out of date.', ['@org' => $org, '@when' => $this->when($status)]) . $queued];
    }
    if ($answered === NULL) {
      return ['level' => 'waiting', 'text' => $this->t('Connected to your Decionis Commerce workspace (@org). No action has been checked yet.', ['@org' => $org]) . $queued];
    }
    return ['level' => 'ok', 'text' => $this->t('Connected to your Decionis Commerce workspace (@org). Last answer from Decionis Commerce: @when.', ['@org' => $org, '@when' => $this->when($answered['created'])]) . $queued];
  }

  /**
   * Records whether a call to Decionis Commerce was answered.
   *
   * @param string $call
   *   One of 'status', 'approval', 'verify' or 'publish'.
   * @param bool $ok
   *   FALSE when the service could not be reached or gave no usable answer.
   */
  public static function record(string $call, bool $ok): void {
    \Drupal::state()->set(self::LAST, ['call' => $call, 'ok' => $ok, 'at' => time()]);
  }

  /**
   * When the last background status check failed, or NULL.
   */
  public function statusFailedAt(): ?int {
    $failed = (int) $this->state->get(self::FAILED, 0);
    return $failed > 0 ? $failed : NULL;
  }

  /**
   * A timestamp in the viewer's time zone.
   */
  public function when(int $time): string {
    return $this->dates->format($time, 'custom', 'j M Y, H:i');
  }

  /**
   * The newest live decision that was, or was not, a service failure.
   *
   * @return array{created: int, reason: string}|null
   *   The decision time and first reason, or NULL when there is none.
   */
  private function latest(bool $failure): ?array {
    $query = $this->database->select('decionis_decision', 'd')
      ->fields('d', ['created', 'reasons'])
      ->condition('source', 'live')
      ->orderBy('created', 'DESC')
      ->orderBy('id', 'DESC')
      ->range(0, 1);
    if ($failure) {
      $query->condition('effect', ['ungoverned', 'failed_closed'], 'IN');
      $any = $query->orConditionGroup();
      foreach (self::SERVICE as $code) {
        $any->condition('reasons', '%' . $this->database->escapeLike('"' . $code . '"') . '%', 'LIKE');
      }
      $query->condition($any);
    }
    else {
      $query->condition('verdict', ['ALLOW', 'BLOCK', 'ESCALATE', 'HOLD'], 'IN');
    }
    $row = $query->execute()->fetchAssoc();
    if (!is_array($row)) {
      return NULL;
    }
    $codes = json_decode((string) $row['reasons'], TRUE);
    $reason = is_array($codes) ? (string) (array_values(array_intersect($codes, self::SERVICE))[0] ?? ($codes[0] ?? '')) : '';
    return ['created' => (int) $row['created'], 'reason' => $reason];
  }

  /**
   * Live checks still waiting for an answer.
   */
  private function pending(): int {
    return (int) $this->database->select('decionis_decision', 'd')
      ->condition('effect', ['pending', 'evaluating'], 'IN')
      ->countQuery()
      ->execute()
      ->fetchField();
  }

}
