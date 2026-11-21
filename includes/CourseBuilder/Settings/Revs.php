<?php

namespace RoosterLMS\CourseBuilder\Settings;

use RoosterLMS\Content\Course;
use RoosterLMS\Content\ItemRules;
use RoosterLMS\CourseBuilder\Rev;
use RoosterLMS\CourseInfo\CourseFile;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Revs {

	public const DETAIL_GROUPS = array(
		'level_id'             => 'level',
		'badge_id'             => 'badge',
		'badge_from'           => 'badge',
		'badge_until'          => 'badge',
		'launch'               => 'launch',
		'is_featured'          => 'featured',
		'code'                 => 'code',
		'length_minutes'       => 'length_minutes',
		'coming_soon'          => 'coming_soon',
		'page_template'        => 'page_template',
		'duration_label'       => 'duration_label',
		'video_duration_label' => 'video_duration_label',
	);

	public const SETTING_GROUPS = array(
		'visibility'          => 'visibility',
		'enrol_policy'        => 'enrol_policy',
		'completion_rule'     => 'completion',
		'completion_percent'  => 'completion',
		'certificate_tpl_id'  => 'certificate',
		'delivery'            => 'delivery',
		'venue_id'            => 'venue',
		'capacity'            => 'capacity',
		'attendance_required' => 'attendance',
		'qa_mode'             => 'qa_mode',
		'reviews_mode'        => 'reviews_mode',
		'meeting_links'       => 'meeting_links',
		'qa_private'          => 'qa_private',
		'certificate_points'  => 'certificate_points',
		'attendance_points'   => 'attendance_points',
	);

	public static function detail_values( Course $course, string $lang ): array {
		$shape = Services::course_details()->shape( $course, $lang );
		$out   = array(
			'level'                => $course->level_id,
			'badge'                => array( $course->badge_id, $course->badge_from, $course->badge_until ),
			'launch'               => $course->available_from,
			'featured'             => $course->is_featured,
			'code'                 => $course->code,
			'length_minutes'       => $course->length_minutes,
			'coming_soon'          => $course->coming_soon_flags,
			'page_template'        => $course->page_template,
			'duration_label'       => (string) $shape['duration_label'],
			'video_duration_label' => (string) $shape['video_duration_label'],
		);
		foreach ( \RoosterLMS\CourseInfo\CourseTextKind::cases() as $kind ) {
			$out[ 'texts.' . $kind->field() ] = (string) ( $shape['texts'][ $kind->field() ] ?? '' );
		}
		foreach ( \RoosterLMS\CourseInfo\CoursePointKind::cases() as $kind ) {
			$list = $shape['points'][ $kind->slug() ] ?? array();
			$out[ 'points.' . $kind->slug() ] = array_values( array_map( static fn( $p ): string => is_array( $p ) ? (string) ( $p['text'] ?? '' ) : (string) $p, is_array( $list ) ? $list : array() ) );
		}
		return $out;
	}

	public static function setting_values( Course $course ): array {
		$points = \RoosterLMS\Points\CoursePoints::of( $course->id );
		return array(
			'visibility'    => $course->visibility->value,
			'enrol_policy'  => $course->enrol_policy->value,
			'completion'    => array( $course->completion_rule->value, $course->completion_percent ),
			'certificate'   => $course->certificate_tpl_id,
			'delivery'      => $course->delivery->value,
			'venue'         => $course->venue_id,
			'capacity'      => $course->capacity,
			'attendance'    => $course->attendance_required,
			'qa_mode'       => $course->qa_mode,
			'reviews_mode'  => $course->reviews_mode,
			'meeting_links' => $course->meeting_links,
			'qa_private'    => $course->qa_private,
			'certificate_points' => $points[ \RoosterLMS\Points\PointsEvent::CERTIFICATE_ISSUED->value ],
			'attendance_points'  => $points[ \RoosterLMS\Points\PointsEvent::ATTENDANCE_CERTIFICATE->value ],
		);
	}

	public static function item_value( ItemRules $rules, bool $required, bool $preview ): array {
		return array(
			'unlock'          => $rules->unlock->value,
			'days'            => $rules->days,
			'at'              => $rules->at,
			'quiz_completion' => $rules->quiz_completion->value,
			'required'        => $required,
			'preview'         => $preview,
		);
	}

	public static function file_value( CourseFile $file, string $title ): array {
		return array(
			'title'  => $title,
			'access' => $file->access->slug(),
		);
	}

	public static function of( array $values ): array {
		$out = array();
		foreach ( $values as $group => $value ) {
			$out[ (string) $group ] = Rev::of( $value );
		}
		return $out;
	}

	public static function combined( array $revs, array $groups ): string {
		$groups = array_values( array_unique( $groups ) );
		if ( 1 === count( $groups ) ) {
			return (string) ( $revs[ $groups[0] ] ?? Rev::of( null ) );
		}
		sort( $groups );
		$pick = array();
		foreach ( $groups as $group ) {
			$pick[ $group ] = $revs[ $group ] ?? '';
		}
		return Rev::of( $pick );
	}

	public static function pick( array $values, array $groups ): array {
		$out = array();
		foreach ( array_unique( $groups ) as $group ) {
			$out[ $group ] = $values[ $group ] ?? null;
		}
		return $out;
	}
}
