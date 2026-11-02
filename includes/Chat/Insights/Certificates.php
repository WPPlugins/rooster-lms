<?php

namespace RoosterLMS\Chat\Insights;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class Certificates extends Report {

	public static function name(): string {
		return 'certificates';
	}

	public static function label(): string {
		return __( 'Certificates issued', 'rooster-lms' );
	}

	public static function description(): string {
		return 'Certificates issued in a period: the count per course (course completion certificates and certificates of attendance at live events) and the newest ones with the learner (pseudonymised) and the date. Answers "how many certificates were issued this month, per course", "which learners earned a certificate this week". Filter by course_id / course.';
	}

	public static function properties(): array {
		return self::course_properties();
	}

	public function run( array $input ): array {
		$period  = $this->period( $input );
		$courses = $this->course_ids( $input );
		if ( null === $courses ) {
			return $this->not_found( 'course' );
		}
		$limit = $this->limit( $input );
		$where = SqlPart::of( ' WHERE revoked_at IS NULL' )->add( self::between( 'issued_at', $period ) )->add( SqlPart::and_in( 'course_id', $courses ) );
		$per   = Db::rows( SqlPart::of( 'SELECT course_id, kind, COUNT(*) AS n FROM %i', Db::table( 'certificates' ) )->add( $where )->add( ' GROUP BY course_id, kind ORDER BY n DESC LIMIT %d', $limit ) );
		$list  = Db::rows( SqlPart::of( 'SELECT id, user_id, course_id, kind, issued_at, expires_at FROM %i', Db::table( 'certificates' ) )->add( $where )->add( ' ORDER BY issued_at DESC, id DESC LIMIT %d', $limit ) );
		$total = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i', Db::table( 'certificates' ) )->add( $where ) );

		$titles = $this->course_titles( array_merge( array_map( static fn( array $r ): int => (int) $r['course_id'], $per ), array_map( static fn( array $r ): int => (int) $r['course_id'], $list ) ) );
		$kind   = static fn( int $k ): string => 1 === $k ? 'course' : 'attendance';
		$out    = array();
		foreach ( $per as $r ) {
			$out[] = array(
				'course_id'    => (int) $r['course_id'],
				'course'       => $titles[ (int) $r['course_id'] ] ?? '',
				'kind'         => $kind( (int) $r['kind'] ),
				'certificates' => (int) $r['n'],
			);
		}
		$recent = array();
		foreach ( $list as $r ) {
			$recent[] = array(
				'certificate_id' => (int) $r['id'],
				'learner'        => self::learner( (int) $r['user_id'] ),
				'learner_id'     => (int) $r['user_id'],
				'course_id'      => (int) $r['course_id'],
				'course'         => $titles[ (int) $r['course_id'] ] ?? '',
				'kind'           => $kind( (int) $r['kind'] ),
				'issued_at'      => self::local( $r['issued_at'] ),
				'expires_at'     => self::local_day( $r['expires_at'] ),
			);
		}
		return $this->head( $period ) + array(
			'total'      => $total,
			'per_course' => $out,
			'recent'     => $recent,
			'note'       => 'Revoked certificates are left out. Learners are pseudonymised (Learner #N).',
		);
	}
}
