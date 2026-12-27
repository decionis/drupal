<?php

declare(strict_types=1);

namespace Drupal\decionis\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Url;
use Drupal\decionis\Report\Activity;
use Drupal\decionis\Report\Protection;
use Drupal\decionis\Report\Reasons;
use Drupal\decionis\Report\Target;
use Drupal\decionis_commerce\Form\XrayForm;
use Drupal\decionis_commerce\Report\Coverage;
use Drupal\decionis_commerce\Report\Xray;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Printable owner reports and a matching data-only CSV, without customer data.
 */
final class ReportController implements ContainerInjectionInterface {

  use StringTranslationTrait;

  public function __construct(
    private readonly Activity $activity,
    private readonly Protection $protection,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly StateInterface $state,
    private readonly ?Coverage $coverage,
    TranslationInterface $translation,
  ) {
    $this->setStringTranslation($translation);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get(Activity::class),
      $container->get(Protection::class),
      $container->get('module_handler'),
      $container->get('state'),
      $container->get(Coverage::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
      $container->get('string_translation'),
    );
  }

  /**
   * Renders one local estimate or the last 90 days of Shadow decisions.
   */
  public function view(string $kind): array {
    $data = $this->data($kind);
    $build = ['#type' => 'container', '#attributes' => ['class' => ['decionis-report', 'decionis-page']], '#cache' => ['max-age' => 0], '#attached' => ['library' => ['decionis/admin']]];
    // The page title names the report; the lede says what it is and for whom.
    $dates = \Drupal::service('date.formatter');
    $store = (string) \Drupal::config('system.site')->get('name');
    $window = $kind === 'xray'
      ? $this->t('Store: @store. Generated @now.', ['@store' => $store, '@now' => $dates->format(time(), 'custom', 'j M Y, H:i')])
      : $this->t('Store: @store. Window: @from to @to. Generated @now.', ['@store' => $store, '@from' => $dates->format(time() - 90 * 86400, 'custom', 'j M Y'), '@to' => $dates->format(time(), 'custom', 'j M Y'), '@now' => $dates->format(time(), 'custom', 'j M Y, H:i')]);
    $build['back'] = ['#type' => 'html_tag', '#tag' => 'p', '#attributes' => ['class' => ['decionis-no-print']], 'link' => ['#type' => 'link', '#title' => $this->t('Back to Decisions'), '#url' => Url::fromRoute('decionis.decisions')]];
    $build['label'] = ['#markup' => '<p class="decionis-lede">' . $this->t('@label', ['@label' => $data['lede']]) . '</p><p>' . $window . '</p>'];
    // Shown by the script, so a page without it never offers a dead button.
    $build['print'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#attributes' => ['class' => ['decionis-no-print']],
      'button' => ['#type' => 'html_tag', '#tag' => 'button', '#value' => $this->t('Print or save as PDF'), '#attributes' => ['type' => 'button', 'class' => ['button'], 'data-decionis-print' => '', 'hidden' => 'hidden']],
      'note' => ['#markup' => ' <span class="decionis-muted">' . $this->t('Amounts stay in their recorded currencies.') . '</span>'],
    ];
    // The refund caveat explains replayed refund totals; show it only when
    // this report contains them.
    if ($kind === 'xray' ? !empty($data['report']['currencies']) : !empty($data['report']['has_replay']) && !empty($data['report']['by_action']['refund_request'])) {
      $build['refund_basis'] = ['#type' => 'item', '#title' => $this->t('Historical refund basis'), '#plain_text' => Activity::REPLAY_CAVEAT];
    }
    $build['links'] = [
      '#theme' => 'item_list',
      '#attributes' => ['class' => ['decionis-links', 'decionis-report-links']],
      '#items' => [
        ['#type' => 'link', '#title' => $this->t('Download report CSV'), '#url' => Url::fromRoute('decionis.report_csv', ['kind' => $kind])],
        ['#type' => 'link', '#title' => $kind === 'xray' ? $this->t('90-day Shadow report') : $this->t('Store X-ray report'), '#url' => Url::fromRoute('decionis.report', ['kind' => $kind === 'xray' ? 'shadow' : 'xray'])],
      ],
    ];
    if ($kind === 'xray') {
      if ($data['report'] === []) {
        $build['empty'] = ['#markup' => '<p>' . $this->t('Run Store X-ray first to produce an estimate.') . '</p>'];
      }
      elseif ($this->moduleHandler->moduleExists('decionis_commerce')) {
        $report = $data['report'];
        foreach ($report['top'] ?? [] as $action => $currencies) {
          foreach ($currencies as $currency => $items) {
            foreach ($items as $index => $item) {
              $report['top'][$action][$currency][$index]['reason'] = Reasons::join([$item['reason']], $action === 'refund_request');
            }
          }
        }
        $build['estimate'] = XrayForm::report($report);
      }
      if ($this->moduleHandler->moduleExists('decionis_commerce')) {
        $build['xray'] = ['#type' => 'link', '#title' => $this->t('Run Store X-ray'), '#url' => Url::fromRoute('decionis_commerce.xray')];
      }
    }
    else {
      $report = $data['report'];
      if ($report['replay'] !== '') {
        $build['replay_window'] = ['#type' => 'item', '#title' => $this->t('Replay scope'), '#plain_text' => $report['replay']];
      }
      $build['headline'] = ['#markup' => '<p>' . $this->t('@reviewed completed Shadow decisions, @pending pending, @outside outside refunds, @uncovered without cost coverage, @ungoverned without a policy check. The window uses the action date for replay and the recorded date for live decisions.', ['@reviewed' => $report['reviewed'], '@pending' => $report['pending'], '@outside' => $report['outside'], '@uncovered' => $report['not_covered'], '@ungoverned' => $report['ungoverned']]) . '</p>'];
      $top = [];
      foreach ($report['top'] as $currency => $items) {
        foreach ($items as $item) {
          $top[] = [Activity::label($item['action'], $item['source']), ['data' => Target::label((string) $item['target_type'], (string) $item['target_id']), 'class' => ['priority-medium']], ['data' => Activity::stake((float) $item['at_stake'], $currency, (string) $item['action']), 'class' => ['decionis-money']], ['data' => Reasons::join($item['reasons'], $item['action'] === 'refund_request' && $item['source'] === 'replay'), 'class' => ['decionis-reason']], ['data' => $item['dossier_id'] === '' || $item['dossier_id'] === NULL ? '' : ['#type' => 'link', '#title' => $item['dossier_id'], '#url' => Url::fromRoute('decionis.decisions', [], ['query' => ['decision' => $item['id']], 'fragment' => 'decision-' . $item['id']])], 'class' => ['priority-low']]];
        }
      }
      $build['top'] = ['#type' => 'table', '#caption' => $this->t('Largest actions the policy would have halted or paused, up to five per currency'), '#header' => [$this->t('Action'), ['data' => $this->t('Order or item'), 'class' => ['priority-medium']], $this->t('At stake'), $this->t('Reason'), ['data' => $this->t('Dossier id'), 'class' => ['priority-low']]], '#rows' => $top, '#empty' => $this->t('No completed Shadow actions were flagged in this window.')];
      $dossiers = [];
      foreach ($report['dossiers'] as $id => $dossier) {
        $dossiers[] = [$id, $dossier, ['data' => ['#type' => 'link', '#title' => $this->t('Verify and download<span class="visually-hidden"> Dossier @id</span>', ['@id' => $dossier]), '#url' => Url::fromRoute('decionis.verify', ['decision' => $id])]]];
      }
      // Evidence for auditors: kept, but folded away and left out of print.
      $build['evidence'] = [
        '#type' => 'details',
        '#title' => $this->formatPlural(count($dossiers), 'Evidence: 1 signed Dossier', 'Evidence: @count signed Dossiers'),
        '#open' => FALSE,
        '#attributes' => ['class' => ['decionis-no-print']],
        'verification' => ['#markup' => '<p>' . $this->t('This assembled report is unsigned. Each decision has its own signed Dossier; verify one before relying on its signature. Download its full JSON and check it with: <code>npx -y @decionis/verify --file dossier.json</code>. The report CSV lists every Dossier id.') . '</p>'],
        'dossiers' => ['#type' => 'table', '#caption' => $this->t('Individual decision evidence'), '#header' => [$this->t('Log id'), $this->t('Dossier id'), $this->t('Verification')], '#rows' => $dossiers, '#empty' => $this->t('No Dossier ids in this window.')],
      ];
    }
    $rows = [];
    foreach ($data['report']['by_action'] ?? [] as $action => $currencies) {
      foreach ($currencies as $currency => $line) {
        $rows[] = [Activity::LABELS[$action] ?? $action, $currency, $line['count'], ['data' => Activity::money((float) $line['covered'], $currency), 'class' => ['decionis-money']], ['data' => Activity::stake((float) ($line['held'] ?? $line['value']), $currency, (string) $action), 'class' => ['decionis-money']]];
      }
    }
    $build['actions'] = $rows === [] ? [] : ['#type' => 'table', '#caption' => $this->t('Per-action totals'), '#header' => [$this->t('Action'), ['data' => $this->t('Currency'), 'class' => ['priority-medium']], $this->t('Reviewed'), ['data' => $this->t('Reviewed value'), 'class' => ['priority-medium']], $this->t('Halted or paused value')], '#rows' => $rows];
    $build['coverage'] = ['#type' => 'item', '#title' => $this->t('Current cost coverage'), '#plain_text' => Protection::coverageText($data['protection']['coverage'])];
    $build['score'] = ['#type' => 'item', '#title' => $this->t('Protection score'), '#plain_text' => $data['protection']['score'] . '/100'];
    return $build;
  }

  /**
   * The page title for each report kind.
   */
  public function title(string $kind): string {
    return (string) ($kind === 'xray' ? $this->t('Store X-ray report') : $this->t('90-day Shadow report'));
  }

  /**
   * CSV of the same totals, top references, evidence ids, coverage, and score.
   */
  public function csv(string $kind): StreamedResponse {
    $data = $this->data($kind);
    return new StreamedResponse(static function () use ($kind, $data): void {
      $out = fopen('php://output', 'w');
      if ($out === FALSE) {
        return;
      }
      $write = static function (array $row) use ($out): void {
        fputcsv($out, array_map(static fn ($cell): string => ExportController::cell((string) $cell), $row), ',', '"', '\\');
      };
      $write(['section', 'action', 'currency', 'reference', 'metric', 'value', 'reason', 'dossier_id']);
      $write(['report', '', '', '', 'label', $data['label'], '', '']);
      $write(['report', '', '', '', 'refund_replay_basis', Activity::REPLAY_CAVEAT, '', '']);
      if (!empty($data['report']['replay'])) {
        $write(['report', '', '', '', 'replay_scope', $data['report']['replay'], '', '']);
      }
      foreach (['reviewed', 'pending', 'outside', 'not_covered', 'ungoverned'] as $metric) {
        if (isset($data['report'][$metric])) {
          $write(['headline', '', '', '', $metric, $data['report'][$metric], '', '']);
        }
      }
      foreach ($data['report']['currencies'] ?? [] as $currency => $line) {
        foreach ($line as $metric => $value) {
          if (is_scalar($value)) {
            $write(['headline', '', $currency, '', $metric, $value, '', '']);
          }
        }
      }
      foreach ($data['report']['by_action'] ?? [] as $action => $currencies) {
        foreach ($currencies as $currency => $line) {
          foreach (array_filter($line, 'is_scalar') as $metric => $value) {
            $write(['action', $action, $currency, '', $metric, $value, '', '']);
          }
        }
      }
      if ($kind === 'xray') {
        foreach ($data['report']['top'] ?? [] as $action => $currencies) {
          foreach ($currencies as $currency => $items) {
            foreach ($items as $item) {
              $write(['top', $action, $currency, $item['id'], 'at_stake', $item['amount'], Reasons::join([$item['reason']], $action === 'refund_request'), '']);
            }
          }
        }
      }
      else {
        foreach ($data['report']['top'] as $currency => $items) {
          foreach ($items as $item) {
            $write(['top', $item['action'], $currency, $item['target_type'] . ':' . $item['target_id'], 'at_stake', $item['at_stake'], Reasons::join($item['reasons'], $item['action'] === 'refund_request' && $item['source'] === 'replay'), $item['dossier_id']]);
          }
        }
        foreach ($data['report']['dossiers'] as $id => $dossier) {
          $write(['evidence', '', '', $id, 'verify with npx -y @decionis/verify --file dossier.json', '', '', $dossier]);
        }
      }
      foreach (['variations', 'order_lines'] as $name) {
        foreach ($data['protection']['coverage'][$name] as $metric => $value) {
          $write(['coverage', $name, '', '', $metric, $value, '', '']);
        }
      }
      $write(['protection', '', '', '', 'score_out_of_100', $data['protection']['score'], '', '']);
      fclose($out);
    }, 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="decionis-' . $kind . '-report.csv"', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
  }

  /**
   * Reads only safe summaries and references; never customer or coupon fields.
   */
  private function data(string $kind): array {
    $xray = $kind === 'xray';
    $report = $xray ? ($this->moduleHandler->moduleExists('decionis_commerce') ? $this->state->get(Xray::STATE, []) : []) : $this->activity->window(time() - 90 * 86400, 'shadow');
    $report = is_array($report) ? $report : [];
    $coverage = $this->coverage?->totals($xray ? (int) ($report['days'] ?? 90) : 90);
    return [
      'label' => $xray ? 'Store X-ray report: an estimate from your own history, made on this site with suggested limits; nothing left this site, and this report is not signed.' : '90-day Shadow report: what your policy would have done, from individual recorded decisions. Each decision has its own signed Dossier; this summary is not signed.',
      'lede' => $xray ? 'An estimate from your own history, made on this site with suggested limits. Nothing left this site, and this report is not signed.' : 'What your policy would have done, from individual recorded Shadow decisions; enforced decisions are in the Decision log. Each decision has its own signed Dossier; this summary is not signed.',
      'report' => $report,
      'protection' => $this->protection->read($coverage),
    ];
  }

}
