<?php
/**
 * Where an uploaded file is kept, under what name, and for how long.
 *
 * @package SugarCommerce\Importers
 */

declare( strict_types=1 );

namespace SugarCommerce\Importers\Tests;

use PHPUnit\Framework\TestCase;
use SugarCommerce\Importers\Csv\Upload;
use SugarCommerce\Importers\Importers;
use SugarCommerce\Importers\Rest\Controller;
use SugarCommerce\Importers\Utils\Runtime;
use SugarCommerce\Storage\Folders\Folders;
use SugarCommerce\Text\CsvReader;
use WP_REST_Request;

/**
 * A random name unrelated to the UUID, in a folder storage guards and knows
 * about, gone once imported or after a day.
 */
final class UploadTest extends TestCase {

	/**
	 * Start clean.
	 */
	protected function setUp(): void {
		ri_reset_globals();
		CsvReader::forget();
	}

	/**
	 * Leave nothing behind.
	 */
	protected function tearDown(): void {
		CsvReader::forget();
		ri_reset_globals();
	}

	/**
	 * A file arrives in the form field, as PHP leaves it.
	 *
	 * @param string $contents The CSV.
	 *
	 * @return array<string, mixed> What was stored about it.
	 */
	private function receive( string $contents = "Code,Name\nA1,First\nA2,Second\n" ): array {
		$tmp = (string) tempnam( sys_get_temp_dir(), 'scupload' );

		file_put_contents( $tmp, $contents );

		$_FILES['import_file'] = [
			'name'     => 'customers.csv',
			'tmp_name' => $tmp,
			'error'    => UPLOAD_ERR_OK,
			'size'     => strlen( $contents ),
		];

		$stored = Upload::receive( 'myplugin' );

		$this->assertIsArray( $stored );

		return $stored;
	}

	/**
	 * The file on disk has a random name of its own: not the UUID, not the
	 * name it was uploaded with.
	 */
	public function test_the_file_is_named_at_random_not_by_uuid(): void {
		$stored = $this->receive();
		$file   = basename( (string) $stored['path'], '.csv' );

		$this->assertMatchesRegularExpression( Upload::NAME, $file );
		$this->assertStringNotContainsString( (string) $stored['uuid'], (string) $stored['path'] );
		$this->assertStringNotContainsString( substr( (string) $stored['uuid'], 0, 8 ), $file );
		$this->assertSame( Upload::folder()->path() . '/' . $file . '.csv', $stored['path'], 'One flat folder.' );
		$this->assertFileExists( (string) $stored['path'] );

		$other = $this->receive();

		$this->assertNotSame( $stored['path'], $other['path'] );
	}

	/**
	 * Only the transient ties the UUID to the file, and the REST answer
	 * gives neither the path nor the stored name.
	 */
	public function test_only_the_site_knows_which_file_is_which(): void {
		$_FILES['import_file'] = [
			'name'     => 'customers.csv',
			'tmp_name' => (string) tempnam( sys_get_temp_dir(), 'scupload' ),
			'error'    => UPLOAD_ERR_OK,
		];

		file_put_contents( $_FILES['import_file']['tmp_name'], "Code,Name\nA1,First\n" );

		$answer = Controller::upload( new WP_REST_Request( [ 'page' => 'myplugin' ] ) )->get_data();
		$stored = Upload::find( (string) $answer['uuid'] );

		$this->assertNotNull( $stored );
		$this->assertArrayNotHasKey( 'path', $answer );
		$this->assertStringNotContainsString( basename( (string) $stored['path'], '.csv' ), (string) json_encode( $answer ) );
		$this->assertSame( $stored, $GLOBALS['ri_transients'][ Runtime::key( 'file_' . $answer['uuid'] ) ] );
	}

	/**
	 * The folder is registered with storage as soon as a screen is, and has
	 * its .htaccess and index.php once a file arrives.
	 */
	public function test_the_folder_is_registered_and_guarded(): void {
		$this->assertNull( Folders::get( Runtime::key() ) );

		Importers::register( 'myplugin', [ 'operations' => [ 'products' => [ 'fields' => [ 'sku' => 'Code' ] ] ] ] );

		$folder = Folders::get( Runtime::key() );

		$this->assertNotNull( $folder, 'Registered as the first screen is.' );
		$this->assertArrayHasKey( Runtime::key(), Folders::all() );
		$this->assertTrue( $folder->get( 'auto_protect' ) );
		$this->assertFalse( $folder->get( 'dated' ) );

		$this->receive();

		$this->assertFileExists( $folder->path() . '/.htaccess' );
		$this->assertFileExists( $folder->path() . '/index.php' );
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( $folder->path() . '/.htaccess' ) );
	}

	/**
	 * Without being told, the folder is the build's own, directly under
	 * uploads.
	 */
	public function test_the_folder_is_the_builds_own_by_default(): void {
		$this->assertSame( Runtime::key(), Upload::folder()->relative() );
	}

	/**
	 * A plugin puts the folder under its own root, inside the folder that
	 * guards it, and a file arrives there.
	 */
	public function test_a_plugin_says_where_the_folder_is(): void {
		Folders::register(
			'shop_private',
			[
				'path'  => 'shop/private',
				'dated' => false,
			]
		);

		$folder = Upload::locate( 'shop/private', 'imports', [ 'within' => 'shop_private' ] );

		$this->assertSame( 'shop/private/imports', $folder->relative() );
		$this->assertSame( $folder, Folders::get( Runtime::key() ) );
		$this->assertSame( 'shop_private', $folder->parent()?->id() );

		$stored = $this->receive();

		$this->assertStringStartsWith( $folder->path() . '/', (string) $stored['path'] );
		$this->assertFileExists( $folder->path() . '/index.php' );
		$this->assertFileDoesNotExist( $folder->path() . '/.htaccess', 'The root refuses for it.' );
		$this->assertFileExists( dirname( $folder->path() ) . '/.htaccess' );
	}

	/**
	 * Throwing it away removes the file and the transient.
	public function test_discarding_removes_the_file(): void {
		$stored = $this->receive();

		$this->assertTrue( Upload::discard( (string) $stored['uuid'] ) );
		$this->assertFileDoesNotExist( (string) $stored['path'] );
		$this->assertNull( Upload::find( (string) $stored['uuid'] ) );
	}

	/**
	 * A file nobody imported goes after a day, and the guard files stay.
	 */
	public function test_a_file_nobody_imported_goes_after_a_day(): void {
		$stored = $this->receive();
		$now    = time();

		$this->assertSame( 0, Upload::sweep_at( $now + DAY_IN_SECONDS - 60 ) );
		$this->assertFileExists( (string) $stored['path'] );

		$this->assertSame( 1, Upload::sweep_at( $now + DAY_IN_SECONDS + 60 ) );
		$this->assertFileDoesNotExist( (string) $stored['path'] );
		$this->assertFileExists( Upload::folder()->path() . '/index.php' );
	}

	/**
	 * Once the import has finished, the file is deleted; a check leaves it
	 * for the import that follows.
	 */
	public function test_the_file_is_deleted_once_imported(): void {
		Importers::register(
			'myplugin',
			[
				'operations' => [
					'products' => [
						'fields'           => [
							'sku'  => [
								'label'    => 'Code',
								'required' => true,
							],
							'name' => 'Name',
						],
						'process_callback' => static fn(): string => 'created',
					],
				],
			]
		);

		$stored = $this->receive();
		$ask    = static fn( bool $commit ): array => (array) Controller::run(
			new WP_REST_Request(
				[
					'page'      => 'myplugin',
					'operation' => 'products',
					'uuid'      => $stored['uuid'],
					'mapping'   => [
						'sku'  => 'Code',
						'name' => 'Name',
					],
					'offset'    => 0,
					'commit'    => $commit,
				]
			)
		)->get_data();

		$this->assertTrue( $ask( false )['finished'] );
		$this->assertFileExists( (string) $stored['path'], 'A check leaves the file.' );

		$this->assertTrue( $ask( true )['finished'] );
		$this->assertFileDoesNotExist( (string) $stored['path'], 'An import deletes it.' );
		$this->assertNull( Upload::find( (string) $stored['uuid'] ) );
	}
}
