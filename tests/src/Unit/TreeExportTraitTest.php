<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Unit;

use Drupal\drupal_helpers\Traits\TreeExportTrait;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Drupal\Component\Serialization\Yaml;

/**
 * Tests for TreeExportTrait.
 */
#[CoversTrait(TreeExportTrait::class)]
class TreeExportTraitTest extends TestCase {

  /**
   * The test helper instance using TreeExportTrait.
   */
  protected TreeExportTraitTestHelper $helper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->helper = new TreeExportTraitTestHelper();
  }

  /**
   * Tests rendering trees as PHP array literals.
   *
   * @dataProvider dataProviderRenderPhp
   */
  #[DataProvider('dataProviderRenderPhp')]
  public function testRenderPhp(array $tree, string $expected): void {
    $this->assertSame($expected, $this->helper->doFormatTree($tree, TreeExportTraitTestHelper::FORMAT_PHP));
  }

  /**
   * Data provider for testRenderPhp.
   */
  public static function dataProviderRenderPhp(): array {
    return [
      'empty' => [[], '[]'],
      'flat' => [
        ['News', 'Events'],
        "[\n  'News',\n  'Events',\n]",
      ],
      'nested' => [
        ['Finance' => ['Budgets', 'Grants'], 'Operations'],
        "[\n  'Finance' => [\n    'Budgets',\n    'Grants',\n  ],\n  'Operations',\n]",
      ],
      'escaping' => [
        ["O'Brien"],
        "[\n  'O\\'Brien',\n]",
      ],
      'numeric parent key' => [
        [0 => 'News', 2020 => ['January', 'February'], 1 => 'Events'],
        "[\n  'News',\n  2020 => [\n    'January',\n    'February',\n  ],\n  1 => 'Events',\n]",
      ],
      'numeric parent key first' => [
        [2020 => ['January'], 0 => 'News'],
        "[\n  2020 => [\n    'January',\n  ],\n  0 => 'News',\n]",
      ],
      'leaf keys skipping a parent key' => [
        [0 => 'News', 1 => ['Child'], 2 => 'Events'],
        "[\n  'News',\n  [\n    'Child',\n  ],\n  'Events',\n]",
      ],
      'gap in integer keys' => [
        [0 => 'News', 5 => 'Events'],
        "[\n  'News',\n  5 => 'Events',\n]",
      ],
    ];
  }

  /**
   * Tests that the rendered PHP literal evaluates to the same tree.
   *
   * @dataProvider dataProviderRenderPhpRoundTrip
   */
  #[DataProvider('dataProviderRenderPhpRoundTrip')]
  public function testRenderPhpRoundTrip(array $tree): void {
    $php = $this->helper->doFormatTree($tree, TreeExportTraitTestHelper::FORMAT_PHP);

    $this->assertIsString($php);
    // phpcs:ignore Drupal.Functions.DiscouragedFunctions.Discouraged
    $this->assertSame($tree, eval('return ' . $php . ';'));
  }

  /**
   * Data provider for testRenderPhpRoundTrip.
   */
  public static function dataProviderRenderPhpRoundTrip(): array {
    return [
      'flat' => [['News', 'Events']],
      'nested string keys' => [['Finance' => ['Budgets', 'Grants'], 'Operations']],
      'numeric parent between leaves' => [[0 => 'News', 2020 => ['January', 2021 => ['Q1']], 1 => 'Events']],
      'numeric parent first' => [[2020 => ['January'], 0 => 'News', 1 => 'Events']],
      'numeric string parent' => [['2020' => ['January'], 0 => 'News']],
      'negative parent before leaf' => [[-2 => ['January'], 0 => 'News']],
      'negative parent then implicit leaf' => [[-2 => ['January'], -1 => 'News']],
      'menu tree' => [['Home' => '/', 'About' => ['path' => '/about', 'children' => ['Team' => '/about/team']]]],
    ];
  }

  /**
   * Tests that the array format returns the tree unchanged.
   */
  public function testFormatTreeArray(): void {
    $tree = [0 => 'News', 2020 => ['January'], 1 => 'Events'];

    $this->assertSame($tree, $this->helper->doFormatTree($tree, TreeExportTraitTestHelper::FORMAT_ARRAY));
  }

  /**
   * Tests rendering a tree as YAML.
   */
  public function testRenderYaml(): void {
    $tree = [
      'Home' => '/',
      'About' => [
        'path' => '/about',
        'children' => ['Team' => '/about/team'],
      ],
    ];

    $yaml = $this->helper->doFormatTree($tree, TreeExportTraitTestHelper::FORMAT_YAML);

    $this->assertIsString($yaml);
    $this->assertSame($tree, Yaml::decode($yaml));
  }

  /**
   * Tests that an unsupported format throws.
   */
  public function testRenderTreeInvalidFormat(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Unsupported export format "xml".');

    $this->helper->doFormatTree(['News'], 'xml');
  }

  /**
   * Tests comparing nodes by weight, then by secondary key.
   *
   * @dataProvider dataProviderCompareByWeight
   */
  #[DataProvider('dataProviderCompareByWeight')]
  public function testCompareByWeight(int $weight_a, string $key_a, int $weight_b, string $key_b, int $expected_sign): void {
    $result = $this->helper->doCompareByWeight($weight_a, $key_a, $weight_b, $key_b);

    $this->assertSame($expected_sign, $result <=> 0);
  }

  /**
   * Data provider for testCompareByWeight.
   */
  public static function dataProviderCompareByWeight(): array {
    return [
      'lower weight first' => [0, 'b', 5, 'a', -1],
      'higher weight last' => [5, 'a', 0, 'b', 1],
      'equal weight sorts by key ascending' => [0, 'Apple', 0, 'Banana', -1],
      'equal weight sorts by key descending' => [0, 'Banana', 0, 'Apple', 1],
      'equal weight and key' => [3, 'same', 3, 'same', 0],
    ];
  }

}

/**
 * Test helper class that uses TreeExportTrait.
 */
class TreeExportTraitTestHelper {

  use TreeExportTrait;

  /**
   * Exposes formatTree() for testing.
   *
   * @param array $tree
   *   Nested tree array.
   * @param string $format
   *   Output format.
   *
   * @return array|string
   *   The tree, or the rendered tree.
   */
  public function doFormatTree(array $tree, string $format): array|string {
    return $this->formatTree($tree, $format);
  }

  /**
   * Exposes compareByWeight() for testing.
   *
   * @param int $weight_a
   *   Weight of the first node.
   * @param string $key_a
   *   Secondary key of the first node.
   * @param int $weight_b
   *   Weight of the second node.
   * @param string $key_b
   *   Secondary key of the second node.
   *
   * @return int
   *   Comparison result.
   */
  public function doCompareByWeight(int $weight_a, string $key_a, int $weight_b, string $key_b): int {
    return $this->compareByWeight($weight_a, $key_a, $weight_b, $key_b);
  }

}
