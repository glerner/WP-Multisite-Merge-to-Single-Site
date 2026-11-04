<?php

declare(strict_types=1);

namespace MergeMultisite\Tests\Unit\Migration;

use MergeMultisite\Migration\IdMap;
use MergeMultisite\Migration\ShortcodeIdRewriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( ShortcodeIdRewriter::class )]
final class ShortcodeIdRewriterTest extends TestCase {

	private function idMap(): IdMap {
		$idMap = new IdMap();
		$idMap->set( 'attachment', 5, 501, 901 );
		$idMap->set( 'attachment', 5, 502, 902 );
		$idMap->set( 'attachment', 5, 503, 903 );
		$idMap->set( 'attachment', 7, 501, 950 );

		return $idMap;
	}

	public function testGalleryIdsAreRemapped(): void {
		$rewriter = new ShortcodeIdRewriter();

		self::assertSame(
			'[gallery ids="901,902"]',
			$rewriter->rewrite( '[gallery ids="501,502"]', 5, $this->idMap() )
		);
		self::assertSame( 2, $rewriter->stats['remapped'] );
		self::assertSame( 0, $rewriter->stats['unmapped'] );
	}

	public function testGalleryIncludeAttributeIsRemapped(): void {
		$rewriter = new ShortcodeIdRewriter();

		// The older `include` form holds the same ID list; internal
		// spacing normalizes to the comma-separated canonical form.
		self::assertSame(
			'[gallery include="901,903"]',
			$rewriter->rewrite( '[gallery include="501, 503"]', 5, $this->idMap() )
		);
	}

	public function testPlaylistIdsAreRemapped(): void {
		$rewriter = new ShortcodeIdRewriter();

		self::assertSame(
			'[playlist ids="901"]',
			$rewriter->rewrite( '[playlist ids="501"]', 5, $this->idMap() )
		);
	}

	public function testCaptionAttachmentIdIsRemapped(): void {
		$rewriter = new ShortcodeIdRewriter();

		// WP captions carry the literal attachment_N form, not a bare ID.
		self::assertSame(
			'[caption id="attachment_901" align="alignleft" width="300"]<img/>[/caption]',
			$rewriter->rewrite( '[caption id="attachment_501" align="alignleft" width="300"]<img/>[/caption]', 5, $this->idMap() )
		);
	}

	public function testIdsAreScopedToThePostsOwnBlog(): void {
		$rewriter = new ShortcodeIdRewriter();

		// Old attachment 501 exists on both site 5 and site 7 with
		// different destination IDs -- the post's blog decides.
		self::assertSame(
			'[gallery ids="950"]',
			$rewriter->rewrite( '[gallery ids="501"]', 7, $this->idMap() )
		);
	}

	public function testUnquotedAndSingleQuotedListsWork(): void {
		$rewriter = new ShortcodeIdRewriter();
		$idMap = $this->idMap();

		self::assertSame( "[gallery ids='901,902']", $rewriter->rewrite( "[gallery ids='501,502']", 5, $idMap ) );
		self::assertSame( '[gallery ids=901]', $rewriter->rewrite( '[gallery ids=501]', 5, $idMap ) );
	}

	public function testOtherAttributesAndTextPassThrough(): void {
		$rewriter = new ShortcodeIdRewriter();

		self::assertSame(
			'[gallery ids="901" columns="3" link="file"]',
			$rewriter->rewrite( '[gallery ids="501" columns="3" link="file"]', 5, $this->idMap() )
		);
	}

	public function testUnmappedIdsStayPutAndAreCounted(): void {
		$rewriter = new ShortcodeIdRewriter();

		// Attachment 599 has no recorded mapping: left unchanged so the
		// dangling reference is a report finding, not a silent rewrite.
		self::assertSame(
			'[gallery ids="901,599"]',
			$rewriter->rewrite( '[gallery ids="501,599"]', 5, $this->idMap() )
		);
		self::assertSame( 1, $rewriter->stats['remapped'] );
		self::assertSame( 1, $rewriter->stats['unmapped'] );
	}

	public function testUnknownShortcodesAndNonWhitelistedTagsAreUntouched(): void {
		$rewriter = new ShortcodeIdRewriter();

		$untouched = array(
			'[video ids="501"]',
			'[audio id="501"]',
			'[someplugin ids="501"]',
			'[contact-form-7 id="501"]',
			'[gallery-ids="501"]',
		);
		foreach ( $untouched as $shortcode ) {
			self::assertSame( $shortcode, $rewriter->rewrite( $shortcode, 5, $this->idMap() ), $shortcode );
		}
		self::assertSame( 0, $rewriter->stats['remapped'] );
	}

	public function testContentWithoutShortcodesIsReturnedVerbatim(): void {
		$rewriter = new ShortcodeIdRewriter();

		$plain = 'No brackets here, just prose about ids="501".';
		self::assertSame( $plain, $rewriter->rewrite( $plain, 5, $this->idMap() ) );
		self::assertSame( 0, $rewriter->stats['remapped'] );
	}
}
