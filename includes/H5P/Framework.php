<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Core\Settings;
use RoosterLMS\CourseBuilder\Lessons\Kinds;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\I18n\Slug;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

if ( ! Loader::load_core() ) {
	return;
}

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- the vendored interface's method and parameter names, and the core's camelCase arrays and objects.

final class Framework implements \H5PFrameworkInterface {

	public const STATE_OPTION = 'rooster_lms_h5p_state';

	public const SOURCE_HUB     = 1;
	public const SOURCE_UPLOAD  = 2;
	public const SOURCE_IMPORT  = 3;
	public const SOURCE_BUNDLED = 4;
	public const SOURCE_SET     = 5;

	public const CAP_LIBRARIES = 'rooster_lms_manage_settings';

	private array $messages = array(
		'error' => array(),
		'info'  => array(),
	);

	private ?string $upload_dir = null;

	private ?string $upload_path = null;

	private int $source = self::SOURCE_UPLOAD;

	private ?Actor $actor = null;

	private string $lang = 'en';

	private array $counts = array(
		'installed' => 0,
		'updated'   => 0,
	);

	private bool $may_update = false;

	public function install_context( int $source, Actor $actor, string $lang = 'en' ): void {
		$this->source     = $source;
		$this->actor      = $actor;
		$this->lang       = $lang;
		$this->counts     = array(
			'installed' => 0,
			'updated'   => 0,
		);
		$this->may_update = $actor->is_trusted() || ( $actor->user_id > 0 && user_can( $actor->user_id, self::CAP_LIBRARIES ) );
		$this->messages   = array(
			'error' => array(),
			'info'  => array(),
		);
	}

	public function fresh_upload(): void {
		$this->upload_dir  = null;
		$this->upload_path = null;
	}

	public function counts(): array {
		return $this->counts;
	}

	public function errors(): array {
		$out = array();
		foreach ( (array) $this->getMessages( 'error' ) as $message ) {
			$out[] = (string) $message->message;
		}
		return $out;
	}

	public function infos(): array {
		return array_map( 'strval', (array) $this->getMessages( 'info' ) );
	}

	private function actor(): Actor {
		return $this->actor ?? Actor::system();
	}

	private static function tbl( string $short ): string {
		return Db::table( $short );
	}

	private static function now(): string {
		return \RoosterLMS\Data\Transaction::now();
	}

	private static function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	public function setErrorMessage( $message, $code = null ) {
		$this->messages['error'][] = (object) array(
			'code'    => $code,
			'message' => (string) $message,
		);
	}

	public function setInfoMessage( $message ) {
		$this->messages['info'][] = (string) $message;
	}

	public function getMessages( $type ) {
		if ( empty( $this->messages[ $type ] ) ) {
			return null;
		}
		$messages                = $this->messages[ $type ];
		$this->messages[ $type ] = array();
		return $messages;
	}

	public function t( $message, $replacements = array() ) {
		$map = array();
		foreach ( (array) $replacements as $key => $replacement ) {
			$key = (string) $key;
			if ( '' === $key ) {
				continue;
			}
			if ( '@' === $key[0] ) {
				$map[ $key ] = esc_html( (string) $replacement );
			} elseif ( '%' === $key[0] ) {
				$map[ $key ] = '<em>' . esc_html( (string) $replacement ) . '</em>';
			} else {
				$map[ $key ] = (string) $replacement;
			}
		}
		return array() === $map ? (string) $message : strtr( (string) $message, $map );
	}

	public function getPlatformInfo() {
		return array(
			'name'       => 'Rooster LMS',
			'version'    => ROOSTER_LMS_VERSION,
			'h5pVersion' => Loader::PLUGIN_VERSION,
		);
	}

	public function fetchExternalData( $url, $data = null, $blocking = true, $stream = null, $fullData = false, $headers = array(), $files = array(), $method = 'POST' ) {
		unset( $files );
		$options = array(
			'timeout'  => ! empty( $blocking ) ? 30 : 0.01,
			'blocking' => ! empty( $blocking ),
			'headers'  => (array) $headers,
		);
		if ( ! empty( $stream ) && is_string( $stream ) ) {
			$options['stream']   = true;
			$options['filename'] = $stream;
			wp_mkdir_p( dirname( $stream ) );
		}
		if ( null !== $data ) {
			$options['body']   = $data;
			$options['method'] = 'GET' === $method ? 'POST' : $method;
			$response          = wp_remote_post( $url, $options );
		} else {
			$response = ! empty( $options['stream'] ) ? wp_safe_remote_get( $url, $options ) : wp_remote_get( $url, $options );
		}
		if ( is_wp_error( $response ) ) {
			$this->setErrorMessage( $response->get_error_message(), 'failed-fetching-external-data' );
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( $fullData ) {
			return array(
				'status'  => $code,
				'data'    => $body,
				'headers' => wp_remote_retrieve_headers( $response ),
			);
		}
		if ( $code >= 200 && $code < 300 ) {
			return '' === $body ? true : $body;
		}
		return null;
	}

	public function setLibraryTutorialUrl( $machineName, $tutorialUrl ) {
		Db::query( 'UPDATE %i SET tutorial_url = %s WHERE name = %s', self::tbl( 'h5p_libraries' ), (string) $tutorialUrl, (string) $machineName );
	}

	public function getLibraryFileUrl( $libraryFolderName, $fileName ) {
		return Paths::url( 'libraries' ) . '/' . $libraryFolderName . '/' . $fileName;
	}

	public function getUploadedH5pFolderPath() {
		if ( null === $this->upload_dir ) {
			$this->upload_dir = Runtime::files()->getTmpPath();
		}
		return $this->upload_dir;
	}

	public function getUploadedH5pPath() {
		if ( null === $this->upload_path ) {
			$this->upload_path = $this->getUploadedH5pFolderPath() . '.h5p';
		}
		return $this->upload_path;
	}

	public function loadAddons() {
		return Db::rows( 'SELECT l1.id AS libraryId, l1.name AS machineName, l1.major_version AS majorVersion, l1.minor_version AS minorVersion, l1.patch_version AS patchVersion, l1.add_to AS addTo, l1.preloaded_js AS preloadedJs, l1.preloaded_css AS preloadedCss FROM %i l1 LEFT JOIN %i l2 ON l1.name = l2.name AND (l1.major_version < l2.major_version OR (l1.major_version = l2.major_version AND l1.minor_version < l2.minor_version)) WHERE l1.add_to IS NOT NULL AND l2.name IS NULL', self::tbl( 'h5p_libraries' ), self::tbl( 'h5p_libraries' ) );
	}

	public function getLibraryConfig( $libraries = null ) {
		unset( $libraries );
		return null;
	}

	public function loadLibraries() {
		$libraries = array();
		foreach ( Db::rows( 'SELECT id, name, title, major_version, minor_version, patch_version, runnable, restricted FROM %i ORDER BY title ASC, major_version ASC, minor_version ASC', self::tbl( 'h5p_libraries' ) ) as $row ) {
			$libraries[ $row['name'] ][] = (object) $row;
		}
		return $libraries;
	}

	public function getAdminUrl() {
		return admin_url( 'admin.php?page=rooster-lms-settings' );
	}

	public function getLibraryId( $machineName, $majorVersion = null, $minorVersion = null ) {
		$sql  = 'SELECT id FROM %i WHERE name = %s';
		$args = array( self::tbl( 'h5p_libraries' ), (string) $machineName );
		if ( null !== $majorVersion ) {
			$sql   .= ' AND major_version = %d';
			$args[] = (int) $majorVersion;
			if ( null !== $minorVersion ) {
				$sql   .= ' AND minor_version = %d';
				$args[] = (int) $minorVersion;
			}
		}
		$sql .= ' ORDER BY major_version DESC, minor_version DESC, patch_version DESC LIMIT 1';
		$id   = Db::value( $sql, ...$args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only.
		return null === $id ? false : (int) $id;
	}

	public function getWhitelist( $isLibrary, $defaultContentWhitelist, $defaultLibraryWhitelist ) {
		$whitelist = (string) $defaultContentWhitelist;
		if ( $isLibrary ) {
			$whitelist .= ' ' . $defaultLibraryWhitelist;
		}
		return $whitelist;
	}

	public function isPatchedLibrary( $library ) {
		return null !== Db::value( 'SELECT id FROM %i WHERE name = %s AND major_version = %d AND minor_version = %d AND patch_version < %d', self::tbl( 'h5p_libraries' ), (string) $library['machineName'], (int) $library['majorVersion'], (int) $library['minorVersion'], (int) $library['patchVersion'] );
	}

	public function isInDevMode() {
		return false;
	}

	public function mayUpdateLibraries() {
		return $this->may_update || current_user_can( self::CAP_LIBRARIES );
	}

	public function saveLibraryData( &$libraryData, $is_new = true ) {
		$new = (bool) $is_new;
		$preloaded_js  = self::paths_to_csv( $libraryData, 'preloadedJs' );
		$preloaded_css = self::paths_to_csv( $libraryData, 'preloadedCss' );
		$drop_css      = '';
		if ( isset( $libraryData['dropLibraryCss'] ) ) {
			$drop_css = implode( ', ', array_map( static fn( array $lib ): string => (string) $lib['machineName'], (array) $libraryData['dropLibraryCss'] ) );
		}
		$embed_types = isset( $libraryData['embedTypes'] ) ? implode( ', ', (array) $libraryData['embedTypes'] ) : '';
		$semantics   = isset( $libraryData['semantics'] ) ? (string) $libraryData['semantics'] : '';
		$fullscreen  = (int) ( $libraryData['fullscreen'] ?? 0 );
		$has_icon    = ! empty( $libraryData['hasIcon'] ) ? 1 : 0;
		$metadata    = isset( $libraryData['metadataSettings'] ) && null !== $libraryData['metadataSettings'] ? (string) $libraryData['metadataSettings'] : '';
		$add_to      = isset( $libraryData['addTo'] ) ? Text::json( $libraryData['addTo'] ) : null;
		$now         = self::now();
		if ( $new ) {
			Db::query(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the values are spread from array_merge().
					'INSERT INTO %i (name, title, major_version, minor_version, patch_version, runnable, fullscreen, embed_types, preloaded_js, preloaded_css, drop_library_css, tutorial_url, semantics, has_icon, metadata_settings, add_to, source, installed_by, created_at, updated_at) VALUES (%s, %s, %d, %d, %d, %d, %d, %s, %s, %s, %s, %s, %s, %d, %s, NULLIF(%s, %s), %d, %d, %s, %s)',
					...array_merge(
						array( self::tbl( 'h5p_libraries' ), (string) $libraryData['machineName'], (string) $libraryData['title'], (int) $libraryData['majorVersion'], (int) $libraryData['minorVersion'], (int) $libraryData['patchVersion'], (int) $libraryData['runnable'], $fullscreen, $embed_types, $preloaded_js, $preloaded_css, $drop_css, '', $semantics, $has_icon, $metadata ),
						array( (string) $add_to, '' ),
						array( $this->source, $this->actor()->user_id, $now, $now )
					)

			);
			$libraryData['libraryId'] = Db::insert_id();
			++$this->counts['installed'];
		} else {
			Db::query(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the values are spread from array_merge().
					'UPDATE %i SET title = %s, patch_version = %d, runnable = %d, fullscreen = %d, embed_types = %s, preloaded_js = %s, preloaded_css = %s, drop_library_css = %s, semantics = %s, has_icon = %d, metadata_settings = %s, add_to = NULLIF(%s, %s), source = %d, installed_by = %d, updated_at = %s WHERE id = %d',
					...array_merge(
						array( self::tbl( 'h5p_libraries' ), (string) $libraryData['title'], (int) $libraryData['patchVersion'], (int) $libraryData['runnable'], $fullscreen, $embed_types, $preloaded_js, $preloaded_css, $drop_css, $semantics, $has_icon, $metadata ),
						array( (string) $add_to, '' ),
						array( $this->source, $this->actor()->user_id, $now, (int) $libraryData['libraryId'] )
					)

			);
			$this->deleteLibraryDependencies( (int) $libraryData['libraryId'] );
			++$this->counts['updated'];
		}
		( new EventWriter() )->record( new Event( $new ? Verb::H5P_LIBRARY_INSTALLED : Verb::H5P_LIBRARY_UPDATED, $this->actor(), 0, 0, 0, 0, 0, (float) (int) $libraryData['patchVersion'], (int) $libraryData['libraryId'] ) );
		Db::query( 'DELETE FROM %i WHERE library_id = %d', self::tbl( 'h5p_libraries_languages' ), (int) $libraryData['libraryId'] );
		if ( isset( $libraryData['language'] ) ) {
			foreach ( (array) $libraryData['language'] as $code => $translation ) {
				Db::query( 'INSERT INTO %i (library_id, language_code, translation) VALUES (%d, %s, %s)', self::tbl( 'h5p_libraries_languages' ), (int) $libraryData['libraryId'], (string) $code, is_string( $translation ) ? Text::rejson( $translation ) : Text::json( $translation ) );
			}
		}
		QuestionWidgets::forget();
	}

	private static function paths_to_csv( array $library, string $key ): string {
		if ( ! isset( $library[ $key ] ) ) {
			return '';
		}
		return implode( ', ', array_map( static fn( array $file ): string => (string) $file['path'], (array) $library[ $key ] ) );
	}

	public function deleteLibraryDependencies( $libraryId ) {
		Db::query( 'DELETE FROM %i WHERE library_id = %d', self::tbl( 'h5p_libraries_libraries' ), (int) $libraryId );
	}

	public function lockDependencyStorage() {}

	public function unlockDependencyStorage() {}

	public function deleteLibrary( $library ) {
		$row = is_object( $library ) ? get_object_vars( $library ) : ( is_array( $library ) ? $library : Db::row( 'SELECT id, name, major_version, minor_version FROM %i WHERE id = %d', self::tbl( 'h5p_libraries' ), (int) $library ) );
		if ( null === $row || empty( $row['id'] ) ) {
			return;
		}
		$id = (int) $row['id'];
		Runtime::files()->deleteCachedAssets( $this->deleteCachedAssets( $id ) );
		Db::query( 'DELETE FROM %i WHERE library_id = %d OR required_library_id = %d', self::tbl( 'h5p_libraries_libraries' ), $id, $id );
		Db::query( 'DELETE FROM %i WHERE library_id = %d', self::tbl( 'h5p_libraries_languages' ), $id );
		Db::query( 'DELETE FROM %i WHERE id = %d', self::tbl( 'h5p_libraries' ), $id );
		QuestionWidgets::forget();
		Runtime::files()->remove_library_dir( (string) $row['name'], (int) $row['major_version'], (int) $row['minor_version'] );
		( new EventWriter() )->record( new Event( Verb::H5P_LIBRARY_DELETED, $this->actor(), 0, 0, 0, 0, 0, null, $id ) );
	}

	public function saveLibraryDependencies( $libraryId, $dependencies, $dependency_type ) {
		foreach ( (array) $dependencies as $dependency ) {
			Db::query( 'INSERT INTO %i (library_id, required_library_id, dependency_type) SELECT %d, hl.id, %s FROM %i hl WHERE name = %s AND major_version = %d AND minor_version = %d ON DUPLICATE KEY UPDATE dependency_type = %s', self::tbl( 'h5p_libraries_libraries' ), (int) $libraryId, (string) $dependency_type, self::tbl( 'h5p_libraries' ), (string) $dependency['machineName'], (int) $dependency['majorVersion'], (int) $dependency['minorVersion'], (string) $dependency_type );
		}
		QuestionWidgets::forget();
	}

	public function getLibraryUsage( $libraryId, $skipContent = false ) {
		return array(
			'content'   => $skipContent ? -1 : (int) Db::value( 'SELECT COUNT(DISTINCT c.id) FROM %i l JOIN %i cl ON l.id = cl.library_id JOIN %i c ON cl.content_id = c.id WHERE l.id = %d', self::tbl( 'h5p_libraries' ), self::tbl( 'h5p_contents_libraries' ), self::tbl( 'h5p_contents' ), (int) $libraryId ),
			'libraries' => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE required_library_id = %d', self::tbl( 'h5p_libraries_libraries' ), (int) $libraryId ),
		);
	}

	public function loadLibrary( $machineName, $majorVersion, $minorVersion ) {
		$library = Db::row( 'SELECT id AS libraryId, name AS machineName, title, major_version AS majorVersion, minor_version AS minorVersion, patch_version AS patchVersion, embed_types AS embedTypes, preloaded_js AS preloadedJs, preloaded_css AS preloadedCss, drop_library_css AS dropLibraryCss, fullscreen, runnable, semantics, has_icon AS hasIcon FROM %i WHERE name = %s AND major_version = %d AND minor_version = %d', self::tbl( 'h5p_libraries' ), (string) $machineName, (int) $majorVersion, (int) $minorVersion );
		if ( null === $library ) {
			return null;
		}
		foreach ( array( 'libraryId', 'majorVersion', 'minorVersion', 'patchVersion', 'fullscreen', 'runnable', 'hasIcon' ) as $int ) {
			$library[ $int ] = (int) $library[ $int ];
		}
		foreach ( Db::rows( 'SELECT hl.name AS machineName, hl.major_version AS majorVersion, hl.minor_version AS minorVersion, hll.dependency_type AS dependencyType FROM %i hll JOIN %i hl ON hll.required_library_id = hl.id WHERE hll.library_id = %d', self::tbl( 'h5p_libraries_libraries' ), self::tbl( 'h5p_libraries' ), $library['libraryId'] ) as $dependency ) {
			$library[ $dependency['dependencyType'] . 'Dependencies' ][] = array(
				'machineName'  => (string) $dependency['machineName'],
				'majorVersion' => (int) $dependency['majorVersion'],
				'minorVersion' => (int) $dependency['minorVersion'],
			);
		}
		return $library;
	}

	public function loadLibrarySemantics( $machineName, $majorVersion, $minorVersion ) {
		return Db::value( 'SELECT semantics FROM %i WHERE name = %s AND major_version = %d AND minor_version = %d', self::tbl( 'h5p_libraries' ), (string) $machineName, (int) $majorVersion, (int) $minorVersion );
	}

	public function alterLibrarySemantics( &$semantics, $machineName, $majorVersion, $minorVersion ) {
		do_action_ref_array( 'rooster_lms_h5p_alter_library_semantics', array( &$semantics, $machineName, $majorVersion, $minorVersion ) );
	}

	public function libraryHasUpgrade( $library ) {
		return null !== Db::value( 'SELECT id FROM %i WHERE name = %s AND (major_version > %d OR (major_version = %d AND minor_version > %d)) LIMIT 1', self::tbl( 'h5p_libraries' ), (string) $library['machineName'], (int) $library['majorVersion'], (int) $library['majorVersion'], (int) $library['minorVersion'] );
	}

	public function insertContent( $content, $contentMainId = null ) {
		return $this->updateContent( $content, $contentMainId );
	}

	public function updateContent( $content, $contentMainId = null ) {
		unset( $contentMainId );
		$metadata = (array) ( $content['metadata'] ?? array() );
		$types    = array();
		$fields   = \H5PMetadata::toDBArray( $metadata, true, true, $types );
		foreach ( array( 'authors', 'changes' ) as $json ) {
			if ( isset( $fields[ $json ] ) && is_string( $fields[ $json ] ) ) {
				$fields[ $json ] = Text::rejson( $fields[ $json ] );
			}
		}
		$params = (string) ( $content['params'] ?? '' );
		$fields = array_merge(
			$fields,
			array(
				'parameters'   => $params,
				'filtered'     => '',
				'embed_type'   => 'div',
				'library_id'   => (int) ( $content['library']['libraryId'] ?? $content['library']['id'] ?? 0 ),
				'content_type' => (string) ( $content['library']['machineName'] ?? $content['library']['name'] ?? '' ),
				'disable'      => (int) ( $content['disable'] ?? 0 ),
				'params_hash'  => hash( 'sha256', $params ),
				'updated_by'   => $this->actor()->user_id,
				'updated_at'   => self::now(),
			)
		);
		if ( '' === (string) ( $fields['title'] ?? '' ) ) {
			$fields['title'] = __( 'Interactive content', 'rooster-lms' );
		}
		if ( empty( $content['id'] ) ) {
			$slug                 = isset( $content['slug'] ) && '' !== (string) $content['slug'] ? Text::slug( (string) $content['slug'] ) : Text::slug( (string) $fields['title'] );
			$fields['slug']       = Slug::unique( $slug, fn( string $s ): bool => ! $this->isContentSlugAvailable( $s ), Text::SLUG_MAX, '-' );
			$fields['language']   = $this->lang;
			$fields['created_by'] = $this->actor()->user_id;
			$fields['created_at'] = $fields['updated_at'];
			$columns              = array_keys( $fields );
			$holders              = array();
			$values               = array( self::tbl( 'h5p_contents' ) );
			foreach ( $fields as $value ) {
				if ( null === $value ) {
					$holders[] = 'NULL';
				} else {
					$holders[] = is_int( $value ) ? '%d' : '%s';
					$values[]  = $value;
				}
			}
			Db::query( 'INSERT INTO %i (' . implode( ', ', array_map( static fn( string $c ): string => '`' . $c . '`', $columns ) ) . ') VALUES (' . implode( ', ', $holders ) . ')', ...$values ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- column names from the metadata map, values through placeholders built together.
			$id = Db::insert_id();
		} else {
			$id = (int) $content['id'];
			if ( isset( $content['slug'] ) && '' !== (string) $content['slug'] ) {
				$fields['slug'] = (string) $content['slug'];
			}
			$sets   = array();
			$values = array( self::tbl( 'h5p_contents' ) );
			foreach ( $fields as $column => $value ) {
				if ( null === $value ) {
					$sets[] = '`' . $column . '` = NULL';
				} else {
					$sets[]   = '`' . $column . '` = ' . ( is_int( $value ) ? '%d' : '%s' );
					$values[] = $value;
				}
			}
			$values[] = $id;
			Db::query( 'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE id = %d', ...$values ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- column names from the metadata map, values through placeholders built together.
		}
		return $id;
	}

	public function resetContentUserData( $contentId ) {
		UserData::invalidate( (int) $contentId );
	}

	public function copyLibraryUsage( $contentId, $copyFromId, $contentMainId = null ) {
		unset( $contentMainId );
		Db::query( 'INSERT INTO %i (content_id, library_id, dependency_type, weight, drop_css) SELECT %d, hcl.library_id, hcl.dependency_type, hcl.weight, hcl.drop_css FROM %i hcl WHERE hcl.content_id = %d', self::tbl( 'h5p_contents_libraries' ), (int) $contentId, self::tbl( 'h5p_contents_libraries' ), (int) $copyFromId );
	}

	public function deleteContentData( $contentId ) {
		Db::query( 'DELETE FROM %i WHERE id = %d', self::tbl( 'h5p_contents' ), (int) $contentId );
		$this->deleteLibraryUsage( $contentId );
		Db::query( 'DELETE FROM %i WHERE content_id = %d', self::tbl( 'h5p_results' ), (int) $contentId );
		Db::query( 'DELETE FROM %i WHERE content_id = %d', self::tbl( 'h5p_user_data' ), (int) $contentId );
	}

	public function deleteLibraryUsage( $contentId ) {
		Db::query( 'DELETE FROM %i WHERE content_id = %d', self::tbl( 'h5p_contents_libraries' ), (int) $contentId );
	}

	public function saveLibraryUsage( $contentId, $librariesInUse ) {
		$drop = array();
		foreach ( (array) $librariesInUse as $dependency ) {
			if ( ! empty( $dependency['library']['dropLibraryCss'] ) ) {
				$drop = array_merge( $drop, explode( ', ', (string) $dependency['library']['dropLibraryCss'] ) );
			}
		}
		foreach ( (array) $librariesInUse as $dependency ) {
			Db::query( 'INSERT INTO %i (content_id, library_id, dependency_type, weight, drop_css) VALUES (%d, %d, %s, %d, %d) ON DUPLICATE KEY UPDATE weight = VALUES(weight), drop_css = VALUES(drop_css)', self::tbl( 'h5p_contents_libraries' ), (int) $contentId, (int) $dependency['library']['libraryId'], (string) $dependency['type'], (int) $dependency['weight'], in_array( $dependency['library']['machineName'], $drop, true ) ? 1 : 0 );
		}
	}

	public function loadContent( $id ) {
		$content = Db::row( 'SELECT hc.id, hc.title, hc.parameters AS params, hc.filtered, hc.slug, hc.created_by AS user_id, hc.embed_type AS embedType, hc.disable, hc.language, hl.id AS libraryId, hl.name AS libraryName, hl.major_version AS libraryMajorVersion, hl.minor_version AS libraryMinorVersion, hl.embed_types AS libraryEmbedTypes, hl.fullscreen AS libraryFullscreen, hc.authors, hc.source, hc.year_from AS yearFrom, hc.year_to AS yearTo, hc.license, hc.license_version AS licenseVersion, hc.license_extras AS licenseExtras, hc.author_comments AS authorComments, hc.changes, hc.default_language AS defaultLanguage, hc.a11y_title AS a11yTitle FROM %i hc JOIN %i hl ON hl.id = hc.library_id WHERE hc.id = %d', self::tbl( 'h5p_contents' ), self::tbl( 'h5p_libraries' ), (int) $id );
		if ( null === $content ) {
			return null;
		}
		foreach ( array( 'id', 'user_id', 'disable', 'libraryId', 'libraryMajorVersion', 'libraryMinorVersion', 'libraryFullscreen' ) as $int ) {
			$content[ $int ] = (int) $content[ $int ];
		}
		$content['metadata'] = array();
		foreach ( array( 'title', 'authors', 'source', 'yearFrom', 'yearTo', 'license', 'licenseVersion', 'licenseExtras', 'authorComments', 'changes', 'defaultLanguage', 'a11yTitle' ) as $property ) {
			if ( ! empty( $content[ $property ] ) ) {
				$content['metadata'][ $property ] = in_array( $property, array( 'authors', 'changes' ), true ) ? json_decode( (string) $content[ $property ] ) : $content[ $property ];
			}
			if ( 'title' !== $property ) {
				unset( $content[ $property ] );
			}
		}
		return $content;
	}

	public function loadContentDependencies( $id, $type = null ) {
		$sql  = 'SELECT hl.id, hl.name AS machineName, hl.major_version AS majorVersion, hl.minor_version AS minorVersion, hl.patch_version AS patchVersion, hl.preloaded_css AS preloadedCss, hl.preloaded_js AS preloadedJs, hcl.drop_css AS dropCss, hcl.dependency_type AS dependencyType FROM %i hcl JOIN %i hl ON hcl.library_id = hl.id WHERE hcl.content_id = %d';
		$args = array( self::tbl( 'h5p_contents_libraries' ), self::tbl( 'h5p_libraries' ), (int) $id );
		if ( null !== $type ) {
			$sql   .= ' AND hcl.dependency_type = %s';
			$args[] = (string) $type;
		}
		$sql .= ' ORDER BY hcl.weight';
		return Db::rows( $sql, ...$args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only.
	}

	public function updateContentFields( $id, $fields ) {
		$sets   = array();
		$values = array( self::tbl( 'h5p_contents' ) );
		foreach ( (array) $fields as $name => $value ) {
			$column = strtolower( (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', (string) $name ) );
			if ( 0 === preg_match( '/^[a-z0-9_]{1,64}$/', $column ) ) {
				continue;
			}
			if ( 'filtered' === $column && is_string( $value ) ) {
				$value = Text::rejson( $value );
			}
			$sets[]   = '`' . $column . '` = ' . ( is_int( $value ) ? '%d' : ( is_float( $value ) ? '%f' : '%s' ) );
			$values[] = $value;
		}
		if ( array() === $sets ) {
			return;
		}
		$values[] = (int) $id;
		Db::query( 'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE id = %d', ...$values ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- column names checked against ^[a-z0-9_]+$, values through placeholders built together.
	}

	public function clearFilteredParameters( $library_ids ) {
		$ids = array_values( array_filter( array_map( 'intval', (array) $library_ids ) ) );
		if ( array() === $ids ) {
			return;
		}
		Db::query( 'UPDATE %i SET filtered = %s WHERE id IN (SELECT DISTINCT content_id FROM %i WHERE library_id IN (' . implode( ',', $ids ) . '))', self::tbl( 'h5p_contents' ), '', self::tbl( 'h5p_contents_libraries' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- integers.
	}

	public function getNumNotFiltered() {
		return (int) Db::value( 'SELECT COUNT(id) FROM %i WHERE filtered = %s', self::tbl( 'h5p_contents' ), '' );
	}

	public function getNumContent( $libraryId, $skip = null ) {
		$ids = array_values( array_filter( array_map( 'intval', explode( ',', (string) $skip ) ) ) );
		$sql = 'SELECT COUNT(id) FROM %i WHERE library_id = %d' . ( array() === $ids ? '' : ' AND id NOT IN (' . implode( ',', $ids ) . ')' );
		return (int) Db::value( $sql, self::tbl( 'h5p_contents' ), (int) $libraryId ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- integers.
	}

	public function isContentSlugAvailable( $slug ) {
		return null === Db::value( 'SELECT slug FROM %i WHERE slug = %s', self::tbl( 'h5p_contents' ), (string) $slug );
	}

	public function getLibraryStats( $type ) {
		unset( $type );
		return array();
	}

	public function getNumAuthors() {
		return (int) Db::value( 'SELECT COUNT(DISTINCT created_by) FROM %i', self::tbl( 'h5p_contents' ) );
	}

	public function getLibraryContentCount() {
		$count = array();
		foreach ( Db::rows( 'SELECT l.name, l.major_version, l.minor_version, COUNT(*) AS count FROM %i c JOIN %i l ON c.library_id = l.id GROUP BY l.name, l.major_version, l.minor_version', self::tbl( 'h5p_contents' ), self::tbl( 'h5p_libraries' ) ) as $row ) {
			$count[ $row['name'] . ' ' . $row['major_version'] . '.' . $row['minor_version'] ] = (int) $row['count'];
		}
		return $count;
	}

	public function saveCachedAssets( $key, $libraries ) {
		foreach ( (array) $libraries as $library ) {
			Db::query( 'INSERT IGNORE INTO %i (library_id, hash) VALUES (%d, %s)', self::tbl( 'h5p_libraries_cachedassets' ), (int) ( $library['id'] ?? $library['libraryId'] ?? 0 ), (string) $key );
		}
	}

	public function deleteCachedAssets( $library_id ) {
		$hashes = Db::col( 'SELECT hash FROM %i WHERE library_id = %d', self::tbl( 'h5p_libraries_cachedassets' ), (int) $library_id );
		foreach ( $hashes as $hash ) {
			Db::query( 'DELETE FROM %i WHERE hash = %s', self::tbl( 'h5p_libraries_cachedassets' ), (string) $hash );
		}
		return array_map( 'strval', $hashes );
	}

	public function afterExportCreated( $content, $filename ) {
		unset( $content, $filename );
		delete_transient( 'dirsize_cache' );
	}

	public function getOption( $name, $default_value = null ) {
		switch ( $name ) {
			case 'hub_is_enabled':
				return (bool) Settings::get( 'h5p_hub_enabled' );
			case 'send_usage_statistics':
				return (bool) Settings::get( 'h5p_usage_stats' );
			case 'export':
				return false;
		}
		$state = self::state();
		return array_key_exists( $name, $state ) ? $state[ $name ] : $default_value;
	}

	public function setOption( $name, $value ) {
		if ( in_array( $name, array( 'hub_is_enabled', 'send_usage_statistics', 'export' ), true ) ) {
			return;
		}
		$state          = self::state();
		$state[ $name ] = $value;
		update_option( self::STATE_OPTION, $state, false );
	}

	public function hasPermission( $permission, $id = null ) {
		$user_id = get_current_user_id();
		switch ( $permission ) {
			case \H5PPermission::DOWNLOAD_H5P:
			case \H5PPermission::EMBED_H5P:
			case \H5PPermission::COPY_H5P:
				if ( $user_id <= 0 ) {
					return false;
				}
				return current_user_can( self::CAP_LIBRARIES ) || ( null !== $id && (int) $id === $user_id ) || Kinds::can_create( 'lesson', $user_id );
			case \H5PPermission::CREATE_RESTRICTED:
			case \H5PPermission::UPDATE_LIBRARIES:
			case \H5PPermission::INSTALL_RECOMMENDED:
				return (bool) $this->mayUpdateLibraries();
		}
		return false;
	}

	public function replaceContentTypeCache( $contentTypeCache ) {
		Db::query( 'DELETE FROM %i', self::tbl( 'h5p_libraries_hub_cache' ) );
		foreach ( (array) ( $contentTypeCache->contentTypes ?? array() ) as $ct ) {
			if ( empty( $ct->id ) || empty( $ct->version ) ) {
				continue;
			}
			Db::query(

					'INSERT INTO %i (machine_name, major_version, minor_version, patch_version, h5p_major_version, h5p_minor_version, title, summary, description, icon, created_at, updated_at, is_recommended, popularity, screenshots, license, example, tutorial, keywords, categories, owner, wcag) VALUES (%s, %d, %d, %d, %d, %d, %s, %s, %s, %s, %s, %s, %d, %d, %s, %s, %s, %s, %s, %s, %s, %d)',
					self::tbl( 'h5p_libraries_hub_cache' ),
					(string) $ct->id,
					(int) ( $ct->version->major ?? 0 ),
					(int) ( $ct->version->minor ?? 0 ),
					(int) ( $ct->version->patch ?? 0 ),
					(int) ( $ct->coreApiVersionNeeded->major ?? 1 ),
					(int) ( $ct->coreApiVersionNeeded->minor ?? 0 ),
					(string) ( $ct->title ?? $ct->id ),
					(string) ( $ct->summary ?? '' ),
					(string) ( $ct->description ?? '' ),
					(string) ( $ct->icon ?? '' ),
					self::datetime( $ct->createdAt ?? null ),
					self::datetime( $ct->updatedAt ?? null ),
					true === ( $ct->isRecommended ?? false ) ? 1 : 0,
					(int) ( $ct->popularity ?? 0 ),
					Text::json( $ct->screenshots ?? array() ),
					Text::json( $ct->license ?? array() ),
					(string) ( $ct->example ?? '' ),
					(string) ( $ct->tutorial ?? '' ),
					Text::json( $ct->keywords ?? array() ),
					Text::json( $ct->categories ?? array() ),
					(string) ( $ct->owner ?? '' ),
					Libraries::wcag( (string) $ct->id )

			);
		}
	}

	private static function datetime( $value ): string {
		$time = is_string( $value ) && '' !== $value ? strtotime( $value ) : false;
		return gmdate( 'Y-m-d H:i:s', false === $time ? time() : $time );
	}

	public function replaceContentHubMetadataCache( $metadata, $lang ) {
		unset( $metadata, $lang );
		return array();
	}

	public function getContentHubMetadataCache( $lang = 'en' ) {
		unset( $lang );
		return '[]';
	}

	public function getContentHubMetadataChecked( $lang = 'en' ) {
		unset( $lang );
		return null;
	}

	public function setContentHubMetadataChecked( $time, $lang = 'en' ) {
		unset( $time, $lang );
		return true;
	}
}
