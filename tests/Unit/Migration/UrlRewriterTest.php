<?php

declare(strict_types=1);

namespace MergeMultisite\Tests\Unit\Migration;

use MergeMultisite\Migration\UrlRewriter;
use PHPUnit\Framework\TestCase;

/**
 * Pure-logic coverage of UrlRewriter's four resolution stages
 * (redirect-map hit, query permalink, uploads transform, domain
 * collapse) plus the JSON-escaped URL form and edge cases around
 * host/path matching. All site names, domains, and paths are
 * invented fixtures.
 *
 * @package MergeMultisite
 */
final class UrlRewriterTest extends TestCase {

	/**
	 * A rewriter for two fixture sites: subdomain `alpha.example.test`
	 * (blog 2, path /) and subdirectory `net.example.test/docs/`
	 * (blog 3).
	 *
	 * @param array<string, mixed> $overrides
	 */
	private function rewriter( array $overrides = array() ): UrlRewriter {
		$defaults = array(
			'destinationUrl' => 'https://merged.example.test',
			'domains' => array(
				'alpha.example.test' => 2,
				'www.alpha.example.test' => 2,
				'net.example.test' => 3,
				'www.net.example.test' => 3,
			),
			'postUrlMap' => array(
				'alpha.example.test|/about' => 'https://merged.example.test/about/',
				'alpha.example.test|/contact-me' => 'https://merged.example.test/contact/',
				'net.example.test|/docs/guide' => 'https://merged.example.test/guide-2/',
			),
			'postNewUrls' => array(
				2 => array( 10 => 'https://merged.example.test/about/' ),
				3 => array( 77 => 'https://merged.example.test/guide-2/' ),
			),
			'attachmentNewIds' => array(
				2 => array( 55 => 900 ),
			),
			'mediaMaps' => array(
				2 => array(
					'2024/01/logo.png' => '2024/01/logo_site2.png',
					'2024/01/logo-150x150.png' => '2024/01/logo_site2-150x150.png',
					'2024/02/plain.jpg' => '2024/02/plain.jpg',
				),
				1 => array(
					'2023/05/shared.png' => '2023/05/shared.png',
				),
			),
			'sitePaths' => array(
				2 => '/',
				3 => '/docs/',
			),
			'legacySites' => array( 3 ),
		);

		$merged = array_merge( $defaults, $overrides );

		return new UrlRewriter(
			destinationUrl: $merged['destinationUrl'],
			domains: $merged['domains'],
			postUrlMap: $merged['postUrlMap'],
			postNewUrls: $merged['postNewUrls'],
			attachmentNewIds: $merged['attachmentNewIds'],
			mediaMaps: $merged['mediaMaps'],
			sitePaths: $merged['sitePaths'],
			legacySites: $merged['legacySites'],
		);
	}

	public function testRedirectMapHit(): void {
		$rewriter = $this->rewriter();

		self::assertSame(
			'<a href="https://merged.example.test/about/">About</a>',
			$rewriter->rewrite( '<a href="https://alpha.example.test/about/">About</a>' )
		);
		self::assertSame( 1, $rewriter->stats['mapped'] );
	}

	public function testMapHitIgnoresSchemeWwwAndTrailingSlash(): void {
		$rewriter = $this->rewriter();

		// http scheme, www prefix, and a missing trailing slash all
		// resolve to the same mapped permalink.
		self::assertSame(
			'https://merged.example.test/about/',
			$rewriter->rewrite( 'http://www.alpha.example.test/about' )
		);
	}

	public function testQueryPermalinkRemap(): void {
		$rewriter = $this->rewriter();

		self::assertSame(
			'https://merged.example.test/about/',
			$rewriter->rewrite( 'https://alpha.example.test/?p=10' )
		);
		self::assertSame( 1, $rewriter->stats['query'] );
	}

	public function testAttachmentIdQueryRemap(): void {
		$rewriter = $this->rewriter();

		self::assertSame(
			'https://merged.example.test/?attachment_id=900',
			$rewriter->rewrite( 'https://alpha.example.test/?attachment_id=55' )
		);
	}

	public function testUnmappedQueryFallsBackToDomainCollapse(): void {
		$rewriter = $this->rewriter();

		// Post 999 was never migrated: the link collapses rather than
		// pointing at a wrong new ID.
		self::assertSame(
			'https://merged.example.test/?p=999',
			$rewriter->rewrite( 'https://alpha.example.test/?p=999' )
		);
		self::assertSame( 1, $rewriter->stats['domain'] );
	}

	public function testUploadsPathStripsSitePrefix(): void {
		$rewriter = $this->rewriter();

		self::assertSame(
			'https://merged.example.test/wp-content/uploads/2024/02/plain.jpg',
			$rewriter->rewrite( 'https://alpha.example.test/wp-content/uploads/sites/2/2024/02/plain.jpg' )
		);
		self::assertSame( 1, $rewriter->stats['media'] );
	}

	public function testUploadsPathAppliesRenameMap(): void {
		$rewriter = $this->rewriter();

		self::assertSame(
			'https://merged.example.test/wp-content/uploads/2024/01/logo_site2-150x150.png',
			$rewriter->rewrite( 'https://alpha.example.test/wp-content/uploads/sites/2/2024/01/logo-150x150.png' )
		);
	}

	public function testBareUploadsPathResolvesToMainSite(): void {
		$rewriter = $this->rewriter();

		// A subsite page can embed the main site's bare uploads path.
		self::assertSame(
			'https://merged.example.test/wp-content/uploads/2023/05/shared.png',
			$rewriter->rewrite( 'https://alpha.example.test/wp-content/uploads/2023/05/shared.png' )
		);
	}

	public function testLegacyFilesUrlOnLegacySite(): void {
		$rewriter = $this->rewriter();

		self::assertSame(
			'https://merged.example.test/wp-content/uploads/2020/03/old.png',
			$rewriter->rewrite( 'https://net.example.test/docs/files/2020/03/old.png' )
		);
	}

	public function testFilesUrlOnNonLegacySiteIsNotAnUpload(): void {
		$rewriter = $this->rewriter();

		// Site 2 is modern, so /files/... is a real page path: domain
		// collapse, not the uploads transform.
		self::assertSame(
			'https://merged.example.test/files/readme.txt',
			$rewriter->rewrite( 'https://alpha.example.test/files/readme.txt' )
		);
		self::assertSame( 1, $rewriter->stats['domain'] );
		self::assertSame( 0, $rewriter->stats['media'] );
	}

	public function testDomainCollapseKeepsPathAndQuery(): void {
		$rewriter = $this->rewriter();

		self::assertSame(
			'https://merged.example.test/category/news/?feed=rss2',
			$rewriter->rewrite( 'https://alpha.example.test/category/news/?feed=rss2' )
		);
	}

	public function testSubdirectorySitePathIsStrippedBeforeLookup(): void {
		$rewriter = $this->rewriter();

		// site 3 lives at net.example.test/docs/: the URL path carries
		// the /docs/ prefix, and the redirect-map key matches it.
		self::assertSame(
			'https://merged.example.test/guide-2/',
			$rewriter->rewrite( 'https://net.example.test/docs/guide/' )
		);
	}

	public function testForeignDomainIsUntouched(): void {
		$rewriter = $this->rewriter();
		$text = '<a href="https://other.example.test/page/">x</a>';

		self::assertSame( $text, $rewriter->rewrite( $text ) );
		self::assertSame( 0, $rewriter->stats['domain'] );
	}

	public function testJsonEscapedUrlsAreRewritten(): void {
		$rewriter = $this->rewriter();

		$input = '<!-- wp:image {"url":"https:\\/\\/alpha.example.test\\/wp-content\\/uploads\\/sites\\/2\\/2024\\/01\\/logo.png"} -->';
		$expected = '<!-- wp:image {"url":"https:\\/\\/merged.example.test\\/wp-content\\/uploads\\/2024\\/01\\/logo_site2.png"} -->';

		self::assertSame( $expected, $rewriter->rewrite( $input ) );
		self::assertSame( 1, $rewriter->stats['media'] );
	}

	public function testSerializedLikeStringPassThroughRewriter(): void {
		$rewriter = $this->rewriter();

		// A plain string carrying two URLs is fully rewritten.
		$input = 'see https://alpha.example.test/about/ and https://alpha.example.test/contact-me/';
		$expected = 'see https://merged.example.test/about/ and https://merged.example.test/contact/';

		self::assertSame( $expected, $rewriter->rewrite( $input ) );
		self::assertSame( 2, $rewriter->stats['mapped'] );
	}

	public function testTrailingProsePunctuationIsNotPartOfThePath(): void {
		$rewriter = $this->rewriter();

		// The sentence-final period must not glue onto the slug: the
		// /about map entry still hits and the dot is re-emitted.
		self::assertSame(
			'Read https://merged.example.test/about/.',
			$rewriter->rewrite( 'Read https://alpha.example.test/about/.' )
		);
	}

	/**
	 * A rewriter where the source domain IS the destination domain
	 * (the common "main site keeps its domain" case). Most URLs on
	 * such a site are unchanged; postUrlMap carries only the
	 * exceptions (dedup renames, canonicalized contact paths).
	 */
	private function sameDomainRewriter(): UrlRewriter {
		return new UrlRewriter(
			destinationUrl: 'https://main.example.test',
			domains: array(
				'main.example.test' => 1,
				'www.main.example.test' => 1,
			),
			// Only URLs that actually moved get map entries here; the
			// typical `main.example.test/about -> main.example.test/about`
			// case is exercised by testSameDomainUnchangedUrlStaysIdentical.
			postUrlMap: array(
				'main.example.test|/about' => 'https://main.example.test/about-2/',
				'main.example.test|/contact-me' => 'https://main.example.test/contact/',
			),
			postNewUrls: array(
				1 => array( 10 => 'https://main.example.test/about-2/' ),
			),
			attachmentNewIds: array(),
			mediaMaps: array(
				1 => array( '2024/01/logo.png' => '2024/01/logo_site1.png' ),
			),
			sitePaths: array( 1 => '/' ),
		);
	}

	public function testSameDomainStillRewritesChangedPaths(): void {
		$rewriter = $this->sameDomainRewriter();

		// Slug dedup and contact canonicalization still apply: the map
		// lookup is path-based and runs before any domain collapse.
		self::assertSame(
			'https://main.example.test/about-2/',
			$rewriter->rewrite( 'https://main.example.test/about/' )
		);
		self::assertSame(
			'https://main.example.test/contact/',
			$rewriter->rewrite( 'http://www.main.example.test/contact-me/' )
		);
		self::assertSame(
			'https://main.example.test/about-2/',
			$rewriter->rewrite( 'https://main.example.test/?p=10' )
		);
	}

	public function testSameDomainStillRewritesRenamedMedia(): void {
		$rewriter = $this->sameDomainRewriter();

		// A collision-renamed file changes the URL even though the
		// domain and uploads layout are identical.
		self::assertSame(
			'https://main.example.test/wp-content/uploads/2024/01/logo_site1.png',
			$rewriter->rewrite( 'https://main.example.test/wp-content/uploads/2024/01/logo.png' )
		);
	}

	public function testSameDomainUnchangedUrlStaysIdentical(): void {
		$rewriter = $this->sameDomainRewriter();

		// Nothing moved: collapse emits the identical string, so the
		// row is never updated.
		$url = 'https://main.example.test/category/news/';
		self::assertSame( $url, $rewriter->rewrite( $url ) );

		// Scheme/hostname drift is still corrected: http and www
		// variants upgrade to the canonical https host.
		self::assertSame(
			$url,
			$rewriter->rewrite( 'http://www.main.example.test/category/news/' )
		);
		self::assertSame(
			$url,
			$rewriter->rewrite( 'http://main.example.test/category/news/' )
		);
	}
}
