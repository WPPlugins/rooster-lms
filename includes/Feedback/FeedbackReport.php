<?php

namespace RoosterLMS\Feedback;

use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\QuestionDisplay;
use RoosterLMS\Assessment\QuestionKey;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\SteeredAttempts;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class FeedbackReport {

	private const AGGREGATED = array( QuestionType::RATING, QuestionType::SINGLE, QuestionType::MULTIPLE, QuestionType::TRUE_FALSE, QuestionType::ORDER );

	private const COMMENTED = array( QuestionType::SHORT, QuestionType::ESSAY );

	private const EXPORT_PAGE = 500;

	private array $displays = array();

	public static function min_group(): int {
		return max( 1, (int) Settings::get( 'feedback_min_group' ) );
	}

	public function aggregates( FeedbackQuery $q, OrgScope $scope ): array {
		$members = self::authorize( $q, $scope );
		global $wpdb;
		$types = array_map( static fn( QuestionType $t ): int => $t->value, self::AGGREGATED );
		$rows  = Db::rows(
			SqlPart::of(
				"SELECT r.course_id, r.section_id, r.category_id, r.form_id, MAX(f.privacy) AS privacy, MAX(f.unit_id) AS unit_id, MAX(u.unit_type) AS u_type, MAX(u.home_post_id) AS u_home, MAX(u.state) AS u_state, MAX(u.quiz_mode) AS u_mode, a.question_id, MAX(qq.uuid) AS uuid, MAX(qq.qtype) AS qtype, MAX(qq.position) AS qpos, a.rating, CASE WHEN a.rating IS NULL THEN a.response ELSE '' END AS resp, COUNT(*) AS n FROM %i r JOIN %i f ON f.id = r.form_id JOIN %i u ON u.id = f.unit_id JOIN %i a ON a.response_id = r.id JOIN %i qq ON qq.id = a.question_id WHERE qq.qtype IN (%d, %d, %d, %d, %d)",
				Db::table( 'feedback_responses' ),
				Db::table( 'feedback_forms' ),
				Db::table( 'units' ),
				Db::table( 'feedback_answers' ),
				Db::table( 'questions' ),
				$types[0],
				$types[1],
				$types[2],
				$types[3],
				$types[4]
			)->add( self::where( $q, $members ) )->add( ' GROUP BY r.course_id, r.section_id, r.category_id, r.form_id, a.question_id, a.rating, resp' )
		);
		$cells = array();
		foreach ( $rows as $row ) {
			$key = $row['course_id'] . ':' . $row['section_id'] . ':' . $row['category_id'] . ':' . $row['form_id'] . ':' . $row['question_id'];
			if ( ! isset( $cells[ $key ] ) ) {
				Services::unit_repo()->remember( (int) $row['unit_id'], $row['u_type'], $row['u_home'], $row['u_state'], $row['u_mode'] );
				$cells[ $key ] = array(
					'course_id'   => (int) $row['course_id'],
					'section_id'  => (int) $row['section_id'],
					'category_id' => (int) $row['category_id'],
					'form_id'     => (int) $row['form_id'],
					'unit_id'     => (int) $row['unit_id'],
					'privacy'     => FeedbackPrivacy::tryFrom( (int) $row['privacy'] ) ?? FeedbackPrivacy::CONFIDENTIAL,
					'question_id' => (int) $row['question_id'],
					'uuid'        => (string) $row['uuid'],
					'type'        => QuestionType::tryFrom( (int) $row['qtype'] ) ?? QuestionType::SINGLE,
					'position'    => (int) $row['qpos'],
					'n'           => 0,
					'sum'         => 0,
					'counts'      => array(),
					'ranks'       => array(),
				);
			}
			$count               = (int) $row['n'];
			$cells[ $key ]['n'] += $count;
			if ( null !== $row['rating'] ) {
				$value                             = (string) (int) $row['rating'];
				$cells[ $key ]['counts'][ $value ] = ( $cells[ $key ]['counts'][ $value ] ?? 0 ) + $count;
				$cells[ $key ]['sum']             += (int) $row['rating'] * $count;
				continue;
			}
			if ( QuestionType::ORDER === $cells[ $key ]['type'] ) {
				foreach ( self::chosen( (string) $row['resp'] ) as $place => $uuid ) {
					$cells[ $key ]['ranks'][ $uuid ] = array( ( $cells[ $key ]['ranks'][ $uuid ][0] ?? 0 ) + ( $place + 1 ) * $count, ( $cells[ $key ]['ranks'][ $uuid ][1] ?? 0 ) + $count );
					if ( 0 === $place ) {
						$cells[ $key ]['counts'][ $uuid ] = ( $cells[ $key ]['counts'][ $uuid ] ?? 0 ) + $count;
					}
				}
				continue;
			}
			foreach ( self::chosen( (string) $row['resp'] ) as $uuid ) {
				$cells[ $key ]['counts'][ $uuid ] = ( $cells[ $key ]['counts'][ $uuid ] ?? 0 ) + $count;
			}
		}
		usort(
			$cells,
			static fn( array $a, array $b ): int => array( 0 === $a['course_id'] ? PHP_INT_MAX : $a['course_id'], $a['category_id'], 0 === $a['section_id'] ? PHP_INT_MAX : $a['section_id'], $a['form_id'], $a['position'], $a['question_id'] )
				<=> array( 0 === $b['course_id'] ? PHP_INT_MAX : $b['course_id'], $b['category_id'], 0 === $b['section_id'] ? PHP_INT_MAX : $b['section_id'], $b['form_id'], $b['position'], $b['question_id'] )
		);
		$min = self::min_group();
		$out = array();
		foreach ( $cells as $cell ) {
			$display    = $this->display( $cell['unit_id'], $cell['question_id'] );
			$suppressed = FeedbackPrivacy::CONFIDENTIAL === $cell['privacy'] && $cell['n'] < $min;
			$rating     = QuestionType::RATING === $cell['type'];
			$counts     = $cell['counts'];
			if ( $rating ) {
				ksort( $counts, SORT_NUMERIC );
			}
			$ranks = array();
			foreach ( $cell['ranks'] as $uuid => $sum ) {
				$ranks[ (string) $uuid ] = $sum[1] > 0 ? round( $sum[0] / $sum[1], 2 ) : null;
			}
			asort( $ranks );
			$nps   = $rating && null !== $display && ! empty( $display->meta['nps'] ) && $cell['n'] > 0 ? self::nps( $counts, $cell['n'] ) : null;
			$out[] = array(
				'course_id'    => $cell['course_id'],
				'section_id'   => $cell['section_id'],
				'category_id'  => $cell['category_id'],
				'form_id'      => $cell['form_id'],
				'unit_id'      => $cell['unit_id'],
				'privacy'      => $cell['privacy']->slug(),
				'question_id'  => $cell['question_id'],
				'uuid'         => $cell['uuid'],
				'type'         => $cell['type']->slug(),
				'question'     => null === $display ? '' : self::plain( $display->text ),
				'n'            => $suppressed ? null : $cell['n'],
				'mean'         => $suppressed || ! $rating || 0 === $cell['n'] ? null : round( $cell['sum'] / $cell['n'], 2 ),
				'distribution' => $suppressed ? array() : array_map(
					static fn( $value, int $count ): array => array(
						'value' => (string) $value,
						'count' => $count,
					),
					array_keys( $counts ),
					array_values( $counts )
				),
				'labels'       => self::labels( $display ),
				'scale'        => $rating ? self::scale( $display ) : null,
				'suppressed'   => $suppressed,
				'ranks'        => $suppressed ? array() : $ranks,
				'nps'          => $suppressed ? null : $nps,
			);
		}
		return $out;
	}

	public static function nps( array $counts, int $n ): array {
		$bands = array(
			'promoters'  => 0,
			'passives'   => 0,
			'detractors' => 0,
		);
		foreach ( $counts as $value => $count ) {
			$band            = (int) $value >= 9 ? 'promoters' : ( (int) $value >= 7 ? 'passives' : 'detractors' );
			$bands[ $band ] += (int) $count;
		}
		return $bands + array( 'score' => $n > 0 ? (int) round( ( $bands['promoters'] - $bands['detractors'] ) * 100 / $n ) : 0 );
	}

	public function comments( FeedbackQuery $q, OrgScope $scope, int $after = 0, int $limit = 50 ): array {
		$members = self::authorize( $q, $scope );
		$limit   = max( 1, min( 200, $limit ) );
		if ( ! Settings::get( 'feedback_comments' ) ) {
			return array(
				'items' => array(),
				'next'  => null,
			);
		}
		$page = $this->comment_page( $q, max( 0, $after ), $limit, null, $members );
		return array(
			'items' => array_map( array( self::class, 'comment' ), $page['rows'] ),
			'next'  => $page['next'],
		);
	}

	public function calibration( FeedbackQuery $q, OrgScope $scope ): array {
		$members = self::authorize( $q, $scope );
		if ( 0 === $q->section_id ) {
			return array();
		}
		global $wpdb;
		$self    = '%' . $wpdb->esc_like( '"self":true' ) . '%';
		$where   = self::where( $q, $members );
		$ratings = Db::rows(
			SqlPart::of(
				"SELECT r.course_id, r.section_id, a.version_id, AVG(a.rating) AS mean, COUNT(*) AS n, MAX(v.answer_key) AS answer_key FROM %i r JOIN %i a ON a.response_id = r.id AND a.rating IS NOT NULL JOIN %i s ON s.version_id = a.version_id AND s.lang = '' JOIN %i v ON v.id = a.version_id WHERE r.section_id > 0 AND s.display LIKE %s",
				Db::table( 'feedback_responses' ),
				Db::table( 'feedback_answers' ),
				Db::table( 'question_snapshots' ),
				Db::table( 'question_versions' ),
				$self
			)->add( $where )->add( ' GROUP BY r.course_id, r.section_id, a.version_id' )
		);
		if ( array() === $ratings ) {
			return array();
		}
		$steered = SqlPart::of( '' );
		if ( $q->org_id > 0 ) {
			$multi   = 0 !== $scope->roles_in( $q->org_id ) ? $scope->multi_org( $q->org_id ) : (bool) Services::org_repo()->get( $q->org_id )?->settings->multi_org;
			$steered = SteeredAttempts::for_org( 'at', $q->org_id, $multi );
		}
		$scores   = Db::rows(
			SqlPart::of(
				'SELECT t.course_id, t.section_id, COUNT(DISTINCT t.user_id) AS n, AVG(t.best) AS score FROM (SELECT r.course_id, r.section_id, r.user_id, i.id AS item_id, MAX(at.score_pct) AS best FROM %i r JOIN %i i ON i.course_id = r.course_id AND i.section_id = r.section_id AND i.state = 1 JOIN %i u ON u.id = i.unit_id AND u.state = %d AND u.unit_type = %d AND u.quiz_mode = %d LEFT JOIN %i at ON at.user_id = r.user_id AND at.item_id = i.id AND at.cycle = r.cycle AND at.status = %d AND at.mode = %d AND ',
				Db::table( 'feedback_responses' ),
				Db::table( 'items' ),
				Db::table( 'units' ),
				ObjectState::ACTIVE->value,
				UnitType::QUIZ->value,
				QuizMode::GRADED->value,
				Db::table( 'attempts' ),
				AttemptStatus::GRADED->value,
				QuizMode::GRADED->value
			)->add( Attempt::visible_sql( 'at' ) )->add( $steered )->add( ' WHERE r.section_id > 0' )->add( $where )->add( SqlPart::of(
				" AND EXISTS (SELECT 1 FROM %i a2 JOIN %i s2 ON s2.version_id = a2.version_id AND s2.lang = '' WHERE a2.response_id = r.id AND a2.rating IS NOT NULL AND s2.display LIKE %s) GROUP BY r.course_id, r.section_id, r.user_id, i.id) t GROUP BY t.course_id, t.section_id",
				Db::table( 'feedback_answers' ),
				Db::table( 'question_snapshots' ),
				$self
			) )
		);
		$chapters = array();
		foreach ( $ratings as $row ) {
			$key   = $row['course_id'] . ':' . $row['section_id'];
			$scale = QuestionKey::scale( QuestionKey::from_json( (string) $row['answer_key'] )->scale );
			$pct   = ( (float) $row['mean'] - $scale['min'] ) / max( 1, $scale['max'] - $scale['min'] ) * 100;
			$n     = (int) $row['n'];
			if ( ! isset( $chapters[ $key ] ) ) {
				$chapters[ $key ] = array(
					'course_id'  => (int) $row['course_id'],
					'section_id' => (int) $row['section_id'],
					'weight'     => 0,
					'sum'        => 0.0,
					'n'          => 0,
					'score'      => null,
				);
			}
			$chapters[ $key ]['weight'] += $n;
			$chapters[ $key ]['sum']    += $pct * $n;
			$chapters[ $key ]['n']       = max( $chapters[ $key ]['n'], $n );
		}
		foreach ( $scores as $row ) {
			$key = $row['course_id'] . ':' . $row['section_id'];
			if ( isset( $chapters[ $key ] ) ) {
				$chapters[ $key ]['n']     = max( $chapters[ $key ]['n'], (int) $row['n'] );
				$chapters[ $key ]['score'] = null === $row['score'] ? null : round( (float) $row['score'], 2 );
			}
		}
		$min = self::min_group();
		$out = array();
		foreach ( $chapters as $c ) {
			$suppressed = $c['n'] < $min;
			$out[]      = array(
				'course_id'  => $c['course_id'],
				'section_id' => $c['section_id'],
				'n'          => $suppressed ? null : $c['n'],
				'self_pct'   => $suppressed || 0 === $c['weight'] ? null : round( $c['sum'] / $c['weight'], 2 ),
				'score_pct'  => $suppressed ? null : $c['score'],
				'suppressed' => $suppressed,
			);
		}
		usort( $out, static fn( array $a, array $b ): int => array( $a['course_id'], $a['section_id'] ) <=> array( $b['course_id'], $b['section_id'] ) );
		return $out;
	}

	public function rows( FeedbackQuery $q, OrgScope $scope ): \Generator {
		$members = self::authorize( $q, $scope );
		foreach ( $this->aggregates( $q, $scope ) as $cell ) {
			$base = array(
				'course_id'     => $cell['course_id'],
				'section_id'    => $cell['section_id'],
				'category_id'   => $cell['category_id'],
				'form_id'       => $cell['form_id'],
				'question_id'   => $cell['question_id'],
				'question_uuid' => $cell['uuid'],
				'question_type' => $cell['type'],
				'question'      => $cell['question'],
				'user_id'       => 0,
				'submitted_at'  => '',
			);
			if ( $cell['suppressed'] ) {
				yield self::row( 'suppressed', $base );
				continue;
			}
			foreach ( $cell['distribution'] as $entry ) {
				yield self::row(
					'aggregate',
					$base + array(
						'value' => $entry['value'],
						'label' => $cell['labels'][ $entry['value'] ] ?? '',
						'count' => $entry['count'],
						'n'     => $cell['n'],
						'mean'  => 'order' === $cell['type'] ? ( $cell['ranks'][ $entry['value'] ] ?? null ) : $cell['mean'],
					)
				);
			}
		}
		$comments = (bool) Settings::get( 'feedback_comments' );
		if ( $comments ) {
			$after = 0;
			do {
				$page  = $this->comment_page( $q, $after, self::EXPORT_PAGE, FeedbackPrivacy::CONFIDENTIAL, $members );
				$after = (int) $page['next'];
				foreach ( $page['rows'] as $row ) {
					yield self::row(
						'comment',
						array(
							'course_id'     => (int) $row['course_id'],
							'section_id'    => (int) $row['section_id'],
							'category_id'   => (int) $row['category_id'],
							'form_id'       => (int) $row['form_id'],
							'question_id'   => (int) $row['question_id'],
							'question_uuid' => (string) $row['uuid'],
							'question_type' => ( QuestionType::tryFrom( (int) $row['qtype'] ) ?? QuestionType::SHORT )->slug(),
							'question'      => self::plain( $this->display( (int) $row['unit_id'], (int) $row['question_id'] )?->text ?? '' ),
							'text'          => self::text_of( (string) $row['response'] ),
						)
					);
				}
			} while ( $after > 0 );
		}
		global $wpdb;
		$types = array_map( static fn( QuestionType $t ): int => $t->value, $comments ? array_merge( self::AGGREGATED, self::COMMENTED ) : self::AGGREGATED );
		$rid   = 0;
		$qid   = 0;
		do {
			$rows = Db::rows(
				SqlPart::of(
					'SELECT r.id AS rid, r.user_id, r.submitted_at, r.course_id, r.section_id, r.category_id, r.form_id, f.unit_id, a.question_id, qq.uuid, qq.qtype, a.rating, a.response FROM %i r JOIN %i f ON f.id = r.form_id AND f.privacy = %d JOIN %i a ON a.response_id = r.id JOIN %i qq ON qq.id = a.question_id WHERE qq.qtype IN (' . implode( ',', array_fill( 0, count( $types ), '%d' ) ) . ') AND (r.id > %d OR (r.id = %d AND a.question_id > %d))',
					array_merge( array( Db::table( 'feedback_responses' ), Db::table( 'feedback_forms' ), FeedbackPrivacy::ATTRIBUTED->value, Db::table( 'feedback_answers' ), Db::table( 'questions' ) ), $types, array( $rid, $rid, $qid ) )
				)->add( self::where( $q, $members ) )->add( SqlPart::of( ' ORDER BY r.id, a.question_id LIMIT %d', self::EXPORT_PAGE ) )
			);
			foreach ( $rows as $row ) {
				$rid     = (int) $row['rid'];
				$qid     = (int) $row['question_id'];
				$type    = QuestionType::tryFrom( (int) $row['qtype'] ) ?? QuestionType::SINGLE;
				$display = $this->display( (int) $row['unit_id'], $qid );
				$labels  = self::labels( $display );
				$base    = array(
					'course_id'     => (int) $row['course_id'],
					'section_id'    => (int) $row['section_id'],
					'category_id'   => (int) $row['category_id'],
					'form_id'       => (int) $row['form_id'],
					'question_id'   => $qid,
					'question_uuid' => (string) $row['uuid'],
					'question_type' => $type->slug(),
					'question'      => null === $display ? '' : self::plain( $display->text ),
					'user_id'       => (int) $row['user_id'],
					'submitted_at'  => (string) $row['submitted_at'],
				);
				if ( in_array( $type, self::COMMENTED, true ) ) {
					yield self::row( 'response', $base + array( 'text' => self::text_of( (string) $row['response'] ) ) );
					continue;
				}
				$values = null !== $row['rating'] ? array( (string) (int) $row['rating'] ) : self::chosen( (string) $row['response'] );
				foreach ( $values as $value ) {
					yield self::row(
						'response',
						$base + array(
							'value' => $value,
							'label' => $labels[ $value ] ?? '',
						)
					);
				}
			}
			$full = count( $rows ) >= self::EXPORT_PAGE;
		} while ( $full );
	}

	private function comment_page( FeedbackQuery $q, int $after, int $limit, ?FeedbackPrivacy $privacy, SqlPart $members ): array {
		$rows = $this->comment_rows( $q, $after, $limit + 1, $privacy, $members );
		$next = null;
		if ( count( $rows ) > $limit ) {
			$cut  = (int) $rows[ $limit ]['rid'];
			$keep = array_values( array_filter( array_slice( $rows, 0, $limit ), static fn( array $r ): bool => (int) $r['rid'] !== $cut ) );
			$rows = array() === $keep ? array_slice( $rows, 0, $limit ) : $keep;
			$next = (int) $rows[ count( $rows ) - 1 ]['rid'];
		}
		return array(
			'rows' => $rows,
			'next' => $next,
		);
	}

	private function comment_rows( FeedbackQuery $q, int $after, int $limit, ?FeedbackPrivacy $privacy, SqlPart $members ): array {
		global $wpdb;
		$types = array_map( static fn( QuestionType $t ): int => $t->value, self::COMMENTED );
		$where = self::where( $q, $members );
		return Db::rows(
			SqlPart::of(
				'SELECT r.id AS rid, r.course_id, r.section_id, r.category_id, r.form_id, r.user_id, r.submitted_at, f.privacy, f.unit_id, a.question_id, qq.uuid, qq.qtype, a.response FROM %i r JOIN %i f ON f.id = r.form_id JOIN %i a ON a.response_id = r.id JOIN %i qq ON qq.id = a.question_id AND qq.qtype IN (%d, %d) LEFT JOIN (SELECT r.course_id, r.section_id, r.category_id, r.form_id, COUNT(*) AS n FROM %i r WHERE 1 = 1',
				Db::table( 'feedback_responses' ),
				Db::table( 'feedback_forms' ),
				Db::table( 'feedback_answers' ),
				Db::table( 'questions' ),
				$types[0],
				$types[1],
				Db::table( 'feedback_responses' )
			)->add( $where )->add( ' GROUP BY r.course_id, r.section_id, r.category_id, r.form_id) g ON g.course_id = r.course_id AND g.section_id = r.section_id AND g.category_id = r.category_id AND g.form_id = r.form_id' )->add( SqlPart::of( ' WHERE r.id > %d', $after ) )->add( $where )->add( SqlPart::of( ' AND (f.privacy = %d OR g.n >= %d)', FeedbackPrivacy::ATTRIBUTED->value, self::min_group() ) )->add( null === $privacy ? SqlPart::of( '' ) : SqlPart::of( ' AND f.privacy = %d', $privacy->value ) )->add( SqlPart::of( ' ORDER BY r.id, a.question_id LIMIT %d', $limit ) )
		);
	}

	private static function comment( array $row ): array {
		$privacy = FeedbackPrivacy::tryFrom( (int) $row['privacy'] ) ?? FeedbackPrivacy::CONFIDENTIAL;
		$item    = array(
			'course_id'   => (int) $row['course_id'],
			'section_id'  => (int) $row['section_id'],
			'category_id' => (int) $row['category_id'],
			'form_id'     => (int) $row['form_id'],
			'privacy'     => $privacy->slug(),
			'question_id' => (int) $row['question_id'],
			'uuid'        => (string) $row['uuid'],
			'text'        => self::text_of( (string) $row['response'] ),
		);
		if ( FeedbackPrivacy::ATTRIBUTED === $privacy ) {
			$item['response_id']  = (int) $row['rid'];
			$item['user_id']      = (int) $row['user_id'];
			$item['submitted_at'] = (string) $row['submitted_at'];
		}
		return $item;
	}

	private static function row( string $kind, array $fields ): array {
		return array_merge(
			array(
				'kind'          => $kind,
				'course_id'     => 0,
				'section_id'    => 0,
				'category_id'   => 0,
				'form_id'       => 0,
				'question_id'   => 0,
				'question_uuid' => '',
				'question_type' => '',
				'question'      => '',
				'user_id'       => 0,
				'submitted_at'  => '',
				'value'         => '',
				'label'         => '',
				'count'         => null,
				'n'             => null,
				'mean'          => null,
				'text'          => '',
			),
			$fields,
			array( 'kind' => $kind )
		);
	}

	private static function authorize( FeedbackQuery $q, OrgScope $scope ): SqlPart {
		if ( $q->org_id < 0 || $q->course_id < 0 || $q->section_id < -1 || $q->form_id < 0 || $q->cohort_id < 0 || $q->category_id < 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'query' ) );
		}
		foreach ( array( $q->from, $q->to ) as $date ) {
			if ( null !== $date && 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $date ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'date' ) );
			}
		}
		if ( $q->org_id > 0 ) {
			$scope->require_reports( $q->org_id );
			$units = $scope->unit_scope( $q->org_id, OrgScope::REPORT_MASK );
			if ( null === $units ) {
				return SqlPart::of( '' );
			}
			global $wpdb;
			return SqlPart::of( ' AND r.user_id IN (SELECT rlm.user_id FROM %i rlm WHERE rlm.org_id = %d AND rlm.left_at IS NULL', Db::table( 'org_members' ), $q->org_id )->add( \RoosterLMS\Orgs\Branch::where( $scope, $q->org_id, 'rlm', OrgScope::REPORT_MASK ) )->add( ')' );
		}
		if ( ! $scope->can_view_all_reports() && ! $scope->is_site_wide() ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		return SqlPart::of( '' );
	}

	private static function where( FeedbackQuery $q, SqlPart $members ): SqlPart {
		global $wpdb;
		$sql = SqlPart::of( '' );
		if ( $q->org_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND r.org_id = %d', $q->org_id ) );
		}
		if ( $q->course_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND r.course_id = %d', $q->course_id ) );
		}
		if ( $q->section_id >= 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND r.section_id = %d', $q->section_id ) );
		}
		if ( $q->form_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND r.form_id = %d', $q->form_id ) );
		}
		if ( $q->category_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND r.category_id = %d', $q->category_id ) );
		}
		if ( $q->cohort_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND r.cohort_id = %d', $q->cohort_id ) );
		}
		if ( null !== $q->from ) {
			$sql = $sql->add( SqlPart::of( ' AND r.submitted_at >= %s', 10 === strlen( $q->from ) ? $q->from . ' 00:00:00' : $q->from ) );
		}
		if ( null !== $q->to ) {
			$sql = $sql->add( 10 === strlen( $q->to )
				? SqlPart::of( ' AND r.submitted_at < %s', gmdate( 'Y-m-d', (int) strtotime( $q->to . ' 00:00:00 UTC' ) + DAY_IN_SECONDS ) . ' 00:00:00' )
				: SqlPart::of( ' AND r.submitted_at <= %s', $q->to ) );
		}
		return $sql->add( $members );
	}

	private function display( int $unit_id, int $question_id ): ?QuestionDisplay {
		$lang = Switcher::current();
		$key  = $unit_id . ':' . $lang;
		if ( ! isset( $this->displays[ $key ] ) ) {
			$this->displays[ $key ] = Services::quiz_repo()->displays( $unit_id, array(), $lang );
		}
		return $this->displays[ $key ][ $question_id ] ?? null;
	}

	private static function chosen( string $json ): array {
		$data = json_decode( $json, true );
		$o    = is_array( $data ) ? ( $data['o'] ?? null ) : null;
		$list = is_array( $o ) ? $o : ( null === $o ? array() : array( $o ) );
		return array_values( array_filter( array_map( static fn( $v ): string => is_scalar( $v ) ? (string) $v : '', $list ), static fn( string $v ): bool => '' !== $v ) );
	}

	private static function text_of( string $json ): string {
		$data = json_decode( $json, true );
		return is_array( $data ) && is_scalar( $data['t'] ?? null ) ? (string) $data['t'] : '';
	}

	private static function labels( ?QuestionDisplay $d ): array {
		$out = array();
		foreach ( null === $d ? array() : $d->options as $option ) {
			if ( 0 === (int) $option['side'] ) {
				$out[ (string) $option['uuid'] ] = self::plain( (string) $option['label'] );
			}
		}
		return $out;
	}

	private static function scale( ?QuestionDisplay $d ): array {
		$meta  = null === $d ? array() : $d->meta;
		$scale = QuestionKey::scale(
			array(
				'min' => $meta['min'] ?? 1,
				'max' => $meta['max'] ?? 5,
				'nps' => ! empty( $meta['nps'] ),
			)
		);
		return array(
			'min'  => $scale['min'],
			'max'  => $scale['max'],
			'low'  => self::plain( (string) ( $meta['low'] ?? '' ) ),
			'high' => self::plain( (string) ( $meta['high'] ?? '' ) ),
			'self' => ! empty( $meta['self'] ),
		);
	}

	private static function plain( string $html ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
