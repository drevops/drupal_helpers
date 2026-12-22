<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Kernel;

use Drupal\drupal_helpers\Helpers\User;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\drupal_helpers\Traits\HelperKernelTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the User helper service.
 */
#[CoversClass(User::class)]
#[RunTestsInSeparateProcesses]
class UserHelperTest extends KernelTestBase {

  use HelperKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['drupal_helpers', 'system', 'user'];

  /**
   * The user helper service.
   */
  protected User $userHelper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installConfig(['user']);

    $role_storage = $this->container->get('entity_type.manager')->getStorage('user_role');
    $role_storage->create(['id' => 'editor', 'label' => 'Editor'])->save();
    $role_storage->create(['id' => 'administrator', 'label' => 'Administrator'])->save();

    $this->userHelper = $this->container->get('drupal_helpers.user');
  }

  /**
   * Tests that requiredModules returns the user module.
   */
  public function testRequiredModules(): void {
    $this->assertEquals(['user'], $this->userHelper->requiredModules());
  }

  /**
   * Tests creating a user with email and roles.
   */
  public function testCreate(): void {
    $user = $this->userHelper->create('admin@example.com', ['editor', 'administrator']);

    $this->assertNotNull($user->id());
    $this->assertEquals('admin@example.com', $user->getEmail());
    $this->assertEquals('admin@example.com', $user->getAccountName());
    $this->assertEquals(1, (int) $user->get('status')->value);
    $this->assertTrue($user->hasRole('editor'));
    $this->assertTrue($user->hasRole('administrator'));
  }

  /**
   * Tests creating a user with custom name and inactive status.
   */
  public function testCreateWithCustomFields(): void {
    $user = $this->userHelper->create('custom@example.com', [], [
      'name' => 'custom_user',
      'status' => 0,
    ]);

    $this->assertEquals('custom_user', $user->getAccountName());
    $this->assertEquals(0, (int) $user->get('status')->value);
    $this->assertEquals('custom@example.com', $user->getEmail());
  }

  /**
   * Tests creating multiple users at once.
   */
  public function testCreateMultiple(): void {
    $users = $this->userHelper->createMultiple([
      'user1@example.com',
      'user2@example.com',
      'user3@example.com',
    ], ['editor']);

    $this->assertCount(3, $users);

    foreach ($users as $user) {
      $this->assertTrue($user->hasRole('editor'));
    }

    $this->assertEquals('user1@example.com', $users[0]->getEmail());
    $this->assertEquals('user2@example.com', $users[1]->getEmail());
    $this->assertEquals('user3@example.com', $users[2]->getEmail());
  }

  /**
   * Tests assigning roles to an existing user.
   */
  public function testAssignRoles(): void {
    $user = $this->userHelper->create('noroles@example.com');

    $this->assertFalse($user->hasRole('editor'));
    $this->assertFalse($user->hasRole('administrator'));

    $this->userHelper->assignRoles('noroles@example.com', ['editor', 'administrator']);

    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache([$user->id()]);
    $reloaded = $storage->load($user->id());

    $this->assertTrue($reloaded->hasRole('editor'));
    $this->assertTrue($reloaded->hasRole('administrator'));
    $this->assertContains([Reporter::UPDATED, 'Assigned 2 roles to user "noroles@example.com".'], $this->reportedMessages());
  }

  /**
   * Tests that assigning 1 role reports the singular form.
   */
  public function testAssignSingleRole(): void {
    $this->userHelper->create('single@example.com');

    $this->userHelper->assignRoles('single@example.com', ['editor']);

    $this->assertContains([Reporter::UPDATED, 'Assigned 1 role to user "single@example.com".'], $this->reportedMessages());
  }

  /**
   * Tests assigning roles to a non-existent user produces a warning.
   */
  public function testAssignRolesUserNotFound(): void {
    $this->userHelper->assignRoles('ghost@example.com', ['editor']);

    $this->assertSame(['User "ghost@example.com" not found - skipped.'], $this->messengerMessages('warning'));
  }

  /**
   * Tests removing roles from an existing user.
   */
  public function testRemoveRoles(): void {
    $user = $this->userHelper->create('roled@example.com', ['editor', 'administrator']);

    $this->assertTrue($user->hasRole('editor'));
    $this->assertTrue($user->hasRole('administrator'));

    $this->userHelper->removeRoles('roled@example.com', ['editor', 'administrator']);

    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache([$user->id()]);
    $reloaded = $storage->load($user->id());

    $this->assertFalse($reloaded->hasRole('editor'));
    $this->assertFalse($reloaded->hasRole('administrator'));
    $this->assertContains([Reporter::UPDATED, 'Removed 2 roles from user "roled@example.com".'], $this->reportedMessages());
  }

  /**
   * Tests removing roles from a non-existent user produces a warning.
   */
  public function testRemoveRolesUserNotFound(): void {
    $this->userHelper->removeRoles('phantom@example.com', ['editor']);

    $this->assertSame(['User "phantom@example.com" not found - skipped.'], $this->messengerMessages('warning'));
  }

  /**
   * Tests that an email identifier never matches another account's username.
   *
   * @dataProvider dataProviderRoleMethodsIgnoreUsernameForEmail
   */
  #[DataProvider('dataProviderRoleMethodsIgnoreUsernameForEmail')]
  public function testRoleMethodsIgnoreUsernameForEmail(string $method): void {
    $other = $this->userHelper->create('other@example.com', ['editor'], ['name' => 'target@example.com']);
    $this->reporter()->reset();

    $this->userHelper->{$method}('target@example.com', ['editor', 'administrator']);

    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache([$other->id()]);
    $reloaded = $storage->load($other->id());

    $this->assertTrue($reloaded->hasRole('editor'));
    $this->assertFalse($reloaded->hasRole('administrator'));
    $this->assertSame(['User "target@example.com" not found - skipped.'], $this->messengerMessages('warning'));
  }

  /**
   * Data provider for testRoleMethodsIgnoreUsernameForEmail().
   *
   * @return array<string, array{string}>
   *   The role method name.
   */
  public static function dataProviderRoleMethodsIgnoreUsernameForEmail(): array {
    return [
      'assign' => ['assignRoles'],
      'remove' => ['removeRoles'],
    ];
  }

  /**
   * Tests that an identifier without '@' matches the username.
   *
   * @dataProvider dataProviderRoleMethodsMatchUsername
   */
  #[DataProvider('dataProviderRoleMethodsMatchUsername')]
  public function testRoleMethodsMatchUsername(string $method, array $initial_roles, bool $expected_role): void {
    $user = $this->userHelper->create('jane@example.com', $initial_roles, ['name' => 'jane']);

    $this->userHelper->{$method}('jane', ['administrator']);

    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache([$user->id()]);
    $reloaded = $storage->load($user->id());

    $this->assertSame($expected_role, $reloaded->hasRole('administrator'));
    $this->assertSame([], $this->messengerMessages('warning'));
  }

  /**
   * Data provider for testRoleMethodsMatchUsername().
   *
   * @return array<string, array{string, string[], bool}>
   *   The role method name, the account's initial roles and whether the
   *   account has the role afterwards.
   */
  public static function dataProviderRoleMethodsMatchUsername(): array {
    return [
      'assign' => ['assignRoles', [], TRUE],
      'remove' => ['removeRoles', ['administrator'], FALSE],
    ];
  }

  /**
   * Tests that an email shared by more than 1 account throws.
   *
   * @dataProvider dataProviderRoleMethodsDuplicateEmailThrows
   */
  #[DataProvider('dataProviderRoleMethodsDuplicateEmailThrows')]
  public function testRoleMethodsDuplicateEmailThrows(string $method): void {
    $this->userHelper->create('shared@example.com', [], ['name' => 'first']);
    $this->userHelper->create('shared@example.com', [], ['name' => 'second'], FALSE);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Cannot find user "shared@example.com": 2 accounts use that email.');

    $this->userHelper->{$method}('shared@example.com', ['editor']);
  }

  /**
   * Data provider for testRoleMethodsDuplicateEmailThrows().
   *
   * @return array<string, array{string}>
   *   The role method name.
   */
  public static function dataProviderRoleMethodsDuplicateEmailThrows(): array {
    return [
      'assign' => ['assignRoles'],
      'remove' => ['removeRoles'],
    ];
  }

  /**
   * Tests that creating an account matching an existing one returns it.
   */
  public function testCreateSkipsExisting(): void {
    $existing = $this->userHelper->create('jane@example.com', [], ['name' => 'jane']);
    $this->reporter()->reset();

    $user = $this->userHelper->create('jane@example.com', ['editor'], ['name' => 'jane']);

    $this->assertSame($existing->id(), $user->id());
    $this->assertFalse($user->hasRole('editor'));
    $this->assertSame([[Reporter::SKIPPED, 'User "jane" already exists - skipped.']], $this->reportedMessages());
    $this->assertCount(1, $this->container->get('entity_type.manager')->getStorage('user')->loadMultiple());
  }

  /**
   * Tests that an account sharing only the name or the email is not reused.
   *
   * @dataProvider dataProviderCreatePartialMatchThrows
   */
  #[DataProvider('dataProviderCreatePartialMatchThrows')]
  public function testCreatePartialMatchThrows(string $email, array $fields, string $expected_message): void {
    $this->userHelper->create('jane@example.com', [], ['name' => 'jane']);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage($expected_message);

    $this->userHelper->create($email, ['editor'], $fields);
  }

  /**
   * Data provider for testCreatePartialMatchThrows().
   *
   * @return array<string, array{string, array<string, string>, string}>
   *   Email, extra fields and the expected exception message.
   */
  public static function dataProviderCreatePartialMatchThrows(): array {
    return [
      'same email, default name' => ['jane@example.com', [], 'Cannot create user "jane@example.com" <jane@example.com>: another account already uses that username or email.'],
      'same name, other email' => ['other@example.com', ['name' => 'jane'], 'Cannot create user "jane" <other@example.com>: another account already uses that username or email.'],
      'same email, other name' => ['jane@example.com', ['name' => 'someone'], 'Cannot create user "someone" <jane@example.com>: another account already uses that username or email.'],
    ];
  }

  /**
   * Tests that creating without skipping existing accounts makes a new one.
   */
  public function testCreateWithoutSkippingExisting(): void {
    $existing = $this->userHelper->create('jane@example.com', [], ['name' => 'jane']);

    $user = $this->userHelper->create('jane@example.com', [], ['name' => 'jane_doe'], FALSE);

    $this->assertNotSame($existing->id(), $user->id());
    $this->assertSame(2, $this->reporter()->count(Reporter::CREATED));
    $this->assertCount(2, $this->container->get('entity_type.manager')->getStorage('user')->loadMultiple());
  }

  /**
   * Tests that creating multiple users returns existing accounts in place.
   */
  public function testCreateMultipleSkipsExisting(): void {
    $existing = $this->userHelper->create('user2@example.com');

    $users = $this->userHelper->createMultiple(['user1@example.com', 'user2@example.com']);

    $this->assertCount(2, $users);
    $this->assertSame($existing->id(), $users[1]->id());
    $this->assertSame(2, $this->reporter()->count(Reporter::CREATED));
    $this->assertSame(1, $this->reporter()->count(Reporter::SKIPPED));
  }

}
