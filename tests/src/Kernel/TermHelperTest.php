<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\drupal_helpers\Helper;
use Drupal\drupal_helpers\Helpers\Term;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\KernelTests\KernelTestBase;
use Drupal\taxonomy\TermInterface;
use Drupal\Tests\drupal_helpers\Traits\HelperKernelTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the Term helper service.
 */
#[CoversClass(Term::class)]
#[RunTestsInSeparateProcesses]
class TermHelperTest extends KernelTestBase {

  use HelperKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['drupal_helpers', 'system', 'taxonomy', 'user', 'text', 'filter'];

  /**
   * The term helper service.
   */
  protected Term $termHelper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('user');

    $this->createVocabularyFixture();

    $this->termHelper = $this->container->get('drupal_helpers.term');
  }

  /**
   * Tests that requiredModules returns the taxonomy module.
   */
  public function testRequiredModules(): void {
    $this->assertEquals(['taxonomy'], $this->termHelper->requiredModules());
  }

  /**
   * Tests creating a flat list of terms.
   */
  public function testCreateTreeFlat(): void {
    $terms = $this->termHelper->createTree('tags', ['News', 'Events', 'Blog']);

    $this->assertCount(3, $terms);

    $names = array_map(fn(TermInterface $term) => $term->getName(), $terms);
    $this->assertContains('News', $names);
    $this->assertContains('Events', $names);
    $this->assertContains('Blog', $names);
  }

  /**
   * Tests creating a nested tree with parent-child relationships.
   */
  public function testCreateTreeNested(): void {
    $tree = [
      'Finance' => [
        'Budgets',
        'Grants',
      ],
      // phpcs:ignore Squiz.Arrays.ArrayDeclaration.NoKeySpecified
      'Operations',
    ];

    $terms = $this->termHelper->createTree('tags', $tree);

    $this->assertCount(4, $terms);

    $terms_array = array_values($terms);
    $finance = $terms_array[0];
    $budgets = $terms_array[1];
    $grants = $terms_array[2];

    $this->assertEquals('Finance', $finance->getName());
    $this->assertEquals('Budgets', $budgets->getName());
    $this->assertEquals('Grants', $grants->getName());

    $parent_field = $budgets->get('parent')->first();
    $this->assertEquals((int) $finance->id(), (int) $parent_field->get('target_id')->getValue());
  }

  /**
   * Tests that existing terms are preserved by default.
   */
  public function testCreateTreePreserveExisting(): void {
    $first_result = $this->termHelper->createTree('tags', ['News']);
    $first_terms = array_values($first_result);
    $original_tid = $first_terms[0]->id();

    $second_result = $this->termHelper->createTree('tags', ['News', 'Events']);

    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $all_news = $storage->loadByProperties(['vid' => 'tags', 'name' => 'News']);
    $this->assertCount(1, $all_news);

    $second_terms = array_values($second_result);
    $this->assertEquals($original_tid, $second_terms[0]->id());
  }

  /**
   * Tests that safe mode leaves the order of existing terms untouched.
   */
  public function testCreateTreeSafeDoesNotReorder(): void {
    $this->termHelper->createTree('tags', ['News', 'Events', 'Blog']);

    $this->termHelper->createTree('tags', ['Blog', 'News', 'Events']);

    $this->assertSame(['News', 'Events', 'Blog'], $this->termHelper->exportTree('tags'));
  }

  /**
   * Tests that a repeated name under the same parent reuses 1 term.
   */
  public function testCreateTreeReusesRepeatedName(): void {
    $this->termHelper->createTree('tags', ['News', 'News']);

    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $this->assertCount(1, $storage->loadByProperties(['vid' => 'tags', 'name' => 'News']));
  }

  /**
   * Tests that the same name under different parents yields distinct terms.
   */
  public function testCreateTreeSameNameUnderDifferentParents(): void {
    $tree = [
      'Finance' => ['General'],
      'Operations' => ['General'],
    ];
    $this->termHelper->createTree('tags', $tree);

    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $generals = $storage->loadByProperties(['vid' => 'tags', 'name' => 'General']);

    $this->assertCount(2, $generals);

    $finance = $this->termHelper->find('Finance', 'tags');
    $operations = $this->termHelper->find('Operations', 'tags');
    $parent_ids = [];
    foreach ($generals as $general) {
      $parent_ids[] = (int) $general->get('parent')->first()->get('target_id')->getValue();
    }
    sort($parent_ids);
    $expected = [(int) $finance->id(), (int) $operations->id()];
    sort($expected);
    $this->assertSame($expected, $parent_ids);

    // Re-running in safe mode keeps both terms distinct.
    $this->termHelper->createTree('tags', $tree);
    $storage->resetCache();
    $this->assertCount(2, $storage->loadByProperties(['vid' => 'tags', 'name' => 'General']));
  }

  /**
   * Tests that update mode reorders existing terms without duplicating them.
   */
  public function testCreateTreeUpdateReorders(): void {
    $this->termHelper->createTree('tags', ['News', 'Events', 'Blog']);
    $this->assertSame(['News', 'Events', 'Blog'], $this->termHelper->exportTree('tags'));

    $ids_before = $this->termIdsByName('tags');

    $this->termHelper->createTree('tags', ['Blog', 'News', 'Events'], Term::MODE_UPDATE);

    $this->assertSame(['Blog', 'News', 'Events'], $this->termHelper->exportTree('tags'));

    // The same terms are reused in place, not deleted and recreated.
    $this->assertSame($ids_before, $this->termIdsByName('tags'));
  }

  /**
   * Tests that update mode also creates terms missing from the vocabulary.
   */
  public function testCreateTreeUpdateCreatesMissing(): void {
    $first = $this->termHelper->createTree('tags', ['News']);
    $original_tid = array_key_first($first);

    $this->termHelper->createTree('tags', ['News', 'Events'], Term::MODE_UPDATE);

    $this->assertSame(['News', 'Events'], $this->termHelper->exportTree('tags'));

    // The existing 'News' term is reused, not recreated.
    $news = $this->termHelper->find('News', 'tags');
    $this->assertEquals($original_tid, $news->id());
  }

  /**
   * Tests that update mode on a nested tree updates children in place.
   */
  public function testCreateTreeUpdateNested(): void {
    $this->termHelper->createTree('tags', ['Finance' => ['Budgets', 'Grants']]);
    $ids_before = $this->termIdsByName('tags');

    $this->termHelper->createTree('tags', ['Finance' => ['Grants', 'Budgets']], Term::MODE_UPDATE);

    $this->assertSame(['Finance' => ['Grants', 'Budgets']], $this->termHelper->exportTree('tags'));

    // The parent and its children are reused in place, not recreated.
    $this->assertSame($ids_before, $this->termIdsByName('tags'));
  }

  /**
   * Tests that sync mode deletes terms absent from the supplied tree.
   */
  public function testCreateTreeSyncDeletesAbsent(): void {
    $this->termHelper->createTree('tags', ['News', 'Events', 'Blog']);

    $this->termHelper->createTree('tags', ['News', 'Blog'], Term::MODE_SYNC);

    $this->assertSame(['News', 'Blog'], $this->termHelper->exportTree('tags'));
    $this->assertNull($this->termHelper->find('Events', 'tags'));
  }

  /**
   * Tests that sync mode reconciles a nested tree, deleting whole subtrees.
   */
  public function testCreateTreeSyncNested(): void {
    $this->termHelper->createTree('tags', [
      'Finance' => ['Budgets', 'Grants'],
      'Operations' => ['Logistics'],
    ]);

    $this->termHelper->createTree('tags', [
      'Finance' => ['Budgets', 'Payroll'],
    ], Term::MODE_SYNC);

    $this->assertSame(['Finance' => ['Budgets', 'Payroll']], $this->termHelper->exportTree('tags'));
    $this->assertNull($this->termHelper->find('Grants', 'tags'));
    $this->assertNull($this->termHelper->find('Operations', 'tags'));
    $this->assertNull($this->termHelper->find('Logistics', 'tags'));
  }

  /**
   * Tests that a term with several parents matches under each of them.
   */
  public function testCreateTreeSyncMultipleParents(): void {
    $this->termHelper->createTree('tags', ['Finance', 'Operations']);
    $ids = $this->termIdsByName('tags');
    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $shared = $storage->create(['vid' => 'tags', 'name' => 'Shared', 'parent' => [$ids['Finance'], $ids['Operations']]]);
    $shared->save();
    $storage->create(['vid' => 'tags', 'name' => 'Child', 'parent' => $shared->id()])->save();
    $ids = $this->termIdsByName('tags');

    // phpcs:ignore Squiz.Arrays.ArrayDeclaration.NoKeySpecified
    $this->termHelper->createTree('tags', ['Finance', 'Operations' => ['Shared' => ['Child']]], Term::MODE_SYNC);

    $this->assertSame($ids, $this->termIdsByName('tags'));
    $this->assertSame(0, $this->reporter()->count(Reporter::DELETED));
  }

  /**
   * Tests that a child listed under each parent of a term is created once.
   */
  public function testCreateTreeSharedTermChildCreatedOnce(): void {
    $this->termHelper->createTree('tags', ['Finance', 'Operations']);
    $ids = $this->termIdsByName('tags');
    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $storage->create(['vid' => 'tags', 'name' => 'Shared', 'parent' => [$ids['Finance'], $ids['Operations']]])->save();

    $this->termHelper->createTree('tags', ['Finance' => ['Shared' => ['Child']], 'Operations' => ['Shared' => ['Child']]]);

    $this->assertCount(1, $storage->loadByProperties(['vid' => 'tags', 'name' => 'Child']));
  }

  /**
   * Tests that sync mode refuses to wipe a vocabulary from an empty tree.
   */
  public function testCreateTreeSyncEmptyTreeGuard(): void {
    $this->termHelper->createTree('tags', ['News', 'Events']);

    $result = $this->termHelper->createTree('tags', [], Term::MODE_SYNC);

    $this->assertSame([], $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $this->assertCount(2, $storage->loadByProperties(['vid' => 'tags']));

    $this->assertSame(['Refused to delete every term in "tags" from an empty sync tree; use deleteAll() to clear it intentionally.'], $this->messengerMessages('warning'));
  }

  /**
   * Tests that sync mode deletes nested terms deepest-first, each once.
   */
  public function testCreateTreeSyncDeletesDeepestFirst(): void {
    $this->termHelper->createTree('tags', [
      'Finance' => [
        'Budgets' => ['Quarterly'],
      ],
      // phpcs:ignore Squiz.Arrays.ArrayDeclaration.NoKeySpecified
      'News',
    ]);
    $ids = $this->termIdsByName('tags');
    $this->reporter()->reset();

    $this->termHelper->createTree('tags', ['News'], Term::MODE_SYNC);

    $this->assertSame([
      [Reporter::UPDATED, sprintf('Updated term "News" (tid: %s) in "tags".', $ids['News'])],
      [Reporter::DELETED, sprintf('Deleted term "Quarterly" (tid: %s) from "tags".', $ids['Quarterly'])],
      [Reporter::DELETED, sprintf('Deleted term "Budgets" (tid: %s) from "tags".', $ids['Budgets'])],
      [Reporter::DELETED, sprintf('Deleted term "Finance" (tid: %s) from "tags".', $ids['Finance'])],
    ], $this->reportedMessages());
    $this->assertSame(3, $this->reporter()->count(Reporter::DELETED));
    $this->assertSame(['News'], $this->termHelper->exportTree('tags'));
  }

  /**
   * Tests that an unsupported mode throws.
   */
  public function testCreateTreeInvalidModeThrows(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Unsupported tree sync mode "bogus"');

    $this->termHelper->createTree('tags', ['News'], 'bogus');
  }

  /**
   * Tests adding children beneath an already-existing parent term.
   */
  public function testCreateTreePreserveExistingWithChildren(): void {
    $this->termHelper->createTree('tags', ['Finance' => ['Budgets']]);

    $this->termHelper->createTree('tags', ['Finance' => ['Grants']]);

    $this->assertSame(['Finance' => ['Budgets', 'Grants']], $this->termHelper->exportTree('tags'));
  }

  /**
   * Tests exporting a flat vocabulary to a tree array.
   */
  public function testExportTreeFlat(): void {
    $this->termHelper->createTree('tags', ['News', 'Events', 'Blog']);

    $this->assertSame(['News', 'Events', 'Blog'], $this->termHelper->exportTree('tags'));
  }

  /**
   * Tests exporting a nested vocabulary preserves hierarchy and order.
   */
  public function testExportTreeNested(): void {
    $tree = [
      'Finance' => [
        'Budgets',
        'Grants',
      ],
      'Governance' => [
        'Policy' => [
          'Internal',
          'External',
        ],
        // phpcs:ignore Squiz.Arrays.ArrayDeclaration.NoKeySpecified
        'Compliance',
      ],
      // phpcs:ignore Squiz.Arrays.ArrayDeclaration.NoKeySpecified
      'Operations',
    ];

    $this->termHelper->createTree('tags', $tree);

    $this->assertSame($tree, $this->termHelper->exportTree('tags'));
  }

  /**
   * Tests exporting an empty vocabulary returns an empty array.
   */
  public function testExportTreeEmpty(): void {
    $this->assertSame([], $this->termHelper->exportTree('tags'));
  }

  /**
   * Tests that exporting then re-creating reproduces the structure.
   */
  public function testExportTreeRoundTrip(): void {
    $tree = [
      'Finance' => [
        'Budgets',
        'Grants',
      ],
      // phpcs:ignore Squiz.Arrays.ArrayDeclaration.NoKeySpecified
      'Operations',
    ];
    $this->termHelper->createTree('tags', $tree);
    $exported = $this->termHelper->exportTree('tags');
    $this->assertIsArray($exported);

    $this->termHelper->deleteAll('tags');
    $this->termHelper->createTree('tags', $exported);

    $this->assertSame($tree, $this->termHelper->exportTree('tags'));
  }

  /**
   * Tests exporting a vocabulary as a ready-to-paste PHP array literal.
   */
  public function testExportTreePhp(): void {
    $this->termHelper->createTree('tags', [
      'Finance' => [
        'Budgets',
        'Grants',
      ],
      // phpcs:ignore Squiz.Arrays.ArrayDeclaration.NoKeySpecified
      'Operations',
    ]);

    $expected = <<<'PHP'
    [
      'Finance' => [
        'Budgets',
        'Grants',
      ],
      'Operations',
    ]
    PHP;

    $this->assertSame($expected, $this->termHelper->exportTree('tags', Term::FORMAT_PHP));
  }

  /**
   * Tests exporting a vocabulary as YAML.
   */
  public function testExportTreeYaml(): void {
    $this->termHelper->createTree('tags', ['News', 'Events']);

    $yaml = $this->termHelper->exportTree('tags', Term::FORMAT_YAML);
    $this->assertIsString($yaml);

    $this->assertSame(['News', 'Events'], Yaml::decode($yaml));
  }

  /**
   * Tests exporting orders terms by weight, not by creation order.
   */
  public function testExportTreeOrdersByWeight(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $storage->create(['vid' => 'tags', 'name' => 'Third', 'weight' => 10])->save();
    $storage->create(['vid' => 'tags', 'name' => 'First', 'weight' => -5])->save();
    $storage->create(['vid' => 'tags', 'name' => 'Second', 'weight' => 0])->save();

    $this->assertSame(['First', 'Second', 'Third'], $this->termHelper->exportTree('tags'));
  }

  /**
   * Tests exporting warns when sibling parent terms share a name.
   */
  public function testExportTreeDuplicateNameWarns(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $first = $storage->create(['vid' => 'tags', 'name' => 'Dup', 'weight' => 0]);
    $first->save();
    $second = $storage->create(['vid' => 'tags', 'name' => 'Dup', 'weight' => 1]);
    $second->save();
    $storage->create(['vid' => 'tags', 'name' => 'ChildA', 'parent' => $first->id()])->save();
    $storage->create(['vid' => 'tags', 'name' => 'ChildB', 'parent' => $second->id()])->save();

    $this->assertSame(['Dup' => ['ChildB']], $this->termHelper->exportTree('tags'));
    $this->assertSame(['Parent terms share the name "Dup" at the same level; the exported tree can only keep one.'], $this->messengerMessages('warning'));
  }

  /**
   * Tests that exporting warns about each unpublished term.
   */
  public function testExportTreeUnpublishedWarns(): void {
    $this->termHelper->createTree('tags', ['News', 'Draft']);
    $draft = $this->termHelper->find('Draft', 'tags');
    $this->assertInstanceOf(TermInterface::class, $draft);
    $draft->setUnpublished()->save();

    $this->assertSame(['News', 'Draft'], $this->termHelper->exportTree('tags'));
    $this->assertSame([sprintf('Term "Draft" (tid: %s) is unpublished; the exported tree does not keep this status.', $draft->id())], $this->messengerMessages('warning'));
  }

  /**
   * Tests exporting and re-creating a tree with a numeric parent name.
   */
  public function testExportTreeNumericParentRoundTrip(): void {
    $tree = [0 => 'News', 2020 => ['January', 'February'], 1 => 'Events'];
    $this->termHelper->createTree('tags', $tree);

    $exported = $this->termHelper->exportTree('tags');
    $this->assertSame($tree, $exported);

    $php = $this->termHelper->exportTree('tags', Term::FORMAT_PHP);
    $expected = <<<'PHP'
    [
      'News',
      2020 => [
        'January',
        'February',
      ],
      1 => 'Events',
    ]
    PHP;
    $this->assertSame($expected, $php);

    $this->termHelper->deleteAll('tags');
    // phpcs:ignore Drupal.Functions.DiscouragedFunctions.Discouraged
    $this->termHelper->createTree('tags', eval('return ' . $php . ';'));

    $this->assertSame($tree, $this->termHelper->exportTree('tags'));
    $this->assertSame([], $this->messengerMessages('warning'));
  }

  /**
   * Tests that a numeric parent name matching a leaf position is kept.
   */
  public function testExportTreeNumericParentKeepsLeaves(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $storage->create(['vid' => 'tags', 'name' => 'Alpha', 'weight' => 0])->save();
    $storage->create(['vid' => 'tags', 'name' => 'Beta', 'weight' => 1])->save();
    $parent = $storage->create(['vid' => 'tags', 'name' => '1', 'weight' => 2]);
    $parent->save();
    $storage->create(['vid' => 'tags', 'name' => 'Child', 'parent' => $parent->id()])->save();

    $tree = $this->termHelper->exportTree('tags');

    $this->assertSame([0 => 'Alpha', 2 => 'Beta', 1 => ['Child']], $tree);
    $this->assertSame([], $this->messengerMessages('warning'));

    $this->termHelper->deleteAll('tags');
    $this->termHelper->createTree('tags', $tree);

    $this->assertSame($tree, $this->termHelper->exportTree('tags'));
  }

  /**
   * Tests deleting all terms from a vocabulary.
   */
  public function testDeleteAll(): void {
    $this->termHelper->createTree('tags', ['News', 'Events', 'Blog']);

    $result = $this->termHelper->deleteAll('tags');

    $this->assertSame('Taxonomy_term entities: processed 3.', $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $remaining = $storage->loadByProperties(['vid' => 'tags']);
    $this->assertEmpty($remaining);
  }

  /**
   * Tests that children removed with their parent are counted as skipped.
   */
  public function testBatchQueryCountsCascadedChildrenAsSkipped(): void {
    $this->termHelper->createTree('tags', [
      'Finance' => ['Budgets', 'Grants'],
      // phpcs:ignore Squiz.Arrays.ArrayDeclaration.NoKeySpecified
      'Operations',
    ]);
    $this->reporter()->reset();

    $query = $this->container->get('entity_type.manager')->getStorage('taxonomy_term')->getQuery()->accessCheck(FALSE)->sort('tid');
    $deleted = [];
    $result = Helper::entity()->batchQuery($query, function (TermInterface $term) use (&$deleted): void {
      $deleted[] = $term->getName();
      $term->delete();
    }, status: Reporter::DELETED);

    $this->assertSame(['Finance', 'Operations'], $deleted);
    $this->assertSame('Taxonomy_term entities: processed 2, skipped 2.', $result);
    $this->assertSame(2, $this->reporter()->count(Reporter::DELETED));
    $this->assertSame(2, $this->reporter()->count(Reporter::SKIPPED));
    $this->assertSame([], $this->termHelper->exportTree('tags'));
  }

  /**
   * Tests deleting terms in sandbox batch mode.
   */
  public function testDeleteAllSandbox(): void {
    $names = [];
    for ($i = 0; $i < 125; $i++) {
      $names[] = 'Term ' . $i;
    }
    $this->termHelper->createTree('tags', $names);

    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $this->assertCount(125, $storage->loadByProperties(['vid' => 'tags']));

    $result = $this->runBatch(fn(array &$sandbox): ?string => Helper::term($sandbox)->deleteAll('tags'));

    $this->assertSame('Taxonomy_term entities: processed 125.', $result);
    $this->assertSame(3, $this->batchInvocations);

    $storage->resetCache();
    $this->assertEmpty($storage->loadByProperties(['vid' => 'tags']));
  }

  /**
   * Tests finding a term by name and vocabulary.
   */
  public function testFind(): void {
    $this->termHelper->createTree('tags', ['News', 'Events']);

    $term = $this->termHelper->find('News', 'tags');

    $this->assertNotNull($term);
    $this->assertEquals('News', $term->getName());
  }

  /**
   * Tests finding a term without specifying a vocabulary.
   */
  public function testFindAcrossVocabularies(): void {
    $this->termHelper->createTree('tags', ['Shared']);

    $term = $this->termHelper->find('Shared');

    $this->assertNotNull($term);
    $this->assertEquals('Shared', $term->getName());
  }

  /**
   * Tests that finding a non-existent term returns NULL.
   */
  public function testFindNotFound(): void {
    $term = $this->termHelper->find('Ghost', 'tags');

    $this->assertNull($term);
  }

  /**
   * Tests finding a term by properties within a vocabulary.
   */
  public function testFindItem(): void {
    $this->container->get('entity_type.manager')->getStorage('taxonomy_vocabulary')->create(['vid' => 'topics', 'name' => 'Topics'])->save();
    $this->termHelper->createTree('tags', ['News', 'Events']);
    $this->termHelper->createTree('topics', ['News']);

    $term = $this->termHelper->findItem('tags', ['name' => 'News']);

    $this->assertInstanceOf(TermInterface::class, $term);
    $this->assertEquals('News', $term->getName());
    $this->assertEquals('tags', $term->bundle());
    $this->assertNull($this->termHelper->findItem('topics', ['name' => 'Events']));
  }

  /**
   * Tests that the vocabulary argument overrides a 'vid' property.
   */
  public function testFindItemVocabularyWins(): void {
    $this->termHelper->createTree('tags', ['News']);

    $this->assertNull($this->termHelper->findItem('missing', ['name' => 'News', 'vid' => 'tags']));
  }

  /**
   * Tests updating properties on an existing term.
   */
  public function testUpdateItem(): void {
    $this->termHelper->createTree('tags', ['News', 'Events']);

    $updated = $this->termHelper->updateItem('tags', ['name' => 'News'], [
      'name' => 'Latest news',
      'weight' => 10,
    ]);

    $this->assertInstanceOf(TermInterface::class, $updated);
    $this->assertEquals('Latest news', $updated->getName());
    $this->assertEquals(10, $updated->getWeight());

    $reloaded = $this->termHelper->find('Latest news', 'tags');
    $this->assertInstanceOf(TermInterface::class, $reloaded);
    $this->assertEquals($updated->id(), $reloaded->id());
    $this->assertNull($this->termHelper->find('News', 'tags'));

    $messages = implode("\n", $this->messengerMessages('status'));
    $this->assertStringContainsString(sprintf('Updated term "Latest news" (tid: %s) in "tags".', $updated->id()), $messages);
  }

  /**
   * Tests updating a non-existent term returns NULL and warns.
   */
  public function testUpdateItemNotFound(): void {
    $result = $this->termHelper->updateItem('tags', ['name' => 'Ghost'], ['weight' => 5]);

    $this->assertNull($result);

    $messages = implode("\n", $this->messengerMessages('warning'));
    $this->assertStringContainsString('Term not found in "tags" - skipped.', $messages);
  }

  /**
   * Map term names in a vocabulary to their IDs, ordered by name.
   *
   * @param string $vocabulary
   *   Vocabulary machine name.
   *
   * @return array<string, int|string|null>
   *   Term IDs keyed by term name.
   */
  protected function termIdsByName(string $vocabulary): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $ids = [];

    foreach ($storage->loadByProperties(['vid' => $vocabulary]) as $term) {
      $ids[$term->getName()] = $term->id();
    }

    ksort($ids);

    return $ids;
  }

}
