<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

if ( ! Loader::load_editor() ) {
	return;
}

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- the vendored interface's names.
// phpcs:disable WordPress.WP.AlternativeFunctions -- temporary files the engine owns.

final class EditorStorage implements \H5peditorStorage {

	public function getLanguage( $machineName, $majorVersion, $minorVersion, $language ) {
		return Db::value( 'SELECT hlt.translation FROM %i hlt JOIN %i hl ON hl.id = hlt.library_id WHERE hl.name = %s AND hl.major_version = %d AND hl.minor_version = %d AND hlt.language_code = %s', Db::table( 'h5p_libraries_languages' ), Db::table( 'h5p_libraries' ), (string) $machineName, (int) $majorVersion, (int) $minorVersion, (string) $language );
	}

	public function getAvailableLanguages( $machineName, $majorVersion, $minorVersion ) {
		$codes = array( 'en' );
		foreach ( Db::col( 'SELECT hll.language_code FROM %i hll JOIN %i hl ON hll.library_id = hl.id WHERE hl.name = %s AND hl.major_version = %d AND hl.minor_version = %d', Db::table( 'h5p_libraries_languages' ), Db::table( 'h5p_libraries' ), (string) $machineName, (int) $majorVersion, (int) $minorVersion ) as $code ) {
			if ( 'en' !== $code ) {
				$codes[] = (string) $code;
			}
		}
		return $codes;
	}

	public function keepFile( $fileId ) {
		Db::query( 'DELETE FROM %i WHERE path = %s', Db::table( 'h5p_tmpfiles' ), str_replace( '\\', '/', (string) $fileId ) );
	}

	public function getLibraries( $libraries = null ) {
		$super = current_user_can( Framework::CAP_LIBRARIES );
		if ( null !== $libraries ) {
			$out = array();
			foreach ( (array) $libraries as $library ) {
				$details = Db::row( "SELECT title, runnable, restricted, tutorial_url, metadata_settings FROM %i WHERE name = %s AND major_version = %d AND minor_version = %d AND semantics <> ''", Db::table( 'h5p_libraries' ), (string) $library->name, (int) $library->majorVersion, (int) $library->minorVersion );
				if ( null === $details ) {
					continue;
				}
				$library->tutorialUrl      = (string) $details['tutorial_url'];
				$library->title            = (string) $details['title'];
				$library->runnable         = (int) $details['runnable'];
				$library->restricted       = ! $super && '1' === (string) $details['restricted'];
				$library->metadataSettings = json_decode( (string) $details['metadata_settings'] );
				$out[]                     = $library;
			}
			return $out;
		}
		$out = array();
		foreach ( Db::rows( "SELECT name, title, major_version AS majorVersion, minor_version AS minorVersion, tutorial_url AS tutorialUrl, restricted, metadata_settings AS metadataSettings FROM %i WHERE runnable = 1 AND semantics <> '' ORDER BY title", Db::table( 'h5p_libraries' ) ) as $row ) {
			$library               = (object) $row;
			$library->majorVersion = (int) $library->majorVersion;
			$library->minorVersion = (int) $library->minorVersion;
			foreach ( $out as $existing ) {
				if ( $library->name === $existing->name ) {
					if ( ( $library->majorVersion === $existing->majorVersion && $library->minorVersion > $existing->minorVersion ) || $library->majorVersion > $existing->majorVersion ) {
						$existing->isOld = true;
					} else {
						$library->isOld = true;
					}
				}
			}
			$library->metadataSettings = json_decode( (string) $library->metadataSettings );
			$library->restricted       = ! $super && '1' === (string) $library->restricted;
			$out[]                     = $library;
		}
		return $out;
	}

	public function alterLibraryFiles( &$files, $libraries ) {
		do_action_ref_array( 'rooster_lms_h5p_alter_editor_assets', array( &$files, $libraries ) );
	}

	public static function saveFileTemporarily( $data, $move_file ) {
		$path = Runtime::framework()->getUploadedH5pPath();
		wp_mkdir_p( dirname( $path ) );
		if ( $move_file ) {
			if ( ! \RoosterLMS\Core\Files::move( (string) $data, $path ) ) {
				copy( (string) $data, $path );
			}
		} else {
			file_put_contents( $path, $data );
		}
		return (object) array(
			'dir'      => dirname( $path ),
			'fileName' => basename( $path ),
		);
	}

	public static function markFileForCleanupRaw( $path ) {
		Db::query( 'INSERT INTO %i (path, created_at) VALUES (%s, %s)', Db::table( 'h5p_tmpfiles' ), str_replace( '\\', '/', (string) $path ), \RoosterLMS\Data\Transaction::now() );
	}

	public static function markFileForCleanup( $file, $content_id = null ) {
		$path = Paths::dir() . ( empty( $content_id ) ? '/editor' : '/content/' . (int) $content_id ) . '/' . $file->getType() . 's/' . $file->getName();
		self::markFileForCleanupRaw( $path );
		delete_transient( 'dirsize_cache' );
	}

	public static function removeTemporarilySavedFiles( $filePath ) {
		if ( is_dir( $filePath ) ) {
			\H5PCore::deleteFileTree( $filePath );
		} elseif ( is_file( $filePath ) ) {
			wp_delete_file( $filePath );
		}
	}
}
