<?php

declare(strict_types=1);

namespace Drupal\drupal_helpers\Helpers;

use Drupal\Core\Language\LanguageInterface;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\drupal_helpers\Traits\CsvBatchTrait;
use Drupal\path_alias\PathAliasInterface;

/**
 * URL alias helpers for deploy hooks.
 *
 * Requires the core 'path_alias' module.
 */
class Alias extends HelperBase {

  use CsvBatchTrait;

  /**
   * Names of the alias CSV columns, in column order.
   */
  protected const CSV_COLUMNS = ['path', 'alias', 'language'];

  /**
   * {@inheritdoc}
   */
  public function requiredModules(): array {
    return ['path_alias'];
  }

  /**
   * Create a URL alias.
   *
   * @code
   * Helper::alias()->create('/node/1', '/about-us');
   * Helper::alias()->create('/node/2', '/a-propos', 'fr');
   * @endcode
   *
   * @param string $path
   *   System path (e.g., '/node/1'). A leading slash is added if missing.
   * @param string $alias
   *   URL alias (e.g., '/about-us'). A leading slash is added if missing.
   * @param string|null $langcode
   *   Language code. Defaults to language-neutral when NULL.
   * @param bool $skip_existing
   *   If TRUE, skip creating when the language already has an alias for this
   *   system path, or already uses the alias string. Defaults to TRUE.
   *
   * @return \Drupal\path_alias\PathAliasInterface
   *   Created alias entity, or the existing one when skipped.
   */
  public function create(string $path, string $alias, ?string $langcode = NULL, bool $skip_existing = TRUE): PathAliasInterface {
    $path = $this->normalizePath($path);
    $alias = $this->normalizeAlias($alias);
    $langcode ??= LanguageInterface::LANGCODE_NOT_SPECIFIED;

    if ($skip_existing) {
      $existing = $this->findByPath($path, $langcode);
      if ($existing instanceof PathAliasInterface) {
        $this->reporter->skipped($this->t('Alias for "@path" already exists - skipped.', [
          '@path' => $path,
        ]));

        return $existing;
      }

      $taken = $this->findByAlias($alias, $langcode);
      if ($taken instanceof PathAliasInterface) {
        $this->reporter->skipped($this->t('Alias "@alias" is already in use - skipped.', [
          '@alias' => $alias,
        ]));

        return $taken;
      }
    }

    return $this->saveNewAlias($path, $alias, $langcode);
  }

  /**
   * Create multiple URL aliases.
   *
   * Aliases whose system path or alias string already exists are skipped and
   * not counted.
   *
   * @code
   * Helper::alias()->createMultiple([
   *   ['path' => '/node/1', 'alias' => '/about-us'],
   *   ['path' => '/node/2', 'alias' => '/a-propos', 'langcode' => 'fr'],
   * ]);
   * @endcode
   *
   * @param array $aliases
   *   Array of aliases, each being an array with keys:
   *   - 'path': System path.
   *   - 'alias': URL alias.
   *   - 'langcode': (optional) Language code. Defaults to language-neutral.
   *
   * @return int
   *   Number of created aliases.
   */
  public function createMultiple(array $aliases): int {
    return $this->countCreated(function () use ($aliases): void {
      foreach ($aliases as $alias) {
        $this->create($alias['path'], $alias['alias'], $alias['langcode'] ?? NULL);
      }
    });
  }

  /**
   * Find an alias by system path.
   *
   * @code
   * $alias = Helper::alias()->findByPath('/node/1');
   * @endcode
   *
   * @param string $path
   *   System path (e.g., '/node/1'). A leading slash is added if missing.
   * @param string|null $langcode
   *   Language code to match, or NULL to match any language.
   *
   * @return \Drupal\path_alias\PathAliasInterface|null
   *   Alias entity or NULL if not found.
   */
  public function findByPath(string $path, ?string $langcode = NULL): ?PathAliasInterface {
    return $this->findByProperty('path', $this->normalizePath($path), $langcode);
  }

  /**
   * Find an alias by its alias string.
   *
   * @code
   * $alias = Helper::alias()->findByAlias('/about-us');
   * @endcode
   *
   * @param string $alias
   *   URL alias (e.g., '/about-us'). A leading slash is added if missing.
   * @param string|null $langcode
   *   Language code to match, or NULL to match any language.
   *
   * @return \Drupal\path_alias\PathAliasInterface|null
   *   Alias entity or NULL if not found.
   */
  public function findByAlias(string $alias, ?string $langcode = NULL): ?PathAliasInterface {
    return $this->findByProperty('alias', $this->normalizeAlias($alias), $langcode);
  }

  /**
   * Rename the alias for a system path.
   *
   * An alias that already has the new value is skipped and not saved. A missing
   * alias is skipped with a warning.
   *
   * @code
   * Helper::alias()->updateByPath('/node/1', '/about-us');
   * @endcode
   *
   * @param string $path
   *   System path to locate (e.g., '/node/1').
   * @param string $alias
   *   New URL alias (e.g., '/about-us').
   * @param string|null $langcode
   *   Language code to match, or NULL to match any language.
   *
   * @return \Drupal\path_alias\PathAliasInterface|null
   *   Updated or unchanged alias entity, or NULL if no matching alias was
   *   found.
   */
  public function updateByPath(string $path, string $alias, ?string $langcode = NULL): ?PathAliasInterface {
    $path = $this->normalizePath($path);
    $alias = $this->normalizeAlias($alias);

    $path_alias = $this->findByPath($path, $langcode);

    if (!$path_alias instanceof PathAliasInterface) {
      $this->reportMissing('path', $path);

      return NULL;
    }

    $this->applyAlias($path_alias, $alias);

    return $path_alias;
  }

  /**
   * Retarget an alias to a new system path.
   *
   * An alias that already points to the new path is skipped and not saved. A
   * missing alias is skipped with a warning.
   *
   * @code
   * Helper::alias()->updateByAlias('/about-us', '/node/5');
   * @endcode
   *
   * @param string $alias
   *   URL alias to locate (e.g., '/about-us').
   * @param string $path
   *   New system path (e.g., '/node/5').
   * @param string|null $langcode
   *   Language code to match, or NULL to match any language.
   *
   * @return \Drupal\path_alias\PathAliasInterface|null
   *   Updated or unchanged alias entity, or NULL if no matching alias was
   *   found.
   */
  public function updateByAlias(string $alias, string $path, ?string $langcode = NULL): ?PathAliasInterface {
    $alias = $this->normalizeAlias($alias);
    $path = $this->normalizePath($path);

    $path_alias = $this->findByAlias($alias, $langcode);

    if (!$path_alias instanceof PathAliasInterface) {
      $this->reportMissing('alias', $alias);

      return NULL;
    }

    if ($path_alias->getPath() === $path) {
      $this->reporter->skipped($this->t('Alias "@alias" already points to "@path" - skipped.', [
        '@alias' => $alias,
        '@path' => $path,
      ]));

      return $path_alias;
    }

    $path_alias->setPath($path);
    $path_alias->save();

    $this->reporter->updated($this->t('Retargeted alias "@alias" -> "@path".', [
      '@alias' => $alias,
      '@path' => $path,
    ]));

    return $path_alias;
  }

  /**
   * Delete aliases by system path.
   *
   * When no alias matches, the call is skipped with a warning.
   *
   * @code
   * Helper::alias()->deleteByPath('/node/1');
   * @endcode
   *
   * @param string $path
   *   System path (e.g., '/node/1'). A leading slash is added if missing.
   * @param string|null $langcode
   *   Language code to match, or NULL to match any language.
   *
   * @return int
   *   Number of deleted aliases.
   */
  public function deleteByPath(string $path, ?string $langcode = NULL): int {
    return $this->deleteByProperty('path', $this->normalizePath($path), $langcode);
  }

  /**
   * Delete aliases by their alias string.
   *
   * When no alias matches, the call is skipped with a warning.
   *
   * @code
   * Helper::alias()->deleteByAlias('/about-us');
   * @endcode
   *
   * @param string $alias
   *   URL alias (e.g., '/about-us'). A leading slash is added if missing.
   * @param string|null $langcode
   *   Language code to match, or NULL to match any language.
   *
   * @return int
   *   Number of deleted aliases.
   */
  public function deleteByAlias(string $alias, ?string $langcode = NULL): int {
    return $this->deleteByProperty('alias', $this->normalizeAlias($alias), $langcode);
  }

  /**
   * Delete all URL aliases.
   *
   * @code
   * Helper::alias()->deleteAll();
   * @endcode
   *
   * @return string|null
   *   Status message when finished, or NULL while in progress.
   */
  public function deleteAll(): ?string {
    return $this->batchEntity('path_alias', NULL, function ($path_alias): void {
      $path_alias->delete();
    }, status: Reporter::DELETED);
  }

  /**
   * Export all URL aliases to a CSV file.
   *
   * Writes a headerless CSV with columns: system path, URL alias and language
   * code, in the format read by importFromCsv().
   *
   * @code
   * Helper::alias()->exportToCsv('/path/to/aliases.csv');
   * @endcode
   *
   * @param string $file_path
   *   Absolute path to the CSV file to write.
   *
   * @return string
   *   Status message describing how many aliases were exported.
   *
   * @throws \RuntimeException
   *   If the file cannot be written.
   */
  public function exportToCsv(string $file_path): string {
    return $this->exportEntitiesToCsv('path_alias', $file_path, fn($path_alias): ?array => $path_alias instanceof PathAliasInterface ? [
      $path_alias->getPath(),
      $path_alias->getAlias(),
      (string) $path_alias->get('langcode')->value,
    ] : NULL, 'aliases');
  }

  /**
   * Import URL aliases from a CSV file.
   *
   * CSV format (no header row):
   * - Column 1: System path (e.g., '/node/1')
   * - Column 2: URL alias (e.g., '/about-us')
   * - Column 3: (optional) Language code (default: language-neutral)
   *
   * Creates an alias for each row, or renames the existing alias of the same
   * system path and language when it differs. Unchanged rows are skipped.
   *
   * Malformed rows, and rows whose alias another system path already uses in
   * the same language, are reported with their line number and counted as
   * failed, and the import continues. The returned message summarizes the
   * created, updated, skipped and failed tallies.
   *
   * @code
   * Helper::alias()->importFromCsv('/path/to/aliases.csv');
   *
   * // With sandbox for large files:
   * function my_module_deploy_001(array &$sandbox): ?string {
   *   return Helper::alias($sandbox)->importFromCsv('/path/to/aliases.csv');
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
      [$path, $alias, $langcode] = $this->validateImportRow($row);

      return $this->upsert($path, $alias, $langcode);
    }, 'aliases');
  }

  /**
   * Delete URL aliases listed in a CSV file.
   *
   * Reads the CSV format of importFromCsv() and uses only the system path and
   * optional language columns to locate the aliases to delete. Rows with no
   * matching alias are skipped; malformed rows are reported with their line
   * number and counted as failed, and the run continues.
   *
   * @code
   * Helper::alias()->deleteFromCsv('/path/to/remove.csv');
   *
   * // With sandbox for large files:
   * function my_module_deploy_001(array &$sandbox): ?string {
   *   return Helper::alias($sandbox)->deleteFromCsv('/path/to/remove.csv');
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
      $path = $this->normalizePath($this->requireColumn($row, 'path', 'Missing system path.'));
      $langcode = $this->parseLanguage((string) $row['language']);

      return $this->deleteByProperty('path', $path, $langcode) > 0 ? Reporter::DELETED : Reporter::SKIPPED;
    }, 'aliases');
  }

  /**
   * Validate and normalize a row for import.
   *
   * @param array $row
   *   A row record from parseCsvRecords().
   *
   * @return array{0: string, 1: string, 2: string}
   *   Tuple of system path, URL alias and language code.
   *
   * @throws \InvalidArgumentException
   *   If the row is missing a system path or alias.
   */
  protected function validateImportRow(array $row): array {
    return [
      $this->normalizePath($this->requireColumn($row, 'path', 'Missing system path.')),
      $this->normalizeAlias($this->requireColumn($row, 'alias', 'Missing alias.')),
      $this->parseLanguage((string) $row['language']),
    ];
  }

  /**
   * Create, rename or skip the alias of a system path from an import row.
   *
   * @param string $path
   *   Normalized system path.
   * @param string $alias
   *   Normalized URL alias.
   * @param string $langcode
   *   Language code to match and assign.
   *
   * @return string
   *   The outcome status: created, updated or skipped.
   *
   * @throws \InvalidArgumentException
   *   If another system path already uses the alias in the same language.
   */
  protected function upsert(string $path, string $alias, string $langcode): string {
    $taken = $this->findByAlias($alias, $langcode);

    if ($taken instanceof PathAliasInterface && $taken->getPath() !== $path) {
      throw new \InvalidArgumentException(sprintf('Alias "%s" is already in use by "%s".', $alias, $taken->getPath()));
    }

    // A path can hold several aliases, so the exact mapping is matched first
    // to avoid renaming a sibling alias of the same path.
    if ($taken instanceof PathAliasInterface) {
      return $this->applyAlias($taken, $alias);
    }

    $path_alias = $this->findByPath($path, $langcode);

    if (!$path_alias instanceof PathAliasInterface) {
      $this->saveNewAlias($path, $alias, $langcode);

      return Reporter::CREATED;
    }

    return $this->applyAlias($path_alias, $alias);
  }

  /**
   * Build, save and report a new alias entity.
   *
   * @param string $path
   *   Normalized system path.
   * @param string $alias
   *   Normalized URL alias.
   * @param string $langcode
   *   Language code to assign.
   *
   * @return \Drupal\path_alias\PathAliasInterface
   *   The saved alias entity.
   */
  protected function saveNewAlias(string $path, string $alias, string $langcode): PathAliasInterface {
    /** @var \Drupal\path_alias\PathAliasInterface $path_alias */
    $path_alias = $this->entityTypeManager->getStorage('path_alias')->create([
      'path' => $path,
      'alias' => $alias,
      'langcode' => $langcode,
    ]);
    $path_alias->save();

    $this->reporter->created($this->t('Created alias: "@path" -> "@alias".', [
      '@path' => $path,
      '@alias' => $alias,
    ]));

    return $path_alias;
  }

  /**
   * Set the alias string of an existing alias entity, or skip when unchanged.
   *
   * @param \Drupal\path_alias\PathAliasInterface $path_alias
   *   The alias entity to update.
   * @param string $alias
   *   Normalized URL alias.
   *
   * @return string
   *   The outcome status: updated or skipped.
   */
  protected function applyAlias(PathAliasInterface $path_alias, string $alias): string {
    $path = $path_alias->getPath();

    if ($path_alias->getAlias() === $alias) {
      $this->reporter->skipped($this->t('Alias for path "@path" is already "@alias" - skipped.', [
        '@path' => $path,
        '@alias' => $alias,
      ]));

      return Reporter::SKIPPED;
    }

    $path_alias->setAlias($alias);
    $path_alias->save();

    $this->reporter->updated($this->t('Updated alias for path "@path" -> "@alias".', [
      '@path' => $path,
      '@alias' => $alias,
    ]));

    return Reporter::UPDATED;
  }

  /**
   * Find a single alias entity by a base-field property.
   *
   * @param string $property
   *   Property name ('path' or 'alias').
   * @param string $value
   *   Property value to match.
   * @param string|null $langcode
   *   Language code to match, or NULL to match any language.
   *
   * @return \Drupal\path_alias\PathAliasInterface|null
   *   Alias entity or NULL if not found.
   */
  protected function findByProperty(string $property, string $value, ?string $langcode): ?PathAliasInterface {
    $properties = [$property => $value];

    if ($langcode !== NULL) {
      $properties['langcode'] = $langcode;
    }

    /** @var \Drupal\path_alias\PathAliasInterface[] $matches */
    $matches = $this->entityTypeManager->getStorage('path_alias')->loadByProperties($properties);

    return $matches ? reset($matches) : NULL;
  }

  /**
   * Delete alias entities matching a base-field property.
   *
   * @param string $property
   *   Property name ('path' or 'alias').
   * @param string $value
   *   Property value to match.
   * @param string|null $langcode
   *   Language code to match, or NULL to match any language.
   *
   * @return int
   *   Number of deleted aliases.
   */
  protected function deleteByProperty(string $property, string $value, ?string $langcode): int {
    $storage = $this->entityTypeManager->getStorage('path_alias');
    $properties = [$property => $value];

    if ($langcode !== NULL) {
      $properties['langcode'] = $langcode;
    }

    $path_aliases = $storage->loadByProperties($properties);

    if ($path_aliases === []) {
      $this->reportMissing($property, $value);

      return 0;
    }

    $storage->delete($path_aliases);

    $count = count($path_aliases);
    $args = ['@property' => $property, '@value' => $value];
    $this->reporter->deleted($this->formatPlural($count, 'Deleted 1 alias with @property "@value".', 'Deleted @count aliases with @property "@value".', $args), $count);

    return $count;
  }

  /**
   * Report a missing alias as a skip at warning severity.
   *
   * @param string $property
   *   Property the alias was looked up by ('path' or 'alias').
   * @param string $value
   *   Property value that matched nothing.
   */
  protected function reportMissing(string $property, string $value): void {
    $args = ['@value' => $value];
    $message = $property === 'path' ? $this->t('Alias for path "@value" not found - skipped.', $args) : $this->t('Alias "@value" not found - skipped.', $args);

    $this->reporter->skipped($message, severity: Reporter::SEVERITY_WARNING);
  }

  /**
   * Ensure a path has a single leading slash.
   *
   * @param string $path
   *   System path.
   *
   * @return string
   *   Path with a single leading slash.
   */
  protected function normalizePath(string $path): string {
    return '/' . ltrim($path, '/');
  }

  /**
   * Convert an alias to the form 'path_alias' stores on save.
   *
   * PathAlias::preSave() trims whitespace and trailing slashes, so lookups and
   * comparisons use the same form.
   *
   * @param string $alias
   *   URL alias.
   *
   * @return string
   *   Alias with a single leading slash and no surrounding whitespace or
   *   trailing slashes.
   */
  protected function normalizeAlias(string $alias): string {
    return rtrim($this->normalizePath(trim($alias)), '\\/');
  }

}
