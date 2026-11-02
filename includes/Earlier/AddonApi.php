<?php

namespace RoosterLMS\Earlier;

use RoosterLMS\Consent\ConsentSource;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Crypto;

defined( 'ABSPATH' ) || exit;

final class AddonApi {

	public static function send_now( $result, $course_id = 0, $unit_id = 0, $texts = array(), $options = array(), $saver = 0 ) {
		if ( null !== $result ) {
			return $result;
		}
		$saver = (int) $saver;
		if ( $saver <= 0 || ! get_userdata( $saver ) instanceof \WP_User ) {
			return array(
				'error'  => ErrorCode::INVALID->value,
				'reason' => 'saver',
			);
		}
		$options = is_array( $options ) ? $options : array();
		unset( $options['send_at'] );
		try {
			return EarlierService::send( Target::of( (int) $course_id, (int) $unit_id ), is_array( $texts ) ? $texts : array(), Actor::admin( $saver ), $options );
		} catch ( DomainError $e ) {
			return array(
				'error'  => $e->error->value,
				'reason' => (string) ( $e->data['reason'] ?? '' ),
			);
		}
	}

	public static function consent_write( $changed, $user_id = 0, $yes = false, $source = '' ) {
		if ( null !== $changed ) {
			return $changed;
		}
		$from = ConsentSource::from_slug( is_string( $source ) ? $source : '' );
		try {
			return Services::consent()->set_offers( (int) $user_id, (bool) $yes, null === $from || ConsentSource::NONE === $from ? ConsentSource::IMPORT : $from, Actor::system() );
		} catch ( DomainError $e ) {
			unset( $e );
			return false;
		}
	}

	public static function seal( $sealed, $plain = '' ) {
		if ( is_string( $sealed ) && '' !== $sealed ) {
			return $sealed;
		}
		return Crypto::seal( is_string( $plain ) ? $plain : '' );
	}

	public static function open( $plain, $sealed = '' ) {
		if ( is_string( $plain ) && '' !== $plain ) {
			return $plain;
		}
		return Crypto::open( is_string( $sealed ) ? $sealed : '' );
	}
}
