<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Unit;

use Drupal\Core\Config\Config as CoreConfig;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\drupal_helpers\Helpers\Config;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\Tests\drupal_helpers\Traits\HelperUnitTestTrait;
use org\bovigo\vfs\vfsStream;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the Config helper service.
 */
#[CoversClass(Config::class)]
class ConfigHelperTest extends TestCase {

  use HelperUnitTestTrait;

  /**
   * The config factory mock.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected MockObject $configFactory;

  /**
   * The module extension list mock.
   *
   * @var \Drupal\Core\Extension\ModuleExtensionList&\PHPUnit\Framework\MockObject\MockObject
   */
  protected MockObject $moduleExtensionList;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->setUpHelperMocks();
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->moduleExtensionList = $this->createMock(ModuleExtensionList::class);
  }

  /**
   * Tests that an unconditional set writes without reading the live value.
   */
  public function testSetUnconditional(): void {
    $editable = $this->createMock(CoreConfig::class);
    $editable->expects($this->never())->method('get');
    $editable->expects($this->once())->method('set')->with('name', 'New')->willReturnSelf();
    $editable->expects($this->once())->method('save')->willReturnSelf();
    $this->configFactory->method('getEditable')->with('system.site')->willReturn($editable);

    $this->messenger->expects($this->once())->method('addStatus');

    $result = $this->createConfig()->set('system.site', 'name', 'New');

    $this->assertStringContainsString('Set', $result);
  }

  /**
   * Tests that a guarded set applies when the live value matches expected.
   */
  public function testSetGuardedMatchApplies(): void {
    $editable = $this->createMock(CoreConfig::class);
    $editable->method('get')->with('name')->willReturn('Old');
    $editable->expects($this->once())->method('set')->with('name', 'New')->willReturnSelf();
    $editable->expects($this->once())->method('save')->willReturnSelf();
    $this->configFactory->method('getEditable')->with('system.site')->willReturn($editable);

    $this->messenger->expects($this->once())->method('addStatus');

    $result = $this->createConfig()->set('system.site', 'name', 'New', 'Old');

    $this->assertStringContainsString('Set', $result);
    $this->assertStringContainsString('system.site', $result);
  }

  /**
   * Tests that a mismatch skips the write and warns with the difference.
   */
  public function testSetGuardedMismatchSkips(): void {
    $editable = $this->createMock(CoreConfig::class);
    $editable->method('get')->with('name')->willReturn('Actual');
    $editable->expects($this->never())->method('set');
    $editable->expects($this->never())->method('save');
    $this->configFactory->method('getEditable')->willReturn($editable);

    $this->messenger->expects($this->once())->method('addWarning');
    $this->messenger->expects($this->never())->method('addStatus');

    $result = $this->createConfig()->set('system.site', 'name', 'New', 'Expected');

    $this->assertStringContainsString('Actual', $result);
    $this->assertStringContainsString('Expected', $result);
  }

  /**
   * Tests that re-running once the value is set is an idempotent success.
   */
  public function testSetGuardedAlreadyApplied(): void {
    $editable = $this->createMock(CoreConfig::class);
    $editable->method('get')->with('name')->willReturn('New');
    $editable->expects($this->never())->method('set');
    $editable->expects($this->never())->method('save');
    $this->configFactory->method('getEditable')->willReturn($editable);

    $this->messenger->expects($this->once())->method('addStatus');
    $this->messenger->expects($this->never())->method('addWarning');

    $result = $this->createConfig()->set('system.site', 'name', 'New', 'Old');

    $this->assertStringContainsString('already set', $result);
  }

  /**
   * Tests that mismatch messages format each value type readably.
   *
   * @dataProvider dataProviderSetGuardedFormatsMismatchValue
   */
  #[DataProvider('dataProviderSetGuardedFormatsMismatchValue')]
  public function testSetGuardedFormatsMismatchValue(mixed $current, string $needle): void {
    $editable = $this->createMock(CoreConfig::class);
    $editable->method('get')->willReturn($current);
    $editable->expects($this->never())->method('set');
    $editable->expects($this->never())->method('save');
    $this->configFactory->method('getEditable')->willReturn($editable);

    $this->messenger->expects($this->once())->method('addWarning');

    $result = $this->createConfig()->set('config', 'key', '__value__', '__expected__');

    $this->assertStringContainsString($needle, $result);
    $this->assertStringNotContainsString("\n", $result);
  }

  /**
   * Data provider for testSetGuardedFormatsMismatchValue().
   *
   * @return array<string, array{mixed, string}>
   *   Each case is the live value and the token expected in the message.
   */
  public static function dataProviderSetGuardedFormatsMismatchValue(): array {
    return [
      'boolean true' => [TRUE, 'TRUE'],
      'boolean false' => [FALSE, 'FALSE'],
      'null' => [NULL, 'NULL'],
      'integer' => [42, '42'],
      'float' => [3.5, '3.5'],
      'string' => ['zzz', 'zzz'],
      'array' => [['x' => 7], 'x: 7'],
      'multiline string' => ["first\nsecond", 'first\nsecond'],
    ];
  }

  /**
   * Tests that setting the front page reports a single message.
   *
   * @dataProvider dataProviderSetFrontPage
   */
  #[DataProvider('dataProviderSetFrontPage')]
  public function testSetFrontPage(string $path, string $expected): void {
    $editable = $this->createMock(CoreConfig::class);
    $editable->expects($this->once())->method('set')->with('page.front', $expected)->willReturnSelf();
    $editable->method('save')->willReturnSelf();
    $this->configFactory->method('getEditable')->with('system.site')->willReturn($editable);

    $this->messenger->expects($this->once())->method('addStatus');

    $this->createConfig()->setFrontPage($path);

    $this->assertSame([[Reporter::UPDATED, 'Set "page.front" in "system.site".']], $this->reportedMessages());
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
   * Tests that importing a YAML file without a mapping throws without saving.
   *
   * @dataProvider dataProviderImportWithoutMapping
   */
  #[DataProvider('dataProviderImportWithoutMapping')]
  public function testImportWithoutMapping(string $content): void {
    vfsStream::setup('module', NULL, ['config' => ['install' => ['my.config.yml' => $content]]]);
    $this->moduleExtensionList->method('getPath')->with('my_module')->willReturn(vfsStream::url('module'));
    $this->configFactory->expects($this->never())->method('getEditable');

    try {
      $this->createConfig()->import('my_module', 'my.config');
      $this->fail('Expected a RuntimeException for a file without a mapping.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('Config file "vfs://module/config/install/my.config.yml" does not contain a mapping.', $exception->getMessage());
    }

    $this->assertSame([], $this->reportedMessages());
  }

  /**
   * Tests that importing a missing YAML file throws without saving.
   */
  public function testImportMissingFile(): void {
    vfsStream::setup('module', NULL, ['config' => ['install' => []]]);
    $this->moduleExtensionList->method('getPath')->with('my_module')->willReturn(vfsStream::url('module'));
    $this->configFactory->expects($this->never())->method('getEditable');

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Config file "vfs://module/config/install/my.config.yml" not found.');

    $this->createConfig()->import('my_module', 'my.config');
  }

  /**
   * Data provider for testImportWithoutMapping().
   *
   * @return array<string, array{string}>
   *   YAML file content that does not parse to a mapping.
   */
  public static function dataProviderImportWithoutMapping(): array {
    return [
      'empty file' => [''],
      'comment only' => ["# Nothing here.\n"],
      'scalar' => ["just a string\n"],
    ];
  }

  /**
   * Tests that a name outside the module's config directory throws.
   *
   * @dataProvider dataProviderImportInvalidSegment
   */
  #[DataProvider('dataProviderImportInvalidSegment')]
  public function testImportInvalidSegment(string $config_name, string $subdirectory, string $expected_message): void {
    $this->moduleExtensionList->expects($this->never())->method('getPath');
    $this->configFactory->expects($this->never())->method('getEditable');

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage($expected_message);

    $this->createConfig()->import('my_module', $config_name, $subdirectory);
  }

  /**
   * Data provider for testImportInvalidSegment().
   *
   * @return array<string, array{string, string, string}>
   *   Config name, subdirectory and the expected exception message.
   */
  public static function dataProviderImportInvalidSegment(): array {
    return [
      'name with slash' => ['../../other/config/install/my.config', 'install', 'Invalid config name "../../other/config/install/my.config": it must be a single path segment.'],
      'name with backslash' => ['..\\my.config', 'install', 'Invalid config name "..\\my.config": it must be a single path segment.'],
      'name with null byte' => ["my.config\0", 'install', "Invalid config name \"my.config\0\": it must be a single path segment."],
      'empty name' => ['', 'install', 'Invalid config name "": it must be a single path segment.'],
      'parent subdirectory' => ['my.config', '..', 'Invalid subdirectory "..": it must be a single path segment.'],
      'current subdirectory' => ['my.config', '.', 'Invalid subdirectory ".": it must be a single path segment.'],
      'empty subdirectory' => ['my.config', '', 'Invalid subdirectory "": it must be a single path segment.'],
      'nested subdirectory' => ['my.config', 'install/../..', 'Invalid subdirectory "install/../..": it must be a single path segment.'],
    ];
  }

  /**
   * Build a Config helper with the mocked dependencies.
   */
  protected function createConfig(): Config {
    $config = new Config($this->configFactory, $this->moduleExtensionList, $this->reporter);
    $config->setStringTranslation($this->translation);

    return $config;
  }

}
