<?php

namespace RoosterLMS\Import\MasterStudy\CheckerRows;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Import\MasterStudy\Group;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\MasterStudy\Steps\LessonMediaStep;
use RoosterLMS\Media\MediaKind;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;

defined( 'ABSPATH' ) || exit;

final class Media {

	public static function rows( Site $site ): array {
		global $wpdb;
		$groups  = $site->lessons();
		$homes   = array_map( static fn( Group $g ): int => $g->home, $groups );
		$meta    = Reader::post_meta( $homes, LessonMediaStep::LESSON_META );
		$units   = Site::objects_of( ObjectType::UNIT, $homes );
		$src     = array(
			'video'    => array(),
			'audio'    => array(),
			'pdf'      => array(),
			'duration' => array(),
			'preview'  => array(),
			'files'    => array(),
		);
		$wpb     = 0;
		$members = array();
		foreach ( $groups as $group ) {
			$members = array_merge( $members, $group->ids() );
			$m       = $meta[ $group->home ] ?? array();
			$unit    = $units[ $group->home ] ?? 0;
			$type    = Reader::str( $m['type'] ?? '' );
			if ( isset( $src[ $type ] ) ) {
				$src[ $type ][] = $unit;
			}
			if ( '' !== Reader::str( $m['duration'] ?? '' ) && ! in_array( $type, LessonMediaStep::LIVE_TYPES, true ) ) {
				$src['duration'][] = $unit;
			}
			if ( Reader::flag( $m['preview'] ?? '' ) ) {
				$src['preview'][] = $unit;
			}
			if ( array() !== LessonMediaStep::material_ids( $m ) ) {
				$src['files'][] = $unit;
			}
			$wpb += '' !== Reader::str( $m['_wpb_vc_js_status'] ?? '' ) ? 1 : 0;
		}
		$out = array();
		foreach ( array(
			'video' => MediaKind::VIDEO,
			'audio' => MediaKind::AUDIO,
			'pdf'   => MediaKind::PDF,
		) as $type => $kind ) {
			$out[] = self::row( 'lesson_media_' . $type, count( $src[ $type ] ), self::count_in( 'media', 'owner_id', $src[ $type ], sprintf( 'owner_type = %d AND role = %d AND kind = %d', MediaOwner::UNIT->value, MediaRole::PRIMARY->value, $kind->value ) ) );
		}
		$out[] = self::row( 'lesson_durations', count( $src['duration'] ), self::count_in( 'units', 'id', $src['duration'], "(duration_sec IS NOT NULL OR duration_label <> '')" ) );
		$out[] = self::row( 'lesson_previews', count( $src['preview'] ), self::count_in( 'items', 'DISTINCT unit_id', $src['preview'], 'is_preview = 1 AND state = 1', 'unit_id' ) );
		$out[] = self::row( 'lesson_files', count( $src['files'] ), self::count_in( 'unit_materials', 'DISTINCT unit_id', $src['files'], '1 = 1', 'unit_id' ) );
		$with = array();
		foreach ( Reader::post_meta( $members, array( 'lesson_excerpt' ) ) as $post_id => $row ) {
			if ( '' !== Reader::str( $row['lesson_excerpt'] ?? '' ) ) {
				$with[] = (int) $post_id;
			}
		}
		$done = 0;
		foreach ( array_chunk( Reader::ids( $with ), Reader::CHUNK ) as $chunk ) {
			$done += (int) Db::value( "SELECT COUNT(*) FROM %i WHERE post_excerpt <> '' AND ID IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $chunk ) );
		}
		$out[] = self::row( 'lesson_excerpts', count( $with ), $done );
		$courses = $site->courses();
		$chomes  = array_map( static fn( Group $g ): int => $g->home, $courses );
		$cmeta   = Reader::post_meta( $chomes, array( 'video_type' ) );
		$cids    = Site::objects_of( ObjectType::COURSE, $chomes );
		$intro   = array();
		foreach ( $chomes as $home ) {
			$type = Reader::str( $cmeta[ $home ]['video_type'] ?? '' );
			if ( '' !== $type && 'none' !== $type ) {
				$intro[] = $cids[ $home ] ?? 0;
			}
		}
		$out[] = self::row( 'course_intro_videos', count( $intro ), self::count_in( 'media', 'owner_id', $intro, sprintf( 'owner_type = %d AND role = %d', MediaOwner::COURSE->value, MediaRole::INTRO->value ) ) );
		$out[] = self::row( 'wpbakery_lessons_not_converted', $wpb, $wpb );
		return $out;
	}

	private static function count_in( string $table, string $count, array $ids, string $where, string $in_column = '' ): int {
		global $wpdb;
		$ids    = Reader::ids( $ids );
		$column = '' !== $in_column ? $in_column : $count;
		$total  = 0;
		foreach ( array_chunk( $ids, Reader::CHUNK ) as $chunk ) {
			$total += (int) Db::value( SqlPart::of( 'SELECT COUNT(' . $count . ')' )->add( SqlPart::of( ' FROM %i WHERE ', Db::table( $table ) ) )->add( $where . ' AND ' . $column )->add( SqlPart::of( ' IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', $chunk ) ) );
		}
		return $total;
	}

	private static function row( string $check, int $expected, int $actual ): array {
		return array(
			'check'    => $check,
			'expected' => $expected,
			'actual'   => $actual,
			'ok'       => $expected === $actual ? 'yes' : 'no',
		);
	}
}
