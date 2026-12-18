<?php
/**
 * Test uploaded package files are split into one inline index setting per line.
 *
 * phpcs:disable WordPress.Files, HM.Files, HM.Functions.NamespacedFunctions, WordPress.NamingConventions
 */

namespace Integration;

use Altis\Enhanced_Search;
use Altis\Enhanced_Search\Packages;
use Codeception\TestCase\WPTestCase;

/**
 * Test uploaded synonym and stopword files are split on any line ending.
 *
 * The pure splitting tests need no ElasticPress. The mapping tests cover the
 * end result and are skipped when ElasticPress cannot be loaded.
 */
class PackageLineSplitTest extends WPTestCase {
	/**
	 * Temporary directory holding the package files, if a mapping test made one.
	 *
	 * @var string|null
	 */
	protected $packages_dir;

	/**
	 * Slugs of packages created by a test.
	 *
	 * @var string[]
	 */
	protected $slugs = [];

	/**
	 * Remove the packages and their directory.
	 *
	 * @return void
	 */
	public function tear_down() {
		foreach ( $this->slugs as $slug ) {
			Packages\delete_package( $slug );
		}
		$this->slugs = [];

		if ( $this->packages_dir ) {
			foreach ( glob( $this->packages_dir . '/*' ) ?: [] as $file ) {
				if ( is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}
			@rmdir( $this->packages_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			$this->packages_dir = null;
		}

		parent::tear_down();
	}

	/**
	 * Check package contents are split into trimmed, non-empty lines.
	 *
	 * @dataProvider provideContents
	 * @param string $contents Package file contents.
	 * @param array $expected Expected lines.
	 * @return void
	 */
	public function testSplitPackageLines( string $contents, array $expected ) {
		$this->assertSame( $expected, Enhanced_Search\split_package_lines( $contents ) );
	}

	/**
	 * Provide package contents and the lines expected from them.
	 *
	 * @return array Package contents and the expected lines.
	 */
	public function provideContents() : array {
		$expected = [ 'ignore', 'please' ];

		return [
			'LF' => [ "ignore\nplease\n", $expected ],
			'CRLF' => [ "ignore\r\nplease\r\n", $expected ],
			'CR' => [ "ignore\rplease\r", $expected ],
			'no final line ending' => [ "ignore\nplease", $expected ],
			'blank and whitespace-only lines' => [ "ignore\n\n  \r\n\t\nplease\n", $expected ],
			'surrounding whitespace is trimmed' => [ " ignore \n please\n", $expected ],
			'a "0" line is kept' => [ "0\nplease\n", [ '0', 'please' ] ],
			'synonym rule is kept intact' => [ "car, automobile\n", [ 'car, automobile' ] ],
			'empty contents' => [ '', [] ],
		];
	}

	/**
	 * Check uploaded stopwords end up as separate entries in the mapping.
	 *
	 * @dataProvider provideStopwordFiles
	 * @param string $contents Package file contents.
	 * @return void
	 */
	public function testMappingStopwords( string $contents ) {
		$this->createPackage( 'uploaded-stopwords', $contents );

		$filter = $this->getMapping()['settings']['analysis']['filter']['uploaded_stopwords_filter'];

		$this->assertSame( [ 'ignore', 'please' ], $filter['stopwords'] );
	}

	/**
	 * Provide stopword files with different line endings.
	 *
	 * @return array Package contents.
	 */
	public function provideStopwordFiles() : array {
		return [
			'LF' => [ "ignore\nplease\n" ],
			'CRLF' => [ "ignore\r\nplease\r\n" ],
		];
	}

	/**
	 * Check an uploaded synonyms file ends up as one rule per line in the mapping.
	 *
	 * @return void
	 */
	public function testMappingSynonyms() {
		$this->createPackage( 'uploaded-synonyms', "car, automobile\nbike, bicycle\n" );

		$filter = $this->getMapping()['settings']['analysis']['filter']['uploaded_synonyms_filter'];

		$this->assertSame( [ 'car, automobile', 'bike, bicycle' ], $filter['synonyms'] );
	}

	/**
	 * Load ElasticPress and point packages at a temporary directory.
	 *
	 * The test environment blocks HTTP requests, so the Elasticsearch version
	 * is set to the version the local stack runs. The uploads directory is
	 * remote storage here, so package files are written to a local directory.
	 *
	 * @return void
	 */
	protected function setUpElasticPress() {
		if ( ! defined( 'ELASTICSEARCH_HOST' ) ) {
			$this->markTestSkipped( 'Requires ELASTICSEARCH_HOST to be defined.' );
		}

		if ( ! class_exists( 'ElasticPress\\Indexables' ) ) {
			Enhanced_Search\load_elasticpress();
		}

		if ( ! class_exists( 'ElasticPress\\Indexables' ) || ! function_exists( 'ElasticPress\\register_indexable_posts' ) ) {
			$this->markTestSkipped( 'Requires ElasticPress to be loadable.' );
		}

		if ( ! \ElasticPress\Indexables::factory()->get( 'post' ) ) {
			\ElasticPress\register_indexable_posts();
		}

		add_filter( 'ep_elasticsearch_version', function () {
			return '7.10.2';
		} );

		$this->packages_dir = trailingslashit( get_temp_dir() ) . 'altis-es-packages-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->packages_dir );
		add_filter( 'altis.search.packages_dir', function () {
			return $this->packages_dir;
		} );
	}

	/**
	 * Save a package file the same way an upload does.
	 *
	 * @param string $slug Package slug.
	 * @param string $contents Package file contents.
	 * @return void
	 */
	protected function createPackage( string $slug, string $contents ) {
		$this->setUpElasticPress();

		$file = Packages\get_package_path( $slug );
		file_put_contents( $file, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_put_contents
		$this->slugs[] = $slug;

		$this->assertIsString( Packages\create_package( $slug, $file ) );
	}

	/**
	 * Build the post index mapping.
	 *
	 * @return array
	 */
	protected function getMapping() : array {
		$this->assertTrue( Enhanced_Search\should_inline_settings(), 'Precondition: inline settings are enabled.' );

		return Enhanced_Search\elasticpress_mapping( [], 'x-post-1' );
	}
}
