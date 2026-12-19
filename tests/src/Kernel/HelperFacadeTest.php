<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\drupal_helpers\Helpers\HelperBase;
use Drupal\drupal_helpers\Helper;
use Drupal\drupal_helpers\Helpers\Alias;
use Drupal\drupal_helpers\Helpers\Block;
use Drupal\drupal_helpers\Helpers\Config;
use Drupal\drupal_helpers\Helpers\Display;
use Drupal\drupal_helpers\Helpers\Entity;
use Drupal\drupal_helpers\Helpers\Field;
use Drupal\drupal_helpers\Helpers\Menu;
use Drupal\drupal_helpers\Helpers\Module;
use Drupal\drupal_helpers\Helpers\Redirect;
use Drupal\drupal_helpers\Helpers\Role;
use Drupal\drupal_helpers\Helpers\Term;
use Drupal\drupal_helpers\Helpers\Translation;
use Drupal\drupal_helpers\Helpers\User;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\drupal_helpers\Traits\HelperKernelTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Kernel tests for the Helper facade.
 */
#[CoversClass(Helper::class)]
#[RunTestsInSeparateProcesses]
class HelperFacadeTest extends KernelTestBase {

  use HelperKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['drupal_helpers', 'system', 'taxonomy', 'menu_link_content', 'link', 'node', 'user', 'field', 'text', 'filter', 'redirect', 'path_alias', 'block'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('menu_link_content');
    $this->installEntitySchema('redirect');
    $this->installEntitySchema('path_alias');
    $this->installConfig(['system']);
  }

  /**
   * Tests that each facade method returns the correct service type.
   *
   * @dataProvider dataProviderServiceResolution
   */
  #[DataProvider('dataProviderServiceResolution')]
  public function testServiceResolution(string $method, string $expected_class): void {
    $instance = Helper::$method();

    /** @phpstan-ignore argument.type */
    $this->assertInstanceOf($expected_class, $instance);
  }

  /**
   * Data provider for testServiceResolution().
   */
  public static function dataProviderServiceResolution(): array {
    return [
      'term' => ['term', Term::class],
      'menu' => ['menu', Menu::class],
      'field' => ['field', Field::class],
      'entity' => ['entity', Entity::class],
      'config' => ['config', Config::class],
      'user' => ['user', User::class],
      'redirect' => ['redirect', Redirect::class],
      'alias' => ['alias', Alias::class],
      'block' => ['block', Block::class],
      'role' => ['role', Role::class],
      'display' => ['display', Display::class],
      'module' => ['module', Module::class],
      'translation' => ['translation', Translation::class],
    ];
  }

  /**
   * Tests that every sandboxed call returns a new clone bound to the sandbox.
   */
  public function testSandboxCloning(): void {
    $sandbox = [];
    $first = Helper::entity($sandbox);
    $second = Helper::entity($sandbox);

    $this->assertNotSame($first, $second);
    $this->assertNotSame(Helper::entity(), $first);
    $this->assertSame([], $sandbox);

    $sandbox['marker'] = 'shared';

    $this->assertSame(['marker' => 'shared'], $this->sandboxOf($first));
    $this->assertSame(['marker' => 'shared'], $this->sandboxOf($second));
    $this->assertNull($this->sandboxOf(Helper::entity()));
  }

  /**
   * Tests that every sandboxed call applies its own batch size.
   *
   * @dataProvider dataProviderSandboxBatchSize
   */
  #[DataProvider('dataProviderSandboxBatchSize')]
  public function testSandboxBatchSize(string $method): void {
    $sandbox = [];
    $first = Helper::$method($sandbox, 25);
    $second = Helper::$method($sandbox, 10);
    $third = Helper::$method($sandbox);

    $this->assertSame(25, $this->batchSizeOf($first));
    $this->assertSame(10, $this->batchSizeOf($second));
    $this->assertSame(50, $this->batchSizeOf($third));
    $this->assertSame(50, $this->batchSizeOf(Helper::$method()));
  }

  /**
   * Data provider for testSandboxBatchSize().
   */
  public static function dataProviderSandboxBatchSize(): array {
    return [
      'entity' => ['entity'],
      'term' => ['term'],
      'role' => ['role'],
    ];
  }

  /**
   * Tests that calling without sandbox returns the service directly.
   */
  public function testWithoutSandbox(): void {
    $instance_a = Helper::entity();
    $instance_b = Helper::entity();

    $this->assertSame($instance_a, $instance_b);
    $this->assertSame($this->container->get('drupal_helpers.entity'), $instance_a);
  }

  /**
   * Tests that batched calls through separate clones share 1 sandbox.
   */
  public function testSandboxClonesRunSequentially(): void {
    $this->createVocabularyFixture();
    Helper::term()->createTree('tags', ['A', 'B', 'C']);
    $this->reporter()->reset();

    $processed = [];
    $results = $this->runBatch(function (array &$sandbox) use (&$processed): array {
      return [
        Helper::entity($sandbox, 2)->batch([1, 2, 3], function (int $item) use (&$processed): void {
          $processed[] = $item;
        }, 'numbers'),
        Helper::term($sandbox, 2)->deleteAll('tags'),
      ];
    });

    $this->assertSame(['Processed 3 numbers.', 'Processed 3 taxonomy_term entities.'], $results);
    $this->assertSame(3, $this->batchInvocations);
    $this->assertSame([1, 2, 3], $processed);
    $this->assertSame([], Helper::term()->exportTree('tags'));
    $this->assertSame('Deleted 3, processed 3.', Helper::report());
  }

  /**
   * Tests that redirect works when the redirect module is installed.
   */
  public function testRequirementCheckingPasses(): void {
    $instance = Helper::redirect();

    /** @phpstan-ignore method.alreadyNarrowedType */
    $this->assertInstanceOf(Redirect::class, $instance);
  }

  /**
   * Tests that checkRequirements throws when a required module is missing.
   */
  public function testRequirementCheckingFails(): void {
    $helper = $this->createMock(HelperBase::class);
    $helper->method('requiredModules')->willReturn(['nonexistent_module']);

    $method = new \ReflectionMethod(Helper::class, 'checkRequirements');

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Required modules not installed: nonexistent_module');
    $method->invoke(NULL, $helper);
  }

  /**
   * Tests that the translation helper fails clearly without the locale module.
   */
  public function testTranslationRequiresLocale(): void {
    $translation = Helper::translation();
    $this->assertSame($this->container->get('drupal_helpers.translation'), $translation);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('The "locale.storage" service is required; enable the locale module.');

    $translation->set('fr', 'Submit', 'Envoyer');
  }

  /**
   * Read the sandbox bound to a helper instance.
   *
   * @param object $instance
   *   The helper instance.
   *
   * @return array|null
   *   The bound sandbox, or NULL when unbound.
   */
  protected function sandboxOf(object $instance): ?array {
    return (new \ReflectionProperty($instance, 'sandbox'))->getValue($instance);
  }

  /**
   * Read the batch size of a helper instance.
   *
   * @param object $instance
   *   The helper instance.
   *
   * @return int
   *   The batch size.
   */
  protected function batchSizeOf(object $instance): int {
    return (new \ReflectionProperty($instance, 'batchSize'))->getValue($instance);
  }

}
