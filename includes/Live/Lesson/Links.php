<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\JoinRoute;
use RoosterLMS\Live\Session;
use RoosterLMS\Materials\Material;
use RoosterLMS\Routing\Urls;

defined( 'ABSPATH' ) || exit;

final class Links {

	public const MATERIAL = 'rl_material';

	public const RECORDING = 'rl_recording';

	public const HOST = 'rl_live_host';

	public const GO = 'rl_live_go';

	public const CHECKIN = 'rl_checkin';

	public const COURSE_FILE = 'rl_course_file';

	public const SUBMISSION_FILE = 'rl_submission_file';

	public const SUBMISSION_FILE_ID = 'rl_file';

	public const NONCE_MATERIAL = 'rooster_lms_material_';

	public const NONCE_RECORDING = 'rooster_lms_recording_';

	public const NONCE_HOST = 'rooster_lms_live_host_';

	public const NONCE_COURSE_FILE = 'rooster_lms_course_file_';

	public const NONCE_SUBMISSION_FILE = 'rooster_lms_submission_file_';

	public static function unit( int $unit_id, int $course_id = 0 ): string {
		if ( $unit_id <= 0 ) {
			return '';
		}
		if ( $course_id <= 0 ) {
			$course_id = (int) ( Services::curriculum_repo()->course_ids_for_units( array( $unit_id ) )[0] ?? 0 );
		}
		$lang        = \RoosterLMS\I18n\Switcher::current();
		$course_post = $course_id > 0 ? Urls::course_post( $course_id, $lang ) : 0;
		$unit_post   = Services::posts()->for_objects( ObjectType::UNIT, array( $unit_id ), $lang )[ $unit_id ] ?? 0;
		$url         = Urls::build( $course_post, (int) $unit_post );
		if ( '' === $url && $unit_post > 0 ) {
			$url = Services::posts()->permalink( (int) $unit_post );
		}
		return $url;
	}

	public static function session( Session $s ): string {
		$url = $s->unit_id > 0 ? self::unit( $s->unit_id, $s->course_id ) : '';
		return '' !== $url ? $url : JoinRoute::context_url( $s );
	}

	public static function material( Material $m ): string {
		if ( ! $m->is_file() ) {
			return $m->url;
		}
		return add_query_arg(
			array(
				self::MATERIAL => $m->id,
				'_wpnonce'     => wp_create_nonce( self::NONCE_MATERIAL . $m->id ),
			),
			home_url( '/' )
		);
	}

	public static function course_file( int $file_id, bool $nonce = true ): string {
		$args = array( self::COURSE_FILE => $file_id );
		if ( $nonce ) {
			$args['_wpnonce'] = wp_create_nonce( self::NONCE_COURSE_FILE . $file_id );
		}
		return add_query_arg( $args, home_url( '/' ) );
	}

	public static function submission_file( int $submission_id, int $attachment_id ): string {
		return add_query_arg(
			array(
				self::SUBMISSION_FILE    => $submission_id,
				self::SUBMISSION_FILE_ID => $attachment_id,
				'_wpnonce'               => wp_create_nonce( self::NONCE_SUBMISSION_FILE . $submission_id . '_' . $attachment_id ),
			),
			home_url( '/' )
		);
	}

	public static function recording( int $occurrence_id ): string {
		return add_query_arg(
			array(
				self::RECORDING => $occurrence_id,
				'_wpnonce'      => wp_create_nonce( self::NONCE_RECORDING . $occurrence_id ),
			),
			home_url( '/' )
		);
	}

	public static function host( Session $s, bool $studio = false ): string {
		$args = array(
			self::HOST => $s->id,
			'_wpnonce' => wp_create_nonce( self::NONCE_HOST . $s->id ),
		);
		if ( $studio ) {
			$args['studio'] = 1;
		}
		return add_query_arg( $args, home_url( '/' ) );
	}

	public static function personal_join( int $user_id, int $session_id ): string {
		return add_query_arg( self::GO, Tokens::join( $user_id, $session_id ), home_url( '/' ) );
	}

	public static function checkin( Session $s, string $token ): string {
		return add_query_arg( self::CHECKIN, rawurlencode( $token ), self::session( $s ) );
	}

	public static function token_arg( string $key ): string {
		$raw = \RoosterLMS\UI\TableRequest::get( $key );
		$raw = is_string( $raw ) ? sanitize_text_field( $raw ) : '';
		return 1 === preg_match( '/^[A-Za-z0-9.]{1,200}$/', $raw ) ? $raw : '';
	}
}
