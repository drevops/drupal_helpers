<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Unit;

use Drupal\drupal_helpers\Traits\PathUriTrait;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for PathUriTrait.
 */
#[CoversTrait(PathUriTrait::class)]
class PathUriTraitTest extends TestCase {

  /**
   * The test helper instance using PathUriTrait.
   */
  protected PathUriTraitTestHelper $helper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->helper = new PathUriTraitTestHelper();
  }

  /**
   * Tests converting paths to URIs.
   *
   * @dataProvider dataProviderPathToUri
   */
  #[DataProvider('dataProviderPathToUri')]
  public function testPathToUri(string $path, string $expected): void {
    $this->assertSame($expected, $this->helper->doPathToUri($path));
  }

  /**
   * Data provider for testPathToUri().
   */
  public static function dataProviderPathToUri(): array {
    return [
      'absolute path' => ['/about', 'internal:/about'],
      'relative path' => ['about', 'internal:/about'],
      'root' => ['/', 'internal:/'],
      'empty' => ['', 'internal:/'],
      'path with query and fragment' => ['/search?q=a#top', 'internal:/search?q=a#top'],
      'front placeholder' => ['<front>', 'route:<front>'],
      'nolink placeholder' => ['<nolink>', 'route:<nolink>'],
      'other placeholder' => ['<none>', 'internal:/<none>'],
      'internal' => ['internal:/about', 'internal:/about'],
      'entity' => ['entity:node/1', 'entity:node/1'],
      'route' => ['route:<front>', 'route:<front>'],
      'base' => ['base:robots.txt', 'base:robots.txt'],
      'http' => ['http://example.com', 'http://example.com'],
      'https' => ['https://example.com/a', 'https://example.com/a'],
      'mailto' => ['mailto:info@example.com', 'mailto:info@example.com'],
      'tel' => ['tel:+15551234567', 'tel:+15551234567'],
      'uppercase scheme' => ['HTTPS://example.com', 'HTTPS://example.com'],
      'scheme with plus, dot and hyphen' => ['git+ssh.x-y://host', 'git+ssh.x-y://host'],
      'digit-led prefix is not a scheme' => ['1abc:x', 'internal:/1abc:x'],
      'colon later in path is not a scheme' => ['/a:b', 'internal:/a:b'],
    ];
  }

  /**
   * Tests converting URIs back to paths.
   *
   * @dataProvider dataProviderUriToPath
   */
  #[DataProvider('dataProviderUriToPath')]
  public function testUriToPath(string $uri, string $expected): void {
    $this->assertSame($expected, $this->helper->doUriToPath($uri));
  }

  /**
   * Data provider for testUriToPath().
   */
  public static function dataProviderUriToPath(): array {
    return [
      'internal' => ['internal:/about', '/about'],
      'internal root' => ['internal:/', '/'],
      'front route' => ['route:<front>', '<front>'],
      'nolink route' => ['route:<nolink>', '<nolink>'],
      'named route' => ['route:entity.node.canonical;node=1', 'route:entity.node.canonical;node=1'],
      'other placeholder route' => ['route:<none>', 'route:<none>'],
      'unterminated placeholder route' => ['route:<front', 'route:<front'],
      'entity' => ['entity:node/1', 'entity:node/1'],
      'base' => ['base:robots.txt', 'base:robots.txt'],
      'https' => ['https://example.com', 'https://example.com'],
      'mailto' => ['mailto:info@example.com', 'mailto:info@example.com'],
    ];
  }

  /**
   * Tests that converting a URI to a path and back returns the same URI.
   *
   * @dataProvider dataProviderRoundTrip
   */
  #[DataProvider('dataProviderRoundTrip')]
  public function testRoundTrip(string $uri): void {
    $this->assertSame($uri, $this->helper->doPathToUri($this->helper->doUriToPath($uri)));
  }

  /**
   * Data provider for testRoundTrip().
   */
  public static function dataProviderRoundTrip(): array {
    return [
      'internal' => ['internal:/about'],
      'front route' => ['route:<front>'],
      'nolink route' => ['route:<nolink>'],
      'named route' => ['route:entity.node.canonical;node=1'],
      'other placeholder route' => ['route:<none>'],
      'entity' => ['entity:node/1'],
      'base' => ['base:robots.txt'],
      'https' => ['https://example.com'],
      'mailto' => ['mailto:info@example.com'],
      'tel' => ['tel:+15551234567'],
    ];
  }

}

/**
 * Concrete class exposing PathUriTrait methods for testing.
 */
class PathUriTraitTestHelper {

  use PathUriTrait;

  /**
   * Exposes pathToUri() for testing.
   *
   * @param string $path
   *   Path string.
   *
   * @return string
   *   URI string.
   */
  public function doPathToUri(string $path): string {
    return $this->pathToUri($path);
  }

  /**
   * Exposes uriToPath() for testing.
   *
   * @param string $uri
   *   URI string.
   *
   * @return string
   *   Path string.
   */
  public function doUriToPath(string $uri): string {
    return $this->uriToPath($uri);
  }

}
