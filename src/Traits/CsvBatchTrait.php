<?php

declare(strict_types=1);

namespace Drupal\drupal_helpers\Traits;

use Drupal\Core\Language\LanguageInterface;
use Drupal\drupal_helpers\Report\Reporter;

/**
 * Batch-process CSV files row by row and export entities to CSV files.
 *
 * Each processed row resolves to 1 reporter status, and the run returns a
 * per-status summary. Classes using this trait must also use BatchTrait and
 * StringTranslationTrait.
 */
trait CsvBatchTrait {

  use CsvTrait;

  /**
   * Statuses listed, in order, in the CSV run summary.
   */
  protected const CSV_SUMMARY_STATUSES = [
    Reporter::CREATED,
    Reporter::UPDATED,
    Reporter::DELETED,
    Reporter::SKIPPED,
    Reporter::FAILED,
  ];

  /**
   * Leading characters that make a spreadsheet read a cell as a formula.
   */
  protected const CSV_FORMULA_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

  /**
   * Parse and batch-process a CSV file, 1 handler call per row.
   *
   * Reads the file once on the first call. A handler that throws marks its row
   * as failed, reported with its line number, and the run continues.
   *
   * Per-status counts accumulate in the batch 'results', so a resumed batch
   * reports the whole run and not only the last chunk.
   *
   * @param string $file_path
   *   Absolute path to the CSV file.
   * @param string[] $columns
   *   Names given to the CSV columns, in column order.
   * @param callable $handler
   *   Per-row callback receiving a row record from parseCsvRecords() and
   *   returning the outcome status. It may throw to mark the row as failed.
   * @param string $label
   *   Human-readable label of the processed items (e.g., 'redirects').
   *
   * @return string|null
   *   Summary message when finished, or NULL while in progress (sandbox mode).
   *
   * @throws \RuntimeException
   *   If the file cannot be read.
   */
  protected function batchCsv(string $file_path, array $columns, callable $handler, string $label): ?string {
    $rows = $this->batchNeedsItems() ? $this->parseCsvRecords($file_path, $columns) : [];

    $process = function (array $row, array $context) use ($handler): void {
      try {
        $status = (string) $handler($row);
      }
      catch (\Throwable $exception) {
        $this->getReporter()->failed($this->t('Line @line: @message', [
          '@line' => $row['line'],
          '@message' => $exception->getMessage(),
        ]));
        $status = Reporter::FAILED;
      }

      $context['results'][$status] = ($context['results'][$status] ?? 0) + 1;
    };

    $result = $this->batch($rows, $process, $label, status: NULL);

    return $result === NULL ? NULL : $this->summarizeCsvTally();
  }

  /**
   * Read a CSV file into named row records tagged with their line number.
   *
   * @param string $file_path
   *   Absolute path to the CSV file.
   * @param string[] $columns
   *   Names given to the CSV columns, in column order.
   *
   * @return array<int, array<string, int|string>>
   *   1 record per non-blank line, in file order, with a 'line' key and 1 key
   *   per column name. A missing column reads as an empty string, and a cell
   *   escaped by escapeCsvCell() reads as its original value.
   *
   * @throws \RuntimeException
   *   If the file cannot be read or opened.
   */
  protected function parseCsvRecords(string $file_path, array $columns): array {
    $rows = [];

    foreach ($this->readCsvRows($file_path) as $line => $values) {
      $row = ['line' => $line];

      foreach (array_values($columns) as $index => $name) {
        $row[$name] = $this->unescapeCsvCell((string) ($values[$index] ?? ''));
      }

      $rows[] = $row;
    }

    return $rows;
  }

  /**
   * Read a required column value from a row record.
   *
   * @param array $row
   *   A row record from parseCsvRecords().
   * @param string $column
   *   The column name.
   * @param string $message
   *   The failure message when the value is empty.
   *
   * @return string
   *   The trimmed column value.
   *
   * @throws \InvalidArgumentException
   *   If the trimmed value is empty.
   */
  protected function requireColumn(array $row, string $column, string $message): string {
    $value = trim((string) ($row[$column] ?? ''));

    if ($value === '') {
      throw new \InvalidArgumentException($message);
    }

    return $value;
  }

  /**
   * Parse a language column value.
   *
   * @param string $value
   *   The raw column value.
   *
   * @return string
   *   The language code, defaulting to language-neutral when the column is
   *   empty.
   */
  protected function parseLanguage(string $value): string {
    $value = trim($value);

    return $value === '' ? LanguageInterface::LANGCODE_NOT_SPECIFIED : $value;
  }

  /**
   * Escape a cell that a spreadsheet would read as a formula.
   *
   * A cell whose first character after any leading spaces and newlines is a
   * formula character or a single quote gets a leading single quote, which
   * unescapeCsvCell() removes.
   *
   * @param string $value
   *   The cell value.
   *
   * @return string
   *   The escaped cell value.
   */
  protected function escapeCsvCell(string $value): string {
    return $this->startsWithCsvFormula($value) ? "'" . $value : $value;
  }

  /**
   * Reverse escapeCsvCell().
   *
   * Removes a leading single quote only when the rest of the cell is a value
   * that escapeCsvCell() escapes, so other values that start with a single
   * quote read unchanged.
   *
   * @param string $value
   *   The cell value.
   *
   * @return string
   *   The original cell value.
   */
  protected function unescapeCsvCell(string $value): string {
    if (!str_starts_with($value, "'")) {
      return $value;
    }

    $rest = substr($value, 1);

    return $this->startsWithCsvFormula($rest) ? $rest : $value;
  }

  /**
   * Check whether a cell starts with a formula character or a single quote.
   *
   * Spreadsheets can trim leading spaces before they evaluate a cell, so
   * leading spaces and newlines are skipped.
   *
   * @param string $value
   *   The cell value.
   *
   * @return bool
   *   TRUE when the first character after leading spaces and newlines is a
   *   formula character or a single quote.
   */
  protected function startsWithCsvFormula(string $value): bool {
    return in_array(substr(ltrim($value, " \n"), 0, 1), [...self::CSV_FORMULA_PREFIXES, "'"], TRUE);
  }

  /**
   * Write every entity of a type to a headerless CSV file.
   *
   * Entities are loaded in chunks of the batch size, in ID order. Cells that a
   * spreadsheet would read as a formula are escaped with escapeCsvCell().
   *
   * @param string $entity_type
   *   Entity type ID.
   * @param string $file_path
   *   Absolute path to the CSV file to write.
   * @param callable $to_row
   *   Callback receiving an entity and returning its CSV columns, or NULL to
   *   leave the entity out.
   * @param string $label
   *   Human-readable label of the exported items (e.g., 'redirects').
   *
   * @return string
   *   Status message describing how many entities were exported.
   *
   * @throws \RuntimeException
   *   If the file cannot be written.
   */
  protected function exportEntitiesToCsv(string $entity_type, string $file_path, callable $to_row, string $label): string {
    $entity_type_manager = $this->getEntityTypeManager();
    $storage = $entity_type_manager->getStorage($entity_type);
    $id_key = (string) $entity_type_manager->getDefinition($entity_type)->getKey('id');

    $ids = array_values($storage->getQuery()->accessCheck(FALSE)->sort($id_key)->execute());

    if (!is_writable(dirname($file_path))) {
      throw new \RuntimeException(sprintf('Cannot write CSV file "%s".', $file_path));
    }

    $handle = fopen($file_path, 'w');

    // @codeCoverageIgnoreStart
    if ($handle === FALSE) {
      throw new \RuntimeException(sprintf('Cannot open CSV file "%s" for writing.', $file_path));
    }
    // @codeCoverageIgnoreEnd
    $count = 0;

    foreach (array_chunk($ids, max(1, $this->batchSize)) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $entity) {
        $row = $to_row($entity);

        if ($row === NULL) {
          continue;
        }

        $row = array_map(fn($cell) => is_string($cell) ? $this->escapeCsvCell($cell) : $cell, $row);

        // @codeCoverageIgnoreStart
        if (fputcsv($handle, $row, escape: '\\') === FALSE) {
          fclose($handle);

          throw new \RuntimeException(sprintf('Cannot write to CSV file "%s".', $file_path));
        }
        // @codeCoverageIgnoreEnd
        $count++;
      }

      $storage->resetCache($chunk);
    }

    // @codeCoverageIgnoreStart
    if (!fclose($handle)) {
      throw new \RuntimeException(sprintf('Cannot close CSV file "%s".', $file_path));
    }
    // @codeCoverageIgnoreEnd
    $message = $this->t('@label: exported @count to "@file".', [
      '@label' => ucfirst($label),
      '@count' => $count,
      '@file' => $file_path,
    ]);
    $this->getReporter()->message($message);

    return (string) $message;
  }

  /**
   * Read the CSV run tally of the last batch, defaulting every status to 0.
   *
   * @return array<string, int>
   *   The per-status counts, keyed by status.
   */
  protected function readTally(): array {
    $tally = [];
    foreach (self::CSV_SUMMARY_STATUSES as $status) {
      $tally[$status] = (int) ($this->batchResults[$status] ?? 0);
    }

    return $tally;
  }

  /**
   * Build a summary of the CSV run tally of the last batch.
   *
   * @return string
   *   A summary such as "Created 3, updated 1, skipped 2, failed 1.", or "No
   *   changes." when nothing was recorded.
   */
  protected function summarizeCsvTally(): string {
    $tally = $this->readTally();

    $segments = [];
    foreach (self::CSV_SUMMARY_STATUSES as $status) {
      if ($tally[$status] > 0) {
        $segments[] = $status . ' ' . $tally[$status];
      }
    }

    if ($segments === []) {
      return 'No changes.';
    }

    return ucfirst(implode(', ', $segments)) . '.';
  }

}
