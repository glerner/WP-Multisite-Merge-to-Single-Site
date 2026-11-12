<?php

declare(strict_types=1);

namespace MergeMultisite\Migration;

/**
 * Reads a wp_global_styles post's content -- the user theme-JSON
 * blob WordPress writes for Site Editor customizations. A row
 * holding only the skeleton marker JSON
 * (`{"version": N, "isGlobalStylesUserThemeJSON": true}`) carries
 * no settings or styles, so there is nothing worth reviving or
 * reporting beyond a single line.
 *
 * @package MergeMultisite
 */
final class GlobalStyles {

	/**
	 * Whether the row's theme-JSON holds real customizations -- a
	 * non-empty `settings` or `styles` section. Unparseable or empty
	 * content counts as no customizations.
	 */
	public static function hasCustomizations( string $postContent ): bool {
		$decoded = json_decode( $postContent, true );

		return is_array( $decoded )
			&& ( ! empty( $decoded['settings'] ) || ! empty( $decoded['styles'] ) );
	}
}
