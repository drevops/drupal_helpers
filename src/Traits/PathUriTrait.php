<?php

declare(strict_types=1);

namespace Drupal\drupal_helpers\Traits;

/**
 * Convert between user-facing paths and link field URIs.
 */
trait PathUriTrait {

  /**
   * Convert a path string to a link field URI.
   *
   * @param string $path
   *   A path like '/about', 'about', '<front>' or 'https://example.com'.
   *
   * @return string
   *   URI string such as 'internal:/about', 'route:<front>' or the input
   *   unchanged when it already carries a scheme.
   */
  protected function pathToUri(string $path): string {
    // Values with a scheme (internal:, entity:, mailto:, tel:, https:, ...)
    // are already URIs.
    if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $path) === 1) {
      return $path;
    }

    if ($path === '<front>' || $path === '<nolink>') {
      return 'route:' . $path;
    }

    if (!str_starts_with($path, '/')) {
      $path = '/' . $path;
    }

    return 'internal:' . $path;
  }

  /**
   * Convert a link field URI back to a path string.
   *
   * Inverse of pathToUri(): 'internal:/about' becomes '/about', and
   * 'route:<front>' and 'route:<nolink>' lose their scheme. External,
   * 'entity:', 'base:' and other 'route:' URIs are returned unchanged.
   *
   * @param string $uri
   *   A URI like 'internal:/about', 'route:<front>' or 'https://example.com'.
   *
   * @return string
   *   Path string suitable for pathToUri().
   */
  protected function uriToPath(string $uri): string {
    if (str_starts_with($uri, 'internal:')) {
      return substr($uri, strlen('internal:'));
    }

    if ($uri === 'route:<front>' || $uri === 'route:<nolink>') {
      return substr($uri, strlen('route:'));
    }

    return $uri;
  }

}
