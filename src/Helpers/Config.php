<?php

declare(strict_types=1);

namespace Drupal\drupal_helpers\Helpers;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\drupal_helpers\Report\Reporter;
use Symfony\Component\Yaml\Yaml;

/**
 * Configuration helpers for deploy hooks.
 */
class Config {

  use StringTranslationTrait;

  /**
   * Sentinel marking an omitted expected value.
   *
   * NULL is a valid config value, so it cannot mark an omitted $expected. A
   * NULL $expected guards the write like any other value.
   */
  protected const NO_EXPECTED = '__drupal_helpers_no_expected__';

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected ModuleExtensionList $moduleExtensionList,
    protected Reporter $reporter,
  ) {}

  /**
   * Set a value in a configuration object, optionally guarded.
   *
   * With no $expected argument, the value is written unconditionally. Any
   * $expected value enables a guard, including NULL.
   *
   * A guarded write applies only when the live value equals $expected. On a
   * mismatch, the write is skipped and reported as a warning with both values.
   * When a guarded call finds the live value already equal to $value, the call
   * is an idempotent no-op reported as skipped at status severity.
   *
   * @code
   * // Unconditional write:
   * Helper::config()->set('system.site', 'name', 'My Site');
   * // Guarded - applies only while the live value is still 'Old Name':
   * return Helper::config()->set('system.site', 'name', 'New Name', 'Old Name');
   * @endcode
   *
   * @param string $config_name
   *   Config name (e.g., 'system.site').
   * @param string $key
   *   Dot-separated key path (e.g., 'page.front').
   * @param mixed $value
   *   Value to set.
   * @param mixed $expected
   *   When provided, the value the live config must currently hold for the
   *   write to apply. Omit to write unconditionally.
   *
   * @return string
   *   A human-readable description of the outcome, suitable for returning
   *   directly as a deploy hook's output.
   */
  public function set(string $config_name, string $key, mixed $value, mixed $expected = self::NO_EXPECTED): string {
    $config = $this->configFactory->getEditable($config_name);

    if ($expected !== self::NO_EXPECTED) {
      $current = $config->get($key);

      if ($current === $value) {
        $message = $this->t('Value "@key" in "@config" already set - skipped.', [
          '@key' => $key,
          '@config' => $config_name,
        ]);
        $this->reporter->skipped($message);

        return (string) $message;
      }

      if ($current !== $expected) {
        $message = $this->t('Value "@key" in "@config" is "@current" but expected "@expected" - skipped.', [
          '@key' => $key,
          '@config' => $config_name,
          '@current' => $this->formatValue($current),
          '@expected' => $this->formatValue($expected),
        ]);
        $this->reporter->skipped($message, severity: Reporter::SEVERITY_WARNING);

        return (string) $message;
      }
    }

    $config->set($key, $value)->save();

    $message = $this->t('Set "@key" in "@config".', [
      '@key' => $key,
      '@config' => $config_name,
    ]);
    $this->reporter->updated($message);

    return (string) $message;
  }

  /**
   * Get a value from a configuration object.
   *
   * @code
   * $site_name = Helper::config()->get('system.site', 'name');
   * @endcode
   *
   * @param string $config_name
   *   Config name.
   * @param string $key
   *   Dot-separated key path.
   *
   * @return mixed
   *   Config value.
   */
  public function get(string $config_name, string $key): mixed {
    return $this->configFactory->get($config_name)->get($key);
  }

  /**
   * Delete a configuration object.
   *
   * A missing config object is skipped with a warning.
   *
   * @code
   * Helper::config()->delete('my_module.settings');
   * @endcode
   *
   * @param string $config_name
   *   Config name to delete.
   */
  public function delete(string $config_name): void {
    $config = $this->configFactory->getEditable($config_name);

    if ($config->isNew()) {
      $this->reporter->skipped($this->t('Config "@config" not found - skipped.', [
        '@config' => $config_name,
      ]), severity: Reporter::SEVERITY_WARNING);

      return;
    }

    $config->delete();

    $this->reporter->deleted($this->t('Deleted config "@config".', [
      '@config' => $config_name,
    ]));
  }

  /**
   * Import a config from a module's config/install directory.
   *
   * Creates the config if it does not exist, or updates it if it does.
   *
   * @code
   * Helper::config()->import('my_module', 'views.view.my_view');
   * Helper::config()->import('my_module', 'node.type.page', 'optional');
   * @endcode
   *
   * @param string $module
   *   Module machine name.
   * @param string $config_name
   *   Config name (e.g., 'views.view.my_view').
   * @param string $subdirectory
   *   Config subdirectory. Defaults to 'install'.
   *
   * @throws \InvalidArgumentException
   *   When the config name or subdirectory would resolve outside the module's
   *   'config/' directory.
   * @throws \RuntimeException
   *   When the config file does not exist or does not contain a mapping.
   */
  public function import(string $module, string $config_name, string $subdirectory = 'install'): void {
    foreach (['config name' => $config_name, 'subdirectory' => $subdirectory] as $label => $segment) {
      if (in_array($segment, ['', '.', '..'], TRUE) || strpbrk($segment, "/\\\0") !== FALSE) {
        throw new \InvalidArgumentException(sprintf('Invalid %s "%s": it must be a single path segment.', $label, $segment));
      }
    }

    $module_path = $this->moduleExtensionList->getPath($module);
    $file_path = $module_path . '/config/' . $subdirectory . '/' . $config_name . '.yml';

    if (!file_exists($file_path)) {
      throw new \RuntimeException(sprintf('Config file "%s" not found.', $file_path));
    }

    $data = Yaml::parseFile($file_path);

    if (!is_array($data)) {
      throw new \RuntimeException(sprintf('Config file "%s" does not contain a mapping.', $file_path));
    }

    $config = $this->configFactory->getEditable($config_name);
    $existed = !$config->isNew();
    $config->setData($data)->save();

    $message = $this->t('Imported config "@config" from "@module".', [
      '@config' => $config_name,
      '@module' => $module,
    ]);

    if ($existed) {
      $this->reporter->updated($message);

      return;
    }

    $this->reporter->created($message);
  }

  /**
   * Import multiple configs from a module.
   *
   * @code
   * Helper::config()->importMultiple('my_module', [
   *   'views.view.my_view',
   *   'field.storage.node.field_custom',
   * ]);
   * @endcode
   *
   * @param string $module
   *   Module machine name.
   * @param array $config_names
   *   Array of config names.
   * @param string $subdirectory
   *   Config subdirectory. Defaults to 'install'.
   *
   * @throws \InvalidArgumentException
   *   When a config name or the subdirectory is not a single path segment, or
   *   the module does not exist.
   * @throws \RuntimeException
   *   When a config file does not exist or does not contain a mapping.
   */
  public function importMultiple(string $module, array $config_names, string $subdirectory = 'install'): void {
    foreach ($config_names as $config_name) {
      $this->import($module, $config_name, $subdirectory);
    }
  }

  /**
   * Set the site front page.
   *
   * @code
   * Helper::config()->setFrontPage('/node/1');
   * @endcode
   *
   * @param string $path
   *   Path to use as front page (e.g., '/node/1').
   */
  public function setFrontPage(string $path): void {
    if (!str_starts_with($path, '/')) {
      $path = '/' . $path;
    }

    $this->set('system.site', 'page.front', $path);
  }

  /**
   * Format a config value for display in an operation message.
   *
   * @param mixed $value
   *   The value to format.
   *
   * @return string
   *   A compact, single-line representation: booleans as TRUE/FALSE, NULL as
   *   NULL, arrays as inline YAML, and scalars as their string form with line
   *   breaks escaped.
   */
  protected function formatValue(mixed $value): string {
    if (is_bool($value)) {
      return $value ? 'TRUE' : 'FALSE';
    }

    if (is_array($value)) {
      return Yaml::dump($value, 0);
    }

    if (is_scalar($value)) {
      return str_replace(["\r\n", "\r", "\n"], '\n', (string) $value);
    }

    return 'NULL';
  }

}
