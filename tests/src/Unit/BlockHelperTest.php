<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Unit;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\drupal_helpers\Helpers\Block;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\Tests\drupal_helpers\Traits\HelperUnitTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the Block helper service.
 */
#[CoversClass(Block::class)]
class BlockHelperTest extends TestCase {

  use HelperUnitTestTrait;

  /**
   * The block helper under test.
   */
  protected Block $blockHelper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->setUpHelperMocks();
    $this->blockHelper = new Block($this->entityTypeManager, $this->reporter);
    $this->blockHelper->setStringTranslation($this->translation);
  }

  /**
   * Tests the declared required modules.
   */
  public function testRequiredModules(): void {
    $this->assertEquals(['block'], $this->blockHelper->requiredModules());
  }

  /**
   * Tests placing a block derives the id and creates the entity.
   */
  public function testPlace(): void {
    $entity = $this->createMock(EntityInterface::class);
    $entity->expects($this->once())->method('save');

    $captured = NULL;
    $storage = $this->mockStorage('block');
    $storage->method('load')->willReturn(NULL);
    $storage->method('create')->willReturnCallback(function (array $values) use (&$captured, $entity): EntityInterface {
      $captured = $values;

      return $entity;
    });

    $result = $this->blockHelper->place('system_powered_by_block', 'olivero', 'footer_top');

    $this->assertSame($entity, $result);
    $this->assertEquals('olivero_system_powered_by_block', $captured['id']);
    $this->assertEquals('system_powered_by_block', $captured['plugin']);
    $this->assertEquals('olivero', $captured['theme']);
    $this->assertEquals('footer_top', $captured['region']);
    $this->assertEquals(0, $captured['weight']);
    $this->assertEquals([], $captured['settings']);
    $this->assertEquals([], $captured['visibility']);
    $this->assertSame([[Reporter::CREATED, 'Placed block "system_powered_by_block" as "olivero_system_powered_by_block" in "olivero:footer_top".']], $this->reportedMessages());
  }

  /**
   * Tests that a derivative plugin id is sanitized into the machine name.
   */
  public function testPlaceDerivesIdFromDerivativePlugin(): void {
    $entity = $this->createMock(EntityInterface::class);

    $captured = NULL;
    $storage = $this->mockStorage();
    $storage->method('load')->willReturn(NULL);
    $storage->method('create')->willReturnCallback(function (array $values) use (&$captured, $entity): EntityInterface {
      $captured = $values;

      return $entity;
    });

    $this->blockHelper->place('system_menu_block:main', 'olivero', 'primary_menu');

    $this->assertEquals('olivero_system_menu_block_main', $captured['id']);
  }

  /**
   * Tests placing with explicit id, weight, settings and visibility.
   */
  public function testPlaceWithOptions(): void {
    $entity = $this->createMock(EntityInterface::class);

    $captured = NULL;
    $storage = $this->mockStorage();
    $storage->method('load')->willReturn(NULL);
    $storage->method('create')->willReturnCallback(function (array $values) use (&$captured, $entity): EntityInterface {
      $captured = $values;

      return $entity;
    });

    $visibility = ['request_path' => ['id' => 'request_path', 'pages' => '/admin/*', 'negate' => TRUE]];
    $this->blockHelper->place('system_powered_by_block', 'olivero', 'header', [
      'id' => 'custom_id',
      'weight' => 7,
      'settings' => ['label' => 'Custom'],
      'visibility' => $visibility,
    ]);

    $this->assertEquals('custom_id', $captured['id']);
    $this->assertEquals(7, $captured['weight']);
    $this->assertEquals(['label' => 'Custom'], $captured['settings']);
    $this->assertEquals($visibility, $captured['visibility']);
  }

  /**
   * Tests that placing an existing block returns it without creating.
   */
  public function testPlaceSkipExisting(): void {
    $existing = $this->createMock(EntityInterface::class);
    $existing->expects($this->never())->method('delete');

    $storage = $this->mockStorage();
    $storage->method('load')->willReturn($existing);
    $storage->expects($this->never())->method('create');

    $result = $this->blockHelper->place('system_powered_by_block', 'olivero', 'footer_top');

    $this->assertSame($existing, $result);
    $this->assertSame([[Reporter::SKIPPED, 'Block "olivero_system_powered_by_block" already exists - skipped.']], $this->reportedMessages());
  }

  /**
   * Tests that placing over an existing block replaces it.
   */
  public function testPlaceReplacesExisting(): void {
    $calls = [];

    $existing = $this->createMock(EntityInterface::class);
    $existing->expects($this->once())->method('delete')->willReturnCallback(function () use (&$calls): void {
      $calls[] = 'delete';
    });

    $entity = $this->createMock(EntityInterface::class);
    $entity->expects($this->once())->method('save')->willReturnCallback(function () use (&$calls): int {
      $calls[] = 'save';

      return 1;
    });

    $storage = $this->mockStorage('block');
    $storage->method('load')->willReturn($existing);
    $storage->expects($this->once())->method('create')->willReturn($entity);

    $result = $this->blockHelper->place('system_powered_by_block', 'olivero', 'footer_top', [], FALSE);

    $this->assertSame($entity, $result);
    $this->assertSame(['delete', 'save'], $calls);
    $this->assertSame([[Reporter::UPDATED, 'Replaced block "olivero_system_powered_by_block" with "system_powered_by_block" in "olivero:footer_top".']], $this->reportedMessages());
    $this->assertSame(0, $this->reporter->count(Reporter::CREATED));
  }

  /**
   * Tests that a failed replacement restores the existing block.
   */
  public function testPlaceReplaceFailureRestoresExisting(): void {
    $original = ['id' => 'olivero_system_powered_by_block', 'plugin' => 'system_powered_by_block', 'region' => 'content'];

    $existing = $this->createMock(EntityInterface::class);
    $existing->method('toArray')->willReturn($original);
    $existing->expects($this->once())->method('delete');

    $replacement = $this->createMock(EntityInterface::class);
    $replacement->method('save')->willThrowException(new \RuntimeException('save failed'));

    $restored = $this->createMock(EntityInterface::class);
    $restored->expects($this->once())->method('save');

    $created = [];
    $storage = $this->mockStorage('block');
    $storage->method('load')->willReturn($existing);
    $storage->method('create')->willReturnCallback(function (array $values) use (&$created, $replacement, $restored): EntityInterface {
      $created[] = $values;

      return count($created) === 1 ? $replacement : $restored;
    });

    $message = NULL;

    try {
      $this->blockHelper->place('system_powered_by_block', 'olivero', 'footer_top', [], FALSE);
    }
    catch (\RuntimeException $exception) {
      $message = $exception->getMessage();
    }

    $this->assertSame('save failed', $message);
    $this->assertCount(2, $created);
    $this->assertSame($original, $created[1]);
    $this->assertSame([], $this->reportedMessages());
  }

  /**
   * Tests placing multiple blocks counts only the placed ones.
   */
  public function testPlaceMultiple(): void {
    $existing = $this->createMock(EntityInterface::class);
    $entity = $this->createMock(EntityInterface::class);

    $storage = $this->mockStorage();
    $storage->method('load')->willReturnCallback(fn(string $id): ?EntityInterface => $id === 'olivero_system_branding_block' ? $existing : NULL);
    $storage->expects($this->exactly(2))->method('create')->willReturn($entity);

    $count = $this->blockHelper->placeMultiple([
      ['plugin' => 'system_powered_by_block', 'theme' => 'olivero', 'region' => 'content'],
      ['plugin' => 'system_branding_block', 'theme' => 'olivero', 'region' => 'header', 'options' => ['weight' => -10]],
      ['plugin' => 'system_main_block', 'theme' => 'olivero', 'region' => 'content'],
    ]);

    $this->assertSame(2, $count);
    $this->assertSame(1, $this->reporter->count(Reporter::SKIPPED));
  }

  /**
   * Tests removing an existing block.
   */
  public function testRemove(): void {
    $block = $this->createMock(EntityInterface::class);
    $block->expects($this->once())->method('delete');

    $storage = $this->mockStorage();
    $storage->method('load')->willReturn($block);

    $this->assertTrue($this->blockHelper->remove('olivero_system_powered_by_block'));
  }

  /**
   * Tests removing a missing block returns FALSE.
   */
  public function testRemoveNotFound(): void {
    $storage = $this->mockStorage();
    $storage->method('load')->willReturn(NULL);

    $this->assertFalse($this->blockHelper->remove('missing'));
  }

  /**
   * Tests creating block content.
   */
  public function testCreateContent(): void {
    $entity = $this->createMock(EntityInterface::class);
    $entity->expects($this->once())->method('save');

    $captured = NULL;
    $storage = $this->mockStorage('block_content');
    $storage->method('loadByProperties')->willReturn([]);
    $storage->method('create')->willReturnCallback(function (array $values) use (&$captured, $entity): EntityInterface {
      $captured = $values;

      return $entity;
    });

    $this->entityTypeManager->method('getDefinition')->with('block_content', FALSE)->willReturn($this->createMock(EntityTypeInterface::class));

    $result = $this->blockHelper->createContent('basic', ['info' => 'Footer contact', 'body' => 'Call us on 1234']);

    $this->assertSame($entity, $result);
    $this->assertEquals('basic', $captured['type']);
    $this->assertEquals('Footer contact', $captured['info']);
    $this->assertEquals('Call us on 1234', $captured['body']);
  }

  /**
   * Tests that creating existing block content returns it without creating.
   */
  public function testCreateContentSkipExisting(): void {
    $existing = $this->createMock(EntityInterface::class);

    $storage = $this->mockStorage();
    $storage->method('loadByProperties')->willReturn([$existing]);
    $storage->expects($this->never())->method('create');

    $this->entityTypeManager->method('getDefinition')->willReturn($this->createMock(EntityTypeInterface::class));

    $result = $this->blockHelper->createContent('basic', ['info' => 'Footer contact']);

    $this->assertSame($existing, $result);
  }

  /**
   * Tests that block content without an info label skips the dedupe lookup.
   */
  public function testCreateContentWithoutInfo(): void {
    $entity = $this->createMock(EntityInterface::class);
    $entity->expects($this->once())->method('save');

    $storage = $this->mockStorage();
    $storage->expects($this->never())->method('loadByProperties');
    $storage->method('create')->willReturn($entity);

    $this->entityTypeManager->method('getDefinition')->willReturn($this->createMock(EntityTypeInterface::class));

    $result = $this->blockHelper->createContent('basic', ['body' => 'No info here']);

    $this->assertSame($entity, $result);
  }

  /**
   * Tests that createContent throws when block_content is unavailable.
   */
  public function testCreateContentMissingModule(): void {
    $this->entityTypeManager->method('getDefinition')->with('block_content', FALSE)->willReturn(NULL);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('The "block_content" entity type is unavailable');

    $this->blockHelper->createContent('basic', ['info' => 'Footer contact']);
  }

  /**
   * Tests creating multiple block content entities counts only created ones.
   */
  public function testCreateContentMultiple(): void {
    $existing = $this->createMock(EntityInterface::class);
    $entity = $this->createMock(EntityInterface::class);

    $storage = $this->mockStorage();
    $storage->method('loadByProperties')->willReturnCallback(fn(array $properties): array => $properties['info'] === 'Two' ? [$existing] : []);
    $storage->expects($this->exactly(2))->method('create')->willReturn($entity);

    $this->entityTypeManager->method('getDefinition')->willReturn($this->createMock(EntityTypeInterface::class));

    $count = $this->blockHelper->createContentMultiple([
      ['type' => 'basic', 'info' => 'One', 'body' => 'First'],
      ['type' => 'basic', 'info' => 'Two', 'body' => 'Second'],
      ['type' => 'basic', 'info' => 'Three', 'body' => 'Third'],
    ]);

    $this->assertSame(2, $count);
    $this->assertSame(1, $this->reporter->count(Reporter::SKIPPED));
  }

  /**
   * Tests deleting block content by info label.
   */
  public function testDeleteContent(): void {
    $block1 = $this->createMock(EntityInterface::class);
    $block2 = $this->createMock(EntityInterface::class);

    $storage = $this->mockStorage();
    $storage->method('loadByProperties')->willReturn([$block1, $block2]);
    $storage->expects($this->once())->method('delete')->with([$block1, $block2]);

    $this->entityTypeManager->method('getDefinition')->willReturn($this->createMock(EntityTypeInterface::class));

    $this->assertEquals(2, $this->blockHelper->deleteContent('Footer contact', 'basic'));
  }

  /**
   * Tests deleting block content when nothing matches.
   */
  public function testDeleteContentNone(): void {
    $storage = $this->mockStorage();
    $storage->method('loadByProperties')->willReturn([]);
    $storage->expects($this->never())->method('delete');

    $this->entityTypeManager->method('getDefinition')->willReturn($this->createMock(EntityTypeInterface::class));

    $this->assertEquals(0, $this->blockHelper->deleteContent('Nonexistent'));
  }

  /**
   * Tests that deleteContent throws when block_content is unavailable.
   */
  public function testDeleteContentMissingModule(): void {
    $this->entityTypeManager->method('getDefinition')->with('block_content', FALSE)->willReturn(NULL);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('The "block_content" entity type is unavailable');

    $this->blockHelper->deleteContent('Footer contact');
  }

}
