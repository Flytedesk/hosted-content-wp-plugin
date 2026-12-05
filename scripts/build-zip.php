<?php
/**
 * Builds the WordPress.org release zip.
 *
 * Usage: php scripts/build-zip.php [output-zip-path]
 *
 * Needs PHP with the zip extension and Composer on the PATH. The zip holds one
 * top-level `flytedesk-hosted-content/` folder with the runtime files listed in
 * {@see ReleaseManifest::RUNTIME_PATHS} and a `--no-dev` Composer autoloader.
 * The default output is `dist/flytedesk-hosted-content.zip`.
 *
 * @package Flytedesk\HostedContent
 */

declare( strict_types=1 );

namespace Flytedesk\HostedContent\Release;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

require_once __DIR__ . '/ReleaseManifest.php';

/**
 * @param string $path Directory to remove with everything in it.
 */
function remove_tree( string $path ): void {
	if ( ! is_dir( $path ) ) {
		return;
	}
	$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $items as $item ) {
		$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local release tooling.
	}
	rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local release tooling.
}

/**
 * @param string $from Source file or directory.
 * @param string $to   Destination path.
 */
function copy_tree( string $from, string $to ): void {
	if ( ! is_dir( $from ) ) {
		copy( $from, $to );
		return;
	}
	mkdir( $to, 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local release tooling.
	$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $from, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
	foreach ( $items as $item ) {
		$target = $to . '/' . substr( $item->getPathname(), strlen( $from ) + 1 );
		$item->isDir() ? mkdir( $target, 0777, true ) : copy( $item->getPathname(), $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local release tooling.
	}
}

/**
 * @param string $command Shell command, run in the current directory.
 * @throws RuntimeException When the command fails.
 */
function run( string $command ): void {
	passthru( $command, $status ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Local release tooling.
	if ( 0 !== $status ) {
		throw new RuntimeException( "Command failed with exit code {$status}: {$command}" );
	}
}

/**
 * @param string $root Plugin root.
 * @param string $out  Zip path to write.
 * @throws RuntimeException When anything needed is missing or fails.
 */
function build( string $root, string $out ): string {
	if ( ! class_exists( ZipArchive::class ) ) {
		throw new RuntimeException( 'The PHP zip extension is required.' );
	}

	$manifest = new ReleaseManifest( $root );
	$version  = $manifest->version();
	$stage    = sys_get_temp_dir() . '/' . ReleaseManifest::SLUG . '-build-' . bin2hex( random_bytes( 4 ) );
	$plugin   = $stage . '/' . ReleaseManifest::SLUG;

	mkdir( $plugin, 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local release tooling.

	try {
		foreach ( ReleaseManifest::RUNTIME_PATHS as $path ) {
			copy_tree( $root . '/' . $path, $plugin . '/' . $path );
		}

		// Composer needs its manifest to install; the release does not ship it.
		copy( $root . '/composer.json', $plugin . '/composer.json' );
		copy( $root . '/composer.lock', $plugin . '/composer.lock' );
		run( 'composer install --working-dir=' . escapeshellarg( $plugin ) . ' --no-dev --optimize-autoloader --classmap-authoritative --no-interaction --no-progress' );
		unlink( $plugin . '/composer.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local release tooling.
		unlink( $plugin . '/composer.lock' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local release tooling.

		if ( ! is_dir( dirname( $out ) ) ) {
			mkdir( dirname( $out ), 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local release tooling.
		}
		if ( file_exists( $out ) ) {
			unlink( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local release tooling.
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $out, ZipArchive::CREATE ) ) {
			throw new RuntimeException( "Cannot create {$out}." );
		}
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $plugin, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			$zip->addFile( $file->getPathname(), ReleaseManifest::SLUG . '/' . substr( $file->getPathname(), strlen( $plugin ) + 1 ) );
		}
		if ( ! $zip->close() ) {
			throw new RuntimeException( "Cannot write {$out}." );
		}
	} finally {
		remove_tree( $stage );
	}

	return $version;
}

if ( realpath( $_SERVER['SCRIPT_FILENAME'] ?? '' ) === __FILE__ ) {
	$root    = dirname( __DIR__ );
	$default = $root . '/dist/' . ReleaseManifest::SLUG . '.zip';
	$target  = $argv[1] ?? $default;
	$built   = build( $root, $target );
	echo "Built {$target} (version {$built})\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- CLI output.
}
