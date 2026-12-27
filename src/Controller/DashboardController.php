<?php

declare(strict_types=1);

namespace Drupal\decionis\Controller;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\HtmlCommand;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\decionis\Entity\Decision;
use Drupal\decionis\Entity\Hold;
use Drupal\decionis\Form\DisconnectForm;
use Drupal\decionis\Form\LogFilterForm;
use Drupal\decionis\Gate\SafeMode;
use Drupal\decionis\Gate\Settings;
use Drupal\decionis\Report\Activity;
use Drupal\decionis\Report\Evidence;
use Drupal\decionis\Report\Enforcement;
use Drupal\decionis\Report\Health;
use Drupal\decionis\Report\Plan;
use Drupal\decionis\Report\Reasons;
use Drupal\decionis\Report\Summary;
use Drupal\decionis\Report\Target;
use Drupal\decionis\Report\Waiting;
use Drupal\decionis\Report\Wording;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The Decisions dashboard.
 *
 * Reviewed actions, value covered, and what would have paused for approval or
 * halted, each linked to its Dossier.
 */
final class DashboardController extends ControllerBase {

  public function __construct(
    private readonly Summary $summary,
    private readonly Settings $settings,
    private readonly Plan $plan,
    private readonly Activity $activity,
    private readonly Evidence $evidence,
    private readonly Health $health,
    private readonly Waiting $waiting,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get(Summary::class), $container->get(Settings::class), $container->get(Plan::class), $container->get(Activity::class), $container->get(Evidence::class), $container->get(Health::class), $container->get(Waiting::class));
  }

  /**
   * Renders the Decisions dashboard.
   *
   * Status first, then the largest catch, one protection table with its
   * controls, and the log. Each fact appears once.
   */
  public function view(): array {
    $filters = LogFilterForm::current();
    if (isset($filters['decision'])) {
      return $this->single($filters['decision']);
    }
    $totals = $this->summary->totals(time() - 90 * 86400);
    $activity = $this->activity->window(time() - 90 * 86400);
    $build = [];
    if ($this->settings->copied()) {
      $build['copy'] = DisconnectForm::copyNotice();
    }
    $build['status'] = $this->status();
    foreach (array_keys($activity['top']) as $currency) {
      $build['catch_' . $currency] = $this->largestCatch($activity['by_action'], (string) $currency);
    }
    $build['protection_heading'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Protection by action')];
    $build['enforcement'] = $this->enforcement($activity);
    // The counts the protection table cannot show, in one sentence; before
    // any decision, where to start instead.
    $build['window'] = ['#type' => 'html_tag', '#tag' => 'p', '#value' => $this->window($totals)];
    // Only what the tabs above do not already offer.
    $links = [];
    $links[] = ['#type' => 'link', '#title' => $this->t('Shadow report'), '#url' => Url::fromRoute('decionis.report', ['kind' => 'shadow'])];
    $links[] = ['#type' => 'link', '#title' => $this->t('Export CSV'), '#url' => Url::fromRoute('decionis.export')];
    if ($this->moduleHandler()->moduleExists('help')) {
      $links[] = ['#type' => 'link', '#title' => $this->t('Help'), '#url' => Url::fromRoute('help.page', ['name' => 'decionis'])];
    }
    $build['links'] = ['#theme' => 'item_list', '#items' => $links, '#attributes' => ['class' => ['decionis-links']]];
    if ($activity['replay'] !== '' || $activity['has_replay']) {
      $build['basis'] = ['#type' => 'details', '#title' => $this->t('About these numbers'), '#open' => FALSE];
      if ($activity['replay'] !== '') {
        $build['basis']['replay_window'] = ['#type' => 'item', '#title' => $this->t('Replay scope'), '#plain_text' => $activity['replay']];
      }
      if ($activity['has_replay']) {
        $build['basis']['refund_basis'] = ['#type' => 'item', '#title' => $this->t('Historical refund basis'), '#plain_text' => Activity::REPLAY_CAVEAT];
      }
    }
    $build['log_heading'] = ['#type' => 'html_tag', '#tag' => 'h2', '#attributes' => ['id' => 'decionis-log', 'tabindex' => '-1'], '#value' => $this->t('Decision log')];
    $build['filter'] = $this->formBuilder()->getForm(LogFilterForm::class);
    $build['recent'] = $this->recent();
    $build['pager'] = ['#type' => 'pager'];
    $build['#cache']['max-age'] = 0;
    $build['#attached']['library'][] = 'core/drupal.ajax';
    $build['#attached']['library'][] = 'decionis/admin';
    $build['#prefix'] = '<div class="decionis-page">';
    $build['#suffix'] = '</div>';
    return $build;
  }

  /**
   * The counts the protection table cannot show, leaving out the zeros.
   */
  private function window(array $totals): string {
    $parts = [];
    foreach ([
      'reviewed' => ['1 reviewed', '@count reviewed'],
      'pending' => ['1 waiting for a policy check', '@count waiting for a policy check'],
      'ungoverned' => ['1 without a policy check', '@count without a policy check'],
      'outside' => ['1 refund made outside Drupal', '@count refunds made outside Drupal'],
      'not_covered' => ['1 without a margin check (no cost data)', '@count without a margin check (no cost data)'],
    ] as $key => [$one, $many]) {
      if ($totals[$key] > 0) {
        $parts[] = (string) $this->formatPlural($totals[$key], $one, $many);
      }
    }
    return $parts === []
      ? (string) $this->t('No decisions yet. Start with Store X-ray to explore your history, then connect for signed decisions.')
      : (string) $this->t('Last 90 days: @parts.', ['@parts' => implode(', ', $parts)]);
  }

  /**
   * Which actions are enforced, in one line.
   */
  private function enforcedSummary(): string {
    $enforced = [];
    foreach (Activity::LABELS as $action => $label) {
      if ($this->settings->mode($action) === 'enforce') {
        $enforced[] = $label;
      }
    }
    if ($enforced === []) {
      return (string) $this->t('Every action is in Shadow: the policy is checked and logged, and nothing is paused or halted.');
    }
    return (string) $this->t('Enforced: @actions (@count of @total actions). The rest are in Shadow.', ['@actions' => implode(', ', $enforced), '@count' => count($enforced), '@total' => count(Activity::LABELS)]);
  }

  /**
   * Held actions that need someone, with a link to them.
   */
  private function waiting(): array {
    $read = $this->waiting->read();
    if ($read['waiting'] + $read['approved'] === 0) {
      return [];
    }
    $values = [];
    foreach ($read['value'] as $currency => $value) {
      if ($value > 0) {
        $values[] = Activity::money($value, $currency);
      }
    }
    $parts = [];
    if ($read['waiting'] > 0) {
      $parts[] = $this->formatPlural($read['waiting'], '1 action is waiting for an approver', '@count actions are waiting for an approver');
    }
    if ($read['approved'] > 0) {
      $parts[] = $this->formatPlural($read['approved'], '1 approved action is ready to run once', '@count approved actions are ready to run once');
    }
    $text = implode('; ', array_map('strval', $parts)) . ($values === [] ? '' : ' (' . implode(', ', $values) . ')') . '.';
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['decionis-waiting']],
      'text' => ['#plain_text' => $text . ' '],
      'link' => ['#type' => 'link', '#title' => $this->t('Review pending approvals'), '#url' => Url::fromRoute('decionis.approvals')],
      '#weight' => -2,
    ];
  }

  /**
   * What needs the owner first, then connection, safe mode and plan.
   *
   * Waiting approvals and the enforced actions are always shown. Connection,
   * safe mode and plan are shown only when they need attention; otherwise
   * they wait in a closed section.
   */
  private function status(): array {
    $health = $this->health->read();
    $warning = $health['level'] === 'warning' || $health['level'] === 'off';
    $safeMode = $this->settings->connected() ? \Drupal::service(SafeMode::class) : NULL;
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => $warning ? ['decionis-status', 'messages', 'messages--warning'] : ['decionis-status']],
      'heading' => $warning ? ['#markup' => '<h2 class="visually-hidden">' . $this->t('Warning message') . '</h2>', '#weight' => -10] : [],
      'waiting' => $this->waiting(),
      'enforced' => ['#type' => 'html_tag', '#tag' => 'p', '#value' => htmlspecialchars($this->enforcedSummary(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')],
    ];
    $lines = [
      'health' => [$warning, ['#type' => 'html_tag', '#tag' => 'p', '#value' => htmlspecialchars($health['text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')]],
      'safe_mode' => $safeMode === NULL ? NULL : [$safeMode->active(), ['#type' => 'html_tag', '#tag' => 'p', '#value' => htmlspecialchars($safeMode->describe(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')]],
      'plan' => [$this->plan->attention(), ['#markup' => '<p>' . $this->plan->notice() . '</p>']],
    ];
    $quiet = [];
    foreach (array_filter($lines) as $key => [$loud, $line]) {
      if ($loud) {
        $build[$key] = $line;
      }
      else {
        $quiet[$key] = $line;
      }
    }
    if ($quiet !== []) {
      $build['more'] = ['#type' => 'details', '#title' => $this->t('Connection, safe mode and plan'), '#open' => FALSE] + $quiet;
    }
    return $build;
  }

  /**
   * The action that flagged the most value in one currency, in words.
   *
   * Ranked by the total, not by one large item, with the sample it rests on
   * and its biggest item, so one outlier does not pick the headline.
   */
  private function largestCatch(array $byAction, string $currency): array {
    $action = '';
    $line = [];
    foreach ($byAction as $candidate => $currencies) {
      $value = (float) ($currencies[$currency]['value'] ?? 0);
      if (($currencies[$currency]['flagged'] ?? 0) > 0 && ($line === [] || $value > (float) $line['value'])) {
        $action = (string) $candidate;
        $line = $currencies[$currency];
      }
    }
    if ($line === [] || !isset($line['largest'])) {
      return [];
    }
    $item = $line['largest'];
    $source = (string) $item['source'];
    $card = [
      '#type' => 'container',
      '#attributes' => ['class' => ['decionis-catch']],
      'title' => ['#markup' => '<h2>' . $this->t('Most value flagged in @currency', ['@currency' => $currency ?: $this->t('actions without a currency')]) . '</h2>'],
      'amount' => ['#type' => 'html_tag', '#tag' => 'p', '#attributes' => ['class' => ['decionis-catch__amount']], '#value' => htmlspecialchars(Activity::label($action, $source) . ': ' . Activity::money((float) $line['value'], $currency), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')],
      'basis' => ['#type' => 'html_tag', '#tag' => 'p', '#value' => htmlspecialchars((string) $this->t('Halted or paused, or would have been: @flagged of @count decisions in the last 90 days.', ['@flagged' => $line['flagged'], '@count' => $line['count']]) . ($line['count'] < 20 ? ' ' . $this->t('A small sample: read it as a hint, not a rate.') : ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')],
    ];
    $largest = $this->t('Largest single item: @amount. @outcome. @why', [
      '@amount' => Activity::money((float) $item['at_stake'], $currency),
      '@outcome' => Wording::outcome((string) $item['verdict'], (string) $item['effect'], (string) $item['mode'], $item['reasons'], Activity::checkout($action, $item['checkout'] ?? NULL, $source)),
      '@why' => Reasons::join($item['reasons'], $action === 'refund_request' && $source === 'replay'),
    ]);
    $card['largest'] = ['#type' => 'html_tag', '#tag' => 'p', '#value' => htmlspecialchars((string) $largest, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')];
    $card['links'] = [
      '#theme' => 'item_list',
      '#attributes' => ['class' => ['decionis-links']],
      '#items' => [
        ['#type' => 'link', '#title' => $this->formatPlural($line['flagged'], 'Show the flagged decision', 'Show the @count flagged decisions'), '#url' => Url::fromRoute('decionis.decisions', [], ['query' => ['action' => $action, 'show' => 'flagged'], 'fragment' => 'decionis-log'])],
        ['#type' => 'link', '#title' => $this->t('Largest item: details and evidence'), '#url' => self::decisionUrl((int) $item['id'])],
      ],
    ];
    if (isset(Activity::LABELS[$action]) && $this->settings->mode($action) !== 'enforce' && $this->unavailable($action) === NULL) {
      $card['enforce'] = ['#type' => 'link', '#title' => $this->t('Start enforcing @action', ['@action' => mb_strtolower(Activity::LABELS[$action])]), '#url' => Url::fromRoute('decionis.enforce', ['action' => $action]), '#attributes' => ['class' => ['button', 'button--primary']]];
    }
    return $card;
  }

  /**
   * Verifies one decision's Dossier offline against the published keys.
   */
  public function verify(int $decision, Request $request): array|AjaxResponse {
    $entry = $this->entry($decision);
    $fetched = TRUE;
    try {
      $result = $this->evidence->verify($entry);
      Health::record('verify', TRUE);
      $text = implode(' ', [
        $result['signature_valid']
          ? (string) $this->t('The signature is valid: this record is the one Decionis Commerce signed, unchanged.')
          : (string) $this->t('The signature could NOT be verified: do not rely on this record until Decionis Commerce support has checked it.'),
        $result['complete']
          ? (string) $this->t('The evidence is complete.')
          : (string) $this->t('Some of the evidence is missing from the record.'),
        (string) $this->t('Signed under workspace policy version @version, with key @key.', ['@version' => $result['policy_version'], '@key' => $result['key_id']]),
      ]);
    }
    catch (\Throwable $error) {
      $fetched = FALSE;
      // A mismatch is an answer; only no answer, or an unreadable one, is not.
      Health::record('verify', !in_array($error->getMessage(), ['DOSSIER_RESPONSE_MALFORMED'], TRUE) && str_starts_with($error->getMessage(), 'DOSSIER_'));
      // Evidence for something else is never an outage, and is never offered
      // as this action's proof; an outage never accuses the record.
      $text = match ($error->getMessage()) {
        'DOSSIER_IDENTITY_MISMATCH', 'DOSSIER_IDENTITY_MISSING' => (string) $this->t('Could not verify this Dossier: the evidence Decionis Commerce returned does NOT match this recorded action. Treat this decision as unverified and contact Decionis Commerce support with its Dossier id.'),
        'DOSSIER_WORKSPACE_MISMATCH' => (string) $this->t('Could not verify this Dossier here: it was recorded under a different workspace from the one this site is connected to now. Verify a downloaded copy offline, or from that workspace.'),
        'DOSSIER_ID_INVALID' => (string) $this->t('Could not verify this Dossier: the Dossier id stored with this decision is not a valid id, so it cannot be looked up. Treat this decision as unverified.'),
        'DOSSIER_RESPONSE_MALFORMED' => (string) $this->t('Could not verify this Dossier: Decionis Commerce returned a response that could not be read. Nothing is known to be wrong with the record. Try again later.'),
        default => (string) $this->t('Could not verify this Dossier: Decionis Commerce could not be reached. Nothing is wrong with the record itself. Try again later; if you saved this Dossier’s JSON earlier, you can check that copy offline.'),
      };
    }
    $build = [
      'summary' => ['#type' => 'html_tag', '#tag' => 'p', '#value' => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')],
      'download' => $fetched ? ['#type' => 'link', '#title' => $this->t('Download full Dossier JSON'), '#url' => Url::fromRoute('decionis.dossier', ['decision' => $decision])] : [],
      'instructions' => $fetched ? [
        '#type' => 'details',
        '#title' => $this->t('For developers: check the file yourself'),
        'command' => ['#markup' => '<p>' . $this->t('With Node.js installed: <code>npx -y @decionis/verify --file dossier.json</code>') . '</p>'],
      ] : [],
      '#cache' => ['max-age' => 0],
    ];
    if ($request->query->get('_wrapper_format') === 'drupal_ajax') {
      $slot = $request->query->get('slot') === 'catch' ? 'catch' : 'recent';
      return (new AjaxResponse())->addCommand(new HtmlCommand('#decionis-proof-' . $slot . '-' . $decision, $build));
    }
    return $build;
  }

  /**
   * Downloads the complete payload, including every signed artifact.
   */
  public function download(int $decision): Response {
    $entry = $this->entry($decision);
    try {
      $record = $this->evidence->record($entry);
      $json = json_encode($record->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT);
    }
    catch (\Throwable) {
      $this->messenger()->addError($this->t('The Dossier for this decision could not be downloaded: Decionis Commerce could not be reached, or its evidence does not match this action. Choose Verify on the decision for details, or try again later.'));
      $response = new RedirectResponse(Url::fromRoute('decionis.decisions', [], ['query' => ['decision' => $decision]])->toString());
      $response->headers->set('Cache-Control', 'no-store');
      return $response;
    }
    return new Response($json, 200, ['Content-Type' => 'application/json', 'Content-Disposition' => 'attachment; filename="dossier.json"', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
  }

  /**
   * Loads one local decision with evidence.
   */
  private function entry(int $decision): Decision {
    $entry = $this->entityTypeManager()->getStorage('decionis_decision')->load($decision);
    if (!$entry instanceof Decision || $entry->value('dossier_id') === '') {
      throw new NotFoundHttpException();
    }
    return $entry;
  }

  /**
   * One decision on its own: the row, then its rule codes and evidence.
   */
  private function single(int $id): array {
    $entry = $this->entityTypeManager()->getStorage('decionis_decision')->load($id);
    $build = [
      '#prefix' => '<div class="decionis-page">',
      '#suffix' => '</div>',
      '#cache' => ['max-age' => 0],
      '#attached' => ['library' => ['core/drupal.ajax', 'decionis/admin']],
      'back' => ['#type' => 'html_tag', '#tag' => 'p', 'link' => ['#type' => 'link', '#title' => $this->t('Back to all decisions'), '#url' => Url::fromRoute('decionis.decisions')]],
    ];
    if (!$entry instanceof Decision) {
      $build['missing'] = ['#type' => 'html_tag', '#tag' => 'p', '#value' => $this->t('This decision is not in the log on this site.')];
      return $build;
    }
    $build['heading'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Decision')];
    $build['recent'] = $this->recent();
    $build['evidence_heading'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Why, and the evidence')];
    $codes = $entry->reasons();
    $why = array_values(array_unique(array_map(static fn (string $code): string => Reasons::text($code), $codes)));
    $build['why'] = $why === []
      ? ['#type' => 'item', '#title' => $this->t('Why'), '#plain_text' => $this->t('No reason was recorded.')]
      : ['#type' => 'item', '#title' => $this->t('Why'), 'list' => ['#theme' => 'item_list', '#items' => $why]];
    $dossier = $entry->value('dossier_id');
    $build['dossier'] = $dossier === ''
      ? ['#type' => 'item', '#title' => $this->t('Signed Dossier'), '#plain_text' => $this->t('None: this decision has no signed evidence (Shadow estimate, replay without a Dossier, or no answer from Decionis Commerce).')]
      : [
        '#type' => 'item',
        '#title' => $this->t('Signed Dossier'),
        'id' => ['#type' => 'html_tag', '#tag' => 'p', '#value' => '<code class="decionis-dossier-id">' . htmlspecialchars($dossier, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>'],
        'proof' => self::proofLinks((int) $entry->id(), $dossier),
      ];
    // The machine record, for support and for developers.
    $build['technical'] = [
      '#type' => 'details',
      '#title' => $this->t('Technical details'),
      'rule' => ['#type' => 'item', '#title' => $this->t('Rule codes'), '#markup' => $codes === [] ? $this->t('None recorded') : '<code>' . htmlspecialchars(implode(', ', $codes), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>'],
      'policy' => $entry->value('policy_version') === '' ? [] : ['#type' => 'item', '#title' => $this->t('Workspace policy version'), '#plain_text' => $entry->value('policy_version')],
    ];
    return $build;
  }

  /**
   * Where one decision is shown.
   */
  private static function decisionUrl(int $id): Url {
    return Url::fromRoute('decionis.decisions', [], ['query' => ['decision' => $id], 'fragment' => 'decision-' . $id]);
  }

  /**
   * Builds the paged decision log, 25 rows at a time.
   */
  private function recent(): array {
    $storage = $this->entityTypeManager()->getStorage('decionis_decision');
    $filters = LogFilterForm::current();
    $labels = [
      'when' => $this->t('When'),
      'action' => $this->t('Action'),
      'target' => $this->t('Order or item'),
      'outcome' => $this->t('Outcome'),
      'reasons' => $this->t('Reasons'),
      'at_stake' => $this->t('At stake'),
      'details' => $this->t('Details'),
    ];
    $header = [
      // Replay keeps each action's own date, so the id is not the order.
      ['data' => $labels['when'], 'field' => 'created', 'specifier' => 'created', 'sort' => 'desc'],
      $labels['action'],
      $labels['target'],
      $labels['outcome'],
      $labels['reasons'],
      ['data' => $labels['at_stake'], 'field' => 'at_stake', 'specifier' => 'at_stake'],
      $labels['details'],
    ];
    $query = $storage->getQuery()->accessCheck(FALSE)->tableSort($header)->sort('id', 'DESC')->pager($filters['per'] ?? 25);
    LogFilterForm::apply($query, $filters);
    $ids = $query->execute();
    $holds = [];
    if ($ids !== []) {
      foreach ($this->entityTypeManager()->getStorage('decionis_hold')->loadByProperties(['log_id' => array_values($ids)]) as $hold) {
        assert($hold instanceof Hold);
        $holds[(int) $hold->get('log_id')->value] = $hold;
      }
    }
    $approvals = Url::fromRoute('decionis.approvals')->access();
    $rows = [];
    foreach ($storage->loadMultiple($ids) as $entry) {
      assert($entry instanceof Decision);
      $id = (int) $entry->id();
      $action = $entry->value('action');
      $label = Activity::label($action, $entry->value('source'));
      $checkout = Activity::checkout($action, $entry->get('checkout')->value, $entry->value('source'));
      $tone = Wording::tone($entry->value('verdict'), $entry->value('effect'), $entry->value('mode'), $checkout);
      $text = Wording::outcome($entry->value('verdict'), $entry->value('effect'), $entry->value('mode'), $entry->reasons(), $checkout);
      $outcome = [
        // Halted and paused stand out in words and in a tint, so a catch is
        // found without reading every row.
        'text' => $tone === ''
          ? ['#plain_text' => $text]
          : ['#type' => 'html_tag', '#tag' => 'span', '#attributes' => ['class' => ['decionis-outcome', 'decionis-outcome--' . $tone]], '#value' => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')],
        'mode' => in_array($entry->value('source'), ['replay', 'webhook'], TRUE)
          ? ['#type' => 'html_tag', '#tag' => 'span', '#attributes' => ['class' => ['decionis-muted']], '#value' => htmlspecialchars(Wording::source($entry->value('source'), $entry->value('mode')), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), '#prefix' => '<br>']
          : self::badge($entry->value('mode')) + ['#prefix' => '<br>'],
      ];
      // A paused action's story ends with what happened to it, not "paused".
      $hold = $holds[$id] ?? NULL;
      if ($hold !== NULL && in_array($hold->value('state'), ['pending', 'approved'], TRUE)) {
        $outcome['hold'] = ['#type' => 'link', '#title' => $hold->value('state') === 'approved' ? $this->t('Approved: run it once') : $this->t('Review approval'), '#url' => Url::fromRoute('decionis.approvals', [], ['fragment' => 'hold-' . $hold->id()]), '#prefix' => '<br>', '#access' => $approvals];
      }
      elseif ($hold !== NULL) {
        $outcome['hold'] = ['#type' => 'html_tag', '#tag' => 'span', '#attributes' => ['class' => ['decionis-then']], '#value' => htmlspecialchars((string) $this->t('Then: @outcome, @when', ['@outcome' => mb_strtolower(Wording::resolved($hold)), '@when' => Wording::when((int) $hold->get('changed')->value)]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), '#prefix' => '<br>'];
      }
      $rows[] = [
        'data' => [
          ['data' => Wording::when((int) $entry->get('created')->value), 'class' => ['decionis-when'], 'data-label' => $labels['when']],
          ['data' => $label, 'data-label' => $labels['action']],
          ['data' => $entry->value('target_id') === '' ? ['#plain_text' => '—'] : Target::link($entry->value('target_type'), $entry->value('target_id')), 'data-label' => $labels['target'], 'class' => $entry->value('target_id') === '' ? ['decionis-empty'] : []],
          ['data' => $outcome, 'data-label' => $labels['outcome']],
          ['data' => $why = Reasons::join($entry->reasons(), $action === 'refund_request' && $entry->value('source') === 'replay'), 'class' => trim($why) === '' ? ['decionis-reason', 'decionis-empty'] : ['decionis-reason'], 'data-label' => $labels['reasons']],
          ['data' => Activity::stake((float) $entry->value('at_stake'), $entry->value('currency'), $action), 'class' => ['decionis-money'], 'data-label' => $labels['at_stake']],
          ['data' => ['#type' => 'link', '#title' => $this->t('Details<span class="visually-hidden"> of this decision</span>'), '#url' => self::decisionUrl($id)], 'data-label' => $labels['details'], 'class' => ['decionis-details']],
        ],
        'id' => 'decision-' . $id,
      ];
    }
    // One decision is already the detail: no Details column, nothing to sort.
    if (isset($filters['decision'])) {
      array_pop($header);
      $header = array_map(static fn ($cell) => is_array($cell) ? $cell['data'] : $cell, $header);
      foreach ($rows as &$row) {
        array_pop($row['data']);
      }
      unset($row);
    }
    return [
      '#type' => 'table',
      '#caption' => isset($filters['decision']) ? NULL : (array_diff_key($filters, ['per' => TRUE]) === [] ? $this->t('Newest first. Change the order with Sort above, or the When and At stake headings.') : $this->t('Filtered. Change the order with Sort above, or the When and At stake headings.')),
      '#header' => $header,
      '#rows' => $rows,
      '#attributes' => ['class' => ['decionis-stack', 'decionis-log']],
      '#empty' => $filters === [] ? $this->t('No actions have been logged yet. Connect to Decionis Commerce, or run Store X-ray to estimate from your history.') : $this->t('No decisions match these filters.'),
    ];
  }

  /**
   * Gives every supported action its forecast and its one control.
   */
  private function enforcement(array $activity): array {
    $rows = [];
    $fincra = Enforcement::fincraOnly();
    $connected = $this->settings->connected();
    $labels = ['action' => $this->t('Action'), 'mode' => $this->t('Mode'), 'forecast' => $this->t('Last 90 days'), 'control' => $this->t('Control')];
    $actions = Activity::LABELS;
    // Enforced actions first: they are the ones that can stop staff.
    uksort($actions, fn (string $a, string $b): int => ($this->settings->mode($b) === 'enforce') <=> ($this->settings->mode($a) === 'enforce'));
    foreach ($actions as $action => $label) {
      $mode = $this->settings->mode($action);
      $note = $action === 'refund_request' && $fincra ? ' ' . $this->t('Fincra has no ordinary refund operation in Drupal. Other refund requests require a separate customer payout outside Drupal, which is not automatically reflected as a refund. Start with orders, prices or promotions.') : '';
      $row = [
        ['data' => $label, 'data-label' => $labels['action']],
        ['data' => self::badge($mode), 'data-label' => $labels['mode']],
        [
          'data' => [
            'text' => ['#plain_text' => Enforcement::impact($activity['by_action'][$action] ?? [], $action) . $note . ' '],
            // The one place an action filters the log: said, not implied.
            'log' => isset($activity['by_action'][$action]) ? ['#type' => 'link', '#title' => $this->t('Show these decisions<span class="visually-hidden">: @action</span>', ['@action' => mb_strtolower($label)]), '#url' => Url::fromRoute('decionis.decisions', [], ['query' => ['action' => $action], 'fragment' => 'decionis-log'])] : [],
          ],
          'data-label' => $labels['forecast'],
        ],
      ];
      if ($connected) {
        $row[] = ['data' => $this->control($action, $label, $mode), 'data-label' => $labels['control']];
      }
      $rows[] = ['data' => $row, 'class' => $mode === 'enforce' ? ['decionis-enforced'] : []];
    }
    $header = [$labels['action'], $labels['mode'], $labels['forecast']];
    if ($connected) {
      $header[] = $labels['control'];
    }
    $build = ['#type' => 'table', '#caption' => $this->t('Forecast from completed decisions in the last 90 days under the current workspace policy: an estimate, not a guarantee.'), '#header' => $header, '#rows' => $rows, '#attributes' => ['class' => ['decionis-stack', 'decionis-protection']]];
    if (!$connected) {
      return [
        'table' => $build,
        'connect' => ['#type' => 'link', '#title' => $this->t('Connect to start enforcing'), '#url' => Url::fromRoute('decionis.connect'), '#attributes' => ['class' => ['button']], '#access' => $this->currentUser()->hasPermission('administer decionis')],
      ];
    }
    return $build;
  }

  /**
   * A mode as a text badge: filled for Enforce, outlined for Shadow.
   */
  public static function badge(string $mode): array {
    return ['#type' => 'html_tag', '#tag' => 'span', '#attributes' => ['class' => ['decionis-mode', 'decionis-mode--' . ($mode === 'enforce' ? 'enforce' : 'shadow')]], '#value' => htmlspecialchars(Wording::mode($mode), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')];
  }

  /**
   * Start enforcing, return to Shadow, or why neither is available.
   */
  private function control(string $action, string $label, string $mode): array {
    if ($mode === 'enforce') {
      return $this->currentUser()->hasPermission('administer decionis')
        ? ['#type' => 'link', '#title' => $this->t('Return to Shadow<span class="visually-hidden"> for @action</span>', ['@action' => mb_strtolower($label)]), '#url' => Url::fromRoute('decionis.shadow', ['action' => $action])]
        : ['#plain_text' => $this->t('Enforced')];
    }
    $reason = $this->unavailable($action);
    if ($reason !== NULL) {
      return ['#type' => 'html_tag', '#tag' => 'span', '#attributes' => ['class' => ['decionis-muted']], '#value' => htmlspecialchars($reason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')];
    }
    return ['#type' => 'link', '#title' => $this->t('Start enforcing<span class="visually-hidden"> @action</span>', ['@action' => mb_strtolower($label)]), '#url' => Url::fromRoute('decionis.enforce', ['action' => $action])];
  }

  /**
   * Why enforcement cannot start for an action, or NULL when it can.
   */
  private function unavailable(string $action): ?string {
    if (!$this->settings->connected()) {
      return (string) $this->t('Connect first');
    }
    if (!$this->currentUser()->hasPermission('administer decionis')) {
      return (string) $this->t('Needs an administrator');
    }
    if ($action === 'refund_request' && Enforcement::fincraOnly()) {
      return (string) $this->t('Not available with Fincra');
    }
    if (!$this->settings->enforcementAllowed() && !$this->settings->trialAvailable()) {
      return (string) $this->t('Needs a trial or plan');
    }
    return NULL;
  }

  /**
   * A progressive AJAX control with an ordinary verification page fallback.
   */
  private static function proofLinks(int $id, string $dossier, string $slot = 'recent'): array {
    return [
      'verify' => ['#type' => 'link', '#title' => t('Verify the signature<span class="visually-hidden"> of Dossier @id</span>', ['@id' => $dossier]), '#url' => Url::fromRoute('decionis.verify', ['decision' => $id], ['query' => ['slot' => $slot]]), '#attributes' => ['class' => ['use-ajax']], '#suffix' => ' · '],
      'download' => ['#type' => 'link', '#title' => t('Download the Dossier (JSON)<span class="visually-hidden"> @id</span>', ['@id' => $dossier]), '#url' => Url::fromRoute('decionis.dossier', ['decision' => $id])],
      'result' => ['#type' => 'container', '#attributes' => ['id' => 'decionis-proof-' . $slot . '-' . $id, 'role' => 'status', 'aria-live' => 'polite']],
    ];
  }

}
