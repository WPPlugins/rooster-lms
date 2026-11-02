<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\AccessRule;
use RoosterLMS\Orgs\AccessTemplate;
use RoosterLMS\Orgs\RuleDiff;

defined( 'ABSPATH' ) || exit;

final class AccessTemplatesController extends Controller {

	public const MAX_RULES = 5000;

	public const MAX_PAGE = 50;

	public function register_routes(): void {
		$id = Args::id( __( 'Template ID.', 'rooster-lms' ) );
		$this->route(
			'/access-templates',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_org' ),
					'args'                => array(
						'org'  => Args::integer( __( 'Organisation of the instances (0 = the masters).', 'rooster-lms' ), 0, null, 0 ),
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_org' ),
					'args'                => array(
						'org'       => Args::integer( __( 'Organisation of the new instance (0 = a new master).', 'rooster-lms' ), 0, null, 0 ),
						'name'      => Args::name( true ),
						'master_id' => Args::optional_id( __( 'Master whose rules the instance copies (0 = none).', 'rooster-lms' ) ),
						'text_lang' => array_merge( Args::lang(), array( 'description' => __( 'Language the name is written in (another language than the default: it keeps that text as its translation).', 'rooster-lms' ) ) ),
						'lang'      => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/access-templates/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_template' ),
					'args'                => array(
						'id'   => $id,
						'name' => Args::name( true ),
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'can_template' ),
					'args'                => array(
						'id'   => $id,
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/access-templates/(?P<id>\d+)/rules',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rules' ),
					'permission_callback' => array( $this, 'can_template' ),
					'args'                => array(
						'id'           => $id,
						'after_course' => Args::integer( __( 'Keyset cursor: the next value of the previous page (0 = start).', 'rooster-lms' ), 0, null, 0 ),
						'per_page'     => Args::page_size( 25, self::MAX_PAGE ),
						'lang'         => Args::lang(),
					),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'save_rules' ),
					'permission_callback' => array( $this, 'can_template' ),
					'args'                => array(
						'id'      => $id,
						'add'     => self::rule_list( __( 'Rules to add.', 'rooster-lms' ) ),
						'remove'  => self::rule_list( __( 'Rules to remove.', 'rooster-lms' ) ),
						'bulk'    => Args::schema(
							array(
								'description'          => __( 'A bulk change instead of add/remove: grant or revoke a job role (0 = all) for every catalogue course of a category (0 = all).', 'rooster-lms' ),
								'type'                 => 'object',
								'additionalProperties' => false,
								'properties'           => array(
									'job_role_id' => array(
										'type'    => 'integer',
										'minimum' => 0,
									),
									'category_id' => array(
										'type'    => 'integer',
										'minimum' => 0,
									),
									'subtree'     => array( 'type' => 'boolean' ),
									'grant'       => array( 'type' => 'boolean' ),
								),
								'required'             => array( 'grant' ),
							)
						),
						'confirm' => Args::confirm(),
						'lang'    => Args::lang(),
					),
				),
			)
		);
		$org = Args::id( __( 'Organisation ID.', 'rooster-lms' ) );
		$this->route(
			'/orgs/(?P<org>\d+)/access-template',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'set_active' ),
					'permission_callback' => array( $this, 'can_manage_org' ),
					'args'                => array(
						'org'         => $org,
						'template_id' => Args::schema(
							array(
								'description' => __( 'Instance to make active (null or 0 = none). Required.', 'rooster-lms' ),
								'type'        => array( 'integer', 'null' ),
								'minimum'     => 0,
							)
						),
						'confirm'     => Args::confirm(),
						'lang'        => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/orgs/(?P<org>\d+)/access-template/resync',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'resync' ),
					'permission_callback' => array( $this, 'can_manage_org' ),
					'args'                => array(
						'org'         => $org,
						'template_id' => Args::optional_id( __( 'Instance to resync from its master (0 = the active one).', 'rooster-lms' ) ),
						'confirm'     => Args::confirm(),
						'lang'        => Args::lang(),
					),
				),
			)
		);
	}

	private static function rule_list( string $description ): array {
		return Args::schema(
			array(
				'description' => $description,
				'type'        => 'array',
				'maxItems'    => self::MAX_RULES,
				'default'     => array(),
				'items'       => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'job_role_id' => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
						'course_id'   => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
						'item_id'     => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
			)
		);
	}

	public function can_org( \WP_REST_Request $request ) {
		$org = self::int( $request, 'org' );
		return 0 === $org ? $this->can( 'rooster_lms_manage_orgs' ) : $this->can( 'rooster_lms_manage_org', $org );
	}

	public function can_template( \WP_REST_Request $request ) {
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		$template = Services::access_rule_repo()->template( self::int( $request, 'id' ) );
		return $this->object_permission( null !== $template && self::may_edit( $template ) );
	}

	public function can_manage_org( \WP_REST_Request $request ) {
		return $this->can( 'rooster_lms_manage_org', self::int( $request, 'org' ) );
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$org    = self::int( $request, 'org' );
				$active = self::active_of( $org );
				$items  = array();
				foreach ( Services::access_rule_repo()->templates( $org ) as $template ) {
					$items[] = Presenter::template( $template, null !== $active && $active === $template->id );
				}
				return array( 'items' => $items );
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$org    = self::int( $request, 'org' );
				$name   = self::str( $request, 'name' );
				$master = self::int( $request, 'master_id' );
				if ( 0 === $org ) {
					$template = Services::access_templates()->create_master( $name, self::site_actor() );
				} else {
					$template = Services::access_templates()->create_instance( $org, $name, $master > 0 ? $master : null, self::org_actor() );
				}
				Services::strings()->created_in( \RoosterLMS\I18n\TextObject::TEMPLATE, $template->id, $template->name, self::str( $request, 'text_lang' ), \RoosterLMS\Domain\Actor::system() );
				return new \WP_REST_Response( Presenter::template( $template, false ), 201 );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$template = Services::access_templates()->rename( self::int( $request, 'id' ), self::str( $request, 'name' ), self::template_actor( $request ) );
				$active   = self::active_of( $template->org_id );
				return Presenter::template( $template, null !== $active && $active === $template->id );
			}
		);
	}

	public function delete( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$id = self::int( $request, 'id' );
				Services::access_templates()->delete( $id, self::template_actor( $request ) );
				return array(
					'outcome' => 'deleted',
					'id'      => $id,
				);
			}
		);
	}

	public function rules( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				$template = Services::access_rule_repo()->template( self::int( $request, 'id' ) );
				if ( null === $template ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$page  = Reads::matrix_courses( $template, self::int( $request, 'after_course' ), self::int( $request, 'per_page' ) );
				$ids   = $page['ids'];
				$rules = Reads::rules_of_courses( $template->id, $ids );
				$items = Reads::items_of_courses( $ids );
				$units = array();
				foreach ( $items as $list ) {
					foreach ( $list as $item ) {
						$units[] = $item['unit_id'];
					}
				}
				$titles  = Reads::titles( $ids, $units, $lang );
				$courses = array();
				foreach ( $ids as $course_id ) {
					$list = array();
					foreach ( $items[ $course_id ] ?? array() as $item ) {
						$list[] = array(
							'item_id' => $item['item_id'],
							'title'   => $titles['units'][ $item['unit_id'] ] ?? '',
						);
					}
					$courses[] = array(
						'course_id' => $course_id,
						'title'     => $titles['courses'][ $course_id ] ?? '',
						'items'     => $list,
						'rules'     => $rules[ $course_id ] ?? array(),
					);
				}
				return array(
					'courses' => $courses,
					'next'    => $page['more'] && array() !== $ids ? end( $ids ) : null,
				);
			}
		);
	}

	public function save_rules( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id   = self::int( $request, 'id' );
				$diff = new RuleDiff( self::rules_of( $request, 'add' ), self::rules_of( $request, 'remove' ) );
				$bulk = $request->get_param( 'bulk' );
				if ( is_array( $bulk ) ) {
					$template = Services::access_rule_repo()->template( $id );
					if ( null === $template ) {
						DomainError::raise( ErrorCode::NOT_FOUND );
					}
					$diff = Services::access_templates()->bulk_diff(
						$template,
						(int) ( $bulk['job_role_id'] ?? 0 ),
						(int) ( $bulk['category_id'] ?? 0 ),
						! isset( $bulk['subtree'] ) || true === $bulk['subtree'],
						( $bulk['grant'] ?? false ) === true
					);
				}
				return self::change(
					Services::access_templates()->save_rules( $id, $diff, self::template_actor( $request ), self::str( $request, 'confirm' ) ),
					array(
						'id'      => $id,
						'added'   => count( $diff->add ),
						'removed' => count( $diff->remove ),
					)
				);
			}
		);
	}

	public function set_active( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				if ( ! $request->has_param( 'template_id' ) ) {
					return new \WP_Error(
						'rest_missing_callback_param',
						/* translators: %s: parameter name. */
						sprintf( __( 'Missing parameter(s): %s', 'rooster-lms' ), 'template_id' ),
						array(
							'status' => 400,
							'params' => array( 'template_id' ),
						)
					);
				}
				$org = self::int( $request, 'org' );
				$id  = self::int( $request, 'template_id' );
				if ( $id > 0 ) {
					self::instance_of( $org, $id );
				}
				$result = Services::access_templates()->set_active( $org, $id > 0 ? $id : null, self::org_actor(), self::str( $request, 'confirm' ) );
				return self::change(
					$result,
					array(
						'org_id'      => $org,
						'template_id' => self::active_of( $org ),
					)
				);
			}
		);
	}

	public function resync( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$org = self::int( $request, 'org' );
				$id  = self::int( $request, 'template_id' );
				$id  = $id > 0 ? $id : (int) self::active_of( $org );
				if ( $id <= 0 ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'no_active' ) );
				}
				self::instance_of( $org, $id );
				return self::change(
					Services::access_templates()->resync_from_master( $id, self::org_actor(), self::str( $request, 'confirm' ) ),
					array( 'template_id' => $id )
				);
			}
		);
	}

	private static function may_edit( AccessTemplate $template ): bool {
		return $template->is_master()
			? current_user_can( 'rooster_lms_manage_orgs' ) // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability.
			: current_user_can( 'rooster_lms_manage_org', $template->org_id ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- organisation meta capability.
	}

	private static function template_actor( \WP_REST_Request $request ): \RoosterLMS\Domain\Actor {
		$template = Services::access_rule_repo()->template( self::int( $request, 'id' ) );
		return null !== $template && $template->is_master() ? self::site_actor() : self::org_actor();
	}

	private static function active_of( int $org_id ): ?int {
		if ( $org_id <= 0 ) {
			return null;
		}
		Services::org_repo()->forget( $org_id );
		return Services::org_repo()->get( $org_id )?->access_tpl_id;
	}

	private static function instance_of( int $org_id, int $template_id ): void {
		$template = Services::access_rule_repo()->template( $template_id );
		if ( null === $template || $template->org_id !== $org_id ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
	}

	private static function rules_of( \WP_REST_Request $request, string $name ): array {
		$out = array();
		foreach ( self::values( $request, $name ) as $raw ) {
			$rule = AccessRule::from_array( $raw );
			if ( null !== $rule ) {
				$out[] = $rule;
			}
		}
		return $out;
	}
}
