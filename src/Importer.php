<?php
/**
 * Importer
 *
 * @package     SugarCommerce\Importers
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Importers;

use SugarCommerce\Importers\Utils\Runtime;
use SugarCommerce\Plugin\Assets;
use SugarCommerce\StatusBadge\StatusBadge;
use SugarCommerce\Text\Text;

/**
 * One import screen, and the operations on it.
 *
 * The page itself is thin: a menu entry, a set of tabs, and a list of things
 * that can be imported. Everything that matters happens per operation, and
 * everything that is hard happens per row.
 *
 * @since 1.0.0
 */
final class Importer {

	/**
	 * Its identifier.
	 *
	 * @var string
	 */
	private string $id;

	/**
	 * Its configuration.
	 *
	 * @var array<string, mixed>
	 */
	private array $config;

	/**
	 * Its operations, by key.
	 *
	 * @var array<string, Operation>
	 */
	private array $operations = [];

	/**
	 * The screen hook its page was registered under.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * An import screen under an identifier, its configuration over the
	 * defaults.
	 *
	 * @param string               $id     Its identifier.
	 * @param array<string, mixed> $config Its configuration.
	 * @since 1.0.0
	 */
	public function __construct( string $id, array $config ) {
		$this->id     = sanitize_key( $id );
		$this->config = array_merge(
			[
				'page_title'  => __( 'Import', 'sugarcommerce' ),
				'menu_title'  => __( 'Import', 'sugarcommerce' ),
				'menu_slug'   => '',
				'parent_slug' => 'tools.php',
				'capability'  => 'manage_options',
				'icon'        => 'dashicons-upload',
				'position'    => null,
				'description' => '',
				'tabs'        => [],
				'operations'  => [],
			],
			$config
		);

		if ( '' === (string) $this->config['menu_slug'] ) {
			$this->config['menu_slug'] = $this->id;
		}

		foreach ( (array) $this->config['operations'] as $key => $operation ) {
			$this->operations[ sanitize_key( (string) $key ) ] = new Operation( (string) $key, (array) $operation );
		}

		$this->config['tabs'] = $this->normalize_tabs( (array) $this->config['tabs'] );
	}

	/**
	 * Work out the tabs.
	 *
	 * A screen with one group of operations does not need tabs and does not
	 * get them. A screen whose operations name tabs that were never declared
	 * gets those, in the order they were first mentioned, rather than losing
	 * the operations.
	 *
	 * @param array<string, mixed> $declared What the configuration said.
	 *
	 * @return array<string, array<string, string>>
	 * @since 1.0.0
	 */
	private function normalize_tabs( array $declared ): array {
		$tabs = [];

		foreach ( $declared as $key => $tab ) {
			$tabs[ sanitize_key( (string) $key ) ] = is_array( $tab )
				? array_merge( [
					'label' => Text::humanize( (string) $key ),
					'icon' => '',
				], $tab )
				: [
					'label' => (string) $tab,
					'icon' => '',
				];
		}

		foreach ( $this->operations as $operation ) {
			$named = sanitize_key( (string) $operation->get( 'tab', '' ) );

			if ( '' !== $named && ! isset( $tabs[ $named ] ) ) {
				$tabs[ $named ] = [
					'label' => Text::humanize( $named ),
					'icon' => '',
				];
			}
		}

		return $tabs;
	}

	/**
	 * Its identifier.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * One configuration value.
	 *
	 * @param string $key      The key.
	 * @param mixed  $fallback Returned when it is not set.
	 *
	 * @return mixed
	 * @since 1.0.0
	 */
	public function get( string $key, mixed $fallback = null ): mixed {
		return $this->config[ $key ] ?? $fallback;
	}

	/**
	 * Its page slug.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function slug(): string {
		return (string) $this->config['menu_slug'];
	}

	/**
	 * Its tabs.
	 *
	 * @return array<string, array<string, string>>
	 * @since 1.0.0
	 */
	public function tabs(): array {
		return (array) $this->config['tabs'];
	}

	/**
	 * Its operations, or the ones on one tab.
	 *
	 * @param string $tab A tab, or empty for all of them.
	 *
	 * @return array<string, Operation>
	 * @since 1.0.0
	 */
	public function operations( string $tab = '' ): array {
		if ( '' === $tab ) {
			return $this->operations;
		}

		return array_filter(
			$this->operations,
			static fn( Operation $operation ): bool => sanitize_key( (string) $operation->get( 'tab', '' ) ) === $tab
		);
	}

	/**
	 * One operation.
	 *
	 * @param string $key Its key.
	 *
	 * @return Operation|null
	 * @since 1.0.0
	 */
	public function operation( string $key ): ?Operation {
		return $this->operations[ sanitize_key( $key ) ] ?? null;
	}

	/**
	 * The tab being looked at.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function current_tab(): string {
		$tabs = array_keys( $this->tabs() );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which tab to show, not acting on it.
		$asked = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		return in_array( $asked, $tabs, true ) ? $asked : (string) ( $tabs[0] ?? '' );
	}

	/**
	 * Whether this user may use the screen.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function is_permitted(): bool {
		return current_user_can( (string) $this->config['capability'] );
	}

	/**
	 * Whether the request is on this screen.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function is_current(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which page is being viewed.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		return $page === $this->slug();
	}

	/**
	 * The screen's URL.
	 *
	 * @param string $tab A tab to open it on.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function url( string $tab = '' ): string {
		global $_parent_pages;

		$slug   = $this->slug();
		$parent = (string) ( $_parent_pages[ $slug ] ?? $this->config['parent_slug'] );

		// Core's own rule, from menu_page_url(): a page whose parent is
		// itself a plugin page is reached through admin.php, because the
		// parent has no file of its own. Built rather than borrowed, because
		// menu_page_url() escapes what it returns for display.
		$base = ( '' === $parent || isset( $_parent_pages[ $parent ] ) ) ? 'admin.php' : $parent;

		$args = [ 'page' => $slug ];

		if ( '' !== $tab ) {
			$args['tab'] = $tab;
		}

		return admin_url( add_query_arg( $args, $base ) );
	}

	/**
	 * Put the screen on the menu.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function register_menu(): void {
		$render = fn() => ( new Screen( $this ) )->render();

		$this->hook = (string) (
			'' === (string) $this->config['parent_slug']
				? add_menu_page(
					(string) $this->config['page_title'],
					(string) $this->config['menu_title'],
					(string) $this->config['capability'],
					$this->slug(),
					$render,
					(string) $this->config['icon'],
					$this->config['position']
				)
				: add_submenu_page(
					(string) $this->config['parent_slug'],
					(string) $this->config['page_title'],
					(string) $this->config['menu_title'],
					(string) $this->config['capability'],
					$this->slug(),
					$render
				)
		);
	}

	/**
	 * The screen hook the page was registered under.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function hook(): string {
		return $this->hook;
	}

	/**
	 * Load what the screen needs.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function enqueue(): void {
		// The required and optional badges. Loaded here rather than when the
		// first one is drawn, which is after the head has been printed.
		( new StatusBadge() )->enqueue();

		Assets::enqueue_style( Runtime::handle(), __FILE__, 'css/importers.css', [ StatusBadge::handle() ] );

		// Built from assets/js into assets/build, in the footer. Its manifest
		// names what it imports -- wp-api-fetch, which renews a nonce that
		// ran out while the screen was open, wp-dom-ready and wp-i18n -- and
		// the helper puts its words ("Imported 40 of 120 rows") in the
		// library's text domain, like the screen around them.
		Assets::enqueue_built_script( Runtime::handle(), __FILE__, 'importers' );
	}
}
