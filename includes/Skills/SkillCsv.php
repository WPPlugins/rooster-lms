<?php

namespace RoosterLMS\Skills;

use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Spreadsheet\CsvReader;
use RoosterLMS\Spreadsheet\CsvWriter;

defined( 'ABSPATH' ) || exit;

final class SkillCsv {

	public const COLUMNS = array( 'uuid', 'parent_uuid', 'slug', 'name', 'code', 'framework', 'level_label', 'default_time_sec', 'mastery_theta', 'prereq_uuids' );

	public const MAX_ROWS = 2000;

	public function rows(): array {
		$repo    = Services::skill_repo();
		$all     = $repo->all();
		$prereqs = $repo->prereqs();
		$out     = array();
		foreach ( $repo->tree() as $entry ) {
			$skill = $entry['skill'];
			$out[] = array(
				$skill->uuid,
				isset( $all[ $skill->parent_id ] ) ? $all[ $skill->parent_id ]->uuid : '',
				$skill->slug,
				$skill->name,
				$skill->code,
				$skill->framework,
				$skill->level_label,
				$skill->default_time_sec ?? '',
				$skill->mastery_theta ?? '',
				implode( ';', array_values( array_filter( array_map( static fn( int $id ): string => isset( $all[ $id ] ) ? $all[ $id ]->uuid : '', $prereqs[ $skill->id ] ?? array() ) ) ) ),
			);
		}
		return $out;
	}

	public function write( $out ): void {
		$writer = new CsvWriter( $out, self::COLUMNS );
		foreach ( $this->rows() as $row ) {
			$writer->add_row( $row );
		}
	}

	public function to_string(): string {
		$stream = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- an in-memory stream.
		if ( false === $stream ) {
			return '';
		}
		$this->write( $stream );
		rewind( $stream );
		$csv = (string) stream_get_contents( $stream );
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the in-memory stream.
		return $csv;
	}

	public static function filename(): string {
		return 'skills-' . wp_date( 'Y-m-d' ) . '.csv';
	}

	public function import( string $path, Actor $actor ): array {
		SkillService::authorize( $actor );
		$header  = null;
		$records = array();
		foreach ( CsvReader::open( $path, self::MAX_ROWS )->rows() as $line => $cells ) {
			if ( null === $header ) {
				$header = array();
				foreach ( $cells as $i => $cell ) {
					$key = strtolower( trim( (string) $cell ) );
					if ( in_array( $key, self::COLUMNS, true ) && ! isset( $header[ $key ] ) ) {
						$header[ $key ] = $i;
					}
				}
				if ( ! isset( $header['name'] ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'header' ) );
				}
				continue;
			}
			$record = array( 'line' => (int) $line );
			foreach ( $header as $key => $i ) {
				$record[ $key ] = self::cell( $cells[ $i ] ?? null );
			}
			$records[] = $record;
		}
		return $this->apply( $records, null !== $header && isset( $header['prereq_uuids'] ), $actor );
	}

	private function apply( array $records, bool $with_prereqs, Actor $actor ): array {
		$repo    = Services::skill_repo();
		$service = Services::skills();
		$counts  = array(
			'created'   => 0,
			'updated'   => 0,
			'unchanged' => 0,
		);
		$errors  = array();
		$bad     = static function ( int $line, string $reason, string $message ) use ( &$errors ): void {
			$errors[] = array(
				'line'    => $line,
				'reason'  => $reason,
				'message' => $message,
			);
		};
		$pending = array();
		$in_file = array();
		foreach ( $records as $record ) {
			$uuid = strtolower( (string) ( $record['uuid'] ?? '' ) );
			if ( '' !== $uuid && ! wp_is_uuid( $uuid ) ) {
				$bad( $record['line'], 'uuid', __( 'The uuid is not a valid UUID.', 'rooster-lms' ) );
				continue;
			}
			if ( '' !== $uuid && isset( $in_file[ $uuid ] ) ) {
				$bad( $record['line'], 'duplicate', __( 'The uuid is on an earlier row of the file too.', 'rooster-lms' ) );
				continue;
			}
			if ( '' !== $uuid ) {
				$in_file[ $uuid ] = true;
			}
			$record['uuid'] = $uuid;
			$pending[]      = $record;
		}
		$done   = array();
		$failed = array();
		$ids    = array();
		while ( array() !== $pending ) {
			$next     = array();
			$progress = false;
			foreach ( $pending as $record ) {
				$parent_uuid = strtolower( (string) ( $record['parent_uuid'] ?? '' ) );
				$parent      = 0;
				if ( '' !== $parent_uuid ) {
					if ( isset( $done[ $parent_uuid ] ) ) {
						$parent = $done[ $parent_uuid ];
					} elseif ( isset( $in_file[ $parent_uuid ] ) && ! isset( $failed[ $parent_uuid ] ) ) {
						$next[] = $record;
						continue;
					} else {
						$on_site = isset( $in_file[ $parent_uuid ] ) ? null : $repo->by_uuid( $parent_uuid );
						if ( null === $on_site ) {
							$bad( $record['line'], 'parent', __( 'The parent_uuid is neither a skill of the site nor a row of the file that could be imported.', 'rooster-lms' ) );
							if ( '' !== $record['uuid'] ) {
								$failed[ $record['uuid'] ] = true;
							}
							$progress = true;
							continue;
						}
						$parent = $on_site->id;
					}
				}
				$progress = true;
				try {
					list( $id, $what ) = $this->write_row( $record, $parent, $actor );
					++$counts[ $what ];
					$ids[ $record['line'] ] = $id;
					if ( '' !== $record['uuid'] ) {
						$done[ $record['uuid'] ] = $id;
					}
				} catch ( DomainError $e ) {
					$bad( $record['line'], is_string( $e->data['reason'] ?? null ) ? (string) $e->data['reason'] : $e->error->value, $e->getMessage() );
					if ( '' !== $record['uuid'] ) {
						$failed[ $record['uuid'] ] = true;
					}
				} catch ( DbError $e ) {
					$bad( $record['line'], ErrorCode::DB->value, ErrorCode::DB->message() );
					if ( '' !== $record['uuid'] ) {
						$failed[ $record['uuid'] ] = true;
					}
				}
			}
			if ( ! $progress ) {
				foreach ( $next as $record ) {
					$bad( $record['line'], 'parent', __( 'The row cannot be placed: its parents form a cycle in the file.', 'rooster-lms' ) );
				}
				break;
			}
			$pending = $next;
		}
		if ( $with_prereqs ) {
			foreach ( $records as $record ) {
				if ( ! isset( $ids[ $record['line'] ] ) ) {
					continue;
				}
				$want = array();
				$list = preg_split( '/[\s;,|]+/', strtolower( (string) ( $record['prereq_uuids'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY );
				foreach ( is_array( $list ) ? $list : array() as $uuid ) {
					$prereq = $done[ $uuid ] ?? $repo->by_uuid( $uuid )?->id;
					if ( null === $prereq ) {
						$bad( $record['line'], 'prereq', __( 'A prerequisite uuid is not a skill of the site or the file.', 'rooster-lms' ) );
						continue 2;
					}
					$want[] = (int) $prereq;
				}
				try {
					$service->set_prereqs( $ids[ $record['line'] ], $want, $actor );
				} catch ( DomainError $e ) {
					$bad( $record['line'], is_string( $e->data['reason'] ?? null ) ? (string) $e->data['reason'] : $e->error->value, $e->getMessage() );
				}
			}
		}
		usort( $errors, static fn( array $a, array $b ): int => $a['line'] <=> $b['line'] );
		return $counts + array( 'errors' => $errors );
	}

	private function write_row( array $record, int $parent_id, Actor $actor ): array {
		$service = Services::skills();
		$fields  = array();
		foreach ( array( 'name', 'code', 'framework', 'level_label', 'default_time_sec', 'mastery_theta' ) as $key ) {
			if ( array_key_exists( $key, $record ) ) {
				$fields[ $key ] = $record[ $key ];
			}
		}
		$existing = '' !== $record['uuid'] ? Services::skill_repo()->by_uuid( $record['uuid'] ) : null;
		if ( null === $existing ) {
			$skill = $service->create(
				$fields + array(
					'uuid'      => $record['uuid'],
					'slug'      => (string) ( $record['slug'] ?? '' ),
					'parent_id' => $parent_id,
				),
				$actor
			);
			return array( $skill->id, 'created' );
		}
		if ( '' !== (string) ( $record['slug'] ?? '' ) ) {
			$fields['slug'] = (string) $record['slug'];
		}
		$before = $existing->to_array();
		$skill  = $service->update( $existing->id, $fields, $actor );
		if ( $skill->parent_id !== $parent_id ) {
			$skill = $service->move( $skill->id, $parent_id, 0, $actor );
		}
		$after = $skill->to_array();
		unset( $before['position'], $after['position'] );
		return array( $skill->id, $before === $after ? 'unchanged' : 'updated' );
	}

	private static function cell( $cell ): string {
		$text = null === $cell ? '' : trim( (string) $cell );
		if ( strlen( $text ) > 1 && "'" === $text[0] && in_array( $text[1], array( '=', '+', '-', '@' ), true ) ) {
			$text = substr( $text, 1 );
		}
		return $text;
	}
}
