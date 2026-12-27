<?php

declare(strict_types=1);

namespace Drupal\Tests\decionis\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\decionis\Entity\Decision;
use Drupal\decionis\Form\SettingsForm;
use Drupal\decionis\Gate\Settings;
use Drupal\decionis\Notification\Digest;
use Drupal\decionis\Notification\Nudges;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Opt-in, recipient permissions and durable notification deduplication.
 *
 * @group decionis
 */
#[RunTestsInSeparateProcesses]
final class NotificationsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'key', 'decionis'];

  /**
   * The reviewer account used as the notification recipient.
   */
  private UserInterface $admin;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('decionis_decision');
    $this->installEntitySchema('decionis_hold');
    $this->installConfig(['system', 'user', 'decionis']);
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();
    $this->config('decionis.settings')->set('org_id', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1')->set('api_key', 'synthetic-key-reference')->save();
    User::create(['name' => 'root-fixture', 'status' => 1])->save();
    Role::create(['id' => 'reviewer', 'label' => 'Reviewer', 'permissions' => ['administer decionis']])->save();
    $this->admin = User::create(['name' => 'reviewer-fixture', 'mail' => 'reviewer@example.com', 'roles' => ['reviewer'], 'status' => 1]);
    $this->admin->save();
    $this->container->get('current_user')->setAccount($this->admin);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * The pin offers versions that signed decisions for this workspace.
   */
  public function testThePinListsVersionsThatAnsweredThisWorkspace(): void {
    $org = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1';
    foreach ([['v7', $org, 'dsr_a', 100], ['v8', $org, 'dsr_b', 200], ['foreign', 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'dsr_c', 300], ['unsigned', $org, NULL, 400]] as [$version, $workspace, $dossier, $created]) {
      Decision::create(['action' => 'price_change', 'source' => 'live', 'mode' => 'shadow', 'verdict' => 'ALLOW', 'effect' => 'proceeded', 'policy_version' => $version, 'org_id' => $workspace, 'dossier_id' => $dossier, 'created' => $created])->save();
    }
    $this->config('decionis.settings')->set('policy_version', 'typed-v9')->save();
    $this->container->get('current_user')->setAccount($this->admin);
    $form = $this->container->get('form_builder')->getForm(SettingsForm::class);
    $options = array_keys($form['advanced']['policy_choice']['#options']);
    $this->assertSame(['', 'v8', 'v7', 'typed-v9', '_other'], $options);
    $this->assertSame('typed-v9', $form['advanced']['policy_choice']['#default_value']);
    $state = (new FormState())->setValues(['policy_choice' => 'v7']);
    $this->container->get('form_builder')->submitForm(SettingsForm::class, $state);
    $this->assertSame([], $state->getErrors());
    $this->assertSame('v7', $this->config('decionis.settings')->get('policy_version'));
    $state = (new FormState())->setValues(['policy_choice' => '_other', 'policy_version' => ' ']);
    $this->container->get('form_builder')->submitForm(SettingsForm::class, $state);
    $this->assertArrayHasKey('policy_version', $state->getErrors());
  }

  /**
   * A completed Shadow record contains only bounded local report fields.
   */
  private function entry(int $confirmed = 1): Decision {
    $entry = Decision::create([
      'action' => 'price_change',
      'hook' => 'price_constraint',
      'source' => 'live',
      'mode' => 'shadow',
      'effect' => 'proceeded',
      'verdict' => 'BLOCK',
      'authority' => 'account',
      'policy_version' => 'test-v1',
      'reasons' => '["price_below_cost"]',
      'at_stake' => 96,
      'currency' => 'EUR',
      'connection_id' => $this->container->get(Settings::class)->connectionIdentity(),
      'recipient' => $this->admin->id(),
      'save_confirmed' => $confirmed,
      'nudge_state' => 'pending',
      'nudge_text' => 'Decionis Commerce would have blocked this price: SKU-2 now sells 4% below cost.',
      'customer' => 'synthetic-hash-only',
    ]);
    $entry->save();
    return $entry;
  }

  /**
   * A pending or rolled-back save cannot notify; a completed save notifies once.
   */
  public function testNudgeRequiresSavedActionAndOriginalRecipient(): void {
    $entry = $this->entry(0);
    $nudges = $this->container->get(Nudges::class);
    $this->assertSame(0, $nudges->deliver());
    $entry->set('save_confirmed', 1)->save();
    $viewer = User::create(['name' => 'another-reviewer', 'roles' => ['reviewer'], 'status' => 1]);
    $viewer->save();
    $this->container->get('current_user')->setAccount($viewer);
    $this->assertSame(0, $nudges->deliver());
    $this->container->get('current_user')->setAccount($this->admin);
    $this->assertSame(1, $nudges->deliver());
    $this->assertSame(0, $nudges->deliver());
    $this->assertCount(1, $this->container->get('messenger')->messagesByType('warning'));
  }

  /**
   * The base settings form stores typed values and validates digest recipients.
   */
  public function testSettingsFormSavesTypedValuesAndAuthorizedRecipients(): void {
    $forms = $this->container->get('form_builder');
    $this->container->get('current_user')->setAccount($this->admin);
    $id = (int) $this->admin->id();
    $this->config('decionis.settings')->clear('budget_ms')->clear('digest')->save();
    $form = $forms->getForm(SettingsForm::class);
    $this->assertArrayNotHasKey('replay_concurrency', $form['advanced']);
    $this->assertSame(120, $form['advanced']['budget_ms']['#default_value']);
    $this->assertSame([], $form['digest']['recipients']['#default_value']);
    $state = (new FormState())->setValues([
      'budget_ms' => '275',
      'policy_choice' => '_other',
      'policy_version' => '  ' . str_repeat('a', 123) . '  ',
      'actions_mode' => [
        'order_acceptance' => ['failure' => 'closed'],
        'agent_tool' => ['failure' => 'open'],
        'refund_request' => ['failure' => 'open'],
      ],
      'digest' => ['enabled' => 1, 'day' => '4', 'recipients' => [['target_id' => $id], ['target_id' => $id]]],
    ]);
    $forms->submitForm(SettingsForm::class, $state);
    $this->assertSame([], $state->getErrors());
    $storage = $this->container->get('config.storage');
    $saved = $storage->read('decionis.settings');
    $this->assertSame(275, $saved['budget_ms']);
    $this->assertSame(str_repeat('a', 120), $saved['policy_version']);
    $this->assertSame('open', $saved['failure']['order_acceptance']);
    $this->assertSame('closed', $saved['failure']['agent_tool']);
    $this->assertSame('open', $saved['failure']['refund_request']);
    $this->assertTrue($saved['digest']['enabled']);
    $this->assertSame(4, $saved['digest']['day']);
    $this->assertSame([$id], $saved['digest']['recipients']);
    $form = $forms->getForm(SettingsForm::class);
    $this->assertSame($id, (int) $form['digest']['recipients']['#default_value'][0]->id());

    $viewer = User::create(['name' => 'digest-viewer', 'status' => 1]);
    $viewer->save();
    $invalid = (new FormState())->setValues(['digest' => ['enabled' => 1, 'day' => '1', 'recipients' => [['target_id' => $viewer->id()]]]]);
    $forms->submitForm(SettingsForm::class, $invalid);
    $this->assertArrayHasKey('digest][recipients', $invalid->getErrors());
    $this->assertSame($saved['digest'], $storage->read('decionis.settings')['digest']);
  }

  /**
   * Drupal mail gets one PII-free digest per week, only after explicit opt-in.
   */
  public function testWeeklyDigestOptInPermissionsAndDeduplication(): void {
    $this->entry();
    Decision::create([
      'action' => 'order_acceptance',
      'source' => 'live',
      'mode' => 'shadow',
      'effect' => 'proceeded',
      'verdict' => 'ESCALATE',
      'checkout' => TRUE,
      'at_stake' => 9000,
      'currency' => 'EUR',
      'save_confirmed' => 1,
      'connection_id' => $this->container->get(Settings::class)->connectionIdentity(),
    ])->save();
    $digest = $this->container->get(Digest::class);
    $this->assertSame(0, $digest->sendDue());
    $viewer = User::create(['name' => 'viewer-fixture', 'mail' => 'viewer@example.com', 'status' => 1]);
    $viewer->save();
    $this->config('decionis.settings')->set('digest.enabled', TRUE)
      ->set('digest.recipients', [(int) $this->admin->id(), (int) $viewer->id()])->set('digest.day', 0)->save();
    $this->assertSame(1, $digest->sendDue());
    $this->assertSame(0, $digest->sendDue());
    $mail = $this->container->get('state')->get('system.test_mail_collector');
    $this->assertCount(1, $mail);
    $this->assertSame('reviewer@example.com', $mail[0]['to']);
    $this->assertStringContainsString('96.00 EUR', $mail[0]['body']);
    $this->assertStringContainsString('Start enforcing:', $mail[0]['body']);
    $this->assertStringNotContainsString('synthetic-hash-only', $mail[0]['body']);
    $this->assertStringNotContainsString('reviewer@example.com', $mail[0]['body']);
    $this->assertStringNotContainsString('SKU-2', $mail[0]['body']);
    $this->assertStringNotContainsString('9,000', $mail[0]['body']);

    // Clearing the test receipt simulates another due week. Permission loss
    // still suppresses delivery, even though that uid remains opted in.
    $this->container->get('keyvalue')->get('decionis_digest')->deleteAll();
    $role = Role::load('reviewer');
    $role->revokePermission('administer decionis')->save();
    $this->assertSame(0, $digest->sendDue());
    $this->assertCount(1, $this->container->get('state')->get('system.test_mail_collector'));
  }

}
