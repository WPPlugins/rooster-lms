<?php

namespace RoosterLMS\Import\ERoom\Steps;

use RoosterLMS\Content\CompletionRule;
use RoosterLMS\Content\CourseSettings;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\Amelia\Steps\AmeliaStep;
use RoosterLMS\Import\Amelia\Steps\CoursesStep as AmeliaCourses;
use RoosterLMS\Import\ERoom\Config;
use RoosterLMS\Import\ERoom\Inventory;
use RoosterLMS\Import\ERoom\Mapper;
use RoosterLMS\Import\ERoom\Meeting;
use RoosterLMS\Import\ERoom\Reader;
use RoosterLMS\Import\ERoom\Snapshot;
use RoosterLMS\Import\ERoom\Tags;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Steps\CoursesStep as MasterStudyCourses;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Live\ERoom\Linker;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionService;
use RoosterLMS\Live\SessionState;

defined( 'ABSPATH' ) || exit;

final class MeetingsStep extends AmeliaStep {

	public function key(): string {
		return 'eroom_meetings';
	}

	public static function user( ImportContext $c ): int {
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

	private static function assess( ImportContext $c, array $config, int $post_id, array $sold ): array {
		$meeting = Reader::read( $post_id );
		$out     = array(
			'meeting' => $meeting,
			'plan'    => null,
			'place'   => Config::place_of( $config, $post_id, isset( $sold[ $post_id ] ) ),
			'current' => null,
			'entry'   => self::entry( $c, 'meeting', (string) $post_id ),
			'sum'     => '',
			'state'   => 'gone',
		);
		if ( null === $meeting ) {
			return $out;
		}
		$repo           = Services::live_session_repo();
		$current        = null !== $out['entry'] ? $repo->get( $out['entry']->object_id ) : null;
		$current        = $current ?? $repo->by_eroom_post( $post_id );
		$out['current'] = $current;
		$adopted     = null !== $current && in_array( $current->provider, array( ProviderKey::MEET, ProviderKey::TEAMS ), true ) ? $current->provider->slug() : '';
		$out['plan'] = Mapper::plan( $meeting, self::user( $c ), $adopted );
		$group       = str_starts_with( (string) $out['place'], 'group:' ) ? (string) ( $config['groups'][ (int) substr( (string) $out['place'], 6 ) ] ?? '' ) : '';
		$out['sum']  = self::checksum( array( $out['plan'], $out['place'], $group ) );
		$entry       = $out['entry'];
		if ( 'skip' === $out['place'] && null === $entry ) {
			$out['state'] = 'skip';
		} elseif ( null === $out['plan'] ) {
			$out['state'] = 'no_link';
		} elseif ( null !== $current && SessionState::TRASHED === $current->state ) {
			$out['state'] = 'trashed';
		} elseif ( null !== $current && ProviderKey::EROOM === $current->provider ) {
			$out['state'] = 'convert';
		} elseif ( null !== $current && ( null === $entry || LedgerMode::EXTERNAL === $entry->mode ) ) {
			$out['state'] = null !== $entry && $entry->checksum === $out['sum'] ? 'unchanged' : 'already';
		} elseif ( null !== $current && null !== $entry ) {
			$out['state'] = $entry->checksum === $out['sum'] ? 'unchanged' : 'refresh';
		} else {
			$out['state'] = 'create';
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		$config  = Config::for_context( $c );
		$sold    = Inventory::purchasable();
		$ids     = Inventory::meetings();
		$out     = array_fill_keys( array( 'create', 'convert', 'refresh', 'unchanged', 'already', 'skip', 'no_link', 'trashed', 'zoom', 'meet', 'teams', 'link', 'webinars', 'recurring', 'unscheduled', 'purchasable', 'placed', 'standalone', 'own', 'course', 'unit', 'group' ), 0 );
		$details = array();
		foreach ( $ids as $post_id ) {
			$a = self::assess( $c, $config, $post_id, $sold );
			++$out[ 'gone' === $a['state'] ? 'no_link' : $a['state'] ];
			$m = $a['meeting'];
			if ( ! $m instanceof Meeting ) {
				continue;
			}
			if ( null !== $a['plan'] ) {
				++$out[ $a['plan']['mode'] ];
			}
			$out['webinars']    += $m->is_webinar() ? 1 : 0;
			$out['recurring']   += '' !== $m->rrule ? 1 : 0;
			$out['unscheduled'] += $m->is_scheduled() ? 0 : 1;
			$out['purchasable'] += isset( $sold[ $post_id ] ) ? 1 : 0;
			$where               = $a['current'] instanceof Session && Placement::STANDALONE !== $a['current']->placement ? 'placed' : (string) strtok( (string) $a['place'], ':' );
			if ( isset( $out[ $where ] ) && null !== $a['plan'] && 'skip' !== $a['state'] ) {
				++$out[ $where ];
			}
			$details[] = array(
				'post'    => $post_id,
				'type'    => $m->post_type,
				'service' => $m->service,
				'mode'    => null === $a['plan'] ? '' : (string) $a['plan']['mode'],
				'note'    => null === $a['plan'] ? '' : (string) $a['plan']['note'],
				'state'   => (string) $a['state'],
				'place'   => $a['current'] instanceof Session && Placement::STANDALONE !== $a['current']->placement ? 'placed' : (string) $a['place'],
				'session' => $a['current'] instanceof Session ? $a['current']->id : 0,
				'start'   => (string) ( $m->starts_at ?? '' ),
				'zone'    => $m->timezone,
			);
		}
		foreach ( Inventory::census() as $k => $n ) {
			$out[ 'posts:' . $k ] = $n;
		}
		$note = Reader::site_zone_note();
		if ( '' !== $note ) {
			$out[ $note ] = 1;
		}
		return new StepCount( count( $ids ), $out, $details );
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		if ( '' === $after ) {
			Config::snapshot( $c );
			$note = Reader::site_zone_note();
			if ( '' !== $note ) {
				$this->finding( $c, $note, ImportObject::SETTING, 0, array( 'zone' => Reader::site_zone() ) );
			}
		}
		$ids  = array_values( array_filter( Inventory::meetings(), static fn( int $id ): bool => $id > (int) $after ) );
		$page = array_slice( $ids, 0, max( 1, min( $limit, 20 ) ) );
		if ( array() === $page ) {
			return null;
		}
		$config = Config::for_context( $c );
		$sold   = Inventory::purchasable();
		$sum    = array();
		$last   = null;
		foreach ( $page as $post_id ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last = $post_id;
			try {
				$outcome = $this->one( $c, $config, $post_id, $sold );
			} catch ( DomainError $e ) {
				$this->finding(
					$c,
					'meeting_refused',
					ImportObject::POST,
					$post_id,
					array_filter(
						array(
							'code'   => $e->error->value,
							'field'  => is_string( $e->data['field'] ?? null ) ? $e->data['field'] : '',
							'reason' => is_string( $e->data['reason'] ?? null ) ? $e->data['reason'] : '',
						)
					)
				);
				$outcome = 'refused';
			}
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
		}
		Tags::forget();
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function one( ImportContext $c, array $config, int $post_id, array $sold ): string {
		Services::live_session_repo()->forget();
		$a = self::assess( $c, $config, $post_id, $sold );
		if ( in_array( $a['state'], array( 'gone', 'skip', 'unchanged' ), true ) ) {
			return 'gone' === $a['state'] ? 'skipped' : ( 'skip' === $a['state'] ? 'skipped' : 'unchanged' );
		}
		if ( 'no_link' === $a['state'] ) {
			$this->finding( $c, 'meeting_without_link', ImportObject::POST, $post_id );
			return 'no_link';
		}
		if ( 'trashed' === $a['state'] ) {
			$this->finding( $c, 'session_trashed', ImportObject::POST, $post_id, array( 'session' => $a['current']->id ) );
			return 'skipped';
		}
		$m    = $a['meeting'];
		$plan = $a['plan'];
		if ( '' !== $plan['note'] ) {
			$this->finding( $c, $plan['note'], ImportObject::POST, $post_id );
		}
		$key = (string) $post_id;
		if ( 'already' === $a['state'] ) {
			$c->ledger->put( 'meeting', $key, ImportObject::LIVE_SESSION, $a['current']->id, $a['sum'], LedgerMode::EXTERNAL, null, $c->run->id );
			return 'already';
		}
		$service = Services::live_sessions();
		if ( 'convert' === $a['state'] ) {
			$current  = $a['current'];
			$snapshot = is_array( $a['entry']?->prev['snapshot'] ?? null ) ? $a['entry']->prev['snapshot'] : Snapshot::take( $current->id );
			$input    = $plan['input'];
			unset( $input['title'], $input['eroom_post_id'] );
			if ( Linker::keeps_start( $current, $m ) ) {
				unset( $input['starts_local'] );
			}
			$input += $this->move( $c, $config, $m, (string) $a['place'], $current, $sold );
			SessionService::converting( static fn() => $service->update( $current->id, $input, $c->actor ) );
			$c->ledger->put( 'meeting', $key, ImportObject::LIVE_SESSION, $current->id, $a['sum'], LedgerMode::ADOPTED, array( 'snapshot' => $snapshot ), $c->run->id );
			return 'converted';
		}
		if ( 'refresh' === $a['state'] ) {
			$current = $a['current'];
			$input   = $plan['input'];
			unset( $input['eroom_post_id'] );
			if ( Placement::LESSON === $current->placement ) {
				unset( $input['title'] );
			}
			if ( ProviderKey::LINK !== $current->provider && ( $input['provider'] ?? '' ) !== $current->provider->slug() ) {
				unset( $input['provider'], $input['provider_input'] );
				$this->finding(
					$c,
					'provider_kept',
					ImportObject::POST,
					$post_id,
					array(
						'session'  => $current->id,
						'provider' => $current->provider->slug(),
						'mapped'   => (string) $plan['mode'],
					)
				);
			}
			$moving = $this->move( $c, $config, $m, (string) $a['place'], $current, $sold );
			$before = array() !== $moving ? Snapshot::take( $current->id ) : null;
			$input += $moving;
			SessionService::converting( static fn() => $service->update( $current->id, $input, $c->actor ) );
			$c->ledger->put( 'meeting', $key, ImportObject::LIVE_SESSION, $current->id, $a['sum'], $a['entry']->mode, null, $c->run->id );
			if ( null !== $before ) {
				$c->ledger->put( 'meeting_move', $key, ImportObject::LIVE_SESSION, $current->id, '', LedgerMode::ADOPTED, array( 'snapshot' => $before ), $c->run->id );
			}
			return 'updated';
		}
		$where   = $this->where( $c, $config, $m, (string) $a['place'], $sold );
		$session = $service->create( $plan['input'] + $where, $c->actor );
		if ( Placement::LESSON === $session->placement && ! isset( $where['unit_id'] ) && $session->unit_id > 0 ) {
			$unit = Services::unit_repo()->get_many( array( $session->unit_id ) )[ $session->unit_id ] ?? null;
			if ( null !== $unit && (int) $unit->home_post_id > 0 ) {
				$c->ledger->put( 'lesson_post', $key, ImportObject::POST, (int) $unit->home_post_id, '', LedgerMode::COPIED, null, $c->run->id );
			}
			$c->ledger->put( 'lesson', $key, ImportObject::UNIT, $session->unit_id, '', LedgerMode::COPIED, null, $c->run->id );
		}
		$c->ledger->put( 'meeting', $key, ImportObject::LIVE_SESSION, $session->id, $a['sum'], LedgerMode::COPIED, null, $c->run->id );
		return 'created';
	}

	private function where( ImportContext $c, array $config, Meeting $m, string $place, array $sold ): array {
		if ( 'own' === $place || str_starts_with( $place, 'group:' ) ) {
			return array(
				'placement' => Placement::LESSON->slug(),
				'course_id' => $this->course( $c, $config, $m, $place, $sold ),
			);
		}
		if ( str_starts_with( $place, 'course:' ) ) {
			return array(
				'placement' => Placement::LESSON->slug(),
				'course_id' => (int) substr( $place, 7 ),
			);
		}
		if ( str_starts_with( $place, 'unit:' ) ) {
			return self::on_unit( (int) substr( $place, 5 ), 0 );
		}
		return array( 'placement' => Placement::STANDALONE->slug() );
	}

	private function move( ImportContext $c, array $config, Meeting $m, string $place, Session $current, array $sold ): array {
		if ( Placement::STANDALONE !== $current->placement || in_array( $place, array( 'standalone', 'skip' ), true ) ) {
			return array();
		}
		if ( str_starts_with( $place, 'unit:' ) ) {
			return self::on_unit( (int) substr( $place, 5 ), $current->id );
		}
		$course_id = str_starts_with( $place, 'course:' ) ? (int) substr( $place, 7 ) : $this->course( $c, $config, $m, $place, $sold );
		if ( null === Services::course_repo()->get( $course_id ) ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'field'  => 'course_id',
					'reason' => 'not_found',
				)
			);
		}
		$unit_id = $this->live_unit( $c, (string) $m->post_id, '' !== $m->title ? $m->title : (string) Services::live_session_repo()->title( $current ) );
		return array(
			'placement' => Placement::LESSON->slug(),
			'unit_id'   => $unit_id,
			'course_id' => $course_id,
		);
	}

	private static function on_unit( int $unit_id, int $except ): array {
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		if ( null !== $unit && UnitType::LIVE === $unit->type ) {
			$taken = false;
			foreach ( Services::live_session_repo()->for_unit( $unit_id ) as $other ) {
				$taken = $taken || ( Placement::LESSON === $other->placement && $other->id !== $except );
			}
			if ( ! $taken ) {
				$courses = Services::curriculum_repo()->course_ids_for_units( array( $unit_id ) );
				return array(
					'placement' => Placement::LESSON->slug(),
					'unit_id'   => $unit_id,
					'course_id' => (int) ( $courses[0] ?? 0 ),
				);
			}
		}
		return array(
			'placement' => Placement::ACTIVITY->slug(),
			'unit_id'   => $unit_id,
		);
	}

	private function course( ImportContext $c, array $config, Meeting $m, string $place, array $sold ): int {
		$own   = 'own' === $place;
		$key   = $own ? 'own:' . $m->post_id : $place;
		$entry = self::entry( $c, 'course', $key );
		if ( null !== $entry && null !== Services::course_repo()->get( $entry->object_id ) ) {
			return $entry->object_id;
		}
		$title   = $own ? $m->title : (string) ( $config['groups'][ (int) substr( $place, 6 ) ] ?? $m->title );
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => PostTypes::COURSE,
					'post_status'  => 'publish',
					'post_title'   => '' !== $title ? $title : __( 'Live session', 'rooster-lms' ),
					'post_content' => '',
					'post_author'  => self::user( $c ),
				)
			),
			true
		);
		if ( is_wp_error( $post_id ) || (int) $post_id <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'course_post' ) );
		}
		$post_id = (int) $post_id;
		$c->ledger->put( 'course_post', $key, ImportObject::POST, $post_id, '', LedgerMode::COPIED, null, $c->run->id );
		$course_id = Services::courses()->ensure_course_for_post( $post_id );
		Services::courses()->sync_post_state( $post_id );
		$c->ledger->put( 'course', $key, ImportObject::COURSE, $course_id, '', LedgerMode::COPIED, null, $c->run->id );
		if ( $own && isset( $sold[ $m->post_id ] ) ) {
			Services::courses()->update_settings( $course_id, new CourseSettings( CourseVisibility::PUBLIC, EnrolPolicy::PURCHASE, CompletionRule::ALL_REQUIRED, 100 ), $c->actor );
		}
		Services::course_repo()->forget( array( $course_id ) );
		return $course_id;
	}

	private function live_unit( ImportContext $c, string $key, string $title ): int {
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => PostTypes::LESSON,
					'post_status'  => 'publish',
					'post_title'   => '' !== $title ? $title : __( 'Live session', 'rooster-lms' ),
					'post_content' => '',
					'post_author'  => self::user( $c ),
				)
			),
			true
		);
		if ( is_wp_error( $post_id ) || (int) $post_id <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'lesson_post' ) );
		}
		$post_id = (int) $post_id;
		$c->ledger->put( 'lesson_post', $key, ImportObject::POST, $post_id, '', LedgerMode::COPIED, null, $c->run->id );
		$unit_id = Services::courses()->ensure_unit_for_post( $post_id );
		Services::courses()->sync_post_state( $post_id );
		Services::courses()->set_unit_type( $unit_id, UnitType::LIVE, Actor::system() );
		$c->ledger->put( 'lesson', $key, ImportObject::UNIT, $unit_id, '', LedgerMode::COPIED, null, $c->run->id );
		Services::unit_repo()->forget( array( $unit_id ) );
		return $unit_id;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk( $c, ImportObject::LIVE_SESSION, $cur, $deadline, static fn( array $entries ): array => self::undo_sessions( $entries, $c ), 100 ),
				fn( array $cur ): ?array => $this->walk( $c, ImportObject::COURSE, $cur, $deadline, array( MasterStudyCourses::class, 'delete_courses' ), 10 ),
				fn( array $cur ): ?array => $this->walk( $c, ImportObject::UNIT, $cur, $deadline, array( AmeliaCourses::class, 'delete_units' ), 100 ),
				fn( array $cur ): ?array => $this->walk( $c, ImportObject::POST, $cur, $deadline, array( AmeliaCourses::class, 'delete_posts' ), 50 ),
			)
		);
	}

	public static function undo_sessions( array $entries, ?ImportContext $c = null ): array {
		$delete   = array();
		$restored = array();
		$done     = array();
		foreach ( $entries as $entry ) {
			$done[] = $entry->object_id;
			if ( LedgerMode::COPIED === $entry->mode ) {
				if ( null !== $c && self::taken_over( $c, $entry->object_id ) ) {
					if ( ! $c->dry_run && $c->run->id > 0 ) {
						$c->findings->add( $c->run->id, 'session_taken_over', ImportObject::LIVE_SESSION, $entry->object_id, array() );
					}
					continue;
				}
				$delete[] = $entry->object_id;
			} elseif ( LedgerMode::ADOPTED === $entry->mode && is_array( $entry->prev['snapshot'] ?? null ) ) {
				Snapshot::restore( $entry->object_id, $entry->prev['snapshot'] );
				$restored[] = $entry->object_id;
			}
		}
		if ( array() !== $delete ) {
			AmeliaCourses::delete_sessions( array_map( static fn( int $id ): LedgerEntry => new LedgerEntry( 'meeting', (string) $id, ImportObject::LIVE_SESSION, $id, 0, '', LedgerMode::COPIED, null ), $delete ) );
		}
		if ( array() !== $restored ) {
			SessionService::sessions_changed( $restored );
		}
		Tags::forget();
		return array_values( array_unique( $done ) );
	}

	private static function taken_over( ImportContext $c, int $session_id ): bool {
		$map = Db::table( 'import_map' );
		if ( null !== Db::value( 'SELECT 1 FROM %i WHERE object_type = %d AND object_id = %d AND source_lms <> %s LIMIT 1', $map, ImportObject::LIVE_SESSION->value, $session_id, $c->ledger->source() ) ) {
			return true;
		}
		$unit = (int) Db::value( 'SELECT unit_id FROM %i WHERE id = %d', Db::table( 'live_sessions' ), $session_id );
		return $unit > 0 && null === Db::value( 'SELECT 1 FROM %i WHERE object_type = %d AND object_id = %d AND source_lms = %s LIMIT 1', $map, ImportObject::UNIT->value, $unit, $c->ledger->source() );
	}
}
