<?php

namespace RoosterLMS\Rest;

use RoosterLMS\CourseBuilder\Lessons\Kinds;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\H5P\Editor;
use RoosterLMS\H5P\Engine;
use RoosterLMS\H5P\Facts;
use RoosterLMS\H5P\PlayerToken;
use RoosterLMS\H5P\Results;
use RoosterLMS\H5P\UserData;

defined( 'ABSPATH' ) || exit;

class H5PController extends Controller {

	public const NOT_IMPLEMENTED = 'rooster_lms_not_implemented';

	public const ROUTES = array(
		array( 'GET,POST', '/h5p/editor/libraries', 'author', 'R400' ),
		array( 'POST', '/h5p/editor/files', 'author', 'R401' ),
		array( 'GET', '/h5p/editor/content-type-cache', 'author', 'R402' ),
		array( 'POST', '/h5p/editor/library-install', 'author', 'R403' ),
		array( 'POST', '/h5p/editor/library-upload', 'author', 'R404' ),
		array( 'POST', '/h5p/editor/translations', 'author', 'R405' ),
		array( 'POST', '/h5p/editor/filter', 'author', 'R406' ),
		array( 'GET,POST', '/h5p/contents', 'author', 'R407' ),
		array( 'GET,PUT,DELETE', '/h5p/contents/(?P<id>\d+)', 'author', 'R408' ),
		array( 'GET', '/h5p/contents/(?P<id>\d+)/export', 'author', 'R409' ),
		array( 'POST', '/h5p/contents/(?P<id>\d+)/duplicate', 'author', 'R410' ),
		array( 'POST', '/units/(?P<unit>\d+)/h5p/results', 'learner', 'R411' ),
		array( 'GET,POST', '/units/(?P<unit>\d+)/h5p/state', 'learner', 'R412' ),
		array( 'GET', '/h5p/libraries', 'admin', 'R413' ),
		array( 'DELETE', '/h5p/libraries/(?P<id>\d+)', 'admin', 'R413' ),
		array( 'POST', '/h5p/libraries/(?P<name>[A-Za-z0-9._-]+)/update', 'admin', 'R414' ),
		array( 'POST', '/h5p/hub/register', 'admin', 'R415' ),
		array( 'POST', '/h5p/hub/refresh', 'admin', 'R415' ),
		array( 'GET,POST', '/h5p/contents/upgrade', 'admin', 'R416' ),
		array( 'GET', '/h5p/contents/upgrade/(?P<library>[A-Za-z0-9._-]+)/(?P<major>\d+)/(?P<minor>\d+)', 'admin', 'R416' ),
		array( 'POST', '/h5p/import/plugin', 'admin', 'R417' ),
		array( 'POST', '/h5p/import/package', 'admin', 'R417' ),
		array( 'PUT', '/units/(?P<unit>\d+)/h5p/settings', 'editor', 'R418' ),
		array( 'GET', '/h5p/catalogue', 'author', 'R419' ),
	);

	private function handlers(): array {
		$token = array(
			'token' => Args::schema(
				array(
					'description' => __( 'The player token of the page.', 'rooster-lms' ),
					'type'        => 'string',
					'default'     => '',
					'maxLength'   => 512,
				)
			),
			'item'  => Args::optional_id( __( 'Curriculum item.', 'rooster-lms' ) ),
			'cycle' => Args::integer( __( 'Enrolment cycle.', 'rooster-lms' ), 0, null, 0 ),
		);
		return array(
			'/h5p/catalogue'                      => array(
				'GET' => array( 'catalogue', array() ),
			),
			'/h5p/libraries'                      => array(
				'GET' => array(
					'libraries_list',
					array(
						'runnable'   => Args::boolean( __( 'Only content types an author can create content of.', 'rooster-lms' ), false ),
						'restricted' => Args::boolean( __( 'Only restricted content types.', 'rooster-lms' ), false ),
						'search'     => Args::search(),
					),
				),
			),
			'/h5p/libraries/(?P<id>\d+)'          => array(
				'DELETE' => array( 'library_delete', array() ),
			),
			'/h5p/libraries/(?P<name>[A-Za-z0-9._-]+)/update' => array(
				'POST' => array( 'library_update', array() ),
			),
			'/h5p/hub/register'                   => array(
				'POST' => array( 'hub_register', array() ),
			),
			'/h5p/hub/refresh'                    => array(
				'POST' => array( 'hub_refresh', array() ),
			),
			'/h5p/editor/libraries'               => array(
				'GET'  => array(
					'editor_libraries',
					array(
						'machineName'      => Args::schema(
							array(
								'description' => __( 'One library (its details) instead of the list.', 'rooster-lms' ),
								'type'        => 'string',
								'default'     => '',
								'pattern'     => '^[A-Za-z0-9._-]*$',
								'maxLength'   => 127,
							)
						),
						'majorVersion'     => Args::integer( __( 'Major version.', 'rooster-lms' ), 0, null, 0 ),
						'minorVersion'     => Args::integer( __( 'Minor version.', 'rooster-lms' ), 0, null, 0 ),
						'language'         => Args::schema(
							array(
								'description' => __( 'The editor language.', 'rooster-lms' ),
								'type'        => 'string',
								'default'     => '',
								'maxLength'   => 16,
							)
						),
						'default-language' => Args::schema(
							array(
								'description' => __( 'The content language.', 'rooster-lms' ),
								'type'        => 'string',
								'default'     => '',
								'maxLength'   => 16,
							)
						),
						'libraries'        => Args::schema(
							array(
								'description' => __( 'Details of these libraries ("Name major.minor").', 'rooster-lms' ),
								'type'        => 'array',
								'default'     => array(),
								'items'       => array( 'type' => 'string' ),
							)
						),
					),
				),
				'POST' => array(
					'editor_libraries',
					array(
						'libraries' => Args::schema(
							array(
								'description' => __( 'Details of these libraries ("Name major.minor").', 'rooster-lms' ),
								'type'        => 'array',
								'default'     => array(),
								'items'       => array( 'type' => 'string' ),
							)
						),
					),
				),
			),
			'/h5p/editor/files'                   => array(
				'POST' => array( 'editor_files', array( 'contentId' => Args::integer( __( 'The content edited (0 = new).', 'rooster-lms' ), 0, null, 0 ) ) ),
			),
			'/h5p/editor/content-type-cache'      => array(
				'GET' => array( 'editor_content_type_cache', array() ),
			),
			'/h5p/editor/library-install'         => array(
				'POST' => array(
					'editor_library_install',
					array(
						'id' => Args::schema(
							array(
								'description' => __( 'Library machine name, e.g. H5P.DragText.', 'rooster-lms' ),
								'type'        => 'string',
								'default'     => '',
								'pattern'     => '^[A-Za-z0-9._-]*$',
								'maxLength'   => 127,
							)
						),
					),
				),
			),
			'/h5p/editor/library-upload'          => array(
				'POST' => array( 'editor_library_upload', array( 'contentId' => Args::integer( __( 'The content edited (0 = new).', 'rooster-lms' ), 0, null, 0 ) ) ),
			),
			'/h5p/editor/translations'            => array(
				'POST' => array(
					'editor_translations',
					array(
						'language'  => Args::schema(
							array(
								'description' => __( 'Language code.', 'rooster-lms' ),
								'type'        => 'string',
								'default'     => 'en',
								'maxLength'   => 16,
							)
						),
						'libraries' => Args::schema(
							array(
								'description' => __( 'Libraries ("Name major.minor").', 'rooster-lms' ),
								'type'        => 'array',
								'default'     => array(),
								'items'       => array( 'type' => 'string' ),
							)
						),
					),
				),
			),
			'/h5p/editor/filter'                  => array(
				'POST' => array(
					'editor_filter',
					array(
						'libraryParameters' => Args::schema(
							array(
								'description' => __( 'JSON {library, params} to validate against the semantics.', 'rooster-lms' ),
								'type'        => 'string',
								'default'     => '',
							)
						),
					),
				),
			),
			'/h5p/contents/(?P<id>\d+)/duplicate' => array(
				'POST' => array( 'content_duplicate', array() ),
			),
			'/units/(?P<unit>\d+)/h5p/settings'   => array(
				'PUT' => array(
					'unit_settings',
					array(
						'content_id'   => Args::integer( __( 'The content the unit plays (0 = none yet).', 'rooster-lms' ), 0, null, 0 ),
						'completion'   => Args::choice( array( 'opened', 'finished', 'passed', 'manual' ), 'finished', __( 'When the unit completes.', 'rooster-lms' ) ),
						'pass_percent' => Args::schema(
							array(
								'description' => __( 'Pass mark in percent (null = the content type\'s own rule).', 'rooster-lms' ),
								'type'        => array( 'number', 'null' ),
								'default'     => null,
								'minimum'     => 0,
								'maximum'     => 100,
							)
						),
						'grading'      => Args::choice( array( 'highest', 'latest', 'first', 'average' ), 'highest', __( 'Which try counts.', 'rooster-lms' ) ),
						'max_tries'    => Args::integer( __( 'Tries (0 = unlimited).', 'rooster-lms' ), 0, 65535, 0 ),
						'resume'       => Args::boolean( __( 'Resume where the learner left off.', 'rooster-lms' ), false ),
						'display'      => Args::schema(
							array(
								'description'          => __( 'Display options {frame, download, embed, copyright}.', 'rooster-lms' ),
								'type'                 => 'object',
								'default'              => array(),
								'additionalProperties' => array( 'type' => 'boolean' ),
							)
						),
					),
				),
			),
			'/h5p/contents'                       => array(
				'POST' => array( 'content_save', self::save_args() ),
				'GET'  => array(
					'contents_list',
					array(
						'page'     => Args::page(),
						'per_page' => Args::per_page( 25 ),
						'search'   => Args::search(),
						'library'  => Args::schema(
							array(
								'description' => __( 'Only contents of this content type (machine name).', 'rooster-lms' ),
								'type'        => 'string',
								'default'     => '',
								'pattern'     => '^[A-Za-z0-9._-]*$',
								'maxLength'   => 127,
							)
						),
						'language' => Args::schema(
							array(
								'description' => __( 'Only contents in this language.', 'rooster-lms' ),
								'type'        => 'string',
								'default'     => '',
								'maxLength'   => 16,
							)
						),
						'archived' => Args::boolean( __( 'Archived contents instead of live ones.', 'rooster-lms' ), false ),
					),
				),
			),
			'/h5p/contents/(?P<id>\d+)'           => array(
				'GET'    => array( 'content_get', array() ),
				'PUT'    => array( 'content_save', self::save_args() ),
				'DELETE' => array( 'content_delete', array( 'action' => Args::choice( array( 'delete', 'archive', 'restore' ), 'delete', __( 'Delete, archive or restore.', 'rooster-lms' ) ) ) ),
			),
			'/h5p/contents/(?P<id>\d+)/export'    => array(
				'GET' => array( 'content_export', array() ),
			),
			'/h5p/contents/upgrade'               => array(
				'GET'  => array(
					'upgrade_info',
					array(
						'library' => Args::schema(
							array(
								'description' => __( 'Library machine name, e.g. H5P.DragText.', 'rooster-lms' ),
								'type'        => 'string',
								'default'     => '',
								'pattern'     => '^[A-Za-z0-9._-]*$',
								'maxLength'   => 127,
							)
						),
						'major'   => Args::integer( __( 'Major version.', 'rooster-lms' ), 0, null, 0 ),
						'minor'   => Args::integer( __( 'Minor version.', 'rooster-lms' ), 0, null, 0 ),
					),
				),
				'POST' => array(
					'upgrade_progress',
					array(
						'library_id'    => Args::optional_id( __( 'The library the contents leave.', 'rooster-lms' ) ),
						'to_library_id' => Args::optional_id( __( 'The newer version they move to.', 'rooster-lms' ) ),
						'libraryId'     => Args::optional_id( __( 'The newer version, as the core\'s upgrade script posts it (S4b).', 'rooster-lms' ) ),
						'params'        => Args::schema(
							array(
								'description'          => __( 'Upgraded parameters per content id (as the upgrade script posts them: an object, or its JSON).', 'rooster-lms' ),
								'type'                 => array( 'object', 'string' ),
								'default'              => array(),
								'additionalProperties' => array( 'type' => 'string' ),
							)
						),
						'skipped'       => Args::schema(
							array(
								'description' => __( 'Contents the script could not upgrade (a list, or its JSON).', 'rooster-lms' ),
								'type'        => array( 'array', 'string' ),
								'default'     => array(),
								'items'       => array( 'type' => 'integer' ),
							)
						),
					),
				),
			),
			'/h5p/contents/upgrade/(?P<library>[A-Za-z0-9._-]+)/(?P<major>\d+)/(?P<minor>\d+)' => array(
				'GET' => array(
					'upgrade_info',
					array(
						'library' => Args::schema(
							array(
								'description' => __( 'Library machine name, e.g. H5P.DragText.', 'rooster-lms' ),
								'type'        => 'string',
								'required'    => true,
								'pattern'     => '^[A-Za-z0-9._-]+$',
								'maxLength'   => 127,
							)
						),
						'major'   => Args::schema(
							array(
								'description' => __( 'Major version.', 'rooster-lms' ),
								'type'        => 'integer',
								'required'    => true,
								'minimum'     => 0,
							)
						),
						'minor'   => Args::schema(
							array(
								'description' => __( 'Minor version.', 'rooster-lms' ),
								'type'        => 'integer',
								'required'    => true,
								'minimum'     => 0,
							)
						),
					),
				),
			),
			'/h5p/import/plugin'                  => array(
				'POST' => array( 'import_plugin', array( 'dry_run' => Args::boolean( __( 'Count only.', 'rooster-lms' ), false ) ) ),
			),
			'/h5p/import/package'                 => array(
				'POST' => array(
					'import_package',
					array(
						'path' => Args::schema(
							array(
								'description' => __( 'A .h5p file already on the server (under the uploads folder), when no file is uploaded.', 'rooster-lms' ),
								'type'        => 'string',
								'default'     => '',
								'maxLength'   => 1024,
							)
						),
					),
				),
			),
			'/units/(?P<unit>\d+)/h5p/results'    => array(
				'POST' => array(
					'results',
					$token + array(
						'facts' => Args::schema(
							array(
								'description' => __( 'The facts (XD-33), at most 50.', 'rooster-lms' ),
								'type'        => 'array',
								'default'     => array(),
								'maxItems'    => Facts::MAX_BATCH,
								'items'       => array( 'type' => 'object' ),
							)
						),
					),
				),
			),
			'/units/(?P<unit>\d+)/h5p/state'      => array(
				'GET'  => array( 'state_get', $token + self::state_args() ),
				'POST' => array(
					'state_set',
					$token + self::state_args() + array(
						'data'       => Args::schema(
							array(
								'description' => __( 'The state to save ("0" deletes it).', 'rooster-lms' ),
								'type'        => 'string',
								'default'     => '',
							)
						),
						'preload'    => Args::boolean( __( 'Send with the page.', 'rooster-lms' ), false ),
						'invalidate' => Args::boolean( __( 'Drop when the content changes.', 'rooster-lms' ), false ),
					),
				),
			),
		);
	}

	private static function state_args(): array {
		return array(
			'content'   => Args::optional_id( __( 'H5P content ID.', 'rooster-lms' ) ),
			'data_type' => Args::schema(
				array(
					'description' => __( 'The data type (state).', 'rooster-lms' ),
					'type'        => 'string',
					'default'     => 'state',
					'pattern'     => '^[A-Za-z0-9_-]{1,127}$',
				)
			),
			'sub'       => Args::integer( __( 'Sub-content ID (0 = the content).', 'rooster-lms' ), 0, null, 0 ),
		);
	}

	public function register_routes(): void {
		$built = $this->handlers();
		foreach ( self::ROUTES as $route ) {
			list( $methods, $pattern, $who ) = $route;
			$endpoints                       = array();
			foreach ( explode( ',', $methods ) as $method ) {
				$handler     = $built[ $pattern ][ $method ] ?? null;
				$endpoints[] = array(
					'methods'             => $method,
					'callback'            => array( $this, null === $handler ? 'not_built' : $handler[0] ),
					'permission_callback' => array( $this, $who ),
					'args'                => self::args( $pattern ) + ( null === $handler ? array() : $handler[1] ),
				);
			}
			$this->route( $pattern, $endpoints );
		}
	}

	private static function args( string $pattern ): array {
		$args = array();
		if ( str_contains( $pattern, '(?P<id>' ) ) {
			$args['id'] = Args::id( str_contains( $pattern, '/libraries/' ) ? __( 'Library ID.', 'rooster-lms' ) : __( 'H5P content ID.', 'rooster-lms' ) );
		}
		if ( str_contains( $pattern, '(?P<unit>' ) ) {
			$args['unit'] = Args::id( __( 'Unit ID.', 'rooster-lms' ) );
		}
		if ( str_contains( $pattern, '(?P<name>' ) ) {
			$args['name'] = Args::schema(
				array(
					'description' => __( 'Library machine name, e.g. H5P.DragText.', 'rooster-lms' ),
					'type'        => 'string',
					'required'    => true,
					'pattern'     => '^[A-Za-z0-9._-]+$',
					'maxLength'   => 127,
				)
			);
		}
		$args['lang'] = Args::lang();
		return $args;
	}

	public function author( \WP_REST_Request $request ) {
		unset( $request );
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return Errors::not_logged_in();
		}
		return Kinds::can_create( 'lesson', $user_id ) ? true : Errors::forbidden();
	}

	public function learner( \WP_REST_Request $request ) {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return Errors::not_logged_in();
		}
		$claims = self::claims( $request );
		if ( null === $claims || $claims['u'] !== $user_id || $claims['n'] !== (int) $request->get_param( 'unit' ) ) {
			return Errors::forbidden();
		}
		if ( $claims['i'] > 0 && ! Services::gate()->can_open_item( $user_id, $claims['i'] )->allowed ) {
			return Errors::forbidden();
		}
		return true;
	}

	private static function claims( \WP_REST_Request $request ): ?array {
		$claims = PlayerToken::verify( (string) $request->get_param( 'token' ) );
		if ( null === $claims ) {
			return null;
		}
		$item  = $request->get_param( 'item' );
		$cycle = $request->get_param( 'cycle' );
		if ( ( null !== $item && (int) $item > 0 && (int) $item !== $claims['i'] ) || ( null !== $cycle && (int) $cycle > 0 && (int) $cycle !== $claims['c'] ) ) {
			return null;
		}
		return $claims;
	}

	public function editor( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( 'edit_rooster_lessons' );
	}

	public function admin( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( 'rooster_lms_manage_settings' );
	}

	public function results( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ): array {
				$user_id  = get_current_user_id();
				$claims   = (array) self::claims( $request );
				$unit_id  = (int) $request->get_param( 'unit' );
				$accepted = array();
				$rejected = array();
				$done     = false;
				$score    = null;
				foreach ( array_slice( (array) $request->get_param( 'facts' ), 0, Facts::MAX_BATCH ) as $fact ) {
					$id = is_array( $fact ) && is_scalar( $fact['id'] ?? null ) ? (string) $fact['id'] : '';
					try {
						$out = Results::record_fact( $user_id, $unit_id, $claims['i'], $claims['c'], $claims['k'], $claims['m'], is_array( $fact ) ? $fact : array(), Actor::learner( $user_id ) );
					} catch ( DomainError $e ) {
						$rejected[] = array(
							'id'   => $id,
							'code' => $e->error->value,
							'data' => $e->data,
						);
						continue;
					}
					$accepted[] = $out['id'];
					$done       = $done || $out['completed'];
					$score      = null === $out['score'] ? $score : $out['score'];
				}
				return array(
					'accepted'  => $accepted,
					'rejected'  => $rejected,
					'completed' => $done,
					'score'     => $score,
				);
			}
		);
	}

	public function state_get( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ): array {
				$claims  = (array) self::claims( $request );
				$content = (int) $request->get_param( 'content' );
				if ( $content <= 0 ) {
					return array(
						'success' => false,
						'message' => 'content',
					);
				}
				$data = UserData::get( $content, get_current_user_id(), $claims['n'], $claims['c'], (string) $request->get_param( 'data_type' ), (int) $request->get_param( 'sub' ) );
				return array(
					'success' => true,
					'data'    => null === $data ? false : $data,
				);
			}
		);
	}

	public function state_set( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ): array {
				$claims  = (array) self::claims( $request );
				$content = (int) $request->get_param( 'content' );
				if ( $content <= 0 ) {
					return array(
						'success' => false,
						'message' => 'content',
					);
				}
				$user_id   = get_current_user_id();
				$data_type = (string) $request->get_param( 'data_type' );
				$sub       = (int) $request->get_param( 'sub' );
				$data      = (string) $request->get_param( 'data' );
				if ( '0' === $data ) {
					UserData::delete( $content, $user_id, $claims['n'], $claims['c'], $data_type, $sub );
					return array( 'success' => true );
				}
				$saved = UserData::set( $content, $user_id, $claims['n'], $claims['c'], $data_type, $sub, $data, (bool) $request->get_param( 'preload' ), (bool) $request->get_param( 'invalidate' ) );
				return $saved ? array( 'success' => true ) : array(
					'success' => false,
					'message' => 'size',
				);
			}
		);
	}

	private static function save_args(): array {
		return array(
			'library'    => Args::schema(
				array(
					'description' => __( 'The content type, e.g. "H5P.DragText 1.10".', 'rooster-lms' ),
					'type'        => 'string',
					'default'     => '',
					'maxLength'   => 160,
				)
			),
			'parameters' => Args::schema(
				array(
					'description' => __( 'The parameters (a JSON object, or its string).', 'rooster-lms' ),
					'type'        => array( 'string', 'object' ),
					'default'     => '',
				)
			),
			'metadata'   => Args::schema(
				array(
					'description' => __( 'The metadata (title, authors, license, …).', 'rooster-lms' ),
					'type'        => 'object',
					'default'     => array(),
				)
			),
		);
	}

	public function editor_libraries( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$name = (string) $request->get_param( 'machineName' );
				if ( '' !== $name ) {
					$language = (string) $request->get_param( 'language' );
					return Editor::action( 'single-library', array( $name, (int) $request->get_param( 'majorVersion' ), (int) $request->get_param( 'minorVersion' ), '' !== $language ? $language : $lang, '', \RoosterLMS\H5P\Paths::dir(), (string) $request->get_param( 'default-language' ) ) );
				}
				$libraries = array_values( array_filter( array_map( 'strval', (array) $request->get_param( 'libraries' ) ) ) );
				return Editor::action( 'libraries', array(), array() === $libraries ? array() : array( 'libraries' => $libraries ) );
			}
		);
	}

	public function editor_files( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn() => Editor::action( 'files', array( (string) $request->get_param( 'token' ), (int) $request->get_param( 'contentId' ) ), array( 'field' => (string) $request->get_param( 'field' ) ) )
		);
	}

	public function editor_content_type_cache( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn() => Editor::action( 'content-type-cache', array( (string) $request->get_param( 'token' ) ) )
		);
	}

	public function editor_library_install( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn() => Editor::action( 'library-install', array( (string) $request->get_param( 'token' ), (string) $request->get_param( 'id' ) ) )
		);
	}

	public function editor_library_upload( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$files = $request->get_file_params();
				$path  = (string) ( $files['h5p']['tmp_name'] ?? '' );
				return Editor::action( 'library-upload', array( (string) $request->get_param( 'token' ), $path, (int) $request->get_param( 'contentId' ) ) );
			}
		);
	}

	public function editor_translations( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn() => Editor::action( 'translations', array( (string) $request->get_param( 'language' ) ), array( 'libraries' => array_values( array_map( 'strval', (array) $request->get_param( 'libraries' ) ) ) ) )
		);
	}

	public function editor_filter( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn() => Editor::action( 'filter', array( (string) $request->get_param( 'token' ), (string) $request->get_param( 'libraryParameters' ) ) )
		);
	}

	public function content_save( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$id = (int) $request->get_param( 'id' );
				if ( $id > 0 && null !== Engine::content( $id ) && ! Engine::may_edit_content( $id, get_current_user_id() ) ) {
					return Errors::forbidden();
				}
				$parameters = $request->get_param( 'parameters' );
				$parameters = is_array( $parameters ) ? $parameters : (string) $parameters;
				$saved      = Engine::editor_save( $id > 0 ? $id : null, (string) $request->get_param( 'library' ), $parameters, (array) $request->get_param( 'metadata' ), Actor::staff( get_current_user_id() ), $lang );
				return array(
					'id'      => $saved,
					'content' => Engine::content( $saved ),
				);
			}
		);
	}

	public function content_get( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$content = Engine::editor_content( (int) $request->get_param( 'id' ) );
				return null === $content ? Errors::not_found() : $content;
			}
		);
	}

	public function content_duplicate( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$copy = Engine::duplicate( (int) $request->get_param( 'id' ), Actor::staff( get_current_user_id() ) );
				return array(
					'id'      => $copy,
					'content' => Engine::content( $copy ),
				);
			}
		);
	}

	public function unit_settings( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$unit     = (int) $request->get_param( 'unit' );
				$settings = array(
					'content_id'   => (int) $request->get_param( 'content_id' ),
					'completion'   => (string) $request->get_param( 'completion' ),
					'pass_percent' => null === $request->get_param( 'pass_percent' ) ? null : (float) $request->get_param( 'pass_percent' ),
					'grading'      => (string) $request->get_param( 'grading' ),
					'max_tries'    => (int) $request->get_param( 'max_tries' ),
					'resume'       => (bool) $request->get_param( 'resume' ),
					'display'      => array_map( 'boolval', (array) $request->get_param( 'display' ) ),
				);
				Services::courses()->set_unit_settings( $unit, $settings, Actor::staff( get_current_user_id() ) );
				$provider = new \RoosterLMS\H5P\H5PProvider();
				$stored   = $provider->settings( $unit );
				return array(
					'settings' => $stored,
					'content'  => $stored['content_id'] > 0 ? Engine::content( (int) $stored['content_id'] ) : null,
				);
			}
		);
	}

	public function contents_list( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$filter = array( 'archived' => (bool) $request->get_param( 'archived' ) );
				foreach ( array( 'search', 'library', 'language' ) as $key ) {
					$value = (string) $request->get_param( $key );
					if ( '' !== $value ) {
						$filter[ $key ] = $value;
					}
				}
				return Engine::contents( $filter, (int) $request->get_param( 'page' ), (int) $request->get_param( 'per_page' ) );
			}
		);
	}

	public function content_delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id = (int) $request->get_param( 'id' );
				if ( null !== Engine::content( $id ) && ! Engine::may_edit_content( $id, get_current_user_id() ) ) {
					return Errors::forbidden();
				}
				$actor  = Actor::staff( get_current_user_id() );
				$action = (string) $request->get_param( 'action' );
				if ( 'delete' === $action ) {
					Engine::delete( $id, $actor );
					return array( 'deleted' => true );
				}
				Engine::archive_content( $id, $actor, 'archive' === $action );
				return array(
					'archived' => 'archive' === $action,
					'content'  => Engine::content( $id ),
				);
			}
		);
	}

	public function content_export( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			function () use ( $request ) {
				$id       = (int) $request->get_param( 'id' );
				$path     = Engine::export( $id );
				$filename = \RoosterLMS\H5P\Exports::filename( $id );
				$size     = (int) filesize( $path );
				if ( \RoosterLMS\Rest\DownloadRoute::serving() ) {
					return $this->deliver(
						static function () use ( $path, $filename, $size ): void {
							foreach ( \RoosterLMS\H5P\Exports::headers( $filename, $size ) as $name => $value ) {
								header( $name . ': ' . $value );
							}
							readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a private export.
							wp_delete_file( $path );
						}
					);
				}
				$response = new \WP_REST_Response(
					array(
						'file'  => $filename,
						'bytes' => $size,
					)
				);
				foreach ( \RoosterLMS\H5P\Exports::headers( $filename, $size ) as $name => $value ) {
					$response->header( $name, $value );
				}
				add_filter(
					'rest_pre_serve_request',
					static function ( $served, $result ) use ( $path, $response ) {
						if ( $result !== $response ) {
							return $served;
						}
						readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a private export.
						wp_delete_file( $path );
						return true;
					},
					10,
					2
				);
				return $response;
			}
		);
	}

	public function upgrade_info( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn(): array => Engine::upgrade_info( (string) $request->get_param( 'library' ), (int) $request->get_param( 'major' ), (int) $request->get_param( 'minor' ) )
		);
	}

	public function upgrade_progress( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$params = $request->get_param( 'params' );
				if ( is_string( $params ) ) {
					$params = json_decode( $params, true );
				}
				$params  = is_array( $params ) && array() !== $params ? array_map( 'strval', $params ) : null;
				$skipped = $request->get_param( 'skipped' );
				if ( is_string( $skipped ) ) {
					$skipped = json_decode( $skipped, true );
				}
				$skipped = array_map( 'intval', (array) $skipped );
				$to      = (int) $request->get_param( 'to_library_id' );
				if ( 0 === $to ) {
					$to = (int) $request->get_param( 'libraryId' );
				}
				return Engine::upgrade_progress( (int) $request->get_param( 'library_id' ), $to, $params, $skipped, Actor::admin( get_current_user_id() ) );
			}
		);
	}

	public function import_plugin( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn(): array => Engine::import_from_plugin( Actor::admin( get_current_user_id() ), (bool) $request->get_param( 'dry_run' ) )
		);
	}

	public function import_package( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$files = $request->get_file_params();
				$temp  = '';
				if ( isset( $files['file']['tmp_name'] ) && '' !== (string) $files['file']['tmp_name'] ) {
					if ( ! empty( $files['file']['error'] ) ) {
						return Errors::file_rejected( 'upload' );
					}
					$temp = \RoosterLMS\H5P\Paths::dir( 'temp' ) . '/upload-' . uniqid() . '.h5p';
					wp_mkdir_p( dirname( $temp ) );
					if ( ! is_uploaded_file( (string) $files['file']['tmp_name'] ) || ! copy( (string) $files['file']['tmp_name'], $temp ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- the upload moved into the engine's temp folder.
						return Errors::file_rejected( 'upload' );
					}
					$path = $temp;
				} else {
					$path    = str_replace( '\\', '/', (string) $request->get_param( 'path' ) );
					$uploads = rtrim( str_replace( '\\', '/', (string) wp_upload_dir( null, false, true )['basedir'] ), '/' ) . '/';
					if ( '' === $path || ! str_starts_with( $path, $uploads ) || str_contains( $path, '..' ) || ! is_readable( $path ) ) {
						return Errors::file_rejected( 'path' );
					}
				}
				try {
					return Engine::import_package( $path, Actor::admin( get_current_user_id() ), $lang );
				} finally {
					if ( '' !== $temp && file_exists( $temp ) ) {
						wp_delete_file( $temp );
					}
				}
			}
		);
	}

	public function catalogue( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn(): array => Engine::catalogue()
		);
	}

	public function libraries_list( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$filter = array();
				foreach ( array( 'runnable', 'restricted' ) as $flag ) {
					if ( $request->get_param( $flag ) ) {
						$filter[ $flag ] = true;
					}
				}
				$search = (string) $request->get_param( 'search' );
				if ( '' !== $search ) {
					$filter['search'] = $search;
				}
				return array(
					'libraries' => Engine::libraries( $filter ),
					'hub'       => Engine::hub_status(),
				);
			}
		);
	}

	public function library_delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				Engine::delete_library( (int) $request->get_param( 'id' ), Actor::admin( get_current_user_id() ) );
				return array( 'deleted' => true );
			}
		);
	}

	public function library_update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				return self::hub_call( static fn(): array => Engine::install_from_hub( (string) $request->get_param( 'name' ), Actor::admin( get_current_user_id() ) ) );
			}
		);
	}

	public function hub_register( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () {
				return self::hub_call(
					static fn(): array => array(
						'uuid' => Engine::hub_register( Actor::admin( get_current_user_id() ) ),
						'hub'  => Engine::hub_status(),
					)
				);
			}
		);
	}

	public function hub_refresh( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () {
				return self::hub_call(
					static fn(): array => array(
						'types' => Engine::hub_refresh( Actor::admin( get_current_user_id() ) ),
						'hub'   => Engine::hub_status(),
					)
				);
			}
		);
	}

	private static function hub_call( callable $callback ) {
		try {
			return $callback();
		} catch ( DomainError $e ) {
			if ( ErrorCode::PROVIDER_FAILED !== $e->error ) {
				throw $e;
			}
			$messages = array_map( 'wp_strip_all_tags', array_map( 'strval', (array) ( $e->data['messages'] ?? array() ) ) );
			return new \WP_Error(
				'rooster_lms_h5p_hub',
				__( 'The H5P Hub could not be reached. Please try again later.', 'rooster-lms' ),
				array(
					'status'   => 502,
					'messages' => $messages,
				)
			);
		}
	}

	public function not_built( \WP_REST_Request $request ): \WP_Error {
		unset( $request );
		return new \WP_Error( self::NOT_IMPLEMENTED, __( 'This part of the Rooster H5P engine is not built yet.', 'rooster-lms' ), array( 'status' => 501 ) );
	}
}
