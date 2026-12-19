<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Kernel;

use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\drupal_helpers\Helper;
use Drupal\drupal_helpers\Helpers\Field;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\entity_test\EntityTestHelper;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\drupal_helpers\Traits\HelperKernelTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the Field helper service.
 */
#[CoversClass(Field::class)]
#[RunTestsInSeparateProcesses]
class FieldHelperTest extends KernelTestBase {

  use HelperKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['drupal_helpers', 'system', 'user', 'field', 'entity_test'];

  /**
   * The field helper service.
   */
  protected Field $fieldHelper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('entity_test');
    $this->installEntitySchema('user');

    $this->fieldHelper = $this->container->get('drupal_helpers.field');
  }

  /**
   * Tests that requiredModules returns the field module.
   */
  public function testRequiredModules(): void {
    $this->assertEquals(['field'], $this->fieldHelper->requiredModules());
  }

  /**
   * Tests creating a field with default widget, formatter and label.
   */
  public function testCreate(): void {
    $instance = $this->fieldHelper->create('entity_test', 'entity_test', 'field_subtitle', ['type' => 'string']);

    $this->assertEquals('field_subtitle', $instance->getName());

    $storage = FieldStorageConfig::loadByName('entity_test', 'field_subtitle');
    $this->assertNotNull($storage);
    $this->assertEquals('string', $storage->getType());

    $config = FieldConfig::loadByName('entity_test', 'entity_test', 'field_subtitle');
    $this->assertNotNull($config);
    // The label defaults to a humanized field name.
    $this->assertEquals('Subtitle', $config->label());

    $form_display = $this->displayRepository()->getFormDisplay('entity_test', 'entity_test');
    $widget = $form_display->getComponent('field_subtitle');
    $this->assertIsArray($widget);
    $this->assertEquals('string_textfield', $widget['type']);

    $view_display = $this->displayRepository()->getViewDisplay('entity_test', 'entity_test');
    $formatter = $view_display->getComponent('field_subtitle');
    $this->assertIsArray($formatter);
    $this->assertEquals('string', $formatter['type']);
  }

  /**
   * Tests creating a field with explicit storage, instance and display config.
   */
  public function testCreateWithExplicitSettings(): void {
    $this->fieldHelper->create('entity_test', 'entity_test', 'field_tagline', [
      'type' => 'string',
      'label' => 'Tagline',
      'cardinality' => 3,
      'required' => TRUE,
      'storage_settings' => ['max_length' => 100],
      'widget' => ['type' => 'string_textfield', 'weight' => 7],
      'formatter' => ['type' => 'string', 'weight' => 4],
    ]);

    $storage = FieldStorageConfig::loadByName('entity_test', 'field_tagline');
    $this->assertEquals(3, $storage->getCardinality());
    $this->assertEquals(100, $storage->getSetting('max_length'));

    $config = FieldConfig::loadByName('entity_test', 'entity_test', 'field_tagline');
    $this->assertEquals('Tagline', $config->label());
    $this->assertTrue($config->isRequired());

    $widget = $this->displayRepository()->getFormDisplay('entity_test', 'entity_test')->getComponent('field_tagline');
    $this->assertEquals('string_textfield', $widget['type']);
    $this->assertEquals(7, $widget['weight']);

    $formatter = $this->displayRepository()->getViewDisplay('entity_test', 'entity_test')->getComponent('field_tagline');
    $this->assertEquals('string', $formatter['type']);
    $this->assertEquals(4, $formatter['weight']);
  }

  /**
   * Tests that recreating an existing field is a safe no-op.
   */
  public function testCreateAlreadyExists(): void {
    $first = $this->fieldHelper->create('entity_test', 'entity_test', 'field_subtitle', ['type' => 'string', 'label' => 'Subtitle']);
    $this->reporter()->reset();

    $second = $this->fieldHelper->create('entity_test', 'entity_test', 'field_subtitle', ['type' => 'string', 'label' => 'Changed']);

    $this->assertEquals($first->id(), $second->id());

    $storage = FieldStorageConfig::loadByName('entity_test', 'field_subtitle');
    $this->assertEquals('string', $storage->getType());

    $config = FieldConfig::loadByName('entity_test', 'entity_test', 'field_subtitle');
    $this->assertEquals('Subtitle', $config->label());

    $this->assertSame([[Reporter::SKIPPED, 'Field "field_subtitle" already exists on "entity_test.entity_test" - skipped.']], $this->reportedMessages());
  }

  /**
   * Tests that create() rejects an existing instance of a different type.
   */
  public function testCreateInstanceTypeMismatch(): void {
    $this->fieldHelper->create('entity_test', 'entity_test', 'field_subtitle', ['type' => 'string']);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Field "field_subtitle" already exists on "entity_test.entity_test" with type "string" and cannot be created as "integer".');

    $this->fieldHelper->create('entity_test', 'entity_test', 'field_subtitle', ['type' => 'integer']);
  }

  /**
   * Tests that create() reports the display updates and the created field.
   */
  public function testCreateReportsDisplayUpdates(): void {
    $this->fieldHelper->create('entity_test', 'entity_test', 'field_subtitle', ['type' => 'string']);

    $this->assertSame([
      [Reporter::UPDATED, 'Set component "field_subtitle" on the form display "entity_test.entity_test.default".'],
      [Reporter::UPDATED, 'Set component "field_subtitle" on the view display "entity_test.entity_test.default".'],
      [Reporter::CREATED, 'Created field "field_subtitle" on "entity_test.entity_test".'],
    ], $this->reportedMessages());
  }

  /**
   * Tests that create() rejects a type conflicting with existing storage.
   */
  public function testCreateStorageTypeMismatch(): void {
    $this->createBundle('page');
    $this->fieldHelper->create('entity_test', 'entity_test', 'field_subtitle', ['type' => 'string']);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('already exists with type "string"');

    $this->fieldHelper->create('entity_test', 'page', 'field_subtitle', ['type' => 'integer']);
  }

  /**
   * Tests attaching an existing field storage to multiple bundles.
   */
  public function testAttachToBundles(): void {
    $this->createBundle('page');
    $this->createBundle('landing');

    $this->fieldHelper->create('entity_test', 'entity_test', 'field_subtitle', ['type' => 'string']);

    $instances = $this->fieldHelper->attachToBundles('entity_test', ['page', 'landing'], 'field_subtitle');

    $this->assertArrayHasKey('page', $instances);
    $this->assertArrayHasKey('landing', $instances);

    // A single storage is shared across every bundle.
    $storages = $this->container->get('entity_type.manager')
      ->getStorage('field_storage_config')
      ->loadByProperties(['entity_type' => 'entity_test', 'field_name' => 'field_subtitle']);
    $this->assertCount(1, $storages);

    foreach (['page', 'landing'] as $bundle) {
      $config = FieldConfig::loadByName('entity_test', $bundle, 'field_subtitle');
      $this->assertNotNull($config);

      $widget = $this->displayRepository()->getFormDisplay('entity_test', $bundle)->getComponent('field_subtitle');
      $this->assertEquals('string_textfield', $widget['type']);

      $formatter = $this->displayRepository()->getViewDisplay('entity_test', $bundle)->getComponent('field_subtitle');
      $this->assertEquals('string', $formatter['type']);
    }
  }

  /**
   * Tests that attaching a missing field storage warns and skips.
   */
  public function testAttachToBundlesMissingStorage(): void {
    $this->assertSame([], $this->fieldHelper->attachToBundles('entity_test', ['entity_test'], 'field_ghost'));

    $this->assertSame(['Field storage "entity_test.field_ghost" not found - skipped.'], $this->messengerMessages('warning'));
    $this->assertNull(FieldConfig::loadByName('entity_test', 'entity_test', 'field_ghost'));
  }

  /**
   * Tests deleting a field storage and all its instances.
   */
  public function testDelete(): void {
    $this->createFieldFixture('entity_test', 'entity_test', 'field_subtitle', 'boolean');

    $this->fieldHelper->delete('entity_test', 'field_subtitle');

    $field_storage = FieldStorageConfig::loadByName('entity_test', 'field_subtitle');
    $this->assertNull($field_storage);

    $field_config = FieldConfig::loadByName('entity_test', 'entity_test', 'field_subtitle');
    $this->assertNull($field_config);
  }

  /**
   * Tests that deleting a field purges all data across multiple batches.
   */
  public function testDeletePurgesAllFieldData(): void {
    $this->createFieldFixture('entity_test', 'entity_test', 'field_flag', 'boolean');

    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test');
    for ($i = 0; $i < 3; $i++) {
      $storage->create(['name' => 'entity_' . $i, 'field_flag' => TRUE])->save();
    }

    // A batch size of 1 makes the purge loop run multiple passes.
    $sandbox = [];
    Helper::field($sandbox, 1)->delete('entity_test', 'field_flag');

    $this->assertNull(FieldStorageConfig::loadByName('entity_test', 'field_flag'));

    $repository = $this->container->get('entity_field.deleted_fields_repository');
    $this->assertSame([], $repository->getFieldStorageDefinitions());
    $this->assertSame([], $repository->getFieldDefinitions());
  }

  /**
   * Tests deleting a non-existent field produces a warning.
   */
  public function testDeleteNonExistent(): void {
    $this->fieldHelper->delete('entity_test', 'field_nonexistent');

    $this->assertSame(['Field storage "entity_test.field_nonexistent" not found - skipped.'], $this->messengerMessages('warning'));
  }

  /**
   * Tests that delete() removes the storage of the named entity type only.
   */
  public function testDeleteLeavesOtherEntityTypes(): void {
    $this->createFieldFixture('entity_test', 'entity_test', 'field_shared', 'boolean');
    $this->createFieldFixture('user', 'user', 'field_shared', 'boolean');
    $this->reporter()->reset();

    $this->fieldHelper->delete('entity_test', 'field_shared');

    $this->assertSame([[Reporter::DELETED, 'Deleted field storage "entity_test.field_shared" and purged data.']], $this->reportedMessages());
    $this->assertNull(FieldStorageConfig::loadByName('entity_test', 'field_shared'));
    $this->assertNotNull(FieldStorageConfig::loadByName('user', 'field_shared'));
    $this->assertNotNull(FieldConfig::loadByName('user', 'user', 'field_shared'));
  }

  /**
   * Tests that a field name in the entity type position throws.
   *
   * @dataProvider dataProviderUnknownEntityType
   */
  #[DataProvider('dataProviderUnknownEntityType')]
  public function testUnknownEntityType(string $method, array $arguments): void {
    $this->createFieldFixture('entity_test', 'entity_test', 'field_subtitle', 'boolean');

    try {
      $this->fieldHelper->{$method}(...$arguments);
      $this->fail('Expected an InvalidArgumentException for an unknown entity type.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('Entity type "field_subtitle" does not exist.', $exception->getMessage());
    }

    $this->assertNotNull(FieldStorageConfig::loadByName('entity_test', 'field_subtitle'));
    $this->assertNotNull(FieldConfig::loadByName('entity_test', 'entity_test', 'field_subtitle'));
  }

  /**
   * Data provider for testUnknownEntityType().
   *
   * @return array<string, array{string, array<int, string>}>
   *   Method name and arguments with the field name first.
   */
  public static function dataProviderUnknownEntityType(): array {
    return [
      'delete' => ['delete', ['field_subtitle', 'entity_test']],
      'deleteInstance' => ['deleteInstance', ['field_subtitle', 'entity_test', 'entity_test']],
    ];
  }

  /**
   * Tests deleting a field instance from one bundle leaves other bundles.
   */
  public function testDeleteInstance(): void {
    $this->createBundle('bundle2');

    $this->createFieldFixture('entity_test', 'entity_test', 'field_subtitle', 'boolean');
    $this->createFieldFixture('entity_test', 'bundle2', 'field_subtitle', 'boolean');

    $this->fieldHelper->deleteInstance('entity_test', 'entity_test', 'field_subtitle');

    $deleted = FieldConfig::loadByName('entity_test', 'entity_test', 'field_subtitle');
    $this->assertNull($deleted);

    $remaining = FieldConfig::loadByName('entity_test', 'bundle2', 'field_subtitle');
    $this->assertNotNull($remaining);
    $this->assertEquals('bundle2', $remaining->getTargetBundle());
  }

  /**
   * Tests deleting a non-existent field instance produces a warning.
   */
  public function testDeleteInstanceNonExistent(): void {
    $this->fieldHelper->deleteInstance('entity_test', 'entity_test', 'field_nonexistent');

    $this->assertSame(['Field instance "field_nonexistent" not found on "entity_test.entity_test" - skipped.'], $this->messengerMessages('warning'));
  }

  /**
   * Registers a new bundle for the entity_test entity type.
   *
   * @param string $bundle
   *   The bundle machine name.
   */
  protected function createBundle(string $bundle): void {
    EntityTestHelper::createBundle($bundle);
  }

  /**
   * Returns the entity display repository service.
   *
   * @return \Drupal\Core\Entity\EntityDisplayRepositoryInterface
   *   The entity display repository.
   */
  protected function displayRepository(): EntityDisplayRepositoryInterface {
    return $this->container->get('entity_display.repository');
  }

}
