<?php

declare(strict_types=1);

namespace MergeMultisite\Audit\Checks;

use MergeMultisite\Audit\AuditCheckInterface;
use MergeMultisite\Audit\AuditFinding;
use MergeMultisite\Config\MergeConfig;
use MergeMultisite\Db\Connection;
use MergeMultisite\Migration\TemplateContextCollector;
use MergeMultisite\Migration\TemplateInventory;

/**
 * Per-site theme/template resolution health, in three finding types:
 *
 *   Option mismatch (theme-resolution.option-mismatch) -- the `template` option
 *   disagrees with the parent the active theme's `Template:` header
 *   resolves (stylesheet=website-tech, option=twentytwentythree,
 *   resolved=twentytwentyfour). WordPress then splits resolution:
 *   template-part FILES are found through the option while block
 *   PATTERNS register for the header's theme, so a part file can
 *   reference a pattern that never registered and render empty.
 *   The classic multisite mistake behind it: a theme was switched
 *   manually (e.g. Divi -> a Twenty Twenty-Four child) and the
 *   option was never rewritten.
 *
 *   Dormant rows (theme-resolution.dormant-rows) -- wp_template/wp_template_part
 *   rows resolution cannot match: a post_name still holding the old
 *   "theme//slug" storage format, or a bare post_name whose wp_theme
 *   term is not the active stylesheet (or missing). They are retag
 *   candidates for bin/retag-templates.php.
 *
 *   Classic theme (theme-resolution.classic-theme) -- the stylesheet resolves no
 *   block templates at all (Divi, Twenty Seventeen). Expected, not
 *   a fault: the merge treats these as content-only sources.
 *
 * Every message points at docs/template-troubleshooting.md so the
 * reader lands on the procedure instead of wandering the template
 * forest.
 *
 * @package MergeMultisite
 */
final class ThemeResolutionCheck implements AuditCheckInterface {

	public function name(): string {
		return 'theme-resolution';
	}

	public function description(): string {
		return 'Per-site theme/template resolution health: stale `template` option, dormant wp_template/wp_template_part rows, classic themes. See docs/template-troubleshooting.md.';
	}

	public function run( Connection $source, MergeConfig $config, array $sites ): array {
		$inventory = ( new TemplateInventory() )->collect( $source, $sites );
		// Theme facts resolve against the deploy themes dir -- the
		// theme version the merge will serve -- not the source's copy.
		$collector = TemplateContextCollector::fromUploadsPath( $config->destination->uploadsPath );

		$findings = array();
		foreach ( $sites as $site ) {
			$rows    = $inventory[ $site->blogId ] ?? array();
			$context = $collector->collect( $source, $site, $rows );
			$dormant = $this->dormantRows( $rows, $context->stylesheet );

			if ( $context->templateOption !== ''
				&& $context->templateOption !== $context->stylesheet
				&& $context->templateOption !== $context->parentStylesheet ) {
				$findings[] = AuditFinding::warning(
					$this->name() . '.option-mismatch',
					sprintf(
						'site %d "%s": stylesheet="%s", template option="%s", resolved parent="%s"'
						. ' -- stale option splits template resolution (files follow the option,'
						. ' pattern registration the theme header)%s'
						. ' See docs/template-troubleshooting.md, "### Mode A: stale `template` option".',
						$site->blogId,
						$site->title,
						$context->stylesheet,
						$context->templateOption,
						$context->parentStylesheet ?? 'none',
						$dormant === array()
							? '.'
							: sprintf( '; dormant rows may be stranded too: %s.', implode( ', ', array_keys( $dormant ) ) )
					),
					array(
						'blog_id'         => $site->blogId,
						'stylesheet'      => $context->stylesheet,
						'template_option' => $context->templateOption,
						'resolved_parent' => $context->parentStylesheet,
						'dormant_slugs'   => array_keys( $dormant ),
					)
				);
			}

			if ( $dormant !== array() ) {
				$findings[] = AuditFinding::info(
					$this->name() . '.dormant-rows',
					sprintf(
						'site %d "%s": %d dormant wp_template/wp_template_part row(s) tagged %s'
						. ' -- retag with bin/retag-templates.php to restore, or leave dormant.'
						. ' See docs/template-troubleshooting.md, "### Mode B: customizations scoped to an inactive theme".',
						$site->blogId,
						$site->title,
						count( $dormant ),
						implode(
							', ',
							array_map(
								static fn ( string $slug, string $theme ): string => sprintf( '%s (%s)', $slug, $theme ),
								array_keys( $dormant ),
								array_values( $dormant )
							)
						)
					),
					array(
						'blog_id' => $site->blogId,
						'rows'    => $dormant,
					)
				);
			}

			if ( $context->themeTemplateSlugs === array() && $context->parentStylesheet === null ) {
				$findings[] = AuditFinding::info(
					$this->name() . '.classic-theme',
					sprintf(
						'site %d "%s": stylesheet="%s" ships no templates/*.html and has no parent'
						. ' -- classic (or missing) theme; contributes content only.'
						. ' See docs/template-troubleshooting.md, "### Mode E: classic theme".',
						$site->blogId,
						$site->title,
						$context->stylesheet
					),
					array(
						'blog_id'    => $site->blogId,
						'stylesheet' => $context->stylesheet,
					)
				);
			}
		}

		return $findings;
	}

	/**
	 * Dormant wp_template/wp_template_part rows that resolution cannot match,
	 * as slug => owning wp_theme term ("(no term)" when missing).
	 * Dormant shapes: a post_name still holding the whole
	 * "theme//slug" ID, or a bare post_name tagged to a theme other
	 * than the active stylesheet. Plugin-owned rows (term contains
	 * "/", e.g. "woocommerce/woocommerce") are not dormant leftovers.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 *
	 * @return array<string, string>
	 */
	private function dormantRows( array $rows, string $stylesheet ): array {
		$dormant = array();
		foreach ( $rows as $row ) {
			$slug  = (string) $row['post_name'];
			$theme = (string) ( $row['theme'] ?? '' );

			if ( str_contains( $theme, '/' ) ) {
				continue;
			}
			if ( str_contains( $slug, '//' ) || $theme !== $stylesheet ) {
				$dormant[ $slug ] = $theme !== '' ? $theme : '(no term)';
			}
		}

		return $dormant;
	}
}
