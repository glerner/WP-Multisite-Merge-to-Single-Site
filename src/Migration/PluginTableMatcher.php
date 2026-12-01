<?php

declare(strict_types=1);

namespace MergeMultisite\Migration;

/**
 * Attributes a custom table's base name to the plugin(s) that own
 * it, using two signals:
 *
 *  - "declared": `$wpdb->prefix` literals found in the plugin's own
 *    PHP source (PluginInventory::declaredTableNames) -- authoritative,
 *    catches abbreviated prefixes like ws-form -> wsf_form.
 *  - "derived": slug spellings (underscored/condensed, plus the slug
 *    minus its last dash segment) matched as `name` or `name_*`.
 *
 * Shared by PluginTableCheck (audit) and PluginTableMigrator.
 *
 * @package MergeMultisite
 */
final class PluginTableMatcher {

	/**
	 * Build the matcher table for a set of installed plugin slugs.
	 *
	 * @param string[]        $slugs     Installed plugin slugs.
	 * @param PluginInventory $inventory Source plugin inventory.
	 *
	 * @return array<string, array{derived: string[], declared: string[]}>
	 */
	public function buildMatchers( array $slugs, PluginInventory $inventory ): array {
		$matchers = array();
		foreach ( $slugs as $slug ) {
			$matchers[ $slug ] = array(
				'derived'  => $this->prefixCandidates( $slug ),
				'declared' => $inventory->declaredTableNames( $slug ),
			);
		}

		return $matchers;
	}

	/**
	 * Plugin slugs whose matchers claim a base table name. Declared
	 * `$wpdb->prefix` literals win over slug-derived guesses.
	 *
	 * @param string                                                      $base     Base table name (blog prefix stripped).
	 * @param array<string, array{derived: string[], declared: string[]}> $matchers Slug matchers.
	 *
	 * @return string[]
	 */
	public function attributeSlugs( string $base, array $matchers ): array {
		$slugs = array();
		foreach ( $matchers as $slug => $matcher ) {
			$claimed = false;
			foreach ( $matcher['declared'] as $literal ) {
				if ( $this->literalMatches( $base, $literal ) ) {
					$claimed = true;
					break;
				}
			}
			if ( ! $claimed ) {
				foreach ( $matcher['derived'] as $candidate ) {
					if ( $base === $candidate || str_starts_with( $base, $candidate . '_' ) ) {
						$claimed = true;
						break;
					}
				}
			}
			if ( $claimed ) {
				$slugs[] = $slug;
			}
		}

		sort( $slugs );

		return $slugs;
	}

	/**
	 * Whether a base table name matches a `$wpdb->prefix` literal.
	 * "wsf_" matches every "wsf_*" table; "wsf_form" matches exactly
	 * that table plus "wsf_form_*" children, never "wsf_formX".
	 */
	private function literalMatches( string $base, string $literal ): bool {
		if ( str_ends_with( $literal, '_' ) ) {
			return str_starts_with( $base, $literal );
		}

		return $base === $literal || str_starts_with( $base, $literal . '_' );
	}

	/**
	 * Slug-spelling candidates: underscored and condensed forms, plus
	 * the slug minus its last dash segment ("wpforms-lite" -> "wpforms").
	 * Candidates under 3 chars are dropped as too generic.
	 *
	 * @return string[]
	 */
	private function prefixCandidates( string $slug ): array {
		$variants   = array( $slug );
		$lastDash   = strrpos( $slug, '-' );
		if ( $lastDash !== false ) {
			$variants[] = substr( $slug, 0, $lastDash );
		}

		$candidates = array();
		foreach ( $variants as $variant ) {
			foreach ( array( str_replace( '-', '_', $variant ), str_replace( '-', '', $variant ) ) as $candidate ) {
				if ( strlen( $candidate ) >= 3 ) {
					$candidates[ $candidate ] = true;
				}
			}
		}

		return array_keys( $candidates );
	}
}
