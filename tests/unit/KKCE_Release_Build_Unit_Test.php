<?php
/**
 * Unit tests of the release helpers (bin/release-functions.php) and of the real .distignore.
 *
 * @package KKCE
 */

require_once KKCE_TEST_PLUGIN_DIR . '/bin/release-functions.php';

/**
 * Package selection and verification.
 */
class KKCE_Release_Build_Unit_Test extends KKCE_Unit_Test_Case {

	/**
	 * Patterns of the real .distignore.
	 *
	 * @return list<string>
	 */
	private function distignore() {
		return kkce_release_parse_distignore( $this->read_plugin_file( '.distignore' ) );
	}

	/**
	 * Comments and blank lines are ignored.
	 */
	public function test_parse_skips_comments_and_blank_lines() {
		$this->assertSame( array( '/tests', '*.log' ), kkce_release_parse_distignore( "# comment\n\n/tests\r\n  *.log  \n" ) );
	}

	/**
	 * Anchored patterns exclude a root path and its content only; unanchored ones match any segment.
	 */
	public function test_pattern_semantics() {
		$patterns = array( '/tests', '*.log' );

		$this->assertTrue( kkce_release_is_excluded( 'tests', $patterns ) );
		$this->assertTrue( kkce_release_is_excluded( 'tests/unit/A_Test.php', $patterns ) );
		$this->assertFalse( kkce_release_is_excluded( 'includes/tests-helper.php', $patterns ) );
		$this->assertFalse( kkce_release_is_excluded( 'includes/tests/file.php', $patterns ) );
		$this->assertTrue( kkce_release_is_excluded( 'includes/debug.log', $patterns ) );
		$this->assertTrue( kkce_release_is_excluded( 'includes\\debug.log', $patterns ) );
	}

	/**
	 * The real .distignore leaves out the development material.
	 *
	 * @dataProvider data_development_paths
	 *
	 * @param string $path Path relative to the plugin root.
	 */
	public function test_distignore_excludes_development_files( $path ) {
		$this->assertTrue( kkce_release_is_excluded( $path, $this->distignore() ), "{$path} would be shipped" );
	}

	/**
	 * Development paths.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function data_development_paths() {
		$paths = array( '.github/dependabot.yml', '.github/workflows/ci.yml', '.git/config', '.githooks/pre-commit', '.gitignore', '.distignore', '.editorconfig', 'AGENTS/PROJECT.md', 'AGENTS.md', 'CLAUDE.md', 'DEV/TODO/README.md', 'bin/build-zip.php', 'build/x.zip', 'tests/bootstrap-unit.php', 'tests/integration/wp-tests-config.local.php', 'vendor/autoload.php', 'composer.json', 'composer.lock', 'phpcs.xml.dist', 'phpstan.neon.dist', 'phpunit.xml', 'phpunit-integration.xml', 'README.md', 'VERSION.txt', 'docs/reading-a-feed.md', 'assets/screenshots/screenshot-1.jpg', 'languages/kk-content-exporter.pot~', '.phpunit.cache/x', '.env', '.idea/workspace.xml', 'includes/desktop.ini', 'includes/class-plugin.php~', 'package.json', 'package-lock.json', '.wp-env.e2etest.json', '.wp-env.inttest.json', '.wp-env.e2etest.override.json', 'node_modules/x/index.js', 'playwright.config.js', 'playwright-report/index.html', 'test-results/x/trace.zip' );
		return array_combine( $paths, array_map( static fn( $path ) => array( $path ), $paths ) );
	}

	/**
	 * The real .distignore keeps the runtime files.
	 *
	 * @dataProvider data_runtime_paths
	 *
	 * @param string $path Path relative to the plugin root.
	 */
	public function test_distignore_keeps_runtime_files( $path ) {
		$this->assertFalse( kkce_release_is_excluded( $path, $this->distignore() ), "{$path} would be left out" );
	}

	/**
	 * Runtime paths.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function data_runtime_paths() {
		$paths = array( 'kk-content-exporter.php', 'uninstall.php', 'includes/class-plugin.php', 'includes/admin/class-feed-editor.php', 'assets/js/feed-editor.js', 'assets/js/feed-mapping.js', 'assets/css/feed-mapping.css', 'readme.txt', 'LICENSE', 'CHANGELOG.md' );
		return array_combine( $paths, array_map( static fn( $path ) => array( $path ), $paths ) );
	}

	/**
	 * The safety net reports development files even without .distignore.
	 */
	public function test_forbidden_files_are_reported() {
		$files = array( 'kk-content-exporter.php', 'tests/a.php', '.githooks/pre-commit', 'composer.json', 'AGENTS.md', 'includes/wp-tests-config.local.php', 'includes/class-plugin.php', 'vendor/autoload.php', 'package.json', 'package-lock.json', '.wp-env.e2etest.json', 'playwright.config.js', 'playwright-report/index.html', 'test-results/a/trace.zip', 'assets/js/package.json.md', 'languages/kk-content-exporter-it_IT.mo', 'review-output-claude.txt', 'wp-config.php', 'includes/review-output.md' );

		$this->assertSame(
			array( 'tests/a.php', '.githooks/pre-commit', 'composer.json', 'AGENTS.md', 'includes/wp-tests-config.local.php', 'vendor/autoload.php', 'package.json', 'package-lock.json', '.wp-env.e2etest.json', 'playwright.config.js', 'playwright-report/index.html', 'test-results/a/trace.zip', 'languages/kk-content-exporter-it_IT.mo', 'review-output-claude.txt', 'wp-config.php' ),
			kkce_release_forbidden_files( $files ),
			'Translations come from translate.wordpress.org: a languages folder is never shipped.'
		);
	}

	/**
	 * Regression: the package is built from the files tracked by Git (`git ls-files -z`), filtered by .distignore,
	 * never by walking the folder, so a file ignored by Git (a local review, notes, a configuration) cannot enter it.
	 * Paths are sorted, without duplicates or empty entries; a name with spaces or quotes is kept as it is.
	 */
	public function test_package_files_come_from_the_tracked_files() {
		$tracked = implode( "\0", array( 'readme.txt', 'includes/class-plugin.php', 'tests/unit/A_Test.php', 'README.md', 'assets/js/feed-editor.js', 'includes/debug.log', 'assets/css/a b "c".css', 'readme.txt' ) ) . "\0";

		$this->assertSame(
			array( 'assets/css/a b "c".css', 'assets/js/feed-editor.js', 'includes/class-plugin.php', 'readme.txt' ),
			kkce_release_package_files( $tracked, $this->distignore() )
		);
		$this->assertSame( array(), kkce_release_package_files( '', $this->distignore() ), 'No tracked file, no package file.' );
	}

	/**
	 * Regression: svn:prepare mirrored the stage folder, where a file left by a failed removal was published too.
	 * It now mirrors the files of the release ZIP: the entries below the plugin folder, without the folders,
	 * sorted. A ZIP with an entry outside the plugin folder, a parent or absolute path, a backslash or no file is
	 * refused (null).
	 */
	public function test_zip_files_are_the_files_below_the_plugin_folder() {
		$this->assertSame(
			array( 'includes/class-plugin.php', 'kk-content-exporter.php', 'readme.txt' ),
			kkce_release_zip_files( array( 'kk-content-exporter/', 'kk-content-exporter/readme.txt', 'kk-content-exporter/includes/', 'kk-content-exporter/kk-content-exporter.php', 'kk-content-exporter/includes/class-plugin.php' ) )
		);

		$refused = array(
			'outside the folder' => array( 'kk-content-exporter/readme.txt', 'other/readme.txt' ),
			'root file'          => array( 'kk-content-exporter/readme.txt', 'readme.txt' ),
			'parent path'        => array( 'kk-content-exporter/../evil.php' ),
			'dot segment'        => array( 'kk-content-exporter/./readme.txt' ),
			'empty segment'      => array( 'kk-content-exporter//readme.txt' ),
			'backslash'          => array( 'kk-content-exporter\\readme.txt' ),
			'absolute'           => array( '/kk-content-exporter/readme.txt' ),
			'duplicate'          => array( 'kk-content-exporter/readme.txt', 'kk-content-exporter/readme.txt' ),
			'folders only'       => array( 'kk-content-exporter/', 'kk-content-exporter/includes/' ),
			'empty'              => array(),
		);
		foreach ( $refused as $label => $entries ) {
			$this->assertNull( kkce_release_zip_files( $entries ), $label );
		}
	}

	/**
	 * Regression: build:zip ignored a mistyped option (`-skip-checks`) and ran the checks without saying why.
	 * Every argument that is not exactly a known option is reported, in the order given.
	 */
	public function test_unknown_options_are_reported() {
		$known = array( '--allow-dirty', '--skip-checks' );

		$this->assertSame( array(), kkce_release_unknown_options( array(), $known ) );
		$this->assertSame( array(), kkce_release_unknown_options( array( '--skip-checks', '--allow-dirty' ), $known ) );
		$this->assertSame(
			array( '-skip-checks', '--skipchecks', '--SKIP-CHECKS', 'skip-checks', '--skip-checks=1', '' ),
			kkce_release_unknown_options( array( '-skip-checks', '--allow-dirty', '--skipchecks', '--SKIP-CHECKS', 'skip-checks', '--skip-checks=1', '' ), $known )
		);
	}

	/**
	 * Missing required files are reported.
	 */
	public function test_missing_required_files_are_reported() {
		$complete = array( 'kk-content-exporter.php', 'uninstall.php', 'readme.txt', 'LICENSE', 'includes/class-plugin.php', 'includes/class-autoloader.php', 'assets/js/feed-editor.js', 'assets/js/feed-mapping.js', 'assets/css/feed-mapping.css' );

		$this->assertSame( array(), kkce_release_missing_files( $complete ) );
		$without_license = array_values( array_diff( $complete, array( 'LICENSE' ) ) );
		$this->assertSame( array( 'LICENSE' ), kkce_release_missing_files( $without_license ) );
		$without_script = array_values( array_diff( $complete, array( 'assets/js/feed-editor.js' ) ) );
		$this->assertSame( array( 'assets/js/feed-editor.js' ), kkce_release_missing_files( $without_script ) );
		$without_mapping_assets = array_values( array_diff( $complete, array( 'assets/js/feed-mapping.js', 'assets/css/feed-mapping.css' ) ) );
		$this->assertSame( array( 'assets/js/feed-mapping.js', 'assets/css/feed-mapping.css' ), kkce_release_missing_files( $without_mapping_assets ) );
	}

	/**
	 * Different or malformed versions do not agree.
	 */
	public function test_versions_disagree() {
		$this->assertFalse( kkce_release_versions_agree( array( 'a' => '1.0.0', 'b' => '1.0.1' ) ) );
		$this->assertFalse( kkce_release_versions_agree( array( 'a' => '1.0', 'b' => '1.0' ) ) );
		$this->assertFalse( kkce_release_versions_agree( array( 'a' => '', 'b' => '' ) ) );
	}

	/**
	 * A tag listed by `svn list <url>/tags` is detected, without partial or file matches.
	 *
	 * Regression: svn:prepare checked only the local tags/ folder, which the working copy keeps at depth
	 * "empty", so a tag that existed only on the server was not detected.
	 */
	public function test_svn_tag_exists_in_the_server_listing() {
		$listing = array( '0.9.0/', "1.0.0/\r", '  1.0.1/  ', '1.0.10/', 'README.txt' );

		$this->assertTrue( kkce_release_svn_tag_exists( $listing, '1.0.0' ) );
		$this->assertTrue( kkce_release_svn_tag_exists( $listing, '1.0.1' ) );
		$this->assertFalse( kkce_release_svn_tag_exists( $listing, '1.0.2' ) );
		$this->assertFalse( kkce_release_svn_tag_exists( $listing, '1.0' ) );
		$this->assertFalse( kkce_release_svn_tag_exists( array( '1.0.0' ), '1.0.0' ), 'a file is not a tag' );
		$this->assertFalse( kkce_release_svn_tag_exists( array(), '1.0.0' ), 'empty tags/ on the first release' );
	}
}
