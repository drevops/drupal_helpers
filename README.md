<div align="center">
  <a href="https://www.drupal.org/project/drupal_helpers" rel="noopener">
  <img width=200px height=200px src="logo.png" alt="Drupal Helpers logo"></a>
</div>

<h1 align="center">Drupal Helpers</h1>
<h3 align="center">Write less Drupal code</h3>

<div align="center">

[![GitHub Issues](https://img.shields.io/github/issues/drevops/drupal_helpers.svg)](https://github.com/drevops/drupal_helpers/issues)
[![GitHub Pull Requests](https://img.shields.io/github/issues-pr/drevops/drupal_helpers.svg)](https://github.com/drevops/drupal_helpers/pulls)
[![Build, test and deploy](https://github.com/drevops/drupal_helpers/actions/workflows/test.yml/badge.svg)](https://github.com/drevops/drupal_helpers/actions/workflows/test.yml)
[![codecov](https://codecov.io/gh/drevops/drupal_helpers/graph/badge.svg)](https://codecov.io/gh/drevops/drupal_helpers)
![GitHub release (latest by date)](https://img.shields.io/github/v/release/drevops/drupal_helpers)
![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-orange.svg)
![Renovate](https://img.shields.io/badge/renovate-enabled-green?logo=renovatebot)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/drevops/drupal_helpers/badge)](https://scorecard.dev/viewer/?uri=github.com/drevops/drupal_helpers)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/18516/badge)](https://www.bestpractices.dev/projects/18516)

![PHP 8.3](https://img.shields.io/badge/PHP-8.3-777BB4.svg)
![PHP 8.4](https://img.shields.io/badge/PHP-8.4-777BB4.svg)
![PHP 8.5](https://img.shields.io/badge/PHP-8.5-777BB4.svg)
![Drupal 11](https://img.shields.io/badge/Drupal-11-006AA9.svg)
![Drupal 12](https://img.shields.io/badge/Drupal-12-004B7A.svg)

[![Vortex Ecosystem](https://img.shields.io/badge/%F0%9F%8C%80-Vortex%20Ecosystem-2C5A68?style=for-the-badge&labelColor=65ACBC)](https://github.com/drevops/vortex)

</div>

---

**Drupal Helpers** gives Drupal developers 1-line helpers for deploy and update hooks. Create taxonomy trees, fields, menus, redirects, users and config during a deployment, without writing the entity API code by hand.

## Features

- **Static facade** - Call every helper from a deploy hook through the `Helper` class, with 1 `use` statement.
- **Batch processing** - Pass the hook's `$sandbox` array to split bulk updates, deletions and CSV imports across requests.
- **Operation reporting** - Return a 1-line tally of what a run created, updated, skipped, deleted or failed.
- **13 content and config helpers** - Manage taxonomy, menus, blocks, displays, fields, entities, config, modules, users, roles, redirects, URL aliases and translations.
- **Drupal services** - Inject, override or decorate any helper through Drupal's service container.
- **Module requirement checks** - Get an exception that names each module a helper needs and the site lacks.

## Installation

```bash
composer require drupal/drupal_helpers
drush pm:install drupal_helpers
```

## Post-installation

1. Add a deploy hook, such as `my_module_deploy_001()`, to the `my_module.deploy.php` file of your module.
2. Call the helpers from the hook through the `Helper` facade, as the following sections show.
3. Run `drush deploy`, which runs the hook.

Drupal Helpers has no settings page and no permissions.

### Call a helper

Access every helper through a static method on `Helper`, such as `Helper::term()` or `Helper::config()`. The facade resolves each service by its container name, so a deploy hook needs only 1 `use` statement:

```php
use Drupal\drupal_helpers\Helper;

// Simple - no sandbox:
Helper::term()->createTree('topics', $tree);
Helper::field()->delete('node', 'field_old');

// Batched - with sandbox:
function my_module_deploy_001(array &$sandbox): ?string {
  return Helper::entity($sandbox)->deleteAll('node', 'article');
}
```

### Batch a large job

Pass the `$sandbox` array from your deploy hook, and a batched method processes 50 items per request. It tracks `$sandbox['#finished']` for you:

```php
// Batch-update every article node:
function my_module_deploy_001(array &$sandbox): ?string {
  return Helper::entity($sandbox)->batchEntity('node', 'article', function ($node) {
    $node->set('field_migrated', TRUE);
    $node->save();
  });
}

// Batch-delete all articles:
function my_module_deploy_002(array &$sandbox): ?string {
  return Helper::entity($sandbox)->deleteAll('node', 'article');
}

// Batch-process arbitrary items with a callback:
function my_module_deploy_003(array &$sandbox): ?string {
  $emails = ['user1@example.com', 'user2@example.com', /* ... hundreds more */];
  return Helper::user($sandbox)->batch($emails, function ($email) {
    Helper::user()->create($email, ['editor']);
  }, 'users');
}
```

The following methods run in batches:

- `deleteAll()` of the entity, term, menu, redirect and alias helpers
- `createMultiple()`, `update()`, `batchQuery()` and `batchSetField()` of the entity helper
- `importFromCsv()` and `deleteFromCsv()` of the redirect and alias helpers
- `batch()` and `batchEntity()` of every helper except config, display, module and translation, which take no sandbox

Every other method does its work in 1 request. To change the batch size, pass it after the sandbox, such as `Helper::entity($sandbox, 200)`.

A deploy hook can make several batched calls. They run in order, and each call starts after the call before it finishes:

```php
function my_module_deploy_004(array &$sandbox): ?string {
  Helper::entity($sandbox)->update('node', ['type' => 'article'], ['status' => 0]);
  Helper::term($sandbox)->deleteAll('legacy_tags');
  return Helper::report();
}
```

### Create and export trees

`createTree()` on the term and menu helpers takes a nested array. It matches each item to an existing one by name and parent. The `mode` argument sets what happens to the terms or links that the site already has:

| Mode | Items the site lacks | Items the site has | Items the tree leaves out |
| --- | --- | --- | --- |
| `MODE_SAFE` (default) | Created | Kept as they are | Kept |
| `MODE_UPDATE` | Created | Updated from the tree | Kept |
| `MODE_SYNC` | Created | Updated from the tree | Deleted |

An update gives the existing items the order of the tree. For a menu link, it also sets the path, the expanded state and any extra fields in the tree. A link without an `enabled` value in the tree stays enabled or disabled as it is on the site. `MODE_SYNC` with an empty tree deletes nothing and reports a warning.

`exportTree()` returns the tree as an array, or as text with `FORMAT_PHP` or `FORMAT_YAML`. The mode and format constants belong to the helper class, so import `Menu` or `Term` to use them:

```php
use Drupal\drupal_helpers\Helper;
use Drupal\drupal_helpers\Helpers\Menu;

// On the site that has the menu, print it as PHP:
print Helper::menu()->exportTree('main', Menu::FORMAT_PHP);

// In your deploy hook, pass the printed tree to createTree():
Helper::menu()->createTree('main', [
  'Home' => '/',
  'News' => [
    'path' => '/news',
    'enabled' => FALSE,
  ],
], Menu::MODE_UPDATE);
```

The exported tree holds names, nesting and order, plus the path and the disabled state of each menu link. The export reports a warning for each of these items:

- A menu link nested under a link that a module defines. The tree leaves it out.
- Sibling menu links with the same title, or sibling terms that have children and the same name. The tree keeps only the last of them.
- An unpublished term. The tree holds the term without its status.

A term with several parents appears under its first parent only.

Check the warnings before you pass an exported tree to `MODE_SYNC`, because it deletes the links and terms that the tree leaves out.

### Import and export CSV files

The redirect and alias helpers read and write CSV files without a header row. The following table lists the columns, in order:

| Column | Redirects | Aliases |
| --- | --- | --- |
| 1 | Source path, with an optional query | System path |
| 2 | Target path or URL | Alias |
| 3 | Optional: status code 301 (default), 302, 303, 307 or 308 | Optional: language code |
| 4 | Optional: language code | None |
| 5 | Optional: `0` to disable the redirect | None |

An empty language column or `und` means that the redirect or alias applies to all languages. An export writes `und`. For example, this redirect file holds an enabled redirect and a disabled one:

```text
old-page,/new-page
page?id=2,/new,301,und,0
```

`importFromCsv()` creates a redirect or alias for each row, or updates the existing one. A redirect row matches an existing redirect by its path, query and language. Without a `0` in column 5, a new redirect is enabled and an existing one keeps its state.

`deleteFromCsv()` reads a file with the same columns, and uses only column 1 and the language. The row `page?id=2` deletes the redirect for that query only. The row `page` deletes the redirects for `page` with any query. An empty language column matches only the redirects and aliases that apply to all languages.

To add a redirect for a source with a query, import a CSV file. `Helper::redirect()->create()` takes a source path without a query.

Exports use the quoting of the CSV standard, RFC 4180, which doubles a quote inside a quoted cell. In a file that doesn't follow the standard, an import also accepts a backslash before a quote. An export puts a `'` before text that a spreadsheet would run as a formula, and an import removes it.

### Report what a run changed

Every helper feeds a shared reporter. It tallies what a run created, updated, skipped, deleted or failed. It also logs each operation to the `drupal_helpers` logger channel and the messenger. Return the tally from a deploy hook with `Helper::report()`. It renders as 1 line in Drush and `update.php`, then resets for the next hook:

```php
use Drupal\drupal_helpers\Helper;

function my_module_deploy_001(array &$sandbox): ?string {
  Helper::term()->createTree('topics', $large_tree);
  // e.g. "Created 12, skipped 3."
  return Helper::report();
}
```

To keep `batch()`, `batchEntity()`, `batchQuery()` or `batchSetField()` going past failed items, pass `continue_on_error: TRUE`. Each failure counts under `failed`, and 1 warning lists the first 10 failed items with their errors.

### When a target is missing

All helpers follow the same rules for a missing target and bad input:

- A lookup such as `find()`, `findItem()` or `findByPath()` returns `NULL` and reports nothing.
- A method that changes something, such as `delete()`, `updateItem()` or `grantPermissions()`, reports a skip at warning severity when its target doesn't exist. It returns `NULL`, `FALSE`, `0`, an empty array or nothing, and the deploy hook carries on.
- Invalid input, such as an unknown permission or tree mode, throws an `InvalidArgumentException`. The exception is a CSV import, which counts an invalid row as failed and moves on to the next row.
- A missing CSV file or config YAML file, or a config file with invalid YAML, throws a `RuntimeException`.

### What a delete includes

Some calls delete more than their arguments name:

- `Helper::entity()->deleteAll('user')` also deletes the nodes and comments of each deleted account. Before the first deletion, a warning gives the number of nodes and comments. The accounts with the IDs 0 and 1 stay.
- `Helper::redirect()->deleteBySource('page')` deletes the redirects for `page` with any query, such as `page?id=2`.
- `Helper::module()->uninstall('my_module')` also uninstalls the modules that depend on `my_module`.

### What the helpers cover

The helpers cover these deploy hook operations:

- Create taxonomy term trees (flat or nested) with safe, update and sync reconciliation modes, plus export back to PHP or YAML.
- Build menu link hierarchies from arrays with the same reconciliation modes and export.
- Place theme blocks and create or delete block content.
- Set or hide components on entity form and view displays.
- Create fields with display defaults, attach them to more bundles and delete fields or instances with automatic data purging.
- Create, update and delete entities of any type, and process the results of an entity query.
- Set, read and delete config values, and import config YAML from modules.
- Install and uninstall modules, including force-removal of orphaned modules whose code is gone.
- Create users with roles and generated passwords, and assign or remove roles.
- Create and delete roles, and grant or revoke permissions. Unknown permissions are rejected.
- Create, export, import (CSV round trip), delete and clean up redirects.
- Create, find, update, export, import (CSV round trip) and clean up URL aliases, with core only.
- Add or update interface translations, with context support.

### Use a helper in your own service

Every helper is a Drupal service registered in `drupal_helpers.services.yml`. Inject, override or decorate it through Drupal's dependency injection container:

```yaml
# Use a helper as a dependency in your own service:
services:
  my_module.migrator:
    class: Drupal\my_module\Migrator
    arguments: ['@drupal_helpers.term', '@drupal_helpers.entity']
```

### Helpers that need a module

The following helpers need a module:

- Alias needs `path_alias`.
- Block needs `block`. Its block content methods also need `block_content`, and throw a `RuntimeException` without it.
- Field needs `field`.
- Menu needs `menu_link_content`.
- Redirect needs the contributed [Redirect](https://www.drupal.org/project/redirect) module.
- Role needs `user`.
- Term needs `taxonomy`.
- Translation needs `locale`.
- User needs `user`.

When you access 1 of these helpers through the facade, the facade throws a `RuntimeException` that names each missing module.

## Additional requirements

None.

## Recommended modules

None.

## Similar projects

None.

## Supporting this project

- [GitHub Sponsors](https://github.com/sponsors/drevops) - Sponsor the development of Drupal Helpers.

## Community documentation

None.

## Available methods

| Helper | Description |
| --- | --- |
| [Alias](#alias) | URL alias helpers for deploy hooks. |
| [Block](#block) | Block placement and block content helpers for deploy hooks. |
| [Config](#config) | Configuration helpers for deploy hooks. |
| [Display](#display) | Entity form and view display helpers for deploy hooks. |
| [Entity](#entity) | Entity helpers for deploy hooks. |
| [Field](#field) | Field helpers for deploy hooks. |
| [Menu](#menu) | Menu link helpers for deploy hooks. |
| [Module](#module) | Module install and uninstall helpers for deploy hooks. |
| [Redirect](#redirect) | Redirect helpers for deploy hooks. |
| [Role](#role) | Role and permission helpers for deploy hooks. |
| [Term](#term) | Taxonomy term helpers for deploy hooks. |
| [Translation](#translation) | Interface translation helpers for deploy hooks. |
| [User](#user) | User helpers for deploy hooks. |

---

### Alias

[Source](src/Helpers/Alias.php)

>  URL alias helpers for deploy hooks.

<details>
  <summary>Create a URL alias.<br/><code>create(string $path, string $alias, ?string $langcode = NULL, bool $skip_existing = TRUE): PathAliasInterface</code></summary>

```php
Helper::alias()->create('/node/1', '/about-us');
Helper::alias()->create('/node/2', '/a-propos', 'fr');
```

</details>

<details>
  <summary>Create multiple URL aliases.<br/><code>createMultiple(array $aliases): int</code></summary>

```php
Helper::alias()->createMultiple([
  ['path' => '/node/1', 'alias' => '/about-us'],
  ['path' => '/node/2', 'alias' => '/a-propos', 'langcode' => 'fr'],
]);
```

</details>

<details>
  <summary>Find an alias by system path.<br/><code>findByPath(string $path, ?string $langcode = NULL): ?PathAliasInterface</code></summary>

```php
$alias = Helper::alias()->findByPath('/node/1');
```

</details>

<details>
  <summary>Find an alias by its alias string.<br/><code>findByAlias(string $alias, ?string $langcode = NULL): ?PathAliasInterface</code></summary>

```php
$alias = Helper::alias()->findByAlias('/about-us');
```

</details>

<details>
  <summary>Rename the alias for a system path.<br/><code>updateByPath(string $path, string $alias, ?string $langcode = NULL): ?PathAliasInterface</code></summary>

```php
Helper::alias()->updateByPath('/node/1', '/about-us');
```

</details>

<details>
  <summary>Retarget an alias to a new system path.<br/><code>updateByAlias(string $alias, string $path, ?string $langcode = NULL): ?PathAliasInterface</code></summary>

```php
Helper::alias()->updateByAlias('/about-us', '/node/5');
```

</details>

<details>
  <summary>Delete aliases by system path.<br/><code>deleteByPath(string $path, ?string $langcode = NULL): int</code></summary>

```php
Helper::alias()->deleteByPath('/node/1');
```

</details>

<details>
  <summary>Delete aliases by their alias string.<br/><code>deleteByAlias(string $alias, ?string $langcode = NULL): int</code></summary>

```php
Helper::alias()->deleteByAlias('/about-us');
```

</details>

<details>
  <summary>Delete all URL aliases.<br/><code>deleteAll(): ?string</code></summary>

```php
Helper::alias()->deleteAll();
```

</details>

<details>
  <summary>Export all URL aliases to a CSV file.<br/><code>exportToCsv(string $file_path): string</code></summary>

```php
Helper::alias()->exportToCsv('/path/to/aliases.csv');
```

</details>

<details>
  <summary>Import URL aliases from a CSV file.<br/><code>importFromCsv(string $file_path): ?string</code></summary>

```php
Helper::alias()->importFromCsv('/path/to/aliases.csv');

// With sandbox for large files:
function my_module_deploy_001(array &$sandbox): ?string {
  return Helper::alias($sandbox)->importFromCsv('/path/to/aliases.csv');
}
```

</details>

<details>
  <summary>Delete URL aliases listed in a CSV file.<br/><code>deleteFromCsv(string $file_path): ?string</code></summary>

```php
Helper::alias()->deleteFromCsv('/path/to/remove.csv');

// With sandbox for large files:
function my_module_deploy_001(array &$sandbox): ?string {
  return Helper::alias($sandbox)->deleteFromCsv('/path/to/remove.csv');
}
```

</details>


### Block

[Source](src/Helpers/Block.php)

>  Block placement and block content helpers for deploy hooks.

<details>
  <summary>Place a plugin block into a theme region.<br/><code>place(string $plugin_id, string $theme, string $region, array $options = [], bool $skip_existing = TRUE): ?EntityInterface</code></summary>

```php
Helper::block()->place('system_powered_by_block', 'olivero', 'footer', [
  'weight' => 10,
]);

// With visibility conditions:
Helper::block()->place('system_branding_block', 'olivero', 'header', [
  'visibility' => [
    'request_path' => [
      'id' => 'request_path',
      'pages' => '/admin/*',
      'negate' => TRUE,
    ],
  ],
]);
```

</details>

<details>
  <summary>Place multiple plugin blocks.<br/><code>placeMultiple(array $blocks): int</code></summary>

```php
Helper::block()->placeMultiple([
  [
    'plugin' => 'system_powered_by_block',
    'theme' => 'olivero',
    'region' => 'footer',
  ],
  [
    'plugin' => 'system_branding_block',
    'theme' => 'olivero',
    'region' => 'header',
    'options' => ['weight' => -10],
  ],
]);
```

</details>

<details>
  <summary>Remove a placed block.<br/><code>remove(string $id): bool</code></summary>

```php
Helper::block()->remove('olivero_system_powered_by_block');
```

</details>

<details>
  <summary>Create a block content entity.<br/><code>createContent(string $bundle, array $values = [], bool $skip_existing = TRUE): ?EntityInterface</code></summary>

```php
Helper::block()->createContent('basic', [
  'info' => 'Footer contact',
  'body' => 'Call us on 1234',
]);
```

</details>

<details>
  <summary>Create multiple block content entities.<br/><code>createContentMultiple(array $blocks): int</code></summary>

```php
Helper::block()->createContentMultiple([
  ['type' => 'basic', 'info' => 'Footer contact', 'body' => 'Call us'],
  ['type' => 'basic', 'info' => 'Opening hours', 'body' => '9am - 5pm'],
]);
```

</details>

<details>
  <summary>Delete block content by info label.<br/><code>deleteContent(string $info, ?string $bundle = NULL): int</code></summary>

```php
Helper::block()->deleteContent('Footer contact');
Helper::block()->deleteContent('Footer contact', 'basic');
```

</details>


### Config

[Source](src/Helpers/Config.php)

>  Configuration helpers for deploy hooks.

<details>
  <summary>Set a value in a configuration object, optionally guarded.<br/><code>set(string $config_name, string $key, mixed $value, mixed $expected = self::NO_EXPECTED): string</code></summary>

```php
// Unconditional write:
Helper::config()->set('system.site', 'name', 'My Site');
// Guarded - applies only while the live value is still 'Old Name':
return Helper::config()->set('system.site', 'name', 'New Name', 'Old Name');
```

</details>

<details>
  <summary>Get a value from a configuration object.<br/><code>get(string $config_name, string $key): mixed</code></summary>

```php
$site_name = Helper::config()->get('system.site', 'name');
```

</details>

<details>
  <summary>Delete a configuration object.<br/><code>delete(string $config_name): void</code></summary>

```php
Helper::config()->delete('my_module.settings');
```

</details>

<details>
  <summary>Import a config from a module's config/install directory.<br/><code>import(string $module, string $config_name, string $subdirectory = 'install'): void</code></summary>

```php
Helper::config()->import('my_module', 'views.view.my_view');
Helper::config()->import('my_module', 'node.type.page', 'optional');
```

</details>

<details>
  <summary>Import multiple configs from a module.<br/><code>importMultiple(string $module, array $config_names, string $subdirectory = 'install'): void</code></summary>

```php
Helper::config()->importMultiple('my_module', [
  'views.view.my_view',
  'field.storage.node.field_custom',
]);
```

</details>

<details>
  <summary>Set the site front page.<br/><code>setFrontPage(string $path): void</code></summary>

```php
Helper::config()->setFrontPage('/node/1');
```

</details>


### Display

[Source](src/Helpers/Display.php)

>  Entity form and view display helpers for deploy hooks.

<details>
  <summary>Set a widget component on an entity form display.<br/><code>setFormComponent(string $entity_type, string $bundle, string $mode, string $field_name, array $options = []): EntityDisplayInterface</code></summary>

```php
Helper::display()->setFormComponent('node', 'article', 'default', 'field_subtitle', [
  'type' => 'string_textfield',
  'weight' => 5,
]);
```

</details>

<details>
  <summary>Set a formatter component on an entity view display.<br/><code>setViewComponent(string $entity_type, string $bundle, string $mode, string $field_name, array $options = []): EntityDisplayInterface</code></summary>

```php
Helper::display()->setViewComponent('node', 'article', 'teaser', 'field_subtitle', [
  'type' => 'string',
  'label' => 'hidden',
  'weight' => 5,
]);
```

</details>

<details>
  <summary>Hide a component on an entity form display.<br/><code>hideFormComponent(string $entity_type, string $bundle, string $mode, string $field_name): EntityDisplayInterface</code></summary>

```php
Helper::display()->hideFormComponent('node', 'article', 'default', 'field_subtitle');
```

</details>

<details>
  <summary>Hide a component on an entity view display.<br/><code>hideViewComponent(string $entity_type, string $bundle, string $mode, string $field_name): EntityDisplayInterface</code></summary>

```php
Helper::display()->hideViewComponent('node', 'article', 'teaser', 'field_subtitle');
```

</details>


### Entity

[Source](src/Helpers/Entity.php)

>  Entity helpers for deploy hooks.

<details>
  <summary>Create an entity of a given type and bundle.<br/><code>create(string $entity_type, string $bundle, array $values, ?string $identity = NULL): EntityInterface</code></summary>

```php
Helper::entity()->create('node', 'article', [
  'title' => 'Welcome',
  'body' => 'Hello world',
]);

// Skip re-creating an entity that already has the same identity value:
Helper::entity()->create('node', 'article', [
  'title' => 'Welcome',
], identity: 'title');
```

</details>

<details>
  <summary>Create multiple entities with optional sandbox batching.<br/><code>createMultiple(string $entity_type, string $bundle, array $rows, ?string $identity = NULL): ?string</code></summary>

```php
$rows = [
  ['title' => 'Page one'],
  ['title' => 'Page two'],
];
Helper::entity()->createMultiple('node', 'article', $rows, identity: 'title');

// With sandbox for large datasets:
function my_module_deploy_001(array &$sandbox): ?string {
  return Helper::entity($sandbox)->createMultiple('node', 'article', $rows, identity: 'title');
}
```

</details>

<details>
  <summary>Update entities matched by a set of properties.<br/><code>update(string $entity_type, array $properties, array $values): ?string</code></summary>

```php
Helper::entity()->update('node', ['type' => 'article'], ['status' => 0]);

// With sandbox for large datasets:
function my_module_deploy_001(array &$sandbox): ?string {
  return Helper::entity($sandbox)->update('node', ['type' => 'article'], ['status' => 0]);
}
```

</details>

<details>
  <summary>Delete all entities of a given type and optional bundle.<br/><code>deleteAll(string $entity_type, ?string $bundle = NULL): ?string</code></summary>

```php
Helper::entity()->deleteAll('node', 'article');

// With sandbox for large datasets:
function my_module_deploy_001(array &$sandbox): ?string {
  return Helper::entity($sandbox)->deleteAll('node', 'article');
}
```

</details>

<details>
  <summary>Process entities matching an entity query with optional sandbox batching.<br/><code>batchQuery(QueryInterface $query, callable $callback, bool $continue_on_error = FALSE, ?string $status = Reporter::PROCESSED): ?string</code></summary>

```php
// Migrate a value on every legacy article, tolerating per-item failures:
function my_module_deploy_001(array &$sandbox): ?string {
  $query = \Drupal::entityQuery('node')
    ->condition('type', 'article')
    ->condition('field_legacy', 1);
  return Helper::entity($sandbox)->batchQuery($query, function ($node): void {
    $node->set('field_migrated', TRUE);
    $node->save();
  }, continue_on_error: TRUE);
}
```

</details>

<details>
  <summary>Set a field value on every entity matching an entity query.<br/><code>batchSetField(QueryInterface $query, string $field_name, mixed $value, bool $continue_on_error = FALSE): ?string</code></summary>

```php
// Archive every article:
function my_module_deploy_001(array &$sandbox): ?string {
  $query = \Drupal::entityQuery('node')->condition('type', 'article');
  return Helper::entity($sandbox)->batchSetField($query, 'field_status', 'archived');
}
```

</details>


### Field

[Source](src/Helpers/Field.php)

>  Field helpers for deploy hooks.

<details>
  <summary>Create a field storage and instance on a bundle from a settings array.<br/><code>create(string $entity_type, string $bundle, string $field_name, array $settings): FieldConfigInterface</code></summary>

```php
Helper::field()->create('node', 'article', 'field_subtitle', [
  'type' => 'string',
  'label' => 'Subtitle',
]);
```

</details>

<details>
  <summary>Attach an existing field storage to one or more additional bundles.<br/><code>attachToBundles(string $entity_type, array $bundles, string $field_name): array</code></summary>

```php
Helper::field()->attachToBundles('node', ['page', 'landing'], 'field_subtitle');
```

</details>

<details>
  <summary>Delete a field from every bundle of an entity type and purge its data.<br/><code>delete(string $entity_type, string $field_name): void</code></summary>

```php
Helper::field()->delete('node', 'field_subtitle');
```

</details>

<details>
  <summary>Delete a field instance from a specific entity bundle.<br/><code>deleteInstance(string $entity_type, string $bundle, string $field_name): void</code></summary>

```php
Helper::field()->deleteInstance('node', 'article', 'field_subtitle');
```

</details>


### Menu

[Source](src/Helpers/Menu.php)

>  Menu link helpers for deploy hooks.

<details>
  <summary>Create menu links from a nested tree structure.<br/><code>createTree(string $menu_name, array $tree, string $mode = self::MODE_SAFE): array</code></summary>

```php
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
Helper::menu()->createTree('main', $tree);

// Reconcile: re-apply the tree to existing links and delete any not listed.
Helper::menu()->createTree('main', $tree, mode: Menu::MODE_SYNC);
```

</details>

<details>
  <summary>Export a menu to the nested tree accepted by createTree().<br/><code>exportTree(string $menu_name, string $format = self::FORMAT_ARRAY): array|string</code></summary>

```php
// Snapshot structure as data:
$tree = Helper::menu()->exportTree('main');

// Render as ready-to-paste PHP or YAML:
$php = Helper::menu()->exportTree('main', Menu::FORMAT_PHP);
$yaml = Helper::menu()->exportTree('main', Menu::FORMAT_YAML);
```

</details>

<details>
  <summary>Delete all menu links from a menu.<br/><code>deleteAll(string $menu_name): ?string</code></summary>

```php
Helper::menu()->deleteAll('main');
```

</details>

<details>
  <summary>Find a menu link by title.<br/><code>find(string $title, ?string $menu_name = NULL): ?MenuLinkContentInterface</code></summary>

```php
$link = Helper::menu()->find('About', 'main');
```

</details>

<details>
  <summary>Find a menu link by properties.<br/><code>findItem(string $menu_name, array $properties): ?MenuLinkContentInterface</code></summary>

```php
$link = Helper::menu()->findItem('main', ['title' => 'About']);
```

</details>

<details>
  <summary>Update properties on an existing menu link found by properties.<br/><code>updateItem(string $menu_name, array $properties, array $updates): ?MenuLinkContentInterface</code></summary>

```php
Helper::menu()->updateItem('main', ['title' => 'About'], [
  'path' => '/about-us',
  'weight' => 5,
]);
```

</details>


### Module

[Source](src/Helpers/Module.php)

>  Module install and uninstall helpers for deploy hooks.

<details>
  <summary>Install a module and its dependencies.<br/><code>install(string $module): string</code></summary>

```php
Helper::module()->install('pathauto');
```

</details>

<details>
  <summary>Uninstall a module.<br/><code>uninstall(string $module, ?callable $callback = NULL): string</code></summary>

```php
Helper::module()->uninstall('legacy_feature');

// Orphaned module (code removed, still in the database):
Helper::module()->uninstall('ghost_module', function (string $module): void {
  \Drupal::database()->schema()->dropTable('ghost_module_data');
});
```

</details>


### Redirect

[Source](src/Helpers/Redirect.php)

>  Redirect helpers for deploy hooks.

<details>
  <summary>Create a redirect.<br/><code>create(string $source_path, string $target_path, int $status_code = 301, bool $skip_existing = TRUE, ?string $langcode = NULL): ContentEntityInterface</code></summary>

```php
Helper::redirect()->create('old-page', '/new-page');
Helper::redirect()->create('legacy', 'https://example.com', 302);
Helper::redirect()->create('vieux', '/nouveau', langcode: 'fr');
```

</details>

<details>
  <summary>Create multiple redirects.<br/><code>createMultiple(array $redirects): int</code></summary>

```php
Helper::redirect()->createMultiple([
  ['source' => 'old-page', 'target' => '/new-page'],
  ['source' => 'legacy', 'target' => 'https://example.com', 'status_code' => 302],
  ['source' => 'vieux', 'target' => '/nouveau', 'langcode' => 'fr'],
]);
```

</details>

<details>
  <summary>Delete redirects by source path.<br/><code>deleteBySource(string $source_path, ?string $langcode = NULL): int</code></summary>

```php
Helper::redirect()->deleteBySource('old-page');
Helper::redirect()->deleteBySource('vieux', 'fr');
```

</details>

<details>
  <summary>Delete all redirect entities.<br/><code>deleteAll(): ?string</code></summary>

```php
Helper::redirect()->deleteAll();
```

</details>

<details>
  <summary>Export all redirects to a CSV file.<br/><code>exportToCsv(string $file_path): string</code></summary>

```php
Helper::redirect()->exportToCsv('/path/to/redirects.csv');
```

</details>

<details>
  <summary>Import redirects from a CSV file.<br/><code>importFromCsv(string $file_path): ?string</code></summary>

```php
Helper::redirect()->importFromCsv('/path/to/redirects.csv');

// With sandbox for large files:
function my_module_deploy_001(array &$sandbox): ?string {
  return Helper::redirect($sandbox)->importFromCsv('/path/to/redirects.csv');
}
```

</details>

<details>
  <summary>Delete redirects listed in a CSV file.<br/><code>deleteFromCsv(string $file_path): ?string</code></summary>

```php
Helper::redirect()->deleteFromCsv('/path/to/remove.csv');

// With sandbox for large files:
function my_module_deploy_001(array &$sandbox): ?string {
  return Helper::redirect($sandbox)->deleteFromCsv('/path/to/remove.csv');
}
```

</details>


### Role

[Source](src/Helpers/Role.php)

>  Role and permission helpers for deploy hooks.

<details>
  <summary>Create a user role.<br/><code>create(string $id, string $label): RoleInterface</code></summary>

```php
Helper::role()->create('editor', 'Editor');
```

</details>

<details>
  <summary>Delete a user role.<br/><code>delete(string $id): void</code></summary>

```php
Helper::role()->delete('editor');
```

</details>

<details>
  <summary>Grant permissions to a role.<br/><code>grantPermissions(string $id, array $permissions): ?RoleInterface</code></summary>

```php
Helper::role()->grantPermissions('editor', [
  'access content overview',
  'edit any article content',
]);
```

</details>

<details>
  <summary>Revoke permissions from a role.<br/><code>revokePermissions(string $id, array $permissions): ?RoleInterface</code></summary>

```php
Helper::role()->revokePermissions('editor', ['edit any article content']);
```

</details>


### Term

[Source](src/Helpers/Term.php)

>  Taxonomy term helpers for deploy hooks.

<details>
  <summary>Create terms from a nested tree structure.<br/><code>createTree(string $vocabulary, array $tree, string $mode = self::MODE_SAFE): array</code></summary>

```php
// Flat list:
Helper::term()->createTree('tags', ['News', 'Events', 'Blog']);

// Nested hierarchy:
Helper::term()->createTree('topics', [
  'Finance' => [
    'Budgets',
    'Grants',
  ],
  'Governance' => [
    'Policy' => [
      'Internal',
      'External',
    ],
    'Compliance',
  ],
  'Operations',
]);

// Reconcile: re-apply the tree to existing terms and delete any not listed.
$tree = ['Finance' => ['Budgets', 'Grants'], 'Operations'];
Helper::term()->createTree('topics', $tree, mode: Term::MODE_SYNC);
```

</details>

<details>
  <summary>Export a vocabulary to the nested tree accepted by createTree().<br/><code>exportTree(string $vocabulary, string $format = self::FORMAT_ARRAY): array|string</code></summary>

```php
// Snapshot structure as data:
$tree = Helper::term()->exportTree('topics');

// Render as ready-to-paste PHP or YAML:
$php = Helper::term()->exportTree('topics', Term::FORMAT_PHP);
$yaml = Helper::term()->exportTree('topics', Term::FORMAT_YAML);
```

</details>

<details>
  <summary>Delete all terms from a vocabulary.<br/><code>deleteAll(string $vocabulary): ?string</code></summary>

```php
Helper::term()->deleteAll('tags');
```

</details>

<details>
  <summary>Find a term by name in a vocabulary.<br/><code>find(string $name, ?string $vocabulary = NULL): ?TermInterface</code></summary>

```php
$term = Helper::term()->find('News', 'tags');
```

</details>

<details>
  <summary>Find a term by properties.<br/><code>findItem(string $vocabulary, array $properties): ?TermInterface</code></summary>

```php
$term = Helper::term()->findItem('tags', ['name' => 'News']);
```

</details>

<details>
  <summary>Update properties on an existing term found by properties.<br/><code>updateItem(string $vocabulary, array $properties, array $updates): ?TermInterface</code></summary>

```php
Helper::term()->updateItem('tags', ['name' => 'News'], [
  'name' => 'Latest news',
  'weight' => 5,
]);
```

</details>


### Translation

[Source](src/Helpers/Translation.php)

>  Interface translation helpers for deploy hooks.

<details>
  <summary>Add or update the translation of a source string for a language.<br/><code>set(string $langcode, string $source, string $translation, string $context = ''): void</code></summary>

```php
Helper::translation()->set('fr', 'Submit', 'Envoyer');
// Disambiguate a source string that carries a context:
Helper::translation()->set('fr', 'May', 'Mai', 'Long month name');
```

</details>


### User

[Source](src/Helpers/User.php)

>  User helpers for deploy hooks.

<details>
  <summary>Create a user account.<br/><code>create(string $email, array $roles = [], array $fields = [], bool $skip_existing = TRUE): UserInterface</code></summary>

```php
Helper::user()->create('admin@example.com', ['administrator']);
Helper::user()->create('editor@example.com', ['editor'], [
  'name' => 'editor1',
  'status' => 1,
]);
```

</details>

<details>
  <summary>Create multiple user accounts.<br/><code>createMultiple(array $emails, array $roles = [], array $fields = []): array</code></summary>

```php
Helper::user()->createMultiple([
  'user1@example.com',
  'user2@example.com',
], ['editor']);
```

</details>

<details>
  <summary>Assign roles to an existing user.<br/><code>assignRoles(string $user_identifier, array $roles): void</code></summary>

```php
Helper::user()->assignRoles('admin@example.com', ['administrator']);
```

</details>

<details>
  <summary>Remove roles from an existing user.<br/><code>removeRoles(string $user_identifier, array $roles): void</code></summary>

```php
Helper::user()->removeRoles('admin@example.com', ['administrator']);
```

</details>



[//]: # (END)

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for local development, building the site, checking coding standards, running the tests and submitting a change. Maintainers release new versions as [RELEASING.md](RELEASING.md) describes.

## Security

Drupal Helpers adds no routes, forms or permissions, so site visitors can't reach it. It acts on the values your deploy hooks pass in, the CSV files you import and the config YAML files in your modules, and treats them as trusted code. Report messages pass each value through a `t()` placeholder, which escapes it. The reporter removes terminal control characters from each message. CSV exports escape text that a spreadsheet would run as a formula.

Report a vulnerability privately, as [SECURITY.md](SECURITY.md) describes.

---
_This repository was created using the [Eddy](https://github.com/drevops/eddy) project template_
