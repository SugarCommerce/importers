<?php
/**
 * move_uploaded_file() for Upload, in its own namespace.
 *
 * PHP refuses to move a file it did not receive in this request, and a test
 * has no request. Upload calls the function unqualified, so this one, in
 * Upload's namespace, is found before the global one, and moves any file.
 *
 * @package SugarCommerce\Importers
 */

declare( strict_types=1 );

namespace SugarCommerce\Importers\Csv;

/**
 * Move a file, as if it had been uploaded.
 *
 * @param string $from Where it is.
 * @param string $to   Where it goes.
 *
 * @return bool
 */
function move_uploaded_file( string $from, string $to ): bool {
	return rename( $from, $to );
}
