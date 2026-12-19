<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Unit;

use Drupal\Core\Entity\Display\EntityFormDisplayInterface;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Field\DeletedFieldsRepositoryInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldPurger;
use Drupal\drupal_helpers\Helpers\Display;
use Drupal\drupal_helpers\Helpers\Field;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\field\FieldConfigInterface;
use Drupal\field\FieldStorageConfigInterface;
use Drupal\Tests\drupal_helpers\Traits\HelperUnitTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the Field helper service.
 */
#[CoversClass(Field::class)]
class FieldHelperTest extends TestCase {

  use HelperUnitTestTrait;

  /**
   * The entity display repository mock.
   *
   * @var \Drupal\Core\Entity\EntityDisplayRepositoryInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected MockObject $entityDisplayRepository;

  /**
   * The deleted fields repository mock.
   *
   * @var \Drupal\Core\Field\DeletedFieldsRepositoryInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected MockObject $deletedFieldsRepository;

  /**
   * The field purger mock.
   *
   * @var \Drupal\Core\Field\FieldPurger&\PHPUnit\Framework\MockObject\MockObject
   */
  protected MockObject $fieldPurger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->setUpHelperMocks();
    $this->entityDisplayRepository = $this->createMock(EntityDisplayRepositoryInterface::class);
    $this->deletedFieldsRepository = $this->createMock(DeletedFieldsRepositoryInterface::class);
    $this->fieldPurger = $this->createMock(FieldPurger::class);
    $this->entityTypeManager->method('hasDefinition')->willReturnCallback(fn(string $entity_type): bool => in_array($entity_type, ['entity_test', 'node'], TRUE));
  }

  /**
   * Tests that create() rejects a settings array without a type.
   */
  public function testCreateRequiresType(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The "type" setting is required to create field "field_subtitle".');

    $this->createField()->create('entity_test', 'entity_test', 'field_subtitle', []);
  }

  /**
   * Tests that create() short-circuits when the instance already exists.
   */
  public function testCreateAlreadyExists(): void {
    $instance = $this->createMock(FieldConfigInterface::class);
    $instance->method('getType')->willReturn('string');

    $field_config_storage = $this->mockStorage('field_config');
    $field_config_storage->method('load')->with('entity_test.entity_test.field_subtitle')->willReturn($instance);
    $field_config_storage->expects($this->never())->method('create');

    $this->entityDisplayRepository->expects($this->never())->method('getFormDisplay');
    $this->messenger->expects($this->once())->method('addStatus');

    $result = $this->createField()->create('entity_test', 'entity_test', 'field_subtitle', ['type' => 'string']);

    $this->assertSame($instance, $result);
    $this->assertSame([[Reporter::SKIPPED, 'Field "field_subtitle" already exists on "entity_test.entity_test" - skipped.']], $this->reportedMessages());
  }

  /**
   * Tests that create() rejects an existing instance of a different type.
   */
  public function testCreateInstanceTypeMismatch(): void {
    $instance = $this->createMock(FieldConfigInterface::class);
    $instance->method('getType')->willReturn('string');

    $field_config_storage = $this->mockStorage('field_config');
    $field_config_storage->method('load')->willReturn($instance);
    $field_config_storage->expects($this->never())->method('create');

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Field "field_subtitle" already exists on "entity_test.entity_test" with type "string" and cannot be created as "integer".');

    $this->createField()->create('entity_test', 'entity_test', 'field_subtitle', ['type' => 'integer']);
  }

  /**
   * Tests that create() builds the storage, instance and display components.
   */
  public function testCreateBuildsStorageInstanceAndDisplays(): void {
    $instance = $this->createMock(FieldConfigInterface::class);
    $instance->expects($this->once())->method('save');

    $storage = $this->createMock(FieldStorageConfigInterface::class);
    $storage->expects($this->once())->method('save');

    $field_config_storage = $this->createMock(EntityStorageInterface::class);
    $field_config_storage->method('load')->willReturn(NULL);
    $field_config_storage->expects($this->once())->method('create')->with([
      'field_name' => 'field_subtitle',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'label' => 'Subtitle',
    ])->willReturn($instance);

    $field_storage_config_storage = $this->createMock(EntityStorageInterface::class);
    $field_storage_config_storage->method('load')->willReturn(NULL);
    $field_storage_config_storage->expects($this->once())->method('create')->with([
      'field_name' => 'field_subtitle',
      'entity_type' => 'entity_test',
      'type' => 'string',
    ])->willReturn($storage);

    $this->entityTypeManager->method('getStorage')->willReturnMap([
      ['field_config', $field_config_storage],
      ['field_storage_config', $field_storage_config_storage],
    ]);

    $form_display = $this->createMock(EntityFormDisplayInterface::class);
    $form_display->method('id')->willReturn('entity_test.entity_test.default');
    $form_display->expects($this->once())->method('setComponent')->with('field_subtitle', ['type' => 'string_textfield'])->willReturnSelf();
    $form_display->expects($this->once())->method('save');

    $view_display = $this->createMock(EntityViewDisplayInterface::class);
    $view_display->method('id')->willReturn('entity_test.entity_test.default');
    $view_display->expects($this->once())->method('setComponent')->with('field_subtitle', [])->willReturnSelf();
    $view_display->expects($this->once())->method('save');

    $this->entityDisplayRepository->method('getFormDisplay')->with('entity_test', 'entity_test', 'default')->willReturn($form_display);
    $this->entityDisplayRepository->method('getViewDisplay')->with('entity_test', 'entity_test', 'default')->willReturn($view_display);

    $result = $this->createField()->create('entity_test', 'entity_test', 'field_subtitle', ['type' => 'string', 'widget' => ['type' => 'string_textfield']]);

    $this->assertSame($instance, $result);
    $this->assertSame([
      [Reporter::UPDATED, 'Set component "field_subtitle" on the form display "entity_test.entity_test.default".'],
      [Reporter::UPDATED, 'Set component "field_subtitle" on the view display "entity_test.entity_test.default".'],
      [Reporter::CREATED, 'Created field "field_subtitle" on "entity_test.entity_test".'],
    ], $this->reportedMessages());
  }

  /**
   * Tests that create() rejects a type that conflicts with existing storage.
   */
  public function testCreateStorageTypeMismatch(): void {
    $storage = $this->createMock(FieldStorageConfigInterface::class);
    $storage->method('getType')->willReturn('string');

    $field_config_storage = $this->createMock(EntityStorageInterface::class);
    $field_config_storage->method('load')->willReturn(NULL);
    $field_config_storage->expects($this->never())->method('create');

    $field_storage_config_storage = $this->createMock(EntityStorageInterface::class);
    $field_storage_config_storage->method('load')->willReturn($storage);

    $this->entityTypeManager->method('getStorage')->willReturnMap([
      ['field_config', $field_config_storage],
      ['field_storage_config', $field_storage_config_storage],
    ]);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Field storage "entity_test.field_subtitle" already exists with type "string" and cannot be created as "integer".');

    $this->createField()->create('entity_test', 'entity_test', 'field_subtitle', ['type' => 'integer']);
  }

  /**
   * Tests that attachToBundles() warns and skips an unknown field storage.
   */
  public function testAttachToBundlesStorageNotFound(): void {
    $field_storage_config_storage = $this->mockStorage('field_storage_config');
    $field_storage_config_storage->method('load')->with('entity_test.field_subtitle')->willReturn(NULL);

    $this->entityDisplayRepository->expects($this->never())->method('getFormDisplay');
    $this->messenger->expects($this->once())->method('addWarning');

    $result = $this->createField()->attachToBundles('entity_test', ['page'], 'field_subtitle');

    $this->assertSame([], $result);
    $this->assertSame([[Reporter::SKIPPED, 'Field storage "entity_test.field_subtitle" not found - skipped.']], $this->reportedMessages());
  }

  /**
   * Tests that attachToBundles() reuses the storage and keys results by bundle.
   */
  public function testAttachToBundles(): void {
    $storage = $this->createMock(FieldStorageConfigInterface::class);
    $storage->method('getType')->willReturn('string');
    $storage->expects($this->never())->method('save');

    $field_storage_config_storage = $this->createMock(EntityStorageInterface::class);
    $field_storage_config_storage->method('load')->willReturn($storage);

    $instance_page = $this->createMock(FieldConfigInterface::class);
    $instance_landing = $this->createMock(FieldConfigInterface::class);

    $field_config_storage = $this->createMock(EntityStorageInterface::class);
    $field_config_storage->method('load')->willReturn(NULL);
    $field_config_storage->method('create')->willReturnOnConsecutiveCalls($instance_page, $instance_landing);

    $this->entityTypeManager->method('getStorage')->willReturnMap([
      ['field_config', $field_config_storage],
      ['field_storage_config', $field_storage_config_storage],
    ]);

    $form_display = $this->createMock(EntityFormDisplayInterface::class);
    $form_display->method('id')->willReturn('entity_test.page.default');
    $form_display->method('setComponent')->willReturnSelf();
    $view_display = $this->createMock(EntityViewDisplayInterface::class);
    $view_display->method('id')->willReturn('entity_test.page.default');
    $view_display->method('setComponent')->willReturnSelf();

    $this->entityDisplayRepository->method('getFormDisplay')->willReturn($form_display);
    $this->entityDisplayRepository->method('getViewDisplay')->willReturn($view_display);

    $result = $this->createField()->attachToBundles('entity_test', ['page', 'landing'], 'field_subtitle');

    $this->assertSame(['page' => $instance_page, 'landing' => $instance_landing], $result);
  }

  /**
   * Tests that delete() deletes the storage of 1 entity type and reports it.
   */
  public function testDelete(): void {
    $storage = $this->createMock(FieldStorageConfigInterface::class);
    $storage->expects($this->once())->method('delete');

    $field_storage_config_storage = $this->mockStorage('field_storage_config');
    $field_storage_config_storage->expects($this->once())->method('load')->with('node.field_tags')->willReturn($storage);

    $this->fieldPurger->expects($this->once())->method('purgeBatch');
    $this->deletedFieldsRepository->method('getFieldDefinitions')->willReturn([]);
    $this->deletedFieldsRepository->method('getFieldStorageDefinitions')->willReturn([]);

    $this->createField()->delete('node', 'field_tags');

    $this->assertSame([[Reporter::DELETED, 'Deleted field storage "node.field_tags" and purged data.']], $this->reportedMessages());
    $this->assertSame(1, $this->reporter->count(Reporter::DELETED));
  }

  /**
   * Tests that delete() warns and skips when the storage does not exist.
   */
  public function testDeleteNotFound(): void {
    $field_storage_config_storage = $this->mockStorage('field_storage_config');
    $field_storage_config_storage->method('load')->with('node.field_missing')->willReturn(NULL);

    $this->fieldPurger->expects($this->never())->method('purgeBatch');
    $this->messenger->expects($this->once())->method('addWarning');

    $this->createField()->delete('node', 'field_missing');

    $this->assertSame([[Reporter::SKIPPED, 'Field storage "node.field_missing" not found - skipped.']], $this->reportedMessages());
  }

  /**
   * Tests that deleteInstance() deletes the instance and reports it.
   */
  public function testDeleteInstance(): void {
    $instance = $this->createMock(FieldConfigInterface::class);
    $instance->expects($this->once())->method('delete');

    $field_config_storage = $this->mockStorage('field_config');
    $field_config_storage->method('load')->with('node.article.field_tags')->willReturn($instance);

    $this->fieldPurger->expects($this->once())->method('purgeBatch');
    $this->deletedFieldsRepository->method('getFieldDefinitions')->willReturn([]);
    $this->deletedFieldsRepository->method('getFieldStorageDefinitions')->willReturn([]);

    $this->createField()->deleteInstance('node', 'article', 'field_tags');

    $this->assertSame([[Reporter::DELETED, 'Deleted field instance "field_tags" from "node.article".']], $this->reportedMessages());
  }

  /**
   * Tests that deleteInstance() warns and skips when the instance is missing.
   */
  public function testDeleteInstanceNotFound(): void {
    $field_config_storage = $this->mockStorage('field_config');
    $field_config_storage->method('load')->with('node.article.field_missing')->willReturn(NULL);

    $this->fieldPurger->expects($this->never())->method('purgeBatch');
    $this->messenger->expects($this->once())->method('addWarning');

    $this->createField()->deleteInstance('node', 'article', 'field_missing');

    $this->assertSame([[Reporter::SKIPPED, 'Field instance "field_missing" not found on "node.article" - skipped.']], $this->reportedMessages());
  }

  /**
   * Tests that every method rejects an unknown entity type before any lookup.
   *
   * @dataProvider dataProviderUnknownEntityType
   */
  #[DataProvider('dataProviderUnknownEntityType')]
  public function testUnknownEntityType(string $method, array $arguments): void {
    $this->entityTypeManager->expects($this->never())->method('getStorage');

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Entity type "field_tags" does not exist.');

    $this->createField()->{$method}(...$arguments);
  }

  /**
   * Data provider for testUnknownEntityType().
   *
   * @return array<string, array{string, array<int, mixed>}>
   *   Method name and arguments with a field name in the entity type position.
   */
  public static function dataProviderUnknownEntityType(): array {
    return [
      'create' => ['create', ['field_tags', 'article', 'node', ['type' => 'string']]],
      'attachToBundles' => ['attachToBundles', ['field_tags', ['article'], 'node']],
      'delete' => ['delete', ['field_tags', 'node']],
      'deleteInstance' => ['deleteInstance', ['field_tags', 'node', 'article']],
    ];
  }

  /**
   * Tests that purging stops after the batch limit and warns.
   */
  public function testDeletePurgeStopsAtLimit(): void {
    $storage = $this->createMock(FieldStorageConfigInterface::class);

    $field_storage_config_storage = $this->mockStorage('field_storage_config');
    $field_storage_config_storage->method('load')->willReturn($storage);

    $this->fieldPurger->expects($this->exactly(3))->method('purgeBatch');
    $this->deletedFieldsRepository->method('getFieldDefinitions')->willReturn([$this->createMock(FieldDefinitionInterface::class)]);
    $this->messenger->expects($this->once())->method('addWarning');

    $field = $this->createField();
    (new \ReflectionProperty($field, 'purgeBatchLimit'))->setValue($field, 3);
    $field->delete('node', 'field_tags');

    $this->assertSame([
      [Reporter::SKIPPED, 'Stopped purging deleted field data after 3 batches; cron purges the rest.'],
      [Reporter::DELETED, 'Deleted field storage "node.field_tags" and purged data.'],
    ], $this->reportedMessages());
  }

  /**
   * Tests that purging repeats until no deleted field data remains.
   */
  public function testDeletePurgeRepeatsUntilEmpty(): void {
    $storage = $this->createMock(FieldStorageConfigInterface::class);

    $field_storage_config_storage = $this->mockStorage('field_storage_config');
    $field_storage_config_storage->method('load')->willReturn($storage);

    $this->fieldPurger->expects($this->exactly(2))->method('purgeBatch');
    $this->deletedFieldsRepository->method('getFieldDefinitions')->willReturnOnConsecutiveCalls([$this->createMock(FieldDefinitionInterface::class)], []);
    $this->deletedFieldsRepository->method('getFieldStorageDefinitions')->willReturn([]);
    $this->messenger->expects($this->never())->method('addWarning');

    $this->createField()->delete('node', 'field_tags');

    $this->assertSame(1, $this->reporter->count(Reporter::DELETED));
    $this->assertSame(0, $this->reporter->count(Reporter::SKIPPED));
  }

  /**
   * Builds a Field helper with mocked dependencies and a stub translator.
   */
  protected function createField(): Field {
    $display = new Display($this->entityDisplayRepository, $this->reporter);
    $display->setStringTranslation($this->translation);

    $field = new Field($this->entityTypeManager, $this->reporter, $this->deletedFieldsRepository, $display, $this->fieldPurger);
    $field->setStringTranslation($this->translation);

    return $field;
  }

}
