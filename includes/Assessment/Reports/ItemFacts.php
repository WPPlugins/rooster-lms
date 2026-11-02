<?php

namespace RoosterLMS\Assessment\Reports;

use RoosterLMS\Assessment\AnswerVerdict;
use RoosterLMS\Assessment\AttemptRepository;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class ItemFacts {

	private const OPTION_TYPES = array( QuestionType::SINGLE, QuestionType::TRUE_FALSE, QuestionType::MULTIPLE );

	public function for_question( int $question_id, bool $labels = true ): ?array {
		$question = $question_id > 0 ? Db::row( 'SELECT id, unit_id, qtype, version_id FROM %i WHERE id = %d', Db::table( 'questions' ), $question_id ) : null;
		if ( null === $question ) {
			return null;
		}
		$type     = QuestionType::tryFrom( (int) $question['qtype'] ) ?? QuestionType::SINGLE;
		$options  = in_array( $type, self::OPTION_TYPES, true );
		$sql      = SqlPart::of( 'SELECT a.verdict' )
			->add( $options ? ', a.response' : '' )
			->add( ', COUNT(*) AS n, SUM((a.flags & %d) > 0) AS timed_out, SUM(a.response_ms IS NOT NULL) AS timed', AttemptRepository::FLAG_TIMED_OUT )
			->add( SqlPart::of( ' FROM %i a JOIN %i t ON t.id = a.attempt_id WHERE a.question_id = %d AND (a.flags & %d) = 0 AND t.status IN (%d, %d) GROUP BY a.verdict', Db::table( 'attempt_answers' ), Db::table( 'attempts' ), $question_id, AttemptRepository::FLAG_AWARDED, AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value ) )
			->add( $options ? ', a.response' : '' );
		$verdicts = array_fill_keys( array_map( static fn( AnswerVerdict $v ): int => $v->value, AnswerVerdict::cases() ), 0 );
		$answers  = 0;
		$timed    = 0;
		$late     = 0;
		$chosen   = array();
		$choosers = 0;
		foreach ( Db::rows( $sql ) as $row ) {
			$n        = (int) $row['n'];
			$verdict  = (int) $row['verdict'];
			$answers += $n;
			$timed   += (int) $row['timed'];
			$late    += (int) $row['timed_out'];
			if ( isset( $verdicts[ $verdict ] ) ) {
				$verdicts[ $verdict ] += $n;
			}
			if ( $options ) {
				$picked = self::options_of( (string) $row['response'] );
				if ( array() !== $picked ) {
					$choosers += $n;
				}
				foreach ( $picked as $uuid ) {
					$chosen[ $uuid ] = ( $chosen[ $uuid ] ?? 0 ) + $n;
				}
			}
		}
		$graded = $verdicts[ AnswerVerdict::CORRECT->value ] + $verdicts[ AnswerVerdict::PARTIAL->value ] + $verdicts[ AnswerVerdict::WRONG->value ];
		return array(
			'question_id' => $question_id,
			'unit_id'     => (int) $question['unit_id'],
			'type'        => $type->slug(),
			'answers'     => $answers,
			'graded'      => $graded,
			'correct'     => $verdicts[ AnswerVerdict::CORRECT->value ],
			'partial'     => $verdicts[ AnswerVerdict::PARTIAL->value ],
			'wrong'       => $verdicts[ AnswerVerdict::WRONG->value ],
			'pending'     => $verdicts[ AnswerVerdict::PENDING->value ],
			'recorded'    => $verdicts[ AnswerVerdict::RECORDED->value ],
			'timed_out'   => $late,
			'pct_correct' => $graded > 0 ? round( 100 * $verdicts[ AnswerVerdict::CORRECT->value ] / $graded, 1 ) : null,
			'timed'       => $timed,
			'median_ms'   => $timed > 0 ? $this->median( $question_id, $timed ) : null,
			'options'     => $options ? self::shares( $chosen, $choosers, $labels ? self::labels( (int) $question['version_id'] ) : array() ) : array(),
		);
	}

	private function median( int $question_id, int $n ): ?int {
		$values = array_map(
			'intval',
			Db::col(
				'SELECT a.response_ms FROM %i a JOIN %i t ON t.id = a.attempt_id WHERE a.question_id = %d AND a.response_ms IS NOT NULL AND (a.flags & %d) = 0 AND t.status IN (%d, %d) ORDER BY a.response_ms LIMIT %d OFFSET %d',
				Db::table( 'attempt_answers' ),
				Db::table( 'attempts' ),
				$question_id,
				AttemptRepository::FLAG_AWARDED,
				AttemptStatus::GRADED->value,
				AttemptStatus::NEEDS_REVIEW->value,
				0 === $n % 2 ? 2 : 1,
				intdiv( $n - 1, 2 )
			)
		);
		if ( array() === $values ) {
			return null;
		}
		return (int) round( array_sum( $values ) / count( $values ) );
	}

	private static function options_of( string $json ): array {
		$response = json_decode( $json, true );
		$value    = is_array( $response ) ? ( $response['o'] ?? null ) : null;
		$list     = is_array( $value ) ? $value : ( is_string( $value ) ? array( $value ) : array() );
		return array_values( array_unique( array_filter( array_map( static fn( $v ): string => is_string( $v ) ? strtolower( $v ) : '', $list ) ) ) );
	}

	private static function shares( array $chosen, int $choosers, array $labels ): array {
		$out = array();
		foreach ( array_unique( array_merge( array_keys( $labels ), array_keys( $chosen ) ) ) as $uuid ) {
			$count = $chosen[ $uuid ] ?? 0;
			$out[] = array(
				'uuid'  => (string) $uuid,
				'label' => $labels[ $uuid ] ?? '',
				'count' => $count,
				'share' => $choosers > 0 ? round( 100 * $count / $choosers, 1 ) : 0.0,
			);
		}
		return $out;
	}

	private static function labels( int $version_id ): array {
		$display = $version_id > 0 ? ( Services::snapshots()->home( array( $version_id ) )[ $version_id ] ?? null ) : null;
		$out     = array();
		foreach ( null === $display ? array() : $display->options as $option ) {
			if ( is_array( $option ) && 0 === (int) ( $option['side'] ?? 0 ) && is_string( $option['uuid'] ?? null ) ) {
				$out[ strtolower( $option['uuid'] ) ] = trim( wp_strip_all_tags( (string) ( $option['label'] ?? '' ) ) );
			}
		}
		return $out;
	}
}
