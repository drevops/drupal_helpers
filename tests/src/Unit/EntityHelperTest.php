<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Unit;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\drupal_helpers\Helpers\Entity;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\Tests\drupal_helpers\Traits\HelperUnitTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the Entity helper service.
 */
#[CoversClass(Entity::class)]
class EntityHelperTest extends TestCase {

  use HelperUnitTestTrait;

  /**
   * The entity helper under test.
   */
  protected Entity $entityHelper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->setUpHelperMocks();
    $this->entityHelper = new Entity($this->entityTypeManager, $this->reporter);
    $this->entityHelper->setStringTranslation($this->translation);
  }

  /**
   * Tests batchQuery disables access checks and processes matched entities.
   */
  public function testBatchQuery(): void {
    $entity1 = $this->createMock(EntityInterface::class);
    $entity2 = $this->createMock(EntityInterface::class);

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturnMap([[1, $entity1], [2, $entity2]]);

    $query = $this->createMock(QueryInterface::class);
    $query->expects($this->once())->method('accessCheck')->with(FALSE)->willReturnSelf();
    $query->method('getEntityTypeId')->willReturn('node');
    $query->method('execute')->willReturn([1, 2]);

    $this->entityTypeManager->method('getStorage')->with('node')->willReturn($storage);

    $processed = [];
    $result = $this->entityHelper->batchQuery($query, function ($entity) use (&$processed): void {
      $processed[] = $entity;
    });

    $this->assertStringContainsString('Node entities: processed 2', $result);
    $this->assertSame([$entity1, $entity2], $processed);
  }

  /**
   * Tests batchQuery collects per-item failures when tolerating errors.
   */
  public function testBatchQueryContinueOnError(): void {
    $entity1 = $this->createMock(EntityInterface::class);
    $entity2 = $this->createMock(EntityInterface::class);

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturnMap([[1, $entity1], [2, $entity2]]);

    $query = $this->createMock(QueryInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('getEntityTypeId')->willReturn('node');
    $query->method('execute')->willReturn([1, 2]);

    $this->entityTypeManager->method('getStorage')->willReturn($storage);

    $this->messenger->expects($this->once())->method('addWarning');

    $result = $this->entityHelper->batchQuery($query, function ($entity) use ($entity1): void {
      if ($entity === $entity1) {
        throw new \RuntimeException('bad entity');
      }
    }, TRUE);

    $this->assertStringContainsString('Node entities: processed 2, failed 1', $result);
  }

  /**
   * Tests batchSetField assigns the value and saves each matched entity.
   */
  public function testBatchSetField(): void {
    $entity1 = $this->createMock(FieldableEntityInterface::class);
    $entity1->expects($this->once())->method('set')->with('field_status', 'archived');
    $entity1->expects($this->once())->method('save');

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturn($entity1);

    $query = $this->createMock(QueryInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('getEntityTypeId')->willReturn('node');
    $query->method('execute')->willReturn([1]);

    $this->entityTypeManager->method('getStorage')->willReturn($storage);

    $result = $this->entityHelper->batchSetField($query, 'field_status', 'archived');

    $this->assertStringContainsString('Node entities: processed 1', $result);
  }

  /**
   * Tests that deleteAll() keeps the anonymous and administrator users.
   *
   * @dataProvider dataProviderDeleteAllConditions
   */
  #[DataProvider('dataProviderDeleteAllConditions')]
  public function testDeleteAllConditions(string $entity_type, array $expected_conditions): void {
    $entity = $this->createMock(EntityInterface::class);
    $entity->expects($this->once())->method('delete');

    $conditions = [];
    $query = $this->createMock(QueryInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('getEntityTypeId')->willReturn($entity_type);
    $query->method('condition')->willReturnCallback(function (string $field, mixed $value, ?string $operator = NULL) use (&$conditions, $query): QueryInterface {
      $conditions[] = [$field, $value, $operator];

      return $query;
    });
    $query->method('execute')->willReturn([5]);

    $storage = $this->mockStorage($entity_type);
    $storage->method('getQuery')->willReturn($query);
    $storage->method('load')->with(5)->willReturn($entity);

    $result = $this->entityHelper->deleteAll($entity_type);

    $this->assertSame($expected_conditions, $conditions);
    $this->assertSame(sprintf('%s entities: processed 1.', ucfirst($entity_type)), $result);
    $this->assertSame(1, $this->reporter->count(Reporter::DELETED));
  }

  /**
   * Data provider for testDeleteAllConditions().
   *
   * @return array<string, array{string, array<int, array<int, mixed>>}>
   *   Entity type and the conditions expected on its query.
   */
  public static function dataProviderDeleteAllConditions(): array {
    return [
      'user excludes uid 0 and 1' => ['user', [['uid', [0, 1], 'NOT IN']]],
      'node has no conditions' => ['node', []],
    ];
  }

  /**
   * Tests that deleteAll() counts entities that no longer load as skipped.
   */
  public function testDeleteAllSkipsMissingEntities(): void {
    $entity = $this->createMock(EntityInterface::class);
    $entity->expects($this->once())->method('delete');

    $query = $this->createMock(QueryInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('getEntityTypeId')->willReturn('node');
    $query->method('execute')->willReturn([1, 2]);

    $storage = $this->mockStorage('node');
    $storage->method('getQuery')->willReturn($query);
    $storage->method('load')->willReturnMap([[1, $entity], [2, NULL]]);

    $result = $this->entityHelper->deleteAll('node');

    $this->assertSame('Node entities: processed 1, skipped 1.', $result);
    $this->assertSame([[Reporter::DELETED, 'Node entities: processed 1, skipped 1.'], [Reporter::SKIPPED, 'Node entities: skipped 1.']], $this->reportedMessages());
  }

}
