<?php

declare(strict_types=1);

namespace MergeMultisite\Tests\Integration;

use MergeMultisite\Db\Connection;
use MergeMultisite\Migration\IdMap;
use MergeMultisite\Migration\MigrationTable;
use MergeMultisite\Migration\Site;
use MergeMultisite\Migration\UrlRewriteMigrator;
use MergeMultisite\Support\Logger;
use MergeMultisite\Tests\Support\SqliteTestCase;
use MergeMultisite\Tests\Support\WpTestSchema;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * UrlRewriteMigrator end-to-end on SQLite: the redirect map is
 * derived from source+destination post hierarchies and the IdMap,
 * destination posts/postmeta/options rows still carrying source
 * domains get rewritten (mapped permalink hits, uploads paths with
 * collision renames, domain collapse), serialized option payloads
 * keep valid byte lengths, dry-run writes nothing, and the six
 * redirect files are emitted under generate_redirect_files.
 *
 * The IdMap is seeded the way earlier phases leave it (posts +
 * attachments), so this test isolates the URL phase's own behaviour.
 * All domains, slugs, and file names are invented fixtures.
 *
 * @package MergeMultisite
 */
#[CoversClass( UrlRewriteMigrator::class )]
final class UrlRewriteMigratorTest extends SqliteTestCase {

	private Connection $source;

	private Connection $destination;

	private IdMap $idMap;

	private string $reportDir;

	protected function setUp(): void {
		parent::setUp();

		$this->source = $this->sqliteConnection( 'wp_', array( 1, 7 ) );
		$this->destination = $this->sqliteConnection( 'wp_', array( 1 ) );
		$this->idMap = new IdMap();

		$this->reportDir = sys_get_temp_dir() . '/urlrewrite-report-' . uniqid( '', true );
		mkdir( $this->reportDir, 0775, true );
	}

	protected function tearDown(): void {
		$this->removeDirectory( $this->reportDir );
		parent::tearDown();
	}

	/**
	 * Seed the fixture: site 7 source posts (about, contact-me), the
	 * migrated destination posts they became (about, contact), a
	 * renamed attachment on both sides, and destination rows still
	 * carrying beta.example.test URLs.
	 */
	private function seed(): void {
		$srcPosts7 = $this->source->siteTable( 'posts', 7 );
		$destPosts = $this->destination->siteTable( 'posts', 1 );
		$destMeta = $this->destination->siteTable( 'postmeta', 1 );
		$destOptions = $this->destination->siteTable( 'options', 1 );

		// Site 7 source rows (old permalinks).
		WpTestSchema::insertPost(
			$this->source->pdo(),
			$srcPosts7,
			array(
			'ID' => 41,
			'post_name' => 'about',
			'post_type' => 'page',
			)
		);
		WpTestSchema::insertPost(
			$this->source->pdo(),
			$srcPosts7,
			array(
			'ID' => 42,
			'post_name' => 'contact-me',
			'post_type' => 'page',
			)
		);
		WpTestSchema::insertPost(
			$this->source->pdo(),
			$srcPosts7,
			array(
			'ID' => 501,
			'post_name' => 'pic',
			'post_type' => 'attachment',
			)
		);

		// Source attachment meta: main file + one size variant.
		$srcMeta7 = $this->source->siteTable( 'postmeta', 7 );
		WpTestSchema::insertPostMeta(
			$this->source->pdo(),
			$srcMeta7,
			array(
			'post_id' => 501,
			'meta_key' => '_wp_attached_file',
			'meta_value' => '2024/01/pic.png',
			)
		);
		WpTestSchema::insertPostMeta(
			$this->source->pdo(),
			$srcMeta7,
			array(
				'post_id' => 501,
				'meta_key' => '_wp_attachment_metadata',
				'meta_value' => serialize(
					array(
						'file' => '2024/01/pic.png',
						'sizes' => array( 'thumbnail' => array( 'file' => 'pic-150x150.png' ) ),
					)
				),
			)
		);

		// The posts they became on the destination (contact-me
		// canonicalized to contact; attachment renamed on collision).
		$aboutNew = WpTestSchema::insertPost(
			$this->destination->pdo(),
			$destPosts,
			array(
				'post_name' => 'about',
				'post_type' => 'page',
				'post_content' => 'See <a href="https://beta.example.test/contact-me/">Contact</a> and <a href="https://beta.example.test/misc/?x=1">misc</a>.',
			)
		);
		$contactNew = WpTestSchema::insertPost(
			$this->destination->pdo(),
			$destPosts,
			array(
			'post_name' => 'contact',
			'post_type' => 'page',
			)
		);
		$attachNew = WpTestSchema::insertPost(
			$this->destination->pdo(),
			$destPosts,
			array(
			'post_name' => 'pic',
			'post_type' => 'attachment',
			)
		);

		WpTestSchema::insertPostMeta(
			$this->destination->pdo(),
			$destMeta,
			array(
			'post_id' => $attachNew,
			'meta_key' => '_wp_attached_file',
			'meta_value' => '2024/01/pic_site7.png',
			)
		);
		WpTestSchema::insertPostMeta(
			$this->destination->pdo(),
			$destMeta,
			array(
				'post_id' => $attachNew,
				'meta_key' => '_wp_attachment_metadata',
				'meta_value' => serialize(
					array(
						'file' => '2024/01/pic_site7.png',
						'sizes' => array( 'thumbnail' => array( 'file' => 'pic_site7-150x150.png' ) ),
					)
				),
			)
		);

		// A destination post whose content still points at the source
		// domain: mapped link, renamed media URL, collapse fallback,
		// and a foreign URL that must survive untouched.
		WpTestSchema::insertPost(
			$this->destination->pdo(),
			$destPosts,
			array(
				'post_name' => 'body',
				'post_content' =>
					'<a href="https://beta.example.test/about/">About</a>' .
					'<img src="https://beta.example.test/wp-content/uploads/sites/7/2024/01/pic-150x150.png">' .
					'<a href="https://beta.example.test/feed/">feed</a>' .
					'<a href="https://elsewhere.example.test/x">foreign</a>',
			)
		);

		// Menu-item URL meta + a serialized widget payload option.
		WpTestSchema::insertPostMeta(
			$this->destination->pdo(),
			$destMeta,
			array(
			'post_id' => $aboutNew,
			'meta_key' => '_menu_item_url',
			'meta_value' => 'https://beta.example.test/contact-me/',
			)
		);
		WpTestSchema::insertOption(
			$this->destination->pdo(),
			$destOptions,
			array(
				'option_name' => 'widget_text',
				'option_value' => serialize( array( 1 => array( 'text' => 'visit https://beta.example.test/about/ now' ) ) ),
			)
		);

		$this->idMap->set( 'post', 7, 41, $aboutNew );
		$this->idMap->set( 'post', 7, 42, $contactNew );
		$this->idMap->set( 'attachment', 7, 501, $attachNew );
	}

	public function testRewritesDestinationRowsAndBuildsRedirectMap(): void {
		$this->seed();

		$report = $this->runMigrate( dryRun: false, configOverrides: array( 'generate_redirect_files' => true ) );

		// Redirect entries cover the two public posts (about +
		// contact-me), not the attachment.
		self::assertSame( 2, $report['redirects'] );
		// Two post rows carry source URLs: 'about' (contact-me link +
		// misc link) and 'body' (four links).
		self::assertSame( 2, $report['posts_updated'] );
		self::assertSame( 1, $report['postmeta_updated'] );
		self::assertSame( 1, $report['options_updated'] );

		// The content post: mapped link, renamed variant media URL,
		// domain collapse; foreign domain untouched.
		$content = (string) $this->destination->fetchScalar(
			sprintf( "SELECT post_content FROM %s WHERE post_name = 'body'", $this->destination->siteTable( 'posts', 1 ) )
		);
		self::assertStringContainsString( 'https://example.test/about/', $content );
		self::assertStringContainsString( 'https://example.test/wp-content/uploads/2024/01/pic_site7-150x150.png', $content );
		self::assertStringContainsString( 'https://example.test/feed/', $content );
		self::assertStringContainsString( 'https://elsewhere.example.test/x', $content );
		self::assertStringNotContainsString( 'beta.example.test', $content );

		// The 'about' destination post's own content: contact-me
		// permalink resolves to the canonicalized new URL.
		$aboutContent = (string) $this->destination->fetchScalar(
			sprintf( "SELECT post_content FROM %s WHERE post_name = 'about'", $this->destination->siteTable( 'posts', 1 ) )
		);
		self::assertStringContainsString( 'https://example.test/contact/', $aboutContent );

		// Menu-item meta value rewritten.
		$menuUrl = (string) $this->destination->fetchScalar(
			sprintf( "SELECT meta_value FROM %s WHERE meta_key = '_menu_item_url'", $this->destination->siteTable( 'postmeta', 1 ) )
		);
		self::assertSame( 'https://example.test/contact/', $menuUrl );

		// Serialized option payload rewritten without corrupting it.
		$option = (string) $this->destination->fetchScalar(
			sprintf( "SELECT option_value FROM %s WHERE option_name = 'widget_text'", $this->destination->siteTable( 'options', 1 ) )
		);
		$decoded = unserialize( $option, array( 'allowed_classes' => false ) );
		self::assertSame( 'visit https://example.test/about/ now', $decoded[1]['text'] );

		// Six redirect files written.
		self::assertCount( 6, $report['redirect_files'] );
		self::assertFileExists( $this->reportDir . '/redirects.json' );
		$redirects = json_decode( (string) file_get_contents( $this->reportDir . '/redirects.json' ), true );
		$byOld = array_column( $redirects, 'new_url', 'old_url' );
		self::assertSame( 'https://example.test/about/', $byOld['https://beta.example.test/about/'] );
		self::assertSame( 'https://example.test/contact/', $byOld['https://beta.example.test/contact-me/'] );
	}

	public function testDryRunReportsButWritesNothing(): void {
		$this->seed();

		$report = $this->runMigrate( dryRun: true );

		self::assertSame( 2, $report['posts_updated'] );

		$content = (string) $this->destination->fetchScalar(
			sprintf( "SELECT post_content FROM %s WHERE post_name = 'body'", $this->destination->siteTable( 'posts', 1 ) )
		);
		self::assertStringContainsString( 'beta.example.test', $content );
	}

	public function testSecondRunIsANoOp(): void {
		$this->seed();

		$this->runMigrate( dryRun: false );
		$second = $this->runMigrate( dryRun: false );

		self::assertSame( 0, $second['posts_updated'] );
		self::assertSame( 0, $second['postmeta_updated'] );
		self::assertSame( 0, $second['options_updated'] );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function runMigrate( bool $dryRun, array $configOverrides = array() ): array {
		return ( new UrlRewriteMigrator( $this->reportDir ) )->migrate(
			$this->source,
			$this->destination,
			$this->testConfig( overrides: $configOverrides ),
			array(
				new Site( blogId: 1, domain: 'main.example.test', path: '/', title: 'Main', deleted: false, included: true ),
				new Site( blogId: 7, domain: 'beta.example.test', path: '/', title: 'Beta', deleted: false, included: true ),
			),
			$this->idMap,
			new MigrationTable(),
			$dryRun,
			new Logger( 'error' )
		);
	}
}
