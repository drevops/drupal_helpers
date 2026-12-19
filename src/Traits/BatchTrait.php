<?php

declare(strict_types=1);

namespace Drupal\drupal_helpers\Traits;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\drupal_helpers\Report\Reporter;

/**
 * Provides sandbox batching support for helper services.
 *
 * Classes using this trait must also use StringTranslationTrait.
 *
 * Each batched call in a deploy hook keeps its own state in the sandbox, so 1
 * hook can make several batched calls. The calls run in order: a call waits
 * until every earlier call has finished, and '#finished' reports the progress
 * of all calls together.
 *
 * A call finds its state by its position among the batched calls of an
 * invocation. The position restarts when '#finished' is absent. Core and Drush
 * unset '#finished' after each invocation, and a custom runner must do the
 * same.
 */
trait BatchTrait {

  /**
   * Sandbox key holding the state of each batched call, in call order.
   */
  protected const BATCH_STATES = '_drupal_helpers_batches';

  /**
   * Sandbox key holding the position of the next batched call.
   */
  protected const BATCH_CURSOR = '_drupal_helpers_cursor';

  /**
   * Callback return value that counts an item as skipped.
   */
  protected const BATCH_ITEM_SKIPPED = '_drupal_helpers_batch_item_skipped';

  /**
   * The sandbox array, or NULL for non-batched operations.
   */
  protected ?array $sandbox = NULL;

  /**
   * The batch size for batched operations.
   */
  protected int $batchSize = 50;

  /**
   * Number of failed items listed in the completion warning before truncation.
   */
  protected int $errorSummaryLimit = 10;

  /**
   * The 'results' accumulator of the most recent batch() call.
   */
  protected array $batchResults = [];

  /**
   * Get the entity type manager.
   *
   * @return \Drupal\Core\Entity\EntityTypeManagerInterface
   *   The entity type manager service.
   */
  abstract protected function getEntityTypeManager(): EntityTypeManagerInterface;

  /**
   * Get the reporter.
   *
   * @return \Drupal\drupal_helpers\Report\Reporter
   *   The reporter service.
   */
  abstract protected function getReporter(): Reporter;

  /**
   * Set the sandbox array.
   *
   * @param array &$sandbox
   *   The deploy hook sandbox array (passed by reference).
   */
  public function setSandbox(array &$sandbox): void {
    $this->sandbox = &$sandbox;
  }

  /**
   * Set the batch size.
   *
   * @param int $batch_size
   *   Number of items to process per batch.
   */
  public function setBatchSize(int $batch_size): void {
    $this->batchSize = $batch_size;
  }

  /**
   * Process an array of items with optional sandbox batching.
   *
   * When no sandbox is set, all items are processed at once. When a sandbox
   * is set (via the facade), items are processed in batches.
   *
   * The callback receives each item and a context array:
   * - 'index': zero-based position of the current item.
   * - 'total': total number of items being processed.
   * - 'results': an accumulator array that persists across batches (passed by
   *    reference).
   * @code
   * function (mixed $item, array $context): void {
   * }
   * @endcode
   *
   * With $continue_on_error, a callback that throws does not abort the run:
   * the failure is recorded and the remaining items are still processed. The
   * completion message reports the number of failures, and a warning lists
   * the failed items.
   *
   * @param array $items
   *   Array of items to process.
   * @param callable $callback
   *   Callback receiving each item and a context array.
   * @param string $label
   *   Human-readable label for status messages (e.g., 'redirects').
   * @param bool $continue_on_error
   *   TRUE to record per-item failures and keep processing; FALSE (default) to
   *   let a thrown error abort the run.
   * @param string|null $status
   *   Reporter status the processed items are counted under (defaults to
   *   'processed'). Pass NULL when the callback already reports each item, to
   *   avoid double counting.
   *
   * @return string|null
   *   Status message when finished, or NULL while in progress.
   */
  public function batch(array $items, callable $callback, string $label = 'items', bool $continue_on_error = FALSE, ?string $status = Reporter::PROCESSED): ?string {
    if ($this->sandbox === NULL) {
      return $this->batchAll($items, $callback, $label, $continue_on_error, $status);
    }

    $slot = $this->batchClaimSlot();

    if ($this->batchWaits($slot)) {
      $this->batchUpdateProgress();

      return NULL;
    }

    $this->sandbox[self::BATCH_STATES][$slot] ??= $this->batchInitState($items, $label);

    $state = &$this->sandbox[self::BATCH_STATES][$slot];

    if ($state['message'] === NULL) {
      foreach (array_slice($state['items'], $state['current'], max(1, $this->batchSize)) as $item) {
        $context = ['index' => $state['current'], 'total' => $state['total'], 'results' => &$state['results']];

        if (!$this->batchInvoke($callback, $item, $context, $continue_on_error, $state['errors'])) {
          $state['skipped']++;
        }

        $state['current']++;
      }

      if ($state['current'] >= $state['total']) {
        $state['message'] = $this->batchFinish($label, $state['total'], $state['errors'], $status, $state['skipped']);
        // The items are not read again once the call has finished.
        unset($state['items']);
      }
    }

    $this->batchResults = $state['results'];
    $message = $state['message'];
    unset($state);

    $this->batchUpdateProgress();

    return $message;
  }

  /**
   * Process entities with optional sandbox batching.
   *
   * Builds an entity query from the type, bundle and conditions, then
   * delegates to batchEntityQuery() to load and process each match.
   *
   * @param string $entity_type
   *   Entity type ID.
   * @param string|null $bundle
   *   Bundle machine name, or NULL to process all bundles.
   * @param callable $callback
   *   Callback receiving each entity and a context array.
   * @param array $conditions
   *   Additional query conditions as ['field' => 'value'] pairs.
   * @param bool $continue_on_error
   *   TRUE to record per-item failures and keep processing; FALSE (default) to
   *   let a thrown error abort the run.
   * @param string|null $status
   *   Reporter status the processed entities are counted under (defaults to
   *   'processed'). Pass NULL when the callback already reports each entity.
   *
   * @return string|null
   *   Status message when finished, or NULL while in progress.
   */
  public function batchEntity(string $entity_type, ?string $bundle, callable $callback, array $conditions = [], bool $continue_on_error = FALSE, ?string $status = Reporter::PROCESSED): ?string {
    $query = $this->buildEntityQuery($entity_type, $bundle, $conditions);

    return $this->batchEntityQuery($query, $callback, $continue_on_error, $status);
  }

  /**
   * Process the results of an entity query with optional sandbox batching.
   *
   * The query runs once and its IDs are stored in the sandbox. Each matched
   * entity is loaded and passed to the callback. An ID whose entity no longer
   * loads is counted as skipped, not processed.
   *
   * @param \Drupal\Core\Entity\Query\QueryInterface $query
   *   The entity query selecting the entities to process.
   * @param callable $callback
   *   Callback receiving each entity and a context array.
   * @param bool $continue_on_error
   *   TRUE to record per-item failures and keep processing; FALSE (default) to
   *   let a thrown error abort the run.
   * @param string|null $status
   *   Reporter status the processed entities are counted under (defaults to
   *   'processed'). Pass NULL when the callback already reports each entity.
   *
   * @return string|null
   *   Status message when finished, or NULL while in progress.
   */
  protected function batchEntityQuery(QueryInterface $query, callable $callback, bool $continue_on_error = FALSE, ?string $status = Reporter::PROCESSED): ?string {
    $entity_type = $query->getEntityTypeId();
    $ids = [];

    if ($this->batchNeedsItems()) {
      // Query::execute() returns an int only when the query has the "count"
      // flag set, which batching never does; guard it anyway for PHPStan.
      $result = $query->execute();
      $ids = is_array($result) ? array_values($result) : [];
    }

    $storage = $this->getEntityTypeManager()->getStorage($entity_type);

    return $this->batch($ids, function ($id, array $context) use ($storage, $callback): ?string {
      $entity = $storage->load($id);

      if ($entity === NULL) {
        return self::BATCH_ITEM_SKIPPED;
      }

      $callback($entity, $context);

      return NULL;
    }, $entity_type . ' entities', $continue_on_error, $status);
  }

  /**
   * Check whether the next batch() call needs its items.
   *
   * A batched call that has already started keeps its items in the sandbox,
   * and a call that waits for an earlier call does not read them yet. Callers
   * check this to skip an expensive query or file read.
   *
   * @return bool
   *   TRUE when the next batch() call starts from the items it receives.
   */
  protected function batchNeedsItems(): bool {
    if ($this->sandbox === NULL) {
      return TRUE;
    }

    $slot = $this->batchNextSlot();

    return !isset($this->sandbox[self::BATCH_STATES][$slot]) && !$this->batchWaits($slot);
  }

  /**
   * Process all items at once, without a sandbox.
   *
   * @param array $items
   *   Array of items to process.
   * @param callable $callback
   *   Callback receiving each item and a context array.
   * @param string $label
   *   Human-readable label for status messages.
   * @param bool $continue_on_error
   *   TRUE to record per-item failures and keep processing.
   * @param string|null $status
   *   Reporter status the processed items are counted under, or NULL.
   *
   * @return string
   *   The completion status message.
   */
  protected function batchAll(array $items, callable $callback, string $label, bool $continue_on_error, ?string $status): string {
    $this->batchResults = [];

    if ($items === []) {
      return $this->batchReportEmpty($label);
    }

    $total = count($items);
    $errors = [];
    $skipped = 0;
    // A callback can start another batch on this helper, so the accumulator
    // stays local until the run ends.
    $results = [];

    foreach (array_values($items) as $index => $item) {
      $context = ['index' => $index, 'total' => $total, 'results' => &$results];

      if (!$this->batchInvoke($callback, $item, $context, $continue_on_error, $errors)) {
        $skipped++;
      }
    }

    $this->batchResults = $results;

    return $this->batchFinish($label, $total, $errors, $status, $skipped);
  }

  /**
   * Build the sandbox state of a batched call.
   *
   * @param array $items
   *   Array of items to process.
   * @param string $label
   *   Human-readable label for status messages.
   *
   * @return array
   *   The state, with its completion 'message' already set when there are no
   *   items.
   */
  protected function batchInitState(array $items, string $label): array {
    $state = [
      'items' => array_values($items),
      'total' => count($items),
      'current' => 0,
      'results' => [],
      'errors' => [],
      'skipped' => 0,
      'message' => NULL,
    ];

    if ($state['total'] === 0) {
      $state['message'] = $this->batchReportEmpty($label);
      unset($state['items']);
    }

    return $state;
  }

  /**
   * Report that there is nothing to process.
   *
   * @param string $label
   *   Human-readable label for status messages.
   *
   * @return string
   *   The completion status message.
   */
  protected function batchReportEmpty(string $label): string {
    $message = $this->t('No @label to process.', ['@label' => $label]);
    $this->getReporter()->message($message);

    return (string) $message;
  }

  /**
   * Get the position of the next batched call in this invocation.
   *
   * @return int
   *   The zero-based position.
   */
  protected function batchNextSlot(): int {
    // Each batched call sets '#finished', so its absence marks the first call
    // of an invocation.
    if (!isset($this->sandbox['#finished'])) {
      return 0;
    }

    return (int) ($this->sandbox[self::BATCH_CURSOR] ?? 0);
  }

  /**
   * Claim the position of the current batched call.
   *
   * @return int
   *   The zero-based position of the call.
   */
  protected function batchClaimSlot(): int {
    $slot = $this->batchNextSlot();
    $this->sandbox[self::BATCH_CURSOR] = $slot + 1;

    return $slot;
  }

  /**
   * Check whether a batched call must wait for an earlier call.
   *
   * @param int $slot
   *   The position of the call.
   *
   * @return bool
   *   TRUE when an earlier call has not finished.
   */
  protected function batchWaits(int $slot): bool {
    for ($i = 0; $i < $slot; $i++) {
      if (($this->sandbox[self::BATCH_STATES][$i]['message'] ?? NULL) === NULL) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Set '#finished' to the mean progress of the batched calls.
   *
   * A call that has not started counts as 0, so '#finished' reaches 1 only
   * when every call has finished.
   */
  protected function batchUpdateProgress(): void {
    $states = $this->sandbox[self::BATCH_STATES] ?? [];
    $count = max(count($states), (int) ($this->sandbox[self::BATCH_CURSOR] ?? 0), 1);
    $done = 0.0;

    for ($i = 0; $i < $count; $i++) {
      $state = $states[$i] ?? NULL;

      if ($state === NULL) {
        continue;
      }

      $done += $state['message'] !== NULL ? 1.0 : $state['current'] / $state['total'];
    }

    $this->sandbox['#finished'] = $done / $count;
  }

  /**
   * Build an entity query for a type, optional bundle and conditions.
   *
   * The returned query is configured but not executed.
   *
   * @param string $entity_type
   *   Entity type ID.
   * @param string|null $bundle
   *   Bundle machine name, or NULL to query all bundles.
   * @param array $conditions
   *   Additional query conditions as ['field' => 'value'] pairs.
   *
   * @return \Drupal\Core\Entity\Query\QueryInterface
   *   The configured entity query.
   */
  protected function buildEntityQuery(string $entity_type, ?string $bundle, array $conditions): QueryInterface {
    $entity_type_manager = $this->getEntityTypeManager();
    $query = $entity_type_manager->getStorage($entity_type)->getQuery()->accessCheck(FALSE);

    if ($bundle !== NULL) {
      $bundle_key = $entity_type_manager->getDefinition($entity_type)->getKey('bundle');
      if ($bundle_key) {
        $query->condition($bundle_key, $bundle);
      }
    }

    foreach ($conditions as $field => $value) {
      $query->condition($field, $value);
    }

    return $query;
  }

  /**
   * Invoke the batch callback for a single item, optionally tolerating errors.
   *
   * @param callable $callback
   *   The per-item callback.
   * @param mixed $item
   *   The item to process.
   * @param array $context
   *   The callback context ('index', 'total', 'results').
   * @param bool $continue_on_error
   *   TRUE to catch a thrown error and record it; FALSE to let it propagate.
   * @param array $errors
   *   Accumulator receiving a record for each caught failure (by reference).
   *
   * @return bool
   *   FALSE when the callback returned self::BATCH_ITEM_SKIPPED, otherwise
   *   TRUE, including for a recorded failure.
   */
  protected function batchInvoke(callable $callback, mixed $item, array $context, bool $continue_on_error, array &$errors): bool {
    if (!$continue_on_error) {
      return $callback($item, $context) !== self::BATCH_ITEM_SKIPPED;
    }

    try {
      return $callback($item, $context) !== self::BATCH_ITEM_SKIPPED;
    }
    catch (\Throwable $exception) {
      $errors[] = ['index' => $context['index'], 'item' => $item, 'message' => $exception->getMessage()];

      return TRUE;
    }
  }

  /**
   * Build the completion message, report it and record any failures.
   *
   * @param string $label
   *   Human-readable label for status messages.
   * @param int $total
   *   Total number of items, including skipped ones.
   * @param array $errors
   *   Records of caught per-item failures.
   * @param string|null $status
   *   Reporter status the successful items are counted under, or NULL to report
   *   the completion message without counting.
   * @param int $skipped
   *   Number of items the callback skipped.
   *
   * @return string
   *   The completion status message.
   */
  protected function batchFinish(string $label, int $total, array $errors, ?string $status, int $skipped = 0): string {
    $processed = $total - $skipped;
    $failed = count($errors);
    $success = $processed - $failed;
    // The label is a free-form plural noun, so it leads the message and the
    // counts follow it without agreeing in number.
    $args = ['@count' => $processed, '@label' => ucfirst($label), '@failed' => $failed, '@skipped' => $skipped];

    $message = match (TRUE) {
      $failed > 0 && $skipped > 0 => (string) $this->t('@label: processed @count, failed @failed, skipped @skipped.', $args),
      $failed > 0 => (string) $this->t('@label: processed @count, failed @failed.', $args),
      $skipped > 0 => (string) $this->t('@label: processed @count, skipped @skipped.', $args),
      default => (string) $this->t('@label: processed @count.', $args),
    };

    if ($status !== NULL && $success > 0) {
      $this->getReporter()->record($status, $message, $success);
    }
    else {
      $this->getReporter()->message($message);
    }

    if ($skipped > 0) {
      $this->getReporter()->skipped($this->t('@label: skipped @skipped.', $args), $skipped);
    }

    if ($failed > 0) {
      $this->getReporter()->failed($this->batchErrorSummary($errors), $failed);
    }

    return $message;
  }

  /**
   * Build a consolidated warning listing failed items.
   *
   * @param array $errors
   *   Records of caught per-item failures.
   *
   * @return string
   *   A warning listing the failures, truncated to the summary limit.
   */
  protected function batchErrorSummary(array $errors): string {
    $lines = [];
    foreach (array_slice($errors, 0, $this->errorSummaryLimit) as $error) {
      $lines[] = sprintf('%s: %s', $this->batchItemLabel($error['item']), $error['message']);
    }

    $suffix = count($errors) > $this->errorSummaryLimit ? sprintf(' (showing first %d of %d)', $this->errorSummaryLimit, count($errors)) : '';

    return (string) $this->t('@count failed - @items@suffix', [
      '@count' => count($errors),
      '@items' => implode('; ', $lines),
      '@suffix' => $suffix,
    ]);
  }

  /**
   * Render a batch item as a string for a failure message.
   *
   * @param mixed $item
   *   The item that failed.
   *
   * @return string
   *   A scalar item rendered as-is, otherwise its type name.
   */
  protected function batchItemLabel(mixed $item): string {
    return is_scalar($item) ? (string) $item : get_debug_type($item);
  }

}
