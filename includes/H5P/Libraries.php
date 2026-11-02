<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Uses;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- local files the engine owns (the uploads folder, temp copies of packages).
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- the core's camelCase properties (mainJsonData, contentId).

final class Libraries {

	public const WCAG_FILTER = 'rooster_lms_h5p_wcag';

	public static function bundled_dir(): string {
		return ROOSTER_LMS_DIR . 'vendor/h5p/libraries';
	}

	public static function rows( array $filter = array() ): array {
		global $wpdb;
		$where = array( '1 = 1' );
		$args = array( Db::table( 'h5p_contents_libraries' ), Db::table( 'h5p_libraries_libraries' ), Db::table( 'h5p_libraries' ) );
		if ( isset( $filter['runnable'] ) ) {
			$where[] = 'l.runnable = %d';
			$args[]  = $filter['runnable'] ? 1 : 0;
		}
		if ( isset( $filter['restricted'] ) ) {
			$where[] = 'l.restricted = %d';
			$args[]  = $filter['restricted'] ? 1 : 0;
		}
		if ( isset( $filter['search'] ) && '' !== trim( (string) $filter['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( trim( (string) $filter['search'] ) ) . '%';
			$where[] = '(l.title LIKE %s OR l.name LIKE %s)';
			$args[]  = $like;
			$args[]  = $like;
		}
		$sql = 'SELECT l.id, l.name, l.title, l.major_version, l.minor_version, l.patch_version, l.runnable, l.restricted, l.fullscreen, l.embed_types, l.has_icon, l.tutorial_url, l.source, l.installed_by, l.created_at, l.updated_at, (SELECT COUNT(DISTINCT cl.content_id) FROM %i cl WHERE cl.library_id = l.id) AS contents, (SELECT COUNT(*) FROM %i ll WHERE ll.required_library_id = l.id) AS required_by FROM %i l WHERE ' . implode( ' AND ', $where ) . ' ORDER BY l.title, l.major_version, l.minor_version';
		$out = array();
		foreach ( Db::rows( $sql, ...$args ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only.
			$out[] = self::shape( $row );
		}
		return $out;
	}

	public static function find( int $id ): ?array {
		$row = Db::row( 'SELECT l.id, l.name, l.title, l.major_version, l.minor_version, l.patch_version, l.runnable, l.restricted, l.fullscreen, l.embed_types, l.has_icon, l.tutorial_url, l.source, l.installed_by, l.created_at, l.updated_at, (SELECT COUNT(DISTINCT cl.content_id) FROM %i cl WHERE cl.library_id = l.id) AS contents, (SELECT COUNT(*) FROM %i ll WHERE ll.required_library_id = l.id) AS required_by FROM %i l WHERE l.id = %d', Db::table( 'h5p_contents_libraries' ), Db::table( 'h5p_libraries_libraries' ), Db::table( 'h5p_libraries' ), $id );
		return null === $row ? null : self::shape( $row );
	}

	private static function shape( array $row ): array {
		return array(
			'id'           => (int) $row['id'],
			'name'         => (string) $row['name'],
			'title'        => (string) $row['title'],
			'version'      => (int) $row['major_version'] . '.' . (int) $row['minor_version'] . '.' . (int) $row['patch_version'],
			'major'        => (int) $row['major_version'],
			'minor'        => (int) $row['minor_version'],
			'patch'        => (int) $row['patch_version'],
			'folder'       => Paths::library_folder( (string) $row['name'], (int) $row['major_version'], (int) $row['minor_version'] ),
			'runnable'     => 1 === (int) $row['runnable'],
			'restricted'   => 1 === (int) $row['restricted'],
			'fullscreen'   => 1 === (int) $row['fullscreen'],
			'embed_types'  => array_values( array_filter( array_map( 'trim', explode( ',', (string) $row['embed_types'] ) ) ) ),
			'has_icon'     => 1 === (int) $row['has_icon'],
			'icon_url'     => 1 === (int) $row['has_icon'] ? Paths::url( 'libraries' ) . '/' . Paths::library_folder( (string) $row['name'], (int) $row['major_version'], (int) $row['minor_version'] ) . '/icon.svg' : '',
			'tutorial_url' => (string) $row['tutorial_url'],
			'source'       => (int) $row['source'],
			'installed_by' => (int) $row['installed_by'],
			'installed_at' => (string) $row['created_at'],
			'updated_at'   => (string) $row['updated_at'],
			'usage'        => array(
				'contents'  => (int) $row['contents'],
				'libraries' => (int) $row['required_by'],
			),
		);
	}

	public static function installed_versions(): array {
		$out = array();
		foreach ( Db::rows( 'SELECT id, name, major_version, minor_version, patch_version FROM %i ORDER BY name, major_version, minor_version, patch_version', Db::table( 'h5p_libraries' ) ) as $row ) {
			$out[ (string) $row['name'] ] = array( (int) $row['major_version'], (int) $row['minor_version'], (int) $row['patch_version'], (int) $row['id'] );
		}
		return $out;
	}

	public static function wcag( string $machine_name ): int {
		$status = (int) apply_filters( 'rooster_lms_h5p_wcag', Wcag::status( $machine_name ), $machine_name );
		return max( 0, min( 3, $status ) );
	}

	public static function install_from_package( string $path, Actor $actor, bool $only_libraries = false, int $source = Framework::SOURCE_UPLOAD, string $lang = 'en' ): array {
		if ( ! is_readable( $path ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'path' => basename( $path ) ) );
		}
		$fw = Runtime::framework();
		$fw->fresh_upload();
		$fw->install_context( $source, $actor, $lang );
		$core = Runtime::core();
		$core->mayUpdateLibraries( $fw->mayUpdateLibraries() );
		$normalised = $only_libraries ? array(
			'path'    => $path,
			'renamed' => array(),
		) : Packages::normalise_names( $path );
		$temp       = $fw->getUploadedH5pPath();
		wp_mkdir_p( dirname( $temp ) );
		if ( ! copy( $normalised['path'], $temp ) ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason' => 'temp',
					'path'   => dirname( $temp ),
				)
			);
		}
		try {
			$validator = Runtime::validator();
			if ( ! $validator->isValidPackage( $only_libraries, false ) ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason'   => 'package',
						'messages' => $fw->errors(),
					)
				);
			}
			$content = null;
			if ( ! $only_libraries ) {
				$main = (array) ( $core->mainJsonData ?? array() );
				foreach ( (array) ( $main['preloadedDependencies'] ?? array() ) as $dep ) {
					if ( ( $dep['machineName'] ?? '' ) === ( $main['mainLibrary'] ?? '' ) && $fw->libraryHasUpgrade( $dep ) ) {
						\H5PCore::deleteFileTree( $fw->getUploadedH5pFolderPath() );
						DomainError::raise(
							ErrorCode::INVALID,
							array(
								'reason'  => 'older_content',
								'library' => (string) $dep['machineName'],
							)
						);
					}
				}
				$content = array(
					'metadata' => array( 'title' => '' !== (string) ( $main['title'] ?? '' ) ? (string) $main['title'] : __( 'Interactive content', 'rooster-lms' ) ),
					'disable'  => 0,
				);
			}
			$storage = Runtime::storage();
			$storage->savePackage( $content, null, $only_libraries );
			$core->forget_ids();
			$content_id = (int) ( $storage->contentId ?? 0 );
			if ( $content_id > 0 ) {
				$loaded = $core->loadContent( $content_id );
				if ( null !== $loaded ) {
					$core->filterParameters( $loaded );
				}
			}
			$counts = $fw->counts();
			return array(
				'content_id' => $content_id,
				'libraries'  => $counts['installed'] + $counts['updated'],
				'installed'  => $counts['installed'],
				'updated'    => $counts['updated'],
				'messages'   => array_merge( $fw->infos(), $fw->errors() ),
				'renamed'    => $normalised['renamed'],
			);
		} finally {
			if ( $normalised['path'] !== $path && file_exists( $normalised['path'] ) ) {
				wp_delete_file( $normalised['path'] );
			}
			if ( file_exists( $temp ) ) {
				wp_delete_file( $temp );
			}
			self::remove_unpack_dir( $fw );
			$fw->fresh_upload();
		}
	}

	private static function remove_unpack_dir( Framework $fw ): void {
		$dir = $fw->getUploadedH5pFolderPath();
		if ( is_dir( $dir ) ) {
			\H5PCore::deleteFileTree( $dir );
		}
	}

	public static function bundled(): array {
		$out = array();
		$dir = self::bundled_dir();
		if ( ! is_dir( $dir ) ) {
			return $out;
		}
		foreach ( (array) scandir( $dir ) as $folder ) {
			$path = $dir . '/' . $folder;
			if ( '.' === $folder[0] || ! is_dir( $path ) || ! is_readable( $path . '/library.json' ) ) {
				continue;
			}
			$json = wp_json_file_decode( $path . '/library.json', array( 'associative' => true ) );
			if ( ! is_array( $json ) || empty( $json['machineName'] ) ) {
				continue;
			}
			$out[ $folder ] = array(
				'name'  => (string) $json['machineName'],
				'major' => (int) ( $json['majorVersion'] ?? 0 ),
				'minor' => (int) ( $json['minorVersion'] ?? 0 ),
				'patch' => (int) ( $json['patchVersion'] ?? 0 ),
				'path'  => $path,
			);
		}
		return $out;
	}

	public static function install_bundled( Actor $actor ): array {
		Runtime::ensure();
		$installed = self::installed_versions();
		$todo      = array();
		$skipped   = 0;
		$repaired  = 0;
		$files     = Runtime::files();
		foreach ( self::bundled() as $folder => $library ) {
			$have = $installed[ $library['name'] ] ?? null;
			if ( null !== $have && self::same_or_newer( $have, $library ) ) {
				if ( ! is_readable( $files->library_dir( $library['name'], $library['major'], $library['minor'] ) . '/library.json' ) ) {
					$files->saveLibrary(
						array(
							'machineName'     => $library['name'],
							'majorVersion'    => $library['major'],
							'minorVersion'    => $library['minor'],
							'uploadDirectory' => $library['path'],
						)
					);
					++$repaired;
					continue;
				}
				++$skipped;
				continue;
			}
			$todo[ $folder ] = $library['path'];
		}
		if ( array() === $todo ) {
			return array(
				'installed' => 0,
				'updated'   => 0,
				'skipped'   => $skipped,
				'repaired'  => $repaired,
				'messages'  => array(),
			);
		}
		$temp = Paths::dir( 'temp' );
		wp_mkdir_p( $temp );
		$zip = $temp . '/bundled-' . uniqid() . '.h5p';
		try {
			Packages::zip_folders( $todo, $zip );
			$result = self::install_from_package( $zip, $actor, true, Framework::SOURCE_BUNDLED );
		} finally {
			if ( file_exists( $zip ) ) {
				wp_delete_file( $zip );
			}
		}
		return array(
			'installed' => $result['installed'],
			'updated'   => $result['updated'],
			'skipped'   => $skipped,
			'repaired'  => $repaired,
			'messages'  => $result['messages'],
		);
	}

	private static function same_or_newer( array $have, array $library ): bool {
		if ( $have[0] === $library['major'] && $have[1] === $library['minor'] ) {
			return $have[2] >= $library['patch'];
		}
		$patch = Db::value( 'SELECT patch_version FROM %i WHERE name = %s AND major_version = %d AND minor_version = %d', Db::table( 'h5p_libraries' ), $library['name'], $library['major'], $library['minor'] );
		return null !== $patch && (int) $patch >= $library['patch'];
	}

	public static function delete( int $id, Actor $actor ): void {
		$library = self::find( $id );
		if ( null === $library ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'library' => $id ) );
		}
		$lines = array();
		if ( $library['usage']['contents'] > 0 ) {
			/* translators: %d: number of interactive contents. */
			$lines[] = Uses::line( sprintf( _n( 'used by %d interactive content', 'used by %d interactive contents', $library['usage']['contents'], 'rooster-lms' ), $library['usage']['contents'] ), $library['usage']['contents'] );
		}
		if ( $library['usage']['libraries'] > 0 ) {
			/* translators: %d: number of content types. */
			$lines[] = Uses::line( sprintf( _n( 'required by %d other content type', 'required by %d other content types', $library['usage']['libraries'], 'rooster-lms' ), $library['usage']['libraries'] ), $library['usage']['libraries'] );
		}
		Uses::refuse( $library['title'] . ' ' . $library['major'] . '.' . $library['minor'], $lines );
		$fw = Runtime::framework();
		$fw->install_context( Framework::SOURCE_UPLOAD, $actor );
		$fw->deleteLibrary(
			array(
				'id'            => $library['id'],
				'name'          => $library['name'],
				'major_version' => $library['major'],
				'minor_version' => $library['minor'],
			)
		);
	}

	public static function set_restricted( int $id, bool $restricted ): void {
		if ( null === self::find( $id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'library' => $id ) );
		}
		Db::query( 'UPDATE %i SET restricted = %d WHERE id = %d', Db::table( 'h5p_libraries' ), $restricted ? 1 : 0, $id );
	}

	public static function is_restricted( int $id ): bool {
		return '1' === (string) Db::value( 'SELECT restricted FROM %i WHERE id = %d', Db::table( 'h5p_libraries' ), $id );
	}

	public static function hub_enabled(): bool {
		return (bool) Settings::get( 'h5p_hub_enabled' );
	}

	private static function require_consent(): void {
		if ( ! self::hub_enabled() ) {
			DomainError::raise( ErrorCode::FORBIDDEN, array( 'reason' => 'hub_consent' ) );
		}
	}

	public static function hub_status(): array {
		$state     = get_option( Framework::STATE_OPTION, array() );
		$state     = is_array( $state ) ? $state : array();
		$refreshed = (int) ( $state['content_type_cache_updated_at'] ?? 0 );
		return array(
			'enabled'      => self::hub_enabled(),
			'registered'   => '' !== (string) ( $state['site_uuid'] ?? '' ),
			'refreshed_at' => $refreshed > 0 ? gmdate( 'Y-m-d H:i:s', $refreshed ) : null,
			'types'        => (int) Db::value( 'SELECT COUNT(*) FROM %i', Db::table( 'h5p_libraries_hub_cache' ) ),
			'updates'      => count( self::updates() ),
		);
	}

	public static function hub_register( Actor $actor ): string {
		self::require_consent();
		$fw = Runtime::framework();
		$fw->install_context( Framework::SOURCE_HUB, $actor );
		$uuid = Runtime::core()->fetchLibrariesMetadata( false, true );
		if ( ! is_string( $uuid ) || '' === $uuid ) {
			self::hub_failed( $fw->errors() );
		}
		return $uuid;
	}

	public static function hub_refresh( Actor $actor ): int {
		self::require_consent();
		$fw = Runtime::framework();
		$fw->install_context( Framework::SOURCE_HUB, $actor );
		$result = Runtime::core()->updateContentTypeCache();
		if ( false === $result || null === $result ) {
			self::hub_failed( $fw->errors() );
		}
		return (int) Db::value( 'SELECT COUNT(*) FROM %i', Db::table( 'h5p_libraries_hub_cache' ) );
	}

	public static function hub_types(): array {
		$installed = self::installed_versions();
		$out       = array();
		foreach ( Db::rows( 'SELECT id, machine_name, major_version, minor_version, patch_version, h5p_major_version, h5p_minor_version, title, summary, description, icon, is_recommended, popularity, screenshots, license, example, tutorial, keywords, categories, owner, wcag, updated_at FROM %i ORDER BY is_recommended DESC, popularity DESC, title', Db::table( 'h5p_libraries_hub_cache' ) ) as $row ) {
			$have  = $installed[ (string) $row['machine_name'] ] ?? null;
			$cache = array( (int) $row['major_version'], (int) $row['minor_version'], (int) $row['patch_version'] );
			$out[] = array(
				'name'         => (string) $row['machine_name'],
				'title'        => (string) $row['title'],
				'summary'      => (string) $row['summary'],
				'description'  => (string) $row['description'],
				'icon'         => (string) $row['icon'],
				'version'      => implode( '.', $cache ),
				'core_api'     => (int) $row['h5p_major_version'] . '.' . (int) $row['h5p_minor_version'],
				'needs_engine' => self::newer( array( (int) $row['h5p_major_version'], (int) $row['h5p_minor_version'], 0 ), array( Loader::CORE_API['major'], Loader::CORE_API['minor'], 0 ) ),
				'installed'    => null === $have ? '' : $have[0] . '.' . $have[1] . '.' . $have[2],
				'library_id'   => null === $have ? 0 : $have[3],
				'update'       => null !== $have && self::newer( $cache, array( $have[0], $have[1], $have[2] ) ),
				'recommended'  => 1 === (int) $row['is_recommended'],
				'popularity'   => (int) $row['popularity'],
				'screenshots'  => json_decode( (string) $row['screenshots'], true ) ?? array(),
				'license'      => json_decode( (string) $row['license'], true ) ?? array(),
				'example'      => (string) $row['example'],
				'tutorial'     => (string) $row['tutorial'],
				'keywords'     => json_decode( (string) $row['keywords'], true ) ?? array(),
				'categories'   => json_decode( (string) $row['categories'], true ) ?? array(),
				'owner'        => (string) $row['owner'],
				'wcag'         => (int) $row['wcag'],
				'updated_at'   => (string) $row['updated_at'],
			);
		}
		return $out;
	}

	public static function updates(): array {
		return array_values( array_filter( self::hub_types(), static fn( array $type ): bool => $type['update'] ) );
	}

	public static function install_from_hub( string $machine_name, Actor $actor ): array {
		self::require_consent();
		$cached = Db::row( 'SELECT machine_name, h5p_major_version, h5p_minor_version FROM %i WHERE machine_name = %s ORDER BY major_version DESC, minor_version DESC, patch_version DESC LIMIT 1', Db::table( 'h5p_libraries_hub_cache' ), $machine_name );
		if ( null === $cached ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'library' => $machine_name ) );
		}
		if ( self::newer( array( (int) $cached['h5p_major_version'], (int) $cached['h5p_minor_version'], 0 ), array( Loader::CORE_API['major'], Loader::CORE_API['minor'], 0 ) ) ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'   => 'needs_engine_update',
					'library'  => $machine_name,
					'core_api' => (int) $cached['h5p_major_version'] . '.' . (int) $cached['h5p_minor_version'],
				)
			);
		}
		$fw = Runtime::framework();
		$fw->fresh_upload();
		$fw->install_context( Framework::SOURCE_HUB, $actor );
		$core = Runtime::core();
		$core->mayUpdateLibraries( $fw->mayUpdateLibraries() );
		$temp = $fw->getUploadedH5pPath();
		wp_mkdir_p( dirname( $temp ) );
		try {
			$response = $fw->fetchExternalData( \H5PHubEndpoints::createURL( \H5PHubEndpoints::CONTENT_TYPES . $machine_name ), null, true, $temp );
			if ( ! $response || ! file_exists( $temp ) ) {
				self::hub_failed( $fw->errors() );
			}
			if ( ! Runtime::validator()->isValidPackage( true, false ) ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason'   => 'package',
						'messages' => $fw->errors(),
					)
				);
			}
			Runtime::storage()->savePackage( null, null, true );
			$core->forget_ids();
			$counts = $fw->counts();
			$id     = $fw->getLibraryId( $machine_name );
			return array(
				'installed'  => $counts['installed'],
				'updated'    => $counts['updated'],
				'library_id' => false === $id ? 0 : (int) $id,
			);
		} finally {
			if ( file_exists( $temp ) ) {
				wp_delete_file( $temp );
			}
			self::remove_unpack_dir( $fw );
			$fw->fresh_upload();
		}
	}

	private static function newer( array $a, array $b ): bool {
		return $a[0] > $b[0] || ( $a[0] === $b[0] && ( $a[1] > $b[1] || ( $a[1] === $b[1] && $a[2] > $b[2] ) ) );
	}

	private static function hub_failed( array $messages ): never {
		DomainError::raise(
			ErrorCode::PROVIDER_FAILED,
			array(
				'provider' => 'h5p_hub',
				'messages' => array_values( $messages ),
			)
		);
	}
}
