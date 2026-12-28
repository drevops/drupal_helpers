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
   *   If the file cannot be read or opened, or its format cannot be detected.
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
    $content = (string) stream_get_contents($handle);

    try {
      $escape = $this->isRfc4180Csv($content) ? '' : '\\';
    }
    catch (\RuntimeException $exception) {
      fclose($handle);

      throw new \RuntimeException(sprintf('Cannot detect the format of CSV file "%s": %s.', $file_path, $exception->getMessage()), 0, $exception);
    }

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
   *
   * @throws \RuntimeException
   *   If a cell cannot be checked.
   */
  protected function isRfc4180Csv(string $content): bool {
    $length = strlen($content);
    $offset = 0;

    // Match 1 cell at a time, because a single match of a large file exceeds
    // the backtrack limit of regular expressions.
    do {
      $result = preg_match('/\G(?:"(?:[^"]++|"")*+"|[^",\r\n]*+)(?:[,\r\n]|\z)/', $content, $matches, 0, $offset);

      if ($result === FALSE) {
        throw new \RuntimeException(preg_last_error_msg());
      }

      if ($result === 0) {
        return FALSE;
      }

      $offset += strlen($matches[0]);
    } while ($offset < $length);

    return TRUE;
  }

}
