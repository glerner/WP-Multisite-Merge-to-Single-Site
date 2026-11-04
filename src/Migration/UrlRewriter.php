<?php

declare(strict_types=1);

namespace MergeMultisite\Migration;

/**
 * Rewrites source-site URLs found in migrated destination content
 * (PLAN.md §7.6): post content, postmeta, widget/menu payloads, and
 * options all carry absolute URLs pointing at each subsite's own
 * domain. After the merge every such URL must either resolve to the
 * migrated item's new destination URL or collapse onto
 * `destination_url`.
 *
 * Resolution order for one URL occurrence:
 *
 *  1. Redirect-map hit -- the host+path is a migrated post's old
 *     permalink, so the exact new permalink is known (covers contact
 *     canonicalization, `-2` slug dedupes, and parent-path changes).
 *  2. `?p=` / `?page_id=` / `?attachment_id=` query permalinks --
 *     remapped through the post/attachment new-URL lookup.
 *  3. Uploads paths -- `wp-content/uploads/sites/{id}/...` (modern),
 *     `wp-content/blogs.dir/{id}/files/...` and `files/...` (legacy),
 *     and bare `wp-content/uploads/...` (main site) collapse to the
 *     destination uploads layout, applying the old-file to new-file
 *     rename map so `_site{id}` collision renames resolve.
 *  4. Domain collapse -- anything else on an included site's domain
 *     keeps its path+query but swaps the domain for `destination_url`
 *     (homepages, archive pages, feeds).
 *
 * Both literal `https://domain/...` and JSON-escaped
 * `https:\/\/domain\/...` forms are handled (wp_json_encode escapes
 * slashes inside block-comment attributes).
 *
 * Pure string logic, no DB -- fully unit-testable.
 *
 * @package MergeMultisite
 */
final class UrlRewriter {

	/**
	 * Trailing characters that are almost always prose punctuation,
	 * not part of the URL path (`see https://site/page.`).
	 */
	private const TRAILING_PATH_PUNCTUATION = '.,;:!?\'"';

	/**
	 * Replacement counters accumulated across every rewrite() call,
	 * read by the phase for its report. Keys: `mapped` (redirect-map
	 * hits), `query` (plain-permalink remaps), `media` (uploads path
	 * rewrites), `domain` (domain-collapse fallbacks).
	 *
	 * @var array<string, int>
	 */
	public array $stats = array(
		'mapped' => 0,
		'query' => 0,
		'media' => 0,
		'domain' => 0,
	);

	/**
	 * @param string                            $destinationUrl  Canonical destination base URL.
	 * @param array<string, int>                $domains    Lowercase source host => blog_id
	 *                                                      (`www.` variants pre-expanded).
	 * @param array<string, string>             $postUrlMap "{host}|/{normalized-path}"
	 *                                                    => new permalink.
	 * @param array<int, array<int, string>>    $postNewUrls  blog_id =>
	 *                                           old post_id => new permalink.
	 * @param array<int, array<int, int>>       $attachmentNewIds blog_id =>
	 *                                              old attachment post_id => new ID.
	 * @param array<int, array<string, string>> $mediaMaps blog_id =>
	 *                                        old upload-relative path => new.
	 * @param array<int, string>                $sitePaths   blog_id => wp_blogs.path.
	 * @param int[]                             $legacySites blog_ids whose uploads live
	 *                                                       under blogs.dir (their `files/`
	 *                                                       URLs are upload references).
	 */
	public function __construct(
		private readonly string $destinationUrl,
		private readonly array $domains,
		private readonly array $postUrlMap,
		private readonly array $postNewUrls,
		private readonly array $attachmentNewIds,
		private readonly array $mediaMaps,
		private readonly array $sitePaths,
		private readonly array $legacySites = array(),
	) {
	}

	/**
	 * Rewrite every source-domain URL occurrence in a text value.
	 * Runs the literal-URL pass first, then the JSON-escaped pass.
	 */
	public function rewrite( string $text ): string {
		if ( $text === '' ) {
			return $text;
		}

		$text = $this->rewriteLiteral( $text );

		return $this->rewriteEscaped( $text );
	}

	/**
	 * Whether a value plausibly contains a source-domain URL, so
	 * callers can skip unchanged rows without running the regexes.
	 */
	public function mightContainSourceUrl( string $text ): bool {
		foreach ( $this->domains as $host => $blogId ) {
			if ( str_contains( $text, $host ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The literal pass: `http(s)://host/path?query#frag` tokens ending
	 * at whitespace, quotes, markup, or template delimiters.
	 */
	private function rewriteLiteral( string $text ): string {
		return (string) preg_replace_callback(
			'~https?://([A-Za-z0-9.-]+(?::\d+)?)((?:[/?#][^\s"\'<>(){}\[\]\\\\]*)?)~',
			function ( array $matches ): string {
				$rewritten = $this->rewriteUrl( (string) $matches[1], (string) $matches[2], false );

				return $rewritten ?? (string) $matches[0];
			},
			$text
		);
	}

	/**
	 * The JSON-escaped pass: `https:\/\/host\/path` tokens inside
	 * block-attribute JSON. Path characters are `\/` sequences or any
	 * character that is not a backslash (start of an escape sequence)
	 * or quote (string terminator). Rewritten URLs get their slashes
	 * re-escaped for the JSON context.
	 */
	private function rewriteEscaped( string $text ): string {
		return (string) preg_replace_callback(
			'~https?:\\\\/\\\\/([A-Za-z0-9.-]+(?::\d+)?)((?:\\\\/|[^\\\\"])*)~',
			function ( array $matches ): string {
				$pathAndQuery = str_replace( '\\/', '/', (string) $matches[2] );
				$rewritten = $this->rewriteUrl( (string) $matches[1], $pathAndQuery, true );

				return $rewritten === null
					? (string) $matches[0]
					: str_replace( '/', '\\/', $rewritten );
			},
			$text
		);
	}

	/**
	 * Resolve one URL occurrence to its destination URL, or null when
	 * the host is not an included source site (left untouched).
	 *
	 * @param string $hostWithOptionalPort Host, possibly `host:port`.
	 * @param string $rest                 Everything after the host:
	 *                                     `/path?query#frag` or empty.
	 */
	private function rewriteUrl( string $hostWithOptionalPort, string $rest, bool $escaped ): ?string {
		$host = strtolower( (string) preg_replace( '/:\d+$/', '', $hostWithOptionalPort ) );
		$blogId = $this->domains[ $host ] ?? $this->domains[ preg_replace( '/^www\./', '', $host ) ] ?? null;
		if ( $blogId === null ) {
			return null;
		}

		[ $path, $tail ] = $this->splitPathAndTail( $rest );

		// 1. Redirect map: exact old-permalink hit (www-insensitive,
		// trailing-slash-insensitive). Query/fragment/prose
		// punctuation that trailed the URL is re-emitted.
		$lookup = $this->normalizePath( $path );
		foreach ( array( $host, preg_replace( '/^www\./', '', $host ) ) as $mapHost ) {
			$hit = $this->postUrlMap[ $mapHost . '|' . $lookup ] ?? null;
			if ( $hit !== null ) {
				++$this->stats['mapped'];

				return $hit . $tail;
			}
		}

		$sitePath = '/' . trim( (string) ( $this->sitePaths[ $blogId ] ?? '/' ), '/' );
		$pathBelowSite = $this->stripSitePrefix( $path, $sitePath );

		// 2. Plain-permalink query links: ?p=, ?page_id=, ?attachment_id=.
		if ( $pathBelowSite === '/' || $pathBelowSite === '' ) {
			$queryRemapped = $this->remapQueryLink( $blogId, $tail );
			if ( $queryRemapped !== null ) {
				++$this->stats['query'];

				return $queryRemapped;
			}
		}

		// 3. Uploads paths (modern, legacy, bare main-site).
		$media = $this->rewriteUploadsPath( $pathBelowSite, $tail, $blogId );
		if ( $media !== null ) {
			++$this->stats['media'];

			return $media;
		}

		// 4. Domain collapse: keep path+query, swap the domain.
		++$this->stats['domain'];

		return $this->base() . ( $pathBelowSite === '' ? '/' : $pathBelowSite ) . $tail;
	}

	/**
	 * Split `rest` into the path part (starting at `/`, or `/` when
	 * absent) and the query+fragment tail (`?...`/`#...` or empty).
	 * Prose punctuation glued to the path (`page.` `page,`) is split
	 * back off so it is not treated as part of the slug; the tail
	 * keeps query and fragment intact.
	 *
	 * @return array{0: string, 1: string} [ path, query+fragment ]
	 */
	private function splitPathAndTail( string $rest ): array {
		$tailPos = strcspn( $rest, '?#' );
		$path = substr( $rest, 0, $tailPos );
		$tail = substr( $rest, $tailPos );

		if ( $path === '' ) {
			$path = '/';
		} else {
			$stripped = rtrim( $path, self::TRAILING_PATH_PUNCTUATION );
			$tail = substr( $path, strlen( $stripped ) ) . $tail;
			$path = $stripped === '' ? '/' : $stripped;
		}

		return array( $path, $tail );
	}

	/**
	 * Trailing-slash-insensitive path form used for redirect-map
	 * keys: `/about/team/` => `/about/team` (root => `/`).
	 */
	private function normalizePath( string $path ): string {
		return '/' . trim( $path, '/' );
	}

	/**
	 * The URL path below the site's own multisite path prefix
	 * (`/subsite/...` => `/...`; the path unchanged for a subdomain
	 * install's `/` site path).
	 */
	private function stripSitePrefix( string $urlPath, string $sitePath ): string {
		if ( $sitePath !== '/' ) {
			if ( str_starts_with( $urlPath, $sitePath . '/' ) ) {
				return substr( $urlPath, strlen( $sitePath ) );
			}
			// The site root itself (`/subsite` without trailing slash).
			if ( $urlPath === $sitePath ) {
				return '/';
			}
		}

		return $urlPath;
	}

	/**
	 * Remap a plain-permalink query link (`?p=`, `?page_id=`,
	 * `?attachment_id=`) through the migration map. Returns null when
	 * the tail carries no remappable ID or the post is unmapped
	 * (unmapped posts still get the domain-collapse fallback by the
	 * caller).
	 */
	private function remapQueryLink( int $blogId, string $tail ): ?string {
		if ( $tail === '' || $tail[0] !== '?' ) {
			return null;
		}

		$query = substr( $tail, 0, strcspn( $tail, '#' ) );
		$fragment = substr( $tail, strlen( $query ) );

		parse_str( ltrim( $query, '?' ), $vars );

		foreach ( array( 'p', 'page_id' ) as $key ) {
			$oldId = isset( $vars[ $key ] ) && is_scalar( $vars[ $key ] ) ? (int) $vars[ $key ] : 0;
			if ( $oldId > 0 && isset( $this->postNewUrls[ $blogId ][ $oldId ] ) ) {
				return $this->postNewUrls[ $blogId ][ $oldId ] . $fragment;
			}
		}

		$oldAttachment = isset( $vars['attachment_id'] ) && is_scalar( $vars['attachment_id'] ) ? (int) $vars['attachment_id'] : 0;
		if ( $oldAttachment > 0 && isset( $this->attachmentNewIds[ $blogId ][ $oldAttachment ] ) ) {
			return $this->base() . '/?attachment_id=' . $this->attachmentNewIds[ $blogId ][ $oldAttachment ] . $fragment;
		}

		return null;
	}

	/**
	 * The uploads-path transform, or null when the path is not an
	 * uploads reference. `$path` is already site-prefix-stripped.
	 *
	 * Matched layouts (PLAN.md §7.2):
	 *  - `wp-content/uploads/sites/{id}/{rel}` -- modern subsite files.
	 *  - `wp-content/uploads/{rel}` -- main-site (blog 1) files.
	 *  - `wp-content/blogs.dir/{id}/files/{rel}` -- pre-3.5 layout.
	 *  - `files/{rel}` -- the legacy ms-files URL form, only on sites
	 *    whose uploads actually resolve under blogs.dir.
	 */
	private function rewriteUploadsPath( string $path, string $tail, int $blogId ): ?string {
		// [site id, relative path] once one layout pattern matches.
		$match = null;

		if ( preg_match( '~^/wp-content/uploads/sites/(\d+)/(.*)$~', $path, $m ) === 1 ) {
			$match = array( (int) $m[1], $m[2] );
		} elseif ( preg_match( '~^/wp-content/uploads/(.*)$~', $path, $m ) === 1 ) {
			$match = array( 1, $m[1] );
		} elseif ( preg_match( '~^/wp-content/blogs\.dir/(\d+)/files/(.*)$~', $path, $m ) === 1 ) {
			$match = array( (int) $m[1], $m[2] );
		} elseif ( preg_match( '~^/files/(.*)$~', $path, $m ) === 1 && in_array( $blogId, $this->legacySites, true ) ) {
			// The ms-files URL form only refers to uploads on sites
			// whose files actually live under blogs.dir; elsewhere it
			// is an ordinary page path.
			$match = array( $blogId, $m[1] );
		}

		if ( $match === null || $match[1] === '' ) {
			return null;
		}

		$newRelative = $this->mediaMaps[ $match[0] ][ $match[1] ] ?? $match[1];

		return $this->base() . '/wp-content/uploads/' . $newRelative . $tail;
	}

	/**
	 * The canonical destination base URL, no trailing slash.
	 */
	private function base(): string {
		return rtrim( $this->destinationUrl, '/' );
	}
}
