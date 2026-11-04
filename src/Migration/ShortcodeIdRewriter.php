<?php

declare(strict_types=1);

namespace MergeMultisite\Migration;

/**
 * Remaps attachment IDs inside the small set of core shortcodes that
 * carry them (PLAN.md §7.5, alongside BlockAttributeRewriter).
 *
 * Covered forms only -- unknown shortcodes are never touched:
 *
 *  - `[gallery ids="1,2,3"]` and the older `[gallery include="..."]`
 *    both hold comma-separated attachment IDs.
 *  - `[playlist ids="1,2,3"]` is the same list for media playlists.
 *  - `[caption id="attachment_123"]` wraps an inline image; its id is
 *    the literal `attachment_N` string WP emits.
 *
 * Each ID is remapped through the `attachment` IdMap for the post's
 * own source blog. IDs with no recorded mapping are left in place
 * (the dangling reference is a report concern, not a silent rewrite)
 * and counted in `stats['unmapped']`.
 *
 * Same call contract as BlockAttributeRewriter -- `$content`,
 * `$blogId`, `$idMap` -- and applied at the same point in PostMigrator,
 * after media has run so attachment mappings exist.
 *
 * @package MergeMultisite
 */
final class ShortcodeIdRewriter {

	/**
	 * Shortcode tags whose named attributes hold a comma-separated
	 * list of attachment IDs.
	 *
	 * @var array<string, string[]>
	 */
	private const LIST_ATTRIBUTES = array(
		'gallery' => array( 'ids', 'include' ),
		'playlist' => array( 'ids' ),
	);

	/**
	 * Shortcode tags whose `id` attribute uses the `attachment_N`
	 * form rather than a bare number.
	 *
	 * @var string[]
	 */
	private const ATTACHMENT_PREFIX_TAGS = array( 'caption' );

	/**
	 * Replacement counters accumulated across rewrite() calls.
	 * `remapped` IDs got a destination value; `unmapped` IDs had no
	 * attachment mapping and were left unchanged.
	 *
	 * @var array{remapped: int, unmapped: int}
	 */
	public array $stats = array(
		'remapped' => 0,
		'unmapped' => 0,
	);

	/**
	 * Rewrite the whitelisted shortcodes found in post content.
	 */
	public function rewrite( string $content, int $blogId, IdMap $idMap ): string {
		if ( ! str_contains( $content, '[' ) ) {
			return $content;
		}

		$result = preg_replace_callback(
			'/\[(gallery|playlist|caption)\s([^\[\]]*?)\]/i',
			function ( array $matches ) use ( $blogId, $idMap ): string {
				$tag = strtolower( (string) $matches[1] );
				$attrs = $this->rewriteAttrs( $tag, (string) $matches[2], $blogId, $idMap );

				return $attrs === (string) $matches[2]
					? (string) $matches[0]
					: "[{$matches[1]} {$attrs}]";
			},
			$content
		);

		return is_string( $result ) ? $result : $content;
	}

	/**
	 * Remap the ID-carrying attributes of one matched shortcode's
	 * attribute text. Anything unrecognized passes through verbatim.
	 */
	private function rewriteAttrs( string $tag, string $attrs, int $blogId, IdMap $idMap ): string {
		foreach ( self::LIST_ATTRIBUTES[ $tag ] ?? array() as $attribute ) {
			// (?<![\w-]) rather than \b so `data-ids=` does not match.
			// Group 2 is the optional quote character; the closing \2
			// backreference matches it, or empty for the bare form.
			$attrs = (string) preg_replace_callback(
				'/(?<![\w-])(' . preg_quote( $attribute, '/' ) . '\s*=\s*)(["\']?)([\d,\s]+)\2/',
				function ( array $m ) use ( $blogId, $idMap ): string {
					return $m[1] . $m[2] . $this->remapIdList( $m[3], $blogId, $idMap ) . $m[2];
				},
				$attrs
			);
		}

		if ( in_array( $tag, self::ATTACHMENT_PREFIX_TAGS, true ) ) {
			$attrs = (string) preg_replace_callback(
				'/(?<![\w-])id(\s*=\s*)(["\']?)attachment_(\d+)\2/',
				function ( array $m ) use ( $blogId, $idMap ): string {
					return 'id' . $m[1] . $m[2] . 'attachment_' . $this->remapId( (int) $m[3], $blogId, $idMap ) . $m[2];
				},
				$attrs
			);
		}

		return $attrs;
	}

	/**
	 * Remap one comma-separated ID list element-wise, preserving
	 * order and separators. Unmapped tokens pass through untouched.
	 */
	private function remapIdList( string $list, int $blogId, IdMap $idMap ): string {
		$tokens = array();
		foreach ( explode( ',', $list ) as $token ) {
			$trimmed = trim( $token );
			$tokens[] = is_numeric( $trimmed )
				? (string) $this->remapId( (int) $trimmed, $blogId, $idMap )
				: $token;
		}

		return implode( ',', $tokens );
	}

	/**
	 * One ID through the attachment map; counts the outcome.
	 */
	private function remapId( int $oldId, int $blogId, IdMap $idMap ): int {
		$newId = $idMap->get( 'attachment', $blogId, $oldId );

		if ( $newId === null ) {
			++$this->stats['unmapped'];

			return $oldId;
		}

		++$this->stats['remapped'];

		return $newId;
	}
}
