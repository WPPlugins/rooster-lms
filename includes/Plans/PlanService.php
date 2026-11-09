<?php

namespace RoosterLMS\Plans;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Domain\Uses;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class PlanService {

	public const CAP = 'rooster_lms_manage_plans';

	public const FIELDS = array( 'kind', 'status', 'seat_limit', 'period', 'period_count', 'display_price_minor', 'currency', 'access_template_id', 'cta', 'cta_url', 'flow_id', 'badge', 'sort', 'settings' );

	private static int $adopting = 0;

	public function create( array $data, string $title, Actor $actor ): Plan {
		self::authorize( $actor );
		$v       = self::clean( $data, null );
		$post_id = 0;
		if ( '' !== trim( $title ) ) {
			$inserted = wp_insert_post(
				array(
					'post_type'   => PlansModule::POST_TYPE,
					'post_title'  => sanitize_text_field( $title ),
					'post_status' => 'publish',
					'post_author' => max( 0, $actor->user_id ),
				),
				true
			);
			if ( is_wp_error( $inserted ) || (int) $inserted <= 0 ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'post' ) );
			}
			$post_id = (int) $inserted;
			$mapped  = Services::plan_repo()->id_for_post( $post_id );
			if ( $mapped > 0 ) {
				return $this->update( $mapped, $data, $actor );
			}
		}
		$id = $this->insert( $v, $post_id, $actor );
		if ( $post_id > 0 ) {
			Transaction::run(
				static function () use ( $id, $post_id ): void {
				Db::query( 'INSERT IGNORE INTO %i (post_id, object_type, object_id, lang) VALUES (%d, %d, %d, %s)', Db::table( 'object_posts' ), $post_id, ObjectType::PLAN->value, $id, self::post_lang( $post_id ) );
				}
			);
		}
		Services::plan_repo()->forget();
		$plan = Services::plan_repo()->get( $id );
		if ( null !== $plan ) {
			PlanOffer::register( $plan );
		}
		return $plan;
	}

	public function update( int $id, array $data, Actor $actor ): Plan {
		self::authorize( $actor );
		$old = Services::plan_repo()->get( $id );
		if ( null === $old ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$v = self::clean( $data, $old );
		Transaction::run(
			static function () use ( $id, $v, $old, $actor ): void {
			self::hold_template( $v, $old );
				self::hold_flow( $v, $old );
				if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'plans' ), $id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				Db::query(

						'UPDATE %i SET kind = %d, status = %d, period = %d, period_count = %d, currency = %s, cta = %d, cta_url = %s, badge = %d, sort = %d, settings = %s, updated_at = %s WHERE id = %d',
						Db::table( 'plans' ),
						$v['kind'],
						$v['status'],
						$v['period'],
						$v['period_count'],
						$v['currency'],
						$v['cta'],
						$v['cta_url'],
						$v['badge'],
						$v['sort'],
						$v['settings'],
						Transaction::now(),
						$id

				);
				self::write_nullables( $id, $v );
				( new EventWriter() )->record( new Event( Verb::PLAN_CHANGED, $actor, 0, 0, 0, 0, 0, null, $id ) );
			}
		);
		Services::plan_repo()->forget();
		$plan = Services::plan_repo()->get( $id );
		if ( null !== $plan ) {
			PlanOffer::register( $plan, PlanOffer::badge_text( $old ) );
		}
		self::changed( $id );
		return $plan;
	}

	public function set_courses( int $id, array $course_ids, array $category_ids, Actor $actor ): void {
		self::authorize( $actor );
		if ( null === Services::plan_repo()->get( $id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$course_ids   = CourseRepository::ids( $course_ids );
		$category_ids = CourseRepository::ids( $category_ids );
		if ( count( Services::course_repo()->get_many( $course_ids ) ) !== count( $course_ids ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'course' ) );
		}
		foreach ( $category_ids as $category_id ) {
			$category = Services::category_repo()->get( $category_id );
			if ( null === $category || \RoosterLMS\Categories\CategoryTaxonomy::COURSE !== $category->taxonomy ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'category' ) );
			}
		}
		Transaction::run(
			static function () use ( $id, $course_ids, $category_ids, $actor ): void {
				global $wpdb;
				Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'plans' ), $id );
				Db::query( 'DELETE FROM %i WHERE plan_id = %d', Db::table( 'plan_courses' ), $id );
				$values = array();
				foreach ( $course_ids as $course_id ) {
					$values[] = SqlPart::of( '(%d, %d, 0)', $id, $course_id );
				}
				foreach ( $category_ids as $category_id ) {
					$values[] = SqlPart::of( '(%d, 0, %d)', $id, $category_id );
				}
				if ( array() !== $values ) {
					Db::query( SqlPart::of( 'INSERT INTO %i (plan_id, course_id, category_id) VALUES ', Db::table( 'plan_courses' ) )->add( SqlPart::join( ', ', $values ) ) );
				}
				Db::query( 'UPDATE %i SET updated_at = %s WHERE id = %d', Db::table( 'plans' ), Transaction::now(), $id );
				( new EventWriter() )->record( new Event( Verb::PLAN_CHANGED, $actor, 0, 0, 0, 0, 0, (float) ( count( $course_ids ) + count( $category_ids ) ), $id ) );
			}
		);
		Services::plan_repo()->forget();
		self::changed( $id );
	}

	public function set_course_membership( int $plan_id, int $course_id, bool $in, Actor $actor ): bool {
		self::authorize( $actor );
		if ( $course_id <= 0 || null === Services::course_repo()->get( $course_id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'course' ) );
		}
		$changed = Transaction::run(
			static function () use ( $plan_id, $course_id, $in, $actor ): bool {
			$plan = Db::row( 'SELECT id, kind, status FROM %i WHERE id = %d FOR UPDATE', Db::table( 'plans' ), $plan_id );
				if ( null === $plan ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( PlanKind::INDIVIDUAL->value !== (int) $plan['kind'] || ( $in && PlanStatus::ARCHIVED->value === (int) $plan['status'] ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'plan' ) );
				}
				$rows = $in
					? Db::query( 'INSERT IGNORE INTO %i (plan_id, course_id, category_id) VALUES (%d, %d, 0)', Db::table( 'plan_courses' ), $plan_id, $course_id )
					: Db::query( 'DELETE FROM %i WHERE plan_id = %d AND course_id = %d AND category_id = 0', Db::table( 'plan_courses' ), $plan_id, $course_id );
				if ( $rows <= 0 ) {
					return false;
				}
				$size = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE plan_id = %d LOCK IN SHARE MODE', Db::table( 'plan_courses' ), $plan_id );
				Db::query( 'UPDATE %i SET updated_at = %s WHERE id = %d', Db::table( 'plans' ), Transaction::now(), $plan_id );
				( new EventWriter() )->record( new Event( Verb::PLAN_CHANGED, $actor, 0, 0, 0, 0, 0, (float) $size, $plan_id ) );
				return true;
			}
		);
		Services::plan_repo()->forget();
		if ( true === $changed ) {
			self::changed( $plan_id );
		}
		return true === $changed;
	}

	public function write_texts( int $id, string $lang, Actor $actor ): int {
		self::authorize( $actor );
		$plan = Services::plan_repo()->get( $id );
		if ( null === $plan ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'reason' => 'plan' ) );
		}
		$lang = Language::normalize( $lang );
		$lang = '' !== $lang ? $lang : Language::site_language();
		$have = (int) Db::value( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d AND lang = %s /* outside-tx */', Db::table( 'object_posts' ), ObjectType::PLAN->value, $id, $lang );
		if ( $have > 0 ) {
			return $have;
		}
		$title          = \RoosterLMS\S1b\OrgPlan::titles( array( $id ), $lang )[ $id ] ?? '';
		self::$adopting = $id;
		try {
			$post_id = wp_insert_post(
				array(
					'post_type'   => PlansModule::POST_TYPE,
					'post_title'  => sanitize_text_field( '' !== trim( $title ) ? $title : '#' . $id ),
					'post_status' => 'draft',
					'post_author' => max( 0, $actor->user_id ),
				),
				true
			);
			if ( ! is_wp_error( $post_id ) && (int) $post_id > 0 ) {
				Providers::current()->set_post_language( (int) $post_id, $lang, $plan->home_post_id );
			}
		} finally {
			self::$adopting = 0;
		}
		if ( is_wp_error( $post_id ) || (int) $post_id <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'post' ) );
		}
		$post_id = (int) $post_id;
		$kept    = (int) Transaction::run(
			static function () use ( $id, $post_id, $lang ): int {
				$taken = (int) Db::value( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d AND lang = %s AND post_id <> %d FOR UPDATE', Db::table( 'object_posts' ), ObjectType::PLAN->value, $id, $lang, $post_id );
				if ( $taken > 0 ) {
					return $taken;
				}
				$row = Db::row( 'SELECT object_type, object_id FROM %i WHERE post_id = %d FOR UPDATE', Db::table( 'object_posts' ), $post_id );
				if ( null === $row ) {
					Db::query( 'INSERT INTO %i (post_id, object_type, object_id, lang) VALUES (%d, %d, %d, %s)', Db::table( 'object_posts' ), $post_id, ObjectType::PLAN->value, $id, $lang );
				} else {
					Db::query( 'UPDATE %i SET object_type = %d, object_id = %d, lang = %s WHERE post_id = %d', Db::table( 'object_posts' ), ObjectType::PLAN->value, $id, $lang, $post_id );
				}
				Db::query( 'UPDATE %i SET home_post_id = %d WHERE id = %d AND ( home_post_id IS NULL OR home_post_id = 0 )', Db::table( 'plans' ), $post_id, $id );
				return $post_id;
			}
		);
		if ( $kept !== $post_id ) {
			wp_delete_post( $post_id, true );
		}
		Services::plan_repo()->forget();
		return $kept;
	}

	public function ensure_plan_for_post( int $post_id ): int {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || PlansModule::POST_TYPE !== $post->post_type || 'auto-draft' === $post->post_status || wp_is_post_revision( $post ) ) {
			return 0;
		}
		$provider = Providers::current();
		$lang     = Language::normalize( $provider->post_language( $post_id ) );
		if ( '' === $lang ) {
			if ( 'none' !== $provider->id() ) {
				return 0;
			}
			$lang = Language::site_language();
		}
		$siblings = array_values( array_diff( array_map( 'intval', $provider->post_translations( $post_id ) ), array( $post_id ) ) );
		$adopt    = self::$adopting;
		$id       = (int) Transaction::run(
			static function () use ( $post, $post_id, $lang, $siblings, $adopt ): int {
			$row = Db::row( 'SELECT object_type, object_id, lang FROM %i WHERE post_id = %d FOR UPDATE', Db::table( 'object_posts' ), $post_id );
				if ( null !== $row ) {
					if ( ObjectType::PLAN->value !== (int) $row['object_type'] ) {
						return 0;
					}
					if ( $lang !== (string) $row['lang'] && null === Db::value( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d AND lang = %s FOR UPDATE', Db::table( 'object_posts' ), ObjectType::PLAN->value, (int) $row['object_id'], $lang ) ) {
						Db::query( 'UPDATE %i SET lang = %s WHERE post_id = %d', Db::table( 'object_posts' ), $lang, $post_id );
					}
					return (int) $row['object_id'];
				}
				if ( 'trash' === $post->post_status ) {
					return 0;
				}
				if ( $adopt > 0 ) {
					if ( null === Db::value( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d AND lang = %s FOR UPDATE', Db::table( 'object_posts' ), ObjectType::PLAN->value, $adopt, $lang ) ) {
						Db::query( 'INSERT INTO %i (post_id, object_type, object_id, lang) VALUES (%d, %d, %d, %s)', Db::table( 'object_posts' ), $post_id, ObjectType::PLAN->value, $adopt, $lang );
					}
					return $adopt;
				}
				$siblings = CourseRepository::ids( $siblings );
				if ( array() !== $siblings ) {
					$plan  = (int) Db::value( 'SELECT object_id FROM %i WHERE object_type = %d AND post_id IN (' . implode( ',', array_fill( 0, count( $siblings ), '%d' ) ) . ') ORDER BY object_id LIMIT 1 FOR UPDATE', array_merge( array( Db::table( 'object_posts' ), ObjectType::PLAN->value ), $siblings ) );
					$taken = $plan > 0 ? Db::value( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d AND lang = %s FOR UPDATE', Db::table( 'object_posts' ), ObjectType::PLAN->value, $plan, $lang ) : null;
					if ( $plan > 0 && null === $taken ) {
						Db::query( 'INSERT INTO %i (post_id, object_type, object_id, lang) VALUES (%d, %d, %d, %s)', Db::table( 'object_posts' ), $post_id, ObjectType::PLAN->value, $plan, $lang );
						return $plan;
					}
				}
				$now = Transaction::now();
				Db::query( 'INSERT INTO %i (home_post_id, kind, status, period, period_count, cta, created_by, created_at, updated_at) VALUES (%d, %d, %d, %d, 1, %d, %d, %s, %s)', Db::table( 'plans' ), $post_id, PlanKind::ORGANISATION->value, PlanStatus::HIDDEN->value, PlanPeriod::YEAR->value, PlanCta::CONTACT->value, (int) $post->post_author, $now, $now );
				$plan = Db::insert_id();
				Db::query( 'INSERT INTO %i (post_id, object_type, object_id, lang) VALUES (%d, %d, %d, %s)', Db::table( 'object_posts' ), $post_id, ObjectType::PLAN->value, $plan, $lang );
				return $plan;
			}
		);
		Services::plan_repo()->forget();
		return $id;
	}

	public function forget_post( int $post_id ): void {
		Transaction::run(
			static function () use ( $post_id ): void {
			$plan = Db::value( 'SELECT object_id FROM %i WHERE post_id = %d AND object_type = %d FOR UPDATE', Db::table( 'object_posts' ), $post_id, ObjectType::PLAN->value );
				Db::query( 'DELETE FROM %i WHERE post_id = %d AND object_type = %d', Db::table( 'object_posts' ), $post_id, ObjectType::PLAN->value );
				$owner = null !== $plan ? (int) $plan : (int) Db::value( 'SELECT id FROM %i WHERE home_post_id = %d FOR UPDATE', Db::table( 'plans' ), $post_id );
				if ( $owner <= 0 ) {
					return;
				}
				$next = Db::value( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d ORDER BY post_id LIMIT 1 FOR UPDATE', Db::table( 'object_posts' ), ObjectType::PLAN->value, $owner );
				if ( null === $next ) {
					Db::query( 'UPDATE %i SET home_post_id = NULL WHERE id = %d AND home_post_id = %d', Db::table( 'plans' ), $owner, $post_id );
				} else {
					Db::query( 'UPDATE %i SET home_post_id = %d WHERE id = %d AND home_post_id = %d', Db::table( 'plans' ), (int) $next, $owner, $post_id );
				}
			}
		);
		Services::plan_repo()->forget();
	}

	public function archive( int $id, Actor $actor ): Plan {
		return $this->update( $id, array( 'status' => PlanStatus::ARCHIVED ), $actor );
	}

	public function restore( int $id, Actor $actor ): Plan {
		self::authorize( $actor );
		$plan = Services::plan_repo()->get( $id );
		if ( null === $plan ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return PlanStatus::ARCHIVED === $plan->status ? $this->update( $id, array( 'status' => PlanStatus::HIDDEN ), $actor ) : $plan;
	}

	public function uses( int $id ): array {
		$assignments = (int) Db::value( 'SELECT COUNT(*) FROM %i a LEFT JOIN %i o ON o.id = a.org_id WHERE a.plan_id = %d AND ( a.org_id = 0 OR o.status <> %d ) FOR UPDATE', Db::table( 'plan_assignments' ), Db::table( 'orgs' ), $id, \RoosterLMS\Orgs\OrgStatus::DELETED->value );
		$offers      = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE target_type = %d AND target_id = %d FOR UPDATE', Db::table( 'offers' ), \RoosterLMS\Commerce\OfferTarget::PLAN->value, $id );
		return Uses::of(
			Uses::PLAN,
			$id,
			array(
				/* translators: %s: number of plan assignments. */
				Uses::line( sprintf( _n( 'assigned %s time', 'assigned %s times', $assignments, 'rooster-lms' ), number_format_i18n( $assignments ) ), $assignments ),
				/* translators: %s: number of offers (products that sell the plan). */
				Uses::line( sprintf( _n( 'sold by %s offer', 'sold by %s offers', $offers, 'rooster-lms' ), number_format_i18n( $offers ) ), $offers ),
				Uses::posts_line( Uses::posts_containing( array( '"plans"', '[' . \RoosterLMS\Blocks\Render\Plans::SHORTCODE ), Uses::TITLES_MAX, self::list_regexp( $id ), Uses::widget( 'plans', array( '"plans":' ), self::list_regexp( $id ) ) ) ),
			)
		);
	}

	public static function list_regexp( int $id ): string {
		return '(plans[[:space:]]*=[[:space:]]*|"plans"[[:space:]]*:[[:space:]]*)("|\'|\\[)?([0-9,"\'[:space:]]*[,"\'[:space:]])?0*' . $id . '([^0-9]|$)';
	}

	public function delete( int $id, Actor $actor ): void {
		self::authorize( $actor );
		if ( $id <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$posts = (array) Transaction::run(
			function () use ( $id ): array {
			$row = Db::row( 'SELECT id, home_post_id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'plans' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$title = (int) $row['home_post_id'] > 0 ? trim( (string) get_post_field( 'post_title', (int) $row['home_post_id'] ) ) : '';
				Uses::refuse( '' !== $title ? $title : '#' . $id, $this->uses( $id ) );
				$posts = array_map( 'intval', Db::col( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d ORDER BY post_id FOR UPDATE', Db::table( 'object_posts' ), ObjectType::PLAN->value, $id ) );
				if ( (int) $row['home_post_id'] > 0 ) {
					$posts[] = (int) $row['home_post_id'];
				}
				Db::query( 'DELETE FROM %i WHERE plan_id = %d', Db::table( 'plan_courses' ), $id );
				Db::query( 'DELETE FROM %i WHERE object_type = %d AND object_id = %d', Db::table( 'object_posts' ), ObjectType::PLAN->value, $id );
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'plans' ), $id );
				Uses::deleted( Uses::PLAN, $id );
				return array_values( array_unique( array_filter( $posts ) ) );
			}
		);
		Services::plan_repo()->forget();
		foreach ( $posts as $post_id ) {
			if ( PlansModule::POST_TYPE === get_post_type( $post_id ) ) {
				wp_delete_post( $post_id, true );
			}
		}
		Services::plan_repo()->forget();
		self::changed( $id );
	}

	public static function authorize( Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 || ! Users::can( $actor->user_id, self::CAP ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	private function insert( array $v, int $post_id, Actor $actor ): int {
		return (int) Transaction::run(
			static function () use ( $v, $post_id, $actor ): int {
			self::hold_template( $v, null );
				self::hold_flow( $v, null );
				$now = Transaction::now();
				Db::query(

						'INSERT INTO %i (kind, status, period, period_count, currency, cta, cta_url, badge, sort, settings, created_by, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %d, %s, %d, %d, %s, %d, %s, %s)',
						Db::table( 'plans' ),
						$v['kind'],
						$v['status'],
						$v['period'],
						$v['period_count'],
						$v['currency'],
						$v['cta'],
						$v['cta_url'],
						$v['badge'],
						$v['sort'],
						$v['settings'],
						$actor->user_id,
						$now,
						$now

				);
				$id = Db::insert_id();
				self::write_nullables( $id, $v );
				if ( $post_id > 0 ) {
					Db::query( 'UPDATE %i SET home_post_id = %d WHERE id = %d', Db::table( 'plans' ), $post_id, $id );
				}
				( new EventWriter() )->record( new Event( Verb::PLAN_CHANGED, $actor, 0, 0, 0, 0, 0, null, $id ) );
				return $id;
			}
		);
	}

	private static function hold_template( array $v, ?Plan $old ): void {
		$id = null === $v['access_template_id'] ? 0 : (int) $v['access_template_id'];
		if ( $id <= 0 || ( null !== $old && $old->access_template_id === $id ) ) {
			return;
		}
		$row = Db::row( 'SELECT org_id, state FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'access_templates' ), $id );
		if ( null === $row || 0 !== (int) $row['org_id'] || \RoosterLMS\Orgs\AccessTemplate::ACTIVE !== (int) $row['state'] ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'template' ) );
		}
	}

	private static function hold_flow( array $v, ?Plan $old ): void {
		$id = null === $v['flow_id'] ? 0 : (int) $v['flow_id'];
		if ( $id > 0 && ( null === $old || $old->flow_id !== $id ) && ! Uses::hold_reference( Uses::REF_FLOW, $id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'flow' ) );
		}
	}

	private static function write_nullables( int $id, array $v ): void {
		foreach ( array( 'seat_limit', 'display_price_minor', 'access_template_id', 'flow_id' ) as $column ) {
			if ( null === $v[ $column ] ) {
				Db::query( 'UPDATE %i SET %i = NULL WHERE id = %d', Db::table( 'plans' ), $column, $id );
			} else {
				Db::query( 'UPDATE %i SET %i = %d WHERE id = %d', Db::table( 'plans' ), $column, (int) $v[ $column ], $id );
			}
		}
	}

	private static function clean( array $data, ?Plan $old ): array {
		$enum = static function ( string $key, string $enum_class, int $fallback ) use ( $data ): int {
			$value = $data[ $key ] ?? $fallback;
			$value = $value instanceof \BackedEnum ? (int) $value->value : ( is_numeric( $value ) ? (int) $value : ( $enum_class::from_slug( (string) $value )?->value ?? -1 ) );
			if ( null === $enum_class::tryFrom( $value ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => $key ) );
			}
			return $value;
		};
		$v    = array(
			'kind'         => $enum( 'kind', PlanKind::class, ( $old?->kind ?? PlanKind::ORGANISATION )->value ),
			'status'       => $enum( 'status', PlanStatus::class, ( $old?->status ?? PlanStatus::ACTIVE )->value ),
			'period'       => $enum( 'period', PlanPeriod::class, ( $old?->period ?? PlanPeriod::YEAR )->value ),
			'cta'          => $enum( 'cta', PlanCta::class, ( $old?->cta ?? PlanCta::CONTACT )->value ),
			'badge'        => $enum( 'badge', PlanBadge::class, ( $old?->badge ?? PlanBadge::NONE )->value ),
			'period_count' => (int) ( $data['period_count'] ?? $old?->period_count ?? 1 ),
			'currency'     => strtoupper( trim( (string) ( $data['currency'] ?? $old?->currency ?? '' ) ) ),
			'cta_url'      => trim( (string) ( $data['cta_url'] ?? $old?->cta_url ?? '' ) ),
			'sort'         => (int) ( $data['sort'] ?? $old?->sort ?? 0 ),
		);
		foreach ( array( 'seat_limit', 'display_price_minor', 'access_template_id', 'flow_id' ) as $key ) {
			$current   = null === $old ? null : $old->{$key};
			$current   = ( 'access_template_id' === $key || 'flow_id' === $key ) && 0 === $current ? null : $current;
			$value     = array_key_exists( $key, $data ) ? $data[ $key ] : $current;
			$v[ $key ] = null === $value || '' === $value || ( in_array( $key, array( 'access_template_id', 'flow_id' ), true ) && 0 === (int) $value ) ? null : (int) $value;
		}
		$settings      = array_key_exists( 'settings', $data ) ? $data['settings'] : ( $old?->settings ?? array() );
		$settings      = is_array( $settings ) ? PlanOffer::clean( $settings, $v['display_price_minor'] ) : array();
		$v['settings'] = array() !== $settings ? (string) wp_json_encode( $settings ) : '';
		if ( $v['period_count'] < 1 || $v['period_count'] > 36 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'period_count' ) );
		}
		if ( null !== $v['seat_limit'] && ( $v['seat_limit'] < 0 || $v['seat_limit'] > 1000000 ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'seats' ) );
		}
		if ( null !== $v['display_price_minor'] && $v['display_price_minor'] < 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'price' ) );
		}
		if ( '' !== $v['currency'] && 1 !== preg_match( '/^[A-Z]{3}$/', $v['currency'] ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'currency' ) );
		}
		if ( null !== $v['access_template_id'] ) {
			$template = Services::access_rule_repo()->template( $v['access_template_id'] );
			if ( null === $template || ! $template->is_master() || ( ! $template->is_active() && ( $old?->access_template_id ?? 0 ) !== $template->id ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'template' ) );
			}
		}
		if ( '' !== $v['cta_url'] ) {
			$url = esc_url_raw( $v['cta_url'], array( 'http', 'https' ) );
			if ( '' === $url || strlen( $url ) > 500 ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cta_url' ) );
			}
			$v['cta_url'] = $url;
		}
		if ( PlanCta::LINK->value === $v['cta'] && '' === $v['cta_url'] ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cta_url' ) );
		}
		return $v;
	}

	private static function post_lang( int $post_id ): string {
		$lang = Language::normalize( Providers::current()->post_language( $post_id ) );
		return '' !== $lang ? $lang : Language::site_language();
	}

	private static function changed( int $id ): void {
		do_action( 'rooster_lms_plan_changed', $id );
	}
}
