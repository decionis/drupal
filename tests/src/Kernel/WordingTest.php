<?php

declare(strict_types=1);

namespace Drupal\Tests\decionis\Kernel;

use Drupal\decionis\Entity\Hold;
use Drupal\decionis\Report\Enforcement;
use Drupal\decionis\Report\Wording;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Outcomes, forecasts and settled approvals read as what happened.
 *
 * @group decionis
 */
#[RunTestsInSeparateProcesses]
final class WordingTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'key', 'decionis'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['decionis']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('decionis_hold');
  }

  /**
   * Checkout never waits, so its flags read as "needs review", not "paused".
   */
  public function testCheckoutReviewIsNotPaused(): void {
    $this->assertSame('Would proceed, needs review (checkout never waits)', Wording::outcome('ESCALATE', 'proceeded', 'shadow', [], TRUE));
    $this->assertSame('Proceeded, needs review (checkout never waits)', Wording::outcome('ESCALATE', 'proceeded', 'enforce', [], TRUE));
    $this->assertSame('Would have paused for approval', Wording::outcome('ESCALATE', 'proceeded', 'shadow'));
    $this->assertSame('review', Wording::tone('ESCALATE', 'proceeded', 'enforce', TRUE));
    $this->assertSame('pause', Wording::tone('ESCALATE', 'proceeded', 'shadow'));
    $this->assertSame('pause', Wording::tone('ESCALATE', 'held', 'enforce'));
    $this->assertSame('halt', Wording::tone('BLOCK', 'blocked', 'enforce'));
    $this->assertSame('halt', Wording::tone('', 'failed_closed', 'enforce'));
    $this->assertSame('', Wording::tone('ALLOW', 'proceeded', 'enforce'));
    $this->assertSame('', Wording::tone('BLOCK', 'proceeded', 'enforce'), 'a flag that did not stop anything is not tinted');
  }

  /**
   * The forecast says "would have" for Shadow and the plain past when enforced.
   */
  public function testImpactTenseFollowsWhatHappened(): void {
    $line = ['count' => 10, 'flagged' => 3, 'approvals' => 1, 'value' => 50.0, 'reviews' => 0, 'halted_real' => 0, 'paused_real' => 0];
    $this->assertSame('Of 10: 2 would have halted, 1 would have paused for approval (EUR 50.00 at stake).', Enforcement::impact(['EUR' => $line]));
    $this->assertSame('Of 10: 2 halted, 1 paused for approval (EUR 50.00 at stake).', Enforcement::impact(['EUR' => ['halted_real' => 2, 'paused_real' => 1] + $line]));
    $this->assertSame('Of 10: 2 halted or would have, 1 would have paused for approval (EUR 50.00 at stake).', Enforcement::impact(['EUR' => ['halted_real' => 1] + $line]));
    $reviews = ['count' => 4, 'flagged' => 0, 'approvals' => 0, 'value' => 0.0, 'reviews' => 2];
    $this->assertSame('Of 4: 2 needed review (checkout never waits, so they proceeded).', Enforcement::impact(['EUR' => $reviews], 'order_acceptance'));
    $this->assertSame('Of 4: none would have been halted or paused.', Enforcement::impact(['EUR' => ['reviews' => 0] + $reviews]));
  }

  /**
   * A settled approval says how it ended, who acted, and what to do next.
   */
  public function testSettledApprovalsSayWhatHappenedAndWho(): void {
    $owner = $this->createUser([], 'shop owner');
    $withdrawn = $this->hold(['state' => 'refused', 'reason' => 'WITHDRAWN', 'resolved_by' => $owner->id()]);
    $this->assertSame('Withdrawn', Wording::resolved($withdrawn));
    $this->assertStringContainsString('Withdrawn by shop owner.', Wording::next($withdrawn));
    $ran = $this->hold(['state' => 'executed', 'resolved_by' => 0]);
    $this->assertSame('Ran once after approval', Wording::resolved($ran));
    $this->assertSame('Run by The site (automated). Nothing else to do.', Wording::next($ran));
    $expired = $this->hold(['state' => 'expired']);
    $this->assertStringContainsString('make the change again to ask for a new approval', Wording::next($expired));
    $refused = $this->hold(['state' => 'refused', 'reason' => 'REJECTED']);
    $this->assertSame('Refused by the approver', Wording::resolved($refused));
    $notRun = $this->hold(['state' => 'refused', 'reason' => 'CHANGED']);
    $this->assertSame('Approved, but not run', Wording::resolved($notRun));
    $this->assertSame('A deleted user', Wording::user(9999));
    $this->assertSame('Not recorded', Wording::user(NULL));
    $this->assertStringStartsWith('refund, EUR 12.50, ', Wording::item($this->hold([])));
  }

  /**
   * Sites installed before the fields existed get them from the update.
   */
  public function testUpdateAddsTheWhoFields(): void {
    $manager = \Drupal::entityDefinitionUpdateManager();
    foreach (['requested_by', 'resolved_by'] as $name) {
      $definition = $manager->getFieldStorageDefinition($name, 'decionis_hold');
      $this->assertNotNull($definition);
      $manager->uninstallFieldStorageDefinition($definition);
      $this->assertNull($manager->getFieldStorageDefinition($name, 'decionis_hold'));
    }
    $this->container->get('module_handler')->loadInclude('decionis', 'install');
    $this->assertStringContainsString('now records who asked', decionis_update_10004());
    $this->assertNotNull($manager->getFieldStorageDefinition('requested_by', 'decionis_hold'));
    $this->assertNotNull($manager->getFieldStorageDefinition('resolved_by', 'decionis_hold'));
    $this->assertStringContainsString('already records', decionis_update_10004());
  }

  /**
   * A saved refund hold with the given values.
   */
  private function hold(array $values): Hold {
    $hold = Hold::create($values + [
      'action' => 'refund_request',
      'hook' => 'refund_form',
      'target_type' => 'commerce_payment',
      'target_id' => '7',
      'state' => 'pending',
      'intent' => '{}',
      'intent_hash' => 'sha256:' . str_repeat('c', 64),
      'connection_id' => 'synthetic',
      'at_stake' => '12.5',
      'currency' => 'EUR',
    ]);
    $hold->save();
    return $hold;
  }

}
