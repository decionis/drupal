<?php

declare(strict_types=1);

namespace Drupal\decionis\Form;

use Drupal\decionis_commerce\Replay\Batch;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Decionis\Client\Error\DecionisException;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\decionis\Connect\Connector;
use Drupal\decionis\Gate\Settings;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Connect to Decionis Commerce: one form, one submit, without pasting a key.
 */
final class ConnectForm extends FormBase {

  public function __construct(protected Connector $connector) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get(Connector::class));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'decionis_connect_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attached']['library'][] = 'decionis/admin';
    $pending = $this->state()->get(Connector::STATE);
    if (is_array($pending) && (int) ($pending['expires'] ?? 0) > time() && !isset($pending['proof'])) {
      $form['code'] = [
        '#type' => 'textfield',
        '#title' => $this->t('6-digit code'),
        '#description' => $this->t('Decionis Commerce could not reach this site, so it sent a code to the billing email. It expires in 5 minutes.'),
        '#maxlength' => 6,
        '#size' => 8,
        '#required' => TRUE,
        '#attributes' => ['autocomplete' => 'one-time-code', 'inputmode' => 'numeric'],
      ];
      $form['actions']['confirm'] = ['#type' => 'submit', '#value' => $this->t('Confirm and connect'), '#button_type' => 'primary'];
      $form['actions']['restart'] = [
        '#type' => 'submit',
        '#value' => $this->t('Start over'),
        '#submit' => ['::restart'],
        '#limit_validation_errors' => [],
      ];
      return $form;
    }
    /** @var \Drupal\decionis\Gate\Settings $settings */
    $settings = \Drupal::service(Settings::class);
    if ($settings->connected()) {
      // Connecting again would replace this site's workspace: disconnect first.
      return [
        'connected' => ['#markup' => '<p>' . $this->t('This site is already connected to Decionis Commerce. To connect it to a different workspace, disconnect it first.') . '</p>'],
        'links' => [
          '#theme' => 'item_list',
          '#attributes' => ['class' => ['decionis-links']],
          '#items' => [
            ['#type' => 'link', '#title' => $this->t('Go to Decisions'), '#url' => Url::fromRoute('decionis.decisions')],
            ['#type' => 'link', '#title' => $this->t('Disconnect this site'), '#url' => Url::fromRoute('decionis.disconnect')],
          ],
        ],
        '#cache' => ['max-age' => 0],
      ];
    }
    $form['intro'] = ['#markup' => '<p>' . $this->t('Connecting creates your Decionis Commerce workspace in Shadow Mode: decisions are logged and every action still runs. Choose when to enforce your policy.') . '</p>'];
    $form['sent'] = [
      '#type' => 'details',
      '#title' => $this->t('What is sent to Decionis Commerce'),
      '#open' => FALSE,
      'items' => [
        '#theme' => 'item_list',
        '#items' => [
          $this->t('To connect: the business name, billing email and site address below, and your acceptance of the terms.'),
          $this->t('For each check: bounded commerce facts such as amounts, currencies, SKUs, costs, order and promotion ids, coupon counts and keyed hashes. Never customer names, emails, addresses, coupon codes or payment details.'),
          $this->t('Store X-ray and limit drafting send nothing.'),
        ],
      ],
    ];
    $form['business_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Business name'),
      '#default_value' => $this->config('system.site')->get('name'),
      '#required' => TRUE,
      '#maxlength' => 200,
    ];
    $form['billing_email'] = [
      '#type' => 'email',
      '#title' => $this->t('Billing email'),
      // Left empty on purpose: an agency installing for a client should not
      // bind the client's workspace to the agency's own address.
      '#required' => TRUE,
      '#description' => $this->t('Plan, billing and connection codes go here.'),
      '#prefix' => '<div class="messages messages--warning"><h2 class="visually-hidden">' . $this->t('Warning message') . '</h2><p>' . $this->t('<strong>Use the store owner’s email.</strong> Installing for a client? Enter the client’s address, not your own: this beta cannot move a workspace to another owner later.') . '</p></div>',
    ];
    $form['billing_email_confirm'] = [
      '#type' => 'email',
      '#title' => $this->t('Billing email again'),
      '#required' => TRUE,
      '#description' => $this->t('Typed twice, because it cannot be changed later.'),
    ];
    $form['site_url'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Site URL'),
      '#default_value' => $this->getRequest()->getSchemeAndHttpHost() . $this->getRequest()->getBasePath(),
      '#disabled' => TRUE,
    ];
    $form['terms'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('I accept the <a href=":terms">Decionis Commerce terms of service</a>.', [':terms' => 'https://decionis.com/terms']),
      '#required' => TRUE,
    ];
    if (\Drupal::hasService('Drupal\\decionis_commerce\\Replay\\Runs')) {
      $orders = $this->recentOrders();
      if ($orders > 0) {
        $form['replay'] = [
          '#type' => 'checkbox',
          '#title' => $this->formatPlural($orders, 'Also check the last 90 days of orders, refunds and promotions in Shadow Mode (1 order)', 'Also check the last 90 days of orders, refunds and promotions in Shadow Mode (about @count orders)'),
          '#default_value' => $orders <= 1000,
          '#description' => $this->t('This shows what your policy would have caught, using your own history. It is never counted as enforced actions. On the free plan it uses about @count of this month’s 1,000 Shadow checks, shared with live checks; once they are used, Shadow checks stop until the 1st (UTC). Leave this off to run it later with <code>vendor/bin/drush decionis:replay</code>.', ['@count' => $orders]),
        ];
      }
    }
    $form['actions']['connect'] = ['#type' => 'submit', '#value' => $this->t('Connect to Decionis Commerce'), '#button_type' => 'primary'];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    if ($form_state->hasValue('billing_email_confirm') && mb_strtolower(trim((string) $form_state->getValue('billing_email'))) !== mb_strtolower(trim((string) $form_state->getValue('billing_email_confirm')))) {
      $form_state->setErrorByName('billing_email_confirm', $this->t('The two billing emails do not match.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    try {
      if ($form_state->hasValue('code')) {
        $status = $this->connector->confirm(trim((string) $form_state->getValue('code')));
      }
      else {
        $request = $this->getRequest();
        $status = $this->connector->connect(
          $request->getSchemeAndHttpHost() . $request->getBasePath(),
          (string) $this->config('system.site')->get('uuid'),
          trim((string) $form_state->getValue('business_name')),
          trim((string) $form_state->getValue('billing_email')),
        );
      }
    }
    catch (DecionisException | \InvalidArgumentException | \UnexpectedValueException $error) {
      $this->messenger()->addError($form_state->hasValue('code') ? $this->codeFailure($error->getMessage()) : $this->failure($error->getMessage()));
      return;
    }
    if ($status === 'code_sent') {
      $this->messenger()->addStatus($this->t('Decionis Commerce could not reach this site. Enter the code sent to the billing email.'));
      return;
    }
    $this->messenger()->addStatus($this->t('Connected in Shadow Mode.'));
    // Commerce is an optional submodule; the base module also connects on
    // ordinary Drupal sites. Its initial replay uses the form's Batch API
    // progress page before the normal Decisions redirect.
    if (\Drupal::hasService('Drupal\\decionis_commerce\\Replay\\Runs') && $form_state->getValue('replay', TRUE)) {
      Batch::attach();
    }
    $form_state->setRedirectUrl(Url::fromRoute('decionis.decisions'));
  }

  /**
   * Drops the connect in progress, so the form starts again.
   */
  public function restart(array &$form, FormStateInterface $form_state): void {
    $this->connector->cancel();
  }

  /**
   * What the person connecting can do about a failure.
   */
  private function failure(string $code): TranslatableMarkup {
    $site = $this->getRequest()->getSchemeAndHttpHost() . $this->getRequest()->getBasePath();
    return match ($code) {
      'AUTHORIZATION_FAILED' => $this->t('Decionis Commerce reached this site but could not read its one-time challenge at @site/.well-known/decionis-challenge or @site/decionis/challenge. Check that HTTP authentication, a firewall or a web server rule is not blocking those addresses, then try again.', ['@site' => $site]),
      'REQUEST_REJECTED' => $this->t("Decionis Commerce could not use @site as this site's address. A public site must be on HTTPS, on the default port. Behind a proxy or load balancer, set reverse_proxy in settings.php so Drupal reports its public address, then try again.", ['@site' => $site]),
      'UPSTREAM_UNAVAILABLE', 'UPSTREAM_UNREACHABLE' => $this->t('Decionis Commerce is unavailable, or could not reach this site and could not email a code. Try again shortly. If this site is not public, contact Decionis Commerce support.'),
      'RATE_LIMITED' => $this->t('Too many connection attempts. Wait a few minutes, then try again.'),
      'DECIONIS_SITE_URL_INVALID' => $this->t('Drupal reports @site as this site’s address, and that is not a usable public address. Behind a proxy or load balancer, set reverse_proxy in settings.php, then try again.', ['@site' => $site]),
      default => $this->t('Could not connect. Try again shortly; if it keeps failing, contact Decionis Commerce support and quote reference @code.', ['@code' => $code]),
    };
  }

  /**
   * What to do when the emailed code is not accepted.
   */
  private function codeFailure(string $code): TranslatableMarkup {
    return match ($code) {
      'DECIONIS_CONNECT_CODE_INVALID', 'REQUEST_REJECTED', 'AUTHORIZATION_FAILED', 'AUTHENTICATION_FAILED' => $this->t('That code was not accepted. Check it against the email and try again, or start over for a new code.'),
      'NOT_FOUND', 'CONFLICT' => $this->t('That code has expired or was already used. Start over for a new code.'),
      'RATE_LIMITED' => $this->t('Too many attempts. Wait a few minutes, then start over for a new code.'),
      default => $this->t('Could not confirm that code. Try again, or start over for a new one. If it keeps failing, contact Decionis Commerce support and quote reference @code.', ['@code' => $code]),
    };
  }

  /**
   * Orders placed in the last 90 days: the size of the history replay.
   */
  private function recentOrders(): int {
    if (!\Drupal::entityTypeManager()->hasDefinition('commerce_order')) {
      return 0;
    }
    return (int) \Drupal::entityTypeManager()->getStorage('commerce_order')->getQuery()
      ->accessCheck(FALSE)
      ->condition('placed', time() - 90 * 86400, '>=')
      ->count()
      ->execute();
  }

  /**
   * Returns the state service.
   */
  private function state(): StateInterface {
    return \Drupal::state();
  }

}
