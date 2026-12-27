<?php

declare(strict_types=1);

namespace Drupal\Tests\decionis_commerce\Functional;

use Behat\Mink\Driver\BrowserKitDriver;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_payment\Entity\Payment;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_price\Price;
use Drupal\decionis_commerce\Report\Xray;
use Drupal\Tests\commerce\Functional\CommerceBrowserTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The settings form previews local findings with AJAX, then saves chosen limits.
 *
 * @group decionis
 */
#[RunTestsInSeparateProcesses]
final class LimitsTest extends CommerceBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['commerce_payment', 'commerce_promotion', 'commerce_checkout', 'commerce_order', 'commerce_product', 'decionis', 'decionis_commerce'];

  /**
   * {@inheritdoc}
   */
  protected function getAdministratorPermissions() {
    return [...parent::getAdministratorPermissions(), 'administer decionis', 'view decionis decisions'];
  }

  /**
   * Counts refresh before saving, and the old X-ray then asks to be rerun.
   */
  public function testEditableLimitsPreviewCountsAndInvalidateOldReport(): void {
    \Drupal::service('commerce_price.currency_importer')->import('NGN');
    $this->store->setDefaultCurrencyCode('NGN')->save();
    PaymentGateway::create(['id' => 'manual', 'label' => 'Manual', 'plugin' => 'manual'])->save();
    foreach (['90000', '160000'] as $index => $refunded) {
      $order = Order::create(['type' => 'default', 'store_id' => $this->store->id(), 'mail' => 'history' . $index . '@example.invalid', 'state' => 'completed']);
      $order->save();
      Payment::create(['type' => 'payment_manual', 'payment_gateway' => 'manual', 'order_id' => $order->id(), 'amount' => new Price('200000', 'NGN'), 'refunded_amount' => new Price($refunded, 'NGN'), 'state' => 'partially_refunded', 'completed' => time() - 86400])->save();
    }
    \Drupal::state()->set(Xray::STATE, Xray::empty() + ['days' => 90]);
    // Limits have their own tab; Settings says where they stand and links there.
    $this->drupalGet('/admin/commerce/config/decionis');
    $this->assertSession()->linkExists('Review and publish limits');
    $this->assertSession()->fieldNotExists('decionis_limits[NGN][refund_limit]');
    $this->drupalGet('/admin/commerce/config/decionis/limits');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldValueEquals('decionis_limits[NGN][refund_limit]', '150000');
    $this->assertSession()->pageTextContains('1 of 2 cumulative refunded payments are at or below NGN 150,000.00');
    $this->assertSession()->pageTextContains('Fewer than 20 observations');
    $this->assertSession()->pageTextContains('Review your changes to save them and publish them to your connected workspace');
    $this->assertSession()->pageTextContains('Draft, not in force.');

    // Use the same POST and triggering element as Drupal's number-field AJAX.
    // No browser JavaScript or external service is needed to verify its result.
    $driver = $this->getSession()->getDriver();
    $this->assertInstanceOf(BrowserKitDriver::class, $driver);
    $client = $driver->getClient();
    // A field change submits the form without clicking the review button.
    $values = $client->getCrawler()->filter('form#decionis-commerce-limits')->form()->getPhpValues();
    $values['decionis_limits']['NGN']['refund_limit'] = '200000';
    $values['_triggering_element_name'] = 'decionis_limits[NGN][refund_limit]';
    $values['ajax_form'] = '1';
    $client->request('POST', $this->getUrl() . '?ajax_form=1&_wrapper_format=drupal_ajax', $values, [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    $this->assertSame(200, $client->getResponse()->getStatusCode());
    $commands = json_decode($client->getResponse()->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $html = implode('', array_filter(array_column($commands, 'data'), 'is_string'));
    $this->assertStringContainsString('2 of 2 cumulative refunded payments are at or below NGN 200,000.00', $html);
    $this->container->get('config.factory')->reset('decionis_commerce.settings');
    $this->assertNull($this->config('decionis_commerce.settings')->get('limits.NGN.refund_limit'), 'preview does not save a policy');

    // Each field says what range it needs.
    $this->drupalGet('/admin/commerce/config/decionis/limits');
    $this->submitForm(['decionis_limits[NGN][repeat_limit]' => '1.5'], 'Review limit changes');
    $this->assertSession()->pageTextContains('Repeated refunds needing approval (NGN): enter a whole number from 1 to 1,000,000,000.');
    $this->assertSession()->pageTextNotContains('Changes from the saved limits');

    // Limits are saved from their own review, which lists each change first.
    $this->drupalGet('/admin/commerce/config/decionis/limits');
    $this->submitForm(['decionis_limits[NGN][refund_limit]' => '200000'], 'Review limit changes');
    $this->assertSession()->pageTextContains('Changes from the saved limits');
    $this->assertSession()->elementTextContains('css', '.decionis-limits-review table', '150,000');
    $this->assertSession()->elementTextContains('css', '.decionis-limits-review table', '200,000');
    // The review holds the values it shows: they cannot be edited under it.
    $this->assertSession()->fieldNotExists('decionis_limits[NGN][refund_limit]');
    $this->assertSession()->elementExists('css', '.decionis-limits-review h2[data-decionis-focus]');
    $this->submitForm([], 'Keep editing');
    $this->assertSession()->pageTextNotContains('Changes from the saved limits');
    $this->assertSession()->fieldValueEquals('decionis_limits[NGN][refund_limit]', '200000');
    $this->submitForm(['decionis_limits[NGN][refund_limit]' => '200000'], 'Review limit changes');
    $this->submitForm([], 'Save limits');
    $this->assertSession()->pageTextContains('Limits updated');
    $this->assertSession()->pageTextContains('2 of 2 cumulative refunded payments are at or below NGN 200,000.00');
    $this->container->get('config.factory')->reset('decionis_commerce.settings');
    $this->assertSame(200000.0, $this->config('decionis_commerce.settings')->get('limits.NGN.refund_limit'));
    $this->assertSame('tuned', $this->config('decionis_commerce.settings')->get('limits.NGN.source'));
    $this->assertSame('', $this->config('decionis.settings')->get('policy_version'));
    $this->drupalGet('/admin/commerce/decionis/x-ray');
    $this->assertSession()->pageTextContains('Limits have changed since this estimate');
  }

}
