<?php
namespace MARR\Rebuild\Filesystem;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Local, same-directory atomic moves for verified cover-font files.
 *
 * Core Direct::move normally falls back to copying a file after rename fails.
 * A partial copy is not an acceptable replacement for an intact font backup.
 * This dedicated instance forbids that fallback and does not select or change
 * the site's global filesystem transport.
 */
final class AtomicDirect extends \WP_Filesystem_Direct {
	public function move( $source, $destination, $overwrite = false ) {
		if ( $overwrite || ! is_string( $source ) || ! is_string( $destination ) || '' === $source || '' === $destination ) {
			return false;
		}
		clearstatcache( true, $source );
		clearstatcache( true, $destination );
		if ( is_link( $source ) || ! is_file( $source ) || is_link( $destination ) || file_exists( $destination ) ) {
			return false;
		}
		$directory = realpath( dirname( $source ) );
		if ( false === $directory || $directory !== realpath( dirname( $destination ) ) ) {
			return false;
		}
		return parent::move( $source, $destination, false );
	}

	/** A failed rename must leave the source intact, without a copy/delete path. */
	public function copy( $source, $destination, $overwrite = false, $mode = false ) {
		return false;
	}
}
