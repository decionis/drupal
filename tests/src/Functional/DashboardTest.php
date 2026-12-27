<?php

declare(strict_types=1);

namespace Drupal\Tests\decionis\Functional;

use Decionis\Client\Dossier\Jwks;
use Decionis\Client\Dossier\Verifier;
use Drupal\decionis\Connect\Binding;
use Drupal\decionis\Entity\Decision;
use Drupal\decionis\Entity\Hold;
use Drupal\decionis\Gate\Credentials;
use Drupal\decionis\Gate\Settings;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\decionis\Support\EvidenceApi;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Currency-safe first catches, plain reasons, inline verification and downloads.
 *
 * @group decionis
 */
#[RunTestsInSeparateProcesses]
final class DashboardTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['decionis'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Large NGN values never suppress the largest EUR catch; pending is separate.
   */
  public function testCatchesAndReasons(): void {
    $this->entry(['at_stake' => '1200']);
    $this->entry(['currency' => 'NGN', 'at_stake' => '2400000', 'reasons' => '["refund_over_unattended_limit"]', 'action' => 'refund_request', 'verdict' => 'HOLD']);
    $this->entry(['at_stake' => '999999999', 'effect' => 'pending', 'verdict' => '', 'reasons' => '[]']);
    $this->entry(['at_stake' => '10', 'reasons' => '["<script>unknown_rule</script>"]']);
    $this->drupalLogin($this->drupalCreateUser(['view decionis decisions']));
    $this->drupalGet('/admin/commerce/decionis/decisions');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->pageTextContains('Most value flagged in EUR');
    $session->pageTextContains('Most value flagged in NGN');
    $cards = $this->getSession()->getPage()->findAll('css', '.decionis-catch');
    $this->assertCount(2, $cards);
    $this->assertStringContainsString('EUR 1,200.00', $cards[0]->getText());
    $this->assertStringContainsString('This price is below the recorded cost.', $cards[0]->getText());
    $this->assertStringContainsString('NGN 2,400,000.00', $cards[1]->getText());
    $session->pageTextContains('1 waiting for a policy check');
    // Modes appear once, in the protection table, in words.
    $session->elementTextContains('css', 'table', 'Agent tool calls');
    // Outcomes are words, not wire codes; the codes stay in the CSV.
    $session->pageTextContains('Would have halted');
    $session->responseNotContains('>BLOCK<');
    $session->responseNotContains('<script>unknown_rule</script>');
    $session->pageTextContains('<script>unknown_rule</script>');
    $this->drupalGet('/admin/commerce/decionis/decisions/export.csv');
    $session->responseContains('This price is below the recorded cost.');
    $session->responseContains('This refund is above the limit for refunds without approval.');
  }

  /**
   * Full JSON keeps every signed artifact; AJAX binds it to this exact action.
   */
  public function testDossierDownloadAndInlineVerification(): void {
    $api = new EvidenceApi();
    try {
      $this->config('decionis.settings')->set('api_base_url', $api->url)->set('jwks_url', $api->url . '/.well-known/decision-dossier-jwks.json')->save();
      \Drupal::state()->set(Binding::STATE, ['org_id' => EvidenceApi::ORG]);
      \Drupal::service(Credentials::class)->store('api_key', Credentials::API_KEY, 'Synthetic test key', 'dcy_aaaaaaaa_synthetic-evidence-only');
      $entry = $this->entry(['dossier_id' => EvidenceApi::DOSSIER, 'evaluation_id' => EvidenceApi::EVALUATION, 'org_id' => EvidenceApi::ORG, 'policy_version' => 'unsigned-local-policy']);
      $path = '/admin/commerce/decionis/decisions/' . $entry->id();
      $this->drupalGet($path . '/dossier.json');
      $this->assertSession()->statusCodeEquals(403);
      $this->drupalLogin($this->drupalCreateUser(['view decionis decisions']));
      $this->drupalGet($path . '/dossier.json');
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->responseHeaderContains('Content-Disposition', 'attachment');
      $json = $this->getSession()->getPage()->getContent();
      $verifier = new Verifier(Jwks::fromArray($api->fixture['jwks']));
      $this->assertTrue($verifier->verifyJson($json)->complete, 'the complete downloaded Dossier still verifies');
      $this->assertEquals($api->fixture['record']['dossier_payload'], json_decode($json));
      $this->drupalGet($path . '/verify');
      $this->assertSession()->pageTextContains('The signature is valid: this record is the one Decionis Commerce signed, unchanged. The evidence is complete.');
      $this->assertSession()->pageTextContains('with key synthetic-evidence-test');
      $this->assertSession()->pageTextContains('Signed under workspace policy version signed-policy-v7');
      $this->assertSession()->pageTextNotContains('unsigned-local-policy');
      $this->drupalGet($path . '/verify', ['query' => ['_wrapper_format' => 'drupal_ajax', 'slot' => 'recent']]);
      $commands = json_decode($this->getSession()->getPage()->getContent(), TRUE);
      $insert = array_values(array_filter($commands, static fn (array $command): bool => ($command['command'] ?? '') === 'insert'));
      $this->assertSame('#decionis-proof-recent-' . $entry->id(), $insert[0]['selector']);
      $this->assertStringContainsString('The signature is valid', $insert[0]['data']);
      $api->fixture['record']['dossier_payload']->inputs_snapshot->amount = 1;
      $api->write();
      $this->drupalGet($path . '/verify');
      $this->assertSession()->pageTextContains('The signature could NOT be verified');
      $this->assertSession()->pageTextContains('Signed under workspace policy version unverified');
      $api->fixture['record']['dossier_payload']->inputs_snapshot->amount = 1250;
      array_pop($api->fixture['record']['dossier_payload']->integrity->proof_bundle->artifacts);
      $api->write();
      $this->drupalGet($path . '/verify');
      $this->assertSession()->pageTextContains('Some of the evidence is missing from the record.');
      // A valid foreign Dossier is not this action's evidence.
      $api->fixture['record']['org_id'] = 'foreign-workspace';
      $api->write();
      $this->drupalGet($path . '/verify');
      $this->assertSession()->pageTextContains('does NOT match this recorded action');
      $this->assertSession()->pageTextNotContains('could not be reached');
      $this->assertSession()->pageTextNotContains('The signature is valid');
      // A failed download returns to the page with the reason, not a bare error.
      $this->drupalGet($path . '/dossier.json');
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->pageTextContains('could not be downloaded');
      $this->assertSession()->responseHeaderNotContains('Content-Disposition', 'attachment');
    }
    finally {
      $api->close();
    }
  }

  /**
   * A held action shows wherever the owner looks, and the log narrows to it.
   */
  public function testWaitingApprovalsAreVisibleAndTheLogFilters(): void {
    \Drupal::state()->set(Binding::STATE, ['org_id' => EvidenceApi::ORG]);
    \Drupal::service(Credentials::class)->store('api_key', Credentials::API_KEY, 'Synthetic test key', 'dcy_aaaaaaaa_synthetic-evidence-only');
    $identity = \Drupal::service(Settings::class)->connectionIdentity();
    $this->assertNotNull($identity);
    $held = $this->entry(['action' => 'refund_request', 'hook' => 'payment_operation', 'mode' => 'enforce', 'verdict' => 'ESCALATE', 'effect' => 'held', 'currency' => 'USD', 'at_stake' => '480', 'reasons' => '["refund_over_unattended_limit"]', 'target_type' => 'commerce_payment', 'target_id' => '17']);
    $this->entry([]);
    Hold::create(['state' => 'pending', 'action' => 'refund_request', 'hook' => 'payment_operation', 'target_type' => 'commerce_payment', 'target_id' => '17', 'connection_id' => $identity, 'currency' => 'USD', 'at_stake' => '480', 'log_id' => $held->id(), 'reason' => 'refund_over_unattended_limit'])->save();
    $this->assertSame('Pending approvals (1)', \Drupal::service('plugin.manager.menu.local_task')->createInstance('decionis.approvals_tab')->getTitle());

    $this->drupalLogin($this->drupalCreateUser(['view decionis decisions', 'approve decionis holds']));
    $session = $this->assertSession();
    $this->drupalGet('/admin/commerce/decionis/decisions');
    $session->pageTextContains('1 action is waiting for an approver (USD 480.00).');
    $session->linkExists('Review pending approvals');
    $session->linkExists('Review approval');
    $headings = array_map(static fn ($heading): string => $heading->getText(), $this->getSession()->getPage()->findAll('css', 'h2'));
    $this->assertContains('Protection by action', $headings);
    $this->assertContains('Decision log', $headings);

    // Halted and paused are separate filters; a decision record is one row.
    $this->drupalGet('/admin/commerce/decionis/decisions', ['query' => ['show' => 'paused']]);
    $this->assertCount(1, $this->getSession()->getPage()->findAll('css', 'tr[id^="decision-"]'));
    $session->elementTextContains('css', 'tr[id^="decision-"]', 'Paused for approval');
    $this->drupalGet('/admin/commerce/decionis/decisions', ['query' => ['show' => 'halted']]);
    $session->elementTextContains('css', 'tr[id^="decision-"]', 'Would have halted');
    $session->elementNotExists('css', 'tr#decision-' . $held->id());
    $this->drupalGet('/admin/commerce/decionis/decisions', ['query' => ['decision' => (string) $held->id()]]);
    $this->assertCount(1, $this->getSession()->getPage()->findAll('css', 'tr[id^="decision-"]'));
    $session->elementExists('css', 'tr#decision-' . $held->id());
    $this->drupalGet('/admin/commerce/decionis/decisions', ['query' => ['target' => '17']]);
    $session->elementExists('css', 'tr#decision-' . $held->id());
  }

  /**
   * Creates metadata only, without contacting a decision authority.
   */
  private function entry(array $values): Decision {
    $entry = Decision::create($values + ['action' => 'price_change', 'hook' => 'price_constraint', 'source' => 'live', 'mode' => 'shadow', 'verdict' => 'BLOCK', 'effect' => 'would_block', 'reasons' => '["price_below_cost"]', 'currency' => 'EUR', 'at_stake' => '1250', 'authority' => 'account', 'created' => time()]);
    $entry->save();
    return $entry;
  }

}
