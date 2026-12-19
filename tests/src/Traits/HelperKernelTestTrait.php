<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Traits;

use Drupal\drupal_helpers\Report\Reporter;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\FieldConfigInterface;

/**
 * Builds the fixtures and runs the batches that helper kernel tests share.
 */
trait HelperKernelTestTrait {

  /**
   * Temporary files created by the test, removed by removeTempFiles().
   *
   * @var string[]
   */
  protected array $tempFiles = [];

  /**
   * Number of invocations the last runBatch() call made.
   */
  protected int $batchInvocations = 0;

  /**
   * Create a field instance on a bundle, and its storage when absent.
   *
   * @param string $entity_type
   *   Entity type ID.
   * @param string $bundle
   *   Bundle machine name.
   * @param string $field_name
   *   Machine name of the field.
   * @param string $type
   *   Field type.
   * @param string $label
   *   Field label.
   *
   * @return \Drupal\field\FieldConfigInterface
   *   The saved field instance.
   */
  protected function createFieldFixture(string $entity_type, string $bundle, string $field_name, string $type = 'string', string $label = 'Field'): FieldConfigInterface {
    if (FieldStorageConfig::loadByName($entity_type, $field_name) === NULL) {
      FieldStorageConfig::create(['field_name' => $field_name, 'entity_type' => $entity_type, 'type' => $type])->save();
    }

    $field = FieldConfig::create(['field_name' => $field_name, 'entity_type' => $entity_type, 'bundle' => $bundle, 'label' => $label]);
    $field->save();

    return $field;
  }

  /**
   * Create a taxonomy vocabulary.
   *
   * @param string $vid
   *   Vocabulary machine name.
   * @param string $name
   *   Vocabulary label.
   */
  protected function createVocabularyFixture(string $vid = 'tags', string $name = 'Tags'): void {
    $this->container->get('entity_type.manager')->getStorage('taxonomy_vocabulary')->create(['vid' => $vid, 'name' => $name])->save();
  }

  /**
   * Run a batched hook body until it finishes, the way core and Drush do.
   *
   * Each invocation receives the shared sandbox, and '#finished' is read and
   * then removed before the next invocation.
   *
   * @param callable $hook
   *   The hook body, receiving the sandbox by reference.
   * @param array $sandbox
   *   The sandbox shared by the invocations (by reference).
   * @param int $max_invocations
   *   Number of invocations after which the test fails.
   *
   * @return mixed
   *   The return value of the last invocation.
   */
  protected function runBatch(callable $hook, array &$sandbox = [], int $max_invocations = 100): mixed {
    $this->batchInvocations = 0;

    while ($this->batchInvocations < $max_invocations) {
      $this->batchInvocations++;
      $result = $hook($sandbox);
      $finished = $sandbox['#finished'] ?? 1;
      unset($sandbox['#finished']);

      if ($finished >= 1) {
        return $result;
      }
    }

    $this->fail(sprintf('The batch did not finish within %d invocations.', $max_invocations));
  }

  /**
   * Get the shared reporter service.
   *
   * @return \Drupal\drupal_helpers\Report\Reporter
   *   The reporter.
   */
  protected function reporter(): Reporter {
    return $this->container->get('drupal_helpers.reporter');
  }

  /**
   * Get the messages the reporter recorded, as status and message pairs.
   *
   * @return array<int, array{string, string}>
   *   Each recorded message as a status and message pair, in order.
   */
  protected function reportedMessages(): array {
    return array_map(fn(array $record): array => [$record['status'], $record['message']], $this->reporter()->messages());
  }

  /**
   * Get the messenger messages of a type as strings.
   *
   * @param string $type
   *   The message type, such as 'status' or 'warning'.
   *
   * @return string[]
   *   The messages.
   */
  protected function messengerMessages(string $type): array {
    return array_map(fn($message): string => (string) $message, $this->container->get('messenger')->messagesByType($type));
  }

  /**
   * Build a unique temporary file path and track it for removal.
   *
   * @param string $extension
   *   File extension.
   *
   * @return string
   *   The file path.
   */
  protected function tempFile(string $extension = 'csv'): string {
    $path = $this->container->get('file_system')->getTempDirectory() . '/drupal_helpers_' . uniqid() . '.' . $extension;
    $this->tempFiles[] = $path;

    return $path;
  }

  /**
   * Write rows to a tracked temporary CSV file.
   *
   * @param array<int, array<int, string>> $rows
   *   CSV rows.
   *
   * @return string
   *   Path to the written CSV file.
   */
  protected function writeCsv(array $rows): string {
    $path = $this->tempFile();

    $handle = fopen($path, 'w');
    $this->assertIsResource($handle);

    foreach ($rows as $row) {
      fputcsv($handle, fields: $row, escape: '\\');
    }

    fclose($handle);

    return $path;
  }

  /**
   * Remove the temporary files the test created.
   */
  protected function removeTempFiles(): void {
    foreach ($this->tempFiles as $path) {
      if (file_exists($path)) {
        unlink($path);
      }
    }

    $this->tempFiles = [];
  }

}
