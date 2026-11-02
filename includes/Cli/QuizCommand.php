<?php

namespace RoosterLMS\Cli;

use RoosterLMS\Assessment\Normaliser;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class QuizCommand {

	private const PAGE = 200;

	public function __construct( private readonly Output $out = new WpCliOutput() ) {}

	/**
	 * Fails (exit 1) when two different accepted answers or option labels of one question fold to the same text.
	 *
	 * ## OPTIONS
	 *
	 * [--quiz=<unit>]
	 * : One quiz (its unit ID); default every quiz.
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp rooster-lms quizzes check-fold
	 *     wp rooster-lms quizzes check-fold --quiz=42 --format=json
	 *
	 * @subcommand check-fold
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function check_fold( array $args, array $assoc_args ): void {
		unset( $args );
		$quiz = absint( $assoc_args['quiz'] ?? 0 );
		if ( $quiz > 0 ) {
			$unit = Services::unit_repo()->get_many( array( $quiz ) )[ $quiz ] ?? null;
			if ( null === $unit || UnitType::QUIZ !== $unit->type ) {
				$this->out->error( 'rooster_lms_not_found: no quiz ' . $quiz );
			}
		}
		$result = self::collisions( $quiz );
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			$this->out->line( (string) wp_json_encode( $result ) );
		} elseif ( array() !== $result['rows'] ) {
			$this->out->rows( $result['rows'], array( 'quiz', 'question', 'list', 'collisions' ), 'table' );
		}
		if ( array() !== $result['rows'] ) {
			$this->out->warning( sprintf( '%1$d lists of %2$d checked questions fold two different answers together.', count( $result['rows'] ), $result['questions'] ) );
			$this->out->halt( 1 );
		}
		$this->out->success( sprintf( 'No collisions in %1$d quizzes, %2$d questions.', $result['quizzes'], $result['questions'] ) );
	}

	public static function collisions( int $unit_id = 0 ): array {
		$out   = array(
			'quizzes'   => 0,
			'questions' => 0,
			'rows'      => array(),
		);
		$after = 0;
		do {
			$units = $unit_id > 0 ? array( $unit_id ) : array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE unit_type = %d AND id > %d ORDER BY id LIMIT %d', Db::table( 'units' ), UnitType::QUIZ->value, $after, self::PAGE ) );
			if ( array() === $units ) {
				break;
			}
			$after        = (int) end( $units );
			$homes        = Services::unit_repo()->get_many( $units );
			$translations = self::translations( $units, $homes );
			foreach ( $units as $unit ) {
				++$out['quizzes'];
				$questions = Services::quiz_repo()->questions( $unit, true );
				$versions  = Services::quiz_repo()->versions( array_map( static fn( array $q ): int => (int) $q['version_id'], $questions ) );
				$home      = (int) ( $homes[ $unit ]->home_post_id ?? 0 );
				$texts     = $home > 0 ? Services::question_parser()->texts( $home ) : array();
				$translated = array();
				foreach ( $translations[ $unit ] ?? array() as $post_id => $lang ) {
					$translated[ $lang ] = Services::question_parser()->texts( $post_id );
				}
				foreach ( $questions as $q ) {
					$version = $versions[ (int) $q['version_id'] ] ?? null;
					if ( null === $version ) {
						continue;
					}
					++$out['questions'];
					$key   = $version['key'];
					$lists = array();
					if ( QuestionType::SHORT === $key->type ) {
						$lists['answers'] = $key->answers;
					}
					foreach ( array_values( $key->gaps ) as $i => $gap ) {
						$lists[ 'gap ' . ( $i + 1 ) ] = (array) $gap['answers'];
					}
					$text = $texts[ (string) $q['uuid'] ] ?? null;
					if ( null !== $text && ( $key->type->uses_options() || QuestionType::MATCH === $key->type ) ) {
						$lists['options'] = array_map( array( self::class, 'plain' ), array_values( $text['options'] ) );
					}
					if ( null !== $text && QuestionType::MATCH === $key->type ) {
						$lists['targets'] = array_map( array( self::class, 'plain' ), array_values( $text['targets'] ) );
					}
					foreach ( $translated as $lang => $other ) {
						$t = $other[ (string) $q['uuid'] ] ?? null;
						if ( null !== $t && ( $key->type->uses_options() || QuestionType::MATCH === $key->type ) ) {
							$lists[ 'options (' . $lang . ')' ] = array_map( array( self::class, 'plain' ), array_values( $t['options'] ) );
						}
						if ( null !== $t && QuestionType::MATCH === $key->type ) {
							$lists[ 'targets (' . $lang . ')' ] = array_map( array( self::class, 'plain' ), array_values( $t['targets'] ) );
						}
					}
					foreach ( $lists as $name => $list ) {
						$pairs = Normaliser::collisions( $list, $key->fold );
						if ( array() !== $pairs ) {
							$out['rows'][] = array(
								'quiz'       => $unit,
								'question'   => (int) $q['id'],
								'list'       => (string) $name,
								'collisions' => count( $pairs ),
							);
						}
					}
				}
				Services::quiz_repo()->forget( $unit );
			}
			Services::question_parser()->forget();
		} while ( 0 === $unit_id );
		return $out;
	}

	private static function translations( array $units, array $homes ): array {
		global $wpdb;
		$out  = array();
		$rows = Db::rows( 'SELECT op.object_id, op.post_id, op.lang FROM %i op JOIN %i p ON p.ID = op.post_id WHERE op.object_type = %d AND p.post_status <> %s AND op.object_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ') ORDER BY op.object_id, op.lang', array_merge( array( Db::table( 'object_posts' ), $wpdb->posts, ObjectType::UNIT->value, 'trash' ), $units ) );
		foreach ( $rows as $row ) {
			$unit = (int) $row['object_id'];
			$post = (int) $row['post_id'];
			if ( (int) ( $homes[ $unit ]->home_post_id ?? 0 ) !== $post ) {
				$out[ $unit ][ $post ] = (string) $row['lang'];
			}
		}
		$posts = array_merge( array(), ...array_map( 'array_keys', array_values( $out ) ) );
		if ( array() !== $posts ) {
			_prime_post_caches( $posts, false, false );
		}
		return $out;
	}

	public static function plain( $label ): string {
		return trim( html_entity_decode( wp_strip_all_tags( is_string( $label ) ? $label : '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
