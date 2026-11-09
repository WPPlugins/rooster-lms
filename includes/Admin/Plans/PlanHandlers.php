<?php

namespace RoosterLMS\Admin\Plans;

use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\BulkOutcome;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\OrgHandlers;
use RoosterLMS\Admin\Request;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Plans\AssignmentSource;
use RoosterLMS\Plans\PlanCta;
use RoosterLMS\Plans\PlanKind;
use RoosterLMS\Plans\PlanOffer;
use RoosterLMS\Plans\PlanService;
use RoosterLMS\Plans\PlanStatus;
use RoosterLMS\S1b\OrgPlan;
use RoosterLMS\S1b\PlanLinks;

defined( 'ABSPATH' ) || exit;

final class PlanHandlers {

	public const CREATE      = 'rooster_lms_plan_create';
	public const SAVE        = 'rooster_lms_plan_save';
	public const ORDER       = 'rooster_lms_plans_order';
	public const ASSIGN_USER = 'rooster_lms_plan_assign_user';
	public const PERSON      = 'rooster_lms_plan_person';
	public const ARCHIVE     = 'rooster_lms_plan_archive';
	public const RESTORE     = 'rooster_lms_plan_restore';
	public const DELETE      = 'rooster_lms_plan_delete';
	public const BULK        = 'rooster_lms_plans_bulk';
	public const TEXTS       = 'rooster_lms_plan_texts';

	public const ACTIONS = array(
		self::CREATE      => 'create',
		self::SAVE        => 'save',
		self::ORDER       => 'order',
		self::ASSIGN_USER => 'assign_user',
		self::PERSON      => 'person',
		self::ARCHIVE     => 'archive',
		self::RESTORE     => 'restore',
		self::DELETE      => 'delete',
		self::BULK        => 'bulk',
		self::TEXTS       => 'texts',
	);

	public function create(): void {
		AdminPost::verify( self::CREATE, PlanService::CAP );
		$title = Request::posted_text( 'title', 190 );
		$kind  = PlanKind::from_slug( Request::posted_key( 'kind' ) ) ?? PlanKind::ORGANISATION;
		$id    = 0;
		$key   = self::attempt(
			static function () use ( $title, $kind, &$id ): string {
				if ( '' === trim( $title ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'title' ) );
				}
				$plan = Services::plans()->create(
					array(
						'kind'   => $kind,
						'status' => PlanStatus::HIDDEN,
					),
					$title,
					AdminPost::actor()
				);
				$id   = $plan->id;
				return 'plan_created';
			}
		);
		self::redirect( $id > 0 ? PlansPage::edit_url( $id ) : PlansPage::url( array( 'action' => 'new' ) ), $key );
	}

	public function texts(): void {
		$id   = AdminPost::verify( self::TEXTS, PlanService::CAP );
		$type = get_post_type_object( \RoosterLMS\Plans\PlansModule::POST_TYPE );
		if ( null === $type || ! current_user_can( $type->cap->create_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the post type's own capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$lang = Request::posted_text( 'lang', 20 );
		$post = 0;
		$key  = self::attempt(
			static function () use ( $id, $lang, &$post ): string {
				$post = Services::plans()->write_texts( $id, $lang, AdminPost::actor() );
				return 'plan_saved';
			}
		);
		$edit = $post > 0 ? get_edit_post_link( $post, 'raw' ) : '';
		if ( is_string( $edit ) && '' !== $edit ) {
			wp_safe_redirect( $edit );
			exit;
		}
		self::redirect( PlansPage::edit_url( $id ), $key );
	}

	public function save(): void {
		$id   = AdminPost::verify( self::SAVE, PlanService::CAP );
		$data = self::posted_fields();
		$key  = self::attempt(
			static function () use ( $id, $data ): string {
				return self::save_plan( $id, $data, AdminPost::actor() );
			}
		);
		self::redirect( \RoosterLMS\Admin\EditLanguage::back( PlansPage::edit_url( $id ) ), $key );
	}

	public static function save_plan( int $id, array $data, Actor $actor ): string {
		$price = trim( (string) ( $data['display_price'] ?? '' ) );
		if ( '' !== $price && 1 !== preg_match( '/^\d{1,9}([.,]\d{1,2})?$/', $price ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'price' ) );
		}
		$cta = PlanCta::from_slug( (string) ( $data['cta'] ?? '' ) );
		$old = Services::plan_repo()->get( $id );
		if ( null === $old ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( null !== $cta && $cta !== $old->cta && ! PlanLinks::available( $cta ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cta' ) );
		}
		$fields = array(
			'status'              => (string) ( $data['status'] ?? $old->status->slug() ),
			'kind'                => (string) ( $data['kind'] ?? $old->kind->slug() ),
			'period'              => (string) ( $data['period'] ?? $old->period->slug() ),
			'period_count'        => (int) ( $data['period_count'] ?? $old->period_count ),
			'seat_limit'          => '' === (string) ( $data['seat_limit'] ?? '' ) ? null : (int) $data['seat_limit'],
			'display_price_minor' => '' === $price ? null : (int) round( (float) str_replace( ',', '.', $price ) * 100 ),
			'currency'            => (string) ( $data['currency'] ?? '' ),
			'access_template_id'  => (int) ( $data['access_template_id'] ?? 0 ),
			'cta'                 => null === $cta ? $old->cta->slug() : $cta->slug(),
			'cta_url'             => (string) ( $data['cta_url'] ?? '' ),
			'badge'               => (string) ( $data['badge'] ?? $old->badge->slug() ),
		);
		if ( array_key_exists( 'flow_id', $data ) ) {
			$fields['flow_id'] = (int) $data['flow_id'];
		}
		$lang        = (string) ( $data['edit_lang'] ?? '' );
		$translation = null;
		$base        = PlanOffer::badge_text( $old );
		if ( '' !== $lang && array_key_exists( 'badge_text', $data ) && '' !== $base ) {
			$translation = trim( sanitize_text_field( (string) $data['badge_text'] ) );
			if ( mb_strlen( $translation ) > PlanOffer::BADGE_MAX ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'badge_text' ) );
			}
			unset( $data['badge_text'] );
		}
		$offer = self::offer_settings( $data, $old->settings );
		if ( null !== $offer ) {
			$fields['settings'] = $offer;
		}
		$plan = Services::plans()->update( $id, $fields, $actor );
		if ( null !== $translation ) {
			Services::strings()->save_translation( TextObject::PLAN, $id, $base, $lang, $translation, $actor, PlanOffer::FIELD );
		} elseif ( '' !== $lang && '' === $base && '' !== PlanOffer::badge_text( $plan ) ) {
			Services::strings()->created_in( TextObject::PLAN, $id, PlanOffer::badge_text( $plan ), $lang, $actor, PlanOffer::FIELD );
		}
		if ( PlanKind::INDIVIDUAL === $plan->kind ) {
			Services::plans()->set_courses( $id, (array) ( $data['courses'] ?? array() ), (array) ( $data['categories'] ?? array() ), $actor );
		}
		$ends = PlanOffer::ends_at( $plan );
		return '' !== $ends && (int) PlanOffer::timestamp( $ends ) <= Clock::timestamp() ? 'plan_saved_offer_past' : 'plan_saved';
	}

	public static function offer_settings( array $data, array $settings ): ?array {
		if ( ! array_key_exists( 'badge_text', $data ) && ! array_key_exists( 'compare_price', $data ) && ! array_key_exists( 'offer_ends_at', $data ) ) {
			return null;
		}
		if ( array_key_exists( 'badge_text', $data ) ) {
			$settings['badge_text'] = (string) $data['badge_text'];
		}
		if ( array_key_exists( 'compare_price', $data ) ) {
			$compare = trim( (string) $data['compare_price'] );
			if ( '' !== $compare && 1 !== preg_match( '/^\d{1,9}([.,]\d{1,2})?$/', $compare ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'compare_price' ) );
			}
			$settings['compare_price_minor'] = '' === $compare ? null : (int) round( (float) str_replace( ',', '.', $compare ) * 100 );
		}
		if ( array_key_exists( 'offer_ends_at', $data ) ) {
			$ends = PlanOffer::local_to_utc( (string) $data['offer_ends_at'] );
			if ( null === $ends ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'offer_ends_at' ) );
			}
			$settings['offer_ends_at'] = $ends;
		}
		return $settings;
	}

	public function order(): void {
		AdminPost::verify( self::ORDER, PlanService::CAP );
		$ids  = Request::posted_ints( 'order' );
		$move = Request::posted_text( 'move', 40 );
		$key  = self::attempt(
			static function () use ( $ids, $move ): string {
				return self::reorder( $ids, $move, AdminPost::actor() );
			}
		);
		self::redirect( PlansPage::url(), $key );
	}

	public static function reorder( array $ids, string $move, Actor $actor ): string {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( 1 === preg_match( '/^(\d+):(up|down)$/', $move, $m ) ) {
			$at = array_search( (int) $m[1], $ids, true );
			if ( false !== $at ) {
				$to = 'up' === $m[2] ? $at - 1 : $at + 1;
				if ( $to >= 0 && $to < count( $ids ) ) {
					$tmp        = $ids[ $to ];
					$ids[ $to ] = $ids[ $at ];
					$ids[ $at ] = $tmp;
				}
			}
		}
		$plans   = Services::plan_repo()->get_many( $ids );
		$changed = 0;
		foreach ( $ids as $n => $id ) {
			$sort = ( $n + 1 ) * 10;
			if ( isset( $plans[ $id ] ) && $sort !== $plans[ $id ]->sort ) {
				Services::plans()->update( $id, array( 'sort' => $sort ), $actor );
				++$changed;
			}
		}
		return $changed > 0 ? 'plans_ordered' : 'nothing';
	}

	public function assign_user(): void {
		AdminPost::verify( self::ASSIGN_USER, PlanService::CAP );
		$plan = Request::posted_int( 'plan' );
		$user = OrgHandlers::find_user( Request::posted_text( 'user', 190 ) );
		$ends = Request::posted_text( 'ends_at', 10 );
		$key  = null === $user ? 'user_not_found' : self::attempt(
			static function () use ( $plan, $user, $ends ): string {
				$options = array( 'source' => AssignmentSource::MANUAL );
				if ( '' !== $ends ) {
					$options['ends_at'] = self::day_end( $ends );
				}
				Services::plan_assignments()->assign_user( $plan, (int) $user->ID, AdminPost::actor(), $options );
				return 'plan_assigned';
			}
		);
		self::redirect( PlansPage::url( array( 'view' => 'assignments' ) ), $key );
	}

	public function person(): void {
		$id   = AdminPost::verify( self::PERSON, PlanService::CAP );
		$op   = Request::posted_key( 'op' );
		$ends = Request::posted_text( 'ends_at', 10 );
		$key  = self::attempt(
			static function () use ( $id, $op, $ends ): string {
				$a = Services::plan_repo()->assignment( $id );
				if ( null === $a || $a->org_id > 0 ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( 'cancel' === $op ) {
					Services::plan_assignments()->cancel( $id, AdminPost::actor() );
					return 'plan_cancelled';
				}
				Services::plan_assignments()->extend( $id, OrgPlan::end_of( $a, $ends ), AdminPost::actor() );
				return 'plan_extended';
			}
		);
		self::redirect( PlansPage::url( array( 'view' => 'assignments' ) ), $key );
	}

	public static function posted_fields(): array {
		$out = array(
			'status'             => Request::posted_key( 'status' ),
			'kind'               => Request::posted_key( 'kind' ),
			'period'             => Request::posted_key( 'period' ),
			'period_count'       => Request::posted_int( 'period_count' ),
			'seat_limit'         => Request::posted_text( 'seat_limit', 12 ),
			'display_price'      => Request::posted_text( 'display_price', 20 ),
			'currency'           => Request::posted_text( 'currency', 3 ),
			'access_template_id' => Request::posted_int( 'access_template_id' ),
			'cta'                => Request::posted_key( 'cta' ),
			'cta_url'            => Request::posted_link( 'cta_url' ),
			'badge'              => Request::posted_key( 'badge' ),
			'courses'            => Request::posted_ints( 'courses' ),
			'categories'         => Request::posted_ints( 'categories' ),
		);
		if ( Request::posted_has( 'flow_id' ) ) {
			$out['flow_id'] = Request::posted_int( 'flow_id' );
		}
		$out['edit_lang'] = NameFields::posted_language();
		foreach ( array(
			'badge_text'    => 100,
			'compare_price' => 20,
			'offer_ends_at' => 20,
		) as $key => $max ) {
			if ( Request::posted_has( $key ) ) {
				$out[ $key ] = Request::posted_text( $key, $max );
			}
		}
		return $out;
	}

	public static function day_end( string $date ): string {
		$local = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $date . ' 23:59:59', wp_timezone() ) : false;
		if ( false === $local ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'ends_at' ) );
		}
		return $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	public static function attempt( callable $callback ): string {
		try {
			return (string) $callback();
		} catch ( DomainError $e ) {
			return PlanNotice::of_error( $e );
		} catch ( DbError $e ) {
			unset( $e );
			return ErrorCode::DB->value;
		}
	}

	public function archive(): void {
		$id     = AdminPost::verify( self::ARCHIVE, PlanService::CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::plans()->archive( $id, AdminPost::actor() );
				return 'object_archived';
			}
		);
		AdminPost::redirect( AdminPost::back( PlansPage::url() ), $result[0] );
	}

	public function restore(): void {
		$id     = AdminPost::verify( self::RESTORE, PlanService::CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::plans()->restore( $id, AdminPost::actor() );
				return 'object_restored';
			}
		);
		AdminPost::redirect( AdminPost::back( PlansPage::url() ), $result[0] );
	}

	public function delete(): void {
		$id   = AdminPost::verify( self::DELETE, PlanService::CAP );
		$back = AdminPost::back( PlansPage::url() );
		try {
			Services::plans()->delete( $id, AdminPost::actor() );
			$key = 'object_deleted';
			if ( Request::posted_int( 'plan' ) > 0 || str_contains( $back, 'action=edit' ) ) {
				$back = PlansPage::url();
			}
		} catch ( DomainError $e ) {
			$key = AdminPost::in_use( $e, self::archivable( $id ) ? RowActions::url( self::ARCHIVE, $id ) : '' );
		} catch ( DbError $e ) {
			unset( $e );
			$key = ErrorCode::DB->value;
		}
		AdminPost::redirect( $back, $key );
	}

	public function bulk(): void {
		$request = Bulk::read( self::BULK, PlanService::CAP );
		$outcome = new BulkOutcome( self::BULK );
		$actor   = AdminPost::actor();
		$plans   = Services::plans();
		$verbs   = array(
			Bulk::ARCHIVE => 'archived',
			Bulk::RESTORE => 'restored',
			Bulk::DELETE  => 'deleted',
		);
		$back    = AdminPost::back( PlansPage::url() );
		if ( ! isset( $verbs[ $request['op'] ] ) || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		$titles = OrgPlan::titles( $request['ids'], \RoosterLMS\I18n\Switcher::current() );
		$call   = match ( $request['op'] ) {
			Bulk::ARCHIVE => static fn( int $i ) => $plans->archive( $i, $actor ),
			Bulk::RESTORE => static fn( int $i ) => $plans->restore( $i, $actor ),
			default => static fn( int $i ) => $plans->delete( $i, $actor ),
		};
		foreach ( $request['ids'] as $id ) {
			$outcome->apply( $id, $call, (string) ( $titles[ $id ] ?? '' ) );
		}
		$outcome->redirect( $back, $verbs[ $request['op'] ], Bulk::ARCHIVE, static fn( int $i ): bool => self::archivable( $i ) );
	}

	private static function archivable( int $id ): bool {
		return PlanStatus::ARCHIVED !== ( Services::plan_repo()->get( $id )?->status ?? PlanStatus::ARCHIVED );
	}

	private static function redirect( string $url, string $key ): void {
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( PlanNotice::url( $url, $key ) ) );
		exit;
	}
}
