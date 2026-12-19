<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Traits;

use Drupal\Component\Gettext\PoItem;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\drupal_helpers\Report\Reporter;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Builds the collaborators that helper unit tests share.
 *
 * The translation stub returns the untranslated string and picks the English
 * plural form, so reported messages are plain strings that tests compare
 * exactly.
 */
trait HelperUnitTestTrait {

  /**
   * The entity type manager mock.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected MockObject $entityTypeManager;

  /**
   * The messenger mock.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected MockObject $messenger;

  /**
   * The reporter forwarding to the messenger mock.
   */
  protected Reporter $reporter;

  /**
   * The translation stub.
   *
   * @var \Drupal\Core\StringTranslation\TranslationInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected MockObject $translation;

  /**
   * Create the entity type manager, messenger, reporter and translation mocks.
   */
  protected function setUpHelperMocks(): void {
    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->messenger = $this->createMock(MessengerInterface::class);
    $this->reporter = new Reporter($this->createMock(LoggerChannelInterface::class), $this->messenger);

    $this->translation = $this->createMock(TranslationInterface::class);
    $this->translation->method('translateString')->willReturnCallback(fn($input): string => (string) $input->getUntranslatedString());

    // Older cores pick the plural form in PluralTranslatableMarkup and do not
    // declare selectPluralForm() on the interface.
    if ((new \ReflectionClass(TranslationInterface::class))->hasMethod('selectPluralForm')) {
      $this->translation->method('selectPluralForm')->willReturnCallback(fn($count, string $translation): string => explode(PoItem::DELIMITER, $translation)[(int) $count === 1 ? 0 : 1]);
    }
  }

  /**
   * Wire the entity type manager to return a fresh storage mock.
   *
   * @param string|null $entity_type
   *   The entity type ID the storage is requested for, or NULL to return the
   *   storage for any entity type.
   *
   * @return \Drupal\Core\Entity\EntityStorageInterface&\PHPUnit\Framework\MockObject\MockObject
   *   The storage mock to configure per test.
   */
  protected function mockStorage(?string $entity_type = NULL): MockObject {
    $storage = $this->createMock(EntityStorageInterface::class);
    $method = $this->entityTypeManager->method('getStorage');

    if ($entity_type !== NULL) {
      $method->with($entity_type);
    }

    $method->willReturn($storage);

    return $storage;
  }

  /**
   * Get the messages the reporter recorded, as status and message pairs.
   *
   * @return array<int, array{string, string}>
   *   Each recorded message as a status and message pair, in order.
   */
  protected function reportedMessages(): array {
    return array_map(fn(array $record): array => [$record['status'], $record['message']], $this->reporter->messages());
  }

}
