<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Enrolment\AccessDecision;
use RoosterLMS\Enrolment\AccessReason;
use RoosterLMS\Enrolment\ChangeResult;

defined( 'ABSPATH' ) || exit;

final class Errors {

	public static function domain( DomainError $e ): \WP_Error {
		$data = array( 'status' => $e->error->http_status() );
		foreach ( $e->data as $key => $value ) {
			if ( ! is_string( $key ) || 'status' === $key ) {
				continue;
			}
			if ( is_scalar( $value ) || null === $value ) {
				$data[ $key ] = $value;
			} elseif ( is_array( $value ) && array_is_list( $value ) && array() === array_filter( $value, static fn( $v ): bool => ! is_scalar( $v ) ) ) {
				$data[ $key ] = $value;
			}
		}
		$message = $e->error->message();
		if ( ErrorCode::FORBIDDEN === $e->error && 'shared_person' === ( $e->data['reason'] ?? null ) ) {
			$message = \RoosterLMS\Orgs\AccommodationService::shared_person_message();
		}
		if ( ErrorCode::COURSE_NOT_ACTIVE === $e->error && \RoosterLMS\Enrolment\AccessReason::COURSE_ARCHIVED->value === ( $e->data['reason'] ?? null ) ) {
			$message = __( 'This course is archived: it takes no new invitations or learners. Unarchive it first.', 'rooster-lms' );
		}
		if ( ErrorCode::INVALID === $e->error && 'required' === ( $e->data['reason'] ?? null ) ) {
			$message = \RoosterLMS\Assessment\Requirement::message( (array) ( $e->data['questions'] ?? array() ) );
		}
		if ( ErrorCode::IN_USE === $e->error ) {
			$uses         = \RoosterLMS\Domain\Uses::of_error( $e );
			$message      = \RoosterLMS\Domain\Uses::message( $uses['name'], $uses['uses'] );
			$data['uses'] = array_column( $uses['uses'], 'label' );
		}
		if ( \RoosterLMS\Live\ProviderErrors::is_provider( $e ) ) {
			$message = \RoosterLMS\Live\ProviderErrors::message( $e, $message );
			unset( $data['help_url'] );
			$help = \RoosterLMS\Live\ProviderErrors::help_url( $e );
			if ( '' !== $help ) {
				$data['help_url'] = $help;
			}
		}
		return new \WP_Error( $e->error->value, $message, $data );
	}

	public static function needs_confirmation( ChangeResult $result ): \WP_Error {
		return new \WP_Error(
			ErrorCode::NEEDS_CONFIRMATION->value,
			ErrorCode::NEEDS_CONFIRMATION->message(),
			array(
				'status'         => ErrorCode::NEEDS_CONFIRMATION->http_status(),
				'confirm'        => $result->confirm,
				'learners'       => $result->learners,
				'grants_removed' => $result->grants_removed,
			)
		);
	}

	public static function file_rejected( string $reason, int $status = 422 ): \WP_Error {
		return new \WP_Error(
			ErrorCode::FILE_REJECTED->value,
			ErrorCode::FILE_REJECTED->message(),
			array(
				'status' => $status,
				'reason' => $reason,
			)
		);
	}

	public static function message_for( string $code ): ?string {
		if ( 'rest_not_logged_in' === $code ) {
			return __( 'You must be logged in to do that.', 'rooster-lms' );
		}
		$known = ErrorCode::tryFrom( $code );
		return null === $known ? null : $known->message();
	}

	public static function db( ?DbError $e = null ): \WP_Error {
		unset( $e );
		return new \WP_Error( ErrorCode::DB->value, ErrorCode::DB->message(), array( 'status' => ErrorCode::DB->http_status() ) );
	}

	public static function not_logged_in(): \WP_Error {
		return new \WP_Error( 'rest_not_logged_in', (string) self::message_for( 'rest_not_logged_in' ), array( 'status' => 401 ) );
	}

	public static function forbidden(): \WP_Error {
		return new \WP_Error( ErrorCode::FORBIDDEN->value, ErrorCode::FORBIDDEN->message(), array( 'status' => 403 ) );
	}

	public static function not_found(): \WP_Error {
		return new \WP_Error( ErrorCode::NOT_FOUND->value, ErrorCode::NOT_FOUND->message(), array( 'status' => 404 ) );
	}

	public static function access( AccessDecision $decision, bool $viewer ): \WP_Error {
		if ( AccessReason::NOT_LOGGED_IN === $decision->reason ) {
			return self::not_logged_in();
		}
		if ( ! $viewer ) {
			return self::not_found();
		}
		$code = match ( $decision->reason ) {
			AccessReason::NOT_OPEN => ErrorCode::NOT_OPEN,
			AccessReason::NOT_ENROLLED, AccessReason::ENROLMENT_ENDED, AccessReason::ENROLMENT_EXPIRED => ErrorCode::NOT_ENROLLED,
			AccessReason::LOCKED_SEQUENCE, AccessReason::LOCKED_DATE, AccessReason::LOCKED_PREREQUISITE, AccessReason::NOT_LAUNCHED => ErrorCode::LOCKED,
			AccessReason::COURSE_NOT_ACTIVE => ErrorCode::COURSE_NOT_ACTIVE,
			AccessReason::COURSE_NOT_FOUND, AccessReason::ITEM_NOT_FOUND, AccessReason::ITEM_REMOVED, AccessReason::NOT_VISIBLE => ErrorCode::NOT_FOUND,
			default => ErrorCode::FORBIDDEN,
		};
		return new \WP_Error(
			$code->value,
			$code->message(),
			array(
				'status' => $code->http_status(),
				'reason' => $decision->reason->value,
			)
		);
	}
}
