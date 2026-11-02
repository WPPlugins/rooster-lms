<?php

namespace RoosterLMS\Import\Amelia\Steps;

use RoosterLMS\Content\CompletionRule;
use RoosterLMS\Content\CourseSettings;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\Delivery;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\Amelia\Plan;
use RoosterLMS\Import\Amelia\Tables;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Steps\CoursesStep as MasterStudyCourses;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\SessionService;

defined( 'ABSPATH' ) || exit;

final class CoursesStep extends AmeliaStep {

	public function key(): string {
		return 'amelia_courses';
	}

	public function count( ImportContext $c ): StepCount {
		$plan             = $this->plan( $c );
		$out              = $plan->counts();
		$entries          = $c->ledger->get_many( 'course', array_keys( $plan->courses ) );
		$out['create']    = 0;
		$out['refresh']   = 0;
		$out['unchanged'] = 0;
		foreach ( $plan->courses as $key => $course ) {
			$entry = $entries[ $key ] ?? null;
			++$out[ null === $entry ? 'create' : ( self::checksum( self::describe( $plan, $course ) ) === $entry->checksum ? 'unchanged' : 'refresh' ) ];
		}
		$details = array();
		foreach ( $plan->warnings as $w ) {
			$details[] = $w;
		}
		return new StepCount( count( $plan->courses ), $out, $details );
	}

	private static function describe( Plan $plan, array $course ): array {
		$lessons = array();
		foreach ( $plan->lessons as $lesson ) {
			if ( $lesson['course'] !== $course['key'] ) {
				continue;
			}
			$sessions = array();
			foreach ( $lesson['periods'] as $pid ) {
				$sessions[ $pid ] = $plan->periods[ $pid ]['spec'] ?? null;
			}
			$lessons[ $lesson['key'] ] = array( $lesson['title'], $lesson['section'], $lesson['placement'], $sessions );
		}
		$events = array();
		foreach ( $course['events'] as $id ) {
			$e             = $plan->events[ $id ];
			$events[ $id ] = array( $e['price'], $e['capacity'], $e['product'], $plan->targets[ $id ] ?? null );
		}
		return array(
			'title'    => $course['title'],
			'kind'     => $course['kind'],
			'capacity' => $course['capacity'],
			'delivery' => $course['delivery'],
			'sections' => $course['sections'],
			'tags'     => $course['tags'],
			'lessons'  => $lessons,
			'events'   => $events,
		);
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$plan = $this->plan( $c );
		$page = self::page( array_map( 'strval', array_keys( $plan->courses ) ), $after, min( $limit, 5 ) );
		if ( array() === $page ) {
			return null;
		}
		$sum  = array();
		$last = null;
		foreach ( $page as $key ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last = $key;
			try {
				$outcome = $this->one( $c, $plan, $plan->courses[ $key ] );
			} catch ( DomainError $e ) {
				$this->finding(
					$c,
					'course_refused',
					ImportObject::COURSE,
					(int) ( $plan->courses[ $key ]['events'][0] ?? 0 ),
					array_filter(
						array(
							'code'   => $e->error->value,
							'field'  => is_string( $e->data['field'] ?? null ) ? $e->data['field'] : '',
							'reason' => is_string( $e->data['reason'] ?? null ) ? $e->data['reason'] : '',
						)
					)
				);
				$outcome = 'skipped';
			}
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		return $last;
	}

	private function one( ImportContext $c, Plan $plan, array $course ): string {
		$key       = (string) $course['key'];
		$sum       = self::checksum( self::describe( $plan, $course ) );
		$entry     = self::entry( $c, 'course', $key );
		$course_id = null !== $entry && null !== Services::course_repo()->get( $entry->object_id ) ? $entry->object_id : 0;
		if ( $course_id > 0 && $entry->checksum === $sum ) {
			return 'unchanged';
		}
		$created = 0 === $course_id;
		if ( $created ) {
			$course_id = $this->create_course( $c, $course );
		} else {
			$this->rename( (int) Services::course_repo()->get( $course_id )?->home_post_id, (string) $course['title'] );
		}
		$venues = $this->venues( $c, $plan, $course );
		$venue  = 'in_person' === $course['delivery'] && 1 === count( array_unique( $venues ) ) ? (int) reset( $venues ) : 0;
		Services::delivery()->set( $course_id, Delivery::from_slug( (string) $course['delivery'] ) ?? Delivery::ONLINE, $venue, (int) $course['capacity'], $c->actor );
		$sections = $this->sections( $c, $course_id, $course );
		$units    = array();
		$failed   = false;
		foreach ( $plan->lessons as $lesson ) {
			if ( $lesson['course'] !== $key ) {
				continue;
			}
			try {
				$units[ $lesson['key'] ] = $this->lesson( $c, $plan, $lesson, $course_id, (int) ( $sections[ $lesson['section'] ] ?? 0 ), $venues );
			} catch ( DomainError $e ) {
				$failed = true;
				$this->finding(
					$c,
					'lesson_refused',
					ImportObject::UNIT,
					(int) $lesson['event'],
					array_filter(
						array(
							'code'   => $e->error->value,
							'field'  => is_string( $e->data['field'] ?? null ) ? $e->data['field'] : '',
							'reason' => is_string( $e->data['reason'] ?? null ) ? $e->data['reason'] : '',
						)
					)
				);
			}
		}
		$categories = TagsStep::categories( $c, (array) $course['tags'] );
		if ( array() !== $categories ) {
			Services::categories()->set_filing( ObjectType::COURSE, $course_id, $categories, $c->actor );
		}
		$this->events( $c, $plan, $course, $course_id, $sections, $units );
		$c->ledger->put( 'course', $key, ImportObject::COURSE, $course_id, $failed ? '' : $sum, LedgerMode::COPIED, null, $c->run->id );
		Services::course_repo()->forget( array( $course_id ) );
		return $created ? 'created' : 'updated';
	}

	private function create_course( ImportContext $c, array $course ): int {
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => PostTypes::COURSE,
					'post_status'  => 'publish',
					'post_title'   => (string) $course['title'],
					'post_content' => '',
					'post_author'  => self::author( $c ),
				)
			),
			true
		);
		if ( is_wp_error( $post_id ) || (int) $post_id <= 0 ) {
			DomainError::raise( \RoosterLMS\Domain\ErrorCode::INVALID, array( 'reason' => 'course_post' ) );
		}
		$post_id = (int) $post_id;
		$c->ledger->put( 'course_post', (string) $course['key'], ImportObject::POST, $post_id, '', LedgerMode::COPIED, null, $c->run->id );
		$course_id = Services::courses()->ensure_course_for_post( $post_id );
		Services::courses()->sync_post_state( $post_id );
		$c->ledger->put( 'course', (string) $course['key'], ImportObject::COURSE, $course_id, '', LedgerMode::COPIED, null, $c->run->id );
		Services::courses()->update_settings( $course_id, new CourseSettings( CourseVisibility::PUBLIC, EnrolPolicy::PURCHASE, CompletionRule::ALL_REQUIRED, 100 ), $c->actor );
		$picture = self::attachment_of( (string) $course['picture'] );
		if ( $picture > 0 ) {
			set_post_thumbnail( $post_id, $picture );
		}
		return $course_id;
	}

	private static function author( ImportContext $c ): int {
		if ( $c->run->actor_id > 0 ) {
			return $c->run->actor_id;
		}
		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'fields'  => 'ID',
			)
		);
		return (int) ( $admins[0] ?? 0 );
	}

	private static function attachment_of( string $url ): int {
		$at = strpos( $url, '/wp-content/uploads/' );
		if ( false === $at ) {
			return 0;
		}
		$uploads = wp_get_upload_dir();
		return (int) attachment_url_to_postid( trailingslashit( (string) $uploads['baseurl'] ) . substr( $url, $at + strlen( '/wp-content/uploads/' ) ) );
	}

	private function rename( int $post_id, string $title ): void {
		if ( $post_id > 0 && '' !== $title && (string) get_post_field( 'post_title', $post_id, 'raw' ) !== $title ) {
			wp_update_post(
				wp_slash(
					array(
						'ID'         => $post_id,
						'post_title' => $title,
					)
				)
			);
		}
	}

	private function venues( ImportContext $c, Plan $plan, array $course ): array {
		$out = array();
		foreach ( $plan->lessons as $lesson ) {
			if ( $lesson['course'] !== $course['key'] ) {
				continue;
			}
			foreach ( $lesson['periods'] as $pid ) {
				$venue = $plan->periods[ $pid ]['spec']['venue'] ?? null;
				if ( ! is_array( $venue ) ) {
					continue;
				}
				$entry = self::entry( $c, 'venue', (string) $venue['key'] );
				$id    = null !== $entry && null !== Services::venue_repo()->get( $entry->object_id ) ? $entry->object_id : 0;
				if ( 0 === $id ) {
					$id = Services::venues()->create(
						array(
							'name'    => mb_substr( (string) $venue['name'], 0, 190 ),
							'address' => (string) $venue['address'],
						),
						$c->actor
					)->id;
					$c->ledger->put( 'venue', (string) $venue['key'], ImportObject::VENUE, $id, '', LedgerMode::COPIED, null, $c->run->id );
				}
				$out[ $pid ] = $id;
			}
		}
		return $out;
	}

	private function sections( ImportContext $c, int $course_id, array $course ): array {
		$out = array();
		foreach ( $course['sections'] as $section ) {
			$key   = (string) $section['key'];
			$entry = self::entry( $c, 'section', $key );
			$id    = 0;
			if ( null !== $entry ) {
				$id = (int) Db::value( 'SELECT id FROM %i WHERE id = %d AND course_id = %d', Db::table( 'sections' ), $entry->object_id, $course_id );
			}
			if ( 0 === $id ) {
				$id = Services::curriculum()->add_section( $course_id, (string) $section['title'], $c->actor )->id;
				$c->ledger->put( 'section', $key, ImportObject::SECTION, $id, self::checksum( $section['title'] ), LedgerMode::COPIED, null, $c->run->id );
			} elseif ( self::checksum( $section['title'] ) !== $entry->checksum ) {
				Services::curriculum()->rename_section( $id, (string) $section['title'], $c->actor );
				$c->ledger->put( 'section', $key, ImportObject::SECTION, $id, self::checksum( $section['title'] ), LedgerMode::COPIED, null, $c->run->id );
			}
			$out[ $key ] = $id;
		}
		return $out;
	}

	private function lesson( ImportContext $c, Plan $plan, array $lesson, int $course_id, int $section_id, array $venues ): int {
		$key     = (string) $lesson['key'];
		$entry   = self::entry( $c, 'lesson', $key );
		$unit_id = null !== $entry && array() !== Services::unit_repo()->get_many( array( $entry->object_id ) ) ? $entry->object_id : 0;
		$service = Services::live_sessions();
		$live    = 'lesson' === $lesson['placement'];
		if ( 0 === $unit_id && $live ) {
			$pid     = (int) $lesson['periods'][0];
			$input   = self::input( $plan, $pid, (string) $lesson['title'], $venues ) + array(
				'placement'  => Placement::LESSON->slug(),
				'course_id'  => $course_id,
				'section_id' => $section_id,
			);
			$session = $service->create( $input, $c->actor );
			$unit_id = $session->unit_id;
			$post_id = (int) ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ]->home_post_id ?? 0 );
			if ( $post_id > 0 ) {
				$c->ledger->put( 'lesson_post', $key, ImportObject::POST, $post_id, '', LedgerMode::COPIED, null, $c->run->id );
			}
			$c->ledger->put( 'lesson', $key, ImportObject::UNIT, $unit_id, '', LedgerMode::COPIED, null, $c->run->id );
			$c->ledger->put( 'period', (string) $pid, ImportObject::LIVE_SESSION, $session->id, self::checksum( $input ), LedgerMode::COPIED, null, $c->run->id );
			return $unit_id;
		}
		if ( 0 === $unit_id ) {
			$post_id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => PostTypes::LESSON,
						'post_status'  => 'publish',
						'post_title'   => (string) $lesson['title'],
						'post_content' => '',
						'post_author'  => self::author( $c ),
					)
				),
				true
			);
			if ( is_wp_error( $post_id ) || (int) $post_id <= 0 ) {
				DomainError::raise( \RoosterLMS\Domain\ErrorCode::INVALID, array( 'reason' => 'lesson_post' ) );
			}
			$post_id = (int) $post_id;
			$c->ledger->put( 'lesson_post', $key, ImportObject::POST, $post_id, '', LedgerMode::COPIED, null, $c->run->id );
			$unit_id = Services::courses()->ensure_unit_for_post( $post_id );
			Services::courses()->sync_post_state( $post_id );
			$map  = Services::curriculum()->add_units( $course_id, array( $unit_id ), $section_id > 0 ? $section_id : null, $c->actor );
			$item = (int) ( $map[ $unit_id ] ?? 0 );
			if ( $item > 0 ) {
				Services::curriculum()->set_item_flags( $item, false, null, $c->actor );
			}
			$c->ledger->put( 'lesson', $key, ImportObject::UNIT, $unit_id, '', LedgerMode::COPIED, null, $c->run->id );
		} else {
			$this->rename( (int) ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ]->home_post_id ?? 0 ), (string) $lesson['title'] );
		}
		$many = count( $lesson['periods'] ) > 1;
		foreach ( $lesson['periods'] as $pid ) {
			$title  = $many ? $lesson['title'] . ' · ' . self::day( $plan, (int) $pid ) : (string) $lesson['title'];
			$input  = self::input( $plan, (int) $pid, $title, $venues );
			$sum    = self::checksum( $input );
			$sentry = self::entry( $c, 'period', (string) $pid );
			$sid    = null !== $sentry && null !== Services::live_session_repo()->get( $sentry->object_id ) ? $sentry->object_id : 0;
			if ( $sid > 0 && $sentry->checksum === $sum ) {
				continue;
			}
			if ( $sid > 0 ) {
				$update = $input;
				if ( $live ) {
					unset( $update['title'] );
				}
				$service->update( $sid, $update, $c->actor );
			} elseif ( $live ) {
				$sid = $service->create(
					$input + array(
						'placement' => Placement::LESSON->slug(),
						'unit_id'   => $unit_id,
						'course_id' => $course_id,
					),
					$c->actor
				)->id;
			} else {
				$sid = $service->create(
					$input + array(
						'placement' => Placement::ACTIVITY->slug(),
						'unit_id'   => $unit_id,
						'course_id' => $course_id,
					),
					$c->actor
				)->id;
			}
			$c->ledger->put( 'period', (string) $pid, ImportObject::LIVE_SESSION, $sid, $sum, LedgerMode::COPIED, null, $c->run->id );
		}
		return $unit_id;
	}

	private static function input( Plan $plan, int $pid, string $title, array $venues ): array {
		$spec  = $plan->periods[ $pid ]['spec'];
		$input = array(
			'title'        => $title,
			'provider'     => (string) $spec['provider'],
			'timezone'     => (string) $spec['timezone'],
			'starts_local' => (string) $spec['starts_local'],
			'duration_min' => (int) $spec['duration_min'],
			'rrule'        => '',
			'capacity'     => (int) $spec['capacity'],
			'venue_id'     => (int) ( $venues[ $pid ] ?? 0 ),
		);
		if ( 'zoom' === $spec['provider'] ) {
			$input['provider_input'] = array(
				'existing' => array(
					'id'       => (string) $spec['zoom_id'],
					'join_url' => (string) $spec['join_url'],
				),
			);
		} elseif ( 'link' === $spec['provider'] ) {
			$input['provider_input'] = array( 'join_url' => (string) $spec['join_url'] );
		} else {
			$input['provider_input'] = array();
		}
		return $input;
	}

	private static function day( Plan $plan, int $pid ): string {
		$start = new \DateTimeImmutable( (string) $plan->periods[ $pid ]['start'], new \DateTimeZone( 'UTC' ) );
		return (string) wp_date( 'j/n/Y', $start->getTimestamp(), new \DateTimeZone( $plan->timezone ) );
	}

	private function events( ImportContext $c, Plan $plan, array $course, int $course_id, array $sections, array $units ): void {
		$tickets = Tables::tickets();
		$post_id = (int) Services::course_repo()->get( $course_id )?->home_post_id;
		foreach ( $course['events'] as $id ) {
			$target   = $plan->targets[ $id ] ?? null;
			$unit_ids = array();
			foreach ( (array) ( $target['lessons'] ?? array() ) as $lesson_key ) {
				if ( ( $units[ $lesson_key ] ?? 0 ) > 0 ) {
					$unit_ids[] = $units[ $lesson_key ];
				}
			}
			$items = array();
			if ( array() !== $unit_ids ) {
				$items = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE course_id = %d AND state = 1 AND unit_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ') ORDER BY id', array_merge( array( Db::table( 'items' ), $course_id ), $unit_ids ) ) );
			}
			$e     = $plan->events[ $id ];
			$data  = array(
				'course_id'      => $course_id,
				'course_post'    => $post_id,
				'course_key'     => (string) $course['key'],
				'kind'           => (string) $course['kind'],
				'scope'          => (string) ( $target['scope'] ?? 'whole' ),
				'section_id'     => (int) ( $sections[ (string) ( $target['section'] ?? '' ) ] ?? 0 ),
				'unit_ids'       => $unit_ids,
				'item_ids'       => $items,
				'price'          => (float) $e['price'],
				'custom_pricing' => (bool) $e['custom_pricing'],
				'tickets'        => $tickets[ $id ] ?? array(),
				'product_id'     => (int) $e['product'],
				'capacity'       => (int) $e['capacity'],
			);
			$sum   = self::checksum( $data );
			$entry = self::entry( $c, 'event', (string) $id );
			if ( null !== $entry && $entry->checksum === $sum ) {
				continue;
			}
			$c->ledger->put( 'event', (string) $id, ImportObject::SETTING, $course_id, $sum, LedgerMode::EXTERNAL, $data, $c->run->id );
			if ( null !== $entry ) {
				$c->ledger->refresh_prev( 'event', (string) $id, $data, $entry->run_id );
			}
		}
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk( $c, ImportObject::LIVE_SESSION, $cur, $deadline, array( self::class, 'delete_sessions' ), 100 ),
				fn( array $cur ): ?array => $this->walk( $c, ImportObject::COURSE, $cur, $deadline, array( MasterStudyCourses::class, 'delete_courses' ), 10 ),
				fn( array $cur ): ?array => $this->walk( $c, ImportObject::UNIT, $cur, $deadline, array( self::class, 'delete_units' ), 100 ),
				fn( array $cur ): ?array => $this->walk( $c, ImportObject::POST, $cur, $deadline, array( self::class, 'delete_posts' ), 50 ),
				fn( array $cur ): ?array => $this->walk( $c, ImportObject::VENUE, $cur, $deadline, array( self::class, 'delete_venues' ), 100 ),
				fn( array $cur ): ?array => $this->walk( $c, ImportObject::SECTION, $cur, $deadline, static fn( array $entries ): array => array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ), 500 ),
				static function () use ( $c ): ?array {
					$c->ledger->forget_type( $c->run->id, 'event', 100000 );
					return null;
				},
			)
		);
	}

	public static function delete_sessions( array $entries ): array {
		$ids = array_values( array_unique( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ) );
		if ( array() === $ids ) {
			return array();
		}
		Transaction::run(
			static function () use ( $ids ): void {
			$occurrences = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE session_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'live_occurrences' ) ), $ids ) ) );
				if ( array() !== $occurrences ) {
					Db::query( 'DELETE FROM %i WHERE occurrence_id IN (' . implode( ',', array_fill( 0, count( $occurrences ), '%d' ) ) . ')', array_merge( array( Db::table( 'attendance' ) ), $occurrences ) );
				}
				Db::query( 'DELETE FROM %i WHERE session_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'live_occurrences' ) ), $ids ) );
				Db::query( 'DELETE FROM %i WHERE session_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'live_session_orgs' ) ), $ids ) );
				Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'live_sessions' ) ), $ids ) );
			}
		);
		Services::strings()->delete_objects( TextObject::LIVE_SESSION, $ids );
		Services::live_session_repo()->forget();
		SessionService::sessions_changed( $ids );
		return $ids;
	}

	public static function delete_units( array $entries ): array {
		$ids = array_values( array_unique( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ) );
		if ( array() === $ids ) {
			return array();
		}
		Transaction::run(
			static function () use ( $ids ): void {
			Db::query( 'DELETE FROM %i WHERE unit_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'items' ) ), $ids ) );
				Db::query( 'DELETE FROM %i WHERE unit_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'unit_materials' ) ), $ids ) );
				Db::query( 'DELETE FROM %i WHERE object_type = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'object_posts' ), ObjectType::UNIT->value ), $ids ) );
				Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'units' ) ), $ids ) );
			}
		);
		Services::unit_repo()->forget( $ids );
		Services::curriculum_repo()->forget();
		return $ids;
	}

	public static function delete_posts( array $entries ): array {
		$done = array();
		foreach ( $entries as $entry ) {
			$done[] = $entry->object_id;
			if ( LedgerMode::COPIED === $entry->mode && get_post( $entry->object_id ) instanceof \WP_Post ) {
				wp_delete_post( $entry->object_id, true );
			}
		}
		Services::posts()->forget();
		return array_values( array_unique( $done ) );
	}

	public static function delete_venues( array $entries ): array {
		$ids = array();
		foreach ( $entries as $entry ) {
			if ( LedgerMode::COPIED === $entry->mode ) {
				$ids[] = $entry->object_id;
			}
		}
		if ( array() !== $ids ) {
			Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'venues' ) ), $ids ) );
			Services::strings()->delete_objects( TextObject::VENUE, $ids );
			Services::venue_repo()->forget();
		}
		return array_values( array_unique( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ) );
	}
}
