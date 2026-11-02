<?php

namespace RoosterLMS\Chat\Insights;

use RoosterLMS\Chat\LearningFacts;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class DropPoints extends Report {

	private const TOP = 3;

	public static function name(): string {
		return 'drop-points';
	}

	public static function label(): string {
		return __( 'Where learners stop', 'rooster-lms' );
	}

	public static function description(): string {
		return 'Where learners stop inside a course: every lesson and quiz in curriculum order with how many active learners reached it and how many completed it, the drop at each step and the biggest one. Name a course (course_id / course); without one the three courses with the most active learners are examined. Answers "where do learners stop most often", "which lesson or quiz loses the most learners". Call rooster_lms_course_completion first when the course is not known.';
	}

	public static function all_time_by_default(): bool {
		return true;
	}

	public static function properties(): array {
		return self::course_properties() + self::org_properties();
	}

	public function run( array $input ): array {
		$period  = $this->period( $input );
		$courses = $this->course_ids( $input );
		if ( null === $courses ) {
			return $this->not_found( 'course' );
		}
		$org = $this->org_id( $input );
		if ( null === $org ) {
			return $this->not_found( 'organisation' );
		}
		if ( array() === $courses ) {
			$courses = array_map( 'intval', Db::col( 'SELECT course_id FROM %i WHERE status = 1 GROUP BY course_id ORDER BY COUNT(*) DESC, course_id LIMIT %d', Db::table( 'enrolments' ), self::TOP ) );
		}
		$courses = array_slice( $courses, 0, self::TOP );
		$titles  = $this->course_titles( $courses );
		$out     = array();
		foreach ( $courses as $course_id ) {
			$out[] = $this->course( $course_id, $titles[ $course_id ] ?? '', $period, $org );
		}
		return $this->head( $period ) + array(
			'courses' => $out,
			'note'    => 'reached = learners who opened or completed the step; completed = learners who completed it; drop = completions lost against the step before (the first step is measured against every active learner). The period selects learners by enrolment date.',
		);
	}

	private function course( int $course_id, string $title, array $period, int $org ): array {
		$outline = Services::curriculum_repo()->outline( $course_id );
		$learner = SqlPart::of( 'FROM %i e WHERE e.course_id = %d AND e.status = 1', Db::table( 'enrolments' ), $course_id )->add( self::between( 'e.enrolled_at', $period ) );
		if ( $org > 0 ) {
			$learner = $learner->add( ' AND EXISTS (SELECT 1 FROM %i g WHERE g.user_id = e.user_id AND g.course_id = e.course_id AND g.org_id = %d AND g.revoked_at IS NULL)', Db::table( 'grants' ), $org );
		}
		$learners = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $learner ) );
		$counts   = array();
		if ( array() !== $outline->items ) {
			$rows = Db::rows(
				SqlPart::of( 'SELECT ip.item_id, SUM(ip.status >= 1) AS reached, SUM(ip.status = 2) AS completed FROM %i ip JOIN %i e ON e.user_id = ip.user_id AND e.course_id = ip.course_id AND e.cycle = ip.cycle WHERE ip.course_id = %d AND e.status = 1', Db::table( 'item_progress' ), Db::table( 'enrolments' ), $course_id )
					->add( self::between( 'e.enrolled_at', $period ) )
					->add( $org > 0 ? SqlPart::of( ' AND EXISTS (SELECT 1 FROM %i g WHERE g.user_id = e.user_id AND g.course_id = e.course_id AND g.org_id = %d AND g.revoked_at IS NULL)', Db::table( 'grants' ), $org ) : new SqlPart() )
					->add( ' GROUP BY ip.item_id' )
			);
			foreach ( $rows as $r ) {
				$counts[ (int) $r['item_id'] ] = array( (int) $r['reached'], (int) $r['completed'] );
			}
		}
		$units  = Services::unit_repo()->get_many( array_map( static fn( $i ): int => $i->unit_id, $outline->items ) );
		$names  = $this->unit_titles( array_keys( $units ) );
		$steps  = array();
		$before = $learners;
		$worst  = null;
		foreach ( $outline->items as $n => $item ) {
			list( $reached, $completed ) = $counts[ $item->id ] ?? array( 0, 0 );
			$unit                        = $units[ $item->unit_id ] ?? null;
			$drop                        = max( 0, $before - $completed );
			$step                        = array(
				'step'      => $n + 1,
				'item_id'   => $item->id,
				'title'     => $names[ $item->unit_id ] ?? '',
				'type'      => null === $unit ? 'lesson' : strtolower( $unit->type->name ),
				'required'  => $item->is_required,
				'reached'   => $reached,
				'completed' => $completed,
				'drop'      => $drop,
				'drop_pct'  => self::pct( $drop, $before ),
			);
			if ( null === $worst || $drop > $worst['drop'] ) {
				$worst = $step;
			}
			$steps[] = $step;
			$before  = $completed;
		}
		return array(
			'course_id'       => $course_id,
			'course'          => $title,
			'active_learners' => $learners,
			'never_opened'    => array() === $steps ? $learners : max( 0, $learners - ( $steps[0]['reached'] ?? 0 ) ),
			'biggest_drop'    => null === $worst || 0 === $worst['drop'] ? null : array(
				'step'  => $worst['step'],
				'title' => $worst['title'],
				'type'  => $worst['type'],
				'drop'  => $worst['drop'],
			),
			'steps'           => $steps,
		);
	}
}
