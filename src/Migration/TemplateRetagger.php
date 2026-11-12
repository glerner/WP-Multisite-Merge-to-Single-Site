<?php

declare(strict_types=1);

namespace MergeMultisite\Migration;

use MergeMultisite\Db\Connection;

/**
 * Plans and applies a retag of stale wp_template/wp_template_part
 * rows on one site of the SOURCE multisite.
 *
 * Resolution looks a row up by post_name = the bare slug ("footer")
 * plus a wp_theme term matching the template ID's theme half.
 * "theme//slug" is the template ID format -- it is NOT stored in
 * post_name by current WordPress. Two shapes are dormant:
 *   1. post_name holds the whole ID ("oldtheme//slug") -- the early
 *      block-theme storage format; resolution never matches it.
 *   2. post_name is a bare slug but its wp_theme term is not the
 *      active stylesheet, or the term is missing entirely.
 * Retagging the row -- not editing each page -- fixes every page
 * that resolves to that slug at once:
 *   1. post_name becomes the bare slug.
 *   2. Its wp_theme term relationship points at the active theme.
 *   3. _wp_page_template meta rows holding the row's old template
 *      ID ("oldtheme//slug") are rewritten to the new ID.
 *
 * All reads and writes are plain SQL on the source database through
 * Connection -- no wp-cli, so it works from any directory whether
 * the source DB is Lando, Local, or plain MySQL.
 *
 * @package MergeMultisite
 */
final class TemplateRetagger {

	public function __construct(
		private readonly Connection $source,
		private readonly int $blogId,
	) {}

	/**
	 * The site's active stylesheet (theme directory name).
	 *
	 * @throws \RuntimeException When the stylesheet option is missing.
	 */
	public function stylesheet(): string {
		$options = $this->source->siteTable( 'options', $this->blogId );
		$value   = $this->source->fetchScalar(
			sprintf( 'SELECT option_value FROM %s WHERE option_name = :name', $options ),
			array( 'name' => 'stylesheet' )
		);

		if ( ! is_string( $value ) || $value === '' ) {
			throw new \RuntimeException(
				sprintf( 'No "stylesheet" option found in %s -- is --site=%d a real blog?', $options, $this->blogId )
			);
		}

		return $value;
	}

	/**
	 * The site's `template` option -- the recorded parent theme, which
	 * can lag the active theme's `Template:` header after a manual
	 * theme switch. Falls back to the stylesheet when the option is
	 * missing, matching TemplateContextCollector.
	 */
	public function templateOption(): string {
		$options = $this->source->siteTable( 'options', $this->blogId );
		$value   = $this->source->fetchScalar(
			sprintf( 'SELECT option_value FROM %s WHERE option_name = :name', $options ),
			array( 'name' => 'template' )
		);

		return is_string( $value ) && $value !== '' ? $value : $this->stylesheet();
	}

	/**
	 * The site's front-end URL (the `home` option, falling back to
	 * `siteurl`) for wp-cli `--url=` arguments, or '' when neither
	 * option is set.
	 */
	public function siteUrl(): string {
		$options = $this->source->siteTable( 'options', $this->blogId );
		foreach ( array( 'home', 'siteurl' ) as $name ) {
			$value = $this->source->fetchScalar(
				sprintf( 'SELECT option_value FROM %s WHERE option_name = :name', $options ),
				array( 'name' => $name )
			);
			if ( is_string( $value ) && $value !== '' ) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * The retag plan for this site.
	 *
	 * @return array{active: string,
	 *               operations: array<int, array{id: int, postType: string, slug: string,
	 *                                            oldName: string, newName: string,
	 *                                            oldTheme: string, oldId: string, newId: string,
	 *                                            activeExists: bool, activeId: int|null, metaRefs: int}>,
	 *               dormantGlobalStyles: array<int, array{id: int, name: string, empty: bool}>}
	 *         operations: one per dormant row. activeExists means a
	 *         live row (bare slug + active theme term) already covers
	 *         the slug, so retagging creates a duplicate and the
	 *         caller should force a human decision; activeId is that
	 *         live row's post ID for the doc's diff procedure.
	 *         dormantGlobalStyles are dormant theme customizations,
	 *         not page templates -- report only; 'empty' marks rows
	 *         holding just the skeleton marker JSON (no
	 *         customizations to keep).
	 */
	public function plan(): array {
		$active   = $this->stylesheet();
		$posts    = $this->source->siteTable( 'posts', $this->blogId );
		$postMeta = $this->source->siteTable( 'postmeta', $this->blogId );
		$rels     = $this->source->siteTable( 'term_relationships', $this->blogId );
		$tax      = $this->source->siteTable( 'term_taxonomy', $this->blogId );
		$terms    = $this->source->siteTable( 'terms', $this->blogId );

		// Resolution matches post_name = bare slug plus a wp_theme
		// term for the theme. A row is dormant when its post_name
		// still carries the old "theme//slug" ID format, or when its
		// term is not the active stylesheet (or missing).
		$rows = $this->source->fetchAll(
			sprintf(
				'SELECT p.ID, p.post_type, p.post_name,'
				. ' (SELECT t.name FROM %s r'
				. ' JOIN %s x ON r.term_taxonomy_id = x.term_taxonomy_id'
				. ' JOIN %s t ON x.term_id = t.term_id'
				. " WHERE r.object_id = p.ID AND x.taxonomy = 'wp_theme' LIMIT 1) AS theme"
				. ' FROM %s p'
				. " WHERE p.post_type IN ('wp_template', 'wp_template_part')"
				. " AND p.post_status NOT IN ('trash', 'auto-draft')"
				. ' ORDER BY p.post_type, p.post_name',
				$rels,
				$tax,
				$terms,
				$posts
			)
		);

		$operations = array();
		foreach ( $rows as $row ) {
			$oldName  = (string) $row['post_name'];
			$oldTheme = $row['theme'] !== null ? (string) $row['theme'] : '';
			$prefixed = str_contains( $oldName, '//' );

			if ( ! $prefixed && $oldTheme === $active ) {
				continue;
			}

			$slug = $prefixed
				? (string) substr( $oldName, strpos( $oldName, '//' ) + 2 )
				: $oldName;

			// A dormant row's template ID is its stored name when it
			// holds the old format, else "its theme//slug".
			$oldId = $prefixed
				? $oldName
				: ( $oldTheme !== '' ? $oldTheme . '//' . $slug : '' );

			$liveId = $this->source->fetchScalar(
				sprintf(
					'SELECT p.ID FROM %s p'
					. ' JOIN %s r ON r.object_id = p.ID'
					. ' JOIN %s x ON r.term_taxonomy_id = x.term_taxonomy_id'
					. ' JOIN %s t ON x.term_id = t.term_id'
					. ' WHERE p.post_type = :type AND p.post_name = :slug'
					. " AND x.taxonomy = 'wp_theme' AND t.name = :active"
					. ' LIMIT 1',
					$posts,
					$rels,
					$tax,
					$terms
				),
				array(
					'type'   => (string) $row['post_type'],
					'slug'   => $slug,
					'active' => $active,
				)
			);

			$operations[] = array(
				'id'           => (int) $row['ID'],
				'postType'     => (string) $row['post_type'],
				'slug'         => $slug,
				'oldName'      => $oldName,
				'newName'      => $slug,
				'oldTheme'     => $oldTheme,
				'oldId'        => $oldId,
				'newId'        => $active . '//' . $slug,
				'activeExists' => $liveId !== null,
				'activeId'     => $liveId !== null ? (int) $liveId : null,
				'metaRefs'     => $oldId === ''
					? 0
					: (int) $this->source->fetchScalar(
						sprintf(
							'SELECT COUNT(*) FROM %s WHERE meta_key = :key AND meta_value = :value',
							$postMeta
						),
						array(
							'key'   => '_wp_page_template',
							'value' => $oldId,
						)
					),
			);
		}

		$dormant = array_map(
			static fn ( array $row ) => array(
				'id'    => (int) $row['ID'],
				'name'  => (string) $row['post_name'],
				'empty' => ! GlobalStyles::hasCustomizations( (string) $row['post_content'] ),
			),
			$this->source->fetchAll(
				sprintf(
					"SELECT ID, post_name, post_content FROM %s WHERE post_type = 'wp_global_styles'"
					. ' AND post_name <> :active ORDER BY post_name',
					$posts
				),
				array( 'active' => 'wp-global-styles-' . $active )
			)
		);

		return array(
			'active'               => $active,
			'operations'           => $operations,
			'dormantGlobalStyles'  => $dormant,
		);
	}

	/**
	 * Apply a set of plan operations inside one transaction.
	 *
	 * @param array<int, array{id: int, newName: string, oldId: string, newId: string}> $operations
	 *        Entries from plan(), optionally filtered by the caller.
	 *
	 * @throws \Throwable Re-thrown after rollback.
	 */
	public function apply( array $operations ): void {
		$this->source->beginTransaction();

		try {
			$termTaxonomyId = $this->ensureThemeTerm( $this->stylesheet() );

			foreach ( $operations as $operation ) {
				$this->retagRow( $operation, $termTaxonomyId );
			}

			$this->source->commit();
		} catch ( \Throwable $exception ) {
			$this->source->rollBack();

			throw $exception;
		}
	}

	/**
	 * The wp_theme term_taxonomy_id for the active theme, creating the
	 * term and term_taxonomy rows when the theme has never customized
	 * templates on this site.
	 */
	private function ensureThemeTerm( string $theme ): int {
		$terms        = $this->source->siteTable( 'terms', $this->blogId );
		$termTaxonomy = $this->source->siteTable( 'term_taxonomy', $this->blogId );

		$existing = $this->source->fetchScalar(
			sprintf(
				'SELECT tt.term_taxonomy_id FROM %s tt'
				. ' JOIN %s t ON t.term_id = tt.term_id'
				. " WHERE tt.taxonomy = 'wp_theme' AND t.name = :theme",
				$termTaxonomy,
				$terms
			),
			array( 'theme' => $theme )
		);

		if ( $existing !== null ) {
			return (int) $existing;
		}

		$this->source->execute(
			sprintf( 'INSERT INTO %s (name, slug) VALUES (:name, :slug)', $terms ),
			array(
				'name' => $theme,
				'slug' => $theme,
			)
		);
		$termId = $this->source->lastInsertId();

		$this->source->execute(
			sprintf(
				"INSERT INTO %s (term_id, taxonomy, description, parent, count) VALUES (:id, 'wp_theme', '', 0, 0)",
				$termTaxonomy
			),
			array( 'id' => $termId )
		);

		return $this->source->lastInsertId();
	}

	/**
	 * Retag one row: normalize post_name to the bare slug, move its
	 * wp_theme relationship to the active term, and rewrite
	 * _wp_page_template references from the old template ID to the
	 * new one.
	 *
	 * @param array{id: int, newName: string, oldId: string, newId: string} $operation
	 */
	private function retagRow( array $operation, int $termTaxonomyId ): void {
		$posts         = $this->source->siteTable( 'posts', $this->blogId );
		$postMeta      = $this->source->siteTable( 'postmeta', $this->blogId );
		$termTaxonomy  = $this->source->siteTable( 'term_taxonomy', $this->blogId );
		$relationships = $this->source->siteTable( 'term_relationships', $this->blogId );

		$this->source->execute(
			sprintf( 'UPDATE %s SET post_name = :new WHERE ID = :id', $posts ),
			array(
				'new' => $operation['newName'],
				'id'  => $operation['id'],
			)
		);

		// Replace every wp_theme relationship with one to the active
		// term. Delete-then-insert avoids a duplicate-key error when the
		// row already also relates to the active term.
		$this->source->execute(
			sprintf(
				'DELETE FROM %s WHERE object_id = :id AND term_taxonomy_id IN'
				. " (SELECT term_taxonomy_id FROM %s WHERE taxonomy = 'wp_theme')",
				$relationships,
				$termTaxonomy
			),
			array( 'id' => $operation['id'] )
		);
		$this->source->insertIgnore(
			sprintf(
				'INSERT IGNORE INTO %s (object_id, term_taxonomy_id, term_order) VALUES (:id, :tt, 0)',
				$relationships
			),
			array(
				'id' => $operation['id'],
				'tt' => $termTaxonomyId,
			)
		);

		if ( $operation['oldId'] !== '' ) {
			$this->source->execute(
				sprintf(
					'UPDATE %s SET meta_value = :new WHERE meta_key = :key AND meta_value = :old',
					$postMeta
				),
				array(
					'new' => $operation['newId'],
					'key' => '_wp_page_template',
					'old' => $operation['oldId'],
				)
			);
		}
	}
}
