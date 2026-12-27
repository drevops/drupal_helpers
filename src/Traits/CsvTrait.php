<?php

declare(strict_types=1);

namespace Drupal\drupal_helpers\Traits;

/**
 * Read headerless CSV files into row arrays.
 */
trait CsvTrait {

  /**
   * Read the non-blank records of a CSV file.
   *
   * A record with no non-whitespace value is skipped but still counted, so the
   * keys match the record numbers a spreadsheet shows.
   *
   * A file in the RFC 4180 format, where only a doubled quote escapes a quote,
   * is read as such. In any other file, a backslash also escapes a quote.
   *
   * @param string $file_path
   *   Absolute path to the CSV file.
   *
   * @return array<int, array<int, string|null>>
   *   Column values of each non-blank record, keyed by 1-based record number.
   *
   * @throws \RuntimeException
   *   If the file cannot be read or opened.
   */
  protected function readCsvRows(string $file_path): array {
    if (!is_readable($file_path)) {
      throw new \RuntimeException(sprintf('Cannot read CSV file "%s".', $file_path));
    }

    $handle = fopen($file_path, 'r');

    // @codeCoverageIgnoreStart
    if ($handle === FALSE) {
      throw new \RuntimeException(sprintf('Cannot open CSV file "%s".', $file_path));
    }
    // @codeCoverageIgnoreEnd
    $escape = $this->isRfc4180Csv((string) stream_get_contents($handle)) ? '' : '\\';
    rewind($handle);

    $rows = [];
    $line = 0;

    while (($columns = fgetcsv($handle, escape: $escape)) !== FALSE) {
      $line++;

      $has_value = (bool) array_filter($columns, static fn($value): bool => trim((string) $value) !== '');

      if ($has_value) {
        $rows[$line] = $columns;
      }
    }

    fclose($handle);

    return $rows;
  }

  /**
   * Check whether CSV content follows the RFC 4180 quoting rules.
   *
   * @param string $content
   *   The CSV content.
   *
   * @return bool
   *   TRUE when every cell is either unquoted and holds no quote, or fully
   *   quoted with each inner quote doubled.
   */
  protected function isRfc4180Csv(string $content): bool {
    return preg_match('/\A(?<cell>"(?:[^"]++|"")*+"(?=[,\r\n]|\z)|[^",\r\n]*+(?=[,\r\n]|\z))(?:[,\r\n](?&cell))*+\z/', $content) === 1;
  }

}
