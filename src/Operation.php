<?php
/**
 * Operation
 *
 * @package     SugarCommerce\Importers
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Importers;

use SugarCommerce\Importers\Csv\Sample;
use SugarCommerce\Importers\Row\Pipeline;
use SugarCommerce\Text\Text;
use WP_Error;

/**
 * One thing an import screen can import.
 *
 * A screen usually has several — products, customers, orders — and they share
 * nothing but the page they sit on. Each declares its columns and one
 * callback that is handed a finished row.
 *
 * That callback is the whole contract. Everything before it is this library's
 * problem: reading the file, mapping the columns, coercing the strings,
 * checking the rules, turning "Widgets" into a term id. What arrives is a
 * row where every value is what its column said it would be.
 *
 * @since 1.0.0
 */
final class Operation {

	/**
	 * Its key.
	 *
	 * @var string
	 */
	private string $key;

	/**
	 * Its configuration.
	 *
	 * @var array<string, mixed>
	 */
	private array $config;

	/**
	 * One kind of import on the screen, its configuration over the
	 * defaults.
	 *
	 * @param string               $key    Its key.
	 * @param array<string, mixed> $config Its configuration.
	 * @since 1.0.0
	 */
	public function __construct( string $key, array $config ) {
		$this->key    = sanitize_key( $key );
		$this->config = array_merge(
			[
				'title'             => Text::humanize( $this->key ),
				'description'       => '',
				// Empty for the default: Heroicons' arrow-up-tray, or the
				// upload Dashicon without sugarcommerce/fields to draw it.
				'icon'              => '',
				'tab'               => '',
				'fields'            => [],

				// A hundred rows a request. Small enough that a slow callback
				// still answers before the server gives up, large enough that
				// a ten thousand row file is a hundred requests rather than
				// ten thousand.
				'batch_size'        => 100,

				// And at most this many seconds of rows a request, however
				// many that is, so slow rows end a batch early rather than
				// outlasting the server's time limit. 0 for no limit.
				'time_limit'        => 20,
				'separator'         => ',',

				// What to do with a row that has already been imported. The
				// callback decides; this is only what the screen offers.
				'process_callback'  => null,
				'validate_callback' => null,
				'before_import'     => null,
				'after_import'      => null,
			],
			$config
		);

		$this->config['fields'] = self::normalize_fields( (array) $this->config['fields'] );
	}

	/**
	 * Fill in what each field did not say.
	 *
	 * A field may be declared as just a label, because most of them are just
	 * a label:
	 *
	 *     'sku' => 'Product code',
	 *
	 * @param array<string, mixed> $fields The declarations.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.0.0
	 */
	private static function normalize_fields( array $fields ): array {
		$normalized = [];

		foreach ( $fields as $key => $field ) {
			$field = is_array( $field ) ? $field : [ 'label' => (string) $field ];

			$normalized[ (string) $key ] = array_merge(
				[
					'label'    => Text::humanize( (string) $key ),
					'type'     => 'string',
					'required' => false,
				],
				$field
			);
		}

		return $normalized;
	}

	/**
	 * Its key.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function key(): string {
		return $this->key;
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
	 * Its columns.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.0.0
	 */
	public function fields(): array {
		return (array) $this->config['fields'];
	}

	/**
	 * The columns that must be mapped to something.
	 *
	 * @return string[]
	 * @since 1.0.0
	 */
	public function required(): array {
		return array_keys( array_filter( $this->fields(), static fn( array $field ): bool => ! empty( $field['required'] ) ) );
	}

	/**
	 * How many rows to do at a time.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function batch_size(): int {
		return max( 1, min( 1000, (int) $this->config['batch_size'] ) );
	}

	/**
	 * Seconds of rows one request may spend, 0 for no limit.
	 *
	 * @return float
	 * @since 1.0.0
	 */
	public function time_limit(): float {
		return max( 0.0, (float) $this->config['time_limit'] );
	}

	/**
	 * A file showing what this expects.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function sample(): string {
		return Sample::of( $this->fields(), (string) $this->config['separator'] );
	}

	/**
	 * The name that file should be offered under.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function sample_filename(): string {
		return sprintf( '%s-sample.csv', $this->key );
	}

	/**
	 * Whether this operation can actually run.
	 *
	 * An operation with no callback imports nothing, and would otherwise
	 * report every row as skipped and finish looking successful.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function is_runnable(): bool {
		return is_callable( $this->config['process_callback'] );
	}

	/**
	 * Take one row as far as it goes.
	 *
	 * @param array<string, mixed> $row    The row, already mapped to field keys.
	 * @param bool                 $commit Whether to import it or only check it.
	 *
	 * @return string|WP_Error What happened to it: created, updated or skipped.
	 * @since 1.0.0
	 */
	public function row( array $row, bool $commit = true ): string|WP_Error {
		$values = Pipeline::row( $row, $this->fields(), $commit );

		if ( $values instanceof WP_Error ) {
			return $values;
		}

		if ( is_callable( $this->config['validate_callback'] ) ) {
			$checked = call_user_func( $this->config['validate_callback'], $values );

			if ( $checked instanceof WP_Error ) {
				return $checked;
			}

			if ( false === $checked ) {
				return new WP_Error( 'row_refused', __( 'This row was refused.', 'sugarcommerce' ) );
			}
		}

		// A dry run stops here, having done everything except the one thing
		// that writes.
		if ( ! $commit ) {
			return 'skipped';
		}

		if ( ! $this->is_runnable() ) {
			return new WP_Error(
				'no_callback',
				sprintf(
					/* translators: %s: the operation's title. */
					__( '%s has no process callback, so there is nothing for it to do with a row.', 'sugarcommerce' ),
					(string) $this->config['title']
				)
			);
		}

		$result = call_user_func( $this->config['process_callback'], $values );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		// Anything the callback does not recognise is counted as an import
		// that happened, because it did: the callback returned rather than
		// failing.
		return in_array( $result, [ 'created', 'updated', 'skipped' ], true ) ? (string) $result : 'created';
	}
}
