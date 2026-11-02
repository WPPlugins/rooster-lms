<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Grades\GradeScale;
use RoosterLMS\Grades\GradeScales;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class GradeScalesController extends Controller {

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$id    = Args::id( __( 'Grade scale ID.', 'rooster-lms' ) );
		$bands = array(
			'description' => __( 'Bands: {min_percent 0..100, label, points (optional), labels {language: label}}.', 'rooster-lms' ),
			'type'        => 'array',
			'maxItems'    => GradeScales::MAX_BANDS,
			'items'       => array(
				'type'       => 'object',
				'properties' => array(
					'min_percent' => array(
						'type'    => 'number',
						'minimum' => 0,
						'maximum' => 100,
					),
					'label'       => array(
						'type'      => 'string',
						'maxLength' => GradeScales::LABEL_MAX,
					),
					'points'      => array( 'type' => array( 'number', 'null' ) ),
					'labels'      => array( 'type' => 'object' ),
				),
			),
		);
		$this->route(
			'/grade-scales',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'archived' => Args::boolean( __( 'Include archived scales.', 'rooster-lms' ), false ),
						'lang'     => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'name'       => Args::name( true ),
						'names'      => Args::names(),
						'bands'      => array_merge( $bands, array( 'required' => true ) ),
						'is_default' => Args::boolean( __( 'The site\'s default scale.', 'rooster-lms' ), false ),
						'lang'       => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/grade-scales/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'id'   => $id,
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'id'         => $id,
						'name'       => Args::name( false ),
						'names'      => Args::names(),
						'bands'      => $bands,
						'is_default' => array( 'type' => 'boolean' ),
						'archived'   => array( 'type' => 'boolean' ),
						'lang'       => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array( 'id' => $id ),
				),
			)
		);
		$this->route(
			'/courses/(?P<course>\d+)/grade-scale',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'set_course' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'course'         => Args::id( __( 'Course ID.', 'rooster-lms' ) ),
						'grade_scale_id' => Args::integer( __( 'Grade scale ID (0 = none: the site default).', 'rooster-lms' ), 0, null, 0 ),
					),
				),
			)
		);
	}

	public function can_read( \WP_REST_Request $request ) {
		unset( $request );
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		return current_user_can( 'edit_rooster_courses' ) || current_user_can( 'edit_rooster_quizzes' ) || current_user_can( 'rooster_lms_manage_settings' ) ? true : Errors::forbidden();
	}

	public function can_manage( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( 'rooster_lms_manage_settings' );
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn( string $lang ): array => array( 'items' => array_map( static fn( GradeScale $s ): array => self::shape( $s, $lang ), array_values( Services::grade_scales()->all( (bool) $request->get_param( 'archived' ) ) ) ) )
		);
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				$scale = Services::grade_scales()->get( self::int( $request, 'id' ) );
				if ( null === $scale ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				return self::shape( $scale, $lang );
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$bands = (array) $request->get_param( 'bands' );
				$scale = Services::grade_scales()->create( self::str( $request, 'name' ), $bands, (bool) $request->get_param( 'is_default' ), self::actor() );
				self::translations( $scale, self::names( $request ), $bands );
				return new \WP_REST_Response( self::shape( $scale, $lang ), 201 );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				$bands = $request->has_param( 'bands' ) ? (array) $request->get_param( 'bands' ) : null;
				$scale = Services::grade_scales()->update(
					self::int( $request, 'id' ),
					$request->has_param( 'name' ) ? self::str( $request, 'name' ) : null,
					$bands,
					$request->has_param( 'is_default' ) ? (bool) $request->get_param( 'is_default' ) : null,
					$request->has_param( 'archived' ) ? (bool) $request->get_param( 'archived' ) : null,
					self::actor()
				);
				self::translations( $scale, self::names( $request ), $bands ?? array() );
				return self::shape( $scale, $lang );
			}
		);
	}

	public function delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$id = self::int( $request, 'id' );
				Services::grade_scales()->delete( $id, self::actor() );
				return array(
					'outcome' => 'deleted',
					'id'      => $id,
				);
			}
		);
	}

	public function set_course( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$course = self::int( $request, 'course' );
				$scale  = self::int( $request, 'grade_scale_id' );
				Services::grade_scales()->set_course_scale( $course, $scale > 0 ? $scale : null, self::actor() );
				return array(
					'course_id'      => $course,
					'grade_scale_id' => $scale > 0 ? $scale : null,
				);
			}
		);
	}

	private static function translations( GradeScale $scale, array $names, array $bands ): void {
		$default = Names::default_language();
		foreach ( $names as $lang => $text ) {
			if ( $lang !== $default && '' !== $text ) {
				Services::strings()->import_translation( TextObject::GRADE_SCALE, $scale->id, $scale->name, (string) $lang, $text, true );
			}
		}
		$by_min = array();
		foreach ( $bands as $band ) {
			if ( is_array( $band ) && is_numeric( $band['min_percent'] ?? null ) && is_array( $band['labels'] ?? null ) ) {
				$by_min[ number_format( (float) $band['min_percent'], 2, '.', '' ) ] = $band['labels'];
			}
		}
		foreach ( $scale->bands as $band ) {
			foreach ( Args::sanitize_names( $by_min[ number_format( $band['min_percent'], 2, '.', '' ) ] ?? array() ) as $lang => $text ) {
				if ( $lang !== $default && '' !== $text ) {
					Services::strings()->import_translation( TextObject::GRADE_BAND, $band['id'], $band['label'], $lang, $text, true );
				}
			}
		}
	}

	private static function shape( GradeScale $scale, string $lang ): array {
		$out          = $scale->to_array();
		$out['names'] = array();
		$labels       = array();
		foreach ( $scale->bands as $band ) {
			$labels[ $band['id'] ] = $band['label'];
		}
		foreach ( Args::languages() as $code ) {
			if ( Names::default_language() === $code ) {
				continue;
			}
			$name = Services::strings()->translate_many( TextObject::GRADE_SCALE, array( $scale->id => $scale->name ), $code )[ $scale->id ] ?? $scale->name;
			if ( $name !== $scale->name ) {
				$out['names'][ $code ] = $name;
			}
			$texts = array() === $labels ? array() : Services::strings()->translate_many( TextObject::GRADE_BAND, $labels, $code );
			foreach ( $out['bands'] as $i => $band ) {
				$text = $texts[ $band['id'] ] ?? $band['label'];
				if ( $text !== $band['label'] ) {
					$out['bands'][ $i ]['labels'][ $code ] = $text;
				}
			}
		}
		$out['label'] = $out['names'][ $lang ] ?? $scale->name;
		foreach ( $out['bands'] as $i => $band ) {
			$out['bands'][ $i ]['text'] = $band['labels'][ $lang ] ?? $band['label'];
		}
		return $out;
	}

	private static function names( \WP_REST_Request $request ): array {
		$names = $request->get_param( 'names' );
		return is_array( $names ) ? Args::sanitize_names( $names ) : array();
	}

	private static function actor(): Actor {
		return Actor::admin( self::user() );
	}
}
