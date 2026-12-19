<?php

declare(strict_types=1);

namespace Drupal\drupal_helpers\Helpers;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\drupal_helpers\Traits\BatchTrait;

/**
 * Base class for helper services.
 */
abstract class HelperBase {

  use BatchTrait;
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
   * Get the list of required modules for this helper.
   *
   * Override in subclasses to declare module dependencies.
   *
   * @return string[]
   *   Array of module machine names.
   */
  public function requiredModules(): array {
    return [];
  }

  /**
   * Count the items an operation records as created.
   *
   * A skipped item returns its existing entity like a created one, so the
   * change in the reporter's created count is the reliable measure.
   *
   * @param callable $operation
   *   The operation to run.
   *
   * @return int
   *   Number of created operations the reporter recorded during the call.
   */
  protected function countCreated(callable $operation): int {
    $before = $this->reporter->count(Reporter::CREATED);
    $operation();

    return $this->reporter->count(Reporter::CREATED) - $before;
  }

  /**
   * Assert that an entity type is available.
   *
   * Declares a dependency of a single method, where requiredModules() declares
   * one for the whole service. An entity type is defined only while its
   * providing module is installed.
   *
   * @param string $entity_type_id
   *   Entity type ID to require (e.g., 'block_content').
   *
   * @throws \RuntimeException
   *   If the entity type is not defined.
   */
  protected function requireEntityType(string $entity_type_id): void {
    if ($this->entityTypeManager->getDefinition($entity_type_id, FALSE) === NULL) {
      throw new \RuntimeException(sprintf('The "%s" entity type is unavailable; install its providing module.', $entity_type_id));
    }
  }

}
