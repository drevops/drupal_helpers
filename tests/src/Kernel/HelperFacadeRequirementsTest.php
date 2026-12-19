<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Kernel;

use Drupal\drupal_helpers\Helper;
use Drupal\drupal_helpers\Helpers\Config;
use Drupal\drupal_helpers\Helpers\Display;
use Drupal\drupal_helpers\Helpers\Entity;
use Drupal\drupal_helpers\Helpers\Module;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the facade requirement check with no helper module.
 */
#[CoversClass(Helper::class)]
#[RunTestsInSeparateProcesses]
class HelperFacadeRequirementsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['drupal_helpers', 'system'];

  /**
   * Tests that the facade names the module a helper is missing.
   *
   * @dataProvider dataProviderMissingModule
   */
  #[DataProvider('dataProviderMissingModule')]
  public function testMissingModule(string $method, string $module): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage(sprintf('Required modules not installed: %s.', $module));

    Helper::$method();
  }

  /**
   * Data provider for testMissingModule().
   */
  public static function dataProviderMissingModule(): array {
    return [
      'alias' => ['alias', 'path_alias'],
      'block' => ['block', 'block'],
      'field' => ['field', 'field'],
      'menu' => ['menu', 'menu_link_content'],
      'redirect' => ['redirect', 'redirect'],
      'role' => ['role', 'user'],
      'term' => ['term', 'taxonomy'],
      'translation' => ['translation', 'locale'],
      'user' => ['user', 'user'],
    ];
  }

  /**
   * Tests that helpers with no declared module resolve without one.
   *
   * @dataProvider dataProviderNoModule
   */
  #[DataProvider('dataProviderNoModule')]
  public function testNoModule(string $method, string $expected_class): void {
    /** @phpstan-ignore argument.type */
    $this->assertInstanceOf($expected_class, Helper::$method());
  }

  /**
   * Data provider for testNoModule().
   */
  public static function dataProviderNoModule(): array {
    return [
      'config' => ['config', Config::class],
      'display' => ['display', Display::class],
      'entity' => ['entity', Entity::class],
      'module' => ['module', Module::class],
    ];
  }

}
