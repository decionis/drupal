<?php

declare(strict_types=1);

namespace Drupal\decionis\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\decionis\Gate\Settings;
use Drupal\decionis\Report\Activity;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Returns one action to Shadow, the undo for "Start enforcing".
 *
 * Going back to Shadow needs no plan or connection: it only stops acting on
 * the policy outcome, so it is always available to an administrator.
 */
final class ShadowForm extends ConfirmFormBase {

  /**
   * Action key being returned to Shadow.
   */
  protected string $action = '';

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'decionis_shadow_action';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): mixed {
    return $this->t('Return @action to Shadow?', ['@action' => mb_strtolower(Activity::LABELS[$this->action] ?? $this->action)]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): mixed {
    return $this->t('Decionis Commerce keeps checking these actions and logging what the policy would do, but nothing is paused or halted. Approvals already waiting stay on the Pending approvals page. You can start enforcing again from the Decisions page.');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('decionis.decisions');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): mixed {
    return $this->t('Return to Shadow');
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $action = ''): array {
    $form['#attached']['library'][] = 'decionis/admin';
    if (!isset(Activity::LABELS[$action])) {
      throw new NotFoundHttpException();
    }
    $this->action = $action;
    if (\Drupal::service(Settings::class)->chosen($action) !== 'enforce') {
      return [
        '#cache' => ['max-age' => 0],
        'already' => ['#markup' => '<p>' . $this->t('@action is already in Shadow: the policy is checked and logged, and nothing is paused or halted.', ['@action' => Activity::LABELS[$action]]) . '</p>'],
        'back' => ['#type' => 'link', '#title' => $this->t('Back to Decisions'), '#url' => Url::fromRoute('decionis.decisions')],
      ];
    }
    $form = parent::buildForm($form, $form_state);
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->configFactory()->getEditable('decionis.settings')->set('actions.' . $this->action, 'shadow')->save();
    $this->messenger()->addStatus($this->t('@action now uses Shadow.', ['@action' => Activity::LABELS[$this->action]]));
    $form_state->setRedirect('decionis.decisions');
  }

}
