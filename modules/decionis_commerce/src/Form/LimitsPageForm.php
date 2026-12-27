<?php

declare(strict_types=1);

namespace Drupal\decionis_commerce\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Limits on their own page, so reviewing and saving them covers one thing.
 */
final class LimitsPageForm extends FormBase {

  public function __construct(protected LimitsForm $limits) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get(LimitsForm::class));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'decionis_commerce_limits';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $this->limits->build($form, $form_state);
    $form['#attached']['library'][] = 'decionis/admin';
    $form['#attributes']['class'][] = 'decionis-page';
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Each button has its own step: review, save and publish, or go back.
  }

}
