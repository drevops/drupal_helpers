<?php

declare(strict_types=1);

namespace Drupal\drupal_helpers\Helpers;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\DeletedFieldsRepositoryInterface;
use Drupal\Core\Field\FieldPurger;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\field\FieldConfigInterface;
use Drupal\field\FieldStorageConfigInterface;

/**
 * Field helpers for deploy hooks.
 *
 * Requires the core 'field' module.
 */
class Field extends HelperBase {

  /**
   * Maximum number of purge batches a single delete runs.
   */
  protected int $purgeBatchLimit = 10000;

  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    Reporter $reporter,
    protected DeletedFieldsRepositoryInterface $deletedFieldsRepository,
    protected Display $display,
    protected FieldPurger $fieldPurger,
  ) {
    parent::__construct($entity_type_manager, $reporter);
  }

  /**
   * {@inheritdoc}
   */
  public function requiredModules(): array {
    return ['field'];
  }

  /**
   * Create a field storage and instance on a bundle from a settings array.
   *
   * The field type's default widget and formatter are applied to the default
   * form and view displays unless a 'widget' or 'formatter' setting overrides
   * them. An instance that already exists is returned unchanged when its type
   * matches the 'type' setting.
   *
   * @code
   * Helper::field()->create('node', 'article', 'field_subtitle', [
   *   'type' => 'string',
   *   'label' => 'Subtitle',
   * ]);
   * @endcode
   *
   * @param string $entity_type
   *   Entity type ID.
   * @param string $bundle
   *   Bundle machine name.
   * @param string $field_name
   *   Machine name of the field.
   * @param array $settings
   *   Field settings. Storage keys: 'type' (required), 'cardinality',
   *   'storage_settings'. Instance keys: 'label' (defaults to a humanized field
   *   name), 'description', 'required', 'settings', 'default_value'. Display
   *   keys: 'widget', 'formatter' (component options; omit for type defaults).
   *
   * @return \Drupal\field\FieldConfigInterface
   *   The created field instance, or the existing one when it already exists.
   *
   * @throws \InvalidArgumentException
   *   When the entity type does not exist, the 'type' setting is missing, or
   *   the type conflicts with an existing field instance or storage.
   */
  public function create(string $entity_type, string $bundle, string $field_name, array $settings): FieldConfigInterface {
    $this->assertEntityType($entity_type);

    if (!isset($settings['type'])) {
      throw new \InvalidArgumentException(sprintf('The "type" setting is required to create field "%s".', $field_name));
    }

    $field_config_storage = $this->entityTypeManager->getStorage('field_config');

    /** @var \Drupal\field\FieldConfigInterface|null $instance */
    $instance = $field_config_storage->load($entity_type . '.' . $bundle . '.' . $field_name);

    if ($instance instanceof FieldConfigInterface) {
      if ($instance->getType() !== $settings['type']) {
        throw new \InvalidArgumentException(sprintf('Field "%s" already exists on "%s.%s" with type "%s" and cannot be created as "%s".', $field_name, $entity_type, $bundle, $instance->getType(), $settings['type']));
      }

      $this->reporter->skipped($this->t('Field "@field" already exists on "@entity_type.@bundle" - skipped.', [
        '@field' => $field_name,
        '@entity_type' => $entity_type,
        '@bundle' => $bundle,
      ]));

      return $instance;
    }

    $this->ensureStorage($entity_type, $field_name, $settings);
    $instance = $this->createInstance($entity_type, $bundle, $field_name, $settings);
    $this->setDisplayDefaults($entity_type, $bundle, $field_name, $settings);

    $this->reporter->created($this->t('Created field "@field" on "@entity_type.@bundle".', [
      '@field' => $field_name,
      '@entity_type' => $entity_type,
      '@bundle' => $bundle,
    ]));

    return $instance;
  }

  /**
   * Attach an existing field storage to one or more additional bundles.
   *
   * Each bundle gets a field instance on the shared storage, and the field
   * type's default widget and formatter are set on its displays. Bundles that
   * already have the instance are skipped. A missing field storage is skipped
   * with a warning.
   *
   * @code
   * Helper::field()->attachToBundles('node', ['page', 'landing'], 'field_subtitle');
   * @endcode
   *
   * @param string $entity_type
   *   Entity type ID the storage belongs to.
   * @param string[] $bundles
   *   Bundle machine names to attach the field to.
   * @param string $field_name
   *   Machine name of an existing field storage.
   *
   * @return \Drupal\field\FieldConfigInterface[]
   *   The field instances keyed by bundle, or an empty array when the field
   *   storage does not exist.
   *
   * @throws \InvalidArgumentException
   *   When the entity type does not exist.
   */
  public function attachToBundles(string $entity_type, array $bundles, string $field_name): array {
    $this->assertEntityType($entity_type);

    /** @var \Drupal\field\FieldStorageConfigInterface|null $field_storage */
    $field_storage = $this->entityTypeManager->getStorage('field_storage_config')->load($entity_type . '.' . $field_name);

    if (!$field_storage instanceof FieldStorageConfigInterface) {
      $this->reporter->skipped($this->t('Field storage "@entity_type.@field" not found - skipped.', [
        '@entity_type' => $entity_type,
        '@field' => $field_name,
      ]), severity: Reporter::SEVERITY_WARNING);

      return [];
    }

    $instances = [];

    foreach ($bundles as $bundle) {
      $instances[$bundle] = $this->create($entity_type, $bundle, $field_name, ['type' => $field_storage->getType()]);
    }

    return $instances;
  }

  /**
   * Delete a field from every bundle of an entity type and purge its data.
   *
   * @code
   * Helper::field()->delete('node', 'field_subtitle');
   * @endcode
   *
   * @param string $entity_type
   *   Entity type ID whose field storage to delete.
   * @param string $field_name
   *   Machine name of the field.
   *
   * @throws \InvalidArgumentException
   *   When the entity type does not exist.
   */
  public function delete(string $entity_type, string $field_name): void {
    $this->assertEntityType($entity_type);

    /** @var \Drupal\field\FieldStorageConfigInterface|null $field_storage */
    $field_storage = $this->entityTypeManager->getStorage('field_storage_config')->load($entity_type . '.' . $field_name);

    if (!$field_storage instanceof FieldStorageConfigInterface) {
      $this->reporter->skipped($this->t('Field storage "@entity_type.@field" not found - skipped.', [
        '@entity_type' => $entity_type,
        '@field' => $field_name,
      ]), severity: Reporter::SEVERITY_WARNING);

      return;
    }

    // Deleting the storage cascades to every field instance through the config
    // dependency system (ConfigEntityBase::preDelete).
    $field_storage->delete();
    $this->purge();

    $this->reporter->deleted($this->t('Deleted field storage "@entity_type.@field" and purged data.', [
      '@entity_type' => $entity_type,
      '@field' => $field_name,
    ]));
  }

  /**
   * Delete a field instance from a specific entity bundle.
   *
   * @code
   * Helper::field()->deleteInstance('node', 'article', 'field_subtitle');
   * @endcode
   *
   * @param string $entity_type
   *   Entity type ID.
   * @param string $bundle
   *   Bundle machine name.
   * @param string $field_name
   *   Machine name of the field.
   *
   * @throws \InvalidArgumentException
   *   When the entity type does not exist.
   */
  public function deleteInstance(string $entity_type, string $bundle, string $field_name): void {
    $this->assertEntityType($entity_type);

    $field_config_storage = $this->entityTypeManager->getStorage('field_config');
    $id = $entity_type . '.' . $bundle . '.' . $field_name;

    /** @var \Drupal\field\FieldConfigInterface|null $field_config */
    $field_config = $field_config_storage->load($id);

    if ($field_config === NULL) {
      $this->reporter->skipped($this->t('Field instance "@field" not found on "@entity_type.@bundle" - skipped.', [
        '@field' => $field_name,
        '@entity_type' => $entity_type,
        '@bundle' => $bundle,
      ]), severity: Reporter::SEVERITY_WARNING);

      return;
    }

    $field_config->delete();
    $this->purge();

    $this->reporter->deleted($this->t('Deleted field instance "@field" from "@entity_type.@bundle".', [
      '@field' => $field_name,
      '@entity_type' => $entity_type,
      '@bundle' => $bundle,
    ]));
  }

  /**
   * Load the field storage, creating it from the settings when absent.
   *
   * @param string $entity_type
   *   Entity type ID.
   * @param string $field_name
   *   Machine name of the field.
   * @param array $settings
   *   Field settings; 'type' is required, 'cardinality' and 'storage_settings'
   *   are optional storage-level keys.
   *
   * @return \Drupal\field\FieldStorageConfigInterface
   *   The existing or newly created field storage.
   *
   * @throws \InvalidArgumentException
   *   When an existing storage has a field type different from the
   *   requested one.
   */
  protected function ensureStorage(string $entity_type, string $field_name, array $settings): FieldStorageConfigInterface {
    $field_storage_config_storage = $this->entityTypeManager->getStorage('field_storage_config');

    /** @var \Drupal\field\FieldStorageConfigInterface|null $field_storage */
    $field_storage = $field_storage_config_storage->load($entity_type . '.' . $field_name);

    if ($field_storage instanceof FieldStorageConfigInterface) {
      // A storage's type is immutable and shared across every bundle. A
      // different requested type cannot apply and would be ignored silently.
      if ($field_storage->getType() !== $settings['type']) {
        throw new \InvalidArgumentException(sprintf('Field storage "%s.%s" already exists with type "%s" and cannot be created as "%s".', $entity_type, $field_name, $field_storage->getType(), $settings['type']));
      }

      return $field_storage;
    }

    $values = [
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'type' => $settings['type'],
    ];

    if (isset($settings['cardinality'])) {
      $values['cardinality'] = $settings['cardinality'];
    }

    if (isset($settings['storage_settings'])) {
      $values['settings'] = $settings['storage_settings'];
    }

    /** @var \Drupal\field\FieldStorageConfigInterface $field_storage */
    $field_storage = $field_storage_config_storage->create($values);
    $field_storage->save();

    return $field_storage;
  }

  /**
   * Create and save a field instance on a bundle from the settings.
   *
   * @param string $entity_type
   *   Entity type ID.
   * @param string $bundle
   *   Bundle machine name.
   * @param string $field_name
   *   Machine name of the field.
   * @param array $settings
   *   Field settings; the instance-level keys 'label', 'description',
   *   'required', 'settings' and 'default_value' are used when present.
   *
   * @return \Drupal\field\FieldConfigInterface
   *   The saved field instance.
   */
  protected function createInstance(string $entity_type, string $bundle, string $field_name, array $settings): FieldConfigInterface {
    $values = [
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'bundle' => $bundle,
      'label' => $settings['label'] ?? $this->humanize($field_name),
    ];

    foreach (['description', 'required', 'settings', 'default_value'] as $key) {
      if (isset($settings[$key])) {
        $values[$key] = $settings[$key];
      }
    }

    /** @var \Drupal\field\FieldConfigInterface $instance */
    $instance = $this->entityTypeManager->getStorage('field_config')->create($values);
    $instance->save();

    return $instance;
  }

  /**
   * Wire the field onto the default form and view displays.
   *
   * An empty component options array lets core fill in the field type's default
   * widget and formatter; a 'widget' or 'formatter' setting overrides them.
   *
   * @param string $entity_type
   *   Entity type ID.
   * @param string $bundle
   *   Bundle machine name.
   * @param string $field_name
   *   Machine name of the field.
   * @param array $settings
   *   Field settings; the optional 'widget' and 'formatter' keys are passed as
   *   component options to the form and view displays respectively.
   */
  protected function setDisplayDefaults(string $entity_type, string $bundle, string $field_name, array $settings): void {
    $this->display->setFormComponent($entity_type, $bundle, 'default', $field_name, $settings['widget'] ?? []);
    $this->display->setViewComponent($entity_type, $bundle, 'default', $field_name, $settings['formatter'] ?? []);
  }

  /**
   * Assert that an entity type is defined.
   *
   * A field name passed in the entity type position fails here instead of
   * loading a config ID that matches nothing.
   *
   * @param string $entity_type
   *   Entity type ID.
   *
   * @throws \InvalidArgumentException
   *   When the entity type does not exist.
   */
  protected function assertEntityType(string $entity_type): void {
    if (!$this->entityTypeManager->hasDefinition($entity_type)) {
      throw new \InvalidArgumentException(sprintf('Entity type "%s" does not exist.', $entity_type));
    }
  }

  /**
   * Build a human-readable label from a field machine name.
   *
   * @param string $field_name
   *   Machine name of the field, e.g. 'field_subtitle'.
   *
   * @return string
   *   A humanized label, e.g. 'Subtitle'.
   */
  protected function humanize(string $field_name): string {
    $label = preg_replace('/^field_/', '', $field_name);

    return ucfirst(str_replace('_', ' ', (string) $label));
  }

  /**
   * Purge all field data left behind by a delete.
   *
   * Deleting a field storage or instance only marks its data for removal, and
   * 1 purge batch leaves records behind when a field holds more than 1 batch.
   * The loop purges until the deleted-fields repository is empty, or stops
   * after $purgeBatchLimit batches and leaves the rest to the field cron purge.
   */
  protected function purge(): void {
    $batches = 0;

    do {
      if ($batches >= $this->purgeBatchLimit) {
        $this->reporter->skipped($this->t('Stopped purging deleted field data after @count batches; cron purges the rest.', [
          '@count' => $batches,
        ]), severity: Reporter::SEVERITY_WARNING);

        return;
      }

      $this->fieldPurger->purgeBatch($this->batchSize);
      $batches++;
    } while ($this->hasPendingPurge());
  }

  /**
   * Check whether any deleted field data is still awaiting purge.
   *
   * @return bool
   *   TRUE when deleted field or field storage definitions remain.
   */
  protected function hasPendingPurge(): bool {
    return $this->deletedFieldsRepository->getFieldDefinitions() !== [] || $this->deletedFieldsRepository->getFieldStorageDefinitions() !== [];
  }

}
