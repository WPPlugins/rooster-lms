<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Content\ItemRules;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnlockRule;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;
use RoosterLMS\Import\Tutor\Video;
use RoosterLMS\Materials\MaterialRelease;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;

defined( 'ABSPATH' ) || exit;

final class LessonsStep extends TutorStep {

	public function key(): string {
		return 'lessons';
	}

	protected function source_type(): string {
		return 'lesson';
	}

	protected function object_type(): ImportObject {
		return ImportObject::LESSON_FIELDS;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$groups = array();
		foreach ( Reader::unit_groups( $c->options ) as $home => $row ) {
			if ( 'lesson' === $row['kind'] && $home > self::after_id( $after ) ) {
				$groups[ $home ] = $row['group'];
			}
			if ( count( $groups ) >= $limit ) {
				break;
			}
		}
		if ( array() === $groups ) {
			return array();
		}
		$ids = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$meta   = RawReader::post_meta( $ids, array( Schema::M_VIDEO, Schema::M_IS_PREVIEW, Schema::M_ATTACHMENTS ) );
		$author = array();
		global $wpdb;
		foreach ( Db::rows( 'SELECT ID, post_author FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $ids ) ) as $row ) {
			$author[ (int) $row['ID'] ] = (int) $row['post_author'];
		}
		$out = array();
		foreach ( $groups as $home => $group ) {
			$preview = false;
			$files   = array();
			foreach ( $group->ids() as $id ) {
				$preview = $preview || RawReader::flag( $meta[ $id ][ Schema::M_IS_PREVIEW ] ?? '' );
			}
			$raw = $meta[ $home ][ Schema::M_ATTACHMENTS ] ?? array();
			foreach ( is_array( $raw ) ? $raw : ( is_numeric( $raw ) ? array( $raw ) : array() ) as $attachment ) {
				if ( RawReader::int( $attachment ) > 0 ) {
					$files[] = RawReader::int( $attachment );
				}
			}
			$out[ $home ] = array(
				'video'   => Video::media( $meta[ $home ][ Schema::M_VIDEO ] ?? null ),
				'preview' => $preview,
				'files'   => array_values( array_unique( $files ) ),
				'author'  => $author[ $home ] ?? 0,
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		unset( $entry );
		$unit = (int) ( Reader::objects( ObjectType::UNIT, array( (int) $key ) )[ (int) $key ] ?? 0 );
		if ( $unit <= 0 ) {
			$this->finding( $c, 'lesson_not_imported', ImportObject::POST, (int) $key );
			return null;
		}
		if ( null !== $data['video'] ) {
			try {
				$media = Services::media()->set( MediaOwner::UNIT, $unit, MediaRole::PRIMARY, (array) $data['video'], $c->actor, max( 0, (int) $data['author'] ) );
				$this->put( $c, 'lesson_media', $key, ImportObject::MEDIA, $media->id, self::checksum( $data['video'] ) );
				if ( isset( $data['video']['duration_sec'] ) ) {
					Services::media()->update_lesson( $unit, array( 'duration_sec' => (int) $data['video']['duration_sec'] ), $c->actor );
				}
			} catch ( DomainError $e ) {
				$this->finding( $c, 'lesson_video_refused', ImportObject::UNIT, $unit, array( 'reason' => is_string( $e->data['reason'] ?? null ) ? $e->data['reason'] : $e->error->value ) );
			}
		}
		if ( $data['preview'] ) {
			foreach ( Db::rows( 'SELECT id, is_preview FROM %i WHERE unit_id = %d AND state = 1', Db::table( 'items' ), $unit ) as $row ) {
				if ( 1 !== (int) $row['is_preview'] ) {
					$this->put( $c, 'preview', (string) $row['id'], ImportObject::ITEM_PREVIEW, (int) $row['id'], '', LedgerMode::ADOPTED, array( 'is_preview' => (int) $row['is_preview'] ) );
					Services::curriculum()->set_item_flags( (int) $row['id'], null, true, $c->actor );
				}
			}
		}
		$have = array_map( static fn( $m ): int => (int) $m->attachment_id, Services::materials()->for_unit( $unit ) );
		foreach ( (array) $data['files'] as $attachment ) {
			if ( 'attachment' !== get_post_type( $attachment ) ) {
				$this->finding( $c, 'lesson_file_missing', ImportObject::UNIT, $unit, array( 'attachment' => $attachment ) );
				continue;
			}
			if ( in_array( (int) $attachment, $have, true ) ) {
				continue;
			}
			if ( ! \RoosterLMS\Content\AttachmentAccess::can_use( max( 0, (int) $data['author'] ), (int) $attachment, true ) ) {
				$this->finding( $c, 'lesson_file_refused', ImportObject::UNIT, $unit, array( 'attachment' => $attachment ) );
				continue;
			}
			$material = Services::materials()->add( $unit, (int) $attachment, '', '', MaterialRelease::BEFORE, $c->actor );
			$this->put( $c, 'material', $unit . ':' . $attachment, ImportObject::MATERIAL, $material->id );
		}
		return new LmsWrite( ImportObject::LESSON_FIELDS, $unit );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run ) {
			return null;
		}
		$after = (int) ( $cursor['after'] ?? 0 );
		foreach ( Reader::course_groups( $c->options ) as $group ) {
			if ( $group->home <= $after ) {
				continue;
			}
			$course = (int) ( Reader::ledger( 'course', array( (string) $group->home ) )[ (string) $group->home ] ?? 0 );
			if ( $course > 0 ) {
				$this->drip( $c, $group->home, $course );
			}
			$after = $group->home;
			if ( ! self::in_time( $deadline ) ) {
				return array( 'after' => $after );
			}
		}
		return null;
	}

	private function drip( ImportContext $c, int $home, int $course ): void {
		$settings = RawReader::post_meta( array( $home ), array( Schema::M_SETTINGS ) )[ $home ][ Schema::M_SETTINGS ] ?? array();
		$settings = is_array( $settings ) ? $settings : array();
		if ( ! RawReader::flag( $settings['enable_content_drip'] ?? false ) ) {
			return;
		}
		$type = RawReader::str( $settings['content_drip_type'] ?? '' );
		if ( ! in_array( $type, array( 'unlock_by_date', 'specific_days', 'after_finishing_prerequisites' ), true ) ) {
			return;
		}
		$placements = array();
		foreach ( Services::curriculum_repo()->placements_of_course( $course ) as $p ) {
			$placements[] = $p->item;
		}
		if ( array() === $placements ) {
			return;
		}
		$unit_ids = array_map( static fn( $item ): int => (int) $item->unit_id, $placements );
		$posts    = array();
		foreach ( Db::rows( 'SELECT post_id, object_id FROM %i WHERE object_type = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ') ORDER BY post_id', array_merge( array( Db::table( 'object_posts' ), ObjectType::UNIT->value ), $unit_ids ) ) as $row ) {
			$posts[ (int) $row['object_id'] ][] = (int) $row['post_id'];
		}
		$all          = array() === $posts ? array() : array_merge( ...array_values( $posts ) );
		$meta         = RawReader::post_meta( $all, array( Schema::M_DRIP ) );
		$unit_of_post = array();
		foreach ( $posts as $unit => $list ) {
			foreach ( $list as $post ) {
				$unit_of_post[ $post ] = $unit;
			}
		}
		foreach ( $placements as $index => $item ) {
			$drip = null;
			$from = 0;
			foreach ( $posts[ (int) $item->unit_id ] ?? array() as $post ) {
				$value = $meta[ $post ][ Schema::M_DRIP ] ?? null;
				if ( is_array( $value ) && array() !== $value ) {
					$drip = $value;
					$from = $post;
					break;
				}
			}
			if ( null === $drip ) {
				continue;
			}
			$rule = null;
			if ( 'unlock_by_date' === $type ) {
				$at = TimeRules::from_local( RawReader::str( $drip['unlock_date'] ?? '' ) );
				if ( null !== $at ) {
					$rule = new ItemRules( UnlockRule::ON_DATE, null, $at, $item->rules->quiz_completion );
					if ( TimeRules::ambiguous( RawReader::str( $drip['unlock_date'] ?? '' ) ) ) {
						$this->finding( $c, 'drip_time_ambiguous', ImportObject::ITEM, (int) $item->id );
					}
				}
			} elseif ( 'specific_days' === $type ) {
				$days = RawReader::int( $drip['after_xdays_of_enroll'] ?? 0 );
				if ( $days > 0 ) {
					$rule = new ItemRules( UnlockRule::DAYS_AFTER_ENROLMENT, min( 65535, $days ), null, $item->rules->quiz_completion );
				}
			} else {
				$prereqs = array_values( array_filter( array_map( static fn( $p ): int => RawReader::int( $p ), (array) ( $drip['prerequisites'] ?? array() ) ) ) );
				if ( array() === $prereqs ) {
					continue;
				}
				$previous = $index > 0 ? (int) $placements[ $index - 1 ]->unit_id : 0;
				$units    = array_values( array_unique( array_map( static fn( int $p ): int => $unit_of_post[ $p ] ?? 0, $prereqs ) ) );
				if ( array( $previous ) === $units && $previous > 0 ) {
					$rule = new ItemRules( UnlockRule::AFTER_PREVIOUS, null, null, $item->rules->quiz_completion );
				} else {
					$this->finding( $c, 'drip_prerequisites_unmapped', ImportObject::ITEM, (int) $item->id, array( 'count' => count( $prereqs ) ) );
					continue;
				}
			}
			if ( null === $rule || $item->rules->equals( $rule ) ) {
				continue;
			}
			$key     = $course . ':' . $from;
			$old     = $item->rules;
			$item_id = (int) $item->id;
			\RoosterLMS\Data\Transaction::run(
				function () use ( $c, $item_id, $old, $rule, $key ): void {
					$this->put(
						$c,
						'drip',
						$key,
						ImportObject::ITEM_DRIP,
						$item_id,
						self::checksum( array( $rule->unlock->value, $rule->days, $rule->at ) ),
						LedgerMode::ADOPTED,
						array(
							'unlock_rule' => $old->unlock->value,
							'unlock_days' => $old->days,
							'unlock_at'   => $old->at,
						)
					);
					Services::curriculum()->set_item_rules( $item_id, $rule, $c->actor );
				}
			);
		}
	}

	protected function undo_plan(): array {
		return array(
			array(
				'drip',
				static function ( ImportContext $c, array $entries ): void {
					unset( $c );
					foreach ( $entries as $entry ) {
						$p    = is_array( $entry->prev ) ? $entry->prev : array();
						$days = isset( $p['unlock_days'] ) ? (int) $p['unlock_days'] : null;
						$at   = isset( $p['unlock_at'] ) && '' !== (string) $p['unlock_at'] ? (string) $p['unlock_at'] : null;
						$sql  = 'UPDATE %i SET unlock_rule = %d, unlock_days = ' . ( null === $days ? 'NULL' : '%d' ) . ', unlock_at = ' . ( null === $at ? 'NULL' : '%s' ) . ' WHERE id = %d';
						$args = array_values( array_filter( array( Db::table( 'items' ), (int) ( $p['unlock_rule'] ?? 0 ), $days, $at, $entry->object_id ), static fn( $v ): bool => null !== $v ) );
						Db::query( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholders only; every value is a replacement.
					}
					Services::curriculum_repo()->forget();
				},
			),
			array(
				'preview',
				static function ( ImportContext $c, array $entries ): void {
					unset( $c );
					foreach ( $entries as $entry ) {
						Db::query( 'UPDATE %i SET is_preview = %d WHERE id = %d', Db::table( 'items' ), (int) ( $entry->prev['is_preview'] ?? 0 ), $entry->object_id );
					}
					Services::curriculum_repo()->forget();
				},
			),
			array(
				'material',
				static function ( ImportContext $c, array $entries ): void {
					unset( $c );
					self::delete_ids( 'unit_materials', self::object_ids( $entries ) );
					Services::strings()->delete_objects( \RoosterLMS\I18n\TextObject::MATERIAL, self::object_ids( $entries ) );
					Services::materials()->forget();
				},
			),
			array(
				'lesson_media',
				static function ( ImportContext $c, array $entries ): void {
					unset( $c );
					$ids = self::object_ids( $entries );
					if ( array() !== $ids ) {
						Db::query( 'DELETE FROM %i WHERE media_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'media_tracks' ) ), $ids ) );
						Db::query( 'DELETE FROM %i WHERE media_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'media_progress' ) ), $ids ) );
						self::delete_ids( 'media', $ids );
					}
					Services::media_repo()->forget();
				},
			),
			array( 'lesson', static function (): void {} ),
		);
	}
}
