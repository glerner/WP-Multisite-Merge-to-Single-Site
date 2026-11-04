<?php

declare(strict_types=1);

namespace MergeMultisite\Migration;

use MergeMultisite\Config\MergeConfig;
use MergeMultisite\Db\Connection;
use MergeMultisite\Support\Logger;

/**
 * Migrates wp_users + wp_usermeta from the multisite's network-wide
 * user tables into the destination single site (PLAN.md §7.3).
 *
 * A source user migrates if they hold capabilities on at least one
 * INCLUDED site. Their destination role is the highest role held
 * across those sites (RoleResolver); all other usermeta copies
 * verbatim except per-site capabilities/user_level keys, which the
 * resolved role replaces.
 *
 * A destination user already holding the same user_login or
 * user_email is treated as the same person: the source user links to
 * the existing destination ID instead of inserting (reported as
 * 'linked'), and their meta is not overwritten.
 *
 * @package MergeMultisite
 */
final class UserMigrator {

	private const USER_COLUMNS = array(
		'user_login',
		'user_pass',
		'user_nicename',
		'user_email',
		'user_url',
		'user_registered',
		'user_activation_key',
		'user_status',
		'display_name',
	);

	public function __construct( private readonly RoleResolver $roles = new RoleResolver() ) {
	}

	/**
	 * Runs the user phase.
	 *
	 * @param Site[] $sites Included sites only.
	 *
	 * @return array{migrated:int, linked:array<int, string>, skipped:int, roles:array<int, string>, conflicts:array<int, string>, aliased:array<int, string>}
	 *         Counts and per-user report lines.
	 *
	 * @throws \Throwable When a batch fails (rolled back first).
	 */
	public function migrate(
		Connection $source,
		Connection $destination,
		MergeConfig $config,
		array $sites,
		IdMap $idMap,
		MigrationTable $mapTable,
		bool $dryRun,
		Logger $logger
	): array {
		$usersTable = $source->networkTable( 'users' );
		$userMetaTable = $source->networkTable( 'usermeta' );
		$destUsers = $destination->networkTable( 'users' );
		$destUserMeta = $destination->networkTable( 'usermeta' );

		// Roles held per user across included sites. The capabilities
		// meta key follows the same {prefix}{blogId}_ convention as
		// site table names (main site uses the bare prefix).
		$rolesByUser = array();
		$sitesByUser = array();
		foreach ( $sites as $site ) {
			$capKey = $source->siteTable( 'capabilities', $site->blogId );
			foreach (
				$source->fetchAll(
					"SELECT user_id, meta_value FROM {$userMetaTable} WHERE meta_key = :key",
					array( 'key' => $capKey )
				) as $row
			) {
				// Security: 'allowed_classes' => false ensures only primitive arrays are restored,
				// preventing PHP Object Injection from compromised usermeta.
				$caps = @unserialize( (string) $row['meta_value'], array( 'allowed_classes' => false ) );
				if ( ! is_array( $caps ) ) {
					continue;
				}
				$userId = (int) $row['user_id'];
				foreach ( array_keys( array_filter( $caps ) ) as $role ) {
					$rolesByUser[ $userId ][ (string) $role ] = true;
					$sitesByUser[ $userId ][ $site->blogId ] = true;
				}
			}
		}

		// Destination users keyed by login and email, for the
		// same-person link decision.
		$destByLogin = array();
		$destByEmail = array();
		foreach ( $destination->fetchAll( "SELECT ID, user_login, user_email FROM {$destUsers}" ) as $row ) {
			$destByLogin[ (string) $row['user_login'] ] = (int) $row['ID'];
			$destByEmail[ strtolower( (string) $row['user_email'] ) ] = (int) $row['ID'];
		}

		$report = array(
			'migrated' => 0,
			'linked' => array(),
			'skipped' => 0,
			'roles' => array(),
			'conflicts' => array(),
			'aliased' => array(),
		);

		// author_mapping targets may be source users migrating in this
		// same run -- they are not in $destByLogin yet. Every login that
		// resolves to a destination ID lands in $resolvedByLogin (seeded
		// with the pre-existing destination users), and unresolved
		// aliases retry in the post-loop pass.
		$resolvedByLogin = $destByLogin;
		$sourceIdByLogin = array();
		$pendingAliases = array();

		$userIds = array_keys( $rolesByUser );
		foreach ( array_chunk( $userIds, max( 1, $config->batchSize ) ) as $batch ) {
			if ( ! $dryRun ) {
				$destination->beginTransaction();
			}

			try {
				foreach ( $batch as $userId ) {
					$user = $this->fetchUser( $source, $usersTable, $userId );
					if ( $user === null ) {
						++$report['skipped'];
						continue;
					}

					if ( $idMap->has( 'user', 0, $userId ) ) {
						++$report['skipped'];
						continue;
					}

					$login = (string) $user['user_login'];
					$sourceIdByLogin[ $login ] = $userId;
					$email = strtolower( (string) $user['user_email'] );

					// author_mapping (§7.3): an old login declared an
					// alias is NOT copied -- its ID maps straight to the
					// destination target, so every post/comment by the
					// old account lands on the real user. Target is a
					// destination user_login, or the token 'admin' for
					// the configured admin_user_id. A target that does
					// not resolve yet is deferred to the post-loop pass
					// (the target user may migrate later in this run).
					$aliasTarget = $config->authorMapping[ $login ] ?? null;
					if ( $aliasTarget !== null ) {
						$targetId = $this->resolveAliasTarget( $aliasTarget, $resolvedByLogin, $sourceIdByLogin, $idMap, $config );

						if ( $targetId === null ) {
							$pendingAliases[ $userId ] = array( $login, $aliasTarget );
							continue;
						}

						$idMap->set( 'user', 0, $userId, $targetId );
						if ( ! $dryRun ) {
							$mapTable->record( $destination, 'user', 0, $userId, $targetId );
						}
						$report['aliased'][] = sprintf(
							'"%s" -> %s #%d (author_mapping)',
							$login,
							$aliasTarget === 'admin' ? 'admin' : $aliasTarget,
							$targetId
						);
						continue;
					}

					// Same login AND same email: same person -> link.
					// Mismatched pairings are genuine conflicts to flag.
					$loginOwner = $destByLogin[ $login ] ?? null;
					$emailOwner = $destByEmail[ $email ] ?? null;

					if ( $loginOwner !== null && $emailOwner === $loginOwner ) {
						$idMap->set( 'user', 0, $userId, $loginOwner );
						if ( ! $dryRun ) {
							$mapTable->record( $destination, 'user', 0, $userId, $loginOwner );
						}
						$resolvedByLogin[ $login ] = $loginOwner;
						$report['linked'][] = sprintf( '"%s" -> existing destination user #%d', $login, $loginOwner );
						continue;
					}

					if ( $loginOwner !== null || $emailOwner !== null ) {
						$report['conflicts'][] = sprintf(
							'"%s" <%s>: destination already has %s -- resolve manually',
							$login,
							$email,
							$loginOwner !== null ? 'that login' : 'that email'
						);
						continue;
					}

					if ( $dryRun ) {
						++$report['migrated'];
					} else {
						$newId = $this->insertUser( $destination, $destUsers, $user );
						$this->copyUserMeta( $source, $destination, $userMetaTable, $destUserMeta, $config, $userId, $newId );

						$role = $this->roles->highest( array_keys( $rolesByUser[ $userId ] ) );
						if ( $role !== null ) {
							$this->writeRole( $destination, $destUserMeta, $config, $newId, $role );
							$report['roles'][] = sprintf(
								'"%s" -> %s (roles on sites %s: %s)',
								$login,
								$role,
								implode( ',', array_keys( $sitesByUser[ $userId ] ) ),
								implode( ',', array_keys( $rolesByUser[ $userId ] ) )
							);
						}

						$idMap->set( 'user', 0, $userId, $newId );
						$mapTable->record( $destination, 'user', 0, $userId, $newId );
						$resolvedByLogin[ $login ] = $newId;
						++$report['migrated'];
					}
				}

				if ( ! $dryRun ) {
					$destination->commit();
				}
			} catch ( \Throwable $exception ) {
				if ( $destination->inTransaction() ) {
					$destination->rollBack();
				}
				throw $exception;
			}
		}

		// Deferred author_mapping pass. Targets that migrated in this
		// run now have destination IDs. Repeat until stable so an alias
		// pointing at another aliased login still resolves. Anything
		// left falls back to a normal migrated user (no data loss,
		// warned).
		if ( $pendingAliases !== array() ) {
			if ( ! $dryRun ) {
				$destination->beginTransaction();
			}
			try {
				for ( $pass = 0; $pass < 3 && $pendingAliases !== array(); ++$pass ) {
					foreach ( $pendingAliases as $userId => $alias ) {
						[ $login, $aliasTarget ] = $alias;
						$targetId = $this->resolveAliasTarget( $aliasTarget, $resolvedByLogin, $sourceIdByLogin, $idMap, $config );
						if ( $targetId === null ) {
							// Dry runs set no IdMap entries for migrated
							// users, so a same-run target cannot resolve.
							// Report it as resolvable instead of warning.
							if ( $dryRun && isset( $sourceIdByLogin[ $aliasTarget ] ) ) {
								unset( $pendingAliases[ $userId ] );
								$report['aliased'][] = sprintf(
									'"%s" -> %s (author_mapping; target resolves once it migrates)',
									$login,
									$aliasTarget
								);
							}
							continue;
						}
						unset( $pendingAliases[ $userId ] );
						$idMap->set( 'user', 0, $userId, $targetId );
						if ( ! $dryRun ) {
							$mapTable->record( $destination, 'user', 0, $userId, $targetId );
						}
						$report['aliased'][] = sprintf(
							'"%s" -> %s #%d (author_mapping, resolved after target migrated)',
							$login,
							$aliasTarget === 'admin' ? 'admin' : $aliasTarget,
							$targetId
						);
					}
				}

				foreach ( $pendingAliases as $userId => $alias ) {
					[ $login, $aliasTarget ] = $alias;
					$logger->warning( $this->unresolvedAliasWarning( $login, $aliasTarget, $resolvedByLogin, $config ) );

					$user = $this->fetchUser( $source, $usersTable, $userId );
					if ( $user === null ) {
						++$report['skipped'];
						continue;
					}
					if ( $dryRun ) {
						++$report['migrated'];
						continue;
					}

					$newId = $this->insertUser( $destination, $destUsers, $user );
					$this->copyUserMeta( $source, $destination, $userMetaTable, $destUserMeta, $config, $userId, $newId );
					$role = $this->roles->highest( array_keys( $rolesByUser[ $userId ] ) );
					if ( $role !== null ) {
						$this->writeRole( $destination, $destUserMeta, $config, $newId, $role );
						$report['roles'][] = sprintf(
							'"%s" -> %s (roles on sites %s: %s)',
							$login,
							$role,
							implode( ',', array_keys( $sitesByUser[ $userId ] ) ),
							implode( ',', array_keys( $rolesByUser[ $userId ] ) )
						);
					}
					$idMap->set( 'user', 0, $userId, $newId );
					$mapTable->record( $destination, 'user', 0, $userId, $newId );
					++$report['migrated'];
				}

				if ( ! $dryRun ) {
					$destination->commit();
				}
			} catch ( \Throwable $exception ) {
				if ( $destination->inTransaction() ) {
					$destination->rollBack();
				}
				throw $exception;
			}
		}

		$logger->info(
			sprintf(
				'Users: %d migrated, %d linked to existing, %d skipped, %d conflict(s), %d aliased.',
				$report['migrated'],
				count( $report['linked'] ),
				$report['skipped'],
				count( $report['conflicts'] ),
				count( $report['aliased'] )
			)
		);

		return $report;
	}

	/**
	 * Resolves an author_mapping target to a destination user ID.
	 *
	 * The token 'admin' maps to the configured admin_user_id. Any
	 * other value is a login: pre-existing destination users and
	 * users already migrated or linked this run are in
	 * $resolvedByLogin, and a source login also resolves through its
	 * IdMap entry, which covers an alias pointing at another aliased
	 * login.
	 *
	 * @param array<string, int> $resolvedByLogin Login -> destination ID.
	 * @param array<string, int> $sourceIdByLogin Login -> source user ID.
	 */
	private function resolveAliasTarget(
		string $aliasTarget,
		array $resolvedByLogin,
		array $sourceIdByLogin,
		IdMap $idMap,
		MergeConfig $config
	): ?int {
		if ( $aliasTarget === 'admin' ) {
			return $config->destination->adminUserId;
		}
		if ( isset( $resolvedByLogin[ $aliasTarget ] ) ) {
			return $resolvedByLogin[ $aliasTarget ];
		}
		$targetSourceId = $sourceIdByLogin[ $aliasTarget ] ?? null;
		return $targetSourceId !== null ? $idMap->get( 'user', 0, $targetSourceId ) : null;
	}

	/**
	 * Builds the warning for an author_mapping target that resolved
	 * nowhere, with the two fixes spelled out inline.
	 *
	 * @param array<string, int> $resolvedByLogin Login -> destination ID.
	 */
	private function unresolvedAliasWarning(
		string $login,
		string $aliasTarget,
		array $resolvedByLogin,
		MergeConfig $config
	): string {
		$hint = sprintf(
			'author_mapping: target for "%s" (%s) not found on destination -- migrating the account normally.',
			$login,
			$aliasTarget
		);
		$adminId = $config->destination->adminUserId;
		if ( $adminId !== null ) {
			$adminLogin = array_search( $adminId, $resolvedByLogin, true );
			$hint .= sprintf(
				' Tip: target "admin" maps to the configured admin_user_id #%d%s, or run bin/harden-admin-id.php --rename-login so the destination login matches.',
				$adminId,
				is_string( $adminLogin ) ? sprintf( ' (currently "%s")', $adminLogin ) : ''
			);
		}
		return $hint;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function fetchUser( Connection $source, string $usersTable, int $userId ): ?array {
		return $source->fetchOne(
			"SELECT * FROM {$usersTable} WHERE ID = :id",
			array( 'id' => $userId )
		);
	}

	/**
	 * @param array<string, mixed> $user
	 */
	private function insertUser( Connection $destination, string $destUsers, array $user ): int {
		$columns = implode( ', ', self::USER_COLUMNS );
		$placeholders = ':' . implode( ', :', self::USER_COLUMNS );
		$params = array();
		foreach ( self::USER_COLUMNS as $column ) {
			$params[ $column ] = $user[ $column ];
		}

		$destination->execute(
			"INSERT INTO {$destUsers} ({$columns}) VALUES ({$placeholders})",
			$params
		);

		return $destination->lastInsertId();
	}

	/**
	 * Copies all usermeta except the per-site capabilities/user_level
	 * keys (which the resolved destination role replaces). Per-site
	 * keys match "{basePrefix}capabilities", "{basePrefix}user_level",
	 * or "{basePrefix}{blogId}_capabilities" etc.
	 */
	private function copyUserMeta(
		Connection $source,
		Connection $destination,
		string $userMetaTable,
		string $destUserMeta,
		MergeConfig $config,
		int $oldId,
		int $newId
	): void {
		$prefix = preg_quote( $source->config->tablePrefix, '/' );
		$siteKeyPattern = '/^' . $prefix . '([0-9]+_)?(capabilities|user_level)$/';

		foreach (
			$source->fetchAll(
				"SELECT meta_key, meta_value FROM {$userMetaTable} WHERE user_id = :id",
				array( 'id' => $oldId )
			) as $row
		) {
			if ( preg_match( $siteKeyPattern, (string) $row['meta_key'] ) === 1 ) {
				continue;
			}

			$destination->execute(
				"INSERT INTO {$destUserMeta} (user_id, meta_key, meta_value) VALUES (:uid, :key, :value)",
				array(
				'uid' => $newId,
				'key' => $row['meta_key'],
				'value' => $row['meta_value'],
				)
			);
		}
	}

	/**
	 * Writes the destination capabilities + user_level for the
	 * resolved role, using the DESTINATION's own table prefix in the
	 * meta keys (a destination prefix needn't match the source's).
	 */
	private function writeRole(
		Connection $destination,
		string $destUserMeta,
		MergeConfig $config,
		int $newId,
		string $role
	): void {
		$prefix = $destination->config->tablePrefix;
		foreach (
			array(
				$prefix . 'capabilities' => serialize( array( $role => true ) ),
				$prefix . 'user_level' => (string) $this->roles->userLevel( $role ),
			) as $key => $value
		) {
			$destination->execute(
				"INSERT INTO {$destUserMeta} (user_id, meta_key, meta_value) VALUES (:uid, :key, :value)",
				array(
				'uid' => $newId,
				'key' => $key,
				'value' => $value,
				)
			);
		}
	}
}
