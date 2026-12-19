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
    $this->assertSame([[Reporter::SKIPPED, 'Field "field_subtitle" already exists on entity_test.entity_test - skipped.']], $this->reportedMessages());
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
    $this->expectExceptionMessage('Field "field_subtitle" already exists on entity_test.entity_test with type "string" and cannot be created as "integer".');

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
      [Reporter::CREATED, 'Created field "field_subtitle" on entity_test.entity_test.'],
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
   * Tests that attachToBundles() rejects an unknown field storage.
   */
  public function testAttachToBundlesRequiresStorage(): void {
    $field_storage_config_storage = $this->mockStorage('field_storage_config');
    $field_storage_config_storage->method('load')->willReturn(NULL);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Field storage "entity_test.field_subtitle" does not exist');

    $this->createField()->attachToBundles('field_subtitle', 'entity_test', ['page']);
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

    $result = $this->createField()->attachToBundles('field_subtitle', 'entity_test', ['page', 'landing']);

    $this->assertSame(['page' => $instance_page, 'landing' => $instance_landing], $result);
  }

  /**
   * Tests that delete() deletes every matching storage and reports each one.
   *
   * @dataProvider dataProviderDelete
   */
  #[DataProvider('dataProviderDelete')]
  public function testDelete(string $field_name, ?string $entity_type, array $expected_properties, array $storage_ids): void {
    $storages = [];

    foreach ($storage_ids as $storage_id) {
      $storage = $this->createMock(FieldStorageConfigInterface::class);
      $storage->method('id')->willReturn($storage_id);
      $storage->expects($this->once())->method('delete');
      $storages[$storage_id] = $storage;
    }

    $field_storage_config_storage = $this->mockStorage('field_storage_config');
    $field_storage_config_storage->expects($this->once())->method('loadByProperties')->with($expected_properties)->willReturn($storages);
    $field_storage_config_storage->expects($this->never())->method('load');

    $this->fieldPurger->expects($this->once())->method('purgeBatch');
    $this->deletedFieldsRepository->method('getFieldDefinitions')->willReturn([]);
    $this->deletedFieldsRepository->method('getFieldStorageDefinitions')->willReturn([]);

    $this->createField()->delete($field_name, $entity_type);

    $expected = array_map(fn(string $storage_id): array => [Reporter::DELETED, sprintf('Deleted field storage "%s" and purged data.', $storage_id)], $storage_ids);
    $this->assertSame($expected, $this->reportedMessages());
    $this->assertSame(count($storage_ids), $this->reporter->count(Reporter::DELETED));
  }

  /**
   * Data provider for testDelete().
   *
   * @return array<string, array{string, string|null, array<string, string>, string[]}>
   *   Field name, entity type, expected lookup properties and storage IDs.
   */
  public static function dataProviderDelete(): array {
    return [
      'every entity type' => ['field_tags', NULL, ['field_name' => 'field_tags'], ['node.field_tags', 'user.field_tags']],
      'single entity type' => ['field_tags', 'node', ['field_name' => 'field_tags', 'entity_type' => 'node'], ['node.field_tags']],
      'storage ID' => ['user.field_tags', NULL, ['field_name' => 'field_tags', 'entity_type' => 'user'], ['user.field_tags']],
    ];
  }

  /**
   * Tests that delete() warns and skips when no storage matches.
   *
   * @dataProvider dataProviderDeleteNotFound
   */
  #[DataProvider('dataProviderDeleteNotFound')]
  public function testDeleteNotFound(string $field_name, ?string $entity_type, string $expected_message): void {
    $field_storage_config_storage = $this->mockStorage('field_storage_config');
    $field_storage_config_storage->method('loadByProperties')->willReturn([]);

    $this->fieldPurger->expects($this->never())->method('purgeBatch');
    $this->messenger->expects($this->once())->method('addWarning');

    $this->createField()->delete($field_name, $entity_type);

    $this->assertSame([[Reporter::SKIPPED, $expected_message]], $this->reportedMessages());
  }

  /**
   * Data provider for testDeleteNotFound().
   *
   * @return array<string, array{string, string|null, string}>
   *   Field name, entity type and the expected warning.
   */
  public static function dataProviderDeleteNotFound(): array {
    return [
      'field name' => ['field_missing', NULL, 'Field storage "field_missing" not found - skipped.'],
      'field name and entity type' => ['field_missing', 'node', 'Field storage "node.field_missing" not found - skipped.'],
      'storage ID' => ['node.field_missing', NULL, 'Field storage "node.field_missing" not found - skipped.'],
    ];
  }

  /**
   * Tests that purging stops after the batch limit and warns.
   */
  public function testDeletePurgeStopsAtLimit(): void {
    $storage = $this->createMock(FieldStorageConfigInterface::class);
    $storage->method('id')->willReturn('node.field_tags');

    $field_storage_config_storage = $this->mockStorage('field_storage_config');
    $field_storage_config_storage->method('loadByProperties')->willReturn(['node.field_tags' => $storage]);

    $this->fieldPurger->expects($this->exactly(3))->method('purgeBatch');
    $this->deletedFieldsRepository->method('getFieldDefinitions')->willReturn([$this->createMock(FieldDefinitionInterface::class)]);
    $this->messenger->expects($this->once())->method('addWarning');

    $field = $this->createField();
    (new \ReflectionProperty($field, 'purgeBatchLimit'))->setValue($field, 3);
    $field->delete('field_tags');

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
    $storage->method('id')->willReturn('node.field_tags');

    $field_storage_config_storage = $this->mockStorage('field_storage_config');
    $field_storage_config_storage->method('loadByProperties')->willReturn(['node.field_tags' => $storage]);

    $this->fieldPurger->expects($this->exactly(2))->method('purgeBatch');
    $this->deletedFieldsRepository->method('getFieldDefinitions')->willReturnOnConsecutiveCalls([$this->createMock(FieldDefinitionInterface::class)], []);
    $this->deletedFieldsRepository->method('getFieldStorageDefinitions')->willReturn([]);
    $this->messenger->expects($this->never())->method('addWarning');

    $this->createField()->delete('field_tags');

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
