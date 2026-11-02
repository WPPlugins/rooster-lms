<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Persons\PersonCaps;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\Persons\Schemas;
use RoosterLMS\Persons\SocialKind;

defined( 'ABSPATH' ) || exit;

abstract class PersonsBase extends Controller {

	protected static function schema_of( string $name ): callable {
		return static fn(): array => Schemas::get( $name );
	}

	public function can_pick( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( 'rooster_lms_pick_persons' );
	}

	public function can_manage( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( PersonCaps::SITE_CAP );
	}

	protected function object_can( bool $exists, string $cap, ...$args ) {
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		if ( ! $exists ) {
			return current_user_can( 'rooster_lms_pick_persons' ) ? Errors::not_found() : Errors::forbidden();
		}
		return $this->can( $cap, ...$args );
	}

	protected static function pending(): never {
		DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'pending' ) );
	}

	protected static function person_exists( \WP_REST_Request $request ): bool {
		return null !== Services::person_repo()->get( self::int( $request, 'id' ) );
	}

	protected static function group_exists( \WP_REST_Request $request ): bool {
		return null !== Services::person_repo()->group( self::int( $request, 'id' ) );
	}

	protected static function text( string $description, int $max, $mode ): array {
		$arg = array(
			'description'       => $description,
			'type'              => true === $mode ? 'string' : array( 'string', 'null' ),
			'maxLength'         => $max,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => static fn( $value ) => null === $value ? null : Args::sanitize_text( $value ),
		);
		if ( true === $mode ) {
			$arg['required']  = true;
			$arg['minLength'] = 1;
		} else {
			$arg['default'] = is_string( $mode ) ? $mode : null;
		}
		return $arg;
	}

	protected static function optional_ref( string $description, bool $patch ): array {
		return Args::schema(
			array(
				'description' => $description,
				'type'        => $patch ? array( 'integer', 'null' ) : 'integer',
				'minimum'     => 0,
				'default'     => $patch ? null : 0,
			)
		);
	}

	protected static function flag( string $description, ?bool $default_value ): array {
		return Args::schema(
			array(
				'description' => $description,
				'type'        => null === $default_value ? array( 'boolean', 'null' ) : 'boolean',
				'default'     => $default_value,
			)
		);
	}

	protected static function state( array $values, ?string $default_value, string $description ): array {
		return Args::schema(
			array(
				'description' => $description,
				'type'        => null === $default_value ? array( 'string', 'null' ) : 'string',
				'enum'        => null === $default_value ? array_merge( $values, array( null ) ) : array_merge( array( '' ), $values ),
				'default'     => $default_value,
			)
		);
	}

	protected static function text_lang(): array {
		$arg                = Args::lang();
		$arg['description'] = __( 'Language the names and texts of this write are written in (BCP 47 code). Default: the site\'s default language.', 'rooster-lms' );
		return $arg;
	}

	protected static function expect(): array {
		return Args::schema(
			array(
				'description' => __( 'The hash of the set this change was made on (from the last answer); another current set answers 409 rooster_lms_conflict with the fresh set.', 'rooster-lms' ),
				'type'        => 'string',
				'pattern'     => '^([0-9a-f]{16})?$',
				'default'     => '',
			)
		);
	}

	protected static function rows( bool $by_target ): array {
		$date       = array(
			'type'    => array( 'string', 'null' ),
			'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$',
		);
		$properties = array(
			'role_id'   => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'label'     => array(
				'type'      => 'string',
				'maxLength' => 190,
			),
			'starts_on' => $date,
			'ends_on'   => $date,
			'state'     => array(
				'type' => 'string',
				'enum' => array( 'active', 'archived' ),
			),
		);
		if ( $by_target ) {
			$properties = array(
				'target_type' => array(
					'type' => 'string',
					'enum' => PersonTarget::slugs(),
				),
				'target_id'   => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			) + $properties;
			$required   = array( 'target_type', 'target_id' );
		} else {
			$properties = array(
				'person_id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			) + $properties;
			$required   = array( 'person_id' );
		}
		return Args::schema(
			array(
				'description' => $by_target ? __( 'The person\'s links, each with its target, role, label and term.', 'rooster-lms' ) : __( 'The persons in their order, each with role, label and term.', 'rooster-lms' ),
				'type'        => 'array',
				'maxItems'    => \RoosterLMS\Persons\LinkService::MAX_ROWS,
				'items'       => array(
					'type'                 => 'object',
					'properties'           => $properties,
					'required'             => $required,
					'additionalProperties' => false,
				),
				'required'    => true,
			)
		);
	}

	protected static function social( bool $patch ): array {
		return Args::schema(
			array(
				'description' => __( 'Web and social links: kind and address.', 'rooster-lms' ),
				'type'        => $patch ? array( 'array', 'null' ) : 'array',
				'maxItems'    => SocialKind::MAX,
				'items'       => array(
					'type'                 => 'object',
					'properties'           => array(
						'kind' => array(
							'type' => 'string',
							'enum' => SocialKind::values(),
						),
						'url'  => array(
							'type'      => 'string',
							'format'    => 'uri',
							'maxLength' => SocialKind::URL_MAX,
						),
					),
					'required'             => array( 'kind', 'url' ),
					'additionalProperties' => false,
				),
				'default'     => $patch ? null : array(),
			)
		);
	}

	protected static function field_names( array $fields ): array {
		$properties = array();
		foreach ( $fields as $field => $max ) {
			$properties[ $field ] = array(
				'type'      => 'string',
				'maxLength' => $max,
			);
		}
		return array(
			'description'          => __( 'Translations by language code: the fields in that language; an empty value removes that translation.', 'rooster-lms' ),
			'type'                 => array( 'object', 'null' ),
			'additionalProperties' => array(
				'type'                 => 'object',
				'properties'           => $properties,
				'additionalProperties' => false,
			),
			'default'              => null,
			'validate_callback'    => array( Args::class, 'validate_names' ),
			'sanitize_callback'    => static fn( $value ) => null === $value ? null : (array) $value,
		);
	}
}
