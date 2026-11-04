<?php

declare(strict_types=1);

namespace MergeMultisite\Migration;

use MergeMultisite\Config\MergeConfig;
use MergeMultisite\Db\Connection;

/**
 * Builds the old-URL => new-URL map for every migrated post
 * (PLAN.md §7.6), feeding both the exported redirect files
 * (RedirectMapBuilder) and the internal-link rewriter (UrlRewriter).
 *
 * Old permalinks follow the project's established convention
 * (`https://{domain}/{slug-path}/`, `?p={id}` for slugless posts) --
 * the same form ContentAuditRow uses for `original_url`, resolved
 * through PostHierarchyResolver so nested pages get their full
 * `parent/child` path. New permalinks are read back from the
 * DESTINATION posts table, so contact canonicalization, `-2` slug
 * dedupes, and remapped parents are all reflected exactly.
 *
 * Only previously-or-this-run migrated posts appear: the posts IdMap
 * (prewarmed from the migration map on resume) is the source of
 * truth for which old_id pairs with which new_id. A dry-run run
 * therefore maps the posts a real run already migrated; posts not
 * yet migrated simply have no entry yet.
 *
 * @phpstan-type RedirectEntry array{old_url:string, new_url:string, blog_id:int, post_id:int, status:int}
 *
 * @package MergeMultisite
 */
final class RedirectMap {

	/**
	 * Post types with no public URL of their own -- they still get
	 * `?p=` lookup entries (links can point at them) but are left out
	 * of the exported redirect files so the review output stays clean.
	 */
	private const NON_PUBLIC_POST_TYPES = array(
		'wp_template',
		'wp_template_part',
		'wp_global_styles',
		'wp_navigation',
		'wp_block',
		'custom_css',
		'customize_changeset',
		'flamingo_contact',
		'flamingo_inbound',
		'oembed_cache',
	);

	/**
	 * Post types whose rows never migrate, mirroring
	 * PostMigrator::BUILT_IN_EXCLUDED_POST_TYPES so the source fetch
	 * here matches the phase that actually wrote the posts.
	 */
	private const BUILT_IN_EXCLUDED_POST_TYPES = array(
		'attachment',
		'revision',
		'nav_menu_item',
		'wp_navigation',
		'customize_changeset',
	);

	/**
	 * Build every lookup structure Phase 8 needs.
	 *
	 * @param Site[] $sites Included sites only.
	 *
	 * @return array{
	 *     entries: RedirectEntry[],
	 *     post_url_map: array<string, string>,
	 *     post_new_urls: array<int, array<int, string>>
	 * } `entries` feeds RedirectMapBuilder; `post_url_map` is keyed
	 * "{host}|{normalized-path}" => new URL; `post_new_urls` is
	 * blog_id => old post_id => new URL (for `?p=` links).
	 */
	public function build(
		Connection $source,
		Connection $destination,
		MergeConfig $config,
		array $sites,
		IdMap $idMap
	): array {
		$entries = array();
		$postUrlMap = array();
		$postNewUrls = array();

		$destPostsTable = $destination->siteTable( 'posts', 1 );
		$destResolver = $this->destinationResolver( $destination, $destPostsTable );

		foreach ( $sites as $site ) {
			$blogId = $site->blogId;
			$posts = $this->fetchSourcePosts( $source, $source->siteTable( 'posts', $blogId ), $config );
			if ( $posts === array() ) {
				continue;
			}

			$srcResolver = PostHierarchyResolver::fromRows( $posts );
			$typeById = array();
			foreach ( $posts as $row ) {
				$typeById[ (int) $row['ID'] ] = (string) $row['post_type'];
			}

			foreach ( $posts as $row ) {
				$oldId = (int) $row['ID'];
				$newId = $idMap->get( 'post', $blogId, $oldId );
				if ( $newId === null || $destResolver === null ) {
					continue;
				}

				$oldPath = $srcResolver->slugPath( $oldId );
				$newPath = $destResolver->slugPath( $newId );

				$base = 'https://' . $site->domain . rtrim( $site->path, '/' );
				$oldUrl = $oldPath !== '' ? $base . '/' . $oldPath . '/' : $base . '/?p=' . $oldId;
				$newUrl = $newPath !== ''
					? rtrim( $config->destinationUrl, '/' ) . '/' . $newPath . '/'
					: rtrim( $config->destinationUrl, '/' ) . '/?p=' . $newId;

				// Lookup key = "{host}|{full URL path}" normalized the same
				// way UrlRewriter normalizes: no trailing slash, the
				// site's own path prefix included (subdirectory installs).
				$fullPath = '/' . trim( trim( $site->path, '/' ) . '/' . $oldPath, '/' );
				$postNewUrls[ $blogId ][ $oldId ] = $newUrl;
				$postUrlMap[ strtolower( $site->domain ) . '|' . $fullPath ] = $newUrl;

				if ( ! in_array( $typeById[ $oldId ], self::NON_PUBLIC_POST_TYPES, true ) ) {
					$entries[] = array(
						'old_url' => $oldUrl,
						'new_url' => $newUrl,
						'blog_id' => $blogId,
						'post_id' => $oldId,
						'status' => 301,
					);
				}
			}
		}

		return array(
			'entries' => $entries,
			'post_url_map' => $postUrlMap,
			'post_new_urls' => $postNewUrls,
		);
	}

	/**
	 * A hierarchy resolver over destination posts, or null when no
	 * migrated posts exist there yet (a pure dry-run before any real
	 * run -- the URL phase then has nothing to map).
	 */
	private function destinationResolver( Connection $destination, string $postsTable ): ?PostHierarchyResolver {
		$rows = $destination->fetchAll( "SELECT ID, post_name, post_parent, post_type FROM {$postsTable}" );
		if ( $rows === array() ) {
			return null;
		}

		return PostHierarchyResolver::fromRows( $rows );
	}

	/**
	 * The source posts eligible for redirect entries: the same set
	 * PostMigrator migrates (all types except its built-in and
	 * configured exclusions, all statuses except auto-draft/trash and
	 * the configured exclusions).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function fetchSourcePosts( Connection $source, string $postsTable, MergeConfig $config ): array {
		$excludedStatuses = array_values( array_unique( array_merge( array( 'auto-draft', 'trash' ), $config->excludedPostStatuses ) ) );
		$excludedTypes = array_values( array_unique( array_merge( self::BUILT_IN_EXCLUDED_POST_TYPES, $config->migrationExcludedPostTypes ) ) );

		$params = array();
		$statusPlaceholders = array();
		foreach ( $excludedStatuses as $index => $status ) {
			$key = 'excluded_status_' . $index;
			$statusPlaceholders[] = ':' . $key;
			$params[ $key ] = $status;
		}
		$typePlaceholders = array();
		foreach ( $excludedTypes as $index => $type ) {
			$key = 'excluded_post_type_' . $index;
			$typePlaceholders[] = ':' . $key;
			$params[ $key ] = $type;
		}

		return $source->fetchAll(
			sprintf(
				'SELECT ID, post_name, post_parent, post_type FROM %s WHERE post_type NOT IN (%s) AND post_status NOT IN (%s) ORDER BY ID',
				$postsTable,
				implode( ', ', $typePlaceholders ),
				implode( ', ', $statusPlaceholders )
			),
			$params
		);
	}
}
