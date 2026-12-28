<?php

declare(strict_types=1);

namespace Drupal\Tests\drupal_helpers\Kernel;

use Drupal\drupal_helpers\Helper;
use Drupal\drupal_helpers\Helpers\Menu;
use Drupal\KernelTests\KernelTestBase;
use Drupal\menu_link_content\MenuLinkContentInterface;
use Drupal\Tests\drupal_helpers\Traits\HelperKernelTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the Menu helper service.
 */
#[CoversClass(Menu::class)]
#[RunTestsInSeparateProcesses]
class MenuHelperTest extends KernelTestBase {

  use HelperKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['drupal_helpers', 'system', 'menu_link_content', 'link', 'user'];

  /**
   * The menu helper service.
   */
  protected Menu $menuHelper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('menu_link_content');
    $this->installConfig(['system']);

    $menu_storage = $this->container->get('entity_type.manager')->getStorage('menu');
    if (!$menu_storage->load('main')) {
      $menu_storage->create([
        'id' => 'main',
        'label' => 'Main navigation',
      ])->save();
    }

    $this->menuHelper = $this->container->get('drupal_helpers.menu');
  }

  /**
   * Tests that requiredModules returns the menu_link_content module.
   */
  public function testRequiredModules(): void {
    $this->assertEquals(['menu_link_content'], $this->menuHelper->requiredModules());
  }

  /**
   * Tests creating a flat menu tree.
   */
  public function testCreateTreeFlat(): void {
    $tree = [
      'Home' => '/',
      'About' => '/about',
    ];

    $links = $this->menuHelper->createTree('main', $tree);

    $this->assertCount(2, $links);

    foreach ($links as $id => $link) {
      $this->assertEquals($link->id(), $id);
    }

    $links = array_values($links);
    $this->assertEquals('Home', $links[0]->getTitle());
    $this->assertEquals('internal:/', $links[0]->get('link')->first()->get('uri')->getValue());
    $this->assertEquals('About', $links[1]->getTitle());
    $this->assertEquals('internal:/about', $links[1]->get('link')->first()->get('uri')->getValue());
  }

  /**
   * Tests creating a nested menu tree with children.
   */
  public function testCreateTreeNested(): void {
    $tree = [
      'About' => [
        'path' => '/about',
        'children' => [
          'Team' => '/about/team',
          'Contact' => '/about/contact',
        ],
      ],
    ];

    $links = array_values($this->menuHelper->createTree('main', $tree));

    $this->assertCount(3, $links);

    $this->assertEquals('About', $links[0]->getTitle());

    $parent_plugin_id = 'menu_link_content:' . $links[0]->uuid();
    $this->assertEquals($parent_plugin_id, $links[1]->get('parent')->value);
    $this->assertEquals($parent_plugin_id, $links[2]->get('parent')->value);
    $this->assertEquals('Team', $links[1]->getTitle());
    $this->assertEquals('Contact', $links[2]->getTitle());
  }

  /**
   * Tests creating a menu link with an external URL.
   */
  public function testCreateTreeExternalLink(): void {
    $tree = [
      'External' => 'https://example.com',
    ];

    $links = array_values($this->menuHelper->createTree('main', $tree));

    $this->assertCount(1, $links);
    $this->assertEquals('https://example.com', $links[0]->get('link')->first()->get('uri')->getValue());
  }

  /**
   * Tests creating a menu link from a path without a leading slash.
   */
  public function testCreateTreeRelativePath(): void {
    $this->menuHelper->createTree('main', ['About' => 'about']);

    $this->assertSame(['About' => '/about'], $this->menuHelper->exportTree('main'));
  }

  /**
   * Tests that safe mode does not duplicate existing links.
   */
  public function testCreateTreeSafeSkipsExisting(): void {
    $this->menuHelper->createTree('main', ['Home' => '/', 'About' => '/about']);

    $this->menuHelper->createTree('main', [
      'Home' => '/',
      'About' => '/about',
      'Contact' => '/contact',
    ]);

    $storage = $this->container->get('entity_type.manager')->getStorage('menu_link_content');
    $this->assertCount(3, $storage->loadByProperties(['menu_name' => 'main']));
    $this->assertSame([
      'Home' => '/',
      'About' => '/about',
      'Contact' => '/contact',
    ], $this->menuHelper->exportTree('main'));
  }

  /**
   * Tests that update mode changes the path of an existing link in place.
   */
  public function testCreateTreeUpdateChangesPath(): void {
    $this->menuHelper->createTree('main', ['About' => '/about']);

    $this->menuHelper->createTree('main', ['About' => '/about-us'], Menu::MODE_UPDATE);

    $this->assertSame(['About' => '/about-us'], $this->menuHelper->exportTree('main'));

    $storage = $this->container->get('entity_type.manager')->getStorage('menu_link_content');
    $this->assertCount(1, $storage->loadByProperties(['menu_name' => 'main']));
  }

  /**
   * Tests that update mode re-applies extra fields to an existing link.
   */
  public function testCreateTreeUpdateAppliesExtraFields(): void {
    $this->menuHelper->createTree('main', [
      'About' => ['path' => '/about', 'description' => 'Old description'],
    ]);

    $this->menuHelper->createTree('main', [
      'About' => ['path' => '/about', 'description' => 'New description'],
    ], Menu::MODE_UPDATE);

    $link = $this->menuHelper->findItem('main', ['title' => 'About']);
    $this->assertNotNull($link);
    $this->assertSame('New description', $link->get('description')->value);
  }

  /**
   * Tests that update mode also creates links missing from the menu.
   */
  public function testCreateTreeUpdateCreatesMissing(): void {
    $this->menuHelper->createTree('main', ['Home' => '/']);

    $this->menuHelper->createTree('main', [
      'Home' => '/',
      'About' => '/about',
    ], Menu::MODE_UPDATE);

    $this->assertSame(['Home' => '/', 'About' => '/about'], $this->menuHelper->exportTree('main'));
  }

  /**
   * Tests that sync mode deletes links absent from the supplied tree.
   */
  public function testCreateTreeSyncDeletesAbsent(): void {
    $this->menuHelper->createTree('main', [
      'Home' => '/',
      'About' => '/about',
      'Contact' => '/contact',
    ]);

    $this->menuHelper->createTree('main', [
      'Home' => '/',
      'Contact' => '/contact',
    ], Menu::MODE_SYNC);

    $this->assertSame(['Home' => '/', 'Contact' => '/contact'], $this->menuHelper->exportTree('main'));
    $this->assertNull($this->menuHelper->findItem('main', ['title' => 'About']));
  }

  /**
   * Tests that sync mode reconciles a nested tree, deleting absent children.
   */
  public function testCreateTreeSyncNested(): void {
    $this->menuHelper->createTree('main', [
      'About' => [
        'path' => '/about',
        'children' => [
          'Team' => '/about/team',
          'Contact' => '/about/contact',
        ],
      ],
    ]);

    $this->menuHelper->createTree('main', [
      'About' => [
        'path' => '/about',
        'children' => [
          'Team' => '/about/team',
        ],
      ],
    ], Menu::MODE_SYNC);

    $this->assertSame([
      'About' => [
        'path' => '/about',
        'children' => ['Team' => '/about/team'],
      ],
    ], $this->menuHelper->exportTree('main'));
    $this->assertNull($this->menuHelper->findItem('main', ['title' => 'Contact']));
  }

  /**
   * Tests that sync mode refuses to wipe a menu from an empty tree.
   */
  public function testCreateTreeSyncEmptyTreeGuard(): void {
    $this->menuHelper->createTree('main', ['Home' => '/', 'About' => '/about']);

    $result = $this->menuHelper->createTree('main', [], Menu::MODE_SYNC);

    $this->assertSame([], $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('menu_link_content');
    $this->assertCount(2, $storage->loadByProperties(['menu_name' => 'main']));

    $this->assertSame(['Refused to delete every link in "main" from an empty sync tree; use deleteAll() to clear it intentionally.'], $this->messengerMessages('warning'));
  }

  /**
   * Tests that an unsupported mode throws.
   */
  public function testCreateTreeInvalidModeThrows(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Unsupported tree sync mode "bogus"');

    $this->menuHelper->createTree('main', ['Home' => '/'], 'bogus');
  }

  /**
   * Tests exporting a flat menu to a tree array.
   */
  public function testExportTreeFlat(): void {
    $this->menuHelper->createTree('main', [
      'Home' => '/',
      'About' => '/about',
    ]);

    $this->assertSame(['Home' => '/', 'About' => '/about'], $this->menuHelper->exportTree('main'));
  }

  /**
   * Tests exporting a nested menu preserves hierarchy and order.
   */
  public function testExportTreeNested(): void {
    $tree = [
      'Home' => '/',
      'About' => [
        'path' => '/about',
        'children' => [
          'Team' => '/about/team',
          'Contact' => '/about/contact',
        ],
      ],
      'External' => 'https://example.com',
    ];

    $this->menuHelper->createTree('main', $tree);

    $this->assertSame($tree, $this->menuHelper->exportTree('main'));
  }

  /**
   * Tests exporting an external link round-trips the URL.
   */
  public function testExportTreeExternalLink(): void {
    $this->menuHelper->createTree('main', ['External' => 'https://example.com']);

    $this->assertSame(['External' => 'https://example.com'], $this->menuHelper->exportTree('main'));
  }

  /**
   * Tests exporting round-trips non-HTTP scheme links such as mailto and tel.
   */
  public function testExportTreeSchemeRoundTrip(): void {
    $tree = [
      'Email' => 'mailto:info@example.com',
      'Phone' => 'tel:+15551234567',
    ];
    $this->menuHelper->createTree('main', $tree);
    $exported = $this->menuHelper->exportTree('main');
    $this->assertIsArray($exported);

    $this->menuHelper->deleteAll('main');
    $this->menuHelper->createTree('main', $exported);

    $this->assertSame($tree, $this->menuHelper->exportTree('main'));
  }

  /**
   * Tests exporting a route link round-trips the token path.
   */
  public function testExportTreeFront(): void {
    $this->menuHelper->createTree('main', ['Home' => '<front>']);

    $this->assertSame(['Home' => '<front>'], $this->menuHelper->exportTree('main'));
  }

  /**
   * Tests exporting an empty menu returns an empty array.
   */
  public function testExportTreeEmpty(): void {
    $this->assertSame([], $this->menuHelper->exportTree('main'));
  }

  /**
   * Tests that exporting then re-creating reproduces the structure.
   */
  public function testExportTreeRoundTrip(): void {
    $tree = [
      'Home' => '/',
      'About' => [
        'path' => '/about',
        'children' => [
          'Team' => '/about/team',
        ],
      ],
    ];
    $this->menuHelper->createTree('main', $tree);
    $exported = $this->menuHelper->exportTree('main');
    $this->assertIsArray($exported);

    $this->menuHelper->deleteAll('main');
    $this->menuHelper->createTree('main', $exported);

    $this->assertSame($tree, $this->menuHelper->exportTree('main'));
  }

  /**
   * Tests exporting a menu as a ready-to-paste PHP array literal.
   */
  public function testExportTreePhp(): void {
    $this->menuHelper->createTree('main', [
      'Home' => '/',
      'About' => [
        'path' => '/about',
        'children' => [
          'Team' => '/about/team',
        ],
      ],
    ]);

    $expected = <<<'PHP'
    [
      'Home' => '/',
      'About' => [
        'path' => '/about',
        'children' => [
          'Team' => '/about/team',
        ],
      ],
    ]
    PHP;

    $this->assertSame($expected, $this->menuHelper->exportTree('main', Menu::FORMAT_PHP));
  }

  /**
   * Tests exporting orders links by weight, not by creation order.
   */
  public function testExportTreeOrdersByWeight(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('menu_link_content');
    $storage->create(['menu_name' => 'main', 'title' => 'Third', 'link' => ['uri' => 'internal:/c'], 'weight' => 10])->save();
    $storage->create(['menu_name' => 'main', 'title' => 'First', 'link' => ['uri' => 'internal:/a'], 'weight' => -5])->save();
    $storage->create(['menu_name' => 'main', 'title' => 'Second', 'link' => ['uri' => 'internal:/b'], 'weight' => 0])->save();

    $this->assertSame(['First' => '/a', 'Second' => '/b', 'Third' => '/c'], $this->menuHelper->exportTree('main'));
  }

  /**
   * Tests exporting warns when sibling links share a title.
   */
  public function testExportTreeDuplicateTitleWarns(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('menu_link_content');
    $storage->create(['menu_name' => 'main', 'title' => 'Docs', 'link' => ['uri' => 'internal:/a'], 'weight' => 0])->save();
    $storage->create(['menu_name' => 'main', 'title' => 'Docs', 'link' => ['uri' => 'internal:/b'], 'weight' => 1])->save();

    $this->assertSame(['Docs' => '/b'], $this->menuHelper->exportTree('main'));
    $this->assertSame(['Menu links share the title "Docs" at the same level; the exported tree can only keep one.'], $this->messengerMessages('warning'));
  }

  /**
   * Tests that a disabled link stays disabled after an export and re-creation.
   */
  public function testExportTreeDisabledRoundTrip(): void {
    $tree = [
      'Home' => '/',
      'Hidden' => ['path' => '/hidden', 'enabled' => FALSE],
      'Archive' => ['path' => '/archive', 'enabled' => FALSE, 'children' => ['Old' => '/old']],
    ];
    $this->menuHelper->createTree('main', $tree);
    $this->assertFalse($this->findLink('Hidden')->isEnabled());

    $exported = $this->menuHelper->exportTree('main');
    $this->assertSame($tree, $exported);

    $this->menuHelper->deleteAll('main');
    $this->menuHelper->createTree('main', $exported);

    $this->assertTrue($this->findLink('Home')->isEnabled());
    $this->assertFalse($this->findLink('Hidden')->isEnabled());
    $this->assertFalse($this->findLink('Archive')->isEnabled());
  }

  /**
   * Tests that exporting warns about links that the tree cannot hold.
   */
  public function testExportTreeUnreachableWarns(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('menu_link_content');
    $nested = $storage->create(['menu_name' => 'main', 'title' => 'Nested', 'link' => ['uri' => 'internal:/nested'], 'parent' => 'system.admin']);
    $nested->save();
    $child = $storage->create(['menu_name' => 'main', 'title' => 'Child', 'link' => ['uri' => 'internal:/child'], 'parent' => 'menu_link_content:' . $nested->uuid()]);
    $child->save();
    $this->menuHelper->createTree('main', ['Home' => '/']);

    $this->assertSame(['Home' => '/'], $this->menuHelper->exportTree('main'));
    $this->assertEqualsCanonicalizing([
      sprintf('Menu link "Nested" (id: %s) is nested under a link that is not a custom menu link; the exported tree leaves it out.', $nested->id()),
      sprintf('Menu link "Child" (id: %s) is nested under a link that is not a custom menu link; the exported tree leaves it out.', $child->id()),
    ], $this->messengerMessages('warning'));
  }

  /**
   * Tests that extra 'weight' and 'expanded' values replace computed ones.
   */
  public function testCreateTreeExtraFieldsOverrideComputed(): void {
    $this->menuHelper->createTree('main', [
      'Home' => '/',
      'About' => ['path' => '/about', 'weight' => 15, 'expanded' => TRUE],
    ]);

    $about = $this->findLink('About');
    $this->assertSame(15, (int) $about->getWeight());
    $this->assertTrue($about->isExpanded());
    $this->assertSame(0, (int) $this->findLink('Home')->getWeight());

    $this->menuHelper->createTree('main', [
      'About' => [
        'path' => '/about',
        'weight' => 20,
        'expanded' => FALSE,
        'children' => ['Team' => '/about/team'],
      ],
    ], Menu::MODE_UPDATE);

    $about = $this->findLink('About');
    $this->assertSame(20, (int) $about->getWeight());
    $this->assertFalse($about->isExpanded());
  }

  /**
   * Tests that a structural extra field throws before anything is saved.
   *
   * @dataProvider dataProviderCreateTreeStructuralFieldThrows
   */
  #[DataProvider('dataProviderCreateTreeStructuralFieldThrows')]
  public function testCreateTreeStructuralFieldThrows(array $extra, string $expected_fields): void {
    try {
      $this->menuHelper->createTree('main', ['About' => ['path' => '/about'] + $extra]);
      $this->fail('An exception was expected.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame(sprintf('Menu link "About" sets %s; the tree key, "path" and nesting define these fields.', $expected_fields), $exception->getMessage());
    }

    $this->assertSame([], $this->menuHelper->exportTree('main'));
  }

  /**
   * Data provider for testCreateTreeStructuralFieldThrows().
   *
   * @return array<string, array{array<string, mixed>, string}>
   *   Extra fields and the fields named in the exception message.
   */
  public static function dataProviderCreateTreeStructuralFieldThrows(): array {
    return [
      'title' => [['title' => 'Other'], '"title"'],
      'link' => [['link' => ['uri' => 'internal:/other']], '"link"'],
      'menu_name' => [['menu_name' => 'footer'], '"menu_name"'],
      'parent' => [['parent' => 'menu_link_content:abc'], '"parent"'],
      'several' => [['parent' => 'menu_link_content:abc', 'title' => 'Other'], '"title", "parent"'],
    ];
  }

  /**
   * Tests that a structural extra field throws for an existing link too.
   */
  public function testCreateTreeStructuralFieldThrowsForExistingLink(): void {
    $this->menuHelper->createTree('main', ['About' => '/about']);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Menu link "About" sets "menu_name"; the tree key, "path" and nesting define these fields.');

    $this->menuHelper->createTree('main', ['About' => ['path' => '/about', 'menu_name' => 'footer']], Menu::MODE_UPDATE);
  }

  /**
   * Tests exporting a link without a link value yields an empty path.
   */
  public function testExportTreeEmptyLink(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('menu_link_content');
    $storage->create(['menu_name' => 'main', 'title' => 'Placeholder', 'link' => ['uri' => 'internal:/placeholder'], 'weight' => 0])->save();
    $storage->create(['menu_name' => 'main', 'title' => 'About', 'link' => ['uri' => 'internal:/about'], 'weight' => 1])->save();

    // Saving a menu link requires a link value, so the stored value is
    // cleared directly.
    $this->container->get('database')->update('menu_link_content_data')->fields(['link__uri' => NULL, 'link__title' => NULL, 'link__options' => NULL])->condition('title', 'Placeholder')->execute();
    $storage->resetCache();

    $this->assertSame(['Placeholder' => '', 'About' => '/about'], $this->menuHelper->exportTree('main'));
  }

  /**
   * Tests deleting all menu links from a menu.
   */
  public function testDeleteAll(): void {
    $this->menuHelper->createTree('main', [
      'Home' => '/',
      'About' => '/about',
      'Contact' => '/contact',
    ]);

    $result = $this->menuHelper->deleteAll('main');

    $this->assertSame('Menu_link_content entities: processed 3.', $result);

    $storage = $this->container->get('entity_type.manager')->getStorage('menu_link_content');
    $remaining = $storage->loadByProperties(['menu_name' => 'main']);
    $this->assertEmpty($remaining);
  }

  /**
   * Tests deleting menu links in sandbox batch mode.
   */
  public function testDeleteAllSandbox(): void {
    $tree = [];
    for ($i = 0; $i < 125; $i++) {
      $tree['Link ' . $i] = '/link-' . $i;
    }
    $this->menuHelper->createTree('main', $tree);

    $storage = $this->container->get('entity_type.manager')->getStorage('menu_link_content');
    $this->assertCount(125, $storage->loadByProperties(['menu_name' => 'main']));

    $result = $this->runBatch(fn(array &$sandbox): ?string => Helper::menu($sandbox)->deleteAll('main'));

    $this->assertSame('Menu_link_content entities: processed 125.', $result);
    $this->assertSame(3, $this->batchInvocations);

    $storage->resetCache();
    $this->assertEmpty($storage->loadByProperties(['menu_name' => 'main']));
  }

  /**
   * Tests that deleteTree() deletes all links and triggers a deprecation.
   */
  #[IgnoreDeprecations]
  public function testDeleteTreeDeprecated(): void {
    $this->menuHelper->createTree('main', ['Home' => '/', 'About' => '/about']);

    $this->expectUserDeprecationMessage('Menu::deleteTree() is deprecated in drupal_helpers:2.5.0 and is removed from drupal_helpers:3.0.0. Use Menu::deleteAll() instead. See https://github.com/drevops/drupal_helpers#menu');

    $result = $this->menuHelper->deleteTree('main');

    $this->assertNotNull($result);

    $storage = $this->container->get('entity_type.manager')->getStorage('menu_link_content');
    $this->assertEmpty($storage->loadByProperties(['menu_name' => 'main']));
  }

  /**
   * Tests that created, updated and deleted messages include the link ID.
   */
  public function testMessagesIncludeLinkId(): void {
    $links = $this->menuHelper->createTree('main', ['Home' => '/', 'About' => '/about']);
    $ids = array_keys($links);

    $this->menuHelper->createTree('main', ['Home' => '/home'], Menu::MODE_SYNC);

    $messages = implode("\n", $this->messengerMessages('status'));
    $this->assertStringContainsString(sprintf('Created menu link "Home" (id: %s) in "main".', $ids[0]), $messages);
    $this->assertStringContainsString(sprintf('Updated menu link "Home" (id: %s) in "main".', $ids[0]), $messages);
    $this->assertStringContainsString(sprintf('Deleted menu link "About" (id: %s) from "main".', $ids[1]), $messages);
  }

  /**
   * Tests finding a menu link by title within a menu.
   */
  public function testFind(): void {
    $this->menuHelper->createTree('main', ['Home' => '/', 'About' => '/about']);

    $link = $this->menuHelper->find('About', 'main');

    $this->assertNotNull($link);
    $this->assertEquals('About', $link->getTitle());
    $this->assertEquals('main', $link->getMenuName());
  }

  /**
   * Tests finding a menu link by title across all menus.
   */
  public function testFindAllMenus(): void {
    $this->container->get('entity_type.manager')->getStorage('menu')->create(['id' => 'utility', 'label' => 'Utility'])->save();
    $this->menuHelper->createTree('utility', ['Privacy' => '/privacy']);

    $link = $this->menuHelper->find('Privacy');

    $this->assertNotNull($link);
    $this->assertEquals('utility', $link->getMenuName());
    $this->assertNull($this->menuHelper->find('Privacy', 'main'));
  }

  /**
   * Tests finding a non-existent menu link by title returns NULL.
   */
  public function testFindNotFound(): void {
    $this->assertNull($this->menuHelper->find('Ghost', 'main'));
  }

  /**
   * Tests finding a menu link by properties.
   */
  public function testFindItem(): void {
    $this->menuHelper->createTree('main', [
      'Home' => '/',
      'About' => '/about',
    ]);

    $link = $this->menuHelper->findItem('main', ['title' => 'About']);

    $this->assertNotNull($link);
    $this->assertEquals('About', $link->getTitle());
    $this->assertEquals('internal:/about', $link->get('link')->first()->get('uri')->getValue());
  }

  /**
   * Tests finding a non-existent menu link returns NULL.
   */
  public function testFindItemNotFound(): void {
    $link = $this->menuHelper->findItem('main', ['title' => 'NonExistent']);

    $this->assertNull($link);
  }

  /**
   * Tests updating properties on an existing menu link.
   */
  public function testUpdateItem(): void {
    $this->menuHelper->createTree('main', [
      'About' => '/about',
    ]);

    $updated = $this->menuHelper->updateItem('main', ['title' => 'About'], [
      'path' => '/about-us',
      'weight' => 10,
    ]);

    $this->assertNotNull($updated);
    $this->assertEquals('internal:/about-us', $updated->get('link')->first()->get('uri')->getValue());
    $this->assertEquals(10, $updated->get('weight')->value);
  }

  /**
   * Tests updating a non-existent menu link returns NULL and warns.
   */
  public function testUpdateItemNotFound(): void {
    $result = $this->menuHelper->updateItem('main', ['title' => 'Ghost'], [
      'weight' => 5,
    ]);

    $this->assertNull($result);
    $this->assertSame(['Menu link not found in "main" - skipped.'], $this->messengerMessages('warning'));
  }

  /**
   * Load a menu link in the main menu by title.
   *
   * @param string $title
   *   The link title.
   *
   * @return \Drupal\menu_link_content\MenuLinkContentInterface
   *   The menu link.
   */
  protected function findLink(string $title): MenuLinkContentInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('menu_link_content');
    $storage->resetCache();
    $links = $storage->loadByProperties(['menu_name' => 'main', 'title' => $title]);
    $link = reset($links);
    $this->assertInstanceOf(MenuLinkContentInterface::class, $link);

    return $link;
  }

  /**
   * Tests updating a menu link with named arguments.
   */
  public function testUpdateItemNamedArguments(): void {
    $this->menuHelper->createTree('main', ['About' => '/about']);

    $updated = $this->menuHelper->updateItem(menu_name: 'main', properties: ['title' => 'About'], updates: ['title' => 'About us']);

    $this->assertNotNull($updated);
    $this->assertEquals('About us', $updated->getTitle());
  }

}
