<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class Upgrades {

	public const BATCH = 40;

	public static function available( int $library_id ): array {
		$from = Db::row( 'SELECT id, name, major_version, minor_version FROM %i WHERE id = %d', Db::table( 'h5p_libraries' ), $library_id );
		if ( null === $from ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, name, major_version, minor_version, patch_version FROM %i WHERE name = %s AND (major_version > %d OR (major_version = %d AND minor_version > %d)) ORDER BY major_version, minor_version, patch_version', Db::table( 'h5p_libraries' ), (string) $from['name'], (int) $from['major_version'], (int) $from['major_version'], (int) $from['minor_version'] ) as $row ) {
			$out[] = array(
				'id'      => (int) $row['id'],
				'name'    => (string) $row['name'],
				'version' => (int) $row['major_version'] . '.' . (int) $row['minor_version'] . '.' . (int) $row['patch_version'],
				'major'   => (int) $row['major_version'],
				'minor'   => (int) $row['minor_version'],
				'patch'   => (int) $row['patch_version'],
			);
		}
		return $out;
	}

	public static function library_info( string $name, int $major, int $minor ): array {
		$fw  = Runtime::framework();
		$row = '' === $name ? null : $fw->loadLibrary( $name, $major, $minor );
		if ( null === $row ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'library' => $name . ' ' . $major . '.' . $minor ) );
		}
		$folder = Paths::library_folder( $name, $major, $minor );
		return array(
			'name'           => $name,
			'version'        => array(
				'major' => $major,
				'minor' => $minor,
			),
			'semantics'      => json_decode( (string) ( $row['semantics'] ?? '' ) ),
			'upgradesScript' => self::has_upgrade_script( $name, $major, $minor ) ? Paths::url( 'libraries' ) . '/' . $folder . '/upgrades.js' : null,
		);
	}

	public static function has_upgrade_script( string $name, int $major, int $minor ): bool {
		return is_readable( Paths::dir( 'libraries' ) . '/' . Paths::library_folder( $name, $major, $minor ) . '/upgrades.js' );
	}

	public static function progress( int $library_id, int $to_library_id, ?array $params, array $skipped, Actor $actor ): array {
		self::check_target( $library_id, $to_library_id );
		foreach ( (array) $params as $id => $json ) {
			self::apply( (int) $id, $to_library_id, (string) $json, $actor );
		}
		$skipped = array_values( array_unique( array_filter( array_map( 'intval', $skipped ) ) ) );
		$sql     = 'SELECT id, parameters, title, authors, source, license, license_version, license_extras, year_from, year_to, changes, author_comments, default_language, a11y_title FROM %i WHERE library_id = %d AND archived_at IS NULL' . ( array() === $skipped ? '' : ' AND id NOT IN (' . implode( ',', $skipped ) . ')' );
		$left    = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE library_id = %d AND archived_at IS NULL' . ( array() === $skipped ? '' : ' AND id NOT IN (' . implode( ',', $skipped ) . ')' ), Db::table( 'h5p_contents' ), $library_id ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- integers.
		$out     = array(
			'params'  => array(),
			'skipped' => $skipped,
			'left'    => $left,
		);
		if ( $left > 0 ) {
			foreach ( Db::rows( $sql . ' ORDER BY id LIMIT %d', Db::table( 'h5p_contents' ), $library_id, self::BATCH ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- integers.
				$out['params'][ (int) $row['id'] ] = '{"params":' . $row['parameters'] . ',"metadata":' . \H5PMetadata::toJSON( (object) $row ) . '}';
			}
		}
		return $out;
	}

	public static function apply( int $content_id, int $to_library_id, string $json, Actor $actor ): void {
		$row = Contents::row( $content_id );
		if ( null === $row ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'content' => $content_id ) );
		}
		$target = Db::row( 'SELECT id, name, major_version, minor_version FROM %i WHERE id = %d', Db::table( 'h5p_libraries' ), $to_library_id );
		if ( null === $target ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'library' => $to_library_id ) );
		}
		$upgraded = json_decode( $json );
		if ( ! is_object( $upgraded ) || ! isset( $upgraded->params ) ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'  => 'parameters',
					'content' => $content_id,
				)
			);
		}
		$metadata = isset( $upgraded->metadata ) ? (array) $upgraded->metadata : array();
		$types    = array();
		$fields   = \H5PMetadata::toDBArray( $metadata, false, false, $types );
		foreach ( array( 'authors', 'changes' ) as $key ) {
			if ( isset( $fields[ $key ] ) && is_string( $fields[ $key ] ) ) {
				$fields[ $key ] = Text::rejson( $fields[ $key ] );
			}
		}
		$params                 = Text::json( $upgraded->params );
		$fields['parameters']   = $params;
		$fields['params_hash']  = hash( 'sha256', $params );
		$fields['library_id']   = (int) $target['id'];
		$fields['content_type'] = (string) $target['name'];
		$fields['filtered']     = '';
		$fields['updated_by']   = $actor->user_id;
		$fields['updated_at']   = \RoosterLMS\Data\Transaction::now();
		$sets                   = array();
		$values                 = array( Db::table( 'h5p_contents' ) );
		foreach ( $fields as $column => $value ) {
			if ( 0 === preg_match( '/^[a-z0-9_]{1,64}$/', (string) $column ) ) {
				continue;
			}
			if ( null === $value ) {
				$sets[] = '`' . $column . '` = NULL';
			} else {
				$sets[]   = '`' . $column . '` = ' . ( is_int( $value ) ? '%d' : '%s' );
				$values[] = $value;
			}
		}
		$values[] = $content_id;
		Db::query( 'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE id = %d', ...$values ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- column names checked, values through placeholders.
		Runtime::framework()->install_context( Framework::SOURCE_UPLOAD, $actor, (string) $row['language'] );
		Contents::refilter( $content_id );
		UserData::invalidate( $content_id );
		( new EventWriter() )->record( new Event( Verb::H5P_CONTENT_UPGRADED, $actor, 0, 0, 0, 0, 0, (float) $to_library_id, $content_id ) );
	}

	public static function upgrade_content( int $content_id, int $to_library_id, Actor $actor ): bool {
		$row = Contents::row( $content_id );
		if ( null === $row ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'content' => $content_id ) );
		}
		self::check_target( (int) $row['library_id'], $to_library_id );
		$target = Db::row( 'SELECT name, major_version, minor_version FROM %i WHERE id = %d', Db::table( 'h5p_libraries' ), $to_library_id );
		if ( self::has_upgrade_script( (string) $target['name'], (int) $target['major_version'], (int) $target['minor_version'] ) ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'  => 'needs_upgrade_script',
					'content' => $content_id,
					'library' => $to_library_id,
				)
			);
		}
		$metadata = array();
		foreach ( array( 'title', 'authors', 'source', 'license', 'license_version', 'license_extras', 'year_from', 'year_to', 'changes', 'author_comments', 'default_language', 'a11y_title' ) as $column ) {
			$metadata[ $column ] = $row[ $column ];
		}
		self::apply( $content_id, $to_library_id, '{"params":' . $row['parameters'] . ',"metadata":' . \H5PMetadata::toJSON( (object) $metadata ) . '}', $actor );
		return true;
	}

	private static function check_target( int $library_id, int $to_library_id ): void {
		$from = Db::row( 'SELECT name, major_version, minor_version FROM %i WHERE id = %d', Db::table( 'h5p_libraries' ), $library_id );
		$to   = Db::row( 'SELECT name, major_version, minor_version FROM %i WHERE id = %d', Db::table( 'h5p_libraries' ), $to_library_id );
		if ( null === $from || null === $to ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'library' => null === $from ? $library_id : $to_library_id ) );
		}
		$newer = (int) $to['major_version'] > (int) $from['major_version'] || ( (int) $to['major_version'] === (int) $from['major_version'] && (int) $to['minor_version'] > (int) $from['minor_version'] );
		if ( $from['name'] !== $to['name'] || ! $newer ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason' => 'target',
					'from'   => $library_id,
					'to'     => $to_library_id,
				)
			);
		}
	}
}
