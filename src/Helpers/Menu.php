<?php

declare(strict_types=1);

namespace Drupal\drupal_helpers\Helpers;

use Drupal\drupal_helpers\Report\Reporter;
use Drupal\drupal_helpers\Traits\PathUriTrait;
use Drupal\drupal_helpers\Traits\TreeExportTrait;
use Drupal\drupal_helpers\Traits\TreeSyncTrait;
use Drupal\menu_link_content\MenuLinkContentInterface;

/**
 * Menu link helpers for deploy hooks.
 *
 * Requires the core 'menu_link_content' module.
 */
class Menu extends HelperBase {

  use PathUriTrait;
  use TreeExportTrait;
  use TreeSyncTrait;

  /**
   * {@inheritdoc}
   */
  public function requiredModules(): array {
    return ['menu_link_content'];
  }

  /**
   * Create menu links from a nested tree structure.
   *
   * @code
   * $tree = [
   *   'Home' => '/',
   *   'About' => [
   *     'path' => '/about',
   *     'children' => [
   *       'Team' => '/about/team',
   *       'Contact' => '/about/contact',
   *     ],
   *   ],
   *   'External' => 'https://example.com',
   * ];
   * Helper::menu()->createTree('main', $tree);
   *
   * // Reconcile: re-apply the tree to existing links and delete any not listed.
   * Helper::menu()->createTree('main', $tree, mode: Menu::MODE_SYNC);
   * @endcode
   *
   * @param string $menu_name
   *   Menu machine name.
   * @param array $tree
   *   Nested array where keys are link titles and values are either path
   *   strings or arrays with 'path' and optional 'children', plus any
   *   extra fields for the menu link entity. Extra 'weight' and 'expanded'
   *   values replace the ones derived from the tree.
   * @param string $mode
   *   Reconciliation mode, matching links by title within their parent:
   *   self::MODE_SAFE (default) creates missing links and leaves existing ones
   *   untouched; self::MODE_UPDATE also re-applies the path, order, expansion
   *   and extra fields to existing links; self::MODE_SYNC additionally deletes
   *   links absent from the tree.
   *
   * @return \Drupal\menu_link_content\MenuLinkContentInterface[]
   *   Array of created, updated or preserved menu link entities keyed by link
   *   ID.
   *
   * @throws \InvalidArgumentException
   *   When a link sets 'title', 'link', 'menu_name' or 'parent' as an extra
   *   field; the tree defines these.
   */
  public function createTree(string $menu_name, array $tree, string $mode = self::MODE_SAFE): array {
    $this->assertMode($mode);

    $existing = $this->indexLinksByParent($menu_name);
    $kept = [];
    $links = $this->reconcileMenuTree($menu_name, $tree, NULL, $mode, $existing, $kept);

    if ($mode === self::MODE_SYNC) {
      $this->syncDeleteLinks($menu_name, $tree, $kept);
    }

    return $links;
  }

  /**
   * Reconcile one level of a menu tree, recursing into children.
   *
   * @param string $menu_name
   *   Menu machine name.
   * @param array $tree
   *   The nested tree level to reconcile.
   * @param string|null $parent_id
   *   Parent menu link plugin ID for this level (NULL for the top level).
   * @param string $mode
   *   Reconciliation mode.
   * @param array $existing
   *   Existing links indexed as [parent plugin ID][title] => link, where the
   *   top level uses '' as the parent key.
   * @param array<int|string, bool> $kept
   *   Accumulates the IDs of reconciled links by reference, as a set of
   *   [link ID => TRUE].
   *
   * @return \Drupal\menu_link_content\MenuLinkContentInterface[]
   *   Reconciled links for this level and its descendants, keyed by link ID.
   */
  protected function reconcileMenuTree(string $menu_name, array $tree, ?string $parent_id, string $mode, array $existing, array &$kept): array {
    $storage = $this->entityTypeManager->getStorage('menu_link_content');
    $links = [];
    $weight = 0;

    foreach ($tree as $title => $leaf) {
      $leaf = is_array($leaf) ? $leaf : ['path' => $leaf];

      $path = $leaf['path'] ?? '';
      $children = $leaf['children'] ?? [];
      unset($leaf['path'], $leaf['children']);
      $this->assertNoStructuralFields((string) $title, $leaf);

      $uri = $this->pathToUri($path);
      $expanded = !empty($children);

      $link = $existing[$parent_id ?? ''][$title] ?? NULL;

      if ($link instanceof MenuLinkContentInterface) {
        $this->reconcileLink($link, $uri, $weight, $expanded, $leaf, $mode, $menu_name);
      }
      else {
        $values = $leaf + [
          'menu_name' => $menu_name,
          'title' => $title,
          'link' => ['uri' => $uri],
          'weight' => $weight,
          'expanded' => $expanded,
        ];

        if ($parent_id !== NULL) {
          $values['parent'] = $parent_id;
        }

        /** @var \Drupal\menu_link_content\MenuLinkContentInterface $link */
        $link = $storage->create($values);
        $link->save();

        $this->reporter->created($this->t('Created menu link "@title" (id: @id) in "@menu".', [
          '@title' => $title,
          '@id' => $link->id(),
          '@menu' => $menu_name,
        ]));
      }

      $links[$link->id()] = $link;
      $kept[$link->id()] = TRUE;

      if ($children) {
        $plugin_id = 'menu_link_content:' . $link->uuid();
        $links += $this->reconcileMenuTree($menu_name, $children, $plugin_id, $mode, $existing, $kept);
      }

      $weight++;
    }

    return $links;
  }

  /**
   * Assert that a link's extra fields leave the tree-defined fields alone.
   *
   * @param string $title
   *   The link title, for the error message.
   * @param array $extra
   *   Extra field values supplied for the link in the tree.
   *
   * @throws \InvalidArgumentException
   *   When an extra field is one the tree defines.
   */
  protected function assertNoStructuralFields(string $title, array $extra): void {
    $structural = array_intersect(['title', 'link', 'menu_name', 'parent'], array_keys($extra));

    if ($structural !== []) {
      throw new \InvalidArgumentException(sprintf('Menu link "%s" sets "%s"; the tree key, "path" and nesting define these fields.', $title, implode('", "', $structural)));
    }
  }

  /**
   * Apply the reconciliation mode to an existing menu link.
   *
   * @param \Drupal\menu_link_content\MenuLinkContentInterface $link
   *   The existing link matched in the tree.
   * @param string $uri
   *   The link URI derived from the tree path.
   * @param int $weight
   *   The link's position within its parent.
   * @param bool $expanded
   *   Whether the link should be expanded (it has children).
   * @param array $extra
   *   Extra field values supplied for the link in the tree.
   * @param string $mode
   *   Reconciliation mode.
   * @param string $menu_name
   *   Menu machine name, for reporting.
   */
  protected function reconcileLink(MenuLinkContentInterface $link, string $uri, int $weight, bool $expanded, array $extra, string $mode, string $menu_name): void {
    if ($mode === self::MODE_SAFE) {
      $this->reporter->skipped($this->t('Menu link "@title" already exists in "@menu" - skipped.', [
        '@title' => $link->getTitle(),
        '@menu' => $menu_name,
      ]));

      return;
    }

    $values = $extra + [
      'link' => ['uri' => $uri],
      'weight' => $weight,
      'expanded' => $expanded,
    ];

    foreach ($values as $field => $value) {
      $link->set($field, $value);
    }

    $link->save();

    $this->reporter->updated($this->t('Updated menu link "@title" (id: @id) in "@menu".', [
      '@title' => $link->getTitle(),
      '@id' => $link->id(),
      '@menu' => $menu_name,
    ]));
  }

  /**
   * Index all links in a menu by parent plugin ID and title.
   *
   * @param string $menu_name
   *   Menu machine name.
   *
   * @return array<string, array<string, \Drupal\menu_link_content\MenuLinkContentInterface>>
   *   Links indexed as [parent plugin ID][title] => link, where the top level
   *   uses '' as the parent key. When several links share a title under the
   *   same parent, the index holds the first loaded.
   */
  protected function indexLinksByParent(string $menu_name): array {
    $storage = $this->entityTypeManager->getStorage('menu_link_content');
    $index = [];

    foreach ($storage->loadByProperties(['menu_name' => $menu_name]) as $link) {
      $index[$link->getParentId()][$link->getTitle()] ??= $link;
    }

    return $index;
  }

  /**
   * Delete links absent from the supplied tree during a sync.
   *
   * @param string $menu_name
   *   Menu machine name.
   * @param array $tree
   *   The tree that was reconciled.
   * @param array<int|string, bool> $kept
   *   Set of kept link IDs.
   */
  protected function syncDeleteLinks(string $menu_name, array $tree, array $kept): void {
    if ($tree === []) {
      $this->reporter->skipped($this->t('Refused to delete every link in "@menu" from an empty sync tree; use deleteAll() to clear it intentionally.', [
        '@menu' => $menu_name,
      ]), severity: Reporter::SEVERITY_WARNING);

      return;
    }

    $storage = $this->entityTypeManager->getStorage('menu_link_content');

    foreach ($storage->loadByProperties(['menu_name' => $menu_name]) as $id => $link) {
      if (isset($kept[$id])) {
        continue;
      }

      $this->reporter->deleted($this->t('Deleted menu link "@title" (id: @id) from "@menu".', [
        '@title' => $link->getTitle(),
        '@id' => $link->id(),
        '@menu' => $menu_name,
      ]));
      $link->delete();
    }
  }

  /**
   * Export a menu to the nested tree accepted by createTree().
   *
   * Sibling links that share a title cannot both be represented and are
   * reported with a warning during export. The same applies to links nested
   * under a link that a module defines. A disabled link is exported with an
   * 'enabled' value of FALSE.
   *
   * @code
   * // Snapshot structure as data:
   * $tree = Helper::menu()->exportTree('main');
   *
   * // Render as ready-to-paste PHP or YAML:
   * $php = Helper::menu()->exportTree('main', Menu::FORMAT_PHP);
   * $yaml = Helper::menu()->exportTree('main', Menu::FORMAT_YAML);
   * @endcode
   *
   * @param string $menu_name
   *   Menu machine name.
   * @param string $format
   *   Output format: self::FORMAT_ARRAY (default), self::FORMAT_PHP or
   *   self::FORMAT_YAML.
   *
   * @return array|string
   *   The nested tree array, or a rendered PHP/YAML string.
   */
  public function exportTree(string $menu_name, string $format = self::FORMAT_ARRAY): array|string {
    $storage = $this->entityTypeManager->getStorage('menu_link_content');

    $children_by_parent = [];
    foreach ($storage->loadByProperties(['menu_name' => $menu_name]) as $link) {
      $children_by_parent[$link->getParentId()][] = $link;
    }

    foreach ($children_by_parent as &$links) {
      usort($links, $this->compareLinks(...));
    }
    unset($links);

    $tree = $this->buildMenuTree($children_by_parent, '');
    $this->reportUnreachableLinks($children_by_parent);

    return $this->formatTree($tree, $format);
  }

  /**
   * Build a nested menu tree from links grouped by parent.
   *
   * @param array $children_by_parent
   *   Menu link entities keyed by parent plugin ID, each level ordered by
   *   weight then title.
   * @param string $parent_id
   *   Parent menu link plugin ID whose level is being built ('' for the top
   *   level).
   *
   * @return array
   *   Nested tree keyed by link title, matching the structure accepted by
   *   createTree(). Enabled leaf links map to a path string; other links map to
   *   an array with 'path', 'enabled' when disabled, and 'children' when there
   *   are any.
   */
  protected function buildMenuTree(array $children_by_parent, string $parent_id): array {
    $tree = [];

    foreach ($children_by_parent[$parent_id] ?? [] as $link) {
      $title = $link->getTitle();

      if (isset($tree[$title])) {
        $this->reporter->skipped($this->t('Menu links share the title "@title" at the same level; the exported tree can only keep one.', [
          '@title' => $title,
        ]), severity: Reporter::SEVERITY_WARNING);
      }

      $item = $link->get('link')->first();
      $path = $item === NULL ? '' : $this->uriToPath((string) $item->get('uri')->getValue());
      $children = $this->buildMenuTree($children_by_parent, 'menu_link_content:' . $link->uuid());

      $leaf = ['path' => $path];

      if (!$link->isEnabled()) {
        $leaf['enabled'] = FALSE;
      }

      if ($children !== []) {
        $leaf['children'] = $children;
      }

      $tree[$title] = $leaf === ['path' => $path] ? $path : $leaf;
    }

    return $tree;
  }

  /**
   * Report the links that the exported tree cannot hold.
   *
   * The tree starts at the top level and nests under custom links only, so it
   * leaves out a link whose ancestor is a link that a module defines.
   *
   * @param array $children_by_parent
   *   Menu link entities keyed by parent plugin ID.
   */
  protected function reportUnreachableLinks(array $children_by_parent): void {
    $parent_ids = [''];

    while ($parent_ids !== []) {
      $parent_id = array_pop($parent_ids);

      foreach ($children_by_parent[$parent_id] ?? [] as $link) {
        $parent_ids[] = 'menu_link_content:' . $link->uuid();
      }

      unset($children_by_parent[$parent_id]);
    }

    foreach ($children_by_parent as $links) {
      foreach ($links as $link) {
        $this->reporter->skipped($this->t('Menu link "@title" (id: @id) is nested under a link that is not a custom menu link; the exported tree leaves it out.', [
          '@title' => $link->getTitle(),
          '@id' => $link->id(),
        ]), severity: Reporter::SEVERITY_WARNING);
      }
    }
  }

  /**
   * Compare 2 menu links by weight, then by title.
   *
   * @param \Drupal\menu_link_content\MenuLinkContentInterface $a
   *   First menu link.
   * @param \Drupal\menu_link_content\MenuLinkContentInterface $b
   *   Second menu link.
   *
   * @return int
   *   Negative, zero or positive per the usort() contract.
   */
  protected function compareLinks(MenuLinkContentInterface $a, MenuLinkContentInterface $b): int {
    return $this->compareByWeight($a->getWeight(), $a->getTitle(), $b->getWeight(), $b->getTitle());
  }

  /**
   * Delete all menu links from a menu.
   *
   * @code
   * Helper::menu()->deleteAll('main');
   * @endcode
   *
   * @param string $menu_name
   *   Menu machine name.
   *
   * @return string|null
   *   Status message when finished, or NULL while in progress.
   */
  public function deleteAll(string $menu_name): ?string {
    return $this->batchEntity('menu_link_content', NULL, function ($link): void {
      $link->delete();
    }, ['menu_name' => $menu_name], status: Reporter::DELETED);
  }

  // phpcs:disable Drupal.Commenting.Deprecated.DeprecatedWrongSeeUrlFormat, Drupal.Semantics.FunctionTriggerError.TriggerErrorSeeUrlFormat

  /**
   * Delete all menu links from a menu.
   *
   * @param string $menu_name
   *   Menu machine name.
   *
   * @return string|null
   *   Status message when finished, or NULL while in progress.
   *
   * @deprecated in drupal_helpers:2.5.0 and is removed from drupal_helpers:3.0.0. Use
   *   ::deleteAll() instead.
   *
   * @see https://github.com/drevops/drupal_helpers#menu
   */
  public function deleteTree(string $menu_name): ?string {
    @trigger_error('Menu::deleteTree() is deprecated in drupal_helpers:2.5.0 and is removed from drupal_helpers:3.0.0. Use Menu::deleteAll() instead. See https://github.com/drevops/drupal_helpers#menu', E_USER_DEPRECATED);

    return $this->deleteAll($menu_name);
  }

  // phpcs:enable Drupal.Commenting.Deprecated.DeprecatedWrongSeeUrlFormat, Drupal.Semantics.FunctionTriggerError.TriggerErrorSeeUrlFormat

  /**
   * Find a menu link by title.
   *
   * Returns the first matching menu link.
   *
   * @code
   * $link = Helper::menu()->find('About', 'main');
   * @endcode
   *
   * @param string $title
   *   Menu link title.
   * @param string|null $menu_name
   *   Menu machine name. If NULL, searches all menus.
   *
   * @return \Drupal\menu_link_content\MenuLinkContentInterface|null
   *   Menu link entity or NULL if not found.
   */
  public function find(string $title, ?string $menu_name = NULL): ?MenuLinkContentInterface {
    $properties = ['title' => $title];

    if ($menu_name !== NULL) {
      $properties['menu_name'] = $menu_name;
    }

    $links = $this->entityTypeManager->getStorage('menu_link_content')->loadByProperties($properties);

    return $links ? reset($links) : NULL;
  }

  /**
   * Find a menu link by properties.
   *
   * @code
   * $link = Helper::menu()->findItem('main', ['title' => 'About']);
   * @endcode
   *
   * @param string $menu_name
   *   Menu machine name.
   * @param array $properties
   *   Properties to match (e.g., ['title' => 'About']).
   *
   * @return \Drupal\menu_link_content\MenuLinkContentInterface|null
   *   First matching menu link or NULL.
   */
  public function findItem(string $menu_name, array $properties): ?MenuLinkContentInterface {
    $storage = $this->entityTypeManager->getStorage('menu_link_content');
    $properties['menu_name'] = $menu_name;
    $links = $storage->loadByProperties($properties);

    return $links ? reset($links) : NULL;
  }

  /**
   * Update properties on an existing menu link found by properties.
   *
   * A missing menu link is skipped with a warning.
   *
   * @code
   * Helper::menu()->updateItem('main', ['title' => 'About'], [
   *   'path' => '/about-us',
   *   'weight' => 5,
   * ]);
   * @endcode
   *
   * @param string $menu_name
   *   Menu machine name.
   * @param array $properties
   *   Properties to find the existing link (e.g., ['title' => 'About']).
   * @param array $updates
   *   Field values to update on the found link. A 'path' key sets the link
   *   URI.
   *
   * @return \Drupal\menu_link_content\MenuLinkContentInterface|null
   *   Updated link or NULL if not found.
   */
  public function updateItem(string $menu_name, array $properties, array $updates): ?MenuLinkContentInterface {
    $link = $this->findItem($menu_name, $properties);

    if (!$link instanceof MenuLinkContentInterface) {
      $this->reporter->skipped($this->t('Menu link not found in "@menu" - skipped.', [
        '@menu' => $menu_name,
      ]), severity: Reporter::SEVERITY_WARNING);

      return NULL;
    }

    foreach ($updates as $field => $value) {
      if ($field === 'path') {
        $link->set('link', ['uri' => $this->pathToUri($value)]);
      }
      else {
        $link->set($field, $value);
      }
    }

    $link->save();

    $this->reporter->updated($this->t('Updated menu link "@title" (id: @id) in "@menu".', [
      '@title' => $link->getTitle(),
      '@id' => $link->id(),
      '@menu' => $menu_name,
    ]));

    return $link;
  }

}
