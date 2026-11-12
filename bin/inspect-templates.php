#!/usr/bin/env php
<?php

/**
 * Read-only template diagnostic for SOURCE multisite sites: dumps the
 * pieces of block-theme resolution that retag-templates.php does not
 * show -- the stylesheet/template options vs the header-resolved
 * parent, every wp_template/wp_template_part row's name and wp_theme
 * term, and any wp:pattern / wp:template-part references inside the
 * row.
 *
 * Flags:
 *   OLD-FORMAT -- post_name still holds the whole "theme//slug" ID
 *                 (resolution only matches bare slugs; dormant).
 *   STALE-TERM -- bare post_name whose wp_theme term is not the
 *                 active stylesheet (dormant).
 *   NO-TERM    -- bare post_name with no wp_theme term (dormant).
 *   STALE-REF  -- a resolving row whose post_content still points at
 *                 an inactive theme: a "theme":"<old>" block
 *                 attribute, or a wp:pattern slug namespaced to a
 *                 theme that is neither the active one nor its
 *                 parent. The block renders empty or from the wrong
 *                 theme; the fix is editing the content, not a
 *                 retag (Mode B content fix).
 * A `template` option that differs from the header-resolved parent
 * is printed as a warning: file lookup follows the option while
 * pattern registration follows the header (leading to an empty footer
 * or header or similar mistakes).
 *
 * Every reported item prints the specifics its fix needs -- the
 * site's siteurl/stylesheet/parent as a copy-ready "vars:" line,
 * each row's postid and slug, and the concrete repair or inspect
 * command -- so nothing has to be looked up twice.
 *
 * Theme facts (the resolved parent, theme dirs, theme files) come
 * from the DEPLOY themes dir -- destination.uploads_path's sibling
 * wp-content/themes, or --themes=<dir> -- because the check is
 * "will this resolve under the theme being deployed", not "is the
 * source's currently deployed copy correct".
 *
 * Sites with none of these issues are listed as clean at the end.
 * Fixes live in docs/template-troubleshooting.md: the option
 * mismatch is the "Mode A" section; dormant rows are the "Mode B"
 * section and are repaired by bin/retag-templates.php.
 *
 * Reads go straight to the source database through the configured
 * Connection, so no wp-cli or lando binary is needed.
 *
 * Usage:
 *   php bin/inspect-templates.php [--site=<blog_id>] [--themes=<dir>] [--config=<dir>] [--help]
 *
 * @package MergeMultisite
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use MergeMultisite\Config\ConfigException;
use MergeMultisite\Config\ConfigLoader;
use MergeMultisite\Db\Connection;
use MergeMultisite\Migration\GlobalStyles;
use MergeMultisite\Migration\SiteSelector;
use MergeMultisite\Migration\TemplateContextCollector;
use MergeMultisite\Support\CliArguments;
use MergeMultisite\Support\CliUsage;
use MergeMultisite\Support\Logger;

$projectRoot = dirname( __DIR__ );
$args        = new CliArguments( $argv );

if ( $args->has( 'help' ) ) {
	CliUsage::printFileDocblock( __FILE__ );
	exit( 0 );
}

CliUsage::printUsage( __FILE__ );

$logger = new Logger( 'info' );

$configDir = $args->get( 'config', $projectRoot . '/config' );

try {
	$config = ( new ConfigLoader( $configDir ) )->load();
} catch ( ConfigException $exception ) {
	$logger->error( $exception->getMessage() );
	exit( 1 );
}

$source = new Connection( $config->source );
$sites  = ( new SiteSelector( $source ) )->listIncludedSites( $config );

$onlyId = $args->getInt( 'site' );
if ( $onlyId !== null ) {
	$sites = array_values(
		array_filter(
			$sites,
			static fn ( $site ): bool => $site->blogId === $onlyId
		)
	);
	if ( $sites === array() ) {
		$logger->error( sprintf( 'No included site with --site=%d.', $onlyId ) );
		exit( 1 );
	}
}

// Theme facts resolve against the deploy themes dir -- the theme
// version the merge will serve -- not the source's deployed copy.
$themesDir = $args->get( 'themes' );
$collector = $themesDir !== null
	? new TemplateContextCollector( $themesDir )
	: TemplateContextCollector::fromUploadsPath( $config->destination->uploadsPath );
$cleanTitles = array();
$issueCount  = 0;

foreach ( $sites as $site ) {
	$posts = $source->siteTable( 'posts', $site->blogId );
	$rel   = $source->siteTable( 'term_relationships', $site->blogId );
	$tax   = $source->siteTable( 'term_taxonomy', $site->blogId );
	$terms = $source->siteTable( 'terms', $site->blogId );

	$rows = $source->fetchAll(
		"SELECT p.ID, p.post_name, p.post_type, p.post_status,
			(SELECT t.name FROM {$rel} r JOIN {$tax} x ON r.term_taxonomy_id=x.term_taxonomy_id
			 JOIN {$terms} t ON x.term_id=t.term_id
			 WHERE r.object_id=p.ID AND x.taxonomy='wp_theme' LIMIT 1) AS theme,
			p.post_content
		 FROM {$posts} p WHERE p.post_type IN ('wp_template','wp_template_part')
		 AND p.post_status NOT IN ('trash','auto-draft')
		 ORDER BY p.post_type, p.post_name"
	);

	$context    = $collector->collect( $source, $site, $rows );
	$stylesheet = $context->stylesheet;
	$issues     = 0;
	$rowIssues  = 0;
	$siteUrl    = 'https://' . $site->domain . $site->path;

	// The `template` option naming the parent is CORRECT for a child
	// theme -- it is stale only when it matches neither the stylesheet
	// nor the header-resolved parent (Mode A). Without a style.css in
	// the deploy themes dir the "resolved" parent is just the option
	// echoing back, so the verdict is "unverifiable", not pass/fail.
	$parentVerifiable = $collector->styleCssExists( $stylesheet );
	$optionNote       = '';
	if ( $context->templateOption !== '' ) {
		if ( ! $parentVerifiable ) {
			$optionNote = ' (parent unverifiable -- no style.css for this theme in the deploy themes dir)';
		} elseif ( $context->templateOption === $stylesheet ) {
			$optionNote = ' (= stylesheet, correct for a standalone theme)';
		} elseif ( $context->templateOption === $context->parentStylesheet ) {
			$optionNote = ' (= resolved parent, correct for a child theme)';
		} else {
			$optionNote = ' (STALE -- Mode A fix below)';
		}
	}

	$logger->info(
		sprintf(
			'=== site %d "%s": stylesheet=%s, template option=%s%s, resolved parent=%s ===',
			$site->blogId,
			$site->title,
			$stylesheet !== '' ? $stylesheet : '(missing)',
			$context->templateOption !== '' ? $context->templateOption : '(missing)',
			$optionNote,
			$parentVerifiable ? ( $context->parentStylesheet ?? 'none' ) : 'unverifiable'
		)
	);
	$logger->info(
		sprintf(
			'  vars: siteurl="%s" stylesheet="%s" parent="%s" -- copy-ready for the commands in docs/template-troubleshooting.md',
			$siteUrl,
			$stylesheet !== '' ? $stylesheet : '(missing)',
			$parentVerifiable ? ( $context->parentStylesheet ?? $stylesheet ) : '(unverifiable)'
		)
	);

	if ( $parentVerifiable
		&& $context->templateOption !== ''
		&& $context->templateOption !== $stylesheet
		&& $context->templateOption !== $context->parentStylesheet ) {
		$issues++;
		$correctTemplate = $context->parentStylesheet ?? $stylesheet;
		$logger->warning(
			'  template option mismatch -- part files follow the option while'
			. ' patterns register for the header-resolved parent; split resolution'
			. ' can render parts empty (Mode A)'
		);
		// Warning level keeps the fix glued to the warning above --
		// info and warning go to different streams and interleave.
		$logger->warning(
			sprintf(
				'    fix (Mode A): wp option update template "%s" --url="%s"',
				$correctTemplate,
				$siteUrl
			)
		);
		$logger->warning(
			sprintf(
				'    then:         wp cache flush --url="%s"  (docs/template-troubleshooting.md, "### Mode A: stale `template` option")',
				$siteUrl
			)
		);
		if ( $site->blogId !== 1 ) {
			$logger->warning(
				'    scope:        only this subsite\'s own rendering is affected -- its `template` option does not migrate.'
			);
		}
	}

	foreach ( $rows as $row ) {
		$slug  = (string) $row['post_name'];
		$theme = $row['theme'] !== null ? (string) $row['theme'] : '';

		$flags       = array();
		$pluginOwned = str_contains( $theme, '/' );
		if ( str_contains( $slug, '//' ) ) {
			$flags[] = 'OLD-FORMAT';
		} elseif ( ! $pluginOwned ) {
			// Plugin-owned rows are not dormant leftovers.
			if ( $theme === '' ) {
				$flags[] = 'NO-TERM';
			} elseif ( $theme !== $stylesheet ) {
				$flags[] = 'STALE-TERM';
			}
		}
		$issues    += count( $flags );
		$rowIssues += count( $flags );

		$content = (string) $row['post_content'];
		preg_match_all( '/wp:pattern \{"slug":"([^"]+)"\}/', $content, $patternRefs );
		preg_match_all( '/wp:template-part \{"slug":"([^"]+)"/', $content, $partRefs );

		// Stale inner references on rows that otherwise resolve: a
		// block's "theme" attribute naming an inactive theme dir, or a
		// wp:pattern slug namespaced to one. They resolve from that
		// theme's files or render empty when its pattern never
		// registers (Mode B content fix). Dormant rows are skipped --
		// their inner refs are covered by the post-retag rewrite.
		// Plugin namespaces like woocommerce/woocommerce legitimately
		// own rows, so only real theme directories are flagged.
		$staleRefs = array();
		if ( $flags === array() ) {
			preg_match_all( '/"theme":"([^"]+)"/', $content, $themeAttrs );
			foreach ( array_unique( $themeAttrs[1] ) as $attrTheme ) {
				if ( $attrTheme !== $stylesheet
					&& $attrTheme !== $context->parentStylesheet
					&& $collector->themeDirExists( $attrTheme ) ) {
					$staleRefs[] = sprintf( '"theme":"%s"', $attrTheme );
				}
			}
			foreach ( array_unique( $patternRefs[1] ) as $ref ) {
				$namespace = strstr( $ref, '/', true );
				if ( $namespace !== false
					&& $namespace !== $stylesheet
					&& $namespace !== $context->parentStylesheet
					&& $collector->themeDirExists( $namespace ) ) {
					$staleRefs[] = sprintf( 'pattern "%s"', $ref );
				}
			}
			if ( $staleRefs !== array() ) {
				$flags[] = 'STALE-REF';
				$issues++;
			}
		}

		$logger->info(
			sprintf(
				'  postid=%d %s "%s" theme=%s%s',
				$row['ID'],
				$row['post_type'],
				$slug,
				$theme !== '' ? $theme : '(none)',
				$flags === array() ? '' : '  <<< ' . implode( ', ', $flags )
			)
		);

		foreach ( array_unique( $patternRefs[1] ) as $ref ) {
			$logger->info( sprintf( '    wp:pattern ref: %s', $ref ) );
		}
		foreach ( array_unique( $partRefs[1] ) as $ref ) {
			$logger->info( sprintf( '    wp:template-part ref: %s', $ref ) );
		}

		if ( $staleRefs !== array() ) {
			$logger->info(
				sprintf(
					'    stale refs (resolve only while that theme is active): %s',
					implode( ', ', $staleRefs )
				)
			);
			$logger->info( '    fix (Mode B content):' );
			$logger->info(
				sprintf(
					'      wp post get %d --field=post_content --url="%s" > t.html',
					$row['ID'],
					$siteUrl
				)
			);
			$logger->info( '      repoint or remove the stale refs, then:' );
			$logger->info(
				sprintf(
					'      wp post update %d t.html --url="%s"'
					. '  (docs/template-troubleshooting.md, "### Mode B: customizations scoped to an inactive theme")',
					$row['ID'],
					$siteUrl
				)
			);
		} elseif ( $flags !== array() ) {
			$logger->info(
				sprintf(
					'    fix (Mode B): postid=%d slug="%s" old-theme="%s" -- php bin/retag-templates.php --site=%d --only="%d"',
					$row['ID'],
					$slug,
					$theme !== '' ? $theme : '(none)',
					$site->blogId,
					$row['ID']
				)
			);
		}
	}

	if ( $rowIssues > 0 ) {
		$logger->info(
			sprintf(
				'    fix (Mode B): php bin/retag-templates.php --site=%d to plan, --apply to retag'
				. ' (docs/template-troubleshooting.md, "### Mode B: customizations scoped to an inactive theme")',
				$site->blogId
			)
		);
	}

	// Dormant wp_global_styles rows are theme customizations, not
	// templates -- informational only (Mode B). Rows holding just the
	// skeleton marker JSON carry nothing worth keeping.
	$dormantStyles = $source->fetchAll(
		sprintf(
			"SELECT ID, post_name, post_content FROM %s WHERE post_type = 'wp_global_styles'"
			. ' AND post_name <> :active ORDER BY post_name',
			$posts
		),
		array( 'active' => 'wp-global-styles-' . $stylesheet )
	);
	foreach ( $dormantStyles as $globalStyles ) {
		if ( ! GlobalStyles::hasCustomizations( (string) $globalStyles['post_content'] ) ) {
			$logger->info(
				sprintf(
					'  postid=%d wp_global_styles "%s" -- dormant and empty (no customizations) -- nothing to keep.',
					$globalStyles['ID'],
					$globalStyles['post_name']
				)
			);
			continue;
		}
		$logger->info(
			sprintf(
				'  postid=%d wp_global_styles "%s" -- dormant theme data. Revive by hand only if that theme\'s'
				. ' customizations are wanted (docs/template-troubleshooting.md, "### Mode B: customizations scoped to an inactive theme")',
				$globalStyles['ID'],
				$globalStyles['post_name']
			)
		);
		$logger->info(
			sprintf(
				'    wp post get %d --field=post_content --url="%s"',
				$globalStyles['ID'],
				$siteUrl
			)
		);
	}

	if ( $issues === 0 ) {
		$cleanTitles[] = sprintf( '%d "%s"', $site->blogId, $site->title );
	} else {
		$issueCount += $issues;
	}
}

if ( $cleanTitles !== array() ) {
	$logger->info( 'No template issues on: ' . implode( ', ', $cleanTitles ) );
}
$logger->info( sprintf( '%d flagged issue(s).', $issueCount ) );
if ( $issueCount > 0 ) {
	$logger->info(
		'Fixes live in docs/template-troubleshooting.md: "### Mode A: stale `template` option"'
		. ' and "### Mode B: customizations scoped to an inactive theme" (bin/retag-templates.php).'
		. ' "## Diagnostic checklist" runs them in order.'
	);
}

exit( 0 );
