<?php

namespace RoosterLMS\Display\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\CourseInfo\CourseFile;
use RoosterLMS\CourseInfo\FileAccess;
use RoosterLMS\Display\CoursePage;
use RoosterLMS\Display\View;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class CourseFiles {

	public const NAME = 'course-files';

	public const SHORTCODE = 'rooster_lms_course_files';

	public const SHORTCODE_ATTRS = array(
		'course'        => array( 'coursePost', 'int' ),
		'heading'       => array( 'heading', 'text' ),
		'show_heading'  => array( 'showHeading', 'bool' ),
		'heading_level' => array( 'headingLevel', 'int' ),
		'show_locked'   => array( 'showLocked', 'bool' ),
	);

	public static function attributes( array $raw ): array {
		return array(
			'coursePost' => View::course_post( $raw ),
			'showLocked' => View::flag( $raw, 'showLocked', true ),
		) + View::heading_attributes( $raw );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a      = self::attributes( $attributes );
		$id     = Context::course_id( $a, $block );
		$viewer = get_current_user_id();
		if ( $id <= 0 || ! Services::gate()->can_view_course( $viewer, $id )->allowed ) {
			return View::editor_empty( self::NAME, $block, __( 'The course files show on a course page.', 'rooster-lms' ) );
		}
		$page = CoursePage::for( $id );
		if ( null === $page || array() === $page->files || $page->hides_details( $viewer ) ) {
			return View::editor_empty( self::NAME, $block, __( 'This course has no files yet.', 'rooster-lms' ) );
		}
		$service = Services::course_files();
		$files   = $service->for_viewer( $id, $viewer );
		$titles  = $service->titles( $files );
		$hidden  = $page->enrolled_files() - count( array_filter( $files, static fn( CourseFile $f ): bool => FileAccess::ENROLLED === $f->access ) );
		if ( $viewer > 0 ) {
			Interactivity::no_page_cache();
		}
		$items = '';
		foreach ( $files as $file ) {
			$title = (string) ( $titles[ $file->id ] ?? $file->title );
			$title = '' !== $title ? $title : __( 'File', 'rooster-lms' );
			$url   = self::url( $file, $viewer );
			if ( '' === $url ) {
				continue;
			}
			$link   = $file->is_file()
				? '<a class="rooster-lms-course-files__link" href="' . esc_url( $url ) . '" download>' . esc_html( $title ) . '</a>'
				: '<a class="rooster-lms-course-files__link" href="' . esc_url( $url ) . '" rel="noopener noreferrer" target="_blank">' . esc_html( $title ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span></a>';
			$badge  = FileAccess::ENROLLED === $file->access ? ' <span class="rooster-lms-badge rooster-lms-badge--secondary">' . esc_html__( 'Enrolled learners', 'rooster-lms' ) . '</span>' : '';
			$items .= '<li class="rooster-lms-course-files__item" data-file="' . esc_attr( (string) $file->id ) . '" data-kind="' . ( $file->is_file() ? 'file' : 'link' ) . '">'
				. '<span class="rooster-lms-course-files__icon" aria-hidden="true"></span>' . $link . $badge . '</li>';
		}
		$note = '';
		if ( $a['showLocked'] && $hidden > 0 ) {
			/* translators: %s: number of files. */
			$note = '<p class="rooster-lms-course-files__locked">' . esc_html( sprintf( _n( '%s more file for enrolled learners.', '%s more files for enrolled learners.', $hidden, 'rooster-lms' ), Format::number( $hidden ) ) ) . '</p>';
		}
		if ( '' === $items && '' === $note ) {
			return View::editor_empty( self::NAME, $block, __( 'This course has no files yet.', 'rooster-lms' ) );
		}
		$body = ( '' !== $items ? '<ul class="rooster-lms-course-files__list">' . $items . '</ul>' : '' ) . $note;
		return View::section( self::NAME, $block, $a, __( 'Course files', 'rooster-lms' ), $body );
	}

	public static function url( CourseFile $file, int $viewer ): string {
		if ( ! $file->is_file() ) {
			return esc_url_raw( $file->url, array( 'http', 'https' ) );
		}
		return \RoosterLMS\Live\Lesson\Links::course_file( $file->id, $viewer > 0 );
	}

	public static function shortcode( $atts = array() ): string {
		return \RoosterLMS\Display\DisplayModule::shortcode( self::NAME, self::SHORTCODE, self::SHORTCODE_ATTRS, $atts );
	}
}
