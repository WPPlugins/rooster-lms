<?php

namespace RoosterLMS\CourseBuilder;

use RoosterLMS\Admin\TranslationLinks;
use RoosterLMS\Content\Course;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Strings;

defined( 'ABSPATH' ) || exit;

final class Boot {

	public const API = 1;

	public static function build( Course $course, string $tab, string $lang, int $user_id, string $surface = 'admin' ): array {
		$tab  = '' !== Tabs::canonical( $tab ) ? Tabs::canonical( $tab ) : Tabs::DEFAULT_TAB;
		$lang = self::language( $lang );
		return array(
			'api'      => self::API,
			'surface'  => 'portal' === $surface ? 'portal' : 'admin',
			'userId'   => $user_id,
			'course'   => self::header( $course, $lang, $user_id ),
			'tab'      => $tab,
			'tabs'     => Tabs::keys(),
			'sections' => Tabs::SETTINGS_SECTIONS,
			'data'     => array( $tab => Tabs::read( $course, $tab, $lang, $user_id ) ),
			'lang'     => self::languages( $lang ) + array( 'create' => TranslationLinks::designer_links( $course->home_post_id, $surface ) ),
			'time'     => array(
				'zone'        => wp_timezone_string(),
				'date_format' => \RoosterLMS\I18n\Format::date_format(),
				'time_format' => \RoosterLMS\I18n\Format::time_format(),
				'week_starts' => (int) get_option( 'start_of_week' ),
			),
			'media'    => array( 'types' => array_values( array_filter( (array) Settings::get( 'course_file_types' ), 'is_string' ) ) ),
			'links'    => array(
				'builder' => BuilderPage::url( $course->id ),
				'courses' => admin_url( 'edit.php?post_type=' . PostTypes::COURSE ),
			),
			'outline'  => 'portal' === $surface ? null : \RoosterLMS\Admin\Home\Prefs::get( $user_id, \RoosterLMS\Admin\Home\Prefs::OUTLINE, null ),
		);
	}

	public static function header( Course $course, string $lang, int $user_id ): array {
		$post   = get_post( $course->home_post_id );
		$titles = Services::posts()->titles( ObjectType::COURSE, array( $course->id ), Strings::edit_language( $lang ) );
		$shown  = (int) ( $titles[ $course->id ]['post_id'] ?? 0 );
		$shown  = $shown > 0 ? $shown : $course->home_post_id;
		$title = null === $post ? '' : \RoosterLMS\CourseBuilder\Lessons\UnitPane::plain_title( $post->post_title );
		if ( $shown !== $course->home_post_id ) {
			$title = trim( wp_strip_all_tags( (string) ( $titles[ $course->id ]['title'] ?? $title ) ) );
		}
		return array(
			'id'           => $course->id,
			'post_id'      => $course->home_post_id,
			'shown_post'   => $shown,
			'title'        => $title,
			'slug'         => null === $post ? '' : $post->post_name,
			'status'       => null === $post ? 'draft' : $post->post_status,
			'rev'          => Rev::course( $course, $post ),
			'edit_url'     => (string) get_edit_post_link( $shown, 'raw' ),
			'view_url'     => (string) get_permalink( $shown ),
			'learners_url' => \RoosterLMS\Admin\CourseLearners\CourseLearnersPage::can_view( $course->id, $user_id ) ? \RoosterLMS\Admin\CourseLearners\CourseLearnersPage::url( $course->id ) : '',
			'can_publish'  => null !== $post && user_can( $user_id, 'publish_post', $post->ID ),
		);
	}

	public static function language( string $lang ): string {
		$match = '' !== $lang ? Names::match( $lang ) : '';
		if ( '' === $match ) {
			$match = Names::match( \RoosterLMS\I18n\Switcher::current() );
		}
		return '' !== $match ? $match : Names::default_language();
	}

	private static function languages( string $current ): array {
		$list = array();
		foreach ( Names::languages() as $code ) {
			$list[] = array(
				'code' => $code,
				'name' => Names::native_name( $code ),
			);
		}
		return array(
			'current'    => $current,
			'default'    => Names::default_language(),
			'translates' => count( $list ) > 1 && Providers::current()->supports_strings(),
			'languages'  => $list,
		);
	}
}
