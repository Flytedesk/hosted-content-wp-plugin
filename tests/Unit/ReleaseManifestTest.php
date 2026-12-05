<?php
/**
 * @package Flytedesk\HostedContent
 */

declare( strict_types=1 );

namespace Flytedesk\HostedContent\Tests\Unit;

use Flytedesk\HostedContent\Release\ReleaseManifest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname( __DIR__, 2 ) . '/scripts/ReleaseManifest.php';

/**
 * The release version is declared in five places and WordPress.org reads
 * "Tested up to" only from readme.txt: the manifest must refuse a release
 * that disagrees.
 */
final class ReleaseManifestTest extends TestCase {

	private string $root;

	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/fdhc-manifest-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->root );
	}

	protected function tearDown(): void {
		array_map( 'unlink', glob( $this->root . '/*' ) );
		rmdir( $this->root );
	}

	public function testReturnsTheVersionWhenEveryPlaceAgrees(): void {
		$this->write_plugin();

		$this->assertSame( '2.3.4', ( new ReleaseManifest( $this->root ) )->version() );
	}

	public function testRejectsAPlaceThatDisagrees(): void {
		$this->write_plugin( array( 'stable_tag' => '2.3.3' ) );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'readme.txt Stable tag = 2.3.3' );
		( new ReleaseManifest( $this->root ) )->version();
	}

	public function testRejectsATestedUpToInThePluginHeader(): void {
		$this->write_plugin( array( 'header_extra' => " * Tested up to: 7.1\n" ) );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'must not declare "Tested up to"' );
		( new ReleaseManifest( $this->root ) )->version();
	}

	public function testRequiresTestedUpToInReadme(): void {
		$this->write_plugin( array( 'readme_tested' => '' ) );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'readme.txt must declare "Tested up to"' );
		( new ReleaseManifest( $this->root ) )->version();
	}

	/**
	 * @param array<string, string> $overrides
	 */
	private function write_plugin( array $overrides = array() ): void {
		$o = $overrides + array(
			'stable_tag'    => '2.3.4',
			'header_extra'  => '',
			'readme_tested' => "Tested up to: 7.1\n",
		);

		file_put_contents( $this->root . '/flytedesk-hosted-content.php', "<?php\n/**\n * Version:           2.3.4\n{$o['header_extra']} */\ndefine( 'FLYTEDESK_HOSTED_CONTENT_VERSION', '2.3.4' );\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		file_put_contents( $this->root . '/readme.txt', "=== X ===\n{$o['readme_tested']}Stable tag: {$o['stable_tag']}\n\n== Changelog ==\n\n= 2.3.4 =\n* x\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		file_put_contents( $this->root . '/CHANGELOG.md', "# Changelog\n\n## [2.3.4] - 2026-01-01\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
}
