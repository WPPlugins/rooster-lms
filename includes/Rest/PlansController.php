<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Blocks\Render\PlansData;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Plans\Plan;
use RoosterLMS\Plans\PlanBadge;
use RoosterLMS\Plans\PlanCta;
use RoosterLMS\Plans\PlanKind;
use RoosterLMS\Plans\PlanOffer;
use RoosterLMS\Plans\PlanPeriod;
use RoosterLMS\Plans\PlanService;
use RoosterLMS\Plans\PlanStatus;
use RoosterLMS\S1b\OrgPlan;
use RoosterLMS\S1b\PlanLinks;
use RoosterLMS\S1b\PlanPrice;

defined( 'ABSPATH' ) || exit;

final class PlansController extends Controller {

	public const MAX_AGE = 300;

	public function register_routes(): void {
		$plan_fields = self::plan_fields();
		$this->route(
			'/plans',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'grid' ),
					'permission_callback' => array( $this, 'public_read' ),
					'args'                => array(
						'kind' => Args::choice( array( 'all', 'organisation', 'individual' ), 'all', __( 'Plans for organisations, individuals or both.', 'rooster-lms' ) ),
						'ids'  => Args::id_set( __( 'Only these plans, in this order.', 'rooster-lms' ), PlansData::MAX ),
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_manage_plans' ),
					'args'                => array_merge(
						array(
							'title' => Args::schema(
								array(
									'description' => __( 'The plan\'s name (its text post in the site language).', 'rooster-lms' ),
									'type'        => 'string',
									'minLength'   => 1,
									'maxLength'   => 190,
									'required'    => true,
								)
							),
						),
						$plan_fields,
						array( 'lang' => Args::lang() )
					),
				),
			)
		);
		$this->route(
			'/plans/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage_plans' ),
					'args'                => array_merge(
						array( 'id' => Args::id( __( 'Plan ID.', 'rooster-lms' ) ) ),
						$plan_fields,
						array( 'lang' => Args::lang() )
					),
				),
			)
		);
		$org = Args::id( __( 'Organisation ID.', 'rooster-lms' ) );
		$this->route(
			'/orgs/(?P<org>\d+)/plan',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'org_plan' ),
					'permission_callback' => array( $this, 'can_read_org_plan' ),
					'args'                => array(
						'org'  => $org,
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'org_plan_change' ),
					'permission_callback' => array( $this, 'can_manage_plans' ),
					'args'                => array(
						'org'     => $org,
						'op'      => Args::schema(
							array(
								'description' => __( 'assign (or change the plan), extend, seats or cancel.', 'rooster-lms' ),
								'type'        => 'string',
								'enum'        => OrgPlan::OPS,
								'required'    => true,
							)
						),
						'plan_id' => Args::optional_id( __( 'The plan to assign (op assign).', 'rooster-lms' ) ),
						'ends_at' => Args::schema(
							array(
								'description' => __( 'New end date, Y-m-d in the site\'s time zone (op extend; empty: one more term).', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^(\d{4}-\d{2}-\d{2})?$',
								'default'     => '',
							)
						),
						'seats'   => Args::schema(
							array(
								'description' => __( 'Seats (op seats; null = unlimited).', 'rooster-lms' ),
								'type'        => array( 'integer', 'null' ),
								'minimum'     => 0,
								'maximum'     => 1000000,
								'default'     => null,
							)
						),
						'confirm' => Args::confirm(),
						'lang'    => Args::lang(),
					),
				),
			)
		);
	}

	public static function plan_fields(): array {
		$enum  = static fn( string $description, array $values ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'enum'        => $values,
			)
		);
		$slugs = static fn( string $enum_class ): array => array_map( static fn( $c ): string => $c->slug(), $enum_class::cases() );
		return array(
			'kind'                => $enum( __( 'organisation or individual.', 'rooster-lms' ), $slugs( PlanKind::class ) ),
			'status'              => $enum( __( 'active, hidden or archived.', 'rooster-lms' ), $slugs( PlanStatus::class ) ),
			'period'              => $enum( __( 'one_off, month or year.', 'rooster-lms' ), $slugs( PlanPeriod::class ) ),
			'cta'                 => $enum( __( 'apply, buy, contact or link.', 'rooster-lms' ), $slugs( PlanCta::class ) ),
			'badge'               => $enum( __( 'none, popular, best_value or special.', 'rooster-lms' ), $slugs( PlanBadge::class ) ),
			'period_count'        => Args::optional_integer( __( 'Periods per term (1–36).', 'rooster-lms' ), 1, 36 ),
			'seat_limit'          => Args::schema(
				array(
					'description' => __( 'Seats of an organisation plan (null = unlimited).', 'rooster-lms' ),
					'type'        => array( 'integer', 'null' ),
					'minimum'     => 0,
					'maximum'     => 1000000,
				)
			),
			'display_price_minor' => Args::schema(
				array(
					'description' => __( 'Display price in minor units (cents; null = none).', 'rooster-lms' ),
					'type'        => array( 'integer', 'null' ),
					'minimum'     => 0,
				)
			),
			'currency'            => Args::schema(
				array(
					'description' => __( 'ISO 4217 currency code ("" = the shop\'s).', 'rooster-lms' ),
					'type'        => 'string',
					'pattern'     => '^([A-Za-z]{3})?$',
				)
			),
			'access_template_id'  => Args::optional_integer( __( 'Master access template (0 = none).', 'rooster-lms' ), 0 ),
			'flow_id'             => Args::optional_integer( __( 'Admission flow of an apply plan (Rooster LMS Pro; 0 = none).', 'rooster-lms' ), 0 ),
			'cta_url'             => Args::schema(
				array(
					'description' => __( 'Page of a contact or link plan.', 'rooster-lms' ),
					'type'        => 'string',
					'maxLength'   => 500,
				)
			),
			'sort'                => Args::optional_integer( __( 'Order in the grid (lowest first).', 'rooster-lms' ), 0, 100000 ),
			'badge_text'          => Args::schema(
				array(
					'description' => __( 'The badge\'s own words in the site\'s default language ("" = the badge\'s default; at most 40 characters; translated with WPML or Polylang).', 'rooster-lms' ),
					'type'        => 'string',
					'maxLength'   => 200,
				)
			),
			'compare_price_minor' => Args::schema(
				array(
					'description' => __( 'The earlier ("was") price in minor units, entered as the display price and above it (null = none).', 'rooster-lms' ),
					'type'        => array( 'integer', 'null' ),
					'minimum'     => 1,
				)
			),
			'offer_ends_at'       => Args::schema(
				array(
					'description' => __( 'The end of the special offer in the site\'s time zone, YYYY-MM-DDTHH:MM or YYYY-MM-DD HH:MM[:SS] ("" or null = none); stored in UTC.', 'rooster-lms' ),
					'type'        => array( 'string', 'null' ),
					'maxLength'   => 25,
				)
			),
			'courses'             => Args::schema(
				array(
					'description' => __( 'Courses an individual plan opens (replaces the set; with categories).', 'rooster-lms' ),
					'type'        => 'array',
					'items'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'maxItems'    => 2000,
					'uniqueItems' => true,
				)
			),
			'categories'          => Args::schema(
				array(
					'description' => __( 'Course categories an individual plan opens (replaces the set; with courses).', 'rooster-lms' ),
					'type'        => 'array',
					'items'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'maxItems'    => 500,
					'uniqueItems' => true,
				)
			),
		);
	}

	public function public_read( \WP_REST_Request $request ): bool {
		unset( $request );
		return true;
	}

	public function can_manage_plans( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( PlanService::CAP );
	}

	public function can_read_org_plan( \WP_REST_Request $request ) {
		return $this->can( 'rooster_lms_manage_org', self::int( $request, 'org' ) );
	}

	public function grid( \WP_REST_Request $request ) {
		$response = $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				$kind = self::str( $request, 'kind' );
				return array(
					'plans'   => PlansData::cards( 'all' === $kind ? '' : $kind, array_map( 'intval', self::values( $request, 'ids' ) ), $lang ),
					'heading' => \RoosterLMS\Blocks\Render\Plans::default_heading(),
				);
			}
		);
		if ( $response instanceof \WP_REST_Response ) {
			$response->header( 'Cache-Control', ( \RoosterLMS\S1b\PlanPrice::per_viewer() ? 'private' : 'public' ) . ', max-age=' . self::MAX_AGE );
		}
		return $response;
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$actor = self::site_actor();
				$plan  = Services::plans()->create( self::offer_fields( $request, null ) + self::fields( $request ), self::str( $request, 'title' ), $actor );
				self::courses( $request, $plan->id, $actor );
				return new \WP_REST_Response( self::admin_shape( Services::plan_repo()->get( $plan->id ) ?? $plan, $lang ), 201 );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): array {
				$actor = self::site_actor();
				$id    = self::int( $request, 'id' );
				$old   = Services::plan_repo()->get( $id );
				if ( null === $old ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$plan = Services::plans()->update( $id, self::offer_fields( $request, $old ) + self::fields( $request ), $actor );
				self::courses( $request, $id, $actor );
				return self::admin_shape( Services::plan_repo()->get( $plan->id ) ?? $plan, $lang );
			}
		);
	}

	public function org_plan( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				return self::no_store( OrgPlan::summary( self::int( $request, 'org' ), $lang ) );
			}
		);
	}

	public function org_plan_change( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$org    = self::int( $request, 'org' );
				$result = OrgPlan::apply(
					$org,
					self::str( $request, 'op' ),
					array(
						'plan_id' => self::int( $request, 'plan_id' ),
						'confirm' => self::str( $request, 'confirm' ),
						'ends_at' => self::str( $request, 'ends_at' ),
						'seats'   => $request->get_param( 'seats' ),
					),
					self::site_actor()
				);
				if ( null === $result['assignment'] && $result['change']->needs_confirmation ) {
					return Errors::needs_confirmation( $result['change'] );
				}
				return self::no_store( array_merge( OrgPlan::summary( $org, $lang ), array( 'change' => $result['change']->to_array() ) ) );
			}
		);
	}

	private static function fields( \WP_REST_Request $request ): array {
		$out = array();
		foreach ( array( 'kind', 'status', 'period', 'cta', 'badge', 'currency', 'cta_url' ) as $key ) {
			if ( $request->has_param( $key ) && null !== $request->get_param( $key ) ) {
				$out[ $key ] = self::str( $request, $key );
			}
		}
		foreach ( array( 'period_count', 'access_template_id', 'flow_id', 'sort' ) as $key ) {
			if ( $request->has_param( $key ) && null !== $request->get_param( $key ) ) {
				$out[ $key ] = self::int( $request, $key );
			}
		}
		foreach ( array( 'seat_limit', 'display_price_minor' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$value       = $request->get_param( $key );
				$out[ $key ] = null === $value ? null : (int) $value;
			}
		}
		if ( isset( $out['cta'] ) && ! PlanLinks::available( PlanCta::from_slug( (string) $out['cta'] ) ?? PlanCta::CONTACT ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cta' ) );
		}
		return $out;
	}

	private static function offer_fields( \WP_REST_Request $request, ?Plan $old ): array {
		if ( ! $request->has_param( 'badge_text' ) && ! $request->has_param( 'compare_price_minor' ) && ! $request->has_param( 'offer_ends_at' ) ) {
			return array();
		}
		$settings = null === $old ? array() : $old->settings;
		if ( $request->has_param( 'badge_text' ) ) {
			$settings['badge_text'] = (string) $request->get_param( 'badge_text' );
		}
		if ( $request->has_param( 'compare_price_minor' ) ) {
			$value                           = $request->get_param( 'compare_price_minor' );
			$settings['compare_price_minor'] = null === $value ? null : (int) $value;
		}
		if ( $request->has_param( 'offer_ends_at' ) ) {
			$ends = PlanOffer::local_to_utc( (string) $request->get_param( 'offer_ends_at' ) );
			if ( null === $ends ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'offer_ends_at' ) );
			}
			$settings['offer_ends_at'] = $ends;
		}
		return array( 'settings' => $settings );
	}

	private static function courses( \WP_REST_Request $request, int $plan_id, Actor $actor ): void {
		if ( ! $request->has_param( 'courses' ) && ! $request->has_param( 'categories' ) ) {
			return;
		}
		$set = Services::plan_repo()->courses( $plan_id );
		Services::plans()->set_courses(
			$plan_id,
			$request->has_param( 'courses' ) ? array_map( 'intval', self::values( $request, 'courses' ) ) : $set['courses'],
			$request->has_param( 'categories' ) ? array_map( 'intval', self::values( $request, 'categories' ) ) : $set['categories'],
			$actor
		);
	}

	public static function admin_shape( Plan $plan, string $lang ): array {
		$set = Services::plan_repo()->courses( $plan->id );
		return array(
			'id'                  => $plan->id,
			'title'               => OrgPlan::titles( array( $plan->id ), $lang )[ $plan->id ] ?? '',
			'post_id'             => $plan->home_post_id,
			'kind'                => $plan->kind->slug(),
			'status'              => $plan->status->slug(),
			'seat_limit'          => $plan->seat_limit,
			'period'              => $plan->period->slug(),
			'period_count'        => $plan->period_count,
			'display_price_minor' => $plan->display_price_minor,
			'currency'            => $plan->currency,
			'price_html'          => PlanPrice::display( $plan ),
			'access_template_id'  => $plan->access_template_id,
			'cta'                 => $plan->cta->slug(),
			'cta_url'             => $plan->cta_url,
			'flow_id'             => $plan->flow_id,
			'badge'               => $plan->badge->slug(),
			'badge_text'          => PlanOffer::badge_text( $plan ),
			'compare_price_minor' => PlanOffer::compare_minor( $plan ),
			'offer_ends_at'       => PlanOffer::utc_to_local_input( PlanOffer::ends_at( $plan ) ),
			'offer_ends_at_gmt'   => PlanOffer::ends_at( $plan ),
			'sort'                => $plan->sort,
			'courses'             => $set['courses'],
			'categories'          => $set['categories'],
			'assignments'         => Services::plan_repo()->open_counts( array( $plan->id ) )[ $plan->id ] ?? 0,
		);
	}
}
