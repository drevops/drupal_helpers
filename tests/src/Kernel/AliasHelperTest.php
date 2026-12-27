<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Kernel;

use Drupal\Component\Utility\Html;
use Drupal\Core\Language\LanguageInterface;
use Drupal\drupal_helpers\Helper;
use Drupal\drupal_helpers\Helpers\Alias;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\KernelTests\KernelTestBase;
use Drupal\path_alias\PathAliasInterface;
use Drupal\Tests\drupal_helpers\Traits\HelperKernelTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the Alias helper service.
 */
#[CoversClass(Alias::class)]
#[RunTestsInSeparateProcesses]
class AliasHelperTest extends KernelTestBase {

  use HelperKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['drupal_helpers', 'system', 'path_alias', 'user'];

  /**
   * The alias helper service.
   */
  protected Alias $aliasHelper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('user');
    $this->installConfig(['system']);

    $this->aliasHelper = $this->container->get('drupal_helpers.alias');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->removeTempFiles();

    parent::tearDown();
  }

  /**
   * Tests that an export doubles every quote and imports unchanged.
   *
   * @dataProvider dataProviderExportQuoting
   */
  #[DataProvider('dataProviderExportQuoting')]
  public function testExportQuoting(string $alias, string $expected_cell): void {
    $this->aliasHelper->create('/node/1', $alias);
    $this->aliasHelper->create('/node/2', '/plain');

    $csv_path = $this->tempFile();
    $this->aliasHelper->exportToCsv($csv_path);

    $this->assertSame("/node/1," . $expected_cell . ",und\n/node/2,/plain,und\n", file_get_contents($csv_path));
    $this->assertSame('Skipped 2.', $this->aliasHelper->importFromCsv($csv_path));
  }

  /**
   * Data provider for testExportQuoting().
   *
   * @return array<string, array{string, string}>
   *   The alias and its cell in the CSV file.
   */
  public static function dataProviderExportQuoting(): array {
    return [
      'quote' => ['/a"b', '"/a""b"'],
      'backslash and quote' => ['/a\\",=1+1,\\"', '"/a\\"",=1+1,\\"""'],
      'semicolon' => ['/a;=1+1;b', "/a;'=1+1;b"],
    ];
  }

  /**
   * Tests that requiredModules returns the path_alias module.
   */
  public function testRequiredModules(): void {
    $this->assertEquals(['path_alias'], $this->aliasHelper->requiredModules());
  }

  /**
   * Tests creating an alias.
   */
  public function testCreate(): void {
    $alias = $this->aliasHelper->create('/node/1', '/about-us');

    $this->assertEquals('/node/1', $alias->getPath());
    $this->assertEquals('/about-us', $alias->getAlias());
    $this->assertEquals(LanguageInterface::LANGCODE_NOT_SPECIFIED, $alias->get('langcode')->value);
  }

  /**
   * Tests creating an alias with an explicit langcode.
   */
  public function testCreateWithLangcode(): void {
    $alias = $this->aliasHelper->create('/node/2', '/a-propos', 'fr');

    $this->assertEquals('fr', $alias->get('langcode')->value);
  }

  /**
   * Tests that paths and aliases are normalized with a leading slash.
   */
  public function testCreateNormalizesPaths(): void {
    $alias = $this->aliasHelper->create('node/3', 'about');

    $this->assertEquals('/node/3', $alias->getPath());
    $this->assertEquals('/about', $alias->getAlias());
  }

  /**
   * Tests that creating the same alias twice skips the duplicate.
   */
  public function testCreateSkipExisting(): void {
    $first = $this->aliasHelper->create('/node/1', '/about-us');
    $second = $this->aliasHelper->create('/node/1', '/about-us');

    $this->assertEquals($first->id(), $second->id());

    $storage = $this->container->get('entity_type.manager')->getStorage('path_alias');
    $aliases = $storage->loadByProperties(['path' => '/node/1']);
    $this->assertCount(1, $aliases);
  }

  /**
   * Tests that reusing an alias string for another path is skipped.
   */
  public function testCreateSkipExistingAlias(): void {
    $first = $this->aliasHelper->create('/node/1', '/about-us');
    $second = $this->aliasHelper->create('/node/2', '/about-us');

    $this->assertEquals($first->id(), $second->id());

    $storage = $this->container->get('entity_type.manager')->getStorage('path_alias');
    $this->assertCount(1, $storage->loadByProperties(['alias' => '/about-us']));
    $this->assertNull($this->aliasHelper->findByPath('/node/2'));
  }

  /**
   * Tests creating multiple aliases.
   */
  public function testCreateMultiple(): void {
    $this->aliasHelper->create('/node/2', '/contact');

    $count = $this->aliasHelper->createMultiple([
      ['path' => '/node/1', 'alias' => '/about-us'],
      ['path' => '/node/2', 'alias' => '/contact'],
      ['path' => '/node/3', 'alias' => '/a-propos', 'langcode' => 'fr'],
    ]);

    $this->assertSame(2, $count);

    $storage = $this->container->get('entity_type.manager')->getStorage('path_alias');
    $this->assertCount(3, $storage->loadMultiple());

    $french = $this->aliasHelper->findByPath('/node/3', 'fr');
    $this->assertInstanceOf(PathAliasInterface::class, $french);
    $this->assertEquals('/a-propos', $french->getAlias());
  }

  /**
   * Tests finding an alias by system path.
   */
  public function testFindByPath(): void {
    $this->aliasHelper->create('/node/1', '/about-us');

    $found = $this->aliasHelper->findByPath('/node/1');
    $this->assertInstanceOf(PathAliasInterface::class, $found);
    $this->assertEquals('/about-us', $found->getAlias());

    $this->assertNull($this->aliasHelper->findByPath('/node/999'));
  }

  /**
   * Tests finding an alias by its alias string.
   */
  public function testFindByAlias(): void {
    $this->aliasHelper->create('/node/1', '/about-us');

    $found = $this->aliasHelper->findByAlias('/about-us');
    $this->assertInstanceOf(PathAliasInterface::class, $found);
    $this->assertEquals('/node/1', $found->getPath());

    $this->assertNull($this->aliasHelper->findByAlias('/nonexistent'));
  }

  /**
   * Tests that lookups and updates accept aliases with trailing slashes.
   */
  public function testTrailingSlashAlias(): void {
    $this->aliasHelper->create('/node/1', ' about-us/ ');

    $found = $this->aliasHelper->findByAlias('/about-us/');
    $this->assertInstanceOf(PathAliasInterface::class, $found);
    $this->assertEquals('/about-us', $found->getAlias());

    $this->reporter()->reset();
    $this->aliasHelper->updateByPath('/node/1', '/about-us/');
    $this->assertSame(1, $this->reporter()->count(Reporter::SKIPPED));
  }

  /**
   * Tests renaming an alias by system path.
   */
  public function testUpdateByPath(): void {
    $this->aliasHelper->create('/node/1', '/about');

    $updated = $this->aliasHelper->updateByPath('/node/1', '/about-us');
    $this->assertInstanceOf(PathAliasInterface::class, $updated);
    $this->assertEquals('/about-us', $updated->getAlias());
    $this->assertEquals('/node/1', $updated->getPath());

    $this->assertNull($this->aliasHelper->updateByPath('/node/999', '/nothing'));
    $this->assertSame(['Alias for path "/node/999" not found - skipped.'], $this->messengerMessages('warning'));
  }

  /**
   * Tests retargeting an alias to a new system path.
   */
  public function testUpdateByAlias(): void {
    $this->aliasHelper->create('/node/1', '/about-us');

    $updated = $this->aliasHelper->updateByAlias('/about-us', '/node/5');
    $this->assertInstanceOf(PathAliasInterface::class, $updated);
    $this->assertEquals('/node/5', $updated->getPath());
    $this->assertEquals('/about-us', $updated->getAlias());

    $this->assertNull($this->aliasHelper->updateByAlias('/nonexistent', '/node/1'));
    $this->assertSame(['Alias "/nonexistent" not found - skipped.'], $this->messengerMessages('warning'));
  }

  /**
   * Tests that renaming an alias to its current value is skipped.
   */
  public function testUpdateByPathUnchanged(): void {
    $created = $this->aliasHelper->create('/node/1', '/about-us');
    $this->reporter()->reset();

    $result = $this->aliasHelper->updateByPath('/node/1', 'about-us');

    $this->assertInstanceOf(PathAliasInterface::class, $result);
    $this->assertEquals($created->id(), $result->id());
    $this->assertSame(0, $this->reporter()->count(Reporter::UPDATED));
    $this->assertSame(1, $this->reporter()->count(Reporter::SKIPPED));
  }

  /**
   * Tests that retargeting an alias to its current path is skipped.
   */
  public function testUpdateByAliasUnchanged(): void {
    $created = $this->aliasHelper->create('/node/1', '/about-us');
    $this->reporter()->reset();

    $result = $this->aliasHelper->updateByAlias('/about-us', 'node/1');

    $this->assertInstanceOf(PathAliasInterface::class, $result);
    $this->assertEquals($created->id(), $result->id());
    $this->assertSame(0, $this->reporter()->count(Reporter::UPDATED));
    $this->assertSame(1, $this->reporter()->count(Reporter::SKIPPED));
  }

  /**
   * Tests that a changed alias is saved and reported as updated.
   */
  public function testUpdateReportsUpdated(): void {
    $this->aliasHelper->create('/node/1', '/about');
    $this->reporter()->reset();

    $this->aliasHelper->updateByPath('/node/1', '/about-us');
    $this->aliasHelper->updateByAlias('/about-us', '/node/5');

    $this->assertSame(2, $this->reporter()->count(Reporter::UPDATED));
    $this->assertSame(0, $this->reporter()->count(Reporter::SKIPPED));
  }

  /**
   * Tests deleting aliases by system path.
   */
  public function testDeleteByPath(): void {
    $this->aliasHelper->create('/node/1', '/delete-me');
    $this->aliasHelper->create('/node/2', '/keep-me');

    $count = $this->aliasHelper->deleteByPath('/node/1');
    $this->assertEquals(1, $count);
    $this->assertContains([Reporter::DELETED, 'Deleted 1 alias with path "/node/1".'], $this->reportedMessages());

    $this->assertNull($this->aliasHelper->findByPath('/node/1'));
    $this->assertInstanceOf(PathAliasInterface::class, $this->aliasHelper->findByPath('/node/2'));

    $this->assertEquals(0, $this->aliasHelper->deleteByPath('/node/999'));
    $this->assertSame(['Alias for path "/node/999" not found - skipped.'], $this->messengerMessages('warning'));
  }

  /**
   * Tests deleting aliases by their alias string.
   */
  public function testDeleteByAlias(): void {
    $this->aliasHelper->create('/node/1', '/delete-me');
    $this->aliasHelper->create('/node/2', '/keep-me');

    $count = $this->aliasHelper->deleteByAlias('/delete-me');
    $this->assertEquals(1, $count);

    $this->assertNull($this->aliasHelper->findByAlias('/delete-me'));
    $this->assertInstanceOf(PathAliasInterface::class, $this->aliasHelper->findByAlias('/keep-me'));

    $this->assertEquals(0, $this->aliasHelper->deleteByAlias('/nonexistent'));
    $this->assertSame(['Alias "/nonexistent" not found - skipped.'], $this->messengerMessages('warning'));
  }

  /**
   * Tests deleting all aliases.
   */
  public function testDeleteAll(): void {
    $this->aliasHelper->create('/node/1', '/one');
    $this->aliasHelper->create('/node/2', '/two');
    $this->aliasHelper->create('/node/3', '/three');

    $result = $this->aliasHelper->deleteAll();
    $this->assertSame('Path_alias entities: processed 3.', $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('path_alias');
    /** @phpstan-ignore method.impossibleType */
    $this->assertEmpty($storage->loadMultiple());
  }

  /**
   * Tests deleting all aliases using sandbox batching.
   */
  public function testDeleteAllSandbox(): void {
    for ($i = 0; $i < 125; $i++) {
      $this->aliasHelper->create('/node/' . $i, '/alias-' . $i);
    }

    $storage = $this->container->get('entity_type.manager')->getStorage('path_alias');
    $this->assertCount(125, $storage->loadMultiple());

    $result = $this->runBatch(fn(array &$sandbox): ?string => Helper::alias($sandbox, 50)->deleteAll());

    $this->assertSame('Path_alias entities: processed 125.', $result);
    $this->assertSame(3, $this->batchInvocations);

    $storage->resetCache();
    /** @phpstan-ignore method.impossibleType */
    $this->assertEmpty($storage->loadMultiple());
  }

  /**
   * Tests importing aliases from a CSV file.
   */
  public function testImportFromCsv(): void {
    $csv_path = $this->writeCsv([
      ['/node/1', '/about-us'],
      ['/node/2', '/contact'],
      ['/node/3', '/a-propos', 'fr'],
      ['', '', ''],
    ]);

    $result = $this->aliasHelper->importFromCsv($csv_path);
    $this->assertSame('Created 3.', $result);
    $this->assertSame(3, $this->reporter()->count(Reporter::CREATED));

    $storage = $this->container->get('entity_type.manager')->getStorage('path_alias');
    $this->assertCount(3, $storage->loadMultiple());

    $french = $this->aliasHelper->findByAlias('/a-propos', 'fr');
    $this->assertInstanceOf(PathAliasInterface::class, $french);

    $neutral = $this->aliasHelper->findByPath('/node/1');
    $this->assertInstanceOf(PathAliasInterface::class, $neutral);
    $this->assertEquals(LanguageInterface::LANGCODE_NOT_SPECIFIED, $neutral->get('langcode')->value);
  }

  /**
   * Tests that importing trims columns and adds leading slashes.
   */
  public function testImportNormalizesColumns(): void {
    $csv_path = $this->writeCsv([[' node/1 ', ' about-us ', ' fr ']]);

    $this->assertSame('Created 1.', $this->aliasHelper->importFromCsv($csv_path));

    $alias = $this->aliasHelper->findByPath('/node/1', 'fr');
    $this->assertInstanceOf(PathAliasInterface::class, $alias);
    $this->assertEquals('/about-us', $alias->getAlias());
  }

  /**
   * Tests that importing renames the alias of an existing path.
   */
  public function testImportUpdatesExisting(): void {
    $created = $this->aliasHelper->create('/node/1', '/about');
    $csv_path = $this->writeCsv([['/node/1', '/about-us']]);

    $this->assertSame('Updated 1.', $this->aliasHelper->importFromCsv($csv_path));

    $alias = $this->aliasHelper->findByPath('/node/1');
    $this->assertInstanceOf(PathAliasInterface::class, $alias);
    $this->assertEquals($created->id(), $alias->id());
    $this->assertEquals('/about-us', $alias->getAlias());
  }

  /**
   * Tests that importing an unchanged row skips it.
   */
  public function testImportSkipsUnchanged(): void {
    $this->aliasHelper->create('/node/1', '/about-us');
    $csv_path = $this->writeCsv([['/node/1', '/about-us']]);

    $this->assertSame('Skipped 1.', $this->aliasHelper->importFromCsv($csv_path));
  }

  /**
   * Tests that importing compares aliases in their stored form.
   */
  public function testImportCanonicalizesAliases(): void {
    $this->aliasHelper->create('/node/1', '/about');
    $this->aliasHelper->create('/node/9', '/taken');
    $csv_path = $this->writeCsv([['/node/1', '/about/'], ['/node/4', '/taken/']]);

    $this->assertSame('Skipped 1, failed 1.', $this->aliasHelper->importFromCsv($csv_path));

    $storage = $this->container->get('entity_type.manager')->getStorage('path_alias');
    $this->assertCount(1, $storage->loadByProperties(['alias' => '/taken']));
    $this->assertNull($this->aliasHelper->findByPath('/node/4'));
  }

  /**
   * Tests that re-importing 1 of a path's aliases leaves its siblings intact.
   */
  public function testImportKeepsSiblingAliases(): void {
    $this->aliasHelper->create('/node/1', '/old');
    $this->aliasHelper->create('/node/1', '/current', skip_existing: FALSE);
    $csv_path = $this->writeCsv([['/node/1', '/current']]);

    $this->assertSame('Skipped 1.', $this->aliasHelper->importFromCsv($csv_path));

    $this->assertInstanceOf(PathAliasInterface::class, $this->aliasHelper->findByAlias('/old'));
    $this->assertInstanceOf(PathAliasInterface::class, $this->aliasHelper->findByAlias('/current'));
  }

  /**
   * Tests that importing matches existing aliases by language.
   */
  public function testImportMatchesByLanguage(): void {
    $this->aliasHelper->create('/node/1', '/about-us');
    $csv_path = $this->writeCsv([['/node/1', '/a-propos', 'fr']]);

    $this->assertSame('Created 1.', $this->aliasHelper->importFromCsv($csv_path));

    $neutral = $this->aliasHelper->findByPath('/node/1', LanguageInterface::LANGCODE_NOT_SPECIFIED);
    $this->assertInstanceOf(PathAliasInterface::class, $neutral);
    $this->assertEquals('/about-us', $neutral->getAlias());
  }

  /**
   * Tests that malformed and conflicting rows fail and the import continues.
   */
  public function testImportMalformedRows(): void {
    $this->aliasHelper->create('/node/9', '/taken');
    $csv_path = $this->writeCsv([
      ['/node/1', '/one'],
      ['', '/no-path'],
      ['/node/3', ''],
      ['/node/4', '/taken'],
      ['/node/5', '/five'],
    ]);

    $result = $this->aliasHelper->importFromCsv($csv_path);

    $this->assertSame('Created 2, failed 3.', $result);

    $warnings = implode("\n", $this->messengerMessages('warning'));
    $this->assertStringContainsString('Line 2: Missing system path.', $warnings);
    $this->assertStringContainsString('Line 3: Missing alias.', $warnings);
    $this->assertStringContainsString(Html::escape('Line 4: Alias "/taken" is already in use by "/node/9".'), $warnings);

    $this->assertInstanceOf(PathAliasInterface::class, $this->aliasHelper->findByPath('/node/5'));
    $this->assertNull($this->aliasHelper->findByPath('/node/4'));
  }

  /**
   * Tests that the import summary reports every status.
   */
  public function testImportSummaryTallies(): void {
    $this->aliasHelper->create('/node/2', '/two');
    $this->aliasHelper->create('/node/3', '/three');
    $csv_path = $this->writeCsv([
      ['/node/1', '/one'],
      ['/node/2', '/two-renamed'],
      ['/node/3', '/three'],
      ['/node/4'],
    ]);

    $this->assertSame('Created 1, updated 1, skipped 1, failed 1.', $this->aliasHelper->importFromCsv($csv_path));
  }

  /**
   * Tests importing aliases from a CSV file using sandbox batching.
   */
  public function testImportFromCsvSandbox(): void {
    $rows = [];
    for ($i = 0; $i < 125; $i++) {
      $rows[] = ['/node/' . $i, '/alias-' . $i];
    }
    $csv_path = $this->writeCsv($rows);

    // The file is removed once the first invocation has read it, so a later
    // invocation that read it again would throw.
    $result = $this->runBatch(function (array &$sandbox) use ($csv_path): ?string {
      $result = Helper::alias($sandbox, 50)->importFromCsv($csv_path);

      if (file_exists($csv_path)) {
        unlink($csv_path);
      }

      return $result;
    });

    $this->assertSame('Created 125.', $result);
    $this->assertSame(3, $this->batchInvocations);

    $storage = $this->container->get('entity_type.manager')->getStorage('path_alias');
    $this->assertCount(125, $storage->loadMultiple());
  }

  /**
   * Tests importing from a missing CSV file throws an exception.
   */
  public function testImportFromCsvMissingFile(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Cannot read CSV file "/nonexistent/path/to/file.csv".');

    $this->aliasHelper->importFromCsv('/nonexistent/path/to/file.csv');
  }

  /**
   * Tests exporting aliases to a CSV file.
   */
  public function testExportToCsv(): void {
    $this->aliasHelper->create('/node/1', '/about-us');
    $this->aliasHelper->create('/node/2', '/a-propos', 'fr');
    $csv_path = $this->tempFile();

    $result = $this->aliasHelper->exportToCsv($csv_path);

    $this->assertSame(sprintf('Aliases: exported 2 to "%s".', $csv_path), $result);
    $this->assertSame("/node/1,/about-us,und\n/node/2,/a-propos,fr\n", file_get_contents($csv_path));
  }

  /**
   * Tests exporting no aliases writes an empty file.
   */
  public function testExportToCsvEmpty(): void {
    $csv_path = $this->tempFile();

    $this->assertSame(sprintf('Aliases: exported 0 to "%s".', $csv_path), $this->aliasHelper->exportToCsv($csv_path));
    $this->assertSame('', file_get_contents($csv_path));
  }

  /**
   * Tests exporting to an unwritable location throws an exception.
   */
  public function testExportToCsvUnwritable(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Cannot write CSV file "/nonexistent/dir/aliases.csv".');

    $this->aliasHelper->exportToCsv('/nonexistent/dir/aliases.csv');
  }

  /**
   * Tests exporting in chunks smaller than the alias count.
   */
  public function testExportToCsvChunked(): void {
    for ($i = 0; $i < 5; $i++) {
      $this->aliasHelper->create('/node/' . $i, '/alias-' . $i);
    }
    $this->aliasHelper->setBatchSize(2);
    $csv_path = $this->tempFile();

    $this->aliasHelper->exportToCsv($csv_path);

    $lines = file($csv_path, FILE_IGNORE_NEW_LINES);
    $this->assertIsArray($lines);
    $this->assertCount(5, $lines);
    $this->assertSame('/node/4,/alias-4,und', $lines[4]);
  }

  /**
   * Tests that an exported file re-imports with no changes.
   */
  public function testExportImportRoundTrip(): void {
    $this->aliasHelper->create('/node/1', '/about-us');
    $this->aliasHelper->create('/node/2', '/a-propos', 'fr');
    $csv_path = $this->tempFile();
    $this->aliasHelper->exportToCsv($csv_path);

    $this->assertSame('Skipped 2.', $this->aliasHelper->importFromCsv($csv_path));

    $this->aliasHelper->deleteAll();
    $this->assertSame('Created 2.', $this->aliasHelper->importFromCsv($csv_path));

    $french = $this->aliasHelper->findByPath('/node/2', 'fr');
    $this->assertInstanceOf(PathAliasInterface::class, $french);
    $this->assertEquals('/a-propos', $french->getAlias());
  }

  /**
   * Tests deleting aliases listed in a CSV file.
   */
  public function testDeleteFromCsv(): void {
    $this->aliasHelper->create('/node/1', '/one');
    $this->aliasHelper->create('/node/2', '/two');
    $this->aliasHelper->create('/node/3', '/three');
    $csv_path = $this->writeCsv([['node/1'], ['/node/2', '/ignored']]);

    $this->assertSame('Deleted 2.', $this->aliasHelper->deleteFromCsv($csv_path));

    $this->assertNull($this->aliasHelper->findByPath('/node/1'));
    $this->assertNull($this->aliasHelper->findByPath('/node/2'));
    $this->assertInstanceOf(PathAliasInterface::class, $this->aliasHelper->findByPath('/node/3'));
  }

  /**
   * Tests that deleting a missing alias skips it and a malformed row fails.
   */
  public function testDeleteFromCsvNotFoundAndMalformed(): void {
    $csv_path = $this->writeCsv([['/node/404'], ['', '/no-path']]);

    $this->assertSame('Skipped 1, failed 1.', $this->aliasHelper->deleteFromCsv($csv_path));

    $warnings = implode("\n", $this->messengerMessages('warning'));
    $this->assertStringContainsString('Alias for path "/node/404" not found - skipped.', $warnings);
    $this->assertStringContainsString('Line 2: Missing system path.', $warnings);
    $this->assertSame(1, substr_count($warnings, 'not found - skipped.'));
  }

  /**
   * Tests that deleting from a CSV file matches the language column.
   */
  public function testDeleteFromCsvWithLanguage(): void {
    $this->aliasHelper->create('/node/1', '/about-us');
    $this->aliasHelper->create('/node/1', '/a-propos', 'fr');
    $csv_path = $this->writeCsv([['/node/1', '', 'fr']]);

    $this->assertSame('Deleted 1.', $this->aliasHelper->deleteFromCsv($csv_path));

    $this->assertNull($this->aliasHelper->findByPath('/node/1', 'fr'));
    $this->assertInstanceOf(PathAliasInterface::class, $this->aliasHelper->findByPath('/node/1', LanguageInterface::LANGCODE_NOT_SPECIFIED));
  }

  /**
   * Tests deleting aliases from a CSV file using sandbox batching.
   */
  public function testDeleteFromCsvSandbox(): void {
    $rows = [];
    for ($i = 0; $i < 125; $i++) {
      $this->aliasHelper->create('/node/' . $i, '/alias-' . $i);
      $rows[] = ['/node/' . $i];
    }
    $csv_path = $this->writeCsv($rows);

    $result = $this->runBatch(fn(array &$sandbox): ?string => Helper::alias($sandbox, 50)->deleteFromCsv($csv_path));

    $this->assertSame('Deleted 125.', $result);
    $this->assertSame(3, $this->batchInvocations);

    $storage = $this->container->get('entity_type.manager')->getStorage('path_alias');
    $storage->resetCache();
    /** @phpstan-ignore method.impossibleType */
    $this->assertEmpty($storage->loadMultiple());
  }

  /**
   * Tests language-specific create, find, and delete.
   */
  public function testMultilingual(): void {
    $this->aliasHelper->create('/node/1', '/about-us', 'en');
    $this->aliasHelper->create('/node/1', '/a-propos', 'fr');

    $storage = $this->container->get('entity_type.manager')->getStorage('path_alias');
    $this->assertCount(2, $storage->loadByProperties(['path' => '/node/1']));

    $english = $this->aliasHelper->findByPath('/node/1', 'en');
    $this->assertInstanceOf(PathAliasInterface::class, $english);
    $this->assertEquals('/about-us', $english->getAlias());

    $french = $this->aliasHelper->findByPath('/node/1', 'fr');
    $this->assertInstanceOf(PathAliasInterface::class, $french);
    $this->assertEquals('/a-propos', $french->getAlias());

    // A langcode-agnostic lookup still returns a match.
    $this->assertInstanceOf(PathAliasInterface::class, $this->aliasHelper->findByPath('/node/1'));

    // Deleting one language leaves the other intact.
    $count = $this->aliasHelper->deleteByPath('/node/1', 'fr');
    $this->assertEquals(1, $count);
    $this->assertNull($this->aliasHelper->findByPath('/node/1', 'fr'));
    $this->assertInstanceOf(PathAliasInterface::class, $this->aliasHelper->findByPath('/node/1', 'en'));
  }

}
