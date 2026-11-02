<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunHandler;
use RoosterLMS\Jobs\RunStatus;

defined( 'ABSPATH' ) || exit;

final class SnapshotBackfillHandler implements RunHandler {

	public const INLINE = 2000;

	private const BATCH = 50;

	public function kind(): string {
		return 'snapshots';
	}

	public static function start(): int {
		$count = (int) Db::value( "SELECT COUNT(*) FROM %i v LEFT JOIN %i s ON s.version_id = v.id AND s.lang = '' WHERE s.version_id IS NULL /* outside-tx */", Db::table( 'question_versions' ), Db::table( 'question_snapshots' ) );
		if ( 0 === $count ) {
			return 0;
		}
		if ( $count <= self::INLINE ) {
			$after = 0;
			do {
				$units = self::units( $after );
				$full  = count( $units ) === self::BATCH;
				foreach ( $units as $unit_id ) {
					self::backfill_unit( $unit_id );
					$after = $unit_id;
				}
			} while ( $full );
			Services::reset();
			return 0;
		}
		$run = Services::runs()->create( 'snapshots', array(), Actor::system() );
		Services::runs()->enqueue( $run->id );
		return $run->id;
	}

	public function batch( Run $run, array $cursor, float $deadline ): ?array {
		$after = (int) ( $cursor['after'] ?? 0 );
		$units = self::units( $after );
		if ( array() === $units ) {
			return null;
		}
		$last = $after;
		foreach ( $units as $unit_id ) {
			if ( microtime( true ) >= $deadline && $last > $after ) {
				break;
			}
			self::backfill_unit( $unit_id );
			$last = $unit_id;
		}
		Services::runs()->add_totals( $run->id, array( 'units' => count( array_filter( $units, static fn( int $u ): bool => $u <= $last ) ) ) );
		return count( $units ) < self::BATCH && $last === $units[ count( $units ) - 1 ] ? null : array( 'after' => $last );
	}

	public function finish( Run $run, RunStatus $status ): void {
		unset( $run, $status );
		Services::snapshots()->forget();
	}

	private static function units( int $after ): array {
		return array_map( 'intval', Db::col( 'SELECT DISTINCT unit_id FROM %i WHERE unit_id > %d ORDER BY unit_id LIMIT %d /* outside-tx */', Db::table( 'questions' ), $after, self::BATCH ) );
	}

	public static function backfill_unit( int $unit_id ): void {
		global $wpdb;
		$unit = Db::row( 'SELECT id, home_post_id, quiz_mode FROM %i WHERE id = %d /* outside-tx */', Db::table( 'units' ), $unit_id );
		if ( null === $unit ) {
			return;
		}
		$home   = (int) $unit['home_post_id'];
		$parser = Services::question_parser();
		$parser->forget( $home );
		$blocks = array();
		$texts  = array();
		if ( $home > 0 ) {
			$content = (string) get_post_field( 'post_content', $home, 'raw' );
			foreach ( $parser->parse( $content, QuizMode::SURVEY->value === (int) $unit['quiz_mode'] )['blocks'] as $block ) {
				$blocks[ $block->uuid ] = $block;
			}
			$texts = $parser->texts( $home );
		}
		Transaction::run(
			static function () use ( $unit_id, $blocks, $texts ): void {
				global $wpdb;
				$now = Transaction::now();
				Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'units' ), $unit_id );
				$questions = Db::rows( 'SELECT id, uuid, version_id, state FROM %i WHERE unit_id = %d ORDER BY id FOR UPDATE', Db::table( 'questions' ), $unit_id );
				if ( array() === $questions ) {
					return;
				}
				$ids      = array_map( static fn( array $q ): int => (int) $q['id'], $questions );
				$versions = array();
				foreach ( Db::rows( 'SELECT id, question_id, version_no, points, answer_key, key_hash, changes FROM %i WHERE question_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY question_id, version_no FOR UPDATE', array_merge( array( Db::table( 'question_versions' ) ), $ids ) ) as $row ) {
					$versions[ (int) $row['question_id'] ][] = $row;
				}
				$have = array();
				foreach ( Db::col( "SELECT s.version_id FROM %i s JOIN %i v ON v.id = s.version_id WHERE s.lang = '' AND v.question_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') FOR UPDATE', array_merge( array( Db::table( 'question_snapshots' ), Db::table( 'question_versions' ) ), $ids ) ) as $id ) {
					$have[ (int) $id ] = true;
				}
				$options = array();
				foreach ( Db::rows( 'SELECT question_id, uuid, label, side FROM %i WHERE question_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY question_id, position, id FOR UPDATE', array_merge( array( Db::table( 'question_options' ) ), $ids ) ) as $row ) {
					$options[ (int) $row['question_id'] ][] = $row;
				}
				$values = array();
				foreach ( $questions as $q ) {
					$question = (int) $q['id'];
					$uuid     = (string) $q['uuid'];
					$previous = null;
					foreach ( $versions[ $question ] ?? array() as $v ) {
						$id  = (int) $v['id'];
						$key = QuestionKey::from_json( (string) $v['answer_key'] );
						if ( isset( $have[ $id ] ) ) {
							$previous = $v;
							continue;
						}
						$current = (int) $q['version_id'] === $id;
						$block   = $blocks[ $uuid ] ?? null;
						if ( $current && 1 === (int) $q['state'] && null !== $block && ( $block->key->hash( $block->points ) === (string) $v['key_hash'] || $block->version_hash() === (string) $v['key_hash'] ) ) {
							$display = $block->display();
							$exact   = 1;
							$frozen  = null;
							Db::query( 'UPDATE %i SET key_hash = %s WHERE id = %d', Db::table( 'question_versions' ), $block->version_hash(), $id );
						} else {
							$display = self::rebuilt( $key, (float) $v['points'], $options[ $question ] ?? array(), $texts[ $uuid ] ?? null );
							$exact   = 0;
							$frozen  = $current && 1 === (int) $q['state'] ? null : $now;
						}
						if ( null !== $previous ) {
							$prev_key = QuestionKey::from_json( (string) $previous['answer_key'] );
							$changes  = VersionChange::between( $prev_key, (float) $previous['points'], $display, $key, (float) $v['points'], $display, 0 );
							if ( $changes !== (int) $v['changes'] ) {
								Db::query( 'UPDATE %i SET changes = %d WHERE id = %d', Db::table( 'question_versions' ), $changes, $id );
							}
						}
						$values[] = null === $frozen
							? SqlPart::of( "(%d, '', %s, %s, %d, 0, NULL, %s)", $id, $display->to_json(), $display->hash(), $exact, $now )
							: SqlPart::of( "(%d, '', %s, %s, %d, 0, %s, %s)", $id, $display->to_json(), $display->hash(), $exact, $frozen, $now );
						$previous = $v;
					}
				}
				if ( array() !== $values ) {
					Db::query(
						SqlPart::of( 'INSERT IGNORE INTO %i (version_id, lang, display, display_hash, exact, reworded, frozen_at, updated_at) VALUES ', Db::table( 'question_snapshots' ) )->add( SqlPart::join( ', ', $values ) )
					);
				}
			}
		);
		Services::quiz_repo()->forget( $unit_id );
		Services::snapshots()->forget();
	}

	public static function rebuilt( QuestionKey $key, float $points, array $options, ?array $texts ): QuestionDisplay {
		$labels = array();
		foreach ( $options as $row ) {
			$labels[ (int) $row['side'] . ':' . (string) $row['uuid'] ] = (string) $row['label'];
		}
		$list = array();
		$add  = static function ( string $uuid, int $side ) use ( &$list, $labels ): void {
			$list[] = array(
				'uuid'  => $uuid,
				'label' => $labels[ $side . ':' . $uuid ] ?? '',
				'side'  => $side,
			);
		};
		switch ( $key->type ) {
			case QuestionType::ORDER:
				foreach ( $key->order as $uuid ) {
					$add( (string) $uuid, 0 );
				}
				break;
			case QuestionType::MATCH:
				foreach ( array_keys( $key->pairs ) as $left ) {
					$add( (string) $left, 0 );
				}
				foreach ( array_unique( array_map( 'strval', $key->pairs ) ) as $right ) {
					$add( $right, 1 );
				}
				break;
			case QuestionType::SINGLE:
			case QuestionType::MULTIPLE:
			case QuestionType::TRUE_FALSE:
				foreach ( $options as $row ) {
					if ( 0 === (int) $row['side'] ) {
						$add( (string) $row['uuid'], 0 );
					}
				}
				break;
			case QuestionType::HOTSPOT:
				foreach ( Zones::list( $key->zones ) as $zone ) {
					$add( $zone['uuid'], 0 );
				}
				break;
			case QuestionType::LABEL:
				foreach ( array_keys( $key->pairs ) as $zone ) {
					$add( (string) $zone, 0 );
				}
				foreach ( array_unique( array_map( 'strval', $key->pairs ) ) as $label ) {
					$add( $label, 1 );
				}
				break;
			default:
				break;
		}
		return new QuestionDisplay(
			$key->type,
			$points,
			(string) ( $texts['text'] ?? '' ),
			(string) ( $texts['explanation'] ?? '' ),
			$list,
			array_map( static fn( array $gap ): string => (string) $gap['uuid'], $key->gaps ),
			false
		);
	}
}
