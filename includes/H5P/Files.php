<?php

namespace RoosterLMS\H5P;

defined( 'ABSPATH' ) || exit;

if ( ! Loader::load_core() ) {
	return;
}

final class Files extends \H5PDefaultStorage {

	public function __construct() {
		parent::__construct( Paths::dir(), null );
	}

	public function path(): string {
		return Paths::dir();
	}

	public function ready(): bool {
		return (bool) $this->hasWriteAccess();
	}

	public function library_dir( string $name, int $major, int $minor ): string {
		return Paths::dir( 'libraries' ) . '/' . Paths::library_folder( $name, $major, $minor );
	}

	public function remove_library_dir( string $name, int $major, int $minor ): void {
		$dir = $this->library_dir( $name, $major, $minor );
		if ( is_dir( $dir ) ) {
			\H5PCore::deleteFileTree( $dir );
		}
	}

	public function remove_content_dir( int $content_id ): void {
		$dir = Paths::dir( 'content' ) . '/' . $content_id;
		if ( is_dir( $dir ) ) {
			\H5PCore::deleteFileTree( $dir );
		}
	}
}
