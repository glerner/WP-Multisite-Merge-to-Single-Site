<?php

declare(strict_types=1);

namespace MergeMultisite\Tests\Integration;

use MergeMultisite\Db\Connection;
use MergeMultisite\Migration\TemplateRetagger;
use MergeMultisite\Tests\Support\SqliteTestCase;
use MergeMultisite\Tests\Support\WpTestSchema;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * TemplateRetagger against the SQLite fixture: plan() finds stale
 * theme-owned template rows, apply() retags them to the active
 * stylesheet inside one transaction.
 *
 * All fixture theme/post names are invented placeholders.
 *
 * @package MergeMultisite
 */
#[CoversClass( TemplateRetagger::class )]
final class TemplateRetaggerTest extends SqliteTestCase {

	private const BLOG_ID = 20;

	/**
	 * Seed blog 20: stylesheet "active-theme", one stale template, one
	 * stale part, one live bare-named active row, dormant global
	 * styles.
	 *
	 * @return array{0: Connection, 1: array{staleTemplateId: int, stalePartId: int,
	 *                                          livePageId: int, staleTtId: int,
	 *                                          activeTtId: int}}
	 */
	private function seed(): array {
		$pdo    = $this->newSqlitePdo( 'wp_', array( self::BLOG_ID ) );
		$source = $this->sqliteConnection( 'wp_', array( self::BLOG_ID ), '/tmp/uploads', null, $pdo );

		$posts    = 'wp_20_posts';
		$postMeta = 'wp_20_postmeta';
		$rels     = 'wp_20_term_relationships';
		$options  = 'wp_20_options';

		WpTestSchema::insertOption(
			$pdo,
			$options,
			array(
				'option_name'  => 'stylesheet',
				'option_value' => 'active-theme',
			)
		);

		$activeTtId = $this->insertThemeTerm( $pdo, 'active-theme' );
		$staleTtId  = $this->insertThemeTerm( $pdo, 'old-theme' );

		$staleTemplateId = WpTestSchema::insertPost(
			$pdo,
			$posts,
			array(
				'post_type' => 'wp_template',
				'post_name' => 'old-theme//page',
			)
		);
		WpTestSchema::insertTermRelationship(
			$pdo,
			$rels,
			array(
				'object_id'        => $staleTemplateId,
				'term_taxonomy_id' => $staleTtId,
			)
		);

		$stalePartId = WpTestSchema::insertPost(
			$pdo,
			$posts,
			array(
				'post_type' => 'wp_template_part',
				'post_name' => 'old-theme//header',
			)
		);
		WpTestSchema::insertTermRelationship(
			$pdo,
			$rels,
			array(
				'object_id'        => $stalePartId,
				'term_taxonomy_id' => $staleTtId,
			)
		);

		// A live "page" row (bare post_name + active wp_theme term)
		// already exists, so retagging the stale one would produce a
		// duplicate slug -> CONFIRMED PRESENT.
		$livePageId = WpTestSchema::insertPost(
			$pdo,
			$posts,
			array(
				'post_type' => 'wp_template',
				'post_name' => 'page',
			)
		);
		WpTestSchema::insertTermRelationship(
			$pdo,
			$rels,
			array(
				'object_id'        => $livePageId,
				'term_taxonomy_id' => $activeTtId,
			)
		);

		// A page that explicitly picked the stale template.
		$pageId = WpTestSchema::insertPost(
			$pdo,
			$posts,
			array( 'post_type' => 'page' )
		);
		WpTestSchema::insertPostMeta(
			$pdo,
			$postMeta,
			array(
				'post_id'    => $pageId,
				'meta_key'   => '_wp_page_template',
				'meta_value' => 'old-theme//page',
			)
		);

		// Dormant + active global styles. One dormant row is the
		// untouched skeleton marker; the other holds real
		// customizations.
		WpTestSchema::insertPost(
			$pdo,
			$posts,
			array(
				'post_type' => 'wp_global_styles',
				'post_name' => 'wp-global-styles-old-theme',
			)
		);
		WpTestSchema::insertPost(
			$pdo,
			$posts,
			array(
				'post_type'    => 'wp_global_styles',
				'post_name'    => 'wp-global-styles-older-theme',
				'post_content' => '{"version": 2, "styles": {"color": {"text": "red"}}}',
			)
		);
		WpTestSchema::insertPost(
			$pdo,
			$posts,
			array(
				'post_type' => 'wp_global_styles',
				'post_name' => 'wp-global-styles-active-theme',
			)
		);

		return array(
			$source,
			array(
				'staleTemplateId' => $staleTemplateId,
				'stalePartId'     => $stalePartId,
				'livePageId'      => $livePageId,
				'staleTtId'       => $staleTtId,
				'activeTtId'      => $activeTtId,
			),
		);
	}

	public function testPlanFindsStaleRowsAndDormantGlobalStyles(): void {
		[ $source, $ids ] = $this->seed();
		$plan             = ( new TemplateRetagger( $source, self::BLOG_ID ) )->plan();

		self::assertSame( 'active-theme', $plan['active'] );
		self::assertCount( 2, $plan['operations'] );

		$byName = array_column( $plan['operations'], null, 'oldName' );

		$pageOp = $byName['old-theme//page'];
		self::assertSame( $ids['staleTemplateId'], $pageOp['id'] );
		self::assertSame( 'page', $pageOp['slug'] );
		self::assertSame( 'page', $pageOp['newName'] );
		self::assertSame( 'old-theme', $pageOp['oldTheme'] );
		self::assertSame( 'old-theme//page', $pageOp['oldId'] );
		self::assertSame( 'active-theme//page', $pageOp['newId'] );
		self::assertTrue( $pageOp['activeExists'] );
		self::assertSame( $ids['livePageId'], $pageOp['activeId'] );
		self::assertSame( 1, $pageOp['metaRefs'] );

		$headerOp = $byName['old-theme//header'];
		self::assertSame( $ids['stalePartId'], $headerOp['id'] );
		self::assertSame( 'header', $headerOp['newName'] );
		self::assertFalse( $headerOp['activeExists'] );
		self::assertNull( $headerOp['activeId'] );
		self::assertSame( 0, $headerOp['metaRefs'] );

		self::assertCount( 2, $plan['dormantGlobalStyles'] );
		$stylesByName = array_column( $plan['dormantGlobalStyles'], 'empty', 'name' );
		self::assertTrue( $stylesByName['wp-global-styles-old-theme'] );
		self::assertFalse( $stylesByName['wp-global-styles-older-theme'] );
	}

	public function testPlanRetagsBareRowsByTermAndSkipsLiveRows(): void {
		[ $source, $ids ] = $this->seed();

		// Bare post_name + dormant term is dormant: resolution only
		// matches rows tagged to the active stylesheet.
		$bareId = WpTestSchema::insertPost(
			$source->pdo(),
			'wp_20_posts',
			array(
				'post_type' => 'wp_template_part',
				'post_name' => 'footer',
			)
		);
		WpTestSchema::insertTermRelationship(
			$source->pdo(),
			'wp_20_term_relationships',
			array(
				'object_id'        => $bareId,
				'term_taxonomy_id' => $ids['staleTtId'],
			)
		);

		// Bare post_name + active term is LIVE -- must not be touched.
		$liveFooterId = WpTestSchema::insertPost(
			$source->pdo(),
			'wp_20_posts',
			array(
				'post_type' => 'wp_template_part',
				'post_name' => 'header-banner',
			)
		);
		WpTestSchema::insertTermRelationship(
			$source->pdo(),
			'wp_20_term_relationships',
			array(
				'object_id'        => $liveFooterId,
				'term_taxonomy_id' => $ids['activeTtId'],
			)
		);

		// Bare post_name + no term at all is dormant too.
		WpTestSchema::insertPost(
			$source->pdo(),
			'wp_20_posts',
			array(
				'post_type' => 'wp_template_part',
				'post_name' => 'orphan',
			)
		);

		$plan = ( new TemplateRetagger( $source, self::BLOG_ID ) )->plan();

		$byName = array_column( $plan['operations'], null, 'oldName' );

		// post_name is already the bare slug -- the retag only moves
		// the wp_theme term, so newName equals oldName.
		self::assertArrayHasKey( 'footer', $byName );
		self::assertSame( 'footer', $byName['footer']['slug'] );
		self::assertSame( 'footer', $byName['footer']['newName'] );
		self::assertSame( 'old-theme', $byName['footer']['oldTheme'] );
		self::assertSame( 'old-theme//footer', $byName['footer']['oldId'] );

		self::assertArrayHasKey( 'orphan', $byName );
		self::assertSame( '', $byName['orphan']['oldTheme'] );
		self::assertSame( '', $byName['orphan']['oldId'] );
		self::assertSame( 0, $byName['orphan']['metaRefs'] );

		self::assertArrayNotHasKey( 'header-banner', $byName );
	}

	public function testTemplateOptionReadsOptionAndFallsBackToStylesheet(): void {
		[ $source ] = $this->seed();
		$retagger   = new TemplateRetagger( $source, self::BLOG_ID );

		// No `template` option seeded: standalone-theme semantics.
		self::assertSame( 'active-theme', $retagger->templateOption() );

		WpTestSchema::insertOption(
			$source->pdo(),
			'wp_20_options',
			array(
				'option_name'  => 'template',
				'option_value' => 'recorded-parent',
			)
		);

		self::assertSame( 'recorded-parent', $retagger->templateOption() );
	}

	public function testSiteUrlReadsHomeThenSiteurl(): void {
		[ $source ] = $this->seed();
		$retagger   = new TemplateRetagger( $source, self::BLOG_ID );

		self::assertSame( '', $retagger->siteUrl() );

		WpTestSchema::insertOption(
			$source->pdo(),
			'wp_20_options',
			array(
				'option_name'  => 'siteurl',
				'option_value' => 'https://wp.example.test',
			)
		);
		self::assertSame( 'https://wp.example.test', $retagger->siteUrl() );

		// `home` wins over `siteurl` when both exist.
		WpTestSchema::insertOption(
			$source->pdo(),
			'wp_20_options',
			array(
				'option_name'  => 'home',
				'option_value' => 'https://example.test/site/',
			)
		);
		self::assertSame( 'https://example.test/site/', $retagger->siteUrl() );
	}

	/**
	 * Inserts a wp_theme term plus its term_taxonomy row, returning
	 * the term_taxonomy_id for relationships.
	 */
	private function insertThemeTerm( \PDO $pdo, string $theme ): int {
		$termId = WpTestSchema::insertTerm(
			$pdo,
			'wp_20_terms',
			array(
				'name' => $theme,
				'slug' => $theme,
			)
		);

		return WpTestSchema::insertTermTaxonomy(
			$pdo,
			'wp_20_term_taxonomy',
			array(
				'term_id'  => $termId,
				'taxonomy' => 'wp_theme',
			)
		);
	}

	public function testApplyRenamesRetagsAndRewritesMeta(): void {
		[ $source, $ids ] = $this->seed();
		$retagger         = new TemplateRetagger( $source, self::BLOG_ID );

		$retagger->apply( $retagger->plan()['operations'] );

		$renamed = $source->fetchAll(
			"SELECT ID, post_name FROM wp_20_posts WHERE post_type IN ('wp_template','wp_template_part') ORDER BY ID"
		);
		self::assertSame(
			array( 'page', 'header', 'page' ),
			array_column( $renamed, 'post_name' )
		);

		// Every template row now relates only to the active wp_theme
		// term, the live row's pre-existing relationship included.
		$activeTtId = (int) $source->fetchScalar(
			"SELECT tt.term_taxonomy_id FROM wp_20_term_taxonomy tt JOIN wp_20_terms t ON t.term_id = tt.term_id WHERE tt.taxonomy = 'wp_theme' AND t.name = 'active-theme'"
		);
		self::assertSame( $ids['activeTtId'], $activeTtId );

		$rels = $source->fetchAll(
			'SELECT object_id, term_taxonomy_id FROM wp_20_term_relationships ORDER BY object_id'
		);
		self::assertSame(
			array(
				array(
					'object_id'        => $ids['staleTemplateId'],
					'term_taxonomy_id' => $activeTtId,
				),
				array(
					'object_id'        => $ids['stalePartId'],
					'term_taxonomy_id' => $activeTtId,
				),
				array(
					'object_id'        => $ids['livePageId'],
					'term_taxonomy_id' => $activeTtId,
				),
			),
			$rels
		);

		$meta = $source->fetchScalar(
			"SELECT meta_value FROM wp_20_postmeta WHERE meta_key = '_wp_page_template'"
		);
		self::assertSame( 'active-theme//page', $meta );

		// Dormant global styles are reported but never retagged.
		$dormant = $source->fetchScalar(
			"SELECT post_name FROM wp_20_posts WHERE post_type = 'wp_global_styles' AND post_name LIKE '%old-theme%'"
		);
		self::assertSame( 'wp-global-styles-old-theme', $dormant );
	}
}
