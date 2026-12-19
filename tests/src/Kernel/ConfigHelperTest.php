<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Kernel;

use Drupal\drupal_helpers\Helpers\Config;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\drupal_helpers\Traits\HelperKernelTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the Config helper service.
 */
#[CoversClass(Config::class)]
#[RunTestsInSeparateProcesses]
class ConfigHelperTest extends KernelTestBase {

  use HelperKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['drupal_helpers', 'system'];

  /**
   * The config helper service.
   */
  protected Config $configHelper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // The tests write config objects that have no schema. Drupal 12 types
    // this property and earlier cores do not, so it is assigned rather than
    // redeclared.
    $this->strictConfigSchema = FALSE;

    parent::setUp();

    $this->installConfig(['system']);

    $this->configHelper = $this->container->get('drupal_helpers.config');
  }

  /**
   * Tests setting a config value.
   */
  public function testSet(): void {
    $result = $this->configHelper->set('system.site', 'name', 'Test Site');

    $value = $this->config('system.site')->get('name');
    $this->assertEquals('Test Site', $value);
    $this->assertSame('Set "name" in "system.site".', $result);
  }

  /**
   * Tests getting a config value.
   */
  public function testGet(): void {
    $this->configHelper->set('system.site', 'name', 'Get Test');

    $value = $this->configHelper->get('system.site', 'name');
    $this->assertEquals('Get Test', $value);
  }

  /**
   * Tests deleting a config object.
   */
  public function testDelete(): void {
    $this->configHelper->set('drupal_helpers.test_delete', 'key', 'value');

    $this->configHelper->delete('drupal_helpers.test_delete');

    $config = $this->config('drupal_helpers.test_delete');
    $this->assertTrue($config->isNew());
  }

  /**
   * Tests deleting a non-existent config produces a warning.
   */
  public function testDeleteNonExistent(): void {
    $this->configHelper->delete('drupal_helpers.nonexistent');

    $this->assertSame(['Config "drupal_helpers.nonexistent" does not exist - skipped.'], $this->messengerMessages('warning'));
  }

  /**
   * Tests importing a config from a module's config/install directory.
   */
  public function testImport(): void {
    $this->configHelper->delete('system.logging');

    $this->configHelper->import('system', 'system.logging');

    $config = $this->config('system.logging');
    $this->assertFalse($config->isNew());
    $this->assertEquals('hide', $config->get('error_level'));
  }

  /**
   * Tests importing a missing config file produces an error message.
   */
  public function testImportMissingFile(): void {
    $this->configHelper->import('drupal_helpers', 'drupal_helpers.does_not_exist');

    $path = $this->container->get('extension.list.module')->getPath('drupal_helpers') . '/config/install/drupal_helpers.does_not_exist.yml';
    $this->assertSame([sprintf('Config file "%s" not found.', $path)], $this->messengerMessages('error'));
    $this->assertSame(1, $this->reporter()->count(Reporter::FAILED));
  }

  /**
   * Tests importing multiple configs at once.
   */
  public function testImportMultiple(): void {
    $this->configHelper->delete('system.logging');
    $this->configHelper->delete('system.cron');

    $this->configHelper->importMultiple('system', [
      'system.logging',
      'system.cron',
    ]);

    $logging = $this->config('system.logging');
    $this->assertFalse($logging->isNew());
    $this->assertEquals('hide', $logging->get('error_level'));

    $cron = $this->config('system.cron');
    $this->assertFalse($cron->isNew());
    $this->assertTrue($cron->get('logging'));
  }

  /**
   * Tests setting the front page path reports 1 update.
   *
   * @dataProvider dataProviderSetFrontPage
   */
  #[DataProvider('dataProviderSetFrontPage')]
  public function testSetFrontPage(string $path, string $expected): void {
    $this->configHelper->setFrontPage($path);

    $this->assertEquals($expected, $this->config('system.site')->get('page.front'));
    $this->assertSame([[Reporter::UPDATED, 'Set "page.front" in "system.site".']], $this->reportedMessages());
    $this->assertSame(['Set "page.front" in "system.site".'], $this->messengerMessages('status'));
  }

  /**
   * Data provider for testSetFrontPage().
   *
   * @return array<string, array{string, string}>
   *   The path passed and the path stored.
   */
  public static function dataProviderSetFrontPage(): array {
    return [
      'leading slash' => ['/node/1', '/node/1'],
      'no leading slash' => ['node/2', '/node/2'],
    ];
  }

  /**
   * Tests that a guarded set applies when the live value matches.
   */
  public function testSetGuardedMatch(): void {
    $this->configHelper->set('system.site', 'name', 'Original');

    $result = $this->configHelper->set('system.site', 'name', 'Updated', 'Original');

    $this->assertEquals('Updated', $this->config('system.site')->get('name'));
    $this->assertStringContainsString('Set', $result);
    $this->assertStringContainsString('system.site', $result);
  }

  /**
   * Tests that a guarded set is skipped and reported when the value differs.
   */
  public function testSetGuardedMismatch(): void {
    $this->configHelper->set('system.site', 'name', 'Actual');

    $result = $this->configHelper->set('system.site', 'name', 'Updated', 'Expected');

    $this->assertEquals('Actual', $this->config('system.site')->get('name'));

    $expected = 'Value "name" in "system.site" is "Actual" but expected "Expected" - skipped.';
    $this->assertSame([$expected], $this->messengerMessages('warning'));
    $this->assertSame($expected, $result);
  }

  /**
   * Tests that re-running once the value is set is a no-op reporting success.
   */
  public function testSetGuardedAlreadyApplied(): void {
    $this->configHelper->set('system.site', 'name', 'Target');

    $result = $this->configHelper->set('system.site', 'name', 'Target', 'Anything');

    $this->assertEquals('Target', $this->config('system.site')->get('name'));
    $this->assertStringContainsString('already set', $result);

    // An idempotent no-op is a success, not a warning.
    $warnings = $this->container->get('messenger')->messagesByType('warning');
    $this->assertEmpty($warnings);
  }

  /**
   * Tests that the guard applies and skips for nested config structures.
   */
  public function testSetGuardedNestedStructure(): void {
    $this->configHelper->set('drupal_helpers.test_guard', 'data', ['a' => 1, 'b' => 2]);

    // A match on the whole nested structure applies the change.
    $this->configHelper->set('drupal_helpers.test_guard', 'data', ['a' => 1, 'b' => 3], ['a' => 1, 'b' => 2]);
    $this->assertEquals(['a' => 1, 'b' => 3], $this->config('drupal_helpers.test_guard')->get('data'));

    // A mismatch on a nested structure leaves the value untouched and reports
    // both values in full as inline YAML.
    $result = $this->configHelper->set('drupal_helpers.test_guard', 'data', ['a' => 1, 'b' => 99], ['a' => 9]);
    $this->assertEquals(['a' => 1, 'b' => 3], $this->config('drupal_helpers.test_guard')->get('data'));
    $this->assertStringContainsString('{ a: 9 }', $result);
    $this->assertStringContainsString('{ a: 1, b: 3 }', $result);
  }

  /**
   * Tests that guarding an unset key reports the missing current value.
   */
  public function testSetGuardedMissingKey(): void {
    $result = $this->configHelper->set('drupal_helpers.test_guard', 'absent', 'Updated', 'Expected');

    $this->assertNull($this->config('drupal_helpers.test_guard')->get('absent'));
    $this->assertStringContainsString('NULL', $result);
  }

  /**
   * Tests that NULL is a valid expected value that still enables the guard.
   */
  public function testSetGuardedExpectsNull(): void {
    // The key is unset, so its live value is NULL; guarding on NULL applies.
    $applied = $this->configHelper->set('drupal_helpers.test_guard', 'flag', TRUE, NULL);
    $this->assertTrue($this->config('drupal_helpers.test_guard')->get('flag'));
    $this->assertStringContainsString('Set', $applied);

    // The value is now TRUE, so guarding on NULL is a mismatch, not a write.
    $this->configHelper->set('drupal_helpers.test_guard', 'flag', FALSE, NULL);
    $this->assertTrue($this->config('drupal_helpers.test_guard')->get('flag'));

    $this->assertSame(['Value "flag" in "drupal_helpers.test_guard" is "TRUE" but expected "NULL" - skipped.'], $this->messengerMessages('warning'));
  }

}
