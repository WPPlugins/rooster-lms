<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Content\PrereqRule;
use RoosterLMS\Content\Prerequisite;
use RoosterLMS\Content\PrerequisiteService;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Group;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\StepCount;
use RoosterLMS\Ledger\EventSource;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class PrerequisitesStep extends BaseStep {

	public function key(): string {
		return 'prerequisites';
	}

	public static function applies( ImportContext $c ): bool {
		return ! array_key_exists( 'apply_prerequisites', $c->options ) || ! empty( $c->options['apply_prerequisites'] );
	}

	public static function posts( $value ): array {
		$value = is_array( $value ) ? implode( ',', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) : Reader::str( $value );
		$out   = array();
		foreach ( explode( ',', $value ) as $part ) {
			$id = (int) trim( $part );
			if ( $id > 0 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	public static function level( $value ): int {
		$level = is_scalar( $value ) && is_numeric( trim( (string) $value ) ) ? (int) round( (float) $value ) : 0;
		return $level <= 0 ? 100 : min( 100, $level );
	}

	private function plans( array $groups, bool $predict ): array {
		$ids = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$meta  = Reader::post_meta( $ids, array( Schema::COURSE_PREREQ, Schema::COURSE_PREREQ_LEVEL ) );
		$lists = array();
		$refs  = array();
		foreach ( $groups as $group ) {
			$list = array();
			foreach ( $group->ids() as $id ) {
				$list = array_merge( $list, self::posts( $meta[ $id ][ Schema::COURSE_PREREQ ] ?? '' ) );
			}
			$list = array_values( array_unique( $list ) );
			if ( array() !== $list ) {
				$lists[ $group->home ] = $list;
				$refs                  = array_merge( $refs, $list );
			}
		}
		if ( array() === $lists ) {
			return array();
		}
		$courses  = $this->site->course_ids( array_merge( $refs, $ids ), $predict );
		$statuses = Site::statuses( $refs );
		$out      = array();
		foreach ( $groups as $group ) {
			if ( ! isset( $lists[ $group->home ] ) ) {
				continue;
			}
			$self     = $courses[ $group->home ] ?? 0;
			$required = array();
			$unmapped = array();
			foreach ( $lists[ $group->home ] as $post ) {
				$course = $courses[ $post ] ?? 0;
				if ( 0 === $course || 'publish' !== ( $statuses[ $post ] ?? '' ) || $course === $self ) {
					$unmapped[] = $post;
					continue;
				}
				if ( ! in_array( $course, $required, true ) ) {
					$required[] = $course;
				}
			}
			sort( $required );
			$level = '';
			foreach ( array_merge( array( $group->home ), $group->ids() ) as $id ) {
				$value = $meta[ $id ][ Schema::COURSE_PREREQ_LEVEL ] ?? '';
				if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
					$level = (string) $value;
					break;
				}
			}
			$out[ $group->home ] = array(
				'required' => $required,
				'min'      => self::level( $level ),
				'unmapped' => $unmapped,
			);
		}
		return $out;
	}

	public function count( ImportContext $c ): StepCount {
		$groups = $this->site->courses();
		$plans  = $this->plans( $groups, true );
		$out    = array(
			'courses'         => 0,
			'links'           => 0,
			'unmapped'        => 0,
			'below_100'       => 0,
			'learners_locked' => 0,
			'apply'           => self::applies( $c ) ? 1 : 0,
		);
		$rules  = array();
		$homes  = array() === $plans ? array() : $this->site->course_ids( array_keys( $plans ), true );
		foreach ( $plans as $home => $plan ) {
			$out['unmapped'] += count( $plan['unmapped'] );
			if ( array() === $plan['required'] ) {
				continue;
			}
			++$out['courses'];
			$out['links']     += count( $plan['required'] );
			$out['below_100'] += $plan['min'] < 100 ? 1 : 0;
			$course            = $homes[ $home ] ?? 0;
			if ( 0 !== $course ) {
				$rules[ $course ] = array(
					'required' => $plan['required'],
					'min'      => $plan['min'],
				);
			}
		}
		$out['learners_locked'] = $this->learners_locked( $rules );
		return new StepCount( count( $plans ), $out );
	}

	private function learners_locked( array $rules ): int {
		if ( array() === $rules || ! $this->site->has( Schema::USER_COURSES ) ) {
			return 0;
		}
		$locked = 0;
		$after  = 0;
		do {
			$users = GrantsStep::users( $after, 500 );
			if ( array() === $users ) {
				break;
			}
			$after = (int) end( $users );
			foreach ( GrantsStep::groups( $this->site, $users, true )['groups'] as $groups ) {
				$merged = ProgressStep::merge( $groups );
				foreach ( $merged as $course => $p ) {
					if ( ! isset( $rules[ $course ] ) || ProgressStatus::COMPLETED === $p['status'] ) {
						continue;
					}
					foreach ( $rules[ $course ]['required'] as $required ) {
						$r = $merged[ $required ] ?? null;
						if ( null === $r || ( ProgressStatus::COMPLETED !== $r['status'] && $r['percent'] < $rules[ $course ]['min'] ) ) {
							++$locked;
							break;
						}
					}
				}
			}
		} while ( true );
		return $locked;
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		if ( $c->dry_run ) {
			return null;
		}
		$page = Site::page( $this->site->courses(), $after, min( $limit, 50 ) );
		if ( array() === $page ) {
			return null;
		}
		$plans = $this->plans( $page, false );
		$sum   = array();
		$last  = null;
		foreach ( $page as $group ) {
			if ( null !== $last && ! self::in_time( $deadline ) ) {
				break;
			}
			$last = $group->home;
			if ( ! isset( $plans[ $group->home ] ) ) {
				continue;
			}
			$outcome         = $this->one( $c, $group, $plans[ $group->home ] );
			$sum[ $outcome ] = ( $sum[ $outcome ] ?? 0 ) + 1;
		}
		$this->totals( $c, $sum );
		return null === $last ? null : (string) $last;
	}

	private function one( ImportContext $c, Group $group, array $plan ): string {
		$course = $this->entry( 'course_group', (string) $group->home );
		if ( null === $course || null === Services::course_repo()->get( $course->object_id ) ) {
			return 'skipped';
		}
		$course_id = $course->object_id;
		foreach ( $plan['unmapped'] as $post ) {
			$this->finding( $c, 'prerequisite_unmapped', ImportObject::COURSE, $course_id, array( 'post' => $post ) );
		}
		$required = array_slice( $plan['required'], 0, PrerequisiteService::MAX );
		if ( count( $plan['required'] ) > PrerequisiteService::MAX ) {
			$this->finding( $c, 'prerequisite_too_many', ImportObject::COURSE, $course_id, array( 'count' => count( $plan['required'] ) ) );
		}
		if ( ! self::applies( $c ) ) {
			return 'skipped';
		}
		$key   = (string) $group->home;
		$sum   = self::checksum( array( $required, $plan['min'] ) );
		$entry = $this->entry( 'prerequisites', $key );
		if ( null !== $entry && $entry->checksum === $sum ) {
			return 'unchanged';
		}
		$prev = self::current( $course_id );
		$set  = array_map( static fn( int $id ): Prerequisite => new Prerequisite( $course_id, $id, PrereqRule::PERCENT, $plan['min'] ), $required );
		try {
			Services::prerequisites()->set( $course_id, $set, $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'prerequisite_invalid', ImportObject::COURSE, $course_id, array( 'reason' => (string) ( $e->data['reason'] ?? $e->error->value ) ) );
			return 'refused';
		}
		Transaction::run(
			static function () use ( $c, $key, $course_id, $sum, $prev ): void {
				$c->ledger->put( 'prerequisites', $key, ImportObject::PREREQUISITE, $course_id, $sum, LedgerMode::COPIED, array( 'set' => $prev ), $c->run->id );
			}
		);
		return null === $entry ? 'created' : 'updated';
	}

	private static function current( int $course_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT requires_course_id, rule, min_percent FROM %i WHERE course_id = %d ORDER BY requires_course_id', Db::table( 'course_prereqs' ), $course_id ) as $row ) {
			$out[] = array( (int) $row['requires_course_id'], (int) $row['rule'], (int) $row['min_percent'] );
		}
		return $out;
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		$since = (string) ( $c->run->started_at ?? '1970-01-01 00:00:00' );
		return $this->walk(
			$c,
			ImportObject::PREREQUISITE,
			$cursor,
			$deadline,
			static function ( array $entries ) use ( $since ): array {
				$done = array();
				foreach ( $entries as $entry ) {
					if ( 'prerequisites' !== $entry->source_type ) {
						continue;
					}
					$course_id = $entry->object_id;
					$prev      = is_array( $entry->prev['set'] ?? null ) ? $entry->prev['set'] : array();
					Transaction::run(
						static function () use ( $course_id, $prev, $since ): void {
							global $wpdb;
							if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'courses' ), $course_id ) ) {
								Db::query( 'DELETE FROM %i WHERE course_id = %d', Db::table( 'course_prereqs' ), $course_id );
								return;
							}
							Db::query( 'DELETE FROM %i WHERE course_id = %d', Db::table( 'course_prereqs' ), $course_id );
							$values = array();
							foreach ( $prev as $row ) {
								if ( is_array( $row ) && (int) ( $row[0] ?? 0 ) > 0 ) {
									$values[] = SqlPart::of( '(%d, %d, %d, %d, %s)', $course_id, (int) $row[0], (int) ( $row[1] ?? 1 ), (int) ( $row[2] ?? 100 ), Transaction::now() );
								}
							}
							if ( array() !== $values ) {
								Db::query( SqlPart::of( 'INSERT IGNORE INTO %i (course_id, requires_course_id, rule, min_percent, created_at) VALUES ', Db::table( 'course_prereqs' ) )->add( SqlPart::join( ', ', $values ) ) );
							}
							Db::query( 'UPDATE %i SET prereq_count = %d WHERE id = %d', Db::table( 'courses' ), count( $values ), $course_id );
							Db::query( 'DELETE FROM %i WHERE course_id = %d AND verb = %d AND source = %d AND recorded_at >= %s', Db::table( 'events' ), $course_id, Verb::PREREQUISITES_CHANGED->value, EventSource::IMPORT->value, $since );
						}
					);
					$done[] = $course_id;
				}
				Services::course_repo()->forget( $done );
				Services::prerequisite_repo()->forget();
				Services::gate()->forget();
				return $done;
			},
			100
		);
	}
}
