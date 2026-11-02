<?php

namespace RoosterLMS\H5P;

defined( 'ABSPATH' ) || exit;

if ( ! Loader::load_core() ) {
	return;
}

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- the vendored core's names.

final class EngineCore extends \H5PCore {

	private array $ids = array();

	public function getLibraryId( $library, $libString = null ) {
		if ( ! $libString ) {
			$libString = self::libraryToString( $library );
		}
		if ( ! array_key_exists( $libString, $this->ids ) ) {
			$id                      = $this->h5pF->getLibraryId( $library['machineName'] ?? $library['name'], $library['majorVersion'], $library['minorVersion'] );
			$this->ids[ $libString ] = false === $id ? false : (int) $id;
		}
		return $this->ids[ $libString ];
	}

	public function forget_ids(): void {
		$this->ids = array();
	}
}
