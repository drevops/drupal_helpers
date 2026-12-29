<?php

declare(strict_types=1);

namespace Drupal\drupal_helpers\Helpers;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Password\PasswordGeneratorInterface;
use Drupal\drupal_helpers\Report\Reporter;
use Drupal\user\UserInterface;

/**
 * User helpers for deploy hooks.
 *
 * Requires the core 'user' module.
 */
class User extends HelperBase {

  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    Reporter $reporter,
    protected PasswordGeneratorInterface $passwordGenerator,
  ) {
    parent::__construct($entity_type_manager, $reporter);
  }

  /**
   * {@inheritdoc}
   */
  public function requiredModules(): array {
    return ['user'];
  }

  /**
   * Create a user account.
   *
   * @code
   * Helper::user()->create('admin@example.com', ['administrator']);
   * Helper::user()->create('editor@example.com', ['editor'], [
   *   'name' => 'editor1',
   *   'status' => 1,
   * ]);
   * @endcode
   *
   * @param string $email
   *   Email address (also used as username if name not provided).
   * @param array $roles
   *   Array of role machine names.
   * @param array $fields
   *   Additional field values to set on the user entity, except 'roles', which
   *   belong in $roles.
   * @param bool $skip_existing
   *   If TRUE, skip creating when an account with the same username and email
   *   already exists. Defaults to TRUE.
   *
   * @return \Drupal\user\UserInterface
   *   Created user entity, or the existing one when skipped.
   *
   * @throws \InvalidArgumentException
   *   When $fields holds a 'roles' key, or when skipping existing accounts and
   *   another account uses only the username or only the email.
   */
  public function create(string $email, array $roles = [], array $fields = [], bool $skip_existing = TRUE): UserInterface {
    $this->assertNoRolesField($fields);

    $storage = $this->entityTypeManager->getStorage('user');
    $name = $fields['name'] ?? $email;

    if ($skip_existing) {
      $by_name = $storage->loadByProperties(['name' => $name]);
      $by_mail = $storage->loadByProperties(['mail' => $email]);
      $existing = reset($by_name) ?: reset($by_mail);

      if ($existing instanceof UserInterface) {
        // An account that shares only 1 of the 2 identifiers belongs to
        // someone else, so it must not stand in for the requested account.
        if ($existing->getAccountName() !== $name || $existing->getEmail() !== $email) {
          throw new \InvalidArgumentException(sprintf('Cannot create user "%s" <%s>: another account already uses that username or email.', $name, $email));
        }

        $this->reporter->skipped($this->t('User "@name" already exists - skipped.', [
          '@name' => $name,
        ]));

        return $existing;
      }
    }

    $values = [
      'mail' => $email,
      'name' => $name,
      'pass' => $fields['pass'] ?? $this->passwordGenerator->generate(),
      'status' => $fields['status'] ?? 1,
    ] + $fields;

    /** @var \Drupal\user\UserInterface $user */
    $user = $storage->create($values);

    foreach ($roles as $role) {
      $user->addRole($role);
    }

    $user->save();

    $this->reporter->created($this->t('Created user "@name" (uid: @uid).', [
      '@name' => $user->getAccountName(),
      '@uid' => $user->id(),
    ]));

    return $user;
  }

  /**
   * Create multiple user accounts.
   *
   * @code
   * Helper::user()->createMultiple([
   *   'user1@example.com',
   *   'user2@example.com',
   * ], ['editor']);
   * @endcode
   *
   * @param array $emails
   *   Array of email addresses.
   * @param array $roles
   *   Array of role machine names to assign to all users.
   * @param array $fields
   *   Additional field values for all users, except 'roles', which belong in
   *   $roles.
   *
   * @return \Drupal\user\UserInterface[]
   *   Array of created user entities, or existing ones where skipped.
   *
   * @throws \InvalidArgumentException
   *   When $fields holds a 'roles' key, or when another account uses only the
   *   username or only the email.
   */
  public function createMultiple(array $emails, array $roles = [], array $fields = []): array {
    $this->assertNoRolesField($fields);

    $users = [];

    foreach ($emails as $email) {
      $users[] = $this->create($email, $roles, $fields);
    }

    return $users;
  }

  /**
   * Assert that the user fields exclude the roles.
   *
   * @param array $fields
   *   Additional field values supplied for the user entity.
   *
   * @throws \InvalidArgumentException
   *   When the fields hold a 'roles' key.
   */
  protected function assertNoRolesField(array $fields): void {
    if (array_key_exists('roles', $fields)) {
      throw new \InvalidArgumentException('The user fields set "roles"; pass the roles in the "$roles" argument instead.');
    }
  }

  /**
   * Assign roles to an existing user.
   *
   * A missing user is skipped with a warning.
   *
   * @code
   * Helper::user()->assignRoles('admin@example.com', ['administrator']);
   * @endcode
   *
   * @param string $user_identifier
   *   Email address, or username when it contains no '@'.
   * @param array $roles
   *   Array of role machine names to add.
   *
   * @throws \InvalidArgumentException
   *   When more than 1 account has the email.
   */
  public function assignRoles(string $user_identifier, array $roles): void {
    $user = $this->findUser($user_identifier);

    if (!$user instanceof UserInterface) {
      $this->reporter->skipped($this->t('User "@identifier" not found - skipped.', [
        '@identifier' => $user_identifier,
      ]), severity: Reporter::SEVERITY_WARNING);

      return;
    }

    foreach ($roles as $role) {
      $user->addRole($role);
    }

    $user->save();

    $this->reporter->updated($this->formatPlural(count($roles), 'Assigned 1 role to user "@name".', 'Assigned @count roles to user "@name".', [
      '@name' => $user->getAccountName(),
    ]));
  }

  /**
   * Remove roles from an existing user.
   *
   * A missing user is skipped with a warning.
   *
   * @code
   * Helper::user()->removeRoles('admin@example.com', ['administrator']);
   * @endcode
   *
   * @param string $user_identifier
   *   Email address, or username when it contains no '@'.
   * @param array $roles
   *   Array of role machine names to remove.
   *
   * @throws \InvalidArgumentException
   *   When more than 1 account has the email.
   */
  public function removeRoles(string $user_identifier, array $roles): void {
    $user = $this->findUser($user_identifier);

    if (!$user instanceof UserInterface) {
      $this->reporter->skipped($this->t('User "@identifier" not found - skipped.', [
        '@identifier' => $user_identifier,
      ]), severity: Reporter::SEVERITY_WARNING);

      return;
    }

    foreach ($roles as $role) {
      $user->removeRole($role);
    }

    $user->save();

    $this->reporter->updated($this->formatPlural(count($roles), 'Removed 1 role from user "@name".', 'Removed @count roles from user "@name".', [
      '@name' => $user->getAccountName(),
    ]));
  }

  /**
   * Find a user by email or username.
   *
   * An identifier that contains '@' matches the email only, and any other
   * identifier matches the username only.
   *
   * @param string $user_identifier
   *   Email address, or username when it contains no '@'.
   *
   * @return \Drupal\user\UserInterface|null
   *   User entity or NULL if not found.
   *
   * @throws \InvalidArgumentException
   *   When more than 1 account has the email.
   */
  protected function findUser(string $user_identifier): ?UserInterface {
    // Usernames may contain '@', so a username match for an email-shaped
    // identifier can be an account that someone else registered.
    $property = str_contains($user_identifier, '@') ? 'mail' : 'name';
    $users = $this->entityTypeManager->getStorage('user')->loadByProperties([$property => $user_identifier]);

    // The database collation can treat different characters as equal, such as
    // 'a' and 'á', so the match is repeated here, ignoring only the case.
    $users = array_filter($users, static fn(UserInterface $user): bool => mb_strtolower((string) ($property === 'mail' ? $user->getEmail() : $user->getAccountName())) === mb_strtolower($user_identifier));

    if (count($users) > 1) {
      throw new \InvalidArgumentException(sprintf('Cannot find user "%s": %d accounts use that email.', $user_identifier, count($users)));
    }

    $user = reset($users);

    return $user instanceof UserInterface ? $user : NULL;
  }

}
