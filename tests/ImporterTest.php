<?php
/**
 * Screen, operation and endpoint tests.
 *
 * @package SugarCommerce\Importers
 */

declare( strict_types=1 );

namespace SugarCommerce\Importers\Tests;

use SugarCommerce\Importers\Importer;
use SugarCommerce\Importers\Importers;
use SugarCommerce\Importers\Progress;
use SugarCommerce\Importers\Rest\Controller;
use SugarCommerce\Importers\Screen;
use SugarCommerce\StatusBadge\StatusBadge;
use SugarCommerce\Importers\Utils\Runtime;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_Error;
use WP_REST_Request;

/**
 * The screen around the row pipeline, and the endpoints it talks to.
 *
 * Two of these are about who is allowed to do what, and they are the reason
 * the endpoints exist rather than a form post: a UUID in a URL is not an
 * authorisation, and a screen's capability is not the same as an
 * administrator's.
 */
final class ImporterTest extends TestCase {

	/**
	 * Reset the stubbed globals and the registry.
	 */
	protected function setUp(): void {
		ri_reset_globals();
	}

	/**
	 * Register an import screen.
	 *
	 * @param array<string, mixed> $config Overrides.
	 *
	 * @return Importer
	 */
	private function importer( array $config = [] ): Importer {
		$importer = Importers::register(
			'myplugin',
			array_merge(
				[
					'operations' => [
						'products' => [
							'title'            => 'Products',
							'fields'           => [
								'sku'   => [ 'label' => 'Code', 'required' => true ],
								'name'  => 'Name',
								'price' => [ 'label' => 'Price', 'type' => 'number', 'minimum' => 0 ],
							],
							'process_callback' => static fn( array $row ): string => 'created',
						],
					],
				],
				$config
			)
		);

		$this->assertInstanceOf( Importer::class, $importer );

		return $importer;
	}

	/* ---------------------------------------------------------------------
	 * Registration
	 * ------------------------------------------------------------------ */

	/**
	 * A screen with nothing to import is not a screen.
	 */
	public function test_a_screen_with_no_operations_is_refused(): void {
		$this->assertNull( Importers::register( 'empty', [] ) );
		$this->assertNull( Importers::register( '', [ 'operations' => [ 'a' => [] ] ] ) );
	}

	/**
	 * Registering attaches the hooks the screen needs, once.
	 */
	public function test_registering_attaches_the_shared_hooks_once(): void {
		$this->importer();
		Importers::register( 'second', [ 'operations' => [ 'a' => [] ] ] );

		$this->assertCount( 1, $GLOBALS['ri_hooks']['admin_menu'] );
		$this->assertArrayHasKey( 'rest_api_init', $GLOBALS['ri_hooks'] );
	}

	/**
	 * A screen registered on `init` goes on the menu when `admin_menu` runs.
	 */
	public function test_a_screen_registered_early_waits_for_the_menu(): void {
		$importer = $this->importer();

		$this->assertSame( '', $importer->hook() );

		Importers::register_menus();

		$this->assertSame( 'tools_page_' . $importer->slug(), $importer->hook() );
	}

	/**
	 * A screen registered inside an `admin_menu` callback still gets its page.
	 *
	 * The shared menu callback is added at the priority already running, so
	 * WordPress would never call it this request.
	 */
	public function test_a_screen_registered_on_admin_menu_still_gets_its_page(): void {
		$GLOBALS['ri_doing'] = 'admin_menu';

		$importer = $this->importer();

		$this->assertSame( 'tools_page_' . $importer->slug(), $importer->hook() );
		$this->assertArrayHasKey( $importer->slug(), $GLOBALS['ri_menu'] );
	}

	/**
	 * A screen registered after `admin_menu` ran still gets its page, once.
	 */
	public function test_a_screen_registered_after_admin_menu_is_added_once(): void {
		$GLOBALS['ri_did'] = [ 'admin_menu' ];

		$importer = $this->importer();

		$GLOBALS['ri_menu'] = [];
		Importers::register_menus();

		$this->assertNotSame( '', $importer->hook() );
		$this->assertSame( [], $GLOBALS['ri_menu'] );
	}

	/**
	 * The getter and the URL helper are statics, so nothing this library
	 * declares can collide with WordPress core's get_importers() -- the
	 * global function it once declared fatally redeclared it -- and the
	 * library declares no global function at all.
	 */
	public function test_the_lookups_are_static_and_nothing_is_global(): void {
		$importer = $this->importer();

		$this->assertSame( $importer, Importers::get( 'myplugin' ) );
		$this->assertSame( $importer, Importers::get( 'MyPlugin' ) );
		$this->assertNull( Importers::get( 'nothing' ) );
		$this->assertSame( $importer->url(), Importers::url( 'myplugin' ) );
		$this->assertSame( $importer->url( 'people' ), Importers::url( 'myplugin', 'people' ) );
		$this->assertSame( '', Importers::url( 'nothing' ) );

		foreach ( [ 'get_importers', 'register_importers', 'get_registered_importers', 'get_registered_importers_url', 'unregister_importers' ] as $function ) {
			$this->assertFalse( function_exists( $function ), $function );
		}

		$this->assertTrue( Importers::unregister( 'myplugin' ) );
		$this->assertNull( Importers::get( 'myplugin' ) );
		$this->assertFalse( Importers::unregister( 'myplugin' ) );
	}

	/**
	 * Abandoned uploads are swept up on a schedule.
	 *
	 * The transient describing a file expires; the file does not. A year of
	 * imports nobody finished is a directory full of customer lists.
	 */
	public function test_abandoned_files_are_swept_up(): void {
		$this->importer();

		$this->assertArrayHasKey( Runtime::hook( 'sweep' ), $GLOBALS['ri_cron'] );
		$this->assertArrayHasKey( Runtime::hook( 'sweep' ), $GLOBALS['ri_hooks'] );
	}

	/**
	 * A field declared as just a label is a field.
	 */
	public function test_a_field_can_be_declared_as_just_a_label(): void {
		$fields = $this->importer()->operation( 'products' )->fields();

		$this->assertSame( 'Name', $fields['name']['label'] );
		$this->assertSame( 'string', $fields['name']['type'] );
		$this->assertFalse( $fields['name']['required'] );
	}

	/* ---------------------------------------------------------------------
	 * The endpoints
	 * ------------------------------------------------------------------ */

	/**
	 * The REST namespace is derived, not written down.
	 *
	 * Strauss renames classes and leaves string literals alone, so two
	 * plugins each carrying a prefixed copy would register the same route.
	 * register_route() appends handlers rather than replacing them and
	 * dispatch runs the first whose methods match — so one plugin's importer
	 * would answer the other's requests, under its own capability, writing
	 * rows through its own callback.
	 */
	public function test_the_rest_namespace_is_derived_from_the_namespace(): void {
		$this->assertSame( 'sugarcommerce-importers/v1', Runtime::rest_namespace() );

		Controller::register();

		foreach ( array_keys( $GLOBALS['ri_routes'] ) as $route ) {
			$this->assertStringStartsWith( Runtime::rest_namespace(), (string) $route );
		}

		// And that it is actually derived rather than being that string.
		// Unprefixed the two are identical, so asserting the value proves
		// nothing — this asks the rule what a prefixed build would produce.
		$this->assertSame( 'sugarcommerce-importers', Runtime::prefix_for( 'SugarCommerce\\Importers\\Utils' ) );
		$this->assertSame( 'myplugin-sugarcommerce-importers', Runtime::prefix_for( 'MyPlugin\\SugarCommerce\\Importers\\Utils' ) );
		$this->assertSame( 'edd-fraud-filter-sugarcommerce-importers', Runtime::prefix_for( 'EDD_Fraud_Filter\\SugarCommerce\\Importers\\Utils' ) );
	}

	/**
	 * A plugin of the family prefixes with a namespace that also starts
	 * "SugarCommerce", and its build is still its own.
	 */
	public function test_a_family_plugin_build_is_not_taken_for_the_library(): void {
		$playground = Runtime::prefix_for( 'SugarCommerce\\Playground\\Vendor\\SugarCommerce\\Importers\\Utils' );

		$this->assertSame( 'sugarcommerce-playground-vendor-sugarcommerce-importers', $playground );
		$this->assertNotSame(
			$playground,
			Runtime::prefix_for( 'SugarCommerce\\Kitchen\\Vendor\\SugarCommerce\\Importers\\Utils' ),
			'Two plugins of the family share a name.'
		);
		$this->assertSame( 'sugarcart-sugarcommerce-importers', Runtime::prefix_for( 'SugarCart\\Vendor\\SugarCommerce\\Importers\\Utils' ), 'A plugin outside the family keeps its name.' );
		$this->assertSame( 'sugarcommerce-importers', Runtime::prefix_for( '\\SugarCommerce\\Importers\\Utils\\' ) );
	}

	/**
	 * A request naming a screen nobody registered is refused.
	 *
	 * It used to fall back to manage_options, which answers for a screen this
	 * library has never heard of using a rule it made up.
	 */
	public function test_a_request_for_an_unregistered_screen_is_refused(): void {
		$this->importer();

		$refused = Controller::may( new WP_REST_Request( [ 'page' => 'somebody-elses' ] ) );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 404, $refused->get_error_data()['status'] );
	}

	/**
	 * The capability is the screen's own, not an assumed one.
	 */
	public function test_the_capability_is_the_screens_own(): void {
		$this->importer( [ 'capability' => 'manage_shop_settings' ] );

		$GLOBALS['ri_caps'] = [ 'manage_options' ];

		$this->assertInstanceOf( WP_Error::class, Controller::may( new WP_REST_Request( [ 'page' => 'myplugin' ] ) ) );

		$GLOBALS['ri_caps'] = [ 'manage_shop_settings' ];

		$this->assertTrue( Controller::may( new WP_REST_Request( [ 'page' => 'myplugin' ] ) ) );
	}

	/**
	 * Every route asks the same question before doing anything.
	 */
	public function test_every_route_is_behind_the_permission_check(): void {
		Controller::register();

		$this->assertNotEmpty( $GLOBALS['ri_routes'] );

		foreach ( $GLOBALS['ri_routes'] as $route => $args ) {
			foreach ( isset( $args['methods'] ) ? [ $args ] : $args as $handler ) {
				$this->assertSame(
					[ Controller::class, 'may' ],
					$handler['permission_callback'] ?? null,
					sprintf( '%s is not behind the permission check.', $route )
				);
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * The screen
	 * ------------------------------------------------------------------ */

	/**
	 * The page is registered under the parent it named.
	 */
	public function test_the_page_is_registered(): void {
		$this->importer();

		Importers::register_menus();

		$this->assertArrayHasKey( 'myplugin', $GLOBALS['ri_menu'] );
		$this->assertSame( 'tools.php', $GLOBALS['ri_menu']['myplugin']['parent_slug'] );
	}

	/**
	 * Its URL goes through that parent, not admin.php regardless.
	 */
	public function test_the_url_uses_the_parent_file(): void {
		$importer = $this->importer();

		Importers::register_menus();

		$this->assertSame( 'https://example.test/wp-admin/tools.php?page=myplugin', $importer->url() );
	}

	/**
	 * Somebody who may not import does not get the screen.
	 */
	public function test_the_screen_is_refused_without_the_capability(): void {
		$importer = $this->importer( [ 'capability' => 'manage_shop_settings' ] );

		$this->expectException( RuntimeException::class );

		$this->render( $importer );
	}

	/**
	 * The screen says what every column holds and whether it is needed.
	 *
	 * This is the only place somebody learns what to put in their file, so it
	 * is drawn from the declarations rather than written by hand — a
	 * description that does not match the rules is worse than none.
	 */
	public function test_the_screen_explains_the_columns(): void {
		$html = $this->render( $this->importer() );

		$this->assertStringContainsString( '<code>sku</code>', $html );
		$this->assertStringContainsString( 'Required', $html );
		$this->assertStringContainsString( 'A number', $html );
		$this->assertStringContainsString( 'Download Sample File', $html );

		// Needed or not is a badge, the family's, not a bare word: the
		// required code in the scheme's blue, the optional rest in grey.
		$this->assertMatchesRegularExpression( '#<tr data-field="sku"[^>]* data-required>.*?wp-status-badge--info">.*?Required</span></td></tr>#s', $html );
		$this->assertMatchesRegularExpression( '#<tr data-field="price"[^>]*>.*?wp-status-badge--default">.*?Optional</span></td></tr>#s', $html );
	}

	/**
	 * An operation with no callback says so, rather than looking successful.
	 *
	 * It would otherwise report every row as skipped and finish green.
	 */
	public function test_an_operation_with_no_callback_says_so(): void {
		Importers::unregister( 'myplugin' );

		$importer = $this->importer(
			[
				'operations' => [
					'products' => [ 'title' => 'Products', 'fields' => [ 'sku' => 'Code' ] ],
				],
			]
		);

		$html = $this->render( $importer );

		$this->assertStringContainsString( 'no process callback', $html );
		$this->assertStringContainsString( 'disabled', $html );
	}

	/**
	 * A tab declared without a label, or named only by an operation, is
	 * its key as words: `by_product` is "By product", not "By_product".
	 */
	public function test_a_tab_without_a_label_is_its_key_as_words(): void {
		$importer = $this->importer(
			[
				'tabs'       => [ 'by_product' => [ 'icon' => '' ] ],
				'operations' => [
					'products'  => [ 'tab' => 'by_product', 'fields' => [ 'sku' => 'Code' ], 'process_callback' => '__return_true' ],
					'customers' => [ 'tab' => 'mailing-list', 'fields' => [ 'email' => 'Email' ], 'process_callback' => '__return_true' ],
				],
			]
		);

		$this->assertSame( 'By product', $importer->tabs()['by_product']['label'] );
		$this->assertSame( 'Mailing list', $importer->tabs()['mailing-list']['label'] );
	}

	/**
	 * Tabs appear when there is more than one group, and not before.
	 */
	public function test_tabs_appear_only_when_there_is_more_than_one(): void {
		$this->assertStringNotContainsString( 'importers__tabs', $this->render( $this->importer() ) );

		Importers::unregister( 'myplugin' );

		// One tab is not a choice, so it is not a row of one pill.
		$this->assertStringNotContainsString( 'importers__tabs', $this->render( $this->importer( [ 'tabs' => [ 'catalogue' => 'Catalogue' ] ] ) ) );

		Importers::unregister( 'myplugin' );

		$importer = $this->importer(
			[
				'operations' => [
					'products'  => [ 'tab' => 'catalogue', 'fields' => [ 'sku' => 'Code' ], 'process_callback' => '__return_true' ],
					'customers' => [ 'tab' => 'people', 'fields' => [ 'email' => 'Email' ], 'process_callback' => '__return_true' ],
				],
			]
		);

		$html = $this->render( $importer );

		$this->assertStringContainsString( '<nav class="importers__tabs"', $html );
		$this->assertSame( 2, preg_match_all( '#<a [^>]*class="importers__tab[ "]#', $html ) );
		$this->assertSame( 1, substr_count( $html, 'aria-current="page"' ) );

		// One tab at a time, so the other's operation is not on the page.
		$this->assertStringContainsString( 'Products', $html );
		$this->assertStringNotContainsString( 'Customers', $html );
	}

	/**
	 * An operation naming a tab nobody declared still gets one.
	 *
	 * The alternative is an operation that is registered, has no tab to
	 * appear on, and silently never renders.
	 */
	public function test_an_undeclared_tab_is_created_rather_than_losing_the_operation(): void {
		Importers::unregister( 'myplugin' );

		$importer = $this->importer(
			[
				'operations' => [
					'products' => [ 'tab' => 'catalogue', 'fields' => [ 'sku' => 'Code' ], 'process_callback' => '__return_true' ],
				],
			]
		);

		$this->assertArrayHasKey( 'catalogue', $importer->tabs() );
		$this->assertCount( 1, $importer->operations( 'catalogue' ) );
	}

	/* ---------------------------------------------------------------------
	 * Rows and progress
	 * ------------------------------------------------------------------ */

	/**
	 * A row goes through the pipeline and then the callback.
	 */
	public function test_a_row_reaches_the_callback_already_typed(): void {
		$seen = null;

		Importers::unregister( 'myplugin' );

		$importer = $this->importer(
			[
				'operations' => [
					'products' => [
						'fields'           => [ 'price' => [ 'type' => 'number' ] ],
						'process_callback' => static function ( array $row ) use ( &$seen ): string {
							$seen = $row;

							return 'created';
						},
					],
				],
			]
		);

		$this->assertSame( 'created', $importer->operation( 'products' )->row( [ 'price' => '£9.99' ] ) );
		$this->assertSame( [ 'price' => 9.99 ], $seen );
	}

	/**
	 * A dry run does not reach the callback.
	 */
	public function test_a_dry_run_does_not_reach_the_callback(): void {
		$ran = 0;

		Importers::unregister( 'myplugin' );

		$importer = $this->importer(
			[
				'operations' => [
					'products' => [
						'fields'           => [ 'price' => [ 'type' => 'number' ] ],
						'process_callback' => static function () use ( &$ran ): string {
							++$ran;

							return 'created';
						},
					],
				],
			]
		);

		$this->assertSame( 'skipped', $importer->operation( 'products' )->row( [ 'price' => '1' ], false ) );
		$this->assertSame( 0, $ran );
	}

	/**
	 * The batch size is clamped to something a request can finish.
	 */
	public function test_the_batch_size_is_clamped(): void {
		Importers::unregister( 'myplugin' );

		$importer = $this->importer(
			[
				'operations' => [
					'products' => [ 'batch_size' => 100000, 'fields' => [ 'sku' => 'Code' ], 'process_callback' => '__return_true' ],
				],
			]
		);

		$this->assertSame( 1000, $importer->operation( 'products' )->batch_size() );
	}

	/**
	 * A sample file is offered, and it passes the operation's own rules.
	 *
	 * A sample that fails the import it is a sample of is worse than none.
	 */
	public function test_the_sample_file_would_import(): void {
		$operation = $this->importer()->operation( 'products' );

		$sample = $operation->sample();

		$this->assertStringStartsWith( "\xEF\xBB\xBF", $sample, 'Excel will read it in the wrong encoding.' );

		$path = (string) tempnam( sys_get_temp_dir(), 'ri' );

		file_put_contents( $path, $sample );

		$batch = ( new \SugarCommerce\Text\CsvReader( $path ) )->batch( 0, 1 );

		unlink( $path );

		$this->assertSame( array_keys( $operation->fields() ), array_keys( $batch['rows'][0] ) );
		$this->assertSame( 'created', $operation->row( $batch['rows'][0] ) );
	}

	/**
	 * Progress counts what happened, and stops keeping every message.
	 *
	 * A file that is wrong is usually wrong the same way in every row, and
	 * thirty thousand copies of one message is not a report — it is a way of
	 * making the browser stop responding.
	 */
	public function test_progress_keeps_a_hundred_messages_and_counts_the_rest(): void {
		$progress = new Progress( 'run' );

		$progress->begin( 500 );
		$progress->add( [ 'created', 'updated', 'skipped', null ] );

		$errors = [];

		for ( $row = 1; $row <= 250; $row++ ) {
			$errors[ $row ] = 'Price must be a number.';
		}

		$state = $progress->add( [], $errors );

		$this->assertSame( 4, $state['done'] );
		$this->assertSame( 1, $state['created'] );
		$this->assertSame( 1, $state['updated'] );
		$this->assertSame( 1, $state['skipped'] );
		$this->assertSame( 1, $state['failed'] );
		$this->assertCount( 100, $state['errors'] );
		$this->assertSame( 150, $state['truncated'] );
	}

	/**
	 * Render a screen and return the markup.
	 *
	 * @param Importer $importer The screen.
	 *
	 * @return string
	 */
	private function render( Importer $importer ): string {
		ob_start();

		try {
			( new Screen( $importer ) )->render();
		} finally {
			// Cleaned here and returned below: returning from a finally
			// block discards whatever exception was in flight.
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * The screen's stylesheet and script are this package's own, served
	 * from wherever the package sits, by sugarcommerce/plugin's Assets. The
	 * badges' stylesheet comes first, because the screen's sits over it,
	 * the script is the build, in the footer, needing what its manifest
	 * names, and the script's words are in the library's text domain.
	 */
	public function test_the_screen_loads_the_packages_assets(): void {
		$this->importer()->enqueue();

		$handle = Runtime::handle();

		$this->assertStringStartsWith( 'https://example.test/wp-content/', $GLOBALS['ri_enqueued'][ $handle ]['style'] );
		$this->assertStringEndsWith( '/importers/assets/css/importers.css', $GLOBALS['ri_enqueued'][ $handle ]['style'] );
		$this->assertStringEndsWith( '/importers/assets/build/importers.js', $GLOBALS['ri_enqueued'][ $handle ]['script'] );
		$this->assertSame( [ 'wp-api-fetch', 'wp-dom-ready', 'wp-i18n' ], $GLOBALS['ri_enqueued'][ $handle ]['deps'] );
		$this->assertTrue( $GLOBALS['ri_enqueued'][ $handle ]['in_footer'] );
		$this->assertSame( [ StatusBadge::handle() ], $GLOBALS['ri_enqueued'][ $handle ]['style_deps'] );
		$this->assertStringEndsWith( '/status-badge/assets/css/status-badge.css', $GLOBALS['ri_enqueued'][ StatusBadge::handle() ]['style'] );
		$this->assertSame( 'sugarcommerce', $GLOBALS['ri_enqueued'][ $handle ]['domain'] );
	}
}
