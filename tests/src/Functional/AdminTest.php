<?php

declare(strict_types=1);

namespace Drupal\Tests\decionis\Functional;

use Drupal\decionis\Connect\Connector;
use Drupal\decionis\Connect\Binding;
use Drupal\decionis\Entity\Hold;
use Drupal\decionis\Gate\Settings;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks permissions and safe disclosure on admin and challenge routes.
 *
 * Covers the one-step connect form, challenges outside a connection, and the
 * approval queue, which never shows a grant token.
 *
 * @group decionis
 */
#[RunTestsInSeparateProcesses]
final class AdminTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['decionis', 'help'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests that each page needs its own permission.
   */
  public function testEachPageNeedsItsPermission(): void {
    $pages = ['/admin/commerce/config/decionis', '/admin/commerce/config/decionis/connect', '/admin/commerce/decionis/decisions', '/admin/commerce/decionis/decisions/export.csv', '/admin/commerce/decionis/approvals'];
    foreach ($pages as $page) {
      $this->drupalGet($page);
      $this->assertSession()->statusCodeEquals(403);
    }
    $this->drupalLogin($this->drupalCreateUser(['view decionis decisions']));
    foreach ($pages as $page) {
      $this->drupalGet($page);
      $this->assertSession()->statusCodeEquals(str_contains($page, '/decisions') ? 200 : 403);
    }
    $this->drupalGet('/admin/commerce/decionis/decisions/export.csv');
    $this->assertSame('id,created,action,hook,source,mode,verdict,effect,reasons,at_stake,currency,policy_version,dossier_id,dossier_sha256,target_type,target_id,authority', strtok($this->getSession()->getPage()->getContent(), "\n"), 'the export carries no customer column');
  }

  /**
   * Renders both injected controllers when the Commerce submodule is absent.
   */
  public function testChecklistAndReportsWithoutCommerce(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer decionis', 'view decionis decisions']));
    $session = $this->assertSession();
    $this->drupalGet('/admin/commerce/decionis/checklist');
    $session->statusCodeEquals(200);
    $session->pageTextContains('Protection score');
    $this->drupalGet('/admin/commerce/decionis/report/xray');
    $session->statusCodeEquals(200);
    $session->pageTextContains('Run Store X-ray first');
    $this->drupalGet('/admin/commerce/decionis/report/shadow/export.csv');
    $session->statusCodeEquals(200);
    $session->responseContains('score_out_of_100');
  }

  /**
   * The help page links its first steps instead of printing escaped markup.
   */
  public function testTheHelpPageLinksItsSteps(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer decionis', 'view decionis decisions', 'access help pages']));
    $this->drupalGet('/admin/help/decionis');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->linkExists('Connect to Decionis Commerce');
    // A page the user cannot open is named, not linked.
    $this->assertSession()->pageTextContains('Pending approvals');
    $this->assertSession()->linkNotExists('Pending approvals');
    $this->assertSession()->responseNotContains('&lt;a href=');
  }

  /**
   * Tests the connect form's prefill: the site, never the installer's email.
   */
  public function testTheConnectFormIsPrefilledAndNeedsTheTerms(): void {
    $this->config('system.site')->set('name', 'Example Shop')->save();
    $admin = $this->drupalCreateUser(['administer decionis']);
    $admin->setEmail('owner@example.com')->save();
    $this->drupalLogin($admin);
    $this->drupalGet('/admin/commerce/config/decionis/connect');
    $session = $this->assertSession();
    $session->fieldValueEquals('business_name', 'Example Shop');
    // The person installing may be an agency; billing belongs to the owner.
    $session->fieldValueEquals('billing_email', '');
    $session->pageTextContains('Use the store owner’s email.');
    $session->fieldExists('billing_email_confirm');
    $session->fieldDisabled('site_url');
    $this->assertStringStartsWith('http', (string) $this->getSession()->getPage()->findField('site_url')?->getValue());
    // Without the terms the form stops before it contacts Decionis.
    $this->submitForm([], 'Connect to Decionis Commerce');
    $session->pageTextContains('field is required');
    $this->assertNull(\Drupal::state()->get(Connector::STATE), 'no connect was started');
  }

  /**
   * Tests that the challenge answers only while a connect is open.
   */
  public function testTheChallengeAnswersOnlyDuringConnect(): void {
    $this->drupalGet('/.well-known/decionis-challenge');
    $this->assertSession()->statusCodeEquals(404);
    $this->assertSession()->responseHeaderContains('Cache-Control', 'no-store');

    $proof = ['site_uuid' => 'site-1', 'nonce' => 'n-1', 'signature' => 'synthetic'];
    \Drupal::state()->set(Connector::STATE, ['proof' => $proof, 'expires' => time() + 300]);
    $this->drupalGet('/.well-known/decionis-challenge');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSame($proof, json_decode($this->getSession()->getPage()->getContent(), TRUE));

    \Drupal::state()->set(Connector::STATE, ['proof' => $proof, 'expires' => time() - 1]);
    $this->drupalGet('/.well-known/decionis-challenge');
    $this->assertSession()->statusCodeEquals(404);
  }

  /**
   * Tests the plain path, for web servers that keep /.well-known/ to themselves.
   */
  public function testThePlainChallengePathServesTheSameProof(): void {
    $this->drupalGet('/decionis/challenge');
    $this->assertSession()->statusCodeEquals(404);
    $proof = ['site_uuid' => 'site-1', 'nonce' => 'n-1', 'signature' => 'synthetic'];
    \Drupal::state()->set(Connector::STATE, ['proof' => $proof, 'expires' => time() + 300]);
    $this->drupalGet('/decionis/challenge');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderContains('Cache-Control', 'no-store');
    $this->assertSame($proof, json_decode($this->getSession()->getPage()->getContent(), TRUE));
  }

  /**
   * Tests that a site in maintenance mode can still prove control.
   */
  public function testTheChallengeAnswersDuringMaintenance(): void {
    $proof = ['site_uuid' => 'site-1', 'nonce' => 'n-1', 'signature' => 'synthetic'];
    \Drupal::state()->set(Connector::STATE, ['proof' => $proof, 'expires' => time() + 300]);
    \Drupal::state()->set('system.maintenance_mode', TRUE);
    foreach (['/.well-known/decionis-challenge', '/decionis/challenge'] as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
    }
  }

  /**
   * Tests that the code step can be left.
   */
  public function testTheCodeStepCanStartOver(): void {
    \Drupal::state()->set(Connector::STATE, ['connect_id' => 'c-1', 'expires' => time() + 300]);
    $this->drupalLogin($this->drupalCreateUser(['administer decionis']));
    $this->drupalGet('/admin/commerce/config/decionis/connect');
    $session = $this->assertSession();
    $session->fieldExists('code');
    $this->submitForm([], 'Start over');
    $session->fieldNotExists('code');
    $session->fieldExists('business_name');
    \Drupal::state()->resetCache();
    $this->assertNull(\Drupal::state()->get(Connector::STATE));
  }

  /**
   * Tests that the approval queue links to Presence and hides the grant.
   */
  public function testTheApprovalQueueLinksToPresenceAndHidesTheGrant(): void {
    \Drupal::state()->set(Binding::STATE, ['org_id' => 'synthetic-workspace', 'api_key' => 'synthetic-key-reference']);
    \Drupal::entityTypeManager()->getStorage('decionis_hold')->create([
      'action' => 'refund_request',
      'hook' => 'refund_form',
      'target_type' => 'commerce_payment',
      'target_id' => '7',
      'state' => 'approved',
      'intent' => '{}',
      'intent_hash' => 'sha256:' . str_repeat('a', 64),
      'approval_url' => 'https://presence.example/approve/7',
      'grant_token' => 'grant.not-for-display.sig',
      'grant_expires' => gmdate('c', time() + 3600),
      'connection_id' => \Drupal::service(Settings::class)->connectionIdentity(),
      'at_stake' => '1200',
      'currency' => 'EUR',
    ])->save();
    $this->drupalLogin($this->drupalCreateUser(['approve decionis holds']));
    $this->drupalGet('/admin/commerce/decionis/approvals');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->linkByHrefExists('https://presence.example/approve/7');
    $session->buttonExists('Run once');
    $session->pageTextContains('EUR 1,200.00');
    $session->responseNotContains('grant.not-for-display.sig');
    $session->pageTextContains('Run by');
    $session->linkNotExists('Review and run all approved');

    // Two approved actions can run together; either can be withdrawn first.
    $second = \Drupal::entityTypeManager()->getStorage('decionis_hold')->create([
      'action' => 'refund_request',
      'hook' => 'refund_form',
      'target_type' => 'commerce_payment',
      'target_id' => '8',
      'state' => 'approved',
      'intent' => '{}',
      'intent_hash' => 'sha256:' . str_repeat('b', 64),
      'approval_url' => 'https://presence.example/approve/8',
      'grant_token' => 'grant.second-not-for-display.sig',
      'connection_id' => \Drupal::service(Settings::class)->connectionIdentity(),
      'at_stake' => '300',
      'currency' => 'EUR',
    ]);
    $second->save();
    $this->drupalGet('/admin/commerce/decionis/approvals');
    $session->pageTextContains('2 actions are approved and ready to run once.');

    // Running several at once is confirmed on its own page, with the total.
    $this->clickLink('Review and run all approved');
    $session->addressEquals('/admin/commerce/decionis/approvals/run-all');
    $session->pageTextContains('Run 2 approved actions?');
    $session->pageTextContains('Total at stake: EUR 1,500.00.');
    $session->buttonExists('Run 2 actions');

    // Withdrawing is confirmed too, and cannot be repeated.
    $this->drupalGet('/admin/commerce/decionis/approvals');
    $session->linkByHrefExists('/admin/commerce/decionis/approvals/' . $second->id() . '/withdraw');
    $this->drupalGet('/admin/commerce/decionis/approvals/' . $second->id() . '/withdraw');
    $session->pageTextContains('Withdraw this refund?');
    $session->pageTextContains('This cannot be undone');
    $this->submitForm([], 'Withdraw');
    $session->pageTextContains('Withdrawn: refund, EUR 300.00');
    $session->linkNotExists('Review and run all approved');
    $session->pageTextContains('Recently settled');
    $this->drupalGet('/admin/commerce/decionis/approvals/' . $second->id() . '/withdraw');
    $session->pageTextContains('There is nothing to withdraw');
    $session->buttonNotExists('Withdraw');
    \Drupal::entityTypeManager()->getStorage('decionis_hold')->resetCache([$second->id()]);
    $withdrawn = Hold::load($second->id());
    $this->assertInstanceOf(Hold::class, $withdrawn);
    $this->assertSame('refused', $withdrawn->value('state'));
    $this->assertSame('WITHDRAWN', $withdrawn->value('reason'));
    $this->assertSame('', $withdrawn->value('grant_token'));
    $this->assertNotSame('', $withdrawn->value('resolved_by'), 'who withdrew it is recorded locally');
  }

}
