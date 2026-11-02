<?php

namespace RoosterLMS\CourseBuilder\Settings;

use RoosterLMS\Content\CompletionRule;
use RoosterLMS\Content\Course;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\UnitType;
use RoosterLMS\CourseBuilder\EditorSwitch;
use RoosterLMS\CourseBuilder\PublishChecks;
use RoosterLMS\CourseBuilder\Rev;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Media\MediaOwner;
use RoosterLMS\Media\MediaRole;

defined( 'ABSPATH' ) || exit;

final class SettingsModule {

	public const MEDIA_NAMED = 5;

	private static bool $registered = false;

	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		RevGuard::register();
		add_filter( 'rooster_lms_course_builder_tab_data', array( self::class, 'tab_data' ), 10, 4 );
		add_filter( 'rooster_lms_course_publish_checks', array( self::class, 'publish_checks' ), 10, 3 );
		EditorSwitch::register();
	}

	public static function tab_data( $data, $tab = '', $course = null, $lang = '' ) {
		if ( ! is_array( $data ) || ! $course instanceof Course ) {
			return $data;
		}
		if ( 'settings' === $tab ) {
			$view   = \RoosterLMS\I18n\Strings::edit_language( (string) $lang );
			$values = Revs::detail_values( $course, $view );
			$files  = Services::course_files()->for_course( $course->id );
			$titles = array() === $files ? array() : Services::course_files()->titles( $files, $view );
			foreach ( $files as $file ) {
				$values[ 'file.' . $file->id ] = Revs::file_value( $file, (string) ( $titles[ $file->id ] ?? $file->title ) );
			}
			$values['files.order'] = array_map( static fn( $f ): int => (int) $f->id, $files );
			$data['revs']          = Revs::of( $values );
			return $data;
		}
		if ( 'notice' === $tab ) {
			$data['revs'] = array( 'texts.notice' => Rev::of( (string) ( $data['html'] ?? '' ) ) );
			return $data;
		}
		if ( 'faq' === $tab && isset( $data['links'] ) && is_array( $data['links'] ) ) {
			$links        = array_map( static fn( array $l ): array => array( (string) $l['kind'], (int) $l['id'] ), $data['links'] );
			$data['revs'] = array( 'faq_links' => Rev::of( $links ) );
			return $data;
		}
		if ( 'sequencing' === $tab && isset( $data['items'] ) && is_array( $data['items'] ) ) {
			$ids   = array_map( static fn( array $i ): int => (int) $i['id'], $data['items'] );
			$items = Services::curriculum_repo()->items( $ids );
			$revs  = array( 'sequential' => Rev::of( $course->sequential ) );
			foreach ( $data['items'] as $i => $row ) {
				$item = $items[ (int) $row['id'] ] ?? null;
				if ( null === $item ) {
					continue;
				}
				$data['items'][ $i ]['required']        = $item->is_required;
				$data['items'][ $i ]['preview']         = $item->is_preview;
				$data['items'][ $i ]['quiz_completion'] = strtolower( $item->rules->quiz_completion->name );
				$revs[ 'item.' . $item->id ]            = Rev::of( Revs::item_value( $item->rules, $item->is_required, $item->is_preview ) );
			}
			$data['revs'] = $revs;
			return $data;
		}
		return $data;
	}

	public static function publish_checks( $failures, $course = null, $post = null ) {
		unset( $post );
		if ( ! is_array( $failures ) || ! $course instanceof Course ) {
			return $failures;
		}
		$rows    = Db::rows(

				'SELECT u.id, u.unit_type, u.lesson_kind, m.id AS media_id
				FROM %i i
				JOIN %i u ON u.id = i.unit_id
				LEFT JOIN %i m ON m.owner_type = %d AND m.owner_id = u.id AND m.role = %d
				WHERE i.course_id = %d AND i.state = 1
				ORDER BY i.position, i.id',
				Db::table( 'items' ),
				Db::table( 'units' ),
				Db::table( 'media' ),
				MediaOwner::UNIT->value,
				MediaRole::PRIMARY->value,
				$course->id

		);
		$missing = array();
		$quizzes = 0;
		foreach ( $rows as $row ) {
			if ( UnitType::QUIZ->value === (int) $row['unit_type'] ) {
				++$quizzes;
			}
			if ( UnitType::LESSON->value === (int) $row['unit_type'] && in_array( (int) $row['lesson_kind'], array( 2, 3, 4 ), true ) && null === $row['media_id'] ) {
				$missing[] = (int) $row['id'];
			}
		}
		if ( array() !== $missing ) {
			$titles = Services::posts()->titles( ObjectType::UNIT, array_slice( $missing, 0, self::MEDIA_NAMED ), Switcher::current() );
			foreach ( array_slice( $missing, 0, self::MEDIA_NAMED ) as $unit ) {
				$failures[] = PublishChecks::failure(
					'media_' . $unit,
					/* translators: %s: lesson title. */
					sprintf( __( 'The lesson “%s” has no video, audio or PDF yet: add its source.', 'rooster-lms' ), (string) ( $titles[ $unit ]['title'] ?? '#' . $unit ) ),
					'curriculum',
					'',
					'unit-' . $unit
				);
			}
			if ( count( $missing ) > self::MEDIA_NAMED ) {
				$failures[] = PublishChecks::failure(
					'media_more',
					/* translators: %s: number of further lessons. */
					sprintf( _n( '%s more lesson has no source yet.', '%s more lessons have no source yet.', count( $missing ) - self::MEDIA_NAMED, 'rooster-lms' ), number_format_i18n( count( $missing ) - self::MEDIA_NAMED ) ),
					'curriculum',
					'',
					''
				);
			}
		}
		if ( array() !== Services::prerequisite_paths()->cycle_through( $course->id ) ) {
			$failures[] = PublishChecks::failure( 'prerequisites_cycle', __( 'The prerequisites go round in a circle back to this course: remove one of them.', 'rooster-lms' ), 'sequencing', 'before', 'prerequisites' );
		}
		$template = (int) $course->certificate_tpl_id;
		if ( $template > 0 && ! in_array( get_post_status( $template ), array( 'publish', 'private' ), true ) ) {
			$failures[] = PublishChecks::failure( 'certificate', __( 'The certificate template is not published or was deleted: choose another one, or the built-in certificate.', 'rooster-lms' ), 'settings', 'certificate', 'certificate' );
		}
		if ( CompletionRule::FINAL_QUIZ === $course->completion_rule && 0 === $quizzes ) {
			$failures[] = PublishChecks::failure( 'final_quiz', __( 'The course completes with its final quiz, but it has no quiz: add one, or change the completion rule.', 'rooster-lms' ), 'settings', 'access', 'completion' );
		}
		return $failures;
	}
}
