<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Activities\ActivityResult;
use RoosterLMS\Activities\Recorded;
use RoosterLMS\Activities\ResultRepository;
use RoosterLMS\Activities\Results as ActivityResults;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Progress\CompletedBy;

defined( 'ABSPATH' ) || exit;

final class Results implements ResultRepository {

	public const PROVIDER = 'h5p';

	public const ACTION = 'rooster_lms_h5p_fact';

	public static function record_fact( int $user_id, int $unit_id, int $item_id, int $cycle, int $content, string $mode, array $fact, Actor $actor ): array {
		$fact = Facts::normalise( $fact );
		if ( $fact['content_id'] !== $content ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason' => 'fact',
					'field'  => 'content_id',
				)
			);
		}
		$out = array(
			'id'        => $fact['id'],
			'ok'        => true,
			'stored'    => false,
			'recorded'  => false,
			'completed' => false,
			'duplicate' => false,
			'score'     => null,
		);
		if ( '' !== $fact['sub_content_id'] ) {
			do_action( 'rooster_lms_h5p_fact', $fact, $user_id, $unit_id, $item_id, $cycle, $mode );
			return $out;
		}
		if ( 'block' === $mode ) {
			if ( $fact['completion'] ) {
				Services::progress()->complete_item( $user_id, $item_id, $actor, CompletedBy::CONTENT );
				$out['completed'] = true;
				$out['recorded']  = true;
			}
			do_action( 'rooster_lms_h5p_fact', $fact, $user_id, $unit_id, $item_id, $cycle, $mode );
			return $out;
		}
		$row = self::content( $content );
		if ( null === $row ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'reason' => 'content' ) );
		}
		$result           = Facts::to_result( $fact, $user_id, $item_id, $cycle, $row );
		$recorded         = ActivityResults::record( $result, $actor );
		$out['stored']    = ! $recorded->duplicate;
		$out['recorded']  = $recorded->recorded;
		$out['completed'] = $recorded->completed;
		$out['duplicate'] = $recorded->duplicate;
		$out['score']     = $recorded->score_percent;
		if ( ! $recorded->duplicate ) {
			do_action( 'rooster_lms_h5p_fact', $fact, $user_id, $unit_id, $item_id, $cycle, $mode );
		}
		return $out;
	}

	public static function content( int $content_id ): ?array {
		$row = Db::row( 'SELECT c.id, c.title, c.params_hash, l.name, l.major_version, l.minor_version, l.patch_version FROM %i c JOIN %i l ON l.id = c.library_id WHERE c.id = %d', Db::table( 'h5p_contents' ), Db::table( 'h5p_libraries' ), $content_id );
		if ( null === $row ) {
			return null;
		}
		return array(
			'id'              => (int) $row['id'],
			'title'           => (string) $row['title'],
			'library'         => $row['name'] . ' ' . (int) $row['major_version'] . '.' . (int) $row['minor_version'],
			'library_name'    => (string) $row['name'],
			'library_version' => (int) $row['major_version'] . '.' . (int) $row['minor_version'] . '.' . (int) $row['patch_version'],
			'params_hash'     => (string) $row['params_hash'],
		);
	}

	public function exists( ActivityResult $result ): bool {
		return null !== Db::value( 'SELECT id FROM %i WHERE statement_id = %s', Db::table( 'h5p_results' ), $result->external_id );
	}

	public function attempt_count( ActivityResult $result ): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND unit_id = %d AND cycle = %d AND (score IS NOT NULL OR completed = 1)', Db::table( 'h5p_results' ), $result->user_id, self::unit_of( $result->item_id ), $result->cycle );
	}

	public function insert( ActivityResult $result, int $attempt_no ): int {
		$fact    = (array) ( $result->payload['fact'] ?? array() );
		$library = explode( ' ', (string) ( $result->payload['library'] ?? '' ), 2 );
		$row = '' !== (string) ( $result->payload['library_version'] ?? '' ) ? array( 'library_version' => (string) $result->payload['library_version'] ) : self::content( (int) ( $fact['content_id'] ?? 0 ) );
		Db::query(

				'INSERT INTO %i (user_id, unit_id, cycle, content_id, params_hash, library_name, library_version, attempt_no, score, max_score, scaled, completed, success, duration_sec, started_at, finished_at, statement_id, payload) VALUES (%d, %d, %d, %d, %s, %s, %s, %d, %s, %s, %s, %d, %s, %d, NULL, %s, %s, %s)',
				Db::table( 'h5p_results' ),
				$result->user_id,
				self::unit_of( $result->item_id ),
				$result->cycle,
				(int) ( $fact['content_id'] ?? 0 ),
				(string) ( $result->payload['params_hash'] ?? '' ),
				(string) ( $library[0] ?? '' ),
				(string) ( $row['library_version'] ?? ( $library[1] ?? '' ) ),
				$attempt_no,
				null === $result->score_raw ? null : (string) $result->score_raw,
				null === $result->score_max ? null : (string) $result->score_max,
				null === $result->score_scaled ? null : (string) $result->score_scaled,
				$result->completed ? 1 : 0,
				null === $result->success ? null : ( $result->success ? '1' : '0' ),
				$result->duration_sec,
				Transaction::now(),
				$result->external_id,
				$result->payload_json()

		);
		return Db::insert_id();
	}

	public function percents( ActivityResult $result ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT score, max_score, scaled FROM %i WHERE user_id = %d AND unit_id = %d AND cycle = %d ORDER BY attempt_no, id', Db::table( 'h5p_results' ), $result->user_id, self::unit_of( $result->item_id ), $result->cycle ) as $row ) {
			if ( null !== $row['scaled'] ) {
				$out[] = round( (float) $row['scaled'] * 100, 2 );
			} elseif ( null !== $row['score'] && null !== $row['max_score'] && (float) $row['max_score'] > 0 ) {
				$out[] = round( (float) $row['score'] / (float) $row['max_score'] * 100, 2 );
			} else {
				$out[] = null;
			}
		}
		return $out;
	}

	private static function unit_of( int $item_id ): int {
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		return null === $item ? 0 : (int) $item->unit_id;
	}

	public static function is_h5p_unit( int $unit_id ): bool {
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		return null !== $unit && UnitType::H5P === $unit->type;
	}
}
