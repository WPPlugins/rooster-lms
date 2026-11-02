<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

if ( ! Loader::load_editor() ) {
	return;
}

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- the vendored interface's names.

final class EditorAjax implements \H5PEditorAjaxInterface {

	public function getLatestLibraryVersions() {
		$out = array();
		foreach ( Db::rows( 'SELECT hl4.id, hl4.name AS machine_name, hl4.title, hl4.major_version, hl4.minor_version, hl4.patch_version, hl4.restricted, hl4.has_icon FROM (SELECT hl2.name, hl2.major_version, MAX(hl2.minor_version) AS minor_version FROM (SELECT hl.name, MAX(hl.major_version) AS major_version FROM %i hl WHERE hl.runnable = 1 GROUP BY hl.name) hl1 JOIN %i hl2 ON hl1.name = hl2.name AND hl1.major_version = hl2.major_version GROUP BY hl2.name, hl2.major_version) hl3 JOIN %i hl4 ON hl3.name = hl4.name AND hl3.major_version = hl4.major_version AND hl3.minor_version = hl4.minor_version', Db::table( 'h5p_libraries' ), Db::table( 'h5p_libraries' ), Db::table( 'h5p_libraries' ) ) as $row ) {
			$out[] = (object) $row;
		}
		return $out;
	}

	public function getContentTypeCache( $machineName = null ) {
		if ( $machineName ) {
			$row = Db::row( 'SELECT id, is_recommended FROM %i WHERE machine_name = %s', Db::table( 'h5p_libraries_hub_cache' ), (string) $machineName );
			return null === $row ? null : (object) $row;
		}
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i', Db::table( 'h5p_libraries_hub_cache' ) ) as $row ) {
			$out[] = (object) $row;
		}
		return $out;
	}

	public function getAuthorsRecentlyUsedLibraries() {
		$user = get_current_user_id();
		if ( $user <= 0 ) {
			return array();
		}
		return array_map( 'strval', Db::col( 'SELECT l.name FROM %i c JOIN %i l ON l.id = c.library_id WHERE c.created_by = %d GROUP BY l.name ORDER BY MAX(c.created_at) DESC LIMIT 20', Db::table( 'h5p_contents' ), Db::table( 'h5p_libraries' ), $user ) );
	}

	public function validateEditorToken( $token ) {
		$token = is_string( $token ) ? sanitize_text_field( $token ) : '';
		if ( ! wp_verify_nonce( $token, Editor::NONCE_ACTION ) ) {
			return false;
		}
		return true;
	}

	public function getTranslations( $libraries, $language_code ) {
		$libraries = array_values( array_filter( array_map( 'strval', (array) $libraries ) ) );
		if ( array() === $libraries ) {
			return array();
		}
		$holders = implode( ',', array_fill( 0, count( $libraries ), '%s' ) );
		$out     = array();
		foreach ( Db::rows( "SELECT hll.translation, CONCAT(hl.name, ' ', hl.major_version, '.', hl.minor_version) AS lib FROM %i hl JOIN %i hll ON hll.library_id = hl.id WHERE hll.language_code = %s AND CONCAT(hl.name, ' ', hl.major_version, '.', hl.minor_version) IN (" . $holders . ')', Db::table( 'h5p_libraries' ), Db::table( 'h5p_libraries_languages' ), (string) $language_code, ...$libraries ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only, the libraries spread.
			$out[ (string) $row['lib'] ] = (string) $row['translation'];
		}
		return $out;
	}
}
