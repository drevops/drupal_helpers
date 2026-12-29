<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Kernel;

use Drupal\Core\Language\LanguageInterface;
use Drupal\drupal_helpers\Helper;
use Drupal\drupal_helpers\Helpers\Redirect;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\KernelTests\KernelTestBase;
use Drupal\redirect\Entity\Redirect as RedirectEntity;
use Drupal\Tests\drupal_helpers\Traits\HelperKernelTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the Redirect helper service.
 */
#[CoversClass(Redirect::class)]
#[RunTestsInSeparateProcesses]
class RedirectHelperTest extends KernelTestBase {

  use HelperKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['drupal_helpers', 'system', 'redirect', 'link', 'path_alias', 'user', 'node', 'field', 'text', 'filter'];

  /**
   * The redirect helper service.
   */
  protected Redirect $redirectHelper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('redirect');
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    $this->installConfig(['system']);

    $this->redirectHelper = $this->container->get('drupal_helpers.redirect');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->removeTempFiles();

    parent::tearDown();
  }

  /**
   * Tests that requiredModules returns the redirect module.
   */
  public function testRequiredModules(): void {
    $this->assertEquals(['redirect'], $this->redirectHelper->requiredModules());
  }

  /**
   * Tests creating a redirect.
   */
  public function testCreate(): void {
    $redirect = $this->redirectHelper->create('old-page', '/new-page');
    $this->assertInstanceOf(RedirectEntity::class, $redirect);
    /** @var \Drupal\redirect\Entity\Redirect $redirect */
    $this->assertEquals('old-page', $redirect->get('redirect_source')->path);
    $this->assertEquals('internal:/new-page', $redirect->get('redirect_redirect')->uri);
    $this->assertEquals(301, $redirect->get('status_code')->value);
    $this->assertEquals(LanguageInterface::LANGCODE_NOT_SPECIFIED, $redirect->get('language')->value);
  }

  /**
   * Tests creating a redirect with a custom status code.
   */
  public function testCreateWithCustomStatusCode(): void {
    $redirect = $this->redirectHelper->create('old-page', '/new-page', 302);
    $this->assertInstanceOf(RedirectEntity::class, $redirect);
    /** @var \Drupal\redirect\Entity\Redirect $redirect */
    $this->assertEquals(302, $redirect->get('status_code')->value);
  }

  /**
   * Tests creating a redirect for a specific language.
   */
  public function testCreateWithLanguage(): void {
    $french = $this->redirectHelper->create('old-page', '/nouvelle', 301, TRUE, 'fr');
    $this->assertInstanceOf(RedirectEntity::class, $french);
    /** @var \Drupal\redirect\Entity\Redirect $french */
    $this->assertEquals('fr', $french->get('language')->value);

    $german = $this->redirectHelper->create('old-page', '/neue', 301, TRUE, 'de');
    $this->assertInstanceOf(RedirectEntity::class, $german);
    $this->assertNotEquals($french->id(), $german->id());

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $this->assertCount(2, $storage->loadByProperties(['redirect_source__path' => 'old-page']));

    $again = $this->redirectHelper->create('old-page', '/nouvelle', 301, TRUE, 'fr');
    $this->assertInstanceOf(RedirectEntity::class, $again);
    $this->assertEquals($french->id(), $again->id());
    $this->assertCount(2, $storage->loadByProperties(['redirect_source__path' => 'old-page']));
  }

  /**
   * Tests that creating the same redirect twice skips the duplicate.
   */
  public function testCreateSkipExisting(): void {
    $this->redirectHelper->create('old-page', '/new-page');
    $this->redirectHelper->create('old-page', '/new-page');

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $redirects = $storage->loadByProperties(['redirect_source__path' => 'old-page']);

    $this->assertCount(1, $redirects);
  }

  /**
   * Tests creating a redirect to an external URL.
   */
  public function testCreateExternalUrl(): void {
    $redirect = $this->redirectHelper->create('old-page', 'https://example.com');
    $this->assertInstanceOf(RedirectEntity::class, $redirect);
    $this->assertEquals('https://example.com', $redirect->get('redirect_redirect')->uri);
  }

  /**
   * Tests that a wrong status code or target throws and changes no redirect.
   *
   * @dataProvider dataProviderCreateInvalid
   */
  #[DataProvider('dataProviderCreateInvalid')]
  public function testCreateInvalid(string $target, int $status_code, string $expected_message): void {
    $this->redirectHelper->create('existing', '/old');
    $before = $this->snapshotRedirects();

    $calls = [
      'new source' => fn(): mixed => $this->redirectHelper->create('new', $target, $status_code),
      'existing source' => fn(): mixed => $this->redirectHelper->create('existing', $target, $status_code),
      'existing source without skipping' => fn(): mixed => $this->redirectHelper->create('existing', $target, $status_code, FALSE),
      'multiple' => fn(): mixed => $this->redirectHelper->createMultiple([
        ['source' => 'good', 'target' => '/good'],
        ['source' => 'new', 'target' => $target, 'status_code' => $status_code],
      ]),
    ];

    foreach ($calls as $name => $call) {
      $message = NULL;

      try {
        $call();
      }
      catch (\InvalidArgumentException $exception) {
        $message = $exception->getMessage();
      }

      $this->assertNotNull($message, sprintf('The "%s" call throws.', $name));
      $this->assertStringContainsString($expected_message, $message);
      $this->assertSame($before, $this->snapshotRedirects());
    }
  }

  /**
   * Data provider for testCreateInvalid().
   *
   * @return array<string, array{string, int, string}>
   *   The target, the status code and the expected message.
   */
  public static function dataProviderCreateInvalid(): array {
    return [
      'not found status code' => ['/new', 404, 'Status code "404" is not a redirect status code (301, 302, 303, 307, 308).'],
      'negative status code' => ['/new', -1, 'Invalid status code "-1".'],
      'javascript scheme' => ['javascript:alert(1)', 301, 'Invalid target "javascript:alert(1)"'],
      'data scheme' => ['data:text/html,x', 301, 'Invalid target "data:text/html,x"'],
      'missing route' => ['route:drupal_helpers.missing', 301, 'Invalid target "route:drupal_helpers.missing"'],
    ];
  }

  /**
   * Tests creating multiple redirects.
   */
  public function testCreateMultiple(): void {
    $count = $this->redirectHelper->createMultiple([
      ['source' => 'page-one', 'target' => '/target-one'],
      ['source' => 'page-two', 'target' => '/target-two'],
      ['source' => 'page-three', 'target' => '/target-three'],
    ]);

    $this->assertEquals(3, $count);

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $all = $storage->loadMultiple();
    $this->assertCount(3, $all);
  }

  /**
   * Tests that creating multiple redirects does not count skipped sources.
   */
  public function testCreateMultipleSkipsExisting(): void {
    $this->redirectHelper->create('page-two', '/target-two');

    $count = $this->redirectHelper->createMultiple([
      ['source' => 'page-one', 'target' => '/target-one'],
      ['source' => 'page-two', 'target' => '/target-two'],
      ['source' => 'page-three', 'target' => '/target-three'],
    ]);

    $this->assertSame(2, $count);

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $this->assertCount(3, $storage->loadMultiple());
  }

  /**
   * Tests that creating multiple redirects applies each item's language.
   */
  public function testCreateMultipleWithLanguage(): void {
    $this->redirectHelper->create('page', '/en-target', 301, TRUE, 'en');

    $count = $this->redirectHelper->createMultiple([
      ['source' => 'page', 'target' => '/fr-target', 'langcode' => 'fr'],
      ['source' => 'page', 'target' => '/en-target', 'langcode' => 'en'],
      ['source' => 'other', 'target' => '/other-target'],
    ]);

    $this->assertSame(2, $count);
    $this->assertSame([
      ['source' => 'other', 'uri' => 'internal:/other-target', 'status_code' => 301, 'language' => 'und'],
      ['source' => 'page', 'uri' => 'internal:/en-target', 'status_code' => 301, 'language' => 'en'],
      ['source' => 'page', 'uri' => 'internal:/fr-target', 'status_code' => 301, 'language' => 'fr'],
    ], $this->snapshotRedirects());
  }

  /**
   * Tests deleting redirects by source path in 1 language only.
   */
  public function testDeleteBySourceWithLanguage(): void {
    $this->redirectHelper->create('page', '/target');
    $this->redirectHelper->create('page', '/target-fr', langcode: 'fr');

    $count = $this->redirectHelper->deleteBySource('page', 'fr');

    $this->assertEquals(1, $count);

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $this->assertEmpty($storage->loadByProperties(['redirect_source__path' => 'page', 'language' => 'fr']));
    $this->assertCount(1, $storage->loadByProperties(['redirect_source__path' => 'page']));
    $this->assertEquals(0, $this->redirectHelper->deleteBySource('page', 'de'));
  }

  /**
   * Tests that deleting by source without a language removes every language.
   */
  public function testDeleteBySourceAllLanguages(): void {
    $this->redirectHelper->create('page', '/target');
    $this->redirectHelper->create('page', '/target-fr', langcode: 'fr');

    $this->assertEquals(2, $this->redirectHelper->deleteBySource('page'));
    $this->assertContains([Reporter::DELETED, 'Deleted 2 redirects from "page".'], $this->reportedMessages());
  }

  /**
   * Tests deleting redirects by source path.
   */
  public function testDeleteBySource(): void {
    $this->redirectHelper->create('delete-me', '/target');
    $this->redirectHelper->create('keep-me', '/target');

    $count = $this->redirectHelper->deleteBySource('delete-me');

    $this->assertEquals(1, $count);
    $this->assertContains([Reporter::DELETED, 'Deleted 1 redirect from "delete-me".'], $this->reportedMessages());

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $remaining = $storage->loadByProperties(['redirect_source__path' => 'delete-me']);
    $this->assertEmpty($remaining);

    $kept = $storage->loadByProperties(['redirect_source__path' => 'keep-me']);
    $this->assertCount(1, $kept);
  }

  /**
   * Tests that deleting a non-existent source warns and returns 0.
   */
  public function testDeleteBySourceNotFound(): void {
    $count = $this->redirectHelper->deleteBySource('nonexistent-path');

    $this->assertEquals(0, $count);
    $this->assertSame(['Redirect from "nonexistent-path" not found - skipped.'], $this->messengerMessages('warning'));
    $this->assertSame(1, $this->reporter()->count(Reporter::SKIPPED));
  }

  /**
   * Tests deleting all redirects.
   */
  public function testDeleteAll(): void {
    $this->redirectHelper->create('page-one', '/target-one');
    $this->redirectHelper->create('page-two', '/target-two');
    $this->redirectHelper->create('page-three', '/target-three');

    $result = $this->redirectHelper->deleteAll();

    $this->assertSame('Redirect entities: processed 3.', $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $all = $storage->loadMultiple();
    /** @phpstan-ignore method.impossibleType */
    $this->assertEmpty($all);
  }

  /**
   * Tests deleting all redirects using sandbox batching.
   */
  public function testDeleteAllSandbox(): void {
    for ($i = 0; $i < 125; $i++) {
      $this->redirectHelper->create('page-' . $i, '/target-' . $i, 301, FALSE);
    }

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $this->assertCount(125, $storage->loadMultiple());

    $result = $this->runBatch(fn(array &$sandbox): ?string => Helper::redirect($sandbox, 50)->deleteAll());

    $this->assertSame('Redirect entities: processed 125.', $result);
    $this->assertSame(3, $this->batchInvocations);

    $storage->resetCache();
    $all = $storage->loadMultiple();
    /** @phpstan-ignore method.impossibleType */
    $this->assertEmpty($all);
  }

  /**
   * Tests exporting redirects to a CSV file.
   */
  public function testExportToCsv(): void {
    $this->redirectHelper->create('old-page', '/new-page');
    $this->redirectHelper->create('legacy', 'https://example.com', 302);
    $this->redirectHelper->create('vieux', '/nouveau', 301, TRUE, 'fr');
    $this->redirectHelper->create('home', '<front>');

    $csv_path = $this->tempFile();
    $result = $this->redirectHelper->exportToCsv($csv_path);

    $this->assertStringContainsString('Redirects: exported 4', $result);
    $this->assertEquals([
      ['old-page', '/new-page', '301', 'und'],
      ['legacy', 'https://example.com', '302', 'und'],
      ['vieux', '/nouveau', '301', 'fr'],
      ['home', '<front>', '301', 'und'],
    ], $this->readCsv($csv_path));
  }

  /**
   * Tests that export escapes formula cells and import restores them.
   */
  public function testExportEscapesFormulaCells(): void {
    $this->redirectHelper->create('=HYPERLINK("https://example.com")', '/target');

    $csv_path = $this->tempFile();
    $this->redirectHelper->exportToCsv($csv_path);

    $this->assertEquals([['\'=HYPERLINK("https://example.com")', '/target', '301', 'und']], $this->readCsv($csv_path));

    $this->reporter()->reset();
    $result = $this->redirectHelper->importFromCsv($csv_path);

    $this->assertSame('Skipped 1.', $result);
  }

  /**
   * Tests that a source query is kept by an export and an import.
   */
  public function testExportImportSourceQuery(): void {
    $this->redirectHelper->create('page', '/target');
    $this->createQueryRedirect('page', ['id' => '2', 'tags' => ['a b', 'c']], 'internal:/target-query');

    $csv_path = $this->tempFile();
    $this->redirectHelper->exportToCsv($csv_path);
    $this->assertSame(['page', 'page?id=2&tags%5B0%5D=a%20b&tags%5B1%5D=c'], array_column($this->readCsv($csv_path), 0));
    $this->assertSame('Skipped 2.', $this->redirectHelper->importFromCsv($csv_path));

    $hashes = $this->redirectHashes();
    $this->redirectHelper->deleteAll();

    $this->assertSame('Created 2.', $this->redirectHelper->importFromCsv($csv_path));
    $this->assertSame($hashes, $this->redirectHashes());
  }

  /**
   * Tests that the order of nested query keys does not affect the match.
   */
  public function testSourceQueryIgnoresKeyOrder(): void {
    $this->createQueryRedirect('page', ['filter' => ['a' => '1', 'b' => '2'], 'id' => '3'], 'internal:/target');
    $source = 'page?id=3&filter[b]=2&filter[a]=1';

    $this->assertSame('Skipped 1.', $this->redirectHelper->importFromCsv($this->writeCsv([[$source, '/target']])));
    $this->assertSame('Deleted 1.', $this->redirectHelper->deleteFromCsv($this->writeCsv([[$source]])));
  }

  /**
   * Tests that a source without a query leaves redirects with one unchanged.
   */
  public function testSourceWithoutQueryIgnoresOtherQueries(): void {
    $other = $this->createQueryRedirect('page', ['id' => '2'], 'internal:/target-query');

    $this->assertSame('Created 1.', $this->redirectHelper->importFromCsv($this->writeCsv([['page', '/target']])));
    $this->assertSame('Updated 1.', $this->redirectHelper->importFromCsv($this->writeCsv([['page', '/other']])));
    $this->assertNotSame($other->id(), $this->redirectHelper->create('page', '/target')->id());

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $storage->resetCache();
    $this->assertCount(2, $storage->loadMultiple());
    $reloaded = $storage->load($other->id());
    $this->assertInstanceOf(RedirectEntity::class, $reloaded);
    $this->assertSame('internal:/target-query', $reloaded->get('redirect_redirect')->uri);
  }

  /**
   * Tests that a source with a query deletes the redirect of that query only.
   */
  public function testDeleteFromCsvSourceQuery(): void {
    $this->redirectHelper->create('page', '/target');
    $this->createQueryRedirect('page', ['id' => '2'], 'internal:/target-2');
    $this->createQueryRedirect('page', ['id' => '3'], 'internal:/target-3');

    $this->assertSame('Deleted 1.', $this->redirectHelper->deleteFromCsv($this->writeCsv([['page?id=2']])));
    $this->assertSame(['internal:/target', 'internal:/target-3'], array_column($this->snapshotRedirects(), 'uri'));

    $this->redirectHelper->deleteFromCsv($this->writeCsv([['page']]));
    $this->assertSame([], $this->snapshotRedirects());
  }

  /**
   * Tests that a source path that holds a '?' itself is still matched.
   */
  public function testImportSourcePathWithQuestionMark(): void {
    $this->redirectHelper->create('page?id=2', '/old');

    $this->assertSame('Updated 1.', $this->redirectHelper->importFromCsv($this->writeCsv([['page?id=2', '/new']])));
    $this->assertSame(['internal:/new'], array_column($this->snapshotRedirects(), 'uri'));
    $this->assertSame('Failed 1.', $this->redirectHelper->importFromCsv($this->writeCsv([['', '/new']])));
    $this->assertSame('Created 1.', $this->redirectHelper->importFromCsv($this->writeCsv([['?id=2', '/new']])));
  }

  /**
   * Tests that a disabled redirect stays disabled after an import.
   */
  public function testExportImportDisabled(): void {
    $disabled = $this->redirectHelper->create('off', '/target');
    $this->assertInstanceOf(RedirectEntity::class, $disabled);
    $disabled->setUnpublished()->save();
    $this->redirectHelper->create('on', '/target');

    $csv_path = $this->tempFile();
    $this->redirectHelper->exportToCsv($csv_path);
    $this->assertSame([['off', '/target', '301', 'und', '0'], ['on', '/target', '301', 'und']], $this->readCsv($csv_path));

    $this->redirectHelper->deleteAll();
    $this->redirectHelper->importFromCsv($csv_path);
    $this->assertSame(['off' => FALSE, 'on' => TRUE], $this->enabledStates());

    // A row without the column keeps the state of an existing redirect.
    $this->assertSame('Updated 2.', $this->redirectHelper->importFromCsv($this->writeCsv([['off', '/new'], ['on', '/target', '', '', '0']])));
    $this->assertSame(['off' => FALSE, 'on' => FALSE], $this->enabledStates());
  }

  /**
   * Tests exporting when there are no redirects writes an empty file.
   */
  public function testExportToCsvEmpty(): void {
    $csv_path = $this->tempFile();
    $result = $this->redirectHelper->exportToCsv($csv_path);

    $this->assertStringContainsString('Redirects: exported 0', $result);
    $this->assertEquals('', file_get_contents($csv_path));
  }

  /**
   * Tests exporting to an unwritable location throws an exception.
   */
  public function testExportToCsvUnwritable(): void {
    $file_path = '/nonexistent-directory-' . uniqid() . '/redirects.csv';

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage(sprintf('Cannot write CSV file "%s".', $file_path));

    $this->redirectHelper->exportToCsv($file_path);
  }

  /**
   * Tests that export then import reproduces the original redirects.
   */
  public function testExportImportRoundTrip(): void {
    $this->redirectHelper->create('a', '/target-a');
    $this->redirectHelper->create('b', 'https://example.com/b', 302);
    $this->redirectHelper->create('c', '/target-c', 301, TRUE, 'fr');
    $this->redirectHelper->create('d', '<front>');
    $this->redirectHelper->create('e', 'entity:user/1');

    $before = $this->snapshotRedirects();

    $csv_path = $this->tempFile();
    $this->redirectHelper->exportToCsv($csv_path);

    $this->redirectHelper->deleteAll();
    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $storage->resetCache();
    /** @phpstan-ignore method.impossibleType */
    $this->assertEmpty($storage->loadMultiple());

    $this->redirectHelper->importFromCsv($csv_path);
    $storage->resetCache();

    $this->assertEquals($before, $this->snapshotRedirects());
  }

  /**
   * Tests importing redirects from a CSV file.
   */
  public function testImportFromCsv(): void {
    $csv_path = $this->writeCsv([
      ['csv-page-one', '/csv-target-one', '301'],
      ['csv-page-two', '/csv-target-two', '302'],
      ['csv-page-three', 'https://example.com', '301'],
    ]);

    $result = $this->redirectHelper->importFromCsv($csv_path);

    $this->assertSame('Created 3.', $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $all = $storage->loadMultiple();
    $this->assertCount(3, $all);
  }

  /**
   * Tests importing redirects with a per-row language column.
   */
  public function testImportWithLanguageColumn(): void {
    $csv_path = $this->writeCsv([
      ['fr-page', '/fr-target', '301', 'fr'],
      ['de-page', '/de-target', '302', 'de'],
    ]);

    $result = $this->redirectHelper->importFromCsv($csv_path);
    $this->assertEquals('Created 2.', $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $french = $storage->loadByProperties(['redirect_source__path' => 'fr-page', 'language' => 'fr']);
    $this->assertCount(1, $french);
    $redirect = reset($french);
    $this->assertInstanceOf(RedirectEntity::class, $redirect);
    $this->assertEquals('fr', $redirect->get('language')->value);
    $this->assertEquals(301, $redirect->get('status_code')->value);
  }

  /**
   * Tests that importing an existing source updates the redirect.
   */
  public function testImportUpdatesExisting(): void {
    $this->redirectHelper->create('page', '/old-target', 301);

    $csv_path = $this->writeCsv([['page', '/new-target', '302']]);
    $result = $this->redirectHelper->importFromCsv($csv_path);
    $this->assertEquals('Updated 1.', $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $storage->resetCache();
    $redirects = $storage->loadByProperties(['redirect_source__path' => 'page']);
    $this->assertCount(1, $redirects);
    $redirect = reset($redirects);
    $this->assertInstanceOf(RedirectEntity::class, $redirect);
    $this->assertEquals('internal:/new-target', $redirect->get('redirect_redirect')->uri);
    $this->assertEquals(302, $redirect->get('status_code')->value);
  }

  /**
   * Tests that importing an unchanged redirect skips it.
   */
  public function testImportSkipsUnchanged(): void {
    $this->redirectHelper->create('page', '/target', 301);

    $csv_path = $this->writeCsv([['page', '/target', '301']]);
    $result = $this->redirectHelper->importFromCsv($csv_path);
    $this->assertEquals('Skipped 1.', $result);
  }

  /**
   * Tests that malformed rows are reported with line numbers and skipped.
   */
  public function testImportMalformedRows(): void {
    $csv_path = $this->writeCsv([
      ['good-1', '/target-1'],
      ['', '/target-2'],
      ['good-3', ''],
      ['good-4', '/target-4', 'abc'],
      ['good-5', '/target-5', '404'],
      ['good-6', '/target-6', '302'],
      ['', '', ''],
    ]);

    $result = $this->redirectHelper->importFromCsv($csv_path);
    $this->assertEquals('Created 2, failed 4.', $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $this->assertCount(2, $storage->loadMultiple());

    // The message placeholder HTML-escapes the exception text.
    $failures = array_map(fn(array $record): string => htmlspecialchars_decode($record[1]), array_filter($this->reportedMessages(), fn(array $record): bool => $record[0] === Reporter::FAILED));
    $this->assertSame([
      'Line 2: Missing source path.',
      'Line 3: Missing target path.',
      'Line 4: Invalid status code "abc".',
      'Line 5: Status code "404" is not a redirect status code (301, 302, 303, 307, 308).',
    ], array_values($failures));
  }

  /**
   * Tests that a target that cannot be built into a URL fails its row.
   *
   * @dataProvider dataProviderImportInvalidTarget
   */
  #[DataProvider('dataProviderImportInvalidTarget')]
  public function testImportInvalidTarget(string $target, string $expected_message): void {
    $this->redirectHelper->create('existing', '/old', 301);

    $csv_path = $this->writeCsv([
      ['new', $target],
      ['existing', $target],
    ]);

    $result = $this->redirectHelper->importFromCsv($csv_path);
    $this->assertSame('Failed 2.', $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $storage->resetCache();
    $this->assertSame([], $storage->loadByProperties(['redirect_source__path' => 'new']));

    $existing = $storage->loadByProperties(['redirect_source__path' => 'existing']);
    $redirect = reset($existing);
    $this->assertInstanceOf(RedirectEntity::class, $redirect);
    $this->assertSame('internal:/old', $redirect->get('redirect_redirect')->uri);

    $failures = array_map(fn(array $record): string => htmlspecialchars_decode($record[1]), array_filter($this->reportedMessages(), fn(array $record): bool => $record[0] === Reporter::FAILED));
    $this->assertCount(2, $failures);

    foreach ($failures as $failure) {
      $this->assertStringContainsString($expected_message, $failure);
    }
  }

  /**
   * Data provider for testImportInvalidTarget().
   *
   * @return array<string, array{string, string}>
   *   The target column and the expected start of the failure message.
   */
  public static function dataProviderImportInvalidTarget(): array {
    return [
      'javascript scheme' => ['javascript:alert(1)', 'Invalid target "javascript:alert(1)"'],
      'data scheme' => ['data:text/html,x', 'Invalid target "data:text/html,x"'],
      'missing route' => ['route:drupal_helpers.missing', 'Invalid target "route:drupal_helpers.missing"'],
    ];
  }

  /**
   * Tests the created / updated / skipped / failed summary in 1 import.
   */
  public function testImportSummaryTallies(): void {
    $this->redirectHelper->create('existing-1', '/old', 301);
    $this->redirectHelper->create('existing-2', '/same', 301);

    $csv_path = $this->writeCsv([
      ['new-1', '/new-target'],
      ['existing-1', '/updated-target'],
      ['existing-2', '/same'],
      ['', '/x'],
    ]);

    $result = $this->redirectHelper->importFromCsv($csv_path);
    $this->assertEquals('Created 1, updated 1, skipped 1, failed 1.', $result);
  }

  /**
   * Tests importing redirects from a CSV file using sandbox batching.
   */
  public function testImportFromCsvSandbox(): void {
    $rows = [];
    for ($i = 0; $i < 125; $i++) {
      $rows[] = ['csv-sandbox-page-' . $i, '/csv-sandbox-target-' . $i, '301'];
    }
    $csv_path = $this->writeCsv($rows);

    // The file is removed once the first invocation has read it, so a later
    // invocation that read it again would throw.
    $result = $this->runBatch(function (array &$sandbox) use ($csv_path): ?string {
      $result = Helper::redirect($sandbox, 50)->importFromCsv($csv_path);

      if (file_exists($csv_path)) {
        unlink($csv_path);
      }

      return $result;
    });

    $this->assertSame('Created 125.', $result);
    $this->assertSame(3, $this->batchInvocations);

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $all = $storage->loadMultiple();
    $this->assertCount(125, $all);
  }

  /**
   * Tests importing from a missing CSV file throws an exception.
   */
  public function testImportFromCsvMissingFile(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Cannot read CSV file "/nonexistent/path/to/file.csv".');

    $this->redirectHelper->importFromCsv('/nonexistent/path/to/file.csv');
  }

  /**
   * Tests deleting redirects listed in a CSV file.
   */
  public function testDeleteFromCsv(): void {
    $this->redirectHelper->create('remove-1', '/target-1');
    $this->redirectHelper->create('remove-2', '/target-2');
    $this->redirectHelper->create('keep', '/target-keep');

    $csv_path = $this->writeCsv([
      ['remove-1'],
      ['remove-2'],
    ]);

    $result = $this->redirectHelper->deleteFromCsv($csv_path);
    $this->assertEquals('Deleted 2.', $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $storage->resetCache();
    $this->assertCount(1, $storage->loadMultiple());
    $this->assertCount(1, $storage->loadByProperties(['redirect_source__path' => 'keep']));
  }

  /**
   * Tests that deleting a source with no redirect is skipped.
   */
  public function testDeleteFromCsvNotFound(): void {
    $csv_path = $this->writeCsv([['ghost']]);

    $result = $this->redirectHelper->deleteFromCsv($csv_path);
    $this->assertEquals('Skipped 1.', $result);
    $this->assertSame(['Redirect from "ghost" not found - skipped.'], $this->messengerMessages('warning'));
  }

  /**
   * Tests deleting a single language's redirect via a CSV language column.
   */
  public function testDeleteFromCsvWithLanguage(): void {
    $this->redirectHelper->create('page', '/en-target', 301, TRUE, 'en');
    $this->redirectHelper->create('page', '/fr-target', 301, TRUE, 'fr');

    $csv_path = $this->writeCsv([['page', '', '', 'fr']]);

    $result = $this->redirectHelper->deleteFromCsv($csv_path);
    $this->assertEquals('Deleted 1.', $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $storage->resetCache();
    $remaining = $storage->loadByProperties(['redirect_source__path' => 'page']);
    $this->assertCount(1, $remaining);
    $redirect = reset($remaining);
    $this->assertInstanceOf(RedirectEntity::class, $redirect);
    $this->assertEquals('en', $redirect->get('language')->value);
  }

  /**
   * Tests deleting redirects from a CSV file using sandbox batching.
   */
  public function testDeleteFromCsvSandbox(): void {
    $rows = [];
    for ($i = 0; $i < 125; $i++) {
      $this->redirectHelper->create('page-' . $i, '/target-' . $i, 301, FALSE);
      $rows[] = ['page-' . $i];
    }
    $csv_path = $this->writeCsv($rows);

    $result = $this->runBatch(fn(array &$sandbox): ?string => Helper::redirect($sandbox, 50)->deleteFromCsv($csv_path));

    $this->assertSame('Deleted 125.', $result);
    $this->assertSame(3, $this->batchInvocations);

    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $storage->resetCache();
    /** @phpstan-ignore method.impossibleType */
    $this->assertEmpty($storage->loadMultiple());
  }

  /**
   * Tests that 2 CSV runs in 1 hook keep separate tallies.
   */
  public function testCsvRunsInOneHookKeepSeparateTallies(): void {
    $this->redirectHelper->create('remove-me', '/target');
    $import_path = $this->writeCsv([['a', '/target-a'], ['b', '/target-b'], ['c', '/target-c']]);
    $delete_path = $this->writeCsv([['remove-me'], ['ghost']]);

    $results = $this->runBatch(fn(array &$sandbox): array => [
      Helper::redirect($sandbox, 2)->importFromCsv($import_path),
      Helper::redirect($sandbox, 2)->deleteFromCsv($delete_path),
    ]);

    $this->assertSame(['Created 3.', 'Deleted 1, skipped 1.'], $results);
    $this->assertSame(2, $this->batchInvocations);
  }

  /**
   * Tests path to URI conversion indirectly via create().
   *
   * @dataProvider dataProviderPathToUri
   */
  #[DataProvider('dataProviderPathToUri')]
  public function testPathToUri(string $target, string $expected_uri): void {
    $redirect = $this->redirectHelper->create('source', $target, 301, FALSE);

    $this->assertInstanceOf(RedirectEntity::class, $redirect);
    $this->assertEquals($expected_uri, $redirect->get('redirect_redirect')->uri);
  }

  /**
   * Data provider for testPathToUri().
   *
   * @return array<string, array{string, string}>
   *   Target path and the expected stored URI.
   */
  public static function dataProviderPathToUri(): array {
    return [
      'relative path' => ['target-page', 'internal:/target-page'],
      'absolute path' => ['/target-page', 'internal:/target-page'],
      'path with a query' => ['/target-page?a=1&b[]=2', 'internal:/target-page?a=1&b[]=2'],
      'path with a fragment' => ['target-page#part', 'internal:/target-page#part'],
      'path with a query and a fragment' => ['/target-page?a=1#part', 'internal:/target-page?a=1#part'],
      'path of a route' => ['/user/login', 'internal:/user/login'],
      'root path' => ['/', 'internal:/'],
      'empty path' => ['', 'internal:/'],
      'external URL' => ['https://example.com', 'https://example.com'],
      'external URL with a query and a fragment' => ['https://example.com/a?b=1#part', 'https://example.com/a?b=1#part'],
      'internal root URI' => ['internal:/', 'internal:/'],
      'base URI' => ['base:files/a.pdf', 'base:files/a.pdf'],
      'internal URI' => ['internal:/already-prefixed', 'internal:/already-prefixed'],
      'entity URI' => ['entity:node/1', 'entity:node/1'],
      'route URI' => ['route:<front>', 'route:<front>'],
      'front token' => ['<front>', 'route:<front>'],
      'no link token' => ['<nolink>', 'route:<nolink>'],
      'mailto URI' => ['mailto:info@example.com', 'mailto:info@example.com'],
    ];
  }

  /**
   * Create a redirect whose source has a query.
   *
   * @param string $path
   *   Source path.
   * @param array $query
   *   Source query.
   * @param string $uri
   *   Target URI.
   *
   * @return \Drupal\redirect\Entity\Redirect
   *   The saved redirect.
   */
  protected function createQueryRedirect(string $path, array $query, string $uri): RedirectEntity {
    $redirect = RedirectEntity::create(['redirect_redirect' => ['uri' => $uri], 'status_code' => 301, 'language' => LanguageInterface::LANGCODE_NOT_SPECIFIED]);
    $redirect->setSource($path, $query);
    $redirect->save();

    return $redirect;
  }

  /**
   * Get the lookup hash of every stored redirect.
   *
   * @return array<int, string|null>
   *   The hashes, in the order of creation.
   */
  protected function redirectHashes(): array {
    $hashes = [];

    foreach ($this->container->get('entity_type.manager')->getStorage('redirect')->loadMultiple() as $redirect) {
      $this->assertInstanceOf(RedirectEntity::class, $redirect);
      $hashes[] = $redirect->getHash();
    }

    return $hashes;
  }

  /**
   * Get the enabled state of every stored redirect.
   *
   * @return array<string, bool>
   *   The states, keyed by source path.
   */
  protected function enabledStates(): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');
    $storage->resetCache();
    $states = [];

    foreach ($storage->loadMultiple() as $redirect) {
      $this->assertInstanceOf(RedirectEntity::class, $redirect);
      $states[(string) $redirect->get('redirect_source')->path] = $redirect->isPublished();
    }

    return $states;
  }

  /**
   * A normalized, source-sorted snapshot of every stored redirect.
   *
   * @return array<int, array<string, int|string>>
   *   1 record per redirect with source, uri, status_code and language.
   */
  protected function snapshotRedirects(): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('redirect');

    $snapshot = [];
    foreach ($storage->loadMultiple() as $redirect) {
      /** @var \Drupal\redirect\Entity\Redirect $redirect */
      $snapshot[] = [
        'source' => (string) $redirect->get('redirect_source')->path,
        'uri' => (string) $redirect->get('redirect_redirect')->uri,
        'status_code' => (int) $redirect->get('status_code')->value,
        'language' => (string) $redirect->get('language')->value,
      ];
    }

    usort($snapshot, static fn(array $a, array $b): int => strcmp((string) $a['source'], (string) $b['source']));

    return $snapshot;
  }

  /**
   * Read a CSV file into an array of string-column rows.
   *
   * @param string $path
   *   Path to the CSV file.
   *
   * @return array<int, array<int, string>>
   *   The parsed rows.
   */
  protected function readCsv(string $path): array {
    $rows = [];

    $handle = fopen($path, 'r');
    $this->assertIsResource($handle);

    while (($columns = fgetcsv($handle, escape: '\\')) !== FALSE) {
      $rows[] = array_map(static fn($value): string => (string) $value, $columns);
    }

    fclose($handle);

    return $rows;
  }

}
