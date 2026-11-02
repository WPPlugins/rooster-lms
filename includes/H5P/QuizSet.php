<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class QuizSet {

	public const VERSION = 1;

	public const URL = 'https://rooster.systems/wp-content/uploads/rooster-demo-content/rooster-h5p-quiz-set-1.h5p';

	public const SHA256 = 'd5d61bedb65a200f2b5a86680ebb81daf9ac45029f0a9ff2072cd7e95b577d41';

	public const SIZE = 1271351;

	public const TYPES = array(
		'H5P.MultiMediaChoice'             => array( 0, 3, 77 ),
		'H5P.ImageHotspotQuestion'         => array( 1, 8, 34 ),
		'H5P.ImageMultipleHotspotQuestion' => array( 1, 0, 1 ),
		'H5P.Summary'                      => array( 1, 10, 32 ),
		'H5P.Dictation'                    => array( 1, 3, 3 ),
		'H5P.Essay'                        => array( 1, 5, 20 ),
		'H5P.ArithmeticQuiz'               => array( 1, 1, 25 ),
	);

	public const MAX_BYTES = 33554432;

	public const FILTER = 'rooster_lms_h5p_quiz_set';

	public static function definition(): array {
		$set = array(
			'version' => self::VERSION,
			'url'     => self::URL,
			'sha256'  => self::SHA256,
			'size'    => self::SIZE,
			'types'   => self::TYPES,
		);
		$filtered = apply_filters( 'rooster_lms_h5p_quiz_set', $set );
		if ( ! is_array( $filtered ) ) {
			return $set;
		}
		$out            = array_merge( $set, array_intersect_key( $filtered, $set ) );
		$out['version'] = (int) $out['version'];
		$out['url']     = (string) $out['url'];
		$out['sha256']  = strtolower( (string) $out['sha256'] );
		$out['size']    = (int) $out['size'];
		$out['types']   = is_array( $out['types'] ) ? $out['types'] : self::TYPES;
		return $out;
	}

	public static function status(): array {
		$set       = self::definition();
		$installed = Engine::available() ? Libraries::installed_versions() : array();
		$have      = array();
		$missing   = array();
		foreach ( $set['types'] as $name => $version ) {
			$row = $installed[ $name ] ?? null;
			if ( null !== $row && array( (int) $row[0], (int) $row[1], (int) $row[2] ) >= array( (int) $version[0], (int) $version[1], (int) $version[2] ) ) {
				$have[] = (string) $name;
			} else {
				$missing[] = (string) $name;
			}
		}
		return array(
			'version'   => $set['version'],
			'url'       => $set['url'],
			'size'      => $set['size'],
			'installed' => $have,
			'missing'   => $missing,
			'complete'  => array() === $missing,
		);
	}

	public static function install( Actor $actor, string $url = '' ): array {
		if ( ! Engine::available() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'engine' ) );
		}
		$set  = self::definition();
		$url  = '' !== trim( $url ) ? trim( $url ) : $set['url'];
		$temp = Paths::dir( 'temp' ) . '/quiz-set-' . wp_generate_password( 12, false ) . '.h5p';
		wp_mkdir_p( dirname( $temp ) );
		try {
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => 120,
					'stream'              => true,
					'filename'            => $temp,
					'limit_response_size' => self::MAX_BYTES,
					'headers'             => array( 'Accept' => 'application/zip, application/octet-stream' ),
				)
			);
			if ( is_wp_error( $response ) ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason'  => 'download',
						'url'     => $url,
						'message' => $response->get_error_message(),
					)
				);
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code >= 300 || ! is_file( $temp ) ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'download',
						'url'    => $url,
						'status' => $code,
					)
				);
			}
			$size = (int) filesize( $temp );
			if ( ( $set['size'] > 0 && $size !== $set['size'] ) || hash_file( 'sha256', $temp ) !== $set['sha256'] ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'checksum',
						'url'    => $url,
						'size'   => $size,
					)
				);
			}
			$result = Libraries::install_from_package( $temp, $actor, true, Framework::SOURCE_SET );
			Catalogue::reset();
			return array(
				'version'   => $set['version'],
				'installed' => (int) $result['installed'],
				'updated'   => (int) $result['updated'],
				'messages'  => $result['messages'],
				'status'    => self::status(),
			);
		} finally {
			if ( is_file( $temp ) ) {
				wp_delete_file( $temp );
			}
		}
	}
}
