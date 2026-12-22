<?php

declare(strict_types=1);

namespace Drupal\drupal_helpers\Helpers;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Url;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\drupal_helpers\Traits\CsvBatchTrait;
use Drupal\drupal_helpers\Traits\PathUriTrait;

/**
 * Redirect helpers for deploy hooks.
 *
 * Requires the 'redirect' contrib module.
 */
class Redirect extends HelperBase {

  use CsvBatchTrait;
  use PathUriTrait;

  /**
   * Names of the redirect CSV columns, in column order.
   */
  protected const CSV_COLUMNS = ['source', 'target', 'status_code', 'language'];

  /**
   * HTTP status codes that tell a client to follow the 'Location' header.
   */
  protected const REDIRECT_STATUS_CODES = [301, 302, 303, 307, 308];

  /**
   * {@inheritdoc}
   */
  public function requiredModules(): array {
    return ['redirect'];
  }

  /**
   * Create a redirect.
   *
   * @code
   * Helper::redirect()->create('old-page', '/new-page');
   * Helper::redirect()->create('legacy', 'https://example.com', 302);
   * Helper::redirect()->create('vieux', '/nouveau', langcode: 'fr');
   * @endcode
   *
   * @param string $source_path
   *   Source path (without leading slash, e.g., 'old-page').
   * @param string $target_path
   *   Redirect target path (e.g., '/new-page' or 'https://example.com').
   * @param int $status_code
   *   HTTP status code. Defaults to 301.
   * @param bool $skip_existing
   *   If TRUE, skip creating if a redirect for this source and language
   *   already exists. Defaults to TRUE.
   * @param string|null $langcode
   *   Language code the redirect applies to, or NULL for all languages.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface
   *   The created redirect, or the existing redirect for the source and
   *   language when skipped.
   */
  public function create(string $source_path, string $target_path, int $status_code = 301, bool $skip_existing = TRUE, ?string $langcode = NULL): ContentEntityInterface {
    $source_path = ltrim($source_path, '/');
    $langcode ??= LanguageInterface::LANGCODE_NOT_SPECIFIED;

    if ($skip_existing) {
      $existing = $this->loadRedirects($source_path, $langcode);
      if ($existing !== []) {
        $this->reporter->skipped($this->t('Redirect from "@source" already exists - skipped.', [
          '@source' => $source_path,
        ]));

        return reset($existing);
      }
    }

    $redirect = $this->saveRedirect($source_path, $target_path, $status_code, $langcode);

    $this->reporter->created($this->t('Created @code redirect: "@source" -> "@target".', [
      '@code' => $status_code,
      '@source' => $source_path,
      '@target' => $target_path,
    ]));

    return $redirect;
  }

  /**
   * Create multiple redirects.
   *
   * Sources that already have a redirect in the same language are skipped and
   * not counted.
   *
   * @code
   * Helper::redirect()->createMultiple([
   *   ['source' => 'old-page', 'target' => '/new-page'],
   *   ['source' => 'legacy', 'target' => 'https://example.com', 'status_code' => 302],
   *   ['source' => 'vieux', 'target' => '/nouveau', 'langcode' => 'fr'],
   * ]);
   * @endcode
   *
   * @param array $redirects
   *   Array of redirects, each being an array with keys:
   *   - 'source': Source path.
   *   - 'target': Target path.
   *   - 'status_code': (optional) HTTP status code. Defaults to 301.
   *   - 'langcode': (optional) Language code. Defaults to all languages.
   *
   * @return int
   *   Number of created redirects.
   */
  public function createMultiple(array $redirects): int {
    return $this->countCreated(function () use ($redirects): void {
      foreach ($redirects as $redirect) {
        $this->create($redirect['source'], $redirect['target'], $redirect['status_code'] ?? 301, TRUE, $redirect['langcode'] ?? NULL);
      }
    });
  }

  /**
   * Delete redirects by source path.
   *
   * When no redirect matches, the call is skipped with a warning.
   *
   * @code
   * Helper::redirect()->deleteBySource('old-page');
   * Helper::redirect()->deleteBySource('vieux', 'fr');
   * @endcode
   *
   * @param string $source_path
   *   Source path.
   * @param string|null $langcode
   *   Language code to match, or NULL to match any language.
   *
   * @return int
   *   Number of deleted redirects.
   */
  public function deleteBySource(string $source_path, ?string $langcode = NULL): int {
    $source_path = ltrim($source_path, '/');
    $storage = $this->entityTypeManager->getStorage('redirect');
    $properties = ['redirect_source__path' => $source_path];

    if ($langcode !== NULL) {
      $properties['language'] = $langcode;
    }

    return $this->deleteRedirects($source_path, $storage->loadByProperties($properties));
  }

  /**
   * Delete all redirect entities.
   *
   * @code
   * Helper::redirect()->deleteAll();
   * @endcode
   *
   * @return string|null
   *   Status message when finished, or NULL while in progress.
   */
  public function deleteAll(): ?string {
    return $this->batchEntity('redirect', NULL, function ($redirect): void {
      $redirect->delete();
    }, status: Reporter::DELETED);
  }

  /**
   * Export all redirects to a CSV file.
   *
   * Writes a headerless CSV with columns: source path, target path, HTTP status
   * code, and language code. The target is written without the 'internal:'
   * scheme so the file re-imports cleanly through importFromCsv().
   *
   * @code
   * Helper::redirect()->exportToCsv('/path/to/redirects.csv');
   * @endcode
   *
   * @param string $file_path
   *   Absolute path to the CSV file to write.
   *
   * @return string
   *   Status message describing how many redirects were exported.
   *
   * @throws \RuntimeException
   *   If the file cannot be written.
   */
  public function exportToCsv(string $file_path): string {
    return $this->exportEntitiesToCsv('redirect', $file_path, fn($redirect): ?array => $redirect instanceof ContentEntityInterface ? $this->toCsvRow($redirect) : NULL, 'redirects');
  }

  /**
   * Import redirects from a CSV file.
   *
   * CSV format (no header row):
   * - Column 1: Source path (e.g., 'old-page')
   * - Column 2: Target path (e.g., '/new-page' or 'https://example.com')
   * - Column 3: (optional) HTTP status code (default: 301)
   * - Column 4: (optional) Language code (default: all languages)
   *
   * Creates a redirect for each row, or updates the existing redirect for the
   * same source and language when its target or status code differs. Unchanged
   * rows are skipped.
   *
   * Malformed rows, including rows whose target cannot be built into a URL
   * (e.g., 'javascript:' targets), are reported with their line number and
   * counted as failed, and the import continues. The returned message
   * summarizes the created, updated, skipped and failed tallies.
   *
   * @code
   * Helper::redirect()->importFromCsv('/path/to/redirects.csv');
   *
   * // With sandbox for large files:
   * function my_module_deploy_001(array &$sandbox): ?string {
   *   return Helper::redirect($sandbox)->importFromCsv('/path/to/redirects.csv');
   * }
   * @endcode
   *
   * @param string $file_path
   *   Absolute path to the CSV file.
   *
   * @return string|null
   *   Status message when finished, or NULL while in progress (sandbox mode).
   *
   * @throws \RuntimeException
   *   If the file cannot be read.
   */
  public function importFromCsv(string $file_path): ?string {
    return $this->batchCsv($file_path, self::CSV_COLUMNS, function (array $row): string {
      [$source, $target, $status_code, $langcode] = $this->validateImportRow($row);

      return $this->upsert($source, $target, $status_code, $langcode);
    }, 'redirects');
  }

  /**
   * Delete redirects listed in a CSV file.
   *
   * Reads the CSV format of importFromCsv() and uses only the source path and
   * optional language columns to locate the redirects to delete. Rows with no
   * matching redirect are skipped; malformed rows are reported with their line
   * number and counted as failed, and the run continues.
   *
   * @code
   * Helper::redirect()->deleteFromCsv('/path/to/remove.csv');
   *
   * // With sandbox for large files:
   * function my_module_deploy_001(array &$sandbox): ?string {
   *   return Helper::redirect($sandbox)->deleteFromCsv('/path/to/remove.csv');
   * }
   * @endcode
   *
   * @param string $file_path
   *   Absolute path to the CSV file.
   *
   * @return string|null
   *   Status message when finished, or NULL while in progress (sandbox mode).
   *
   * @throws \RuntimeException
   *   If the file cannot be read.
   */
  public function deleteFromCsv(string $file_path): ?string {
    return $this->batchCsv($file_path, self::CSV_COLUMNS, function (array $row): string {
      [$source, $langcode] = $this->validateDeleteRow($row);

      return $this->deleteRow($source, $langcode);
    }, 'redirects');
  }

  /**
   * Validate and normalize a row for import.
   *
   * @param array $row
   *   A row record from parseCsvRecords().
   *
   * @return array{0: string, 1: string, 2: int, 3: string}
   *   Tuple of source path, target path, status code and language code.
   *
   * @throws \InvalidArgumentException
   *   If the row is missing a source or target, or has an invalid status code.
   */
  protected function validateImportRow(array $row): array {
    return [
      $this->requireColumn($row, 'source', 'Missing source path.'),
      $this->requireColumn($row, 'target', 'Missing target path.'),
      $this->parseStatusCode((string) $row['status_code']),
      $this->parseLanguage((string) $row['language']),
    ];
  }

  /**
   * Validate and normalize a row for deletion.
   *
   * @param array $row
   *   A row record from parseCsvRecords().
   *
   * @return array{0: string, 1: string}
   *   Tuple of source path and language code.
   *
   * @throws \InvalidArgumentException
   *   If the row is missing a source path.
   */
  protected function validateDeleteRow(array $row): array {
    return [
      $this->requireColumn($row, 'source', 'Missing source path.'),
      $this->parseLanguage((string) $row['language']),
    ];
  }

  /**
   * Parse a status code column value.
   *
   * @param string $value
   *   The raw column value.
   *
   * @return int
   *   The status code, defaulting to 301 when the column is empty.
   *
   * @throws \InvalidArgumentException
   *   If the value is not one of the REDIRECT_STATUS_CODES.
   */
  protected function parseStatusCode(string $value): int {
    $value = trim($value);

    if ($value === '') {
      return 301;
    }

    if (!ctype_digit($value)) {
      throw new \InvalidArgumentException(sprintf('Invalid status code "%s".', $value));
    }

    $code = (int) $value;

    if (!in_array($code, self::REDIRECT_STATUS_CODES, TRUE)) {
      throw new \InvalidArgumentException(sprintf('Status code "%s" is not a redirect status code (%s).', $value, implode(', ', self::REDIRECT_STATUS_CODES)));
    }

    return $code;
  }

  /**
   * Load redirect entities matching a source path and language.
   *
   * @param string $source_path
   *   Source path (without leading slash).
   * @param string $langcode
   *   Language code to match.
   *
   * @return array<int|string, \Drupal\Core\Entity\ContentEntityInterface>
   *   Matching redirect entities, keyed by entity ID.
   */
  protected function loadRedirects(string $source_path, string $langcode): array {
    $redirects = $this->entityTypeManager->getStorage('redirect')->loadByProperties([
      'redirect_source__path' => ltrim($source_path, '/'),
      'language' => $langcode,
    ]);

    return array_filter($redirects, static fn(EntityInterface $redirect): bool => $redirect instanceof ContentEntityInterface);
  }

  /**
   * Build and save a new redirect entity.
   *
   * @param string $source_path
   *   Source path (without leading slash).
   * @param string $target_path
   *   Redirect target path.
   * @param int $status_code
   *   HTTP status code.
   * @param string $langcode
   *   Language code the redirect applies to.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface
   *   The saved redirect entity.
   */
  protected function saveRedirect(string $source_path, string $target_path, int $status_code, string $langcode): ContentEntityInterface {
    /** @var \Drupal\Core\Entity\ContentEntityInterface $redirect */
    $redirect = $this->entityTypeManager->getStorage('redirect')->create([
      'redirect_source' => ['path' => ltrim($source_path, '/')],
      'redirect_redirect' => ['uri' => $this->pathToUri($target_path)],
      'status_code' => $status_code,
      'language' => $langcode,
    ]);
    $redirect->save();

    return $redirect;
  }

  /**
   * Create, update or skip a single redirect from an import row.
   *
   * @param string $source_path
   *   Source path (without leading slash).
   * @param string $target_path
   *   Redirect target path.
   * @param int $status_code
   *   HTTP status code.
   * @param string $langcode
   *   Language code the redirect applies to.
   *
   * @return string
   *   The outcome status: created, updated or skipped.
   *
   * @throws \InvalidArgumentException
   *   If the target cannot be built into a URL.
   */
  protected function upsert(string $source_path, string $target_path, int $status_code, string $langcode): string {
    $source_path = ltrim($source_path, '/');
    $uri = $this->targetUri($target_path);
    $existing = $this->loadRedirects($source_path, $langcode);

    if ($existing === []) {
      $this->saveRedirect($source_path, $target_path, $status_code, $langcode);
      $this->reporter->created($this->t('Created @code redirect: "@source" -> "@target".', [
        '@code' => $status_code,
        '@source' => $source_path,
        '@target' => $target_path,
      ]));

      return Reporter::CREATED;
    }

    /** @var \Drupal\Core\Entity\ContentEntityInterface $redirect */
    $redirect = reset($existing);
    $changed = FALSE;

    if ($this->firstValue($redirect, 'redirect_redirect', 'uri') !== $uri) {
      $redirect->set('redirect_redirect', ['uri' => $uri]);
      $changed = TRUE;
    }

    if ((int) $this->firstValue($redirect, 'status_code', 'value') !== $status_code) {
      $redirect->set('status_code', $status_code);
      $changed = TRUE;
    }

    if (!$changed) {
      $this->reporter->skipped($this->t('Redirect from "@source" unchanged - skipped.', [
        '@source' => $source_path,
      ]));

      return Reporter::SKIPPED;
    }

    $redirect->save();

    $this->reporter->updated($this->t('Updated @code redirect: "@source" -> "@target".', [
      '@code' => $status_code,
      '@source' => $source_path,
      '@target' => $target_path,
    ]));

    return Reporter::UPDATED;
  }

  /**
   * Convert a target path to a redirect URI that can be built into a URL.
   *
   * @param string $target_path
   *   Redirect target path.
   *
   * @return string
   *   The link field URI of the target.
   *
   * @throws \InvalidArgumentException
   *   If the URI has a scheme that core does not build, such as
   *   'javascript:', or names a route that does not exist.
   */
  protected function targetUri(string $target_path): string {
    $uri = $this->pathToUri($target_path);

    // The redirect module builds the URL on each request without catching
    // failures, so a target that fails to build breaks its source path.
    try {
      Url::fromUri($uri)->toString(TRUE);
    }
    catch (\InvalidArgumentException $exception) {
      throw new \InvalidArgumentException(sprintf('Invalid target "%s": %s', $target_path, $exception->getMessage()), 0, $exception);
    }

    return $uri;
  }

  /**
   * Delete the redirects matching a delete row, or skip when none match.
   *
   * @param string $source_path
   *   Source path (without leading slash).
   * @param string $langcode
   *   Language code to match.
   *
   * @return string
   *   The outcome status: deleted or skipped.
   */
  protected function deleteRow(string $source_path, string $langcode): string {
    $source_path = ltrim($source_path, '/');

    return $this->deleteRedirects($source_path, $this->loadRedirects($source_path, $langcode)) > 0 ? Reporter::DELETED : Reporter::SKIPPED;
  }

  /**
   * Delete the redirects found for a source path, or skip when none match.
   *
   * @param string $source_path
   *   Source path (without leading slash), for reporting.
   * @param array<int|string, \Drupal\Core\Entity\EntityInterface> $redirects
   *   The redirects to delete.
   *
   * @return int
   *   Number of deleted redirects.
   */
  protected function deleteRedirects(string $source_path, array $redirects): int {
    if ($redirects === []) {
      $this->reporter->skipped($this->t('Redirect from "@source" not found - skipped.', [
        '@source' => $source_path,
      ]), severity: Reporter::SEVERITY_WARNING);

      return 0;
    }

    $this->entityTypeManager->getStorage('redirect')->delete($redirects);

    $count = count($redirects);
    $this->reporter->deleted($this->formatPlural($count, 'Deleted 1 redirect from "@source".', 'Deleted @count redirects from "@source".', [
      '@source' => $source_path,
    ]), $count);

    return $count;
  }

  /**
   * Render a redirect entity as a CSV row.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $redirect
   *   The redirect entity.
   *
   * @return array<int, string>
   *   Columns: source path, target path, status code, language code.
   */
  protected function toCsvRow(ContentEntityInterface $redirect): array {
    return [
      $this->firstValue($redirect, 'redirect_source', 'path'),
      $this->uriToPath($this->firstValue($redirect, 'redirect_redirect', 'uri')),
      $this->firstValue($redirect, 'status_code', 'value'),
      $this->firstValue($redirect, 'language', 'value'),
    ];
  }

  /**
   * Read a single field item property as a string.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity to read from.
   * @param string $field
   *   The field name.
   * @param string $property
   *   The field item property to read (e.g., 'value', 'uri', 'path').
   *
   * @return string
   *   The property value cast to a string, or an empty string when absent.
   */
  protected function firstValue(ContentEntityInterface $entity, string $field, string $property): string {
    $values = $entity->get($field)->getValue();
    $first = $values[0] ?? [];

    return is_array($first) ? (string) ($first[$property] ?? '') : '';
  }

}
