<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Path\PathValidatorInterface;
use Drupal\Core\PathProcessor\OutboundPathProcessorInterface;
use Drupal\Core\Utility\UnroutedUrlAssembler;
use Drupal\drupal_helpers\Helpers\Redirect;
use Drupal\Tests\drupal_helpers\Traits\HelperUnitTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Unit tests for the Redirect helper service.
 */
#[CoversClass(Redirect::class)]
class RedirectHelperTest extends TestCase {

  use HelperUnitTestTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->setUpHelperMocks();
    $this->setUpUrlContainer();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::unsetContainer();

    parent::tearDown();
  }

  /**
   * Tests creating a new redirect with the default language.
   */
  public function testCreateNew(): void {
    $entity = $this->createMock(ContentEntityInterface::class);
    $storage = $this->mockStorage('redirect');
    $storage->method('loadByProperties')->willReturn([]);
    $storage->expects($this->once())->method('create')->with([
      'redirect_source' => ['path' => 'old-page'],
      'redirect_redirect' => ['uri' => 'internal:/new-page'],
      'status_code' => 301,
      'language' => 'und',
    ])->willReturn($entity);
    $entity->expects($this->once())->method('save');
    $this->messenger->expects($this->once())->method('addStatus');

    $result = $this->createRedirect()->create('old-page', '/new-page');

    $this->assertSame($entity, $result);
  }

  /**
   * Tests that creating an existing redirect short-circuits without saving.
   */
  public function testCreateSkipExisting(): void {
    $existing = $this->mockRedirect('old-page');
    $storage = $this->mockStorage('redirect');
    $storage->method('loadByProperties')->willReturn([$existing]);
    $storage->expects($this->never())->method('create');
    $this->messenger->expects($this->once())->method('addStatus');

    $result = $this->createRedirect()->create('old-page', '/new-page');

    $this->assertSame($existing, $result);
  }

  /**
   * Tests that the language is passed to the lookup and the created entity.
   */
  public function testCreateWithLanguage(): void {
    $entity = $this->createMock(ContentEntityInterface::class);
    $storage = $this->mockStorage('redirect');
    $storage->expects($this->once())->method('loadByProperties')->with([
      'redirect_source__path' => 'old-page',
      'language' => 'fr',
    ])->willReturn([]);
    $storage->expects($this->once())->method('create')->with([
      'redirect_source' => ['path' => 'old-page'],
      'redirect_redirect' => ['uri' => 'internal:/nouvelle'],
      'status_code' => 301,
      'language' => 'fr',
    ])->willReturn($entity);
    $entity->expects($this->once())->method('save');

    $result = $this->createRedirect()->create('old-page', '/nouvelle', 301, TRUE, 'fr');

    $this->assertSame($entity, $result);
  }

  /**
   * Tests that a wrong status code or target throws before any lookup.
   *
   * @dataProvider dataProviderCreateInvalid
   */
  #[DataProvider('dataProviderCreateInvalid')]
  public function testCreateInvalid(string $method, array $arguments, string $expected_message): void {
    $this->entityTypeManager->expects($this->never())->method('getStorage');
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage($expected_message);

    $this->createRedirect()->{$method}(...$arguments);
  }

  /**
   * Data provider for testCreateInvalid().
   *
   * @return array<string, array{string, array, string}>
   *   The method, its arguments and the expected message.
   */
  public static function dataProviderCreateInvalid(): array {
    $good = ['source' => 'good', 'target' => '/good'];

    return [
      'create, status code' => ['create', ['old', '/new', 404], 'Status code "404" is not a redirect status code (301, 302, 303, 307, 308).'],
      'create, zero status code' => ['create', ['old', '/new', 0], 'Status code "0" is not a redirect status code (301, 302, 303, 307, 308).'],
      'create, target' => ['create', ['old', 'javascript:alert(1)'], 'Invalid target "javascript:alert(1)"'],
      'multiple, status code' => ['createMultiple', [[$good, ['source' => 'old', 'target' => '/new', 'status_code' => 200]]], 'Status code "200" is not a redirect status code (301, 302, 303, 307, 308).'],
      'multiple, target' => ['createMultiple', [[$good, ['source' => 'old', 'target' => 'javascript:alert(1)']]], 'Invalid target "javascript:alert(1)"'],
    ];
  }

  /**
   * Tests that createMultiple() counts only the redirects it created.
   */
  public function testCreateMultipleCountsOnlyCreated(): void {
    $existing = $this->mockRedirect('existing');
    $entity = $this->createMock(ContentEntityInterface::class);
    $storage = $this->mockStorage('redirect');
    $storage->method('loadByProperties')->willReturnCallback(fn(array $properties): array => $properties['redirect_source__path'] === 'existing' ? [$existing] : []);
    $storage->expects($this->exactly(2))->method('create')->willReturn($entity);
    $entity->expects($this->exactly(2))->method('save');

    $count = $this->createRedirect()->createMultiple([
      ['source' => 'new-one', 'target' => '/target-one'],
      ['source' => 'existing', 'target' => '/target-existing'],
      ['source' => '/new-two', 'target' => '/target-two', 'status_code' => 302],
    ]);

    $this->assertSame(2, $count);
  }

  /**
   * Tests that createMultiple() passes each item's language to the redirect.
   */
  public function testCreateMultipleWithLanguage(): void {
    $entity = $this->createMock(ContentEntityInterface::class);
    $storage = $this->mockStorage('redirect');

    $lookups = [];
    $storage->method('loadByProperties')->willReturnCallback(function (array $properties) use (&$lookups): array {
      $lookups[] = $properties;

      return [];
    });

    $languages = [];
    $storage->method('create')->willReturnCallback(function (array $values) use (&$languages, $entity): ContentEntityInterface {
      $languages[] = $values['language'];

      return $entity;
    });

    $count = $this->createRedirect()->createMultiple([
      ['source' => 'vieux', 'target' => '/nouveau', 'langcode' => 'fr'],
      ['source' => 'old', 'target' => '/new'],
    ]);

    $this->assertSame(2, $count);
    $this->assertSame(['fr', 'und'], $languages);
    $this->assertSame([['redirect_source__path' => 'vieux', 'language' => 'fr'], ['redirect_source__path' => 'old', 'language' => 'und']], $lookups);
  }

  /**
   * Tests the properties deleteBySource() matches on.
   *
   * @dataProvider dataProviderDeleteBySource
   */
  #[DataProvider('dataProviderDeleteBySource')]
  public function testDeleteBySource(?string $langcode, array $expected_properties): void {
    $redirect = $this->mockRedirect('Old-page');
    $storage = $this->mockStorage('redirect');
    $storage->expects($this->once())->method('loadByProperties')->with($expected_properties)->willReturn([1 => $redirect]);
    $storage->expects($this->once())->method('delete')->with([1 => $redirect]);

    $this->assertSame(1, $this->createRedirect()->deleteBySource('/old-page', $langcode));
  }

  /**
   * Data provider for testDeleteBySource().
   */
  public static function dataProviderDeleteBySource(): array {
    return [
      'any language' => [NULL, ['redirect_source__path' => 'old-page']],
      'single language' => ['fr', ['redirect_source__path' => 'old-page', 'language' => 'fr']],
    ];
  }

  /**
   * Tests that a redirect with another source path is not a match.
   */
  public function testLookupsCompareSourcePath(): void {
    $other = $this->mockRedirect('café');
    $created = $this->createMock(ContentEntityInterface::class);
    $storage = $this->mockStorage('redirect');
    $storage->method('loadByProperties')->willReturn([1 => $other]);
    $storage->expects($this->once())->method('create')->willReturn($created);
    $storage->expects($this->never())->method('delete');

    $this->assertSame(0, $this->createRedirect()->deleteBySource('cafe'));
    $this->assertSame($created, $this->createRedirect()->create('cafe', '/target'));
  }

  /**
   * Tests status code parsing for valid values.
   *
   * @dataProvider dataProviderParseStatusCode
   */
  #[DataProvider('dataProviderParseStatusCode')]
  public function testParseStatusCode(string $value, int $expected): void {
    $this->assertSame($expected, $this->invoke('parseStatusCode', $value));
  }

  /**
   * Data provider for testParseStatusCode().
   *
   * @return array<string, array{string, int}>
   *   Raw value and expected parsed status code.
   */
  public static function dataProviderParseStatusCode(): array {
    return [
      'empty defaults to 301' => ['', 301],
      'moved permanently' => ['301', 301],
      'found' => ['302', 302],
      'see other' => ['303', 303],
      'temporary redirect' => ['307', 307],
      'permanent redirect' => ['308', 308],
      'surrounding whitespace' => ['  302  ', 302],
    ];
  }

  /**
   * Tests status code parsing rejects values that are not redirect codes.
   *
   * @dataProvider dataProviderParseStatusCodeInvalid
   */
  #[DataProvider('dataProviderParseStatusCodeInvalid')]
  public function testParseStatusCodeInvalid(string $value, string $message): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage($message);

    $this->invoke('parseStatusCode', $value);
  }

  /**
   * Data provider for testParseStatusCodeInvalid().
   *
   * @return array<string, array{string, string}>
   *   Raw value that is not a redirect status code and the expected message.
   */
  public static function dataProviderParseStatusCodeInvalid(): array {
    return [
      'letters' => ['abc', 'Invalid status code "abc".'],
      'not found' => ['404', 'Status code "404" is not a redirect status code (301, 302, 303, 307, 308).'],
      'ok' => ['200', 'Status code "200" is not a redirect status code (301, 302, 303, 307, 308).'],
      'multiple choices' => ['300', 'Status code "300" is not a redirect status code (301, 302, 303, 307, 308).'],
      'not modified' => ['304', 'Status code "304" is not a redirect status code (301, 302, 303, 307, 308).'],
      'use proxy' => ['305', 'Status code "305" is not a redirect status code (301, 302, 303, 307, 308).'],
      'upper 3xx' => ['399', 'Status code "399" is not a redirect status code (301, 302, 303, 307, 308).'],
      'digit and letters' => ['2xx', 'Invalid status code "2xx".'],
      'negative' => ['-1', 'Invalid status code "-1".'],
    ];
  }

  /**
   * Tests validating and normalizing a well-formed import row.
   */
  public function testValidateImportRow(): void {
    $row = ['line' => 1, 'source' => ' old ', 'target' => ' /new ', 'status_code' => '302', 'language' => 'fr'];

    $this->assertSame(['old', '/new', 302, 'fr'], $this->invoke('validateImportRow', $row));
  }

  /**
   * Tests that an import row with no source is rejected.
   */
  public function testValidateImportRowMissingSource(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Missing source path.');

    $this->invoke('validateImportRow', ['line' => 1, 'source' => '', 'target' => '/x', 'status_code' => '', 'language' => '']);
  }

  /**
   * Tests that an import row with no target is rejected.
   */
  public function testValidateImportRowMissingTarget(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Missing target path.');

    $this->invoke('validateImportRow', ['line' => 1, 'source' => 'x', 'target' => '', 'status_code' => '', 'language' => '']);
  }

  /**
   * Tests validating and normalizing a well-formed delete row.
   */
  public function testValidateDeleteRow(): void {
    $row = ['line' => 1, 'source' => ' old ', 'target' => '', 'status_code' => '', 'language' => 'fr'];

    $this->assertSame(['old', 'fr'], $this->invoke('validateDeleteRow', $row));
  }

  /**
   * Tests that a delete row with no source is rejected.
   */
  public function testValidateDeleteRowMissingSource(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Missing source path.');

    $this->invoke('validateDeleteRow', ['line' => 1, 'source' => '  ', 'target' => '', 'status_code' => '', 'language' => '']);
  }

  /**
   * Set a container with the services that build a URL.
   *
   * No path matches a route, so an internal path builds as an unrouted URL.
   */
  protected function setUpUrlContainer(): void {
    $path_validator = $this->createMock(PathValidatorInterface::class);
    $path_validator->method('getUrlIfValidWithoutAccessCheck')->willReturn(FALSE);

    $request_stack = new RequestStack();
    $request_stack->push(Request::create('/'));

    $container = new ContainerBuilder();
    $container->set('path.validator', $path_validator);
    $container->set('unrouted_url_assembler', new UnroutedUrlAssembler($request_stack, $this->createMock(OutboundPathProcessorInterface::class)));
    \Drupal::setContainer($container);
  }

  /**
   * Create a redirect mock with a source path.
   *
   * @param string $source_path
   *   The source path.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface&\PHPUnit\Framework\MockObject\MockObject
   *   The redirect mock.
   */
  protected function mockRedirect(string $source_path): MockObject {
    $items = $this->createMock(FieldItemListInterface::class);
    $items->method('getValue')->willReturn([['path' => $source_path]]);
    $redirect = $this->createMock(ContentEntityInterface::class);
    $redirect->method('get')->with('redirect_source')->willReturn($items);

    return $redirect;
  }

  /**
   * Create a Redirect helper wired to the mocked collaborators.
   */
  protected function createRedirect(): Redirect {
    $redirect = new Redirect($this->entityTypeManager, $this->reporter);
    $redirect->setStringTranslation($this->translation);

    return $redirect;
  }

  /**
   * Invoke a protected method on a fresh Redirect helper.
   *
   * @param string $method
   *   The method name.
   * @param mixed ...$args
   *   Arguments to pass.
   *
   * @return mixed
   *   The method return value.
   */
  protected function invoke(string $method, mixed ...$args): mixed {
    return $this->invokeOn($this->createRedirect(), $method, ...$args);
  }

  /**
   * Invoke a protected method on a given Redirect helper.
   *
   * @param \Drupal\drupal_helpers\Helpers\Redirect $redirect
   *   The helper instance.
   * @param string $method
   *   The method name.
   * @param mixed ...$args
   *   Arguments to pass.
   *
   * @return mixed
   *   The method return value.
   */
  protected function invokeOn(Redirect $redirect, string $method, mixed ...$args): mixed {
    return (new \ReflectionMethod($redirect, $method))->invokeArgs($redirect, $args);
  }

}
