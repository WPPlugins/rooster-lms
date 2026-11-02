<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Categories\CourseOrder;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Orgs\MemberRole;

defined( 'ABSPATH' ) || exit;

final class Args {

	public const REPORT_ORDERBY = array( 'name', 'status', 'percent', 'completed_at', 'enrolled_at' );

	public const STATUS_FILTER = array( 'all', 'not_started', 'in_progress', 'completed' );

	public static function strict( string $path, array $endpoints ): array {
		preg_match_all( '/\(\?P<(\w+)>([^)]*)\)/', $path, $m, PREG_SET_ORDER );
		foreach ( $endpoints as $i => $endpoint ) {
			if ( ! is_array( $endpoint ) || ! isset( $endpoint['methods'] ) ) {
				continue;
			}
			$args = isset( $endpoint['args'] ) && is_array( $endpoint['args'] ) ? $endpoint['args'] : array();
			$args += array( 'lang' => self::lang() );
			foreach ( $m as $param ) {
				$args[ $param[1] ] = array_merge(
					$args[ $param[1] ] ?? array(
						'description' => '',
						'type'        => str_contains( $param[2], '\d' ) ? 'integer' : 'string',
					),
					array( 'required' => true )
				);
			}
			foreach ( $args as $name => $arg ) {
				$arg += array(
					'validate_callback' => 'rest_validate_request_arg',
					'sanitize_callback' => 'rest_sanitize_request_arg',
				);
				if ( empty( $arg['required'] ) && ! array_key_exists( 'default', $arg ) ) {
					$arg['default'] = null;
				}
				$args[ $name ] = $arg;
			}
			$endpoints[ $i ]['args'] = $args;
		}
		return $endpoints;
	}

	public static function schema( array $schema ): array {
		return array_merge(
			array(
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'rest_sanitize_request_arg',
			),
			$schema
		);
	}

	public static function lang(): array {
		return array(
			'description'       => __( 'Language of titles and links (BCP 47 code). Default: the current language.', 'rooster-lms' ),
			'type'              => 'string',
			'default'           => '',
			'maxLength'         => 35,
			'validate_callback' => array( self::class, 'validate_lang' ),
			'sanitize_callback' => array( self::class, 'sanitize_lang' ),
		);
	}

	public static function validate_lang( $value, $request, $param ) {
		$valid = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $valid ) {
			return $valid;
		}
		if ( '' === $value ) {
			return true;
		}
		$code = Language::normalize( (string) $value );
		if ( '' !== $code && in_array( $code, self::languages(), true ) ) {
			return true;
		}
		return new \WP_Error(
			'rest_invalid_param',
			/* translators: %s: parameter name. */
			sprintf( __( '%s is not a language of this site.', 'rooster-lms' ), (string) $param ),
			array( 'status' => 400 )
		);
	}

	public static function sanitize_lang( $value ): string {
		return is_string( $value ) ? Language::normalize( $value ) : '';
	}

	public static function languages(): array {
		$out = array();
		foreach ( Providers::current()->languages() as $code ) {
			$code = Language::normalize( (string) $code );
			if ( '' !== $code ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	public static function id( string $description ): array {
		return self::schema(
			array(
				'description' => $description,
				'type'        => 'integer',
				'minimum'     => 1,
				'required'    => true,
			)
		);
	}

	public static function optional_id( string $description ): array {
		return self::schema(
			array(
				'description' => $description,
				'type'        => 'integer',
				'minimum'     => 0,
				'default'     => 0,
			)
		);
	}

	public static function page(): array {
		return self::schema(
			array(
				'description' => __( 'Page of the collection.', 'rooster-lms' ),
				'type'        => 'integer',
				'minimum'     => 1,
				'default'     => 1,
			)
		);
	}

	public static function per_page( int $default_size ): array {
		return self::schema(
			array(
				'description' => __( 'Maximum number of items in a page.', 'rooster-lms' ),
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => 100,
				'default'     => $default_size,
			)
		);
	}

	public static function search(): array {
		return array(
			'description'       => __( 'Search term.', 'rooster-lms' ),
			'type'              => 'string',
			'maxLength'         => 100,
			'default'           => '',
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => array( self::class, 'sanitize_text' ),
		);
	}

	public static function sanitize_text( $value ): string {
		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
	}

	public static function choice( array $values, string $default_value, string $description ): array {
		return self::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'enum'        => $values,
				'default'     => $default_value,
			)
		);
	}

	public static function roles( bool $required ): array {
		$schema = array(
			'description' => __( 'Organisation roles.', 'rooster-lms' ),
			'type'        => 'array',
			'items'       => array(
				'type' => 'string',
				'enum' => self::role_slugs(),
			),
			'uniqueItems' => true,
		);
		if ( $required ) {
			$schema['required'] = true;
			$schema['minItems'] = 1;
		} else {
			$schema['default'] = array();
		}
		return self::schema( $schema );
	}

	public static function role_slugs(): array {
		return array_map( static fn( MemberRole $role ): string => $role->slug(), MemberRole::cases() );
	}

	public static function ids( string $description ): array {
		return self::schema(
			array(
				'description' => $description,
				'type'        => 'array',
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'minItems'    => 1,
				'maxItems'    => 100,
				'required'    => true,
			)
		);
	}

	public static function taxonomy(): array {
		return self::schema(
			array(
				'description' => __( 'Category taxonomy: course or lesson.', 'rooster-lms' ),
				'type'        => 'string',
				'enum'        => array_map( static fn( CategoryTaxonomy $taxonomy ): string => $taxonomy->slug(), CategoryTaxonomy::cases() ),
				'required'    => true,
			)
		);
	}

	public static function integer( string $description, int $minimum, ?int $maximum, ?int $default_value ): array {
		$schema = array(
			'description' => $description,
			'type'        => 'integer',
			'minimum'     => $minimum,
		);
		if ( null !== $maximum ) {
			$schema['maximum'] = $maximum;
		}
		if ( null === $default_value ) {
			$schema['required'] = true;
		} else {
			$schema['default'] = $default_value;
		}
		return self::schema( $schema );
	}

	public static function optional_integer( string $description, int $minimum, ?int $maximum = null ): array {
		$schema = array(
			'description' => $description,
			'type'        => 'integer',
			'minimum'     => $minimum,
		);
		if ( null !== $maximum ) {
			$schema['maximum'] = $maximum;
		}
		return self::schema( $schema );
	}

	public static function boolean( string $description, bool $default_value ): array {
		return self::schema(
			array(
				'description' => $description,
				'type'        => 'boolean',
				'default'     => $default_value,
			)
		);
	}

	public static function page_size( int $default_size, int $maximum ): array {
		return self::integer( __( 'Maximum number of items in a page.', 'rooster-lms' ), 1, $maximum, $default_size );
	}

	public static function icon(): array {
		return self::schema(
			array(
				'description' => __( 'Icon slug (a-z, 0-9 and hyphens); empty for none.', 'rooster-lms' ),
				'type'        => 'string',
				'maxLength'   => 64,
				'pattern'     => '^[a-z0-9-]*$',
			)
		);
	}

	public static function color(): array {
		return self::schema(
			array(
				'description' => __( 'Colour as #rrggbb; empty for none.', 'rooster-lms' ),
				'type'        => 'string',
				'maxLength'   => 7,
				'pattern'     => '^(#[0-9a-fA-F]{6})?$',
			)
		);
	}

	public static function course_order(): array {
		return self::schema(
			array(
				'description' => __( 'Order of the courses inside the category.', 'rooster-lms' ),
				'type'        => 'string',
				'enum'        => array_map( static fn( CourseOrder $order ): string => $order->slug(), CourseOrder::cases() ),
			)
		);
	}

	public static function ordered_ids( string $description, int $max_items ): array {
		return self::schema(
			array(
				'description' => $description,
				'type'        => 'array',
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'minItems'    => 1,
				'maxItems'    => $max_items,
				'uniqueItems' => true,
				'required'    => true,
			)
		);
	}

	public static function cursor(): array {
		return self::schema(
			array(
				'description' => __( 'Cursor: the next value of the previous page; empty for the first page.', 'rooster-lms' ),
				'type'        => 'string',
				'maxLength'   => 41,
				'pattern'     => '^([0-9]{1,20}:[0-9]{1,20})?$',
				'default'     => '',
			)
		);
	}

	public static function email(): array {
		return self::schema(
			array(
				'description' => __( 'E-mail address of an existing account.', 'rooster-lms' ),
				'type'        => 'string',
				'format'      => 'email',
				'maxLength'   => 100,
			)
		);
	}

	public static function org_or_site(): array {
		return self::integer( __( 'Organisation ID (0 = site level).', 'rooster-lms' ), 0, null, null );
	}

	public static function confirm(): array {
		return self::schema(
			array(
				'description' => __( 'Confirmation token from an earlier needs_confirmation response.', 'rooster-lms' ),
				'type'        => 'string',
				'maxLength'   => 64,
				'pattern'     => '^[A-Za-z0-9]*$',
				'default'     => '',
			)
		);
	}

	public static function id_set( string $description, int $max_items, bool $required = false ): array {
		$schema = array(
			'description' => $description,
			'type'        => 'array',
			'items'       => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'maxItems'    => $max_items,
			'uniqueItems' => true,
		);
		if ( $required ) {
			$schema['required'] = true;
		} else {
			$schema['default'] = array();
		}
		return self::schema( $schema );
	}

	public static function name( bool $required ): array {
		$schema = array(
			'description'       => __( 'Name in the default language.', 'rooster-lms' ),
			'type'              => 'string',
			'minLength'         => 1,
			'maxLength'         => 190,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => array( self::class, 'sanitize_text' ),
		);
		if ( $required ) {
			$schema['required'] = true;
		}
		return $schema;
	}

	public static function names(): array {
		return array(
			'description'          => __( 'Names by language code; an empty name removes that translation.', 'rooster-lms' ),
			'type'                 => 'object',
			'additionalProperties' => array(
				'type'      => 'string',
				'maxLength' => 190,
			),
			'validate_callback'    => array( self::class, 'validate_names' ),
			'sanitize_callback'    => array( self::class, 'sanitize_names' ),
		);
	}

	public static function validate_names( $value, $request, $param ) {
		$valid = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $valid ) {
			return $valid;
		}
		foreach ( array_keys( (array) $value ) as $code ) {
			if ( ! in_array( Language::normalize( (string) $code ), self::languages(), true ) ) {
				return new \WP_Error(
					'rest_invalid_param',
					/* translators: %s: parameter name. */
					sprintf( __( '%s is not a language of this site.', 'rooster-lms' ), (string) $param ),
					array( 'status' => 400 )
				);
			}
		}
		return true;
	}

	public static function sanitize_names( $value ): array {
		$out = array();
		foreach ( (array) $value as $code => $name ) {
			$code = Language::normalize( (string) $code );
			if ( '' !== $code && is_scalar( $name ) ) {
				$out[ $code ] = sanitize_text_field( (string) $name );
			}
		}
		return $out;
	}

	public static function slug(): array {
		return self::schema(
			array(
				'description' => __( 'Slug (a-z, 0-9, hyphens); empty to derive it from the name.', 'rooster-lms' ),
				'type'        => 'string',
				'maxLength'   => 100,
				'pattern'     => '^[a-z0-9_-]*$',
				'default'     => '',
			)
		);
	}

	public static function staff_status(): array {
		return self::choice( array( '', 'active', 'graduated', 'inactive', 'expired' ), '', __( 'Staff status filter (active, graduated, inactive, expired; empty for any).', 'rooster-lms' ) );
	}

	public static function member_status(): array {
		return self::schema(
			array(
				'description' => __( 'Staff status: active, graduated or inactive.', 'rooster-lms' ),
				'type'        => 'string',
				'enum'        => array( 'active', 'graduated', 'inactive' ),
			)
		);
	}

	public static function day( string $description ): array {
		return self::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'maxLength'   => 10,
				'pattern'     => '^([0-9]{4}-[0-9]{2}-[0-9]{2})?$',
			)
		);
	}

	public static function member_filters(): array {
		return array(
			'job_role_id'  => self::optional_id( __( 'Only members with this job role (0 = any).', 'rooster-lms' ) ),
			'location_id'  => self::optional_id( __( 'Only members at this location (0 = any).', 'rooster-lms' ) ),
			'staff_status' => self::staff_status(),
			'unit_ids'     => self::id_set( __( 'Only members in these units or below them.', 'rooster-lms' ), 500 ),
		);
	}

	public static function mode(): array {
		return self::choice( array( 'preview', 'apply' ), 'preview', __( 'preview shows what would change; apply makes the change.', 'rooster-lms' ) );
	}

	public const MAX_ANSWERS = 500;

	public const MAX_ANSWER_PARTS = 200;

	private const DEEPER = array(
		'h' => 4,
		'p' => 3,
	);

	public const MAX_GRADES = 100;

	public static function attempt_token(): array {
		return self::schema(
			array(
				'description' => __( 'The token of the attempt, as returned when it was started.', 'rooster-lms' ),
				'type'        => 'string',
				'minLength'   => 32,
				'maxLength'   => 32,
				'pattern'     => '^[0-9a-f]{32}$',
				'required'    => true,
			)
		);
	}

	public static function post_content(): array {
		return array(
			'description'       => __( 'The edited content of the quiz post (block markup).', 'rooster-lms' ),
			'type'              => 'string',
			'maxLength'         => 2 * MB_IN_BYTES,
			'required'          => true,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => array( self::class, 'raw_string' ),
		);
	}

	public static function raw_string( $value ): string {
		return is_string( $value ) ? $value : '';
	}

	public static function answers(): array {
		return array(
			'description'       => __( 'Answers by question UUID.', 'rooster-lms' ),
			'type'              => 'object',
			'default'           => array(),
			'validate_callback' => array( self::class, 'validate_answers' ),
			'sanitize_callback' => array( self::class, 'sanitize_answers' ),
		);
	}

	public static function response(): array {
		return array(
			'description'       => __( 'The answer to the served question (an option UUID, a list, a text, an object, or the stored shape).', 'rooster-lms' ),
			'type'              => array( 'string', 'integer', 'number', 'boolean', 'array', 'object', 'null' ),
			'default'           => null,
			'validate_callback' => static function ( $value, $request, $param ) {
				unset( $request );
				$problem = self::answer_problem( $value, 0 );
				return null === $problem ? true : self::invalid( (string) $param, $problem );
			},
			'sanitize_callback' => static fn( $value ) => $value,
		);
	}

	public static function question_uuid(): array {
		return self::schema(
			array(
				'description' => __( 'The UUID of the question answered.', 'rooster-lms' ),
				'type'        => 'string',
				'pattern'     => '^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$',
				'required'    => true,
			)
		);
	}

	public static function validate_answers( $value, $request, $param ) {
		unset( $request );
		if ( array() === $value || '' === $value || null === $value ) {
			return true;
		}
		if ( ! is_array( $value ) || count( $value ) > self::MAX_ANSWERS ) {
			return self::invalid( (string) $param, 'shape' );
		}
		foreach ( $value as $uuid => $response ) {
			if ( ! is_string( $uuid ) || 1 !== preg_match( '/^[0-9A-Fa-f-]{1,64}$/', $uuid ) ) {
				return self::invalid( (string) $param, 'uuid' );
			}
			$problem = self::answer_problem( $response, 0 );
			if ( null !== $problem ) {
				return self::invalid( (string) $param, $problem );
			}
		}
		return true;
	}

	public static function sanitize_answers( $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $uuid => $response ) {
			$out[ (string) $uuid ] = $response;
		}
		return $out;
	}

	private static function answer_problem( $value, int $depth, int $max = 2 ): ?string {
		if ( null === $value || is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return null;
		}
		if ( is_string( $value ) ) {
			if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
				return 'utf8';
			}
			return mb_strlen( $value, 'UTF-8' ) > \RoosterLMS\Assessment\AttemptService::ESSAY_MAX ? 'too_long' : null;
		}
		if ( ! is_array( $value ) || $depth >= $max || count( $value ) > self::MAX_ANSWER_PARTS ) {
			return 'shape';
		}
		foreach ( $value as $key => $part ) {
			if ( is_string( $key ) && ( ! mb_check_encoding( $key, 'UTF-8' ) || strlen( $key ) > 64 ) ) {
				return mb_check_encoding( $key, 'UTF-8' ) ? 'shape' : 'utf8';
			}
			$problem = self::answer_problem( $part, $depth + 1, 0 === $depth ? ( self::DEEPER[ $key ] ?? $max ) : $max );
			if ( null !== $problem ) {
				return $problem;
			}
		}
		return null;
	}

	public static function grades(): array {
		return array(
			'description'       => __( 'Grades: question_id, points and feedback per essay answer.', 'rooster-lms' ),
			'type'              => 'array',
			'required'          => true,
			'minItems'          => 1,
			'maxItems'          => self::MAX_GRADES,
			'items'             => array(
				'type'                 => 'object',
				'properties'           => array(
					'question_id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'points'      => array(
						'type'     => 'number',
						'minimum'  => 0,
						'maximum'  => 100,
						'required' => true,
					),
					'feedback'    => array(
						'type'      => 'string',
						'maxLength' => \RoosterLMS\Assessment\AttemptService::FEEDBACK_MAX,
					),
				),
				'additionalProperties' => false,
			),
			'validate_callback' => array( self::class, 'validate_grades' ),
			'sanitize_callback' => array( self::class, 'sanitize_grades' ),
		);
	}

	public static function validate_grades( $value, $request, $param ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $grade ) {
				$feedback = is_array( $grade ) ? ( $grade['feedback'] ?? '' ) : '';
				if ( is_string( $feedback ) && ! mb_check_encoding( $feedback, 'UTF-8' ) ) {
					return self::invalid( (string) $param, 'utf8' );
				}
			}
		}
		$valid = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $valid ) {
			return $valid;
		}
		$seen = array();
		foreach ( (array) $value as $grade ) {
			$id = (int) ( is_array( $grade ) ? ( $grade['question_id'] ?? 0 ) : 0 );
			if ( isset( $seen[ $id ] ) ) {
				return self::invalid( (string) $param, 'duplicate' );
			}
			$seen[ $id ] = true;
		}
		return true;
	}

	public static function sanitize_grades( $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $grade ) {
			if ( ! is_array( $grade ) ) {
				continue;
			}
			$out[ (int) ( $grade['question_id'] ?? 0 ) ] = array(
				'points'   => (float) ( $grade['points'] ?? 0 ),
				'feedback' => is_string( $grade['feedback'] ?? null ) ? (string) $grade['feedback'] : '',
			);
		}
		return $out;
	}

	public static function certificate_code(): array {
		return self::schema(
			array(
				'description' => __( 'Certificate code, with or without dashes.', 'rooster-lms' ),
				'type'        => 'string',
				'minLength'   => 16,
				'maxLength'   => 19,
				'pattern'     => '^[0-9A-Za-z -]+$',
				'required'    => true,
			)
		);
	}

	public static function queue_cursor(): array {
		return self::schema(
			array(
				'description' => __( 'Cursor: the next value of the previous page; empty for the first page.', 'rooster-lms' ),
				'type'        => 'string',
				'maxLength'   => 40,
				'pattern'     => '^([0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\|[0-9]{1,20})?$',
				'default'     => '',
			)
		);
	}

	private static function invalid( string $param, string $reason ): \WP_Error {
		return new \WP_Error(
			'rest_invalid_param',
			/* translators: %s: parameter name. */
			sprintf( __( 'Invalid parameter(s): %s', 'rooster-lms' ), $param ),
			array(
				'status' => 400,
				'reason' => $reason,
			)
		);
	}
}
