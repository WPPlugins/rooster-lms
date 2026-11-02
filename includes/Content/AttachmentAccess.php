<?php

namespace RoosterLMS\Content;

use RoosterLMS\Assessment\SubmissionFiles;
use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Users;
use RoosterLMS\Live\Lesson\ProtectedFiles;

defined( 'ABSPATH' ) || exit;

final class AttachmentAccess {

	public static function can_use( ?int $user_id, int $attachment_id, bool $protected_ok = false ): bool {
		if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) || self::is_submission_file( $attachment_id ) ) {
			return false;
		}
		$protected = ProtectedFiles::is_protected( $attachment_id );
		if ( $protected && ! $protected_ok ) {
			return false;
		}
		$ext = self::extension( $attachment_id );
		if ( ! in_array( $ext, (array) Settings::get( 'course_file_types' ), true ) ) {
			return false;
		}
		if ( null === $user_id ) {
			return true;
		}
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( (int) get_post_field( 'post_author', $attachment_id, 'raw' ) === $user_id ) {
			return true;
		}
		if ( Users::can( $user_id, 'edit_post', $attachment_id ) ) {
			return true;
		}
		$parent = (int) get_post_field( 'post_parent', $attachment_id, 'raw' );
		if ( $parent > 0 && Users::can( $user_id, 'edit_post', $parent ) ) {
			return true;
		}
		if ( $protected || 'private' === get_post_field( 'post_status', $attachment_id, 'raw' ) ) {
			return false;
		}
		return in_array( $ext, (array) Settings::get( 'library_open_types' ), true ) && Users::can( $user_id, 'upload_files' );
	}

	public static function is_submission_file( int $attachment_id ): bool {
		return SubmissionFiles::is_submission_file( $attachment_id );
	}

	public static function extension( int $attachment_id ): string {
		$ext = strtolower( (string) pathinfo( (string) get_attached_file( $attachment_id, true ), PATHINFO_EXTENSION ) );
		if ( '' === $ext ) {
			$mime = (string) get_post_mime_type( $attachment_id );
			foreach ( wp_get_mime_types() as $exts => $type ) {
				if ( $type === $mime ) {
					$ext = strtok( $exts, '|' );
					break;
				}
			}
		}
		return (string) $ext;
	}

	public static function check( ?int $user_id, int $attachment_id, string $reason = 'attachment', bool $protected_ok = false ): void {
		if ( ! self::can_use( $user_id, $attachment_id, $protected_ok ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => $reason ) );
		}
	}
}
