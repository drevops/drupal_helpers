<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Kernel;

use Drupal\drupal_helpers\Helper;
use Drupal\drupal_helpers\Helpers\Entity;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\drupal_helpers\Traits\HelperKernelTestTrait;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the Entity helper service.
 */
#[CoversClass(Entity::class)]
#[RunTestsInSeparateProcesses]
class EntityHelperTest extends KernelTestBase {

  use HelperKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['drupal_helpers', 'system', 'node', 'user', 'field'];

  /**
   * The entity helper service.
   */
  protected Entity $entityHelper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('node');
    $this->installEntitySchema('user');
    $this->installSchema('node', ['node_access']);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    $this->entityHelper = $this->container->get('drupal_helpers.entity');
  }

  /**
   * Tests that requiredModules returns an empty array.
   */
  public function testRequiredModules(): void {
    $this->assertEquals([], $this->entityHelper->requiredModules());
  }

  /**
   * Tests creating a single entity.
   */
  public function testCreate(): void {
    $entity = $this->entityHelper->create('node', 'article', ['title' => 'Welcome']);

    $this->assertInstanceOf(NodeInterface::class, $entity);
    $this->assertEquals('article', $entity->bundle());
    $this->assertEquals('Welcome', $entity->label());
    $this->assertNotNull($entity->id());
  }

  /**
   * Tests that an identity key skips creating a duplicate.
   */
  public function testCreateSkipsDuplicateByIdentity(): void {
    $first = $this->entityHelper->create('node', 'article', ['title' => 'Welcome'], 'title');
    $second = $this->entityHelper->create('node', 'article', ['title' => 'Welcome'], 'title');

    $this->assertEquals($first->id(), $second->id());

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertCount(1, $storage->loadByProperties(['type' => 'article', 'title' => 'Welcome']));
  }

  /**
   * Tests that without an identity key duplicates are created.
   */
  public function testCreateWithoutIdentityAllowsDuplicate(): void {
    $this->entityHelper->create('node', 'article', ['title' => 'Welcome']);
    $this->entityHelper->create('node', 'article', ['title' => 'Welcome']);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertCount(2, $storage->loadByProperties(['type' => 'article', 'title' => 'Welcome']));
  }

  /**
   * Tests that identity duplicate detection is scoped to the bundle.
   */
  public function testCreateIdentityScopedToBundle(): void {
    $article = $this->entityHelper->create('node', 'article', ['title' => 'Shared'], 'title');
    $page = $this->entityHelper->create('node', 'page', ['title' => 'Shared'], 'title');

    $this->assertNotEquals($article->id(), $page->id());
    $this->assertEquals('article', $article->bundle());
    $this->assertEquals('page', $page->bundle());

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertCount(2, $storage->loadByProperties(['title' => 'Shared']));
  }

  /**
   * Tests creating multiple entities without sandbox.
   */
  public function testCreateMultiple(): void {
    $result = $this->entityHelper->createMultiple('node', 'article', [
      ['title' => 'One'],
      ['title' => 'Two'],
      ['title' => 'Three'],
    ]);

    $this->assertSame('Node entities: processed 3.', $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertCount(3, $storage->loadByProperties(['type' => 'article']));
  }

  /**
   * Tests that bulk creation skips duplicates by identity.
   */
  public function testCreateMultipleSkipsDuplicates(): void {
    $this->entityHelper->createMultiple('node', 'article', [
      ['title' => 'Dup'],
      ['title' => 'Dup'],
      ['title' => 'Unique'],
    ], 'title');

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertCount(1, $storage->loadByProperties(['type' => 'article', 'title' => 'Dup']));
    $this->assertCount(2, $storage->loadByProperties(['type' => 'article']));
  }

  /**
   * Tests creating multiple entities with sandbox batching.
   */
  public function testCreateMultipleSandbox(): void {
    $rows = [];
    for ($i = 0; $i < 125; $i++) {
      $rows[] = ['title' => 'Node ' . $i];
    }

    $result = $this->runBatch(fn(array &$sandbox): ?string => Helper::entity($sandbox, 50)->createMultiple('node', 'article', $rows));

    $this->assertSame('Node entities: processed 125.', $result);
    $this->assertSame(3, $this->batchInvocations);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertCount(125, $storage->loadByProperties(['type' => 'article']));
  }

  /**
   * Tests updating entities matched by properties.
   */
  public function testUpdate(): void {
    for ($i = 0; $i < 3; $i++) {
      Node::create(['type' => 'article', 'title' => 'A' . $i, 'status' => 1])->save();
    }
    Node::create(['type' => 'page', 'title' => 'P', 'status' => 1])->save();

    $result = $this->entityHelper->update('node', ['type' => 'article'], ['status' => 0]);
    $this->assertSame('Node entities: processed 3.', $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();

    foreach ($storage->loadByProperties(['type' => 'article']) as $node) {
      $this->assertFalse($node->isPublished());
    }

    // Entities of another bundle are left untouched.
    $page = $storage->loadByProperties(['type' => 'page']);
    $page = reset($page);
    $this->assertInstanceOf(NodeInterface::class, $page);
    $this->assertTrue($page->isPublished());
  }

  /**
   * Tests that updating with no match returns a status message.
   */
  public function testUpdateNoMatch(): void {
    Node::create(['type' => 'article', 'title' => 'A'])->save();

    $result = $this->entityHelper->update('node', ['title' => 'Nonexistent'], ['status' => 0]);

    $this->assertSame('No node entities to process.', $result);
  }

  /**
   * Tests updating entities with sandbox batching.
   */
  public function testUpdateSandbox(): void {
    for ($i = 0; $i < 125; $i++) {
      Node::create(['type' => 'article', 'title' => 'A' . $i, 'status' => 1])->save();
    }

    $result = $this->runBatch(fn(array &$sandbox): ?string => Helper::entity($sandbox, 50)->update('node', ['type' => 'article'], ['status' => 0]));

    $this->assertSame('Node entities: processed 125.', $result);
    $this->assertSame(3, $this->batchInvocations);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();

    $nodes = $storage->loadByProperties(['type' => 'article']);
    $this->assertCount(125, $nodes);

    foreach ($nodes as $node) {
      $this->assertFalse($node->isPublished());
    }
  }

  /**
   * Tests deleting all nodes of a given type without sandbox.
   */
  public function testDeleteAllNonSandbox(): void {
    for ($i = 0; $i < 5; $i++) {
      Node::create(['type' => 'article', 'title' => 'Article ' . $i])->save();
    }

    $result = $this->entityHelper->deleteAll('node', 'article');

    $this->assertSame('Node entities: processed 5.', $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $remaining = $storage->loadMultiple();
    $this->assertCount(0, $remaining);
  }

  /**
   * Tests deleting nodes of one bundle leaves other bundles intact.
   */
  public function testDeleteAllWithBundle(): void {
    for ($i = 0; $i < 3; $i++) {
      Node::create(['type' => 'article', 'title' => 'Article ' . $i])->save();
    }
    for ($i = 0; $i < 2; $i++) {
      Node::create(['type' => 'page', 'title' => 'Page ' . $i])->save();
    }

    $this->entityHelper->deleteAll('node', 'article');

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $remaining = $storage->loadMultiple();
    $this->assertCount(2, $remaining);

    foreach ($remaining as $node) {
      $this->assertEquals('page', $node->bundle());
    }
  }

  /**
   * Tests deleting entities with sandbox batching.
   */
  public function testDeleteAllSandbox(): void {
    $total = 120;
    for ($i = 0; $i < $total; $i++) {
      Node::create(['type' => 'article', 'title' => 'Article ' . $i])->save();
    }

    $progress = [];
    $result = $this->runBatch(function (array &$sandbox) use (&$progress): ?string {
      $result = Helper::entity($sandbox, 50)->deleteAll('node', 'article');
      $progress[] = $sandbox['#finished'];

      return $result;
    });

    $this->assertSame('Node entities: processed 120.', $result);
    $this->assertSame([50 / 120, 100 / 120, 1.0], $progress);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $remaining = $storage->loadMultiple();
    $this->assertCount(0, $remaining);
  }

  /**
   * Tests deleting when no entities exist produces a status message.
   */
  public function testDeleteAllEmpty(): void {
    $result = $this->entityHelper->deleteAll('node', 'article');

    $this->assertSame('No node entities to process.', $result);
  }

  /**
   * Tests that deleting all users keeps the anonymous and administrator users.
   */
  public function testDeleteAllUsersKeepsReservedAccounts(): void {
    $this->installSchema('user', ['users_data']);

    foreach ([0 => '', 1 => 'admin', 2 => 'editor', 3 => 'author'] as $uid => $name) {
      User::create(['uid' => $uid, 'name' => $name, 'status' => $uid > 0 ? 1 : 0])->save();
    }

    $result = $this->entityHelper->deleteAll('user');

    $this->assertSame('User entities: processed 2.', $result);
    $this->assertSame(2, $this->reporter()->count(Reporter::DELETED));

    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache();
    $this->assertSame([0, 1], array_map(intval(...), array_keys($storage->loadMultiple())));
  }

  /**
   * Tests that deleting all users warns once about the content they own.
   */
  public function testDeleteAllUsersReportsOwnedContent(): void {
    $this->installSchema('user', ['users_data']);

    foreach ([1 => 'admin', 2 => 'editor', 3 => 'author'] as $uid => $name) {
      User::create(['uid' => $uid, 'name' => $name, 'status' => 1])->save();
      Node::create(['type' => 'article', 'title' => $name, 'uid' => $uid])->save();
    }

    $this->runBatch(fn(array &$sandbox): ?string => Helper::entity($sandbox, 1)->deleteAll('user'));

    $this->assertSame(2, $this->batchInvocations);
    $this->assertSame(['Deleting the user accounts also deletes the node entities they own: 2.'], $this->messengerMessages('warning'));
    $this->assertSame(2, $this->reporter()->count(Reporter::DELETED));
  }

  /**
   * Tests batchQuery processes only the entities selected by the query.
   */
  public function testBatchQueryTargeting(): void {
    $sticky_ids = [];
    for ($i = 0; $i < 5; $i++) {
      $node = Node::create(['type' => 'article', 'title' => 'Article ' . $i, 'sticky' => $i < 2 ? 1 : 0]);
      $node->save();
      if ($i < 2) {
        $sticky_ids[] = $node->id();
      }
    }

    // The query intentionally omits accessCheck() - batchQuery must apply it.
    $query = \Drupal::entityQuery('node')->condition('sticky', 1);

    $processed = [];
    $result = $this->entityHelper->batchQuery($query, function ($node) use (&$processed): void {
      $processed[] = $node->id();
    });

    $this->assertSame('Node entities: processed 2.', $result);
    $this->assertEqualsCanonicalizing($sticky_ids, $processed);
  }

  /**
   * Tests batchQuery collects per-item failures without aborting the run.
   */
  public function testBatchQueryContinueOnError(): void {
    for ($i = 0; $i < 4; $i++) {
      Node::create(['type' => 'article', 'title' => 'Article ' . $i])->save();
    }

    $processed = [];
    $errors = [];
    $result = $this->runBatch(function (array &$sandbox) use (&$processed, &$errors): ?string {
      $query = \Drupal::entityQuery('node')->condition('type', 'article')->sort('nid');
      $result = Helper::entity($sandbox, 3)->batchQuery($query, function ($node) use (&$processed): void {
        if (in_array($node->getTitle(), ['Article 1', 'Article 3'], TRUE)) {
          throw new \RuntimeException('cannot process ' . $node->getTitle());
        }
        $processed[] = $node->getTitle();
      }, TRUE);
      $errors = $sandbox['_drupal_helpers_batches'][0]['errors'];

      return $result;
    });

    $this->assertSame('Node entities: processed 4, failed 2.', $result);
    $this->assertSame(2, $this->batchInvocations);
    $this->assertSame(['Article 0', 'Article 2'], $processed);
    $this->assertSame([2, 4], array_map(intval(...), array_column($errors, 'item')));
    $this->assertSame(['cannot process Article 1', 'cannot process Article 3'], array_column($errors, 'message'));
    $this->assertSame(['2 failed - 2: cannot process Article 1; 4: cannot process Article 3'], $this->messengerMessages('warning'));
  }

  /**
   * Tests batchSetField sets a field value across every matched entity.
   */
  public function testBatchSetField(): void {
    $ids = [];
    for ($i = 0; $i < 3; $i++) {
      $node = Node::create(['type' => 'article', 'title' => 'Article ' . $i, 'status' => 1]);
      $node->save();
      $ids[] = $node->id();
    }

    // A published page the article-only query must leave untouched.
    $page = Node::create(['type' => 'page', 'title' => 'Page', 'status' => 1]);
    $page->save();
    $page_id = $page->id();

    $query = \Drupal::entityQuery('node')->condition('type', 'article');

    $result = $this->entityHelper->batchSetField($query, 'status', 0);

    $this->assertSame('Node entities: processed 3.', $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();

    foreach ($ids as $id) {
      $node = $storage->load($id);
      $this->assertFalse($node->isPublished());
    }

    $this->assertTrue($storage->load($page_id)->isPublished());
  }

}
