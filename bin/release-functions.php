<?php
/**
 * Pure helpers of the release scripts (bin/build-zip.php, bin/svn-prepare.php).
 *
 * No WordPress, no network, no file writes: they are covered by KKCE_Release_Build_Unit_Test.
 *
 * @package KKCE
 */

/**
 * Slug of the plugin: name of the main file, of the folder inside the ZIP and of the SVN repository.
 */
const KKCE_RELEASE_SLUG = 'kk-content-exporter';

/**
 * Patterns of a .distignore file.
 *
 * @param string $content Content of the file.
 * @return list<string> Patterns, without comments and blank lines.
 */
function kkce_release_parse_distignore( string $content ): array {
	$patterns = array();
	foreach ( preg_split( '/\R/', $content ) ?: array() as $line ) {
		$line = trim( $line );
		if ( '' === $line || str_starts_with( $line, '#' ) ) {
			continue;
		}
		$patterns[] = $line;
	}
	return $patterns;
}

/**
 * Whether a path is excluded from the package.
 *
 * An anchored pattern (`/tests`) excludes that path and everything below it; an unanchored pattern
 * (`*.log`) is matched as a shell glob against every segment of the path.
 *
 * @param string       $relative Path relative to the plugin root, with forward slashes.
 * @param list<string> $patterns Patterns of .distignore.
 * @return bool
 */
function kkce_release_is_excluded( string $relative, array $patterns ): bool {
	$relative = trim( str_replace( '\\', '/', $relative ), '/' );
	$segments = explode( '/', $relative );

	foreach ( $patterns as $pattern ) {
		if ( str_starts_with( $pattern, '/' ) ) {
			$anchored = trim( $pattern, '/' );
			if ( $relative === $anchored || str_starts_with( $relative, $anchored . '/' ) ) {
				return true;
			}
			continue;
		}
		foreach ( $segments as $segment ) {
			if ( fnmatch( $pattern, $segment ) ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * Files of the package: the files tracked by Git, less those excluded by .distignore.
 *
 * The list comes from Git, never from walking the folder, so a file ignored by Git (a local review, notes, a
 * configuration) cannot enter the package even when .distignore does not name it.
 *
 * @param string       $ls_files Output of `git ls-files -z`: paths separated by NUL bytes.
 * @param list<string> $patterns Patterns of .distignore.
 * @return list<string> Paths relative to the plugin root, sorted, without duplicates.
 */
function kkce_release_package_files( string $ls_files, array $patterns ): array {
	$files = array();
	foreach ( explode( "\0", $ls_files ) as $path ) {
		$path = str_replace( '\\', '/', $path );
		if ( '' !== $path && ! kkce_release_is_excluded( $path, $patterns ) ) {
			$files[ $path ] = true;
		}
	}
	$files = array_keys( $files );
	sort( $files );
	return $files;
}

/**
 * Command-line arguments that are not exactly one of the known options, so a mistyped option (`-skip-checks`)
 * stops the script instead of being ignored.
 *
 * @param list<string> $args  Arguments after the script name.
 * @param list<string> $known Known options, written exactly.
 * @return list<string> The unknown arguments, in the order given.
 */
function kkce_release_unknown_options( array $args, array $known ): array {
	return array_values( array_filter( $args, static fn( string $arg ): bool => ! in_array( $arg, $known, true ) ) );
}

/**
 * Files of a release ZIP, as paths relative to the plugin folder at its root.
 *
 * svn:prepare publishes these files, never the content of a folder: the ZIP holds exactly the verified list of
 * build:zip. Folder entries (ending with `/`) are skipped. The ZIP is refused when an entry is outside the plugin
 * folder, has an empty, `.` or `..` segment or a backslash, appears twice, or when it has no file.
 *
 * @param list<string> $entries Entry names of the ZIP.
 * @return list<string>|null Paths, sorted; null when the ZIP is refused.
 */
function kkce_release_zip_files( array $entries ): ?array {
	$prefix = KKCE_RELEASE_SLUG . '/';
	$files  = array();
	foreach ( $entries as $entry ) {
		if ( ! str_starts_with( $entry, $prefix ) || str_contains( $entry, '\\' ) ) {
			return null;
		}
		$relative = substr( $entry, strlen( $prefix ) );
		if ( '' === $relative || str_ends_with( $relative, '/' ) ) {
			$relative = rtrim( $relative, '/' );
			$is_dir   = true;
		} else {
			$is_dir = false;
		}
		if ( '' !== $relative && array_intersect( explode( '/', $relative ), array( '', '.', '..' ) ) ) {
			return null;
		}
		if ( $is_dir ) {
			continue;
		}
		if ( isset( $files[ $relative ] ) ) {
			return null;
		}
		$files[ $relative ] = true;
	}
	if ( array() === $files ) {
		return null;
	}
	$files = array_map( 'strval', array_keys( $files ) );
	sort( $files );
	return $files;
}

/**
 * Package paths that must never be shipped, whatever .distignore says (safety net).
 *
 * @param list<string> $files Paths relative to the package root.
 * @return list<string> The offending paths.
 */
function kkce_release_forbidden_files( array $files ): array {
	$forbidden = '#^(?:\.[^/]+|AGENTS|DEV|bin|build|languages|tests|vendor|node_modules)(?:/|$)|^(?:playwright-report|test-results)(?:/|$)|^(?:AGENTS\.md|CLAUDE\.md|composer\.(?:json|lock)|package(?:-lock)?\.json|playwright\.config\.[cm]?[jt]s|phpcs\.xml(?:\.dist)?|phpstan\.neon(?:\.dist)?|phpunit[^/]*\.xml(?:\.dist)?)$|(?:^|/)wp-tests-config[^/]*\.php$|(?:^|/)wp-config\.php$|^review-output[^/]*$#';

	return array_values( array_filter( $files, static fn( string $file ): bool => 1 === preg_match( $forbidden, $file ) ) );
}

/**
 * Files that every package must contain.
 *
 * @param list<string> $files Paths relative to the package root.
 * @return list<string> The missing paths.
 */
function kkce_release_missing_files( array $files ): array {
	$required = array( KKCE_RELEASE_SLUG . '.php', 'uninstall.php', 'readme.txt', 'LICENSE', 'includes/class-plugin.php', 'includes/class-autoloader.php', 'assets/js/feed-editor.js', 'assets/js/feed-mapping.js', 'assets/css/feed-mapping.css' );

	return array_values( array_diff( $required, $files ) );
}

/**
 * Value of a `Field: value` line (plugin header or readme.txt header).
 *
 * @param string $content File content.
 * @param string $field   Field name, for example `Version` or `Stable tag`.
 * @return string The value, or an empty string when the field is missing.
 */
function kkce_release_header_value( string $content, string $field ): string {
	if ( 1 !== preg_match( '/^[ \t\/*#@]*' . preg_quote( $field, '/' ) . ':[ \t]*(.+)$/mi', $content, $match ) ) {
		return '';
	}
	return trim( $match[1] );
}

/**
 * Release versions declared by the plugin files, by source.
 *
 * @param string $main_file Content of the main plugin file.
 * @param string $readme    Content of readme.txt.
 * @param string $version   Content of VERSION.txt.
 * @return array<string, string>
 */
function kkce_release_versions( string $main_file, string $readme, string $version ): array {
	$constant = preg_match( "/define\( 'KKCE_VERSION', '([^']+)' \);/", $main_file, $match ) ? $match[1] : '';

	return array(
		'VERSION.txt'           => trim( $version ),
		'plugin header'         => kkce_release_header_value( $main_file, 'Version' ),
		'KKCE_VERSION'          => $constant,
		'readme.txt Stable tag' => kkce_release_header_value( $readme, 'Stable tag' ),
	);
}

/**
 * Whether every source declares the same MAJOR.MINOR.PATCH version.
 *
 * @param array<string, string> $versions Versions by source.
 * @return bool
 */
function kkce_release_versions_agree( array $versions ): bool {
	$unique = array_unique( array_values( $versions ) );
	return 1 === count( $unique ) && 1 === preg_match( '/^\d+\.\d+\.\d+$/', (string) reset( $unique ) );
}

/**
 * Whether a release tag appears in the output of `svn list <url>/tags`.
 *
 * Folders are listed with a trailing slash (`1.0.0/`); lines may carry spaces or a carriage return.
 *
 * @param list<string> $listing Output lines of `svn list`.
 * @param string       $version Tag to look for.
 * @return bool
 */
function kkce_release_svn_tag_exists( array $listing, string $version ): bool {
	return in_array( $version . '/', array_map( 'trim', $listing ), true );
}
