<?php

declare(strict_types=1);

namespace Drupal\drupal_helpers\Helpers;

use Drupal\drupal_helpers\Report\Reporter;
use Drupal\drupal_helpers\Traits\TreeExportTrait;
use Drupal\drupal_helpers\Traits\TreeSyncTrait;
use Drupal\taxonomy\TermInterface;

/**
 * Taxonomy term helpers for deploy hooks.
 *
 * Requires the core 'taxonomy' module.
 */
class Term extends HelperBase {

  use TreeExportTrait;
  use TreeSyncTrait;

  /**
   * {@inheritdoc}
   */
  public function requiredModules(): array {
    return ['taxonomy'];
  }

  /**
   * Create terms from a nested tree structure.
   *
   * @code
   * // Flat list:
   * Helper::term()->createTree('tags', ['News', 'Events', 'Blog']);
   *
   * // Nested hierarchy:
   * Helper::term()->createTree('topics', [
   *   'Finance' => [
   *     'Budgets',
   *     'Grants',
   *   ],
   *   'Governance' => [
   *     'Policy' => [
   *       'Internal',
   *       'External',
   *     ],
   *     'Compliance',
   *   ],
   *   'Operations',
   * ]);
   *
   * // Reconcile: re-apply the tree to existing terms and delete any not listed.
   * $tree = ['Finance' => ['Budgets', 'Grants'], 'Operations'];
   * Helper::term()->createTree('topics', $tree, mode: Term::MODE_SYNC);
   * @endcode
   *
   * @param string $vocabulary
   *   Vocabulary machine name.
   * @param array $tree
   *   Nested array where keys with array values are parent terms and scalar
   *   values are leaf terms.
   * @param string $mode
   *   Reconciliation mode, matching terms by name within their parent:
   *   self::MODE_SAFE (default) creates missing terms and leaves existing ones
   *   untouched; self::MODE_UPDATE also re-applies the tree order to existing
   *   terms; self::MODE_SYNC additionally deletes terms absent from the tree. A
   *   term has 1 weight for all of its parents, so its last position in the
   *   tree sets the order.
   *
   * @return \Drupal\taxonomy\TermInterface[]
   *   Array of created, updated or preserved terms keyed by term ID.
   *
   * @throws \InvalidArgumentException
   *   When the mode is not supported.
   */
  public function createTree(string $vocabulary, array $tree, string $mode = self::MODE_SAFE): array {
    $this->assertMode($mode);

    $existing = $this->indexTermsByParent($vocabulary);
    $kept = [];
    $terms = $this->reconcileTermTree($vocabulary, $tree, 0, $mode, $existing, $kept);

    if ($mode === self::MODE_SYNC) {
      $this->syncDeleteTerms($vocabulary, $tree, $kept);
    }

    return $terms;
  }

  /**
   * Reconcile 1 level of a term tree, recursing into children.
   *
   * @param string $vocabulary
   *   Vocabulary machine name.
   * @param array $tree
   *   The nested tree level to reconcile.
   * @param int $parent_tid
   *   Parent term ID for this level (0 for the root level).
   * @param string $mode
   *   Reconciliation mode.
   * @param array $existing
   *   Existing terms indexed as [parent term ID][name] => term. Collects each
   *   created term by reference.
   * @param array<int|string, bool> $kept
   *   Accumulates the IDs of reconciled terms by reference, as a set of
   *   [term ID => TRUE].
   *
   * @return \Drupal\taxonomy\TermInterface[]
   *   Reconciled terms for this level and its descendants, keyed by term ID.
   */
  protected function reconcileTermTree(string $vocabulary, array $tree, int $parent_tid, string $mode, array &$existing, array &$kept): array {
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $terms = [];
    $weight = 0;

    foreach ($tree as $key => $subtree) {
      $name = is_array($subtree) ? $key : $subtree;
      $children = is_array($subtree) ? $subtree : [];

      $term = $existing[$parent_tid][$name] ?? NULL;

      if ($term instanceof TermInterface) {
        $this->reconcileTerm($term, $weight, $mode, $vocabulary);
      }
      else {
        /** @var \Drupal\taxonomy\TermInterface $term */
        $term = $storage->create([
          'vid' => $vocabulary,
          'name' => $name,
          'weight' => $weight,
          'parent' => $parent_tid,
        ]);
        $term->save();

        $this->reporter->created($this->t('Created term "@name" (tid: @tid) in "@vocabulary".', [
          '@name' => $name,
          '@tid' => $term->id(),
          '@vocabulary' => $vocabulary,
        ]));

        // Index the new term, so a name repeated under the same parent in the
        // input matches it instead of creating a duplicate.
        $existing[$parent_tid][$name] = $term;
      }

      $terms[$term->id()] = $term;
      $kept[$term->id()] = TRUE;

      if ($children !== []) {
        $terms += $this->reconcileTermTree($vocabulary, $children, (int) $term->id(), $mode, $existing, $kept);
      }

      $weight++;
    }

    return $terms;
  }

  /**
   * Apply the reconciliation mode to an existing term.
   *
   * @param \Drupal\taxonomy\TermInterface $term
   *   The existing term matched in the tree.
   * @param int $weight
   *   The term's position within its parent.
   * @param string $mode
   *   Reconciliation mode.
   * @param string $vocabulary
   *   Vocabulary machine name, for reporting.
   */
  protected function reconcileTerm(TermInterface $term, int $weight, string $mode, string $vocabulary): void {
    if ($mode === self::MODE_SAFE) {
      $this->reporter->skipped($this->t('Term "@name" already exists in "@vocabulary" - skipped.', [
        '@name' => $term->getName(),
        '@vocabulary' => $vocabulary,
      ]));

      return;
    }

    $term->set('weight', $weight);
    $term->save();

    $this->reporter->updated($this->t('Updated term "@name" (tid: @tid) in "@vocabulary".', [
      '@name' => $term->getName(),
      '@tid' => $term->id(),
      '@vocabulary' => $vocabulary,
    ]));
  }

  /**
   * Index all terms in a vocabulary by parent term ID and name.
   *
   * @param string $vocabulary
   *   Vocabulary machine name.
   *
   * @return array<int, array<string, \Drupal\taxonomy\TermInterface>>
   *   Terms indexed as [parent term ID][name] => term. A term with several
   *   parents is indexed under each of them. When several terms share a name
   *   under the same parent, the index holds the first loaded.
   */
  protected function indexTermsByParent(string $vocabulary): array {
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $index = [];

    foreach ($storage->loadByProperties(['vid' => $vocabulary]) as $term) {
      foreach ($this->termParentIds($term) as $parent_tid) {
        $index[$parent_tid][$term->getName()] ??= $term;
      }
    }

    return $index;
  }

  /**
   * Delete terms absent from the supplied tree during a sync.
   *
   * @param string $vocabulary
   *   Vocabulary machine name.
   * @param array $tree
   *   The tree that was reconciled.
   * @param array<int|string, bool> $kept
   *   Set of kept term IDs.
   */
  protected function syncDeleteTerms(string $vocabulary, array $tree, array $kept): void {
    if ($tree === []) {
      $this->reporter->skipped($this->t('Refused to delete every term in "@vocabulary" from an empty sync tree; use deleteAll() to clear it intentionally.', [
        '@vocabulary' => $vocabulary,
      ]), severity: Reporter::SEVERITY_WARNING);

      return;
    }

    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    /** @var \Drupal\taxonomy\TermInterface[] $terms */
    $terms = $storage->loadByProperties(['vid' => $vocabulary]);

    $parents = [];
    foreach ($terms as $tid => $term) {
      $parents[$tid] = $this->termParentId($term);
    }

    // Deleting a term also deletes its orphaned children, so children are
    // deleted before their parents to delete and report each term once.
    $depths = [];
    foreach (array_keys($terms) as $tid) {
      $depths[$tid] = $this->termDepth($tid, $parents);
    }
    arsort($depths);

    foreach (array_keys($depths) as $tid) {
      if (isset($kept[$tid])) {
        continue;
      }

      $term = $terms[$tid];

      $this->reporter->deleted($this->t('Deleted term "@name" (tid: @tid) from "@vocabulary".', [
        '@name' => $term->getName(),
        '@tid' => $term->id(),
        '@vocabulary' => $vocabulary,
      ]));
      $term->delete();
    }
  }

  /**
   * Count the ancestors of a term.
   *
   * @param int|string $tid
   *   The term ID.
   * @param array<int|string, int> $parents
   *   Parent term ID of every term in the vocabulary, keyed by term ID.
   *
   * @return int
   *   Number of ancestors; 0 for a root term.
   */
  protected function termDepth(int|string $tid, array $parents): int {
    $depth = 0;
    $seen = [$tid => TRUE];

    while (($parent = $parents[$tid] ?? 0) !== 0 && !isset($seen[$parent])) {
      $seen[$parent] = TRUE;
      $tid = $parent;
      $depth++;
    }

    return $depth;
  }

  /**
   * Export a vocabulary to the nested tree accepted by createTree().
   *
   * Sibling parent terms that share a name cannot both be represented and are
   * reported with a warning during export. The tree holds no publishing status,
   * so each unpublished term is reported with a warning too.
   *
   * @code
   * // Snapshot structure as data:
   * $tree = Helper::term()->exportTree('topics');
   *
   * // Render as ready-to-paste PHP or YAML:
   * $php = Helper::term()->exportTree('topics', Term::FORMAT_PHP);
   * $yaml = Helper::term()->exportTree('topics', Term::FORMAT_YAML);
   * @endcode
   *
   * @param string $vocabulary
   *   Vocabulary machine name.
   * @param string $format
   *   Output format: self::FORMAT_ARRAY (default), self::FORMAT_PHP or
   *   self::FORMAT_YAML.
   *
   * @return array|string
   *   The nested tree array, or a rendered PHP/YAML string.
   *
   * @throws \InvalidArgumentException
   *   When the format is not supported.
   */
  public function exportTree(string $vocabulary, string $format = self::FORMAT_ARRAY): array|string {
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');

    $children_by_parent = [];
    foreach ($storage->loadByProperties(['vid' => $vocabulary]) as $term) {
      $children_by_parent[$this->termParentId($term)][] = $term;

      if (!$term->isPublished()) {
        $this->reporter->skipped($this->t('Term "@name" (tid: @tid) is unpublished; the exported tree does not keep this status.', [
          '@name' => $term->getName(),
          '@tid' => $term->id(),
        ]), severity: Reporter::SEVERITY_WARNING);
      }
    }

    foreach ($children_by_parent as &$terms) {
      usort($terms, $this->compareTerms(...));
    }
    unset($terms);

    $tree = $this->buildTermTree($children_by_parent, 0);

    return $this->formatTree($tree, $format);
  }

  /**
   * Build a nested term tree from terms grouped by parent.
   *
   * @param array $children_by_parent
   *   Term entities keyed by parent term ID, each level ordered by weight then
   *   name.
   * @param int $parent_tid
   *   Parent term ID whose level is being built (0 for the root level).
   *
   * @return array
   *   Nested tree where parent terms are string keys and leaf terms are scalar
   *   values, matching the structure accepted by createTree().
   */
  protected function buildTermTree(array $children_by_parent, int $parent_tid): array {
    $entries = [];
    $parent_names = [];

    foreach ($children_by_parent[$parent_tid] ?? [] as $term) {
      $name = $term->getName();
      $children = $this->buildTermTree($children_by_parent, (int) $term->id());
      $entries[] = [$name, $children];

      if ($children !== []) {
        $parent_names[$name] = TRUE;
      }
    }

    $tree = [];
    $seen_parents = [];
    $next_index = 0;

    foreach ($entries as [$name, $children]) {
      if ($children !== []) {
        if (isset($seen_parents[$name])) {
          $this->reporter->skipped($this->t('Parent terms share the name "@name" at the same level; the exported tree can only keep one.', [
            '@name' => $name,
          ]), severity: Reporter::SEVERITY_WARNING);
        }

        $seen_parents[$name] = TRUE;
        $tree[$name] = $children;

        continue;
      }

      // PHP stores a numeric parent name such as "2020" as an integer key, so
      // leaf keys skip the parent names to avoid overwriting them.
      while (isset($parent_names[$next_index])) {
        $next_index++;
      }

      $tree[$next_index++] = $name;
    }

    return $tree;
  }

  /**
   * Get the first parent term ID of a term (0 when it is a root term).
   *
   * @param \Drupal\taxonomy\TermInterface $term
   *   The term.
   *
   * @return int
   *   Parent term ID, or 0 when the term has no parent.
   */
  protected function termParentId(TermInterface $term): int {
    return $this->termParentIds($term)[0];
  }

  /**
   * Get every parent term ID of a term.
   *
   * @param \Drupal\taxonomy\TermInterface $term
   *   The term.
   *
   * @return non-empty-list<int>
   *   Parent term IDs, where 0 is the root level.
   */
  protected function termParentIds(TermInterface $term): array {
    $parents = array_map(static fn(array $item): int => (int) ($item['target_id'] ?? 0), array_values($term->get('parent')->getValue()));

    return $parents === [] ? [0] : $parents;
  }

  /**
   * Compare 2 terms by weight, then by name.
   *
   * @param \Drupal\taxonomy\TermInterface $a
   *   First term.
   * @param \Drupal\taxonomy\TermInterface $b
   *   Second term.
   *
   * @return int
   *   Negative, zero or positive per the usort() contract.
   */
  protected function compareTerms(TermInterface $a, TermInterface $b): int {
    return $this->compareByWeight($a->getWeight(), $a->getName(), $b->getWeight(), $b->getName());
  }

  /**
   * Delete all terms from a vocabulary.
   *
   * @code
   * Helper::term()->deleteAll('tags');
   * @endcode
   *
   * @param string $vocabulary
   *   Vocabulary machine name.
   *
   * @return string|null
   *   Status message when finished, or NULL while in progress.
   */
  public function deleteAll(string $vocabulary): ?string {
    return $this->batchEntity('taxonomy_term', NULL, function ($term): void {
      $term->delete();
    }, ['vid' => $vocabulary], status: Reporter::DELETED);
  }

  /**
   * Find a term by name in a vocabulary.
   *
   * Returns the first matching term.
   *
   * @code
   * $term = Helper::term()->find('News', 'tags');
   * @endcode
   *
   * @param string $name
   *   Term name.
   * @param string|null $vocabulary
   *   Vocabulary machine name. If NULL, searches all vocabularies.
   *
   * @return \Drupal\taxonomy\TermInterface|null
   *   Term entity or NULL if not found.
   */
  public function find(string $name, ?string $vocabulary = NULL): ?TermInterface {
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $properties = ['name' => $name];

    if ($vocabulary !== NULL) {
      $properties['vid'] = $vocabulary;
    }

    $terms = $storage->loadByProperties($properties);

    return $terms ? reset($terms) : NULL;
  }

  /**
   * Find a term by properties.
   *
   * @code
   * $term = Helper::term()->findItem('tags', ['name' => 'News']);
   * @endcode
   *
   * @param string $vocabulary
   *   Vocabulary machine name.
   * @param array $properties
   *   Properties to match (e.g., ['name' => 'News']).
   *
   * @return \Drupal\taxonomy\TermInterface|null
   *   First matching term or NULL.
   */
  public function findItem(string $vocabulary, array $properties): ?TermInterface {
    $properties['vid'] = $vocabulary;
    $terms = $this->entityTypeManager->getStorage('taxonomy_term')->loadByProperties($properties);

    return $terms ? reset($terms) : NULL;
  }

  /**
   * Update properties on an existing term found by properties.
   *
   * A missing term is skipped with a warning.
   *
   * @code
   * Helper::term()->updateItem('tags', ['name' => 'News'], [
   *   'name' => 'Latest news',
   *   'weight' => 5,
   * ]);
   * @endcode
   *
   * @param string $vocabulary
   *   Vocabulary machine name.
   * @param array $properties
   *   Properties to find the existing term (e.g., ['name' => 'News']).
   * @param array $updates
   *   Field values to update on the found term.
   *
   * @return \Drupal\taxonomy\TermInterface|null
   *   Updated term or NULL if not found.
   */
  public function updateItem(string $vocabulary, array $properties, array $updates): ?TermInterface {
    $term = $this->findItem($vocabulary, $properties);

    if (!$term instanceof TermInterface) {
      $this->reporter->skipped($this->t('Term not found in "@vocabulary" - skipped.', [
        '@vocabulary' => $vocabulary,
      ]), severity: Reporter::SEVERITY_WARNING);

      return NULL;
    }

    foreach ($updates as $field => $value) {
      $term->set($field, $value);
    }

    $term->save();

    $this->reporter->updated($this->t('Updated term "@name" (tid: @tid) in "@vocabulary".', [
      '@name' => $term->getName(),
      '@tid' => $term->id(),
      '@vocabulary' => $vocabulary,
    ]));

    return $term;
  }

}
