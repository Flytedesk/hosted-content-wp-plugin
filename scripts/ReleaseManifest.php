<?php
/**
 * What goes into the WordPress.org release zip, and the release version it carries.
 *
 * Release tooling: it is never shipped in the zip.
 *
 * @package Flytedesk\HostedContent
 */

declare( strict_types=1 );

namespace Flytedesk\HostedContent\Release;

use RuntimeException;

/**
 * Single source of truth for the release zip's contents and version.
 */
final class ReleaseManifest {

	public const SLUG = 'flytedesk-hosted-content';

	/**
	 * Runtime files and folders, relative to the plugin root. Everything else
	 * (tests, scripts, dev tooling, docs) stays out of the zip, so a new
	 * development file can never leak into a release by accident.
	 */
	public const RUNTIME_PATHS = array(
		'flytedesk-hosted-content.php',
		'uninstall.php',
		'readme.txt',
		'LICENSE',
		'src',
		'assets',
		'languages',
	);

	private string $root;

	public function __construct( string $root ) {
		$this->root = rtrim( $root, '/\\' );
	}

	/**
	 * The release version, once every place that declares it agrees.
	 *
	 * @throws RuntimeException When a place disagrees or the header declares "Tested up to".
	 */
	public function version(): string {
		$main   = $this->read( self::SLUG . '.php' );
		$readme = $this->read( 'readme.txt' );

		if ( preg_match( '/^[ \t\/*#@]*Tested up to:/mi', $main ) ) {
			throw new RuntimeException( 'The plugin header must not declare "Tested up to": WordPress.org reads it from readme.txt only.' );
		}
		if ( ! preg_match( '/^Tested up to:/m', $readme ) ) {
			throw new RuntimeException( 'readme.txt must declare "Tested up to".' );
		}

		$declared = array(
			'plugin header Version'                 => $this->match( '/^[ \t\/*#@]*Version:[ \t]*(\S+)/m', $main ),
			'FLYTEDESK_HOSTED_CONTENT_VERSION'      => $this->match( "/define\( 'FLYTEDESK_HOSTED_CONTENT_VERSION', '([^']+)'/", $main ),
			'readme.txt Stable tag'                 => $this->match( '/^Stable tag:[ \t]*(\S+)/m', $readme ),
			'readme.txt first changelog entry'      => $this->match( '/^== Changelog ==\s+= (\S+) =/m', $readme ),
			'CHANGELOG.md first released version'   => $this->match( '/^## \[(\d[^\]]*)\]/m', $this->read( 'CHANGELOG.md' ) ),
		);

		$versions = array_unique( array_values( $declared ) );
		if ( 1 !== count( $versions ) ) {
			throw new RuntimeException( 'The version differs between places: ' . self::describe( $declared ) );
		}

		return $versions[0];
	}

	/**
	 * @param array<string, string> $declared
	 */
	private static function describe( array $declared ): string {
		$parts = array();
		foreach ( $declared as $place => $version ) {
			$parts[] = "{$place} = {$version}";
		}

		return implode( ', ', $parts );
	}

	private function read( string $relative_path ): string {
		$contents = file_get_contents( $this->root . '/' . $relative_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local release tooling, not WordPress runtime.
		if ( false === $contents ) {
			throw new RuntimeException( "Cannot read {$relative_path}." );
		}

		return $contents;
	}

	private function match( string $pattern, string $subject ): string {
		if ( ! preg_match( $pattern, $subject, $found ) ) {
			throw new RuntimeException( "Cannot find a version with {$pattern}." );
		}

		return $found[1];
	}
}
