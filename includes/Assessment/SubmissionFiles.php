<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Lesson\ProtectedFiles;

defined( 'ABSPATH' ) || exit;

final class SubmissionFiles {

	public static function is_submission_file( int $attachment_id ): bool {
		if ( $attachment_id <= 0 ) {
			return false;
		}
		$file = (string) get_attached_file( $attachment_id, true );
		return '' !== $file && str_starts_with( wp_normalize_path( $file ), trailingslashit( wp_normalize_path( ProtectedFiles::submissions_dir() ) ) );
	}

	public static function resolve( int $submission_id, int $attachment_id, int $viewer_id ): array {
		$out = array(
			'status' => 404,
			'file'   => '',
			'mime'   => '',
			'name'   => '',
		);
		if ( $viewer_id <= 0 || $attachment_id <= 0 ) {
			return $out;
		}
		$service = Services::assignments();
		$row     = $service->get_row( $submission_id );
		if ( null === $row || ( (int) $row['user_id'] !== $viewer_id && ! $service->can_grade( $viewer_id, $row ) ) ) {
			return $out;
		}
		$listed = array_merge( AssignmentService::files_of( $row['files'] ?? null ), AssignmentService::files_of( $row['staff_files'] ?? null ) );
		if ( ! in_array( $attachment_id, array_column( $listed, 'id' ), true ) ) {
			return $out;
		}
		$path = (string) get_attached_file( $attachment_id );
		if ( '' === $path || ! is_file( $path ) ) {
			return $out;
		}
		$type = wp_check_filetype( $path );
		return array(
			'status' => 200,
			'file'   => $path,
			'mime'   => '' !== (string) $type['type'] ? (string) $type['type'] : (string) get_post_mime_type( $attachment_id ),
			'name'   => wp_basename( $path ),
		);
	}

	public static function purge_user( $user_id ): int {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return 0;
		}
		global $wpdb;
		$own   = array();
		$staff = array();
		foreach ( Db::rows( 'SELECT files, staff_files FROM %i WHERE user_id = %d AND (files IS NOT NULL OR staff_files IS NOT NULL) ORDER BY id', Db::table( 'submissions' ), $user_id ) as $row ) {
			foreach ( AssignmentService::files_of( $row['files'] ) as $file ) {
				$own[ $file['id'] ] = true;
			}
			foreach ( AssignmentService::files_of( $row['staff_files'] ) as $file ) {
				$staff[ $file['id'] ] = true;
			}
		}
		$gone = 0;
		foreach ( array_keys( $own ) as $id ) {
			$post = get_post( $id );
			if ( $post instanceof \WP_Post && 'attachment' === $post->post_type && (int) $post->post_author === $user_id && false !== wp_delete_attachment( $id, true ) ) {
				++$gone;
			}
		}
		foreach ( array_keys( $staff ) as $id ) {
			if ( isset( $own[ $id ] ) || ! self::is_submission_file( $id ) ) {
				continue;
			}
			$other = Db::value( 'SELECT 1 FROM %i WHERE user_id <> %d AND (staff_files LIKE %s OR files LIKE %s) LIMIT 1', Db::table( 'submissions' ), $user_id, '%' . $wpdb->esc_like( '"id":' . $id . ',' ) . '%', '%' . $wpdb->esc_like( '"id":' . $id . ',' ) . '%' );
			if ( null === $other && false !== wp_delete_attachment( $id, true ) ) {
				++$gone;
			}
		}
		return $gone;
	}
}
