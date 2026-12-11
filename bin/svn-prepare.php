<?php
/**
 * Prepares a WordPress.org SVN working copy for the release built by `composer run build:zip`.
 *
 * Usage: composer run svn:prepare [-- --apply] [-- --svn-url=<url>] [-- --dir=<path>]
 *
 * Without --apply (the default) it only checks the release ZIP and prints the plan. With --apply it checks out or
 * updates the SVN repository in build/svn/ (or --dir), mirrors the files of the release ZIP
 * build/kk-content-exporter-<version>.zip into trunk/ (adds new files, removes deleted ones), checks that trunk/
 * holds exactly those files, copies trunk/ to tags/<version>/ and prints `svn status`. The ZIP, not the stage
 * folder, is the source: it holds the list verified by build:zip, and a file left in the folder by a failed
 * removal is never published. Every file operation is checked: a failure stops the script.
 * It NEVER runs `svn commit`: the operator reviews the status and commits by hand.
 *
 * @package KKCE
 */

require_once __DIR__ . '/release-functions.php';

$kkce_root  = str_replace( '\\', '/', dirname( __DIR__ ) );
$kkce_apply = in_array( '--apply', $argv, true );
$kkce_url   = 'https://plugins.svn.wordpress.org/' . KKCE_RELEASE_SLUG;
$kkce_dir   = $kkce_root . '/build/svn';

foreach ( array_slice( $argv, 1 ) as $kkce_arg ) {
	if ( str_starts_with( $kkce_arg, '--svn-url=' ) ) {
		$kkce_url = substr( $kkce_arg, 10 );
	} elseif ( str_starts_with( $kkce_arg, '--dir=' ) ) {
		$kkce_dir = rtrim( str_replace( '\\', '/', substr( $kkce_arg, 6 ) ), '/' );
	}
}

/**
 * Prints an error and stops.
 *
 * @param string $message Error message.
 * @return never
 */
function kkce_svn_fail( string $message ): never {
	fwrite( STDERR, "svn:prepare: {$message}\n" );
	exit( 1 );
}

/**
 * Runs an svn command and stops on failure.
 *
 * @param list<string> $args Arguments of svn (each one is escaped).
 * @return list<string> Output lines.
 */
function kkce_svn( array $args ): array {
	$command = 'svn ' . implode( ' ', array_map( 'escapeshellarg', $args ) ) . ' 2>&1';
	exec( $command, $output, $code );
	if ( 0 !== $code ) {
		kkce_svn_fail( "command failed: {$command}\n" . implode( "\n", $output ) );
	}
	return $output;
}

// The release ZIP of the version in VERSION.txt, checked again as build:zip checks the package.
$kkce_version  = trim( (string) file_get_contents( $kkce_root . '/VERSION.txt' ) );
$kkce_zip_path = $kkce_root . '/build/' . KKCE_RELEASE_SLUG . '-' . $kkce_version . '.zip';
$kkce_zip      = new ZipArchive();
if ( ! is_file( $kkce_zip_path ) || true !== $kkce_zip->open( $kkce_zip_path, ZipArchive::RDONLY ) ) {
	kkce_svn_fail( 'build/' . basename( $kkce_zip_path ) . ' not found or unreadable: run composer run build:zip first.' );
}
$kkce_entries = array();
for ( $kkce_index = 0; $kkce_index < $kkce_zip->numFiles; $kkce_index++ ) {
	$kkce_entries[] = (string) $kkce_zip->getNameIndex( $kkce_index );
}
$kkce_files = kkce_release_zip_files( $kkce_entries );
if ( null === $kkce_files ) {
	kkce_svn_fail( 'the ZIP is not a release package (an entry outside the ' . KKCE_RELEASE_SLUG . '/ folder, or no file): rebuild it.' );
}
$kkce_forbidden = kkce_release_forbidden_files( $kkce_files );
if ( array() !== $kkce_forbidden ) {
	kkce_svn_fail( "the ZIP holds development files: rebuild it.\n  " . implode( "\n  ", $kkce_forbidden ) );
}
$kkce_missing = kkce_release_missing_files( $kkce_files );
if ( array() !== $kkce_missing ) {
	kkce_svn_fail( "the ZIP misses required files: rebuild it.\n  " . implode( "\n  ", $kkce_missing ) );
}

/**
 * Content of a file of the release ZIP.
 *
 * @param ZipArchive $zip      The release ZIP.
 * @param string     $relative Path relative to the plugin folder.
 * @return string
 */
function kkce_svn_zip_file( ZipArchive $zip, string $relative ): string {
	$content = $zip->getFromName( KKCE_RELEASE_SLUG . '/' . $relative );
	if ( false === $content ) {
		kkce_svn_fail( "cannot read {$relative} from the ZIP." );
	}
	return $content;
}

$kkce_versions = kkce_release_versions(
	kkce_svn_zip_file( $kkce_zip, KKCE_RELEASE_SLUG . '.php' ),
	kkce_svn_zip_file( $kkce_zip, 'readme.txt' ),
	(string) file_get_contents( $kkce_root . '/VERSION.txt' )
);
if ( ! kkce_release_versions_agree( $kkce_versions ) ) {
	kkce_svn_fail( 'the ZIP does not match VERSION.txt: rebuild it. ' . json_encode( $kkce_versions ) );
}
$kkce_version = $kkce_versions['VERSION.txt'];

echo "svn:prepare plan (version {$kkce_version}):\n";
echo '  1. ' . ( is_dir( $kkce_dir . '/.svn' ) ? "svn update {$kkce_dir}" : "svn checkout {$kkce_url} {$kkce_dir} (trunk, tags list)" ) . "\n";
echo '  2. mirror the ' . count( $kkce_files ) . ' files of build/' . basename( $kkce_zip_path ) . " into {$kkce_dir}/trunk/ (svn add / svn rm)\n";
echo "  3. svn copy trunk tags/{$kkce_version}\n";
echo "  4. print svn status; the commit is yours: svn commit {$kkce_dir} -m \"Release {$kkce_version}\"\n";

if ( ! $kkce_apply ) {
	echo "Dry run: nothing done. Run again with --apply to prepare the working copy.\n";
	exit( 0 );
}

exec( 'svn --version --quiet 2>&1', $kkce_svn_version, $kkce_code );
if ( 0 !== $kkce_code ) {
	kkce_svn_fail( 'the svn command-line client is not available.' );
}

// The working copy holds tags/ at depth "empty", so a tag that exists only on the server is not visible
// locally: ask the server before touching anything.
if ( kkce_release_svn_tag_exists( kkce_svn( array( 'list', $kkce_url . '/tags' ) ), $kkce_version ) ) {
	kkce_svn_fail( "tags/{$kkce_version} already exists on {$kkce_url}: bump the version before releasing." );
}

if ( is_dir( $kkce_dir . '/.svn' ) ) {
	kkce_svn( array( 'update', '--quiet', $kkce_dir . '/trunk', $kkce_dir . '/tags' ) );
} else {
	kkce_svn( array( 'checkout', '--quiet', '--depth', 'immediates', $kkce_url, $kkce_dir ) );
	kkce_svn( array( 'update', '--quiet', '--set-depth', 'infinity', $kkce_dir . '/trunk' ) );
}

// A tag prepared by a previous run and not committed yet.
if ( file_exists( $kkce_dir . '/tags/' . $kkce_version ) ) {
	kkce_svn_fail( "tags/{$kkce_version} already exists in {$kkce_dir} (prepared but not committed): commit it or run svn revert -R {$kkce_dir}." );
}

/**
 * Files below a folder, without the .svn folders: paths relative to the folder, sorted. A link counts as a file.
 *
 * @param string $dir Absolute path.
 * @return list<string>
 */
function kkce_svn_tree_files( string $dir ): array {
	$files = array();
	$items = new RecursiveIteratorIterator(
		new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			static fn( SplFileInfo $file ): bool => '.svn' !== $file->getFilename()
		)
	);
	foreach ( $items as $item ) {
		$files[] = substr( str_replace( '\\', '/', $item->getPathname() ), strlen( $dir ) + 1 );
	}
	sort( $files );
	return $files;
}

// Mirror the ZIP into trunk/: remove what is there (except .svn), then write the files of the ZIP.
$kkce_trunk = $kkce_dir . '/trunk';
$kkce_items = new RecursiveIteratorIterator(
	new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator( $kkce_trunk, FilesystemIterator::SKIP_DOTS ),
		static fn( SplFileInfo $file ): bool => '.svn' !== $file->getFilename()
	),
	RecursiveIteratorIterator::CHILD_FIRST
);
foreach ( $kkce_items as $kkce_item ) {
	$kkce_removed = $kkce_item->isDir() && ! $kkce_item->isLink() ? rmdir( $kkce_item->getPathname() ) : unlink( $kkce_item->getPathname() );
	if ( ! $kkce_removed ) {
		kkce_svn_fail( 'cannot remove ' . $kkce_item->getPathname() . ' (locked by another program?).' );
	}
}
foreach ( $kkce_files as $kkce_relative ) {
	$kkce_target = $kkce_trunk . '/' . $kkce_relative;
	if ( ! is_dir( dirname( $kkce_target ) ) && ! mkdir( dirname( $kkce_target ), 0777, true ) ) {
		kkce_svn_fail( 'cannot create ' . dirname( $kkce_target ) );
	}
	$kkce_content = kkce_svn_zip_file( $kkce_zip, $kkce_relative );
	if ( strlen( $kkce_content ) !== file_put_contents( $kkce_target, $kkce_content ) ) {
		kkce_svn_fail( "cannot write {$kkce_target}" );
	}
}
$kkce_zip->close();
if ( kkce_svn_tree_files( $kkce_trunk ) !== $kkce_files ) {
	kkce_svn_fail( "trunk/ does not hold exactly the files of the ZIP:\n  extra: " . implode( ', ', array_diff( kkce_svn_tree_files( $kkce_trunk ), $kkce_files ) ) . "\n  missing: " . implode( ', ', array_diff( $kkce_files, kkce_svn_tree_files( $kkce_trunk ) ) ) );
}

kkce_svn( array( 'add', '--force', '--quiet', $kkce_trunk ) );
foreach ( kkce_svn( array( 'status', $kkce_trunk ) ) as $kkce_line ) {
	if ( str_starts_with( $kkce_line, '!' ) ) {
		kkce_svn( array( 'rm', '--quiet', trim( substr( $kkce_line, 8 ) ) ) );
	}
}
kkce_svn( array( 'copy', '--quiet', $kkce_trunk, $kkce_dir . '/tags/' . $kkce_version ) );

echo implode( "\n", kkce_svn( array( 'status', $kkce_dir ) ) ) . "\n";
echo "svn:prepare: working copy ready. Review it, then commit by hand:\n  svn commit {$kkce_dir} -m \"Release {$kkce_version}\"\n";
exit( 0 );
