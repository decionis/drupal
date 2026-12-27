<?php

declare(strict_types=1);

namespace Drupal\decionis\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Url;
use Drupal\decionis\Report\Protection;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A weighted setup checklist with a concrete next step for every missing check.
 */
final class ChecklistController implements ContainerInjectionInterface {

  use StringTranslationTrait;

  public function __construct(
    private readonly Protection $protection,
    TranslationInterface $translation,
  ) {
    $this->setStringTranslation($translation);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get(Protection::class), $container->get('string_translation'));
  }

  /**
   * A status in words, tinted; the word carries the meaning, not the colour.
   */
  private static function pill(mixed $text, string $tone): array {
    return ['#type' => 'html_tag', '#tag' => 'span', '#attributes' => ['class' => ['decionis-pill', 'decionis-pill--' . $tone]], '#value' => (string) $text];
  }

  /**
   * Renders the score and the seven checks.
   */
  public function view(): array {
    $report = $this->protection->read();
    // Gaps first, the largest first; done checks next; what does not apply last.
    $checks = $report['checks'];
    uasort($checks, static fn (array $a, array $b): int => [!$a['applies'], $a['points'] === $a['weight'], $a['points'] - $a['weight']] <=> [!$b['applies'], $b['points'] === $b['weight'], $b['points'] - $b['weight']]);
    $steps = [
      'connected' => $this->t('Connect this site'),
      'hooks' => $this->t('Check the store hooks in Sandbox'),
      'costs' => $this->t('Import costs'),
      'limits' => $this->t('Review and publish limits'),
      'enforced' => $this->t('Choose an action to enforce'),
      'custody' => $this->t('Open the AgentSafe preview'),
      'outside' => $this->t('Set up refund notifications'),
    ];
    $rows = [];
    foreach ($checks as $key => $check) {
      if (!$check['applies']) {
        $rows[] = [$check['label'], ['data' => self::pill($this->t('Not applicable'), 'none')], '—', ['data' => $this->t('Applies only to stores with a Fincra payment gateway, so it does not count toward the score.'), 'class' => ['priority-medium']], ''];
        continue;
      }
      $done = $check['points'] === $check['weight'];
      $fix = ['#type' => 'link', '#title' => $steps[$key] ?? $this->t('Fix this<span class="visually-hidden">: @check</span>', ['@check' => $check['label']]), '#url' => Url::fromRoute($check['route'], [], isset($check['fragment']) ? ['fragment' => $check['fragment']] : [])];
      $status = $done ? self::pill($this->t('Done'), 'done') : ($check['points'] > 0 ? self::pill($this->t('Partly'), 'partly') : self::pill($this->t('Not yet'), 'todo'));
      $rows[] = [$check['label'], ['data' => $status], $check['points'] . '/' . $check['weight'], ['data' => $check['detail'], 'class' => ['priority-medium']], $done ? '' : ['data' => $fix]];
    }
    return [
      'score' => ['#markup' => '<h2>' . $this->t('Protection score: @score/100', ['@score' => $report['score']]) . '</h2><p>' . $this->t('This score describes local setup. It does not certify the site or authorize any transaction. Cost points use the lower coverage share where catalog and order history exist. Checks that do not apply to this store are left out of the score.') . '</p>'],
      'checks' => ['#type' => 'table', '#header' => [$this->t('Check'), $this->t('Status'), $this->t('Points'), ['data' => $this->t('What counts'), 'class' => ['priority-medium']], $this->t('Next step')], '#rows' => $rows],
      'outside' => ['#type' => 'container', '#attributes' => ['id' => 'outside-refunds'], 'text' => ['#markup' => '<h2>' . $this->t('Make outside refunds visible') . '</h2><p>' . $this->t('Where your payment provider and Commerce payment plugin support refund notifications, configure and test them with a test-mode refund. Decionis Commerce can observe a refund only when the matching Drupal payment records it. A separate Fincra customer payout is not automatically reflected as a Drupal refund. An event that never reaches this site cannot appear in its reports.') . '</p>']],
      '#cache' => ['max-age' => 0],
      '#attached' => ['library' => ['decionis/admin']],
      '#prefix' => '<div class="decionis-page">',
      '#suffix' => '</div>',
    ];
  }

}
