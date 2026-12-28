<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Unit;

use Drupal\drupal_helpers\Traits\CsvTrait;
use org\bovigo\vfs\vfsStream;
use org\bovigo\vfs\vfsStreamDirectory;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Tests for CsvTrait.
 */
#[CoversTrait(CsvTrait::class)]
class CsvTraitTest extends TestCase {

  /**
   * The test helper instance using CsvTrait.
   */
  protected CsvTraitTestHelper $helper;

  /**
   * The virtual file system root.
   */
  protected vfsStreamDirectory $root;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->helper = new CsvTraitTestHelper();
    $this->root = vfsStream::setup('csv');
  }

  /**
   * Tests reading CSV records.
   *
   * @dataProvider dataProviderReadCsvRows
   */
  #[DataProvider('dataProviderReadCsvRows')]
  public function testReadCsvRows(string $content, array $expected): void {
    $file = vfsStream::newFile('data.csv')->withContent($content)->at($this->root);

    $this->assertSame($expected, $this->helper->doReadCsvRows($file->url()));
  }

  /**
   * Data provider for testReadCsvRows().
   */
  public static function dataProviderReadCsvRows(): array {
    return [
      'empty file' => ['', []],
      'single record' => ["a,b,c\n", [1 => ['a', 'b', 'c']]],
      'no trailing newline' => ['a,b', [1 => ['a', 'b']]],
      'single column' => ["a\n", [1 => ['a']]],
      'uneven columns' => ["a\nb,c,d\n", [1 => ['a'], 2 => ['b', 'c', 'd']]],
      'values are not trimmed' => [" a , b \n", [1 => [' a ', ' b ']]],
      'blank line is skipped but counted' => ["a,b\n\nc,d\n", [1 => ['a', 'b'], 3 => ['c', 'd']]],
      'empty columns are skipped but counted' => ["a,b\n,,\nc,d\n", [1 => ['a', 'b'], 3 => ['c', 'd']]],
      'whitespace-only record is skipped' => ["a\n  ,\t\nb\n", [1 => ['a'], 3 => ['b']]],
      'leading empty column is kept' => [",b\n", [1 => ['', 'b']]],
      'quoted comma' => ["\"a,b\",c\n", [1 => ['a,b', 'c']]],
      'escaped quote' => ["\"say \"\"hi\"\"\",x\n", [1 => ['say "hi"', 'x']]],
      'backslash escape' => ["\"a\\\"b\",c\n", [1 => ['a\\"b', 'c']]],
      'backslash before a doubled quote' => ["\"a\\\"\"b\",c\n", [1 => ['a\\"b', 'c']]],
      'trailing backslash' => ["\"a,\\\",b\nc,d\n", [1 => ['a,\\', 'b'], 2 => ['c', 'd']]],
      'multi-line field counts as 1 record' => ["\"a\nb\",c\nd\n", [1 => ["a\nb", 'c'], 2 => ['d']]],
      'windows line endings' => ["a,b\r\nc,d\r\n", [1 => ['a', 'b'], 2 => ['c', 'd']]],
      'only blank records' => ["\n,\n \n", []],
    ];
  }

  /**
   * Tests reading a file that is larger than the regular expression stack.
   */
  public function testReadCsvRowsLargeFile(): void {
    $rows = 100000;
    $file = vfsStream::newFile('data.csv')->withContent(str_repeat("\"a\\\"\"b\",\"c \"\"d\"\"\"\n", $rows))->at($this->root);

    $result = $this->helper->doReadCsvRows($file->url());

    $this->assertCount($rows, $result);
    $this->assertSame(['a\\"b', 'c "d"'], $result[$rows]);
  }

  /**
   * Tests reading a large file without the JIT compiler of PCRE.
   *
   * PCRE applies its backtrack limit differently without the compiler. A
   * separate process keeps patterns that are already compiled out of the test.
   */
  #[RunInSeparateProcess]
  public function testReadCsvRowsLargeFileWithoutJit(): void {
    // cspell:ignore pcre
    ini_set('pcre.jit', '0');

    $this->testReadCsvRowsLargeFile();
  }

  /**
   * Tests that a failed format check throws an exception.
   */
  #[RunInSeparateProcess]
  public function testReadCsvRowsFormatCheckFails(): void {
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1');
    $file = vfsStream::newFile('data.csv')->withContent("\"a\"\"b\",c\n")->at($this->root);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Cannot detect the format of CSV file "vfs://csv/data.csv": Backtrack limit exhausted.');

    $this->helper->doReadCsvRows($file->url());
  }

  /**
   * Tests that a missing file throws an exception.
   */
  public function testReadCsvRowsMissingFile(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Cannot read CSV file "vfs://csv/missing.csv".');

    $this->helper->doReadCsvRows(vfsStream::url('csv/missing.csv'));
  }

  /**
   * Tests that an unreadable file throws an exception.
   */
  public function testReadCsvRowsUnreadableFile(): void {
    $file = vfsStream::newFile('locked.csv', 0000)->withContent("a,b\n")->at($this->root);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Cannot read CSV file "vfs://csv/locked.csv".');

    $this->helper->doReadCsvRows($file->url());
  }

}

/**
 * Concrete class exposing CsvTrait methods for testing.
 */
class CsvTraitTestHelper {

  use CsvTrait;

  /**
   * Exposes readCsvRows() for testing.
   *
   * @param string $file_path
   *   Path to the CSV file.
   *
   * @return array<int, array<int, string|null>>
   *   Column values of each non-blank record, keyed by record number.
   */
  public function doReadCsvRows(string $file_path): array {
    return $this->readCsvRows($file_path);
  }

}
