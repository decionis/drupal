<?php

declare(strict_types=1);

namespace Drupal\decionis\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\decionis\Connect\Connector;
use Drupal\decionis\Gate\Settings;
use Drupal\decionis\Report\Activity;
use Drupal\decionis\Report\Waiting;

/**
 * Explicit, CSRF-protected disconnect; copied credentials are cleared locally.
 */
final class DisconnectForm extends ConfirmFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'decionis_disconnect';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): mixed {
    return $this->t('Disconnect this site from Decionis Commerce?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): mixed {
    return $this->t('What changes when this site disconnects:');
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attached']['library'][] = 'decionis/admin';
    $form = parent::buildForm($form, $form_state);
    // Name what this store would lose, not only the general rule.
    /** @var \Drupal\decionis\Gate\Settings $settings */
    $settings = \Drupal::service(Settings::class);
    $enforced = [];
    foreach (Activity::LABELS as $action => $label) {
      if ($settings->mode($action) === 'enforce') {
        $enforced[] = $label;
      }
    }
    $waiting = \Drupal::service(Waiting::class)->read();
    $values = [];
    foreach ($waiting['value'] as $currency => $value) {
      if ($value > 0) {
        $values[] = Activity::money($value, (string) $currency);
      }
    }
    $held = $waiting['waiting'] + $waiting['approved'];
    $form['consequences'] = [
      '#theme' => 'item_list',
      '#items' => [
        $enforced === []
          ? $this->t('Every action runs without a policy check and is logged as unchecked. No action is enforced now.')
          : $this->t('Every action runs without a policy check and is logged as unchecked, including the ones you enforce now: @actions.', ['@actions' => implode(', ', $enforced)]),
        $held === 0
          ? $this->t('No approvals are waiting on this connection.')
          : $this->formatPlural($held, 'One approval waiting on this connection (@value) is hidden and cannot be run.', '@count approvals waiting on this connection (@value) are hidden and cannot be run.', ['@value' => implode(', ', $values) ?: $this->t('no amount')]),
        $this->t('The decision log and reports stay on this site.'),
        $this->t('Your settings and limits stay. You can connect again at any time.'),
        $this->t('On a copied site, only this copy’s local connection is cleared; the original site’s credentials are not revoked.'),
      ],
    ];
    $form['actions']['submit']['#button_type'] = 'danger';
    // Filled red: the step that commits, stronger than the outlined link to it.
    $form['actions']['submit']['#attributes']['class'][] = 'decionis-danger';
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('decionis.settings');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): mixed {
    return $this->t('Disconnect this site');
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    try {
      \Drupal::service(Connector::class)->disconnect();
      $this->messenger()->addStatus($this->t('This site is disconnected.'));
      $form_state->setRedirect('decionis.settings');
    }
    catch (\Throwable) {
      $this->messenger()->addError($this->t('Decionis Commerce could not be reached, so this site is still connected. Try again shortly. Nothing on this site has changed.'));
    }
  }

  /**
   * Shared copied-site banner, with explicit reconnect and disconnect links.
   */
  public static function copyNotice(): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['messages', 'messages--warning']],
      'heading' => ['#markup' => '<h2 class="visually-hidden">' . t('Warning message') . '</h2>'],
      'message' => ['#markup' => '<p>' . t('This looks like a copy of a connected site. Actions run in Shadow; reconnect or disconnect this copy.') . '</p>'],
      'reconnect' => ['#type' => 'link', '#title' => t('Reconnect this copy'), '#url' => Url::fromRoute('decionis.connect')],
      'disconnect' => ['#type' => 'link', '#title' => t('Disconnect this copy'), '#url' => Url::fromRoute('decionis.disconnect')],
    ];
  }

}
