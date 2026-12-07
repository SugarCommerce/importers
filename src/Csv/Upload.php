<?php
/**
 * Upload
 *
 * @package     SugarCommerce\Importers
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Importers\Csv;

use SugarCommerce\Importers\Utils\Runtime;
use SugarCommerce\Storage\Folders\Folder;
use SugarCommerce\Storage\Folders\Folders;
use SugarCommerce\Text\CsvReader;
use WP_Error;

/**
 * Taking a CSV file off somebody and putting it somewhere it can be read from.
 *
 * A file uploaded here is not a media library attachment and must not become
 * one: it holds a customer list or a price sheet, it is wanted for the length
 * of one import, and an attachment is a public URL and a row in the media
 * screen for ever.
 *
 * So it goes in a folder of its own under uploads, registered with
 * sugarcommerce/storage (its .htaccess, index files and nginx rules, and any
 * check a plugin makes of `Folders::all()`), under 32 random letters and
 * digits that have nothing to do with the UUID the screen and the REST
 * routes use. Only a transient on the site, which expires, says which file
 * is which UUID's -- so the UUID, seen in a request, leads nobody to the
 * file on a server that ignores .htaccess.
 *
 * What is stored about it — including who uploaded it — is the only thing
 * standing between one administrator's import and another's, so the
 * ownership check is not optional and not skippable. The file is deleted
 * when the import finishes, when the person starts again with another, or
 * by the daily clear-out a day after it arrived.
 *
 * @since 1.0.0
 */
final class Upload {

	/**
	 * Where the plugin wants the folder, and anything else it says of it.
	 *
	 * @var array<string, mixed>
	 */
	private static array $place = [];

	/**
	 * How long a file is kept.
	 */
	private const int LIFETIME = DAY_IN_SECONDS;

	/**
	 * What a stored file's name looks like, without `.csv`.
	 */
	public const string NAME = '/^[A-Za-z0-9]{32}$/';

	/**
	 * What a CSV file is allowed to look like from the inside.
	 *
	 * A CSV has no format of its own — it is a text file — so this is as
	 * tight as it can honestly be.
	 *
	 * @var string[]
	 */
	private const array TYPES = [
		'text/csv',
		'text/plain',
		'application/csv',
		'application/vnd.ms-excel',
		'text/comma-separated-values',
		'text/x-comma-separated-values',
	];

	/**
	 * Take a file.
	 *
	 * @param string $page  Which importer page it belongs to.
	 * @param string $field The form field it arrived in.
	 *
	 * @return array<string, mixed>|WP_Error What was stored about it.
	 * @since 1.0.0
	 */
	public static function receive( string $page, string $field = 'import_file' ): array|WP_Error {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the REST controller verified the request; every part of $_FILES that is used is sanitized or validated below, and tmp_name is PHP's own path rather than anything the client sent.
		$file = $_FILES[ $field ] ?? null;

		if ( ! is_array( $file ) || ! isset( $file['tmp_name'], $file['name'], $file['error'] ) ) {
			return new WP_Error( 'no_file', __( 'No file arrived.', 'sugarcommerce' ) );
		}

		if ( UPLOAD_ERR_OK !== (int) $file['error'] ) {
			return new WP_Error( 'upload_failed', self::why( (int) $file['error'] ) );
		}

		// The name is the reader's, not the filesystem's: what is written to
		// disk is a random name. This is only kept to show them which file
		// they picked.
		$name = sanitize_file_name( (string) $file['name'] );

		if ( 'csv' !== strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
			return new WP_Error( 'not_a_csv', __( 'The file needs a .csv extension.', 'sugarcommerce' ) );
		}

		$type = self::contents_look_like( (string) $file['tmp_name'] );

		if ( ! in_array( $type, self::TYPES, true ) ) {
			return new WP_Error(
				'not_a_csv',
				__( 'That is not a CSV file. It has the right name but something else inside it.', 'sugarcommerce' )
			);
		}

		$directory = self::directory();

		if ( $directory instanceof WP_Error ) {
			return $directory;
		}

		// Two names: the UUID the screen asks for it by, and the file's own,
		// which only the transient below ties to it.
		$uuid = wp_generate_uuid4();
		$path = trailingslashit( $directory ) . wp_generate_password( 32, false, false ) . '.csv';

		if ( ! move_uploaded_file( (string) $file['tmp_name'], $path ) ) {
			return new WP_Error( 'not_saved', __( 'The file could not be saved.', 'sugarcommerce' ) );
		}

		$reader  = new CsvReader( $path );
		$headers = $reader->headers();

		if ( $headers instanceof WP_Error ) {
			wp_delete_file( $path );

			return $headers;
		}

		$stored = [
			'uuid'    => $uuid,
			'name'    => $name,
			'path'    => $path,
			'size'    => (int) filesize( $path ),
			'rows'    => $reader->count(),
			'headers' => $headers,
			'page'    => $page,
			'user'    => get_current_user_id(),
			'at'      => time(),
		];

		set_transient( Runtime::key( 'file_' . $uuid ), $stored, self::LIFETIME );

		return $stored;
	}

	/**
	 * What is known about an uploaded file.
	 *
	 * Null when it has expired, been cleaned up, or belongs to somebody else.
	 * The last of those is why this exists rather than the caller reading the
	 * transient: a UUID in a URL is not an authorisation, and two people with
	 * the same capability are still two people.
	 *
	 * @param string $uuid The file.
	 *
	 * @return array<string, mixed>|null
	 * @since 1.0.0
	 */
	public static function find( string $uuid ): ?array {
		$stored = get_transient( Runtime::key( 'file_' . $uuid ) );

		if ( ! is_array( $stored ) || ! isset( $stored['path'] ) ) {
			return null;
		}

		if ( ! file_exists( (string) $stored['path'] ) ) {
			delete_transient( Runtime::key( 'file_' . $uuid ) );

			return null;
		}

		return (int) ( $stored['user'] ?? 0 ) === get_current_user_id() ? $stored : null;
	}

	/**
	 * Throw a file away.
	 *
	 * @param string $uuid The file.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public static function discard( string $uuid ): bool {
		$stored = self::find( $uuid );

		if ( null === $stored ) {
			return false;
		}

		CsvReader::forget( (string) $stored['path'] );
		wp_delete_file( (string) $stored['path'] );
		delete_transient( Runtime::key( 'file_' . $uuid ) );

		return true;
	}

	/**
	 * Remove what is left of imports nobody finished.
	 *
	 * The transient expires on its own; the file it described does not. A
	 * year of abandoned uploads is a directory of customer lists.
	 *
	 * @return int How many were removed.
	 * @since 1.0.0
	 */
	public static function sweep(): int {
		return self::sweep_at( time() );
	}

	/**
	 * Remove what is left of imports nobody finished, as of a moment.
	 *
	 * @param int $now The moment to judge by.
	 *
	 * @return int How many were removed.
	 * @since 1.0.0
	 */
	public static function sweep_at( int $now ): int {
		$base = self::folder()->path();

		if ( ! is_dir( $base ) ) {
			return 0;
		}

		$removed = 0;
		$cutoff  = $now - self::LIFETIME;

		foreach ( (array) glob( trailingslashit( $base ) . '*.csv' ) as $path ) {
			if ( (int) filemtime( (string) $path ) > $cutoff ) {
				continue;
			}

			CsvReader::forget( (string) $path );
			wp_delete_file( (string) $path );

			++$removed;
		}

		return $removed;
	}

	/**
	 * The folder, as sugarcommerce/storage keeps it.
	 *
	 * Registered with storage, so its guard files are written on
	 * `admin_init` with every other protected folder's, and a plugin that
	 * checks its folders (`Folders::all()`) checks this one too. One flat
	 * folder: a file lives a day, and the screen it belongs to is in the
	 * transient.
	 *
	 * @return Folder
	 * @since 1.0.0
	 */
	public static function folder(): Folder {
		$id     = Runtime::key();
		$config = array_merge(
			self::$place,
			[
				'auto_protect' => true,
				'dated'        => false,
			]
		);

		return Folders::get( $id ) ?? Folders::register( $id, $config ) ?? new Folder( $id, $config );
	}

	/**
	 * Put the folder where the plugin keeps its private files.
	 *
	 * Without this it is `uploads/{prefix}_sugarcommerce_importers/`, a
	 * folder of its own named for the build. A plugin that keeps its
	 * private folders under one guarded root says where, and which
	 * registered folder covers it:
	 *
	 *     Upload::locate( 'shop/private', 'imports', [ 'within' => 'shop_private' ] );
	 *     // uploads/shop/private/imports/
	 *
	 * Called before the first screen is registered, or again after: the
	 * folder is registered afresh where it is now said to be.
	 *
	 * @since 1.1.0
	 *
	 * @param string               $base   Where under uploads, as a path.
	 * @param string               $slug   The folder's own name in there.
	 * @param array<string, mixed> $config Anything else storage is told of
	 *                                     it, such as `within`.
	 *
	 * @return Folder
	 */
	public static function locate( string $base, string $slug = 'imports', array $config = [] ): Folder {
		self::$place = array_merge( $config, [ 'path' => trim( $base, '/' ) . '/' . trim( $slug, '/' ) ] );

		Folders::forget( Runtime::key() );

		return self::folder();
	}

	/**
	 * Where uploads go, made and guarded if they are not.
	 *
	 * Guarded here as well as on `admin_init`: a file arrives over REST,
	 * which does not run `admin_init`. A folder whose guard files cannot be
	 * written takes no file.
	 *
	 * @return string|WP_Error
	 * @since 1.0.0
	 */
	private static function directory(): string|WP_Error {
		$folder  = self::folder();
		$guarded = $folder->protect();

		if ( $guarded instanceof WP_Error ) {
			return new WP_Error( 'no_directory', __( 'The import folder could not be created and protected.', 'sugarcommerce' ) );
		}

		return $folder->path();
	}

	/**
	 * What the file's own bytes say it is.
	 *
	 * @param string $path The temporary file.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function contents_look_like( string $path ): string {
		if ( function_exists( 'finfo_open' ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );

			// Freed when it goes out of scope: finfo_close() is deprecated.
			if ( false !== $finfo ) {
				return (string) finfo_file( $finfo, $path );
			}
		}

		// No fileinfo extension. wp_check_filetype() only reads the name,
		// which the extension check has already covered, so this falls back
		// to trusting it rather than refusing every upload.
		return 'text/plain';
	}

	/**
	 * Why an upload failed, in words.
	 *
	 * @param int $code PHP's own code.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function why( int $code ): string {
		return match ( $code ) {
			UPLOAD_ERR_INI_SIZE,
			UPLOAD_ERR_FORM_SIZE => sprintf(
				/* translators: %s: the largest file size the server accepts. */
				__( 'The file is larger than this site accepts (%s).', 'sugarcommerce' ),
				size_format( wp_max_upload_size() )
			),
			UPLOAD_ERR_PARTIAL   => __( 'The file only partly arrived. Try again.', 'sugarcommerce' ),
			UPLOAD_ERR_NO_FILE   => __( 'No file was chosen.', 'sugarcommerce' ),
			UPLOAD_ERR_NO_TMP_DIR,
			UPLOAD_ERR_CANT_WRITE,
			UPLOAD_ERR_EXTENSION => __( 'The server could not accept the file. This is a problem with the site rather than the file.', 'sugarcommerce' ),
			default              => __( 'The upload failed.', 'sugarcommerce' ),
		};
	}
}
