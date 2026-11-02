<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\MemberRepository;

defined( 'ABSPATH' ) || exit;

final class QuizVersions {

	public function questions( int $unit_id ): array {
		global $wpdb;
		$questions = Services::quiz_repo()->questions( $unit_id, false );
		if ( array() === $questions ) {
			return array();
		}
		$ids     = array_map( static fn( array $q ): int => $q['id'], $questions );
		$current = array();
		foreach ( $questions as $q ) {
			$current[ $q['id'] ] = $q['version_id'];
		}
		$counts   = array();
		$reworded = array();
		foreach ( Db::rows( "SELECT v.id, v.question_id, v.version_no, v.points, v.answer_key, s.display, s.exact, s.reworded FROM %i v LEFT JOIN %i s ON s.version_id = v.id AND s.lang = '' WHERE v.question_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY v.question_id, v.version_no', array_merge( array( Db::table( 'question_versions' ), Db::table( 'question_snapshots' ) ), $ids ) ) as $row ) {
			$question            = (int) $row['question_id'];
			$counts[ $question ] = ( $counts[ $question ] ?? 0 ) + 1;
			Services::quiz_repo()->prime_version( $row );
			if ( null === $row['display'] ) {
				Services::snapshots()->prime_missing( (int) $row['id'] );
			} else {
				Services::snapshots()->prime( (int) $row['id'], '', (string) $row['display'], 1 === (int) $row['exact'] );
			}
			if ( isset( $current[ $question ] ) && $current[ $question ] === (int) $row['id'] ) {
				$reworded[ $question ] = (int) ( $row['reworded'] ?? 0 );
			}
		}
		$active = array();
		foreach ( $questions as $q ) {
			if ( 1 === $q['state'] && $q['version_id'] > 0 ) {
				$active[ $q['id'] ] = $q['version_id'];
			}
		}
		$open   = array();
		$groups = array();
		$sql    = SqlPart::of( "SELECT 'o' AS part, aa.question_id, 0 AS version_id, 0 AS flags, COUNT(*) AS n FROM %i a JOIN %i aa ON aa.attempt_id = a.id WHERE a.unit_id = %d AND a.status = %d GROUP BY aa.question_id", Db::table( 'attempts' ), Db::table( 'attempt_answers' ), $unit_id, AttemptStatus::OPEN->value );
		if ( array() !== $active ) {
			$sql = $sql->add( SqlPart::of( ' UNION ALL ' )->add( SqlPart::of( "SELECT 'g' AS part, question_id, version_id, flags, COUNT(*) AS n FROM %i WHERE question_id IN (" . implode( ',', array_fill( 0, count( $active ), '%d' ) ) . ') GROUP BY question_id, version_id, flags', array_merge( array( Db::table( 'attempt_answers' ) ), array_keys( $active ) ) ) ) );
		}
		foreach ( Db::rows( $sql ) as $row ) {
			if ( 'o' === $row['part'] ) {
				$open[ (int) $row['question_id'] ] = (int) $row['n'];
			} else {
				$groups[] = $row;
			}
		}
		$stale    = array() === $active ? array() : $this->classify( $active, $groups );
		$answered = $this->answered( $groups );
		$versions = Services::quiz_repo()->versions( array_map( static fn( array $q ): int => $q['version_id'], $questions ) );
		$out      = array();
		$sorted   = $questions;
		usort( $sorted, static fn( array $a, array $b ): int => array( 1 === $a['state'] ? 0 : 1, $a['position'], $a['id'] ) <=> array( 1 === $b['state'] ? 0 : 1, $b['position'], $b['id'] ) );
		foreach ( $sorted as $q ) {
			$v     = $versions[ $q['version_id'] ] ?? null;
			$out[] = array(
				'id'           => $q['id'],
				'uuid'         => $q['uuid'],
				'position'     => $q['position'],
				'state'        => $q['state'],
				'type'         => ( null === $v ? $q['type'] : $v['key']->type )->slug(),
				'version_no'   => null === $v ? 0 : (int) $v['version_no'],
				'points'       => null === $v ? 0.0 : (float) $v['points'],
				'versions'     => $counts[ $q['id'] ] ?? 0,
				'reworded'     => $reworded[ $q['id'] ] ?? 0,
				'earlier'      => $stale[ $q['id'] ] ?? self::empty_stale(),
				'open'         => $open[ $q['id'] ] ?? 0,
				'answered'     => $answered[ $q['id'] ] ?? array(),
				'versions_url' => self::versions_url( $unit_id, $q['id'] ),
				'regrade_url'  => self::regrade_url( $unit_id, $q['id'] ),
			);
		}
		return $out;
	}

	public function versions( int $question_id ): ?array {
		$question = Db::row( 'SELECT id, uuid, unit_id, version_id, state FROM %i WHERE id = %d', Db::table( 'questions' ), $question_id );
		if ( null === $question ) {
			return null;
		}
		$rows    = Db::rows( "SELECT v.id, v.question_id, v.version_no, v.points, v.answer_key, v.changes, v.created_by, v.created_at, s.display, s.exact, s.frozen_at, s.reworded, s.updated_at FROM %i v LEFT JOIN %i s ON s.version_id = v.id AND s.lang = '' WHERE v.question_id = %d ORDER BY v.version_no DESC", Db::table( 'question_versions' ), Db::table( 'question_snapshots' ), $question_id );
		$answers = array();
		foreach ( Db::rows( 'SELECT aa.version_id, COUNT(*) AS n, COUNT(DISTINCT a.user_id) AS learners, COALESCE(SUM(a.status = %d), 0) AS open FROM %i aa JOIN %i a ON a.id = aa.attempt_id WHERE aa.question_id = %d GROUP BY aa.version_id', AttemptStatus::OPEN->value, Db::table( 'attempt_answers' ), Db::table( 'attempts' ), $question_id ) as $row ) {
			$answers[ (int) $row['version_id'] ] = $row;
		}
		$names    = MemberRepository::users( array_map( static fn( array $r ): int => (int) $r['created_by'], $rows ) );
		$current  = 0;
		$reworded = array(
			'count'   => 0,
			'last_at' => null,
		);
		$list     = array();
		foreach ( $rows as $row ) {
			$id      = (int) $row['id'];
			$key     = QuestionKey::from_json( (string) $row['answer_key'] );
			$display = null === $row['display'] ? null : QuestionDisplay::from_json( (string) $row['display'], 1 === (int) $row['exact'] );
			if ( (int) $question['version_id'] === $id ) {
				$current  = (int) $row['version_no'];
				$reworded = array(
					'count'   => (int) ( $row['reworded'] ?? 0 ),
					'last_at' => (int) ( $row['reworded'] ?? 0 ) > 0 ? (string) $row['updated_at'] : null,
				);
			}
			$by     = (int) $row['created_by'];
			$list[] = array(
				'id'         => $id,
				'version_no' => (int) $row['version_no'],
				'created_at' => (string) $row['created_at'],
				'created_by' => array(
					'id'   => $by,
					'name' => (string) ( $names[ $by ]['display_name'] ?? '' ),
				),
				'changes'    => VersionChange::slugs( (int) $row['changes'] ),
				'type'       => $key->type->slug(),
				'points'     => (float) $row['points'],
				'answers'    => (int) ( $answers[ $id ]['n'] ?? 0 ),
				'learners'   => (int) ( $answers[ $id ]['learners'] ?? 0 ),
				'open'       => (int) ( $answers[ $id ]['open'] ?? 0 ),
				'frozen_at'  => isset( $row['frozen_at'] ) ? (string) $row['frozen_at'] : null,
				'exact'      => null === $display ? false : $display->exact,
				'display'    => null === $display ? null : $display->to_array(),
			);
		}
		return array(
			'question_id'        => (int) $question['id'],
			'uuid'               => (string) $question['uuid'],
			'unit_id'            => (int) $question['unit_id'],
			'current_version_no' => $current,
			'reworded'           => $reworded,
			'versions'           => $list,
		);
	}

	public function stale( int $unit_id ): array {
		$current = array();
		foreach ( Services::quiz_repo()->questions( $unit_id ) as $q ) {
			$current[ $q['id'] ] = $q['version_id'];
		}
		if ( array() === $current ) {
			return array();
		}
		$ids    = array_keys( $current );
		$groups = Db::rows( 'SELECT question_id, version_id, flags, COUNT(*) AS n FROM %i WHERE question_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY question_id, version_id, flags', array_merge( array( Db::table( 'attempt_answers' ) ), $ids ) );
		return $this->classify( $current, $groups );
	}

	private function answered( array $groups ): array {
		$counts = array();
		foreach ( $groups as $row ) {
			if ( 0 === ( (int) $row['flags'] & AttemptRepository::KEEPS_GRADE ) ) {
				$counts[ (int) $row['version_id'] ] = array( (int) $row['question_id'], (int) $row['n'] + (int) ( $counts[ (int) $row['version_id'] ][1] ?? 0 ) );
			}
		}
		if ( array() === $counts ) {
			return array();
		}
		$versions = Services::quiz_repo()->versions( array_keys( $counts ) );
		$displays = Services::snapshots()->home( array_keys( $counts ) );
		$out      = array();
		foreach ( $counts as $version_id => $count ) {
			$v = $versions[ $version_id ] ?? null;
			if ( null === $v ) {
				continue;
			}
			$d                  = $displays[ $version_id ] ?? null;
			$out[ $count[0] ][] = array(
				'version_no' => (int) $v['version_no'],
				'type'       => $v['key']->type->slug(),
				'answers'    => $count[1],
				'known'      => null !== $d,
				'options'    => null === $d ? array() : $d->uuids( 0 ),
				'targets'    => null === $d ? array() : $d->uuids( 1 ),
				'gaps'       => null === $d ? array() : array_values( $d->gaps ),
				'gradable'   => $v['key']->is_gradable(),
			);
		}
		foreach ( $out as $question => $list ) {
			usort( $list, static fn( array $a, array $b ): int => $b['version_no'] <=> $a['version_no'] );
			$out[ $question ] = $list;
		}
		return $out;
	}

	private function classify( array $current, array $groups ): array {
		$ids = array_keys( $current );
		$old = array();
		foreach ( $groups as $row ) {
			if ( (int) $row['version_id'] !== $current[ (int) $row['question_id'] ] ) {
				$old[] = (int) $row['version_id'];
			}
		}
		$versions = Services::quiz_repo()->versions( array_merge( array_values( $current ), $old ) );
		$displays = Services::snapshots()->home( array_merge( array_values( $current ), $old ) );
		$out      = array();
		foreach ( $ids as $id ) {
			$out[ $id ] = self::empty_stale();
		}
		foreach ( $groups as $row ) {
			$question = (int) $row['question_id'];
			$from     = (int) $row['version_id'];
			$to       = $current[ $question ];
			$n        = (int) $row['n'];
			if ( $from === $to ) {
				continue;
			}
			$flags = (int) $row['flags'];
			if ( 0 !== ( $flags & AttemptRepository::FLAG_SURVEY ) ) {
				continue;
			}
			if ( 0 !== ( $flags & AttemptRepository::FLAG_AWARDED ) ) {
				$out[ $question ]['awarded'] += $n;
				continue;
			}
			if ( 0 !== ( $flags & AttemptRepository::KEEPS_GRADE ) ) {
				$out[ $question ]['kept'] += $n;
				continue;
			}
			$a = $versions[ $from ] ?? null;
			$b = $versions[ $to ] ?? null;
			if ( null === $a || null === $b ) {
				$out[ $question ]['kept'] += $n;
				continue;
			}
			$fd = $displays[ $from ] ?? null;
			$td = $displays[ $to ] ?? null;
			if ( null === $fd || null === $td ) {
				$kind = $a['key']->type === $b['key']->type && QuestionType::ESSAY !== $a['key']->type ? 'same' : 'never';
			} else {
				$kind = TypeConversion::rule( $a['key'], $fd, $b['key'], $td )['kind'];
			}
			$slot = match ( $kind ) {
				'same', 'always' => 'regradable',
				'per_response' => 'partly',
				default => 'kept',
			};
			$out[ $question ][ $slot ] += $n;
		}
		return $out;
	}

	public static function versions_url( int $unit_id, int $question_id ): string {
		return add_query_arg(
			array(
				'page'     => 'rooster-lms-versions',
				'quiz'     => $unit_id,
				'question' => $question_id,
			),
			admin_url( 'edit.php?post_type=' . PostTypes::COURSE )
		);
	}

	public static function regrade_url( int $unit_id, int $question_id = 0 ): string {
		$args = array(
			'page' => 'rooster-lms-regrade',
			'quiz' => $unit_id,
		);
		if ( $question_id > 0 ) {
			$args['question'] = $question_id;
		}
		return add_query_arg( $args, admin_url( 'edit.php?post_type=' . PostTypes::COURSE ) );
	}

	public static function reevaluate_url( int $unit_id ): string {
		return add_query_arg(
			array(
				'page' => 'rooster-lms-reevaluate',
				'quiz' => $unit_id,
			),
			admin_url( 'edit.php?post_type=' . PostTypes::COURSE )
		);
	}

	private static function empty_stale(): array {
		return array(
			'regradable' => 0,
			'partly'     => 0,
			'kept'       => 0,
			'awarded'    => 0,
		);
	}
}
