<?php

declare(strict_types=1);

namespace MergeMultisite\Migration;

use MergeMultisite\Config\MergeConfig;
use MergeMultisite\Db\Connection;
use MergeMultisite\Support\Logger;

/**
 * URL-rewriting phase of the migration (PLAN.md §5 step 8, §7.6):
 * runs last, after every content phase has written its destination
 * rows, and collapses each included subsite's domain onto
 * `destination_url` wherever it still appears.
 *
 * What it does:
 *  - Builds the old-permalink => new-permalink map for every migrated
 *    post via RedirectMap (exact targets for internal links, and the
 *    data behind the exported redirect files).
 *  - Builds the media old-relative => new-relative map per site by
 *    comparing each migrated attachment's source
 *    `_wp_attached_file`/`_wp_attachment_metadata` with the values
 *    MediaMigrator already wrote on the destination -- so
 *    `_site{id}` collision renames resolve in content URLs too.
 *  - Scans destination `posts` (post_content, post_excerpt),
 *    `postmeta` (meta_value), and `options` (option_value) for rows
 *    containing any included source domain, and rewrites them with
 *    UrlRewriter (SerializedDataRewriter handles serialized/JSON
 *    payloads so byte lengths stay correct).
 *  - Writes the six redirect-map formats via RedirectMapBuilder when
 *    `generate_redirect_files` is on.
 *
 * Naturally resumable: rewritten rows no longer contain a source
 * domain, so an interrupted run simply re-scans and finishes what is
 * left. No migration-map entries are needed -- it edits in place.
 *
 * @phpstan-type UrlRewriteReport array{
 *     redirects: int,
 *     redirect_files: string[],
 *     posts_updated: int,
 *     postmeta_updated: int,
 *     options_updated: int,
 *     urls_mapped: int,
 *     urls_query: int,
 *     urls_media: int,
 *     urls_domain: int,
 *     warnings: string[]
 * }
 *
 * @package MergeMultisite
 */
final class UrlRewriteMigrator {

	private readonly SerializedDataRewriter $serializer;

	public function __construct(
		private readonly string $reportDir,
		?SerializedDataRewriter $serializer = null,
	) {
		$this->serializer = $serializer ?? new SerializedDataRewriter();
	}

	/**
	 * Runs the URL-rewriting phase.
	 *
	 * @param Site[] $sites Included sites only.
	 *
	 * @return UrlRewriteReport
	 *
	 * @throws \Throwable When destination database writes fail (rolled back first).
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
		$map = ( new RedirectMap() )->build( $source, $destination, $config, $sites, $idMap );
		$mediaMaps = $this->buildMediaMaps( $source, $destination, $sites, $idMap );

		$domains = array();
		$sitePaths = array();
		foreach ( $sites as $site ) {
			$host = strtolower( $site->domain );
			$domains[ $host ] = $site->blogId;
			$domains[ 'www.' . $host ] = $site->blogId;
			$sitePaths[ $site->blogId ] = $site->path;
		}

		$rewriter = new UrlRewriter(
			destinationUrl: $config->destinationUrl,
			domains: $domains,
			postUrlMap: $map['post_url_map'],
			postNewUrls: $map['post_new_urls'],
			attachmentNewIds: $this->attachmentNewIds( $idMap ),
			mediaMaps: $mediaMaps,
			sitePaths: $sitePaths,
			legacySites: $this->legacySites( $config, $sites ),
		);

		$warnings = array();
		$report = array(
			'redirects' => count( $map['entries'] ),
			'redirect_files' => array(),
			'posts_updated' => 0,
			'postmeta_updated' => 0,
			'options_updated' => 0,
			'urls_mapped' => 0,
			'urls_query' => 0,
			'urls_media' => 0,
			'urls_domain' => 0,
			'warnings' => array(),
		);

		$likeDomains = array_values( array_unique( array_keys( $domains ) ) );

		$this->scanPosts( $destination, $rewriter, $likeDomains, $config, $dryRun, $report );
		$this->scanMeta( $destination, $rewriter, $likeDomains, $config, $dryRun, $report );
		$this->scanOptions( $destination, $rewriter, $likeDomains, $config, $dryRun, $report );

		$report['urls_mapped'] = $rewriter->stats['mapped'];
		$report['urls_query'] = $rewriter->stats['query'];
		$report['urls_media'] = $rewriter->stats['media'];
		$report['urls_domain'] = $rewriter->stats['domain'];
		$report['warnings'] = $warnings;

		if ( $config->generateRedirectFiles ) {
			$report['redirect_files'] = ( new RedirectMapBuilder() )->writeAll( $map['entries'], $this->reportDir );
		}

		$logger->info(
			sprintf(
				'URL rewriting%s: %d redirect(s) mapped, %d post row(s), %d postmeta row(s), %d option row(s) updated; %d URL(s) rewritten (%d mapped, %d query-link, %d media, %d domain-collapse).',
				$dryRun ? ' (dry run)' : '',
				$report['redirects'],
				$report['posts_updated'],
				$report['postmeta_updated'],
				$report['options_updated'],
				$report['urls_mapped'] + $report['urls_query'] + $report['urls_media'] + $report['urls_domain'],
				$report['urls_mapped'],
				$report['urls_query'],
				$report['urls_media'],
				$report['urls_domain']
			)
		);

		return $report;
	}

	/**
	 * Rewrite post_content/post_excerpt on destination posts that
	 * still contain a source domain. Batched LIKE scan keeps the work
	 * proportional to the number of dirty rows.
	 */
	private function scanPosts( Connection $destination, UrlRewriter $rewriter, array $domains, MergeConfig $config, bool $dryRun, array &$report ): void {
		$table = $destination->siteTable( 'posts', 1 );
		$params = array();
		$like = $this->domainLikeClause( array( 'post_content', 'post_excerpt' ), $domains, $params );

		$this->scanInBatches(
			$destination,
			"SELECT ID, post_content, post_excerpt FROM {$table} WHERE {$like} ORDER BY ID",
			$params,
			$config->batchSize,
			static function ( array $rows ) use ( $destination, $table, $rewriter, $dryRun, &$report ): void {
				foreach ( $rows as $row ) {
					$content = $rewriter->rewrite( (string) $row['post_content'] );
					$excerpt = $rewriter->rewrite( (string) $row['post_excerpt'] );
					if ( $content === (string) $row['post_content'] && $excerpt === (string) $row['post_excerpt'] ) {
						continue;
					}

					++$report['posts_updated'];
					if ( ! $dryRun ) {
						$destination->execute(
							"UPDATE {$table} SET post_content = :content, post_excerpt = :excerpt WHERE ID = :id",
							array(
							'content' => $content,
							'excerpt' => $excerpt,
							'id' => (int) $row['ID'],
							)
						);
					}
				}
			}
		);
	}

	/**
	 * Rewrite meta_value on destination postmeta rows containing a
	 * source domain (menu item `_menu_item_url`, page-builder data,
	 * serialized link payloads).
	 */
	private function scanMeta( Connection $destination, UrlRewriter $rewriter, array $domains, MergeConfig $config, bool $dryRun, array &$report ): void {
		$table = $destination->siteTable( 'postmeta', 1 );
		$params = array();
		$like = $this->domainLikeClause( array( 'meta_value' ), $domains, $params );

		$this->scanInBatches(
			$destination,
			"SELECT meta_id, meta_value FROM {$table} WHERE {$like} ORDER BY meta_id",
			$params,
			$config->batchSize,
			function ( array $rows ) use ( $destination, $table, $rewriter, $dryRun, &$report ): void {
				foreach ( $rows as $row ) {
					$value = $this->serializer->rewriteAny(
						(string) $row['meta_value'],
						static fn ( mixed $v ): mixed => is_string( $v ) ? $rewriter->rewrite( $v ) : $v
					);
					if ( $value === (string) $row['meta_value'] ) {
						continue;
					}

					++$report['postmeta_updated'];
					if ( ! $dryRun ) {
						$destination->execute(
							"UPDATE {$table} SET meta_value = :value WHERE meta_id = :id",
							array(
							'value' => $value,
							'id' => (int) $row['meta_id'],
							)
						);
					}
				}
			}
		);
	}

	/**
	 * Rewrite option_value on destination options rows containing a
	 * source domain (migrated plugin settings, `widget_*` payloads,
	 * `sidebars_widgets`, theme mods).
	 */
	private function scanOptions( Connection $destination, UrlRewriter $rewriter, array $domains, MergeConfig $config, bool $dryRun, array &$report ): void {
		$table = $destination->siteTable( 'options', 1 );
		$params = array();
		$like = $this->domainLikeClause( array( 'option_value' ), $domains, $params );

		$this->scanInBatches(
			$destination,
			"SELECT option_id, option_value FROM {$table} WHERE {$like} ORDER BY option_id",
			$params,
			$config->batchSize,
			function ( array $rows ) use ( $destination, $table, $rewriter, $dryRun, &$report ): void {
				foreach ( $rows as $row ) {
					$value = $this->serializer->rewriteAny(
						(string) $row['option_value'],
						static fn ( mixed $v ): mixed => is_string( $v ) ? $rewriter->rewrite( $v ) : $v
					);
					if ( $value === (string) $row['option_value'] ) {
						continue;
					}

					++$report['options_updated'];
					if ( ! $dryRun ) {
						$destination->execute(
							"UPDATE {$table} SET option_value = :value WHERE option_id = :id",
							array(
							'value' => $value,
							'id' => (int) $row['option_id'],
							)
						);
					}
				}
			}
		);
	}

	/**
	 * Fetch every dirty row matching the LIKE pre-filter (bounded by
	 * the domain filter, so the set stays small) and hand them to the
	 * rewrite callback in batch-sized chunks.
	 */
	private function scanInBatches( Connection $connection, string $sql, array $params, int $batchSize, callable $callback ): void {
		$rows = $connection->fetchAll( $sql, $params );
		foreach ( array_chunk( $rows, max( 1, $batchSize ) ) as $batch ) {
			$callback( $batch );
		}
	}

	/**
	 * `{col} LIKE :d0 OR {col} LIKE :d1 ...` over every column for every
	 * included source domain -- the pre-filter that bounds the scan to
	 * rows still containing a source URL. Bound params (appended to
	 * $params) keep domains with odd characters safe.
	 *
	 * @param string[]              $columns
	 * @param string[]              $domains
	 * @param array<string, string> $params
	 */
	private function domainLikeClause( array $columns, array $domains, array &$params ): string {
		$clauses = array();
		foreach ( $domains as $domainIndex => $domain ) {
			foreach ( $columns as $columnIndex => $column ) {
				// One placeholder per column x domain pair: PDO native
				// prepares (MySQL) reject a named placeholder used more
				// than once in a statement (HY093), so `:d0` cannot be
				// shared by post_content and post_excerpt.
				$key = "domain_like_{$domainIndex}_{$columnIndex}";
				$params[ $key ] = '%' . $domain . '%';
				$clauses[] = "{$column} LIKE :{$key}";
			}
		}

		return $clauses === array() ? '1 = 0' : '( ' . implode( ' OR ', $clauses ) . ' )';
	}

	/**
	 * Per-site media old-relative => new-relative map, reconstructed
	 * from each migrated attachment's source and destination file
	 * meta. Covers the main file plus every generated-size variant
	 * and `original_image` named in `_wp_attachment_metadata`, so
	 * content URLs land on the exact file that exists on disk even
	 * when a collision rename (`_site{id}` or a `-2` alternative)
	 * changed the name.
	 *
	 * @param Site[] $sites
	 *
	 * @return array<int, array<string, string>> blog_id => old relative => new relative.
	 */
	private function buildMediaMaps( Connection $source, Connection $destination, array $sites, IdMap $idMap ): array {
		$maps = array();
		$attachmentEntries = $idMap->entries( 'attachment' );

		foreach ( $sites as $site ) {
			$blogId = $site->blogId;
			$srcMetaTable = $source->siteTable( 'postmeta', $blogId );
			$destMetaTable = $destination->siteTable( 'postmeta', 1 );
			$maps[ $blogId ] = array();

			foreach ( $attachmentEntries as $key => $newId ) {
				[ $entrySite, $oldId ] = array_map( 'intval', explode( ':', (string) $key, 2 ) );
				if ( $entrySite !== $blogId ) {
					continue;
				}

				$oldRel = $this->attachedFile( $source, $srcMetaTable, $oldId );
				$newRel = $this->attachedFile( $destination, $destMetaTable, $newId );
				if ( $oldRel === null || $newRel === null ) {
					continue;
				}

				$maps[ $blogId ][ $oldRel ] = $newRel;

				foreach ( $this->variantBasenamePairs(
					$this->attachmentMetadata( $source, $srcMetaTable, $oldId ),
					$this->attachmentMetadata( $destination, $destMetaTable, $newId )
				) as $oldBase => $newBase ) {
					$maps[ $blogId ][ self::joinRelative( $oldRel, $oldBase ) ] = self::joinRelative( $newRel, $newBase );
				}
			}
		}

		return $maps;
	}

	/**
	 * The `_wp_attached_file` value of a post, or null.
	 */
	private function attachedFile( Connection $connection, string $metaTable, int $postId ): ?string {
		$value = $connection->fetchScalar(
			"SELECT meta_value FROM {$metaTable} WHERE post_id = :id AND meta_key = '_wp_attached_file' LIMIT 1",
			array( 'id' => $postId )
		);

		return is_string( $value ) && $value !== '' ? $value : null;
	}

	/**
	 * The unserialized `_wp_attachment_metadata` of a post, or [] when
	 * missing/unparseable. No object instantiation (untrusted data).
	 *
	 * @return array<string, mixed>
	 */
	private function attachmentMetadata( Connection $connection, string $metaTable, int $postId ): array {
		$value = $connection->fetchScalar(
			"SELECT meta_value FROM {$metaTable} WHERE post_id = :id AND meta_key = '_wp_attachment_metadata' LIMIT 1",
			array( 'id' => $postId )
		);

		if ( ! is_string( $value ) || $value === '' ) {
			return array();
		}

		$meta = @unserialize( $value, array( 'allowed_classes' => false ) );

		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * Pair each generated-size basename between a source and a
	 * destination `_wp_attachment_metadata` structure by size name,
	 * plus `original_image`: old basename => new basename.
	 *
	 * @param array<string, mixed> $sourceMeta
	 * @param array<string, mixed> $destMeta
	 *
	 * @return array<string, string>
	 */
	private function variantBasenamePairs( array $sourceMeta, array $destMeta ): array {
		$pairs = array();

		foreach ( (array) ( $sourceMeta['sizes'] ?? array() ) as $sizeName => $size ) {
			$oldBase = is_array( $size ) && isset( $size['file'] ) ? (string) $size['file'] : '';
			$newSize = $destMeta['sizes'][ $sizeName ] ?? null;
			$newBase = is_array( $newSize ) && isset( $newSize['file'] ) ? (string) $newSize['file'] : '';
			if ( $oldBase !== '' && $newBase !== '' ) {
				$pairs[ $oldBase ] = $newBase;
			}
		}

		foreach ( array( 'original_image', 'file' ) as $key ) {
			$oldBase = isset( $sourceMeta[ $key ] ) && is_string( $sourceMeta[ $key ] ) ? basename( (string) $sourceMeta[ $key ] ) : '';
			$newBase = isset( $destMeta[ $key ] ) && is_string( $destMeta[ $key ] ) ? basename( (string) $destMeta[ $key ] ) : '';
			if ( $oldBase !== '' && $newBase !== '' && $oldBase !== $newBase ) {
				$pairs[ $oldBase ] = $newBase;
			}
		}

		return $pairs;
	}

	/**
	 * Join a file's directory (taken from the attachment's relative
	 * path) with a basename into a relative path.
	 */
	private static function joinRelative( string $relativeFile, string $basename ): string {
		$dir = dirname( $relativeFile );

		return ( $dir === '.' ? '' : $dir . '/' ) . $basename;
	}

	/**
	 * The blog_id => old attachment ID => new ID map, for
	 * `?attachment_id=` link remapping.
	 *
	 * @return array<int, array<int, int>>
	 */
	private function attachmentNewIds( IdMap $idMap ): array {
		$bySite = array();
		foreach ( $idMap->entries( 'attachment' ) as $key => $newId ) {
			[ $siteId, $oldId ] = array_map( 'intval', explode( ':', (string) $key, 2 ) );
			$bySite[ $siteId ][ $oldId ] = $newId;
		}

		return $bySite;
	}

	/**
	 * The blog_ids whose uploads actually live under the legacy
	 * blogs.dir layout on disk -- the only sites where a `files/` URL
	 * means an upload rather than an ordinary page.
	 *
	 * @param Site[] $sites
	 *
	 * @return int[]
	 */
	private function legacySites( MergeConfig $config, array $sites ): array {
		$resolver = new UploadsPathResolver( $config->source->uploadsPath );
		$legacy = array();

		foreach ( $sites as $site ) {
			$root = $resolver->siteRootPath( $site->blogId );
			if ( $root !== null && str_contains( $root, '/blogs.dir/' ) ) {
				$legacy[] = $site->blogId;
			}
		}

		return $legacy;
	}
}
