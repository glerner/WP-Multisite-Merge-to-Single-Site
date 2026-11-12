<?php

declare(strict_types=1);

namespace MergeMultisite\Tests\Integration;

use MergeMultisite\Audit\Checks\ThemeResolutionCheck;
use MergeMultisite\Config\DatabaseConfig;
use MergeMultisite\Db\Connection;
use MergeMultisite\Migration\Site;
use MergeMultisite\Tests\Support\SqliteTestCase;
use MergeMultisite\Tests\Support\WpTestSchema;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * ThemeResolutionCheck against the SQLite fixture + a tmp themes dir:
 * site 1 runs a child theme whose `template` option is stale, site 2
 * runs a classic theme. All theme/post names are invented
 * placeholders.
 *
 * @package MergeMultisite
 */
#[CoversClass( ThemeResolutionCheck::class )]
final class ThemeResolutionCheckTest extends SqliteTestCase {

	private string $wpContentDir;

	protected function setUp(): void {
		parent::setUp();

		$this->wpContentDir = sys_get_temp_dir() . '/merge-multisite-theme-resolution-test-' . bin2hex( random_bytes( 4 ) );

		mkdir( $this->wpContentDir . '/themes/child-theme/templates', 0775, true );
		mkdir( $this->wpContentDir . '/themes/parent-theme/templates', 0775, true );
		mkdir( $this->wpContentDir . '/themes/classic-theme', 0775, true );

		file_put_contents(
			$this->wpContentDir . '/themes/child-theme/style.css',
			"/*\nTheme Name: Child Theme\nTemplate: parent-theme\n*/\n"
		);
		file_put_contents(
			$this->wpContentDir . '/themes/child-theme/templates/index.html',
			'<!-- wp:paragraph --><p>child</p><!-- /wp:paragraph -->'
		);
		file_put_contents(
			$this->wpContentDir . '/themes/parent-theme/style.css',
			"/*\nTheme Name: Parent Theme\n*/\n"
		);
		file_put_contents(
			$this->wpContentDir . '/themes/parent-theme/templates/index.html',
			'<!-- wp:paragraph --><p>parent</p><!-- /wp:paragraph -->'
		);
		file_put_contents(
			$this->wpContentDir . '/themes/classic-theme/style.css',
			"/*\nTheme Name: Classic Theme\n*/\n"
		);
	}

	protected function tearDown(): void {
		$this->removeDirectory( $this->wpContentDir );
		parent::tearDown();
	}

	/**
	 * Blog 1: stylesheet "child-theme" (parent "parent-theme" via the
	 * style.css header) but a stale `template` option "old-theme" --
	 * plus one live row, one dormant-term row, one old-format row.
	 * Blog 2: classic theme, no dormant rows.
	 *
	 * @return array{0: Connection, 1: Site[]}
	 */
	private function seed(): array {
		$source = $this->sqliteConnection(
			'wp_',
			array( 1, 2 ),
			$this->wpContentDir . '/uploads'
		);
		$pdo    = $source->pdo();

		foreach (
			array(
				1 => 'child-theme',
				2 => 'classic-theme',
			) as $blogId => $stylesheet
		) {
			$options = $source->siteTable( 'options', $blogId );
			WpTestSchema::insertOption(
				$pdo,
				$options,
				array(
					'option_name'  => 'stylesheet',
					'option_value' => $stylesheet,
				)
			);
		}
		WpTestSchema::insertOption(
			$pdo,
			$source->siteTable( 'options', 1 ),
			array(
				'option_name'  => 'template',
				'option_value' => 'old-theme',
			)
		);
		WpTestSchema::insertOption(
			$pdo,
			$source->siteTable( 'options', 2 ),
			array(
				'option_name'  => 'template',
				'option_value' => 'classic-theme',
			)
		);

		$oldTtId    = $this->insertThemeTerm( $pdo, $source, 1, 'old-theme' );
		$activeTtId = $this->insertThemeTerm( $pdo, $source, 1, 'child-theme' );

		$relate = function ( int $postId, int $ttId ) use ( $pdo, $source ): void {
			WpTestSchema::insertTermRelationship(
				$pdo,
				$source->siteTable( 'term_relationships', 1 ),
				array(
					'object_id'        => $postId,
					'term_taxonomy_id' => $ttId,
				)
			);
		};

		// Live row: bare slug + active term -- must not be reported.
		$liveId = WpTestSchema::insertPost(
			$pdo,
			$source->siteTable( 'posts', 1 ),
			array(
				'post_type' => 'wp_template_part',
				'post_name' => 'header',
			)
		);
		$relate( $liveId, $activeTtId );

		// Dormant row: bare slug + dormant term.
		$footerId = WpTestSchema::insertPost(
			$pdo,
			$source->siteTable( 'posts', 1 ),
			array(
				'post_type' => 'wp_template_part',
				'post_name' => 'footer',
			)
		);
		$relate( $footerId, $oldTtId );

		// Dormant row: old "theme//slug" storage format.
		$pageId = WpTestSchema::insertPost(
			$pdo,
			$source->siteTable( 'posts', 1 ),
			array(
				'post_type' => 'wp_template',
				'post_name' => 'old-theme//page',
			)
		);
		$relate( $pageId, $oldTtId );

		// Plugin-owned row: not a dormant leftover.
		$pluginId = WpTestSchema::insertPost(
			$pdo,
			$source->siteTable( 'posts', 1 ),
			array(
				'post_type' => 'wp_template',
				'post_name' => 'mini-cart',
			)
		);
		$relate( $pluginId, $this->insertThemeTerm( $pdo, $source, 1, 'shop-plugin/shop-plugin' ) );

		return array(
			$source,
			array(
				new Site( blogId: 1, domain: 'one.example.test', path: '/', title: 'One', deleted: false, included: true ),
				new Site( blogId: 2, domain: 'two.example.test', path: '/two/', title: 'Two', deleted: false, included: true ),
			),
		);
	}

	public function testStaleTemplateOptionWarnsWithDocRef(): void {
		[ $source, $sites ] = $this->seed();

		$findings = ( new ThemeResolutionCheck() )->run( $source, $this->config(), $sites );

		$mismatch = array_values(
			array_filter(
				$findings,
				static fn ( $finding ): bool => $finding->checkName === 'theme-resolution.option-mismatch'
			)
		);

		self::assertCount( 1, $mismatch );
		self::assertSame( 'warning', $mismatch[0]->severity );
		self::assertSame( 1, $mismatch[0]->context['blog_id'] );
		self::assertSame( 'old-theme', $mismatch[0]->context['template_option'] );
		self::assertSame( 'parent-theme', $mismatch[0]->context['resolved_parent'] );
		self::assertStringContainsString( 'docs/template-troubleshooting.md', $mismatch[0]->message );
		self::assertStringContainsString( 'footer', $mismatch[0]->message );
	}

	public function testDormantRowsAreReportedPerSite(): void {
		[ $source, $sites ] = $this->seed();

		$findings = ( new ThemeResolutionCheck() )->run( $source, $this->config(), $sites );

		$dormant = array_values(
			array_filter(
				$findings,
				static fn ( $finding ): bool => $finding->checkName === 'theme-resolution.dormant-rows'
			)
		);

		self::assertCount( 1, $dormant );
		self::assertSame( 'info', $dormant[0]->severity );
		self::assertSame( 1, $dormant[0]->context['blog_id'] );
		self::assertSame(
			array(
				'footer'          => 'old-theme',
				'old-theme//page' => 'old-theme',
			),
			$dormant[0]->context['rows']
		);
	}

	public function testClassicThemeIsInfoNotFault(): void {
		[ $source, $sites ] = $this->seed();

		$findings = ( new ThemeResolutionCheck() )->run( $source, $this->config(), $sites );

		$classic = array_values(
			array_filter(
				$findings,
				static fn ( $finding ): bool => $finding->checkName === 'theme-resolution.classic-theme'
			)
		);

		self::assertCount( 1, $classic );
		self::assertSame( 'info', $classic[0]->severity );
		self::assertSame( 2, $classic[0]->context['blog_id'] );

		// The consistent site produced no mismatch warning.
		self::assertCount(
			0,
			array_filter(
				$findings,
				static fn ( $finding ): bool => $finding->checkName === 'theme-resolution.option-mismatch'
					&& $finding->context['blog_id'] === 2
			)
		);
	}

	/**
	 * A MergeConfig whose destination uploadsPath sits beside the tmp
	 * themes dir, so TemplateContextCollector reads the fixture
	 * style.css headers (the check resolves theme facts against the
	 * deploy dir, i.e. destination).
	 */
	private function config(): \MergeMultisite\Config\MergeConfig {
		return $this->testConfig(
			overrides: array(
				'source'      => new DatabaseConfig(
					host: 'localhost',
					port: 3306,
					socket: null,
					database: 'test-source',
					username: 'test',
					password: '',
					charset: 'utf8mb4',
					tablePrefix: 'wp_',
					uploadsPath: $this->wpContentDir . '/uploads',
					label: 'source',
				),
				'destination' => new DatabaseConfig(
					host: 'localhost',
					port: 3306,
					socket: null,
					database: 'test-destination',
					username: 'test',
					password: '',
					charset: 'utf8mb4',
					tablePrefix: 'wp_',
					uploadsPath: $this->wpContentDir . '/uploads',
					label: 'destination',
				),
			)
		);
	}

	/**
	 * Inserts a wp_theme term plus its term_taxonomy row, returning
	 * the term_taxonomy_id for relationships.
	 */
	private function insertThemeTerm( \PDO $pdo, Connection $source, int $blogId, string $theme ): int {
		$termId = WpTestSchema::insertTerm(
			$pdo,
			$source->siteTable( 'terms', $blogId ),
			array(
				'name' => $theme,
				'slug' => $theme,
			)
		);

		return WpTestSchema::insertTermTaxonomy(
			$pdo,
			$source->siteTable( 'term_taxonomy', $blogId ),
			array(
				'term_id'  => $termId,
				'taxonomy' => 'wp_theme',
			)
		);
	}
}
