<?php

namespace RoosterLMS\Admin\Questions;

use RoosterLMS\Assessment\QuestionText;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\Reports\QuestionCatalogue;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\Spreadsheet\XlsxReader;

defined( 'ABSPATH' ) || exit;

final class QuestionImport {

	public const TYPES = array( 'single', 'multiple', 'truefalse', 'short' );

	public const MAX_ROWS = 5000;

	public const MAX_SHEETS = 300;

	public const UNDO_OPTION = 'rooster_lms_question_import_undo';

	public const SIMILAR = 60;

	private const ENGLISH = array(
		'quiz id'                 => 'quiz_id',
		'question id'             => 'id',
		'#'                       => 'position',
		'type'                    => 'type',
		'category'                => 'category',
		'question'                => 'question',
		'right answers'           => 'right',
		'points'                  => 'points',
		'explanation'             => 'explanation',
		'in a course'             => 'in_course',
		'courses'                 => 'courses',
		'quizzes drawing from it' => 'used_by',
	);

	public static function read( string $path ): array {
		$rows    = array();
		$skipped = array();
		$sheets  = 0;
		foreach ( XlsxReader::sheets( $path, self::MAX_ROWS, self::MAX_SHEETS ) as $sheet ) {
			$keys = null;
			$quiz = 0;
			foreach ( $sheet['sheet']->rows() as $line => $cells ) {
				if ( null === $keys ) {
					$keys = self::header_keys( $cells );
					if ( ! isset( $keys['quiz_id'], $keys['id'], $keys['type'], $keys['question'] ) ) {
						$skipped[] = (string) $sheet['name'];
						continue 2;
					}
					++$sheets;
					continue;
				}
				$get     = static fn( string $key ) => isset( $keys[ $key ] ) ? ( $cells[ $keys[ $key ] ] ?? null ) : null;
				$row     = array(
					'sheet'       => (string) $sheet['name'],
					'line'        => (int) $line,
					'quiz_id'     => self::int( $get( 'quiz_id' ) ),
					'id'          => self::int( $get( 'id' ) ),
					'type'        => strtolower( self::text( $get( 'type' ) ) ),
					'category'    => self::text( $get( 'category' ) ),
					'question'    => self::text( $get( 'question' ) ),
					'answers'     => array(),
					'right'       => self::numbers( $get( 'right' ) ),
					'points'      => is_numeric( $get( 'points' ) ) ? (float) $get( 'points' ) : null,
					'explanation' => self::text( $get( 'explanation' ) ),
				);
				$answers = array();
				foreach ( $keys as $key => $column ) {
					if ( str_starts_with( (string) $key, 'answer_' ) ) {
						$answers[ (int) substr( (string) $key, 7 ) ] = self::text( $cells[ $column ] ?? null );
					}
				}
				ksort( $answers );
				$answers = array_values( $answers );
				while ( array() !== $answers && '' === end( $answers ) ) {
					array_pop( $answers );
				}
				$row['answers'] = $answers;
				if ( 0 === $row['quiz_id'] && 0 === $row['id'] && '' === $row['type'] && '' === $row['question'] && array() === $answers ) {
					continue;
				}
				$quiz           = $row['quiz_id'] > 0 ? $row['quiz_id'] : $quiz;
				$row['quiz_id'] = $row['quiz_id'] > 0 ? $row['quiz_id'] : $quiz;
				$rows[]         = $row;
			}
		}
		return array(
			'rows'    => $rows,
			'sheets'  => $sheets,
			'skipped' => $skipped,
		);
	}

	public static function header_keys( array $cells ): array {
		$names = self::ENGLISH;
		foreach ( AllQuestions::sheet_columns( 1 ) as $key => $label ) {
			if ( ! str_starts_with( $key, 'answer_' ) ) {
				$names[ self::fold( $label ) ] = $key;
			}
		}
		/* translators: %d: the answer's number. */
		$answer = preg_quote( self::fold( sprintf( __( 'Answer %d', 'rooster-lms' ), 0 ) ), '/' );
		$answer = '/^(?:' . str_replace( '0', '(\d+)', $answer ) . '|answer (\d+))$/u';
		$out    = array();
		foreach ( array_values( $cells ) as $i => $cell ) {
			$name = self::fold( self::text( $cell ) );
			if ( isset( $names[ $name ] ) && ! isset( $out[ $names[ $name ] ] ) ) {
				$out[ $names[ $name ] ] = $i;
			} elseif ( 1 === preg_match( $answer, $name, $m ) ) {
				$number = (int) ( '' !== ( $m[1] ?? '' ) ? $m[1] : ( $m[2] ?? 0 ) );
				if ( $number > 0 && ! isset( $out[ 'answer_' . $number ] ) ) {
					$out[ 'answer_' . $number ] = $i;
				}
			}
		}
		return $out;
	}

	public static function plan( array $rows, Actor $actor ): array {
		$by      = array();
		$refused = array();
		$ignored = 0;
		foreach ( $rows as $row ) {
			if ( 'h5p' === $row['type'] ) {
				++$ignored;
				continue;
			}
			if ( $row['quiz_id'] <= 0 ) {
				$refused[] = self::refusal( $row, __( 'The row has no Quiz ID.', 'rooster-lms' ) );
				continue;
			}
			$by[ $row['quiz_id'] ][] = $row;
		}
		$known = QuestionCatalogue::units();
		$cats  = self::categories();
		$units = array();
		foreach ( $by as $unit => $list ) {
			$plan  = array(
				'title'     => isset( $known[ $unit ] ) ? $known[ $unit ]['title'] : '#' . $unit,
				'bank'      => isset( $known[ $unit ] ) && QuizMode::BANK === $known[ $unit ]['mode'],
				'changed'   => array(),
				'added'     => array(),
				'unchanged' => 0,
				'refused'   => array(),
			);
			$store = null;
			try {
				$store = isset( $known[ $unit ] ) ? QuestionStore::open( (int) $unit, $actor ) : null;
			} catch ( DomainError $e ) {
				unset( $e );
			}
			if ( null === $store ) {
				foreach ( $list as $row ) {
					$plan['refused'][] = self::refusal( $row, __( 'No quiz or bank you may change has this Quiz ID.', 'rooster-lms' ) );
				}
				$units[ $unit ] = $plan;
				continue;
			}
			$now    = self::current( (int) $unit );
			$blocks = $store->questions();
			$survey = $store->is_survey();
			$seen   = array();
			foreach ( $list as $row ) {
				if ( $row['id'] > 0 ) {
					$cur = $now[ $row['id'] ] ?? null;
					if ( null === $cur || ! isset( $blocks[ $cur['uuid'] ] ) ) {
						$plan['refused'][] = self::refusal( $row, __( 'This Question ID is not a question of this quiz.', 'rooster-lms' ) );
						continue;
					}
					if ( isset( $seen[ $row['id'] ] ) ) {
						$plan['refused'][] = self::refusal( $row, __( 'This question is in the file twice: only its first row counts.', 'rooster-lms' ) );
						continue;
					}
					$seen[ $row['id'] ] = true;
					if ( $row['type'] !== $cur['type'] ) {
						$plan['refused'][] = self::refusal( $row, __( 'The type cannot change here: change it in the question editor.', 'rooster-lms' ) );
						continue;
					}
					$fields = self::diff( $row, $cur );
					if ( array() === $fields ) {
						++$plan['unchanged'];
						continue;
					}
					$attrs = $blocks[ $cur['uuid'] ];
					if ( ! in_array( $row['type'], self::TYPES, true ) || ( 'short' === $row['type'] && null !== ( $attrs['number'] ?? null ) ) ) {
						$plan['refused'][] = self::refusal( $row, __( 'Questions of this type change in the question editor only.', 'rooster-lms' ) );
						continue;
					}
					try {
						$patch = self::patch( $row, $attrs, $fields, $cats );
						QuestionStore::clean( array_merge( $attrs, $patch ), $survey );
					} catch ( \InvalidArgumentException | DomainError $e ) {
						$plan['refused'][] = self::refusal( $row, $e instanceof DomainError ? __( 'The question would not be valid.', 'rooster-lms' ) : html_entity_decode( $e->getMessage(), ENT_QUOTES, 'UTF-8' ) );
						continue;
					}
					$effect            = self::consequences( (int) $row['id'], $attrs, $patch );
					$plan['changed'][] = array(
						'sheet'    => $row['sheet'],
						'line'     => $row['line'],
						'id'       => $row['id'],
						'uuid'     => $cur['uuid'],
						'question' => $row['question'],
						'fields'   => $fields,
						'patch'    => $patch,
						'rev'      => QuestionStore::rev( $attrs ),
						'recalc'   => $effect['recalc'],
						'warnings' => $effect['warnings'],
					);
					continue;
				}
				if ( ! in_array( $row['type'], self::TYPES, true ) ) {
					$plan['refused'][] = self::refusal( $row, __( 'New questions of this type are added in the question editor.', 'rooster-lms' ) );
					continue;
				}
				if ( '' === trim( $row['question'] ) ) {
					$plan['refused'][] = self::refusal( $row, __( 'A new question needs its text.', 'rooster-lms' ) );
					continue;
				}
				try {
					$fresh = QuestionStore::defaults( $row['type'] );
					$attrs = array_merge( $fresh, self::patch( $row, $fresh, array( 'question', 'answers', 'right', 'points', 'category', 'explanation' ), $cats ) );
					QuestionStore::clean( $attrs, $survey );
				} catch ( \InvalidArgumentException | DomainError $e ) {
					$plan['refused'][] = self::refusal( $row, $e instanceof DomainError ? __( 'The question would not be valid.', 'rooster-lms' ) : html_entity_decode( $e->getMessage(), ENT_QUOTES, 'UTF-8' ) );
					continue;
				}
				$plan['added'][] = array(
					'sheet'    => $row['sheet'],
					'line'     => $row['line'],
					'question' => $row['question'],
					'attrs'    => $attrs,
				);
			}
			$units[ $unit ] = $plan;
		}
		return array(
			'units'   => $units,
			'refused' => $refused,
			'ignored' => $ignored,
		);
	}

	public static function apply( array $plan, Actor $actor, int $user ): array {
		$out     = array(
			'changed' => 0,
			'added'   => 0,
			'quizzes' => 0,
			'stale'   => 0,
		);
		$undo    = array(
			'user'  => $user,
			'time'  => time(),
			'units' => array(),
		);
		$realign = array();
		foreach ( (array) ( $plan['units'] ?? array() ) as $unit => $p ) {
			if ( array() === $p['changed'] && array() === $p['added'] ) {
				continue;
			}
			$store   = QuestionStore::open( (int) $unit, $actor );
			$now     = $store->questions();
			$patches = array();
			$before  = array();
			foreach ( $p['changed'] as $c ) {
				if ( ! isset( $now[ $c['uuid'] ] ) || QuestionStore::rev( $now[ $c['uuid'] ] ) !== $c['rev'] ) {
					++$out['stale'];
					continue;
				}
				$patches[ $c['uuid'] ] = $c['patch'];
				$before[ $c['uuid'] ]  = $now[ $c['uuid'] ];
				if ( (int) ( $c['recalc'] ?? 0 ) > 0 ) {
					$realign[] = (int) $c['id'];
				}
			}
			$done  = $store->import( $patches, array_column( $p['added'], 'attrs' ), $actor );
			$after = $store->questions();
			$keep  = array(
				'before'  => array(),
				'patched' => array(),
				'added'   => array(),
			);
			foreach ( $done['patched'] as $uuid ) {
				$keep['before'][ $uuid ]  = $before[ $uuid ];
				$keep['patched'][ $uuid ] = isset( $after[ $uuid ] ) ? QuestionStore::rev( $after[ $uuid ] ) : '';
			}
			foreach ( $done['added'] as $uuid ) {
				$keep['added'][ $uuid ] = isset( $after[ $uuid ] ) ? QuestionStore::rev( $after[ $uuid ] ) : '';
			}
			$undo['units'][ (int) $unit ] = $keep;
			$out['changed']              += count( $done['patched'] );
			$out['added']                += count( $done['added'] );
			++$out['quizzes'];
		}
		$out += self::realign( $realign, $actor );
		if ( array() !== $undo['units'] ) {
			$undo['outcome'] = $out;
			update_option( self::UNDO_OPTION, $undo, false );
		}
		return $out;
	}

	public static function realign( array $questions, Actor $actor ): array {
		$out       = array(
			'aligned'        => 0,
			'recalculated'   => 0,
			'now_pass'       => 0,
			'no_longer_pass' => 0,
			'queued'         => 0,
			'failed'         => 0,
		);
		$questions = array_values( array_unique( array_filter( array_map( 'intval', $questions ) ) ) );
		if ( array() === $questions ) {
			return $out;
		}
		$by = array();
		foreach ( Db::rows( 'SELECT DISTINCT a.unit_id, aa.question_id FROM %i aa JOIN %i a ON a.id = aa.attempt_id WHERE (aa.flags & %d) = 0 AND aa.question_id IN (' . implode( ',', array_fill( 0, count( $questions ), '%d' ) ) . ')', array_merge( array( Db::table( 'attempt_answers' ), Db::table( 'attempts' ), \RoosterLMS\Assessment\AttemptRepository::KEEPS_GRADE ), $questions ) ) as $row ) {
			$by[ (int) $row['unit_id'] ][] = (int) $row['question_id'];
		}
		$regrades = Services::regrades();
		foreach ( $by as $unit => $ids ) {
			try {
				$preview = $regrades->preview( $unit, $ids, $actor, array(), \RoosterLMS\Assessment\RegradeService::REGRADE );
				if ( \RoosterLMS\Jobs\RunStatus::DONE !== $preview->status ) {
					++$out['queued'];
					continue;
				}
				$out['aligned']        += (int) ( $preview->totals['scanned'] ?? 0 );
				$out['recalculated']   += (int) ( $preview->totals['changed'] ?? 0 );
				$out['now_pass']       += (int) ( $preview->totals['fail_to_pass'] ?? 0 );
				$out['no_longer_pass'] += (int) ( $preview->totals['pass_to_fail'] ?? 0 );
				$run                    = $regrades->apply( $preview->id, false, $actor );
				if ( (int) ( $preview->totals['scanned'] ?? 0 ) <= \RoosterLMS\Assessment\RegradeService::INLINE ) {
					Services::runs()->run_until_done( $run->id );
				}
			} catch ( DomainError $e ) {
				unset( $e );
				++$out['failed'];
			}
		}
		return $out;
	}

	public static function consequences( int $question_id, array $attrs, array $patch ): array {
		global $wpdb;
		$old      = array_values( array_filter( (array) ( $attrs['options'] ?? array() ), 'is_array' ) );
		$new      = isset( $patch['options'] ) ? $patch['options'] : $old;
		$old_ids  = array_column( $old, 'uuid' );
		$new_ids  = array_column( $new, 'uuid' );
		$warnings = array();
		foreach ( $old as $option ) {
			if ( in_array( $option['uuid'] ?? '', $new_ids, true ) ) {
				continue;
			}
			$n = (int) Db::value( 'SELECT COUNT(DISTINCT attempt_id) FROM %i WHERE question_id = %d AND response LIKE %s', Db::table( 'attempt_answers' ), $question_id, '%' . $wpdb->esc_like( (string) ( $option['uuid'] ?? '' ) ) . '%' );
			if ( $n > 0 ) {
				/* translators: 1: an answer, 2: number of past attempts. */
				$warnings[] = sprintf( _n( 'Removes “%1$s”, which %2$s past attempt chose: that answer keeps its grade (Regrade can give it full points).', 'Removes “%1$s”, which %2$s past attempts chose: those answers keep their grades (Regrade can give them full points).', $n, 'rooster-lms' ), QuestionText::plain( (string) ( $option['label'] ?? '' ) ), number_format_i18n( $n ) );
			}
		}
		$right     = static fn( array $options ): array => array_values( array_column( array_filter( $options, static fn( array $o ): bool => ! empty( $o['correct'] ) ), 'uuid' ) );
		$versioned = isset( $patch['points'] ) || isset( $patch['answers'] ) || ( isset( $patch['options'] ) && ( self::sorted( $old_ids ) !== self::sorted( $new_ids ) || self::sorted( $right( $old ) ) !== self::sorted( $right( $new ) ) ) );
		$recalc    = $versioned ? (int) Db::value( 'SELECT COUNT(DISTINCT attempt_id) FROM %i WHERE question_id = %d AND (flags & %d) = 0', Db::table( 'attempt_answers' ), $question_id, \RoosterLMS\Assessment\AttemptRepository::KEEPS_GRADE ) : 0;
		return array(
			'warnings' => $warnings,
			'recalc'   => $recalc,
		);
	}

	private static function sorted( array $values ): array {
		sort( $values, SORT_STRING );
		return $values;
	}

	public static function last(): ?array {
		$undo = get_option( self::UNDO_OPTION );
		if ( ! is_array( $undo ) || ! is_array( $undo['units'] ?? null ) || array() === $undo['units'] ) {
			return null;
		}
		return array(
			'user'    => (int) ( $undo['user'] ?? 0 ),
			'time'    => (int) ( $undo['time'] ?? 0 ),
			'changed' => (int) array_sum( array_map( static fn( array $u ): int => count( (array) ( $u['patched'] ?? array() ) ), $undo['units'] ) ),
			'added'   => (int) array_sum( array_map( static fn( array $u ): int => count( (array) ( $u['added'] ?? array() ) ), $undo['units'] ) ),
			'quizzes' => count( $undo['units'] ),
			'outcome' => is_array( $undo['outcome'] ?? null ) ? array_map( 'intval', $undo['outcome'] ) : array(),
		);
	}

	public static function undo( Actor $actor ): ?array {
		$undo = get_option( self::UNDO_OPTION );
		if ( ! is_array( $undo ) || ! is_array( $undo['units'] ?? null ) || array() === $undo['units'] ) {
			return null;
		}
		$out = array(
			'restored' => 0,
			'removed'  => 0,
			'kept'     => 0,
		);
		$ids = array();
		foreach ( $undo['units'] as $unit => $u ) {
			try {
				$store = QuestionStore::open( (int) $unit, $actor );
			} catch ( DomainError $e ) {
				unset( $e );
				$out['kept'] += count( (array) $u['patched'] ) + count( (array) $u['added'] );
				continue;
			}
			$now     = $store->questions();
			$restore = array();
			$remove  = array();
			foreach ( (array) $u['patched'] as $uuid => $rev ) {
				if ( isset( $now[ $uuid ], $u['before'][ $uuid ] ) && QuestionStore::rev( $now[ $uuid ] ) === $rev ) {
					$restore[ $uuid ] = $u['before'][ $uuid ];
				} else {
					++$out['kept'];
				}
			}
			foreach ( (array) $u['added'] as $uuid => $rev ) {
				if ( isset( $now[ $uuid ] ) && QuestionStore::rev( $now[ $uuid ] ) === $rev ) {
					$remove[] = (string) $uuid;
				} else {
					++$out['kept'];
				}
			}
			$store->revert( $restore, $remove, $actor );
			$out['restored'] += count( $restore );
			$out['removed']  += count( $remove );
			foreach ( array_keys( $restore ) as $uuid ) {
				$ids[] = (string) $uuid;
			}
		}
		delete_option( self::UNDO_OPTION );
		$back  = array() === $ids ? array() : array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE uuid IN (' . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ')', array_merge( array( Db::table( 'questions' ) ), $ids ) ) );
		$stale = array();
		foreach ( $back as $question_id ) {
			if ( null !== Db::value( 'SELECT 1 FROM %i aa JOIN %i q ON q.id = aa.question_id WHERE aa.question_id = %d AND aa.version_id <> q.version_id AND (aa.flags & %d) = 0 LIMIT 1', Db::table( 'attempt_answers' ), Db::table( 'questions' ), $question_id, \RoosterLMS\Assessment\AttemptRepository::KEEPS_GRADE ) ) {
				$stale[] = $question_id;
			}
		}
		self::realign( $stale, $actor );
		return $out;
	}

	private static function current( int $unit ): array {
		$out = array();
		foreach ( QuestionCatalogue::rows( array( $unit ) ) as $row ) {
			if ( (int) $row['id'] <= 0 || (int) $row['part'] > 0 || isset( $out[ (int) $row['id'] ] ) ) {
				continue;
			}
			$right = array();
			foreach ( array_values( $row['answers'] ) as $k => $answer ) {
				if ( ! empty( $answer['correct'] ) ) {
					$right[] = $k + 1;
				}
			}
			$out[ (int) $row['id'] ] = array(
				'uuid'        => (string) $row['uuid'],
				'type'        => (string) $row['type'],
				'category'    => (string) $row['category'],
				'question'    => (string) $row['question'],
				'answers'     => array_map( static fn( array $a ): string => (string) $a['text'], array_values( $row['answers'] ) ),
				'right'       => $right,
				'points'      => (float) $row['points'],
				'explanation' => (string) $row['explanation'],
			);
		}
		return $out;
	}

	public static function diff( array $row, array $cur ): array {
		$out = array();
		if ( self::norm( $row['question'] ) !== self::norm( $cur['question'] ) ) {
			$out[] = 'question';
		}
		if ( array_map( array( self::class, 'norm' ), $row['answers'] ) !== array_map( array( self::class, 'norm' ), $cur['answers'] ) ) {
			$out[] = 'answers';
		}
		if ( 'short' !== $cur['type'] && $row['right'] !== $cur['right'] ) {
			$out[] = 'right';
		}
		if ( null !== $row['points'] && abs( (float) $row['points'] - (float) $cur['points'] ) > 0.004 ) {
			$out[] = 'points';
		}
		if ( self::fold( $row['category'] ) !== self::fold( $cur['category'] ) ) {
			$out[] = 'category';
		}
		if ( self::norm( $row['explanation'] ) !== self::norm( $cur['explanation'] ) ) {
			$out[] = 'explanation';
		}
		return $out;
	}

	public static function patch( array $row, array $attrs, array $fields, array $cats ): array {
		$out = array();
		if ( in_array( 'question', $fields, true ) ) {
			$out['text'] = self::rich( $row['question'] );
		}
		if ( in_array( 'explanation', $fields, true ) ) {
			$out['explanation'] = '' === trim( $row['explanation'] ) ? '' : self::rich( $row['explanation'] );
		}
		if ( in_array( 'points', $fields, true ) && null !== $row['points'] ) {
			if ( $row['points'] < 0 || $row['points'] > 100 ) {
				throw new \InvalidArgumentException( esc_html__( 'Points go from 0 to 100.', 'rooster-lms' ) );
			}
			$out['points'] = round( (float) $row['points'], 2 );
		}
		if ( in_array( 'category', $fields, true ) ) {
			$name = self::fold( $row['category'] );
			if ( '' !== $name && ! isset( $cats[ $name ] ) ) {
				/* translators: %s: a category name. */
				throw new \InvalidArgumentException( esc_html( sprintf( __( 'No question category is named “%s”.', 'rooster-lms' ), $row['category'] ) ) );
			}
			$out['category'] = '' === $name ? 0 : $cats[ $name ];
		}
		if ( ! in_array( 'answers', $fields, true ) && ! in_array( 'right', $fields, true ) ) {
			return $out;
		}
		$answers = $row['answers'];
		if ( in_array( '', $answers, true ) ) {
			throw new \InvalidArgumentException( esc_html__( 'An answer column between two answers is empty.', 'rooster-lms' ) );
		}
		if ( 'short' === $row['type'] ) {
			if ( array() === $answers ) {
				throw new \InvalidArgumentException( esc_html__( 'A short answer question needs at least one accepted answer.', 'rooster-lms' ) );
			}
			$out['answers'] = $answers;
			return $out;
		}
		$right = $row['right'];
		$count = count( $answers );
		if ( $count < 2 || ( 'truefalse' === $row['type'] && 2 !== $count ) ) {
			throw new \InvalidArgumentException( 'truefalse' === $row['type'] ? esc_html__( 'A true/false question has exactly two answers.', 'rooster-lms' ) : esc_html__( 'A choice question needs at least two answers.', 'rooster-lms' ) );
		}
		if ( array() !== array_filter( $right, static fn( int $n ): bool => $n < 1 || $n > $count ) ) {
			throw new \InvalidArgumentException( esc_html__( 'A number in Right answers names no answer.', 'rooster-lms' ) );
		}
		if ( 'multiple' === $row['type'] ? array() === $right : 1 !== count( $right ) ) {
			throw new \InvalidArgumentException( 'multiple' === $row['type'] ? esc_html__( 'Name at least one right answer.', 'rooster-lms' ) : esc_html__( 'Name exactly one right answer.', 'rooster-lms' ) );
		}
		$old     = array_values( array_filter( (array) ( $attrs['options'] ?? array() ), 'is_array' ) );
		$pick    = self::match_options( $answers, $old );
		$options = array();
		foreach ( $answers as $k => $text ) {
			$option            = null !== $pick[ $k ] ? $old[ $pick[ $k ] ] : array( 'uuid' => wp_generate_uuid4() );
			$was               = (string) ( $option['label'] ?? '' );
			$option['label']   = self::norm( $text ) === self::norm( QuestionText::plain( $was ) ) && '' !== $was ? $was : esc_html( $text );
			$option['correct'] = in_array( $k + 1, $right, true );
			$options[]         = $option;
		}
		$out['options'] = $options;
		return $out;
	}

	public static function match_options( array $answers, array $old ): array {
		$plain = array_map( static fn( array $o ): string => self::norm( QuestionText::plain( (string) ( $o['label'] ?? '' ) ) ), $old );
		$pick  = array_fill( 0, count( $answers ), null );
		$used  = array();
		foreach ( $answers as $k => $text ) {
			foreach ( $plain as $i => $label ) {
				if ( ! isset( $used[ $i ] ) && '' !== $label && self::norm( $text ) === $label ) {
					$pick[ $k ] = $i;
					$used[ $i ] = true;
					break;
				}
			}
		}
		foreach ( $answers as $k => $text ) {
			if ( null !== $pick[ $k ] ) {
				continue;
			}
			$best = null;
			$top  = (float) self::SIMILAR;
			foreach ( $plain as $i => $label ) {
				if ( isset( $used[ $i ] ) ) {
					continue;
				}
				similar_text( Fold::fold( self::norm( $text ) ), Fold::fold( $label ), $pct );
				if ( $pct >= $top ) {
					$top  = $pct;
					$best = $i;
				}
			}
			if ( null !== $best ) {
				$pick[ $k ]    = $best;
				$used[ $best ] = true;
			}
		}
		return $pick;
	}

	private static function categories(): array {
		$out = array();
		foreach ( Services::question_categories()->all( true ) as $id => $cat ) {
			$name = self::fold( (string) $cat['name'] );
			if ( '' !== $name && ( ! isset( $out[ $name ] ) || 1 === (int) ( $cat['state'] ?? 0 ) ) ) {
				$out[ $name ] = (int) $id;
			}
		}
		return $out;
	}

	private static function refusal( array $row, string $reason ): array {
		return array(
			'sheet'    => $row['sheet'],
			'line'     => $row['line'],
			'id'       => $row['id'],
			'question' => $row['question'],
			'reason'   => $reason,
		);
	}

	private static function rich( string $text ): string {
		return wpautop( esc_html( trim( $text ) ) );
	}

	private static function text( $cell ): string {
		if ( null === $cell ) {
			return '';
		}
		if ( is_float( $cell ) && floor( $cell ) === $cell ) {
			return (string) (int) $cell;
		}
		return trim( (string) $cell );
	}

	private static function int( $cell ): int {
		return is_numeric( $cell ) ? max( 0, (int) round( (float) $cell ) ) : 0;
	}

	private static function numbers( $cell ): array {
		preg_match_all( '/\d+/', self::text( $cell ), $m );
		$out = array_values( array_unique( array_map( 'intval', $m[0] ) ) );
		sort( $out );
		return $out;
	}

	public static function norm( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	private static function fold( string $text ): string {
		return Fold::fold( self::norm( $text ) );
	}
}
