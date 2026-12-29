<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Unit;

use Drupal\Core\Password\PasswordGeneratorInterface;
use Drupal\drupal_helpers\Helpers\User;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\Tests\drupal_helpers\Traits\HelperUnitTestTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the User helper service.
 */
#[CoversClass(User::class)]
class UserHelperTest extends TestCase {

  use HelperUnitTestTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->setUpHelperMocks();
  }

  /**
   * Tests which accounts returned by the storage an identifier matches.
   *
   * @dataProvider dataProviderAssignRolesComparesIdentifier
   */
  #[DataProvider('dataProviderAssignRolesComparesIdentifier')]
  public function testAssignRolesComparesIdentifier(string $identifier, string $property, string $stored, bool $expected): void {
    $user = $this->createMock(UserInterface::class);
    $user->method('getEmail')->willReturn($property === 'mail' ? $stored : 'other@example.com');
    $user->method('getAccountName')->willReturn($property === 'name' ? $stored : 'other');
    $user->expects($expected ? $this->once() : $this->never())->method('addRole')->with('editor');
    $user->expects($expected ? $this->once() : $this->never())->method('save');

    $storage = $this->mockStorage('user');
    $storage->expects($this->once())->method('loadByProperties')->with([$property => $identifier])->willReturn([2 => $user]);

    $helper = new User($this->entityTypeManager, $this->reporter, $this->createMock(PasswordGeneratorInterface::class));
    $helper->setStringTranslation($this->translation);
    $helper->assignRoles($identifier, ['editor']);

    $this->assertSame($expected ? Reporter::UPDATED : Reporter::SKIPPED, $this->reportedMessages()[0][0]);
  }

  /**
   * Data provider for testAssignRolesComparesIdentifier().
   *
   * @return array<string, array{string, string, string, bool}>
   *   The identifier, the property it is looked up by, the stored value and
   *   whether the account matches.
   */
  public static function dataProviderAssignRolesComparesIdentifier(): array {
    return [
      'same email' => ['jane@example.com', 'mail', 'jane@example.com', TRUE],
      'email in another case' => ['jane@example.com', 'mail', 'Jane@Example.com', TRUE],
      'email with an accent' => ['cafe@example.com', 'mail', 'café@example.com', FALSE],
      'same username' => ['jane', 'name', 'jane', TRUE],
      'username in another case' => ['jane', 'name', 'JANE', TRUE],
      'username with an accent' => ['cafe', 'name', 'café', FALSE],
    ];
  }

  /**
   * Tests that a 'roles' field throws before the user storage is used.
   *
   * @dataProvider dataProviderCreateRolesFieldThrows
   */
  #[DataProvider('dataProviderCreateRolesFieldThrows')]
  public function testCreateRolesFieldThrows(string $method, array $arguments): void {
    $this->entityTypeManager->expects($this->never())->method('getStorage');

    $helper = new User($this->entityTypeManager, $this->reporter, $this->createMock(PasswordGeneratorInterface::class));
    $helper->setStringTranslation($this->translation);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The user fields set "roles"; pass the roles in the "$roles" argument instead.');

    $helper->{$method}(...$arguments);
  }

  /**
   * Data provider for testCreateRolesFieldThrows().
   *
   * @return array<string, array{string, array<int, mixed>}>
   *   The method name and its arguments.
   */
  public static function dataProviderCreateRolesFieldThrows(): array {
    return [
      'create' => ['create', ['jane@example.com', [], ['roles' => ['editor']]]],
      'create, roles in both arguments' => ['create', ['jane@example.com', ['editor'], ['name' => 'jane', 'roles' => ['editor']]]],
      'create, empty roles' => ['create', ['jane@example.com', [], ['roles' => []]]],
      'create, NULL roles' => ['create', ['jane@example.com', [], ['roles' => NULL]]],
      'create, without skipping existing' => ['create', ['jane@example.com', [], ['roles' => ['editor']], FALSE]],
      'create multiple' => ['createMultiple', [['jane@example.com', 'john@example.com'], [], ['roles' => ['editor']]]],
      'create multiple, no emails' => ['createMultiple', [[], [], ['roles' => ['editor']]]],
    ];
  }

}
