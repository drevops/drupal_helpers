<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Unit;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\drupal_helpers\Traits\BatchTrait;
use Drupal\Tests\drupal_helpers\Traits\HelperUnitTestTrait;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests for BatchTrait.
 */
#[CoversTrait(BatchTrait::class)]
class BatchTraitTest extends TestCase {

  use HelperUnitTestTrait;

  /**
   * The test helper instance using BatchTrait.
   */
  protected BatchTraitTestHelper $helper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->setUpHelperMocks();
    $this->helper = new BatchTraitTestHelper($this->entityTypeManager, $this->reporter);
    $this->helper->setStringTranslation($this->translation);
  }

  /**
   * Tests non-sandbox mode with various item counts.
   *
   * @dataProvider dataProviderBatchNonSandbox
   */
  #[DataProvider('dataProviderBatchNonSandbox')]
  public function testBatchNonSandbox(array $items, int $expected_count): void {
    $processed = [];
    $callback = function ($item, array $context) use (&$processed): void {
      $processed[] = [
        'item' => $item,
        'index' => $context['index'],
        'total' => $context['total'],
      ];
    };

    $this->messenger->expects($this->once())->method('addStatus');

    $result = $this->helper->batch($items, $callback, 'things');

    $this->assertCount($expected_count, $processed);
    $this->assertSame(sprintf('Things: processed %d.', $expected_count), $result);

    foreach ($processed as $index => $entry) {
      $this->assertSame($index, $entry['index']);
      $this->assertSame($expected_count, $entry['total']);
      $this->assertSame($items[$index], $entry['item']);
    }
  }

  /**
   * Data provider for testBatchNonSandbox.
   */
  public static function dataProviderBatchNonSandbox(): array {
    return [
      '1 item' => [['a'], 1],
      '3 items' => [['a', 'b', 'c'], 3],
      '5 items' => [['x', 'y', 'z', 'w', 'v'], 5],
    ];
  }

  /**
   * Tests non-sandbox mode with empty items.
   */
  public function testBatchNonSandboxEmpty(): void {
    $this->messenger->expects($this->once())->method('addStatus');

    $result = $this->helper->batch([], function (): void {
    }, 'items');

    $this->assertSame('No items to process.', $result);
  }

  /**
   * Tests sandbox mode processes all items across multiple invocations.
   */
  public function testBatchSandbox(): void {
    $items = range(1, 120);
    /** @var array<string, mixed> $sandbox */
    $sandbox = [];
    $this->helper->setSandbox($sandbox);
    $this->helper->setBatchSize(50);

    $processed = [];
    $callback = function ($item, array $context) use (&$processed): void {
      $processed[] = $item;
    };

    $result = $this->invocation($sandbox, fn(): ?string => $this->helper->batch($items, $callback, 'records'));
    $this->assertNull($result);
    $this->assertCount(50, $processed);

    $result = $this->invocation($sandbox, fn(): ?string => $this->helper->batch($items, $callback, 'records'));
    $this->assertNull($result);
    /** @phpstan-ignore method.impossibleType */
    $this->assertCount(100, $processed);

    $this->messenger->expects($this->once())->method('addStatus');
    $result = $this->invocation($sandbox, fn(): ?string => $this->helper->batch($items, $callback, 'records'));
    $this->assertSame('Records: processed 120.', $result);

    /** @phpstan-ignore method.impossibleType */
    $this->assertSame($items, $processed);
    $this->assertArrayNotHasKey('items', $sandbox['_drupal_helpers_batches'][0]);
  }

  /**
   * Tests sandbox progress tracking.
   */
  public function testBatchSandboxProgress(): void {
    $items = range(1, 120);
    /** @var array<string, mixed> $sandbox */
    $sandbox = [];
    $this->helper->setSandbox($sandbox);
    $this->helper->setBatchSize(50);

    $callback = function (): void {
    };

    $this->invocation($sandbox, fn(): ?string => $this->helper->batch($items, $callback, 'items'));
    $this->assertEqualsWithDelta(50 / 120, $sandbox['#finished'], 0.001);

    $this->invocation($sandbox, fn(): ?string => $this->helper->batch($items, $callback, 'items'));
    $this->assertEqualsWithDelta(100 / 120, $sandbox['#finished'], 0.001);

    $this->invocation($sandbox, fn(): ?string => $this->helper->batch($items, $callback, 'items'));
    $this->assertSame(1.0, $sandbox['#finished']);
  }

  /**
   * Tests sandbox mode with empty items returns immediate completion.
   */
  public function testBatchSandboxEmpty(): void {
    /** @var array<string, mixed> $sandbox */
    $sandbox = [];
    $this->helper->setSandbox($sandbox);

    $this->messenger->expects($this->once())->method('addStatus');

    $result = $this->helper->batch([], function (): void {
    }, 'items');

    $this->assertSame('No items to process.', $result);
    $this->assertSame(1.0, $sandbox['#finished']);
    $this->assertSame(0, $sandbox['_drupal_helpers_batches'][0]['total']);
    $this->assertArrayNotHasKey('items', $sandbox['_drupal_helpers_batches'][0]);
  }

  /**
   * Tests that a batch size below 1 processes 1 item per invocation.
   *
   * @dataProvider dataProviderBatchSizeClamped
   */
  #[DataProvider('dataProviderBatchSizeClamped')]
  public function testBatchSizeClamped(int $batch_size): void {
    /** @var array<string, mixed> $sandbox */
    $sandbox = [];
    $this->helper->setSandbox($sandbox);
    $this->helper->setBatchSize($batch_size);

    $processed = new BatchTraitTestRecorder();
    $callback = function ($item) use ($processed): void {
      $processed->add($item);
    };

    $this->invocation($sandbox, fn(): ?string => $this->helper->batch(['a', 'b'], $callback));
    $this->assertSame(['a'], $processed->items());
    $this->assertSame(0.5, $sandbox['#finished']);

    $result = $this->invocation($sandbox, fn(): ?string => $this->helper->batch(['a', 'b'], $callback));
    $this->assertSame(['a', 'b'], $processed->items());
    $this->assertSame('Items: processed 2.', $result);
  }

  /**
   * Data provider for testBatchSizeClamped.
   */
  public static function dataProviderBatchSizeClamped(): array {
    return [
      'zero' => [0],
      'negative' => [-5],
    ];
  }

  /**
   * Tests callback context has correct keys and results accumulate.
   */
  public function testBatchCallbackContext(): void {
    $items = ['a', 'b', 'c'];
    $captured_contexts = [];

    $callback = function (string $item, array $context) use (&$captured_contexts): void {
      $this->assertArrayHasKey('index', $context);
      $this->assertArrayHasKey('total', $context);
      $this->assertArrayHasKey('results', $context);

      $context['results'][] = $item . '_done';
      $captured_contexts[] = $context;
    };

    $this->helper->batch($items, $callback, 'items');

    $this->assertCount(3, $captured_contexts);
    $this->assertSame(['a_done', 'b_done', 'c_done'], $captured_contexts[2]['results']);
    $this->assertSame(['a_done', 'b_done', 'c_done'], $this->helper->getBatchResults());
  }

  /**
   * Tests that a batch run inside a callback keeps the outer results intact.
   */
  public function testBatchNestedKeepsOuterResults(): void {
    $this->helper->batch(['a', 'b'], function (string $item, array $context): void {
      $context['results'][] = $item;

      $this->helper->batch(['inner'], function (string $inner, array $inner_context): void {
        $inner_context['results'][] = $inner;
      }, 'inner items');
    }, 'items');

    $this->assertSame(['a', 'b'], $this->helper->getBatchResults());
  }

  /**
   * Tests that results accumulate across sandbox invocations.
   */
  public function testBatchResultsAccumulateAcrossInvocations(): void {
    /** @var array<string, mixed> $sandbox */
    $sandbox = [];
    $this->helper->setSandbox($sandbox);
    $this->helper->setBatchSize(2);

    $callback = function (string $item, array $context): void {
      $context['results'][$item] = TRUE;
    };

    $this->invocation($sandbox, fn(): ?string => $this->helper->batch(['a', 'b', 'c'], $callback));
    $this->assertSame(['a' => TRUE, 'b' => TRUE], $this->helper->getBatchResults());

    $this->invocation($sandbox, fn(): ?string => $this->helper->batch(['a', 'b', 'c'], $callback));
    $this->assertSame(['a' => TRUE, 'b' => TRUE, 'c' => TRUE], $this->helper->getBatchResults());
    $this->assertSame(['a' => TRUE, 'b' => TRUE, 'c' => TRUE], $sandbox['_drupal_helpers_batches'][0]['results']);
  }

  /**
   * Tests that 2 batched calls in 1 hook run in order and share progress.
   */
  public function testBatchSandboxSequentialCalls(): void {
    /** @var array<string, mixed> $sandbox */
    $sandbox = [];
    $this->helper->setSandbox($sandbox);
    $this->helper->setBatchSize(2);

    $processed = new BatchTraitTestRecorder();
    $callback = function ($item) use ($processed): void {
      $processed->add($item);
    };

    $statuses = [];
    $this->messenger->method('addStatus')->willReturnCallback(function ($message) use (&$statuses): MessengerInterface {
      $statuses[] = (string) $message;

      return $this->messenger;
    });

    $hook = function () use ($callback): array {
      return [
        $this->helper->batch([1, 2, 3], $callback, 'numbers'),
        $this->helper->batch(['x', 'y', 'z', 'w'], $callback, 'letters'),
      ];
    };

    $this->assertSame([NULL, NULL], $this->invocation($sandbox, $hook));
    $this->assertSame([1, 2], $processed->items());
    $this->assertEqualsWithDelta(1 / 3, $sandbox['#finished'], 0.001);

    $this->assertSame(['Numbers: processed 3.', NULL], $this->invocation($sandbox, $hook));
    $this->assertSame([1, 2, 3, 'x', 'y'], $processed->items());
    $this->assertSame(0.75, $sandbox['#finished']);

    $this->assertSame(['Numbers: processed 3.', 'Letters: processed 4.'], $this->invocation($sandbox, $hook));
    $this->assertSame([1, 2, 3, 'x', 'y', 'z', 'w'], $processed->items());
    $this->assertSame(1.0, $sandbox['#finished']);

    $this->assertSame(['Numbers: processed 3.', 'Letters: processed 4.'], $statuses);
    $this->assertSame(7, $this->reporter->count(Reporter::PROCESSED));
  }

  /**
   * Tests that a later call waits while an earlier call has items left.
   */
  public function testBatchSandboxLaterCallWaits(): void {
    /** @var array<string, mixed> $sandbox */
    $sandbox = [];
    $this->helper->setSandbox($sandbox);
    $this->helper->setBatchSize(1);

    $second = new BatchTraitTestRecorder();
    $hook = function () use ($second): array {
      return [
        $this->helper->batch(['a', 'b'], function (): void {
        }, 'first'),
        $this->helper->batch(['c'], function ($item) use ($second): void {
          $second->add($item);
        }, 'second'),
      ];
    };

    $this->assertSame([NULL, NULL], $this->invocation($sandbox, $hook));
    $this->assertSame([], $second->items());
    $this->assertArrayNotHasKey(1, $sandbox['_drupal_helpers_batches']);
    $this->assertSame(0.25, $sandbox['#finished']);

    $this->assertSame(['First: processed 2.', 'Second: processed 1.'], $this->invocation($sandbox, $hook));
    $this->assertSame(['c'], $second->items());
    $this->assertSame(1.0, $sandbox['#finished']);
  }

  /**
   * Tests that a finished call returns its message without reporting again.
   */
  public function testBatchSandboxFinishedCallDoesNotReportAgain(): void {
    /** @var array<string, mixed> $sandbox */
    $sandbox = [];
    $this->helper->setSandbox($sandbox);
    $this->helper->setBatchSize(5);

    $calls = 0;
    $callback = function () use (&$calls): void {
      $calls++;
    };

    $this->messenger->expects($this->exactly(2))->method('addStatus');

    $hook = fn(): array => [$this->helper->batch(['a'], $callback, 'first'), $this->helper->batch(range(1, 6), $callback, 'second')];

    $this->assertSame(['First: processed 1.', NULL], $this->invocation($sandbox, $hook));
    $this->assertSame(['First: processed 1.', 'Second: processed 6.'], $this->invocation($sandbox, $hook));
    $this->assertSame(7, $calls);
    $this->assertSame(7, $this->reporter->count(Reporter::PROCESSED));
    $this->assertCount(2, $this->reporter->messages());
  }

  /**
   * Tests that a call made without '#finished' starts from the first slot.
   */
  public function testBatchSandboxCursorResetsWithoutFinished(): void {
    /** @var array<string, mixed> $sandbox */
    $sandbox = [];
    $this->helper->setSandbox($sandbox);
    $this->helper->setBatchSize(1);

    $this->helper->batch(['a', 'b'], function (): void {
    }, 'first');
    $this->assertSame(1, $sandbox['_drupal_helpers_cursor']);

    $this->helper->batch(['c'], function (): void {
    }, 'second');
    $this->assertSame(2, $sandbox['_drupal_helpers_cursor']);

    unset($sandbox['#finished']);
    $this->helper->batch(['a', 'b'], function (): void {
    }, 'first');
    $this->assertSame(1, $sandbox['_drupal_helpers_cursor']);
    $this->assertSame(2, $sandbox['_drupal_helpers_batches'][0]['current']);
  }

  /**
   * Tests batchNeedsItems() for each state of the next batched call.
   */
  public function testBatchNeedsItems(): void {
    $this->assertTrue($this->helper->doBatchNeedsItems());

    /** @var array<string, mixed> $sandbox */
    $sandbox = [];
    $this->helper->setSandbox($sandbox);
    $this->helper->setBatchSize(1);
    $this->assertTrue($this->helper->doBatchNeedsItems(), 'The first call of a new sandbox needs items.');

    $callback = function (): void {
    };

    $this->helper->batch(['a', 'b'], $callback);
    $this->assertFalse($this->helper->doBatchNeedsItems(), 'The second call waits for the first.');

    $this->helper->batch(['c'], $callback);
    $this->endInvocation($sandbox);
    $this->assertFalse($this->helper->doBatchNeedsItems(), 'The first call has started.');

    $this->helper->batch(['a', 'b'], $callback);
    $this->assertTrue($this->helper->doBatchNeedsItems(), 'The second call starts once the first has finished.');

    $this->helper->batch(['c'], $callback);
    $this->endInvocation($sandbox);
    $this->assertFalse($this->helper->doBatchNeedsItems(), 'The first call has finished.');
  }

  /**
   * Tests batchEntity in non-sandbox mode.
   */
  public function testBatchEntityNonSandbox(): void {
    $entity1 = $this->createMock(EntityInterface::class);
    $entity2 = $this->createMock(EntityInterface::class);

    $storage = $this->mockStorage();
    $storage->method('load')->willReturnMap([
      [1, $entity1],
      [2, $entity2],
    ]);
    $storage->method('getQuery')->willReturn($this->mockQuery('node', [1, 2]));

    $this->entityTypeManager->method('getDefinition')->willReturn($this->createMock(EntityTypeInterface::class));

    $processed_entities = [];
    $callback = function ($entity, array $context) use (&$processed_entities): void {
      $processed_entities[] = $entity;
    };

    $result = $this->helper->batchEntity('node', NULL, $callback);

    $this->assertSame('Node entities: processed 2.', $result);
    $this->assertSame([$entity1, $entity2], $processed_entities);
  }

  /**
   * Tests batchEntity in sandbox mode runs the query once.
   */
  public function testBatchEntitySandbox(): void {
    $ids = range(1, 125);

    $load_map = [];
    foreach ($ids as $id) {
      $load_map[] = [$id, $this->createMock(EntityInterface::class)];
    }

    $query = $this->mockQuery('node', $ids);

    $storage = $this->mockStorage();
    $storage->method('load')->willReturnMap($load_map);
    $storage->method('getQuery')->willReturn($query);

    $this->entityTypeManager->method('getDefinition')->willReturn($this->createMock(EntityTypeInterface::class));

    /** @var array<string, mixed> $sandbox */
    $sandbox = [];
    $this->helper->setSandbox($sandbox);
    $this->helper->setBatchSize(50);

    $processed_entities = [];
    $callback = function ($entity, array $context) use (&$processed_entities): void {
      $processed_entities[] = $entity;
    };

    $result = NULL;
    $iterations = 0;
    while ($result === NULL && $iterations < 10) {
      $result = $this->invocation($sandbox, fn(): ?string => $this->helper->batchEntity('node', NULL, $callback));
      $iterations++;
    }

    $this->assertSame('Node entities: processed 125.', $result);
    $this->assertCount(125, $processed_entities);
    $this->assertSame(3, $iterations);
  }

  /**
   * Tests that a waiting entity query runs only when its call starts.
   */
  public function testBatchEntityQueryWaitingSkipsQuery(): void {
    $log = [];

    $node_query = $this->createMock(QueryInterface::class);
    $node_query->method('getEntityTypeId')->willReturn('node');
    $node_query->expects($this->once())->method('execute')->willReturnCallback(function () use (&$log): array {
      $log[] = 'node query';

      return [1, 2, 3];
    });

    $user_query = $this->createMock(QueryInterface::class);
    $user_query->method('getEntityTypeId')->willReturn('user');
    $user_query->expects($this->once())->method('execute')->willReturnCallback(function () use (&$log): array {
      $log[] = 'user query';

      return [7];
    });

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturnCallback(fn($id): EntityInterface => $this->createMock(EntityInterface::class));
    $this->entityTypeManager->method('getStorage')->willReturn($storage);

    /** @var array<string, mixed> $sandbox */
    $sandbox = [];
    $this->helper->setSandbox($sandbox);
    $this->helper->setBatchSize(2);

    $hook = function () use (&$log, $node_query, $user_query): array {
      $log[] = 'invocation';

      return [
        $this->helper->doBatchEntityQuery($node_query, function (): void {
        }),
        $this->helper->doBatchEntityQuery($user_query, function (): void {
        }),
      ];
    };

    $this->assertSame([NULL, NULL], $this->invocation($sandbox, $hook));
    $this->assertSame(['Node entities: processed 3.', 'User entities: processed 1.'], $this->invocation($sandbox, $hook));
    $this->assertSame(['Node entities: processed 3.', 'User entities: processed 1.'], $this->invocation($sandbox, $hook));
    $this->assertSame(['invocation', 'node query', 'invocation', 'user query', 'invocation'], $log);
  }

  /**
   * Tests batchEntity counts entities that no longer load as skipped.
   */
  public function testBatchEntitySkipsMissing(): void {
    $entity1 = $this->createMock(EntityInterface::class);

    $storage = $this->mockStorage();
    $storage->method('load')->willReturnMap([
      [1, $entity1],
      [2, NULL],
      [3, NULL],
    ]);
    $storage->method('getQuery')->willReturn($this->mockQuery('node', [1, 2, 3]));

    $this->entityTypeManager->method('getDefinition')->willReturn($this->createMock(EntityTypeInterface::class));

    $processed_entities = [];
    $callback = function ($entity, array $context) use (&$processed_entities): void {
      $processed_entities[] = $entity;
    };

    $result = $this->helper->batchEntity('node', NULL, $callback);

    $this->assertSame('Node entities: processed 1, skipped 2.', $result);
    $this->assertSame([$entity1], $processed_entities);
    $this->assertSame([[Reporter::PROCESSED, 'Node entities: processed 1, skipped 2.'], [Reporter::SKIPPED, 'Node entities: skipped 2.']], $this->reportedMessages());
    $this->assertSame(1, $this->reporter->count(Reporter::PROCESSED));
    $this->assertSame(2, $this->reporter->count(Reporter::SKIPPED));
  }

  /**
   * Tests batchEntity counts skipped entities across sandbox invocations.
   */
  public function testBatchEntitySkipsMissingSandbox(): void {
    $storage = $this->mockStorage();
    $storage->method('load')->willReturnCallback(fn($id): ?EntityInterface => $id % 2 === 0 ? NULL : $this->createMock(EntityInterface::class));
    $storage->method('getQuery')->willReturn($this->mockQuery('node', [1, 2, 3, 4, 5]));

    $this->entityTypeManager->method('getDefinition')->willReturn($this->createMock(EntityTypeInterface::class));

    /** @var array<string, mixed> $sandbox */
    $sandbox = [];
    $this->helper->setSandbox($sandbox);
    $this->helper->setBatchSize(2);

    $callback = function (): void {
    };

    $this->assertNull($this->invocation($sandbox, fn(): ?string => $this->helper->batchEntity('node', NULL, $callback)));
    $this->assertNull($this->invocation($sandbox, fn(): ?string => $this->helper->batchEntity('node', NULL, $callback)));
    $this->assertSame('Node entities: processed 3, skipped 2.', $this->invocation($sandbox, fn(): ?string => $this->helper->batchEntity('node', NULL, $callback)));
    $this->assertSame(2, $sandbox['_drupal_helpers_batches'][0]['skipped']);
  }

  /**
   * Tests the completion message and records for each outcome mix.
   *
   * @dataProvider dataProviderBatchFinishMessages
   */
  #[DataProvider('dataProviderBatchFinishMessages')]
  public function testBatchFinishMessages(array $items, string $expected_message, array $expected_records): void {
    $marker = $this->helper->skippedMarker();

    $result = $this->helper->batch($items, function (string $item) use ($marker): ?string {
      if ($item === 'bad') {
        throw new \RuntimeException('boom');
      }

      return $item === 'skip' ? $marker : NULL;
    }, 'items', TRUE);

    $this->assertSame($expected_message, $result);
    $this->assertSame($expected_records, $this->reportedMessages());
  }

  /**
   * Data provider for testBatchFinishMessages.
   */
  public static function dataProviderBatchFinishMessages(): array {
    return [
      'all processed' => [
        ['ok', 'ok'],
        'Items: processed 2.',
        [[Reporter::PROCESSED, 'Items: processed 2.']],
      ],
      'failed' => [
        ['ok', 'bad'],
        'Items: processed 2, failed 1.',
        [[Reporter::PROCESSED, 'Items: processed 2, failed 1.'], [Reporter::FAILED, '1 failed - bad: boom']],
      ],
      'skipped' => [
        ['ok', 'skip', 'skip'],
        'Items: processed 1, skipped 2.',
        [[Reporter::PROCESSED, 'Items: processed 1, skipped 2.'], [Reporter::SKIPPED, 'Items: skipped 2.']],
      ],
      'failed and skipped' => [
        ['ok', 'skip', 'bad'],
        'Items: processed 2, failed 1, skipped 1.',
        [[Reporter::PROCESSED, 'Items: processed 2, failed 1, skipped 1.'], [Reporter::SKIPPED, 'Items: skipped 1.'], [Reporter::FAILED, '1 failed - bad: boom']],
      ],
      'all skipped' => [
        ['skip'],
        'Items: processed 0, skipped 1.',
        [[Reporter::SKIPPED, 'Items: skipped 1.']],
      ],
    ];
  }

  /**
   * Tests that a NULL status surfaces the completion message uncounted.
   */
  public function testBatchNullStatus(): void {
    $this->messenger->expects($this->once())->method('addStatus')->with('Items: processed 2.');

    $result = $this->helper->batch(['a', 'b'], function (): void {
    }, status: NULL);

    $this->assertSame('Items: processed 2.', $result);
    $this->assertSame([], $this->reporter->messages());
  }

  /**
   * Tests continue-on-error records failures and keeps processing (no sandbox).
   */
  public function testBatchContinueOnErrorNonSandbox(): void {
    $items = ['ok1', 'bad', 'ok2'];
    $processed = [];

    $callback = function (string $item) use (&$processed): void {
      if ($item === 'bad') {
        throw new \RuntimeException('boom');
      }
      $processed[] = $item;
    };

    $warnings = [];
    $this->messenger->expects($this->once())->method('addStatus');
    $this->messenger->method('addWarning')->willReturnCallback(function ($message) use (&$warnings): MessengerInterface {
      $warnings[] = (string) $message;

      return $this->messenger;
    });

    $result = $this->helper->batch($items, $callback, 'things', TRUE);

    $this->assertSame(['ok1', 'ok2'], $processed);
    $this->assertSame('Things: processed 3, failed 1.', $result);
    $this->assertSame(['1 failed - bad: boom'], $warnings);
  }

  /**
   * Tests continue-on-error with no failures yields the normal message.
   */
  public function testBatchContinueOnErrorNoFailures(): void {
    $this->messenger->expects($this->once())->method('addStatus');
    $this->messenger->expects($this->never())->method('addWarning');

    $result = $this->helper->batch(['a', 'b'], function (): void {
    }, 'items', TRUE);

    $this->assertSame('Items: processed 2.', $result);
  }

  /**
   * Tests a thrown error aborts the run when continue-on-error is off.
   */
  public function testBatchAbortsWithoutContinueOnError(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('boom');

    $this->helper->batch(['a'], function (): never {
      throw new \RuntimeException('boom');
    }, 'items');
  }

  /**
   * Tests sandbox continue-on-error accumulates failures across invocations.
   */
  public function testBatchContinueOnErrorSandbox(): void {
    $items = ['a', 'bad1', 'c', 'bad2', 'e'];
    /** @var array<string, mixed> $sandbox */
    $sandbox = [];
    $this->helper->setSandbox($sandbox);
    $this->helper->setBatchSize(2);

    $processed = [];
    $callback = function (string $item) use (&$processed): void {
      if (str_starts_with($item, 'bad')) {
        throw new \RuntimeException('fail ' . $item);
      }
      $processed[] = $item;
    };

    $this->messenger->expects($this->once())->method('addStatus');
    $this->messenger->expects($this->once())->method('addWarning');

    $result1 = $this->invocation($sandbox, fn(): ?string => $this->helper->batch($items, $callback, 'items', TRUE));
    $result2 = $this->invocation($sandbox, fn(): ?string => $this->helper->batch($items, $callback, 'items', TRUE));
    $result = $this->invocation($sandbox, fn(): ?string => $this->helper->batch($items, $callback, 'items', TRUE));

    $this->assertNull($result1);
    $this->assertNull($result2);
    $this->assertSame('Items: processed 5, failed 2.', $result);
    $this->assertSame(['a', 'c', 'e'], $processed);

    $errors = $sandbox['_drupal_helpers_batches'][0]['errors'];
    $this->assertSame([
      ['index' => 1, 'item' => 'bad1', 'message' => 'fail bad1'],
      ['index' => 3, 'item' => 'bad2', 'message' => 'fail bad2'],
    ], $errors);
  }

  /**
   * Tests the failure warning truncates the list and labels non-scalar items.
   */
  public function testBatchErrorSummaryTruncatesAndLabelsItems(): void {
    $items = array_fill(0, 12, ['some' => 'data']);

    $warnings = [];
    $this->messenger->method('addWarning')->willReturnCallback(function ($message) use (&$warnings): MessengerInterface {
      $warnings[] = (string) $message;

      return $this->messenger;
    });

    $result = $this->helper->batch($items, function (): never {
      throw new \RuntimeException('nope');
    }, 'rows', TRUE);

    $this->assertSame('Rows: processed 12, failed 12.', $result);
    $this->assertCount(1, $warnings);
    $this->assertStringStartsWith('12 failed - array: nope; ', $warnings[0]);
    $this->assertStringEndsWith(' (showing first 10 of 12)', $warnings[0]);
  }

  /**
   * Tests batchEntity applies the bundle key and conditions to the query.
   */
  public function testBatchEntityBundleAndConditions(): void {
    $entity1 = $this->createMock(EntityInterface::class);

    $captured = [];
    $query = $this->createMock(QueryInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('getEntityTypeId')->willReturn('node');
    $query->method('condition')->willReturnCallback(function (string $field, mixed $value) use (&$captured, $query): QueryInterface {
      $captured[$field] = $value;

      return $query;
    });
    $query->method('execute')->willReturn([1]);

    $storage = $this->mockStorage();
    $storage->method('load')->willReturn($entity1);
    $storage->method('getQuery')->willReturn($query);

    $definition = $this->createMock(EntityTypeInterface::class);
    $definition->method('getKey')->willReturn('type');
    $this->entityTypeManager->method('getDefinition')->willReturn($definition);

    $processed = [];
    $result = $this->helper->batchEntity('node', 'article', function ($entity) use (&$processed): void {
      $processed[] = $entity;
    }, ['status' => 1, 'field_x' => 'y']);

    $this->assertSame('Node entities: processed 1.', $result);
    $this->assertSame([$entity1], $processed);
    $this->assertSame(['type' => 'article', 'status' => 1, 'field_x' => 'y'], $captured);
  }

  /**
   * Tests batchEntity records per-item failures when tolerating errors.
   */
  public function testBatchEntityContinueOnError(): void {
    $entity1 = $this->createMock(EntityInterface::class);
    $entity2 = $this->createMock(EntityInterface::class);

    $storage = $this->mockStorage();
    $storage->method('load')->willReturnMap([[1, $entity1], [2, $entity2]]);
    $storage->method('getQuery')->willReturn($this->mockQuery('node', [1, 2]));

    $this->entityTypeManager->method('getDefinition')->willReturn($this->createMock(EntityTypeInterface::class));

    $this->messenger->expects($this->once())->method('addWarning');

    $result = $this->helper->batchEntity('node', NULL, function ($entity) use ($entity2): void {
      if ($entity === $entity2) {
        throw new \RuntimeException('cannot process');
      }
    }, [], TRUE);

    $this->assertSame('Node entities: processed 2, failed 1.', $result);
  }

  /**
   * Run 1 deploy hook invocation the way core and Drush do.
   *
   * @param array $sandbox
   *   The sandbox shared by the invocations (by reference).
   * @param callable $hook
   *   The hook body.
   *
   * @return mixed
   *   The hook return value.
   */
  protected function invocation(array &$sandbox, callable $hook): mixed {
    $this->endInvocation($sandbox);

    return $hook();
  }

  /**
   * Remove '#finished' from the sandbox, as a runner does between invocations.
   *
   * @param array $sandbox
   *   The sandbox (by reference).
   */
  protected function endInvocation(array &$sandbox): void {
    unset($sandbox['#finished']);
  }

  /**
   * Create an entity query mock returning the given IDs.
   *
   * @param string $entity_type
   *   The entity type ID of the query.
   * @param array $ids
   *   The IDs the query returns.
   *
   * @return \Drupal\Core\Entity\Query\QueryInterface&\PHPUnit\Framework\MockObject\MockObject
   *   The query mock.
   */
  protected function mockQuery(string $entity_type, array $ids): MockObject {
    $query = $this->createMock(QueryInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('getEntityTypeId')->willReturn($entity_type);
    $query->expects($this->once())->method('execute')->willReturn($ids);

    return $query;
  }

}

/**
 * Test helper class that uses BatchTrait.
 */
class BatchTraitTestHelper {

  use BatchTrait;
  use StringTranslationTrait;

  /**
   * Constructs a BatchTraitTestHelper.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected Reporter $reporter,
  ) {
  }

  /**
   * Exposes batchEntityQuery() for testing.
   *
   * @param \Drupal\Core\Entity\Query\QueryInterface $query
   *   The entity query.
   * @param callable $callback
   *   Callback receiving each loaded entity.
   *
   * @return string|null
   *   Status message when finished, or NULL while in progress.
   */
  public function doBatchEntityQuery(QueryInterface $query, callable $callback): ?string {
    return $this->batchEntityQuery($query, $callback);
  }

  /**
   * Exposes batchNeedsItems() for testing.
   *
   * @return bool
   *   TRUE when the next batch() call starts from the items it receives.
   */
  public function doBatchNeedsItems(): bool {
    return $this->batchNeedsItems();
  }

  /**
   * Get the results accumulator of the most recent batch() call.
   *
   * @return array
   *   The results.
   */
  public function getBatchResults(): array {
    return $this->batchResults;
  }

  /**
   * Get the callback return value that counts an item as skipped.
   *
   * @return string
   *   The marker value.
   */
  public function skippedMarker(): string {
    return self::BATCH_ITEM_SKIPPED;
  }

  /**
   * {@inheritdoc}
   */
  protected function getEntityTypeManager(): EntityTypeManagerInterface {
    return $this->entityTypeManager;
  }

  /**
   * {@inheritdoc}
   */
  protected function getReporter(): Reporter {
    return $this->reporter;
  }

}

/**
 * Records the items a batch callback receives.
 */
class BatchTraitTestRecorder {

  /**
   * The recorded items, in order.
   */
  protected array $items = [];

  /**
   * Record an item.
   *
   * @param mixed $item
   *   The item.
   */
  public function add(mixed $item): void {
    $this->items[] = $item;
  }

  /**
   * Get the recorded items.
   *
   * @return array
   *   The recorded items, in order.
   */
  public function items(): array {
    return $this->items;
  }

}
