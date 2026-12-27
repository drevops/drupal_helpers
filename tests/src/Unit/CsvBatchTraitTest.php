<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Unit;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\drupal_helpers\Traits\BatchTrait;
use Drupal\drupal_helpers\Traits\CsvBatchTrait;
use org\bovigo\vfs\vfsStream;
use org\bovigo\vfs\vfsStreamDirectory;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for CsvBatchTrait.
 */
#[CoversTrait(CsvBatchTrait::class)]
class CsvBatchTraitTest extends TestCase {

  /**
   * The test helper instance using CsvBatchTrait.
   */
  protected CsvBatchTraitTestHelper $helper;

  /**
   * The reporter the helper records to.
   */
  protected Reporter $reporter;

  /**
   * The virtual file system root.
   */
  protected vfsStreamDirectory $root;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->reporter = new Reporter($this->createMock(LoggerChannelInterface::class), $this->createMock(MessengerInterface::class));

    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')->willReturnCallback(fn($input): string => strtr((string) $input->getUntranslatedString(), $input->getArguments()));

    $this->helper = new CsvBatchTraitTestHelper($this->createMock(EntityTypeManagerInterface::class), $this->reporter);
    $this->helper->setStringTranslation($translation);

    $this->root = vfsStream::setup('csv');
  }

  /**
   * Tests reading CSV records into named row records.
   *
   * @dataProvider dataProviderParseCsvRecords
   */
  #[DataProvider('dataProviderParseCsvRecords')]
  public function testParseCsvRecords(string $content, array $columns, array $expected): void {
    $file = vfsStream::newFile('data.csv')->withContent($content)->at($this->root);

    $this->assertSame($expected, $this->helper->call('parseCsvRecords', $file->url(), $columns));
  }

  /**
   * Data provider for testParseCsvRecords().
   */
  public static function dataProviderParseCsvRecords(): array {
    return [
      'empty file' => ['', ['a', 'b'], []],
      'all columns' => ["1,2\n", ['a', 'b'], [['line' => 1, 'a' => '1', 'b' => '2']]],
      'missing columns read as empty' => ["1\n", ['a', 'b', 'c'], [['line' => 1, 'a' => '1', 'b' => '', 'c' => '']]],
      'extra columns are dropped' => ["1,2,3\n", ['a'], [['line' => 1, 'a' => '1']]],
      'values are not trimmed' => [" 1 \n", ['a'], [['line' => 1, 'a' => ' 1 ']]],
      'blank lines keep line numbers' => ["1\n\n3\n", ['a'], [['line' => 1, 'a' => '1'], ['line' => 3, 'a' => '3']]],
      'column names are reindexed' => ["1,2\n", [5 => 'a', 9 => 'b'], [['line' => 1, 'a' => '1', 'b' => '2']]],
      'escaped formula cells are unescaped' => ["'=1+1,'@a\n", ['a', 'b'], [['line' => 1, 'a' => '=1+1', 'b' => '@a']]],
      'cells escaped before a newline only are unescaped' => ["\"'\n@a\"\n", ['a'], [['line' => 1, 'a' => "\n@a"]]],
      'other leading quotes are kept' => ["'abc\n", ['a'], [['line' => 1, 'a' => "'abc"]]],
      'escaped cells with leading spaces are unescaped' => ["' =1\n", ['a'], [['line' => 1, 'a' => ' =1']]],
    ];
  }

  /**
   * Tests that escaping and unescaping a cell round-trips.
   *
   * @dataProvider dataProviderEscapeCsvCell
   */
  #[DataProvider('dataProviderEscapeCsvCell')]
  public function testEscapeCsvCell(string $value, string $expected): void {
    $escaped = $this->helper->call('escapeCsvCell', $value);

    $this->assertSame($expected, $escaped);
    $this->assertSame($value, $this->helper->call('unescapeCsvCell', $escaped));
  }

  /**
   * Data provider for testEscapeCsvCell().
   */
  public static function dataProviderEscapeCsvCell(): array {
    return [
      'empty' => ['', ''],
      'path' => ['/about', '/about'],
      'relative path' => ['old-page', 'old-page'],
      'equals' => ['=HYPERLINK("https://example.com")', '\'=HYPERLINK("https://example.com")'],
      'plus' => ['+1', "'+1"],
      'minus' => ['-1', "'-1"],
      'at' => ['@SUM(A1)', "'@SUM(A1)"],
      'tab' => ["\t=1", "'\t=1"],
      'carriage return' => ["\r=1", "'\r'=1"],
      'leading quote' => ["'abc", "''abc"],
      'escaped formula' => ["'=1", "''=1"],
      'space before formula' => ['  =1+1', "'  =1+1"],
      'newline before formula' => ["\n@SUM(A1)", "'\n'@SUM(A1)"],
      'space before quote' => [" 'abc", "' 'abc"],
      'space before text' => ['  abc', '  abc'],
      'formula after semicolon' => ['/a;=1+1;b', "/a;'=1+1;b"],
      'formula after semicolon and space' => ['/a; -1', "/a;' -1"],
      'formula after newline' => ["/a\n=1+1", "/a\n'=1+1"],
      'quote after semicolon' => ["/a;'b", "/a;''b"],
      'several formulas' => ['=1;+2;@a', "'=1;'+2;'@a"],
      'semicolon before text' => ['/a;b', '/a;b'],
    ];
  }

  /**
   * Tests reading a required column value.
   *
   * @dataProvider dataProviderRequireColumn
   */
  #[DataProvider('dataProviderRequireColumn')]
  public function testRequireColumn(array $row, string $expected): void {
    $this->assertSame($expected, $this->helper->call('requireColumn', $row, 'a', 'missing a'));
  }

  /**
   * Data provider for testRequireColumn().
   */
  public static function dataProviderRequireColumn(): array {
    return [
      'plain value' => [['a' => 'x'], 'x'],
      'trimmed value' => [['a' => "  x\t"], 'x'],
      'zero is a value' => [['a' => '0'], '0'],
    ];
  }

  /**
   * Tests that an empty required column throws.
   *
   * @dataProvider dataProviderRequireColumnMissing
   */
  #[DataProvider('dataProviderRequireColumnMissing')]
  public function testRequireColumnMissing(array $row): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Missing a.');

    $this->helper->call('requireColumn', $row, 'a', 'Missing a.');
  }

  /**
   * Data provider for testRequireColumnMissing().
   */
  public static function dataProviderRequireColumnMissing(): array {
    return [
      'empty' => [['a' => '']],
      'whitespace' => [['a' => '   ']],
      'absent' => [['b' => 'x']],
    ];
  }

  /**
   * Tests language parsing defaults to language-neutral.
   *
   * @dataProvider dataProviderParseLanguage
   */
  #[DataProvider('dataProviderParseLanguage')]
  public function testParseLanguage(string $value, string $expected): void {
    $this->assertSame($expected, $this->helper->call('parseLanguage', $value));
  }

  /**
   * Data provider for testParseLanguage().
   */
  public static function dataProviderParseLanguage(): array {
    return [
      'empty' => ['', 'und'],
      'whitespace' => ['   ', 'und'],
      'code' => ['en', 'en'],
      'trimmed code' => ['  fr  ', 'fr'],
    ];
  }

  /**
   * Tests the CSV run summary built from a tally.
   *
   * @dataProvider dataProviderSummarizeCsvTally
   */
  #[DataProvider('dataProviderSummarizeCsvTally')]
  public function testSummarizeCsvTally(array $results, string $expected): void {
    (new \ReflectionProperty($this->helper, 'batchResults'))->setValue($this->helper, $results);

    $this->assertSame($expected, $this->helper->call('summarizeCsvTally'));
  }

  /**
   * Data provider for testSummarizeCsvTally().
   */
  public static function dataProviderSummarizeCsvTally(): array {
    return [
      'empty' => [[], 'No changes.'],
      'single status' => [[Reporter::DELETED => 1], 'Deleted 1.'],
      'listed in fixed order' => [[Reporter::FAILED => 1, Reporter::CREATED => 2, Reporter::UPDATED => 1], 'Created 2, updated 1, failed 1.'],
      'every status' => [[Reporter::SKIPPED => 1, Reporter::DELETED => 1, Reporter::UPDATED => 1, Reporter::CREATED => 1, Reporter::FAILED => 1], 'Created 1, updated 1, deleted 1, skipped 1, failed 1.'],
      'unknown status is ignored' => [[Reporter::CREATED => 1, 'unknown' => 5], 'Created 1.'],
    ];
  }

  /**
   * Tests processing a CSV file with handler outcomes and failures.
   */
  public function testBatchCsv(): void {
    $file = vfsStream::newFile('data.csv')->withContent("create,x\nfail,y\n\nskip,z\n")->at($this->root);
    $seen = [];

    $result = $this->helper->call('batchCsv', $file->url(), ['action', 'value'], function (array $row) use (&$seen): string {
      $seen[] = $row;

      if ($row['action'] === 'fail') {
        throw new \RuntimeException('bad row');
      }

      return $row['action'] === 'create' ? Reporter::CREATED : Reporter::SKIPPED;
    }, 'items');

    $this->assertSame('Created 1, skipped 1, failed 1.', $result);
    $this->assertSame([1, 2, 4], array_column($seen, 'line'));
    $this->assertSame(1, $this->reporter->count(Reporter::FAILED));
    $this->assertSame(['Line 2: bad row'], array_column(array_filter($this->reporter->messages(), fn(array $message): bool => $message['status'] === Reporter::FAILED), 'message'));
  }

  /**
   * Tests that consecutive non-sandbox runs do not share a tally.
   */
  public function testBatchCsvResetsTallyPerRun(): void {
    $file = vfsStream::newFile('data.csv')->withContent("a\nb\n")->at($this->root);
    $handler = fn(array $row): string => Reporter::CREATED;

    $this->assertSame('Created 2.', $this->helper->call('batchCsv', $file->url(), ['value'], $handler, 'items'));
    $this->assertSame('Created 2.', $this->helper->call('batchCsv', $file->url(), ['value'], $handler, 'items'));
  }

  /**
   * Tests that a sandbox run summarizes every chunk on completion.
   */
  public function testBatchCsvSandbox(): void {
    $file = vfsStream::newFile('data.csv')->withContent("a\nb\nc\nd\ne\n")->at($this->root);
    $sandbox = [];
    $this->helper->setSandbox($sandbox);
    $this->helper->setBatchSize(2);
    $calls = 0;

    do {
      $result = $this->helper->call('batchCsv', $file->url(), ['value'], fn(array $row): string => $row['value'] === 'c' ? Reporter::SKIPPED : Reporter::CREATED, 'items');
      $calls++;
      // Core and Drush unset '#finished' after each invocation.
      unset($sandbox['#finished']);
    } while ($result === NULL);

    $this->assertSame(3, $calls);
    $this->assertSame('Created 4, skipped 1.', $result);
  }

  /**
   * Tests that an empty CSV file reports no changes.
   */
  public function testBatchCsvEmpty(): void {
    $file = vfsStream::newFile('data.csv')->withContent("\n,\n")->at($this->root);

    $this->assertSame('No changes.', $this->helper->call('batchCsv', $file->url(), ['value'], fn(array $row): string => Reporter::CREATED, 'items'));
  }

}

/**
 * Concrete class exposing CsvBatchTrait methods for testing.
 */
class CsvBatchTraitTestHelper {

  use BatchTrait;
  use CsvBatchTrait;
  use StringTranslationTrait;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected Reporter $reporter,
  ) {}

  /**
   * {@inheritdoc}
   */
  protected function getEntityTypeManager(): EntityTypeManagerInterface {
    return $this->entityTypeManager;
  }

  /**
   * {@inheritdoc}
   */
  protected function getReporter(): Reporter {
    return $this->reporter;
  }

  /**
   * Invoke a protected method.
   *
   * @param string $method
   *   The method name.
   * @param mixed ...$args
   *   Arguments to pass.
   *
   * @return mixed
   *   The method return value.
   */
  public function call(string $method, mixed ...$args): mixed {
    return $this->{$method}(...$args);
  }

}
