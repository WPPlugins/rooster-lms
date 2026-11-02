<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Live\RecordingStore;

defined( 'ABSPATH' ) || exit;

final class ProtectedFiles {

	public const MAX_RECORDING = 4294967296;

	public static function materials_dir(): string {
		return dirname( RecordingStore::dir() ) . '/materials';
	}

	public static function max_recording(): int {
		return max( 1, (int) apply_filters( 'rooster_lms_recording_max_bytes', self::MAX_RECORDING ) );
	}

	public static function submissions_dir(): string {
		return dirname( RecordingStore::dir() ) . '/submissions';
	}

	public static function store_material( string $tmp, string $name, int $user_id, string $folder = 'materials' ): int {
		$base = 'submissions' === $folder ? self::submissions_dir() : self::materials_dir();
		$name = sanitize_file_name( $name );
		$size = is_file( $tmp ) ? (int) filesize( $tmp ) : 0;
		if ( $size <= 0 || $size > wp_max_upload_size() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'size' ) );
		}
		$check = wp_check_filetype_and_ext( $tmp, $name, get_allowed_mime_types( $user_id > 0 ? $user_id : null ) );
		$ext   = (string) ( $check['ext'] ?? '' );
		$type  = (string) ( $check['type'] ?? '' );
		if ( '' === $ext || '' === $type ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type' ) );
		}
		if ( '' !== (string) ( $check['proper_filename'] ?? '' ) ) {
			$name = (string) $check['proper_filename'];
		}
		RecordingStore::ensure();
		$dir = $base . '/' . gmdate( 'Y/m' );
		if ( ! wp_mkdir_p( $dir ) ) {
			DomainError::raise( ErrorCode::FILE_REJECTED, array( 'reason' => 'write' ) );
		}
		self::index( $base );
		$file = $dir . '/' . wp_unique_filename( $dir, self::random_part() . '-' . $name );
		if ( ! self::move( $tmp, $file ) ) {
			DomainError::raise( ErrorCode::FILE_REJECTED, array( 'reason' => 'write' ) );
		}
		$id = wp_insert_attachment(
			array(
				'post_mime_type' => $type,
				'post_title'     => sanitize_text_field( (string) pathinfo( $name, PATHINFO_FILENAME ) ),
				'post_content'   => '',
				'post_status'    => 'private',
				'post_author'    => max( 0, $user_id ),
			),
			$file,
			0,
			true
		);
		if ( is_wp_error( $id ) || (int) $id <= 0 ) {
			wp_delete_file( $file );
			DomainError::raise( ErrorCode::FILE_REJECTED, array( 'reason' => 'write' ) );
		}
		return (int) $id;
	}

	public static function is_protected( int $attachment_id ): bool {
		if ( $attachment_id <= 0 ) {
			return false;
		}
		$file = (string) get_attached_file( $attachment_id, true );
		return '' !== $file && str_starts_with( wp_normalize_path( $file ), trailingslashit( wp_normalize_path( dirname( RecordingStore::dir() ) ) ) );
	}

	public static function make_existing_private(): int {
		global $wpdb;
		$like = $wpdb->esc_like( trailingslashit( dirname( RecordingStore::FOLDER ) ) ) . '%';
		$ids  = array_map(
			'intval',
			Db::col(

					'SELECT p.ID FROM %i p JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = %s AND p.post_status = %s AND m.meta_value LIKE %s ORDER BY p.ID',
					$wpdb->posts,
					$wpdb->postmeta,
					'_wp_attached_file',
					'attachment',
					'inherit',
					$like

			)
		);
		if ( array() === $ids ) {
			return 0;
		}
		Db::query( 'UPDATE %i SET post_status = %s WHERE post_type = %s AND post_status = %s AND ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->posts, 'private', 'attachment', 'inherit' ), $ids ) );
		foreach ( $ids as $id ) {
			clean_post_cache( $id );
		}
		return count( $ids );
	}

	public static function append_chunk( int $occurrence_id, int $user_id, string $upload_id, int $index, int $total, string $name, string $tmp ): string {
		$name = sanitize_file_name( $name );
		if ( 1 !== preg_match( '/^[0-9a-f]{16,64}$/', $upload_id ) || $index < 0 || $total < 1 || $index >= $total || $total > 100000 || null === RecordingStore::mime( $name ) || ! is_file( $tmp ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => null === RecordingStore::mime( $name ) && '' !== $name ? 'type' : 'upload' ) );
		}
		RecordingStore::ensure();
		$parts = RecordingStore::dir() . '/.parts';
		if ( ! wp_mkdir_p( $parts ) ) {
			DomainError::raise( ErrorCode::FILE_REJECTED, array( 'reason' => 'write' ) );
		}
		self::index( $parts );
		$base = $parts . '/' . $occurrence_id . '-' . $user_id . '-' . $upload_id;
		$part = $base . '.part';
		$meta = $base . '.json';
		if ( 0 === $index ) {
			self::sweep( $parts );
			wp_delete_file( $part );
			$state = array(
				'next'  => 0,
				'total' => $total,
				'name'  => $name,
			);
		} else {
			$state = is_file( $meta ) ? wp_json_file_decode( $meta, array( 'associative' => true ) ) : null;
			if ( ! is_array( $state ) || (int) $state['next'] !== $index || (int) $state['total'] !== $total || (string) $state['name'] !== $name || ! is_file( $part ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'upload' ) );
			}
		}
		$size = ( is_file( $part ) ? (int) filesize( $part ) : 0 ) + (int) filesize( $tmp );
		if ( $size > self::max_recording() ) {
			self::discard( $base );
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'size' ) );
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions -- appends an upload chunk to its part file by streams: WP_Filesystem has no append, and reading the part file whole would hold up to the recording limit in memory.
		$in  = fopen( $tmp, 'rb' );
		$out = fopen( $part, 0 === $index ? 'wb' : 'ab' );
		if ( false === $in || false === $out ) {
			DomainError::raise( ErrorCode::FILE_REJECTED, array( 'reason' => 'write' ) );
		}
		stream_copy_to_stream( $in, $out );
		fclose( $in );
		fclose( $out );
		// phpcs:enable WordPress.WP.AlternativeFunctions
		$state['next'] = $index + 1;
		\RoosterLMS\Core\Files::put( $meta, (string) wp_json_encode( $state ) );
		if ( $index + 1 < $total ) {
			return '';
		}
		if ( function_exists( 'finfo_open' ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );
			$mime  = false === $finfo ? '' : (string) finfo_file( $finfo, $part );
			if ( false !== $finfo ) {
				finfo_close( $finfo );
			}
			if ( ! str_starts_with( $mime, 'video/' ) && ! str_starts_with( $mime, 'audio/' ) && ! in_array( $mime, array( 'application/octet-stream', 'application/ogg' ), true ) ) {
				self::discard( $base );
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type' ) );
			}
		}
		$sub = gmdate( 'Y/m' );
		$dir = RecordingStore::dir() . '/' . $sub;
		if ( ! wp_mkdir_p( $dir ) ) {
			DomainError::raise( ErrorCode::FILE_REJECTED, array( 'reason' => 'write' ) );
		}
		$final = wp_unique_filename( $dir, $occurrence_id . '-' . self::random_part() . '-' . $name );
		if ( ! self::move( $part, $dir . '/' . $final ) ) {
			DomainError::raise( ErrorCode::FILE_REJECTED, array( 'reason' => 'write' ) );
		}
		wp_delete_file( $meta );
		return $sub . '/' . $final;
	}

	private static function random_part(): string {
		return bin2hex( random_bytes( 8 ) );
	}

	public static function delete_recording( string $relative ): void {
		$path = RecordingStore::resolve( $relative );
		if ( '' !== $path ) {
			wp_delete_file( $path );
		}
	}

	private static function move( string $from, string $to ): bool {
		return \RoosterLMS\Core\Files::move( $from, $to );
	}

	private static function index( string $dir ): void {
		if ( ! file_exists( $dir . '/index.html' ) ) {
			\RoosterLMS\Core\Files::put( $dir . '/index.html', '' );
		}
	}

	private static function discard( string $base ): void {
		wp_delete_file( $base . '.part' );
		wp_delete_file( $base . '.json' );
	}

	private static function sweep( string $parts ): void {
		foreach ( array_merge( (array) glob( $parts . '/*.part' ), (array) glob( $parts . '/*.json' ) ) as $file ) {
			if ( is_string( $file ) && is_file( $file ) && filemtime( $file ) < time() - DAY_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}
	}
}
