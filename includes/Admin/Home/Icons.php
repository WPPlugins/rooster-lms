<?php

namespace RoosterLMS\Admin\Home;

defined( 'ABSPATH' ) || exit;

final class Icons {

	public const KEYS = array(
		'course'                   => 'graduation-cap',
		'designer'                 => 'layout-template',
		'course_category'          => 'folder',
		'lesson_category'          => 'folders',
		'category_tree'            => 'folder-tree',
		'course_tag'               => 'tag',
		'lesson'                   => 'book-open',
		'interactive_content'      => 'puzzle',
		'live_session'             => 'video',
		'attendance'               => 'user-round-check',
		'invitation'               => 'send',
		'live_settings'            => 'sliders-horizontal',
		'live_calendar'            => 'calendar-days',
		'venue'                    => 'map-pin',
		'meeting_app'              => 'presentation',
		'zoom_attendance'          => 'webcam',
		'connected_account'        => 'link',
		'oauth_app'                => 'app-window',
		'certificate_template'     => 'scroll-text',
		'quiz'                     => 'list-checks',
		'question'                 => 'file-question-mark',
		'timing'                   => 'timer',
		'quiz_answers'             => 'list-check',
		'export_questions'         => 'file-spreadsheet',
		'attempt'                  => 'clipboard-list',
		'grading'                  => 'pencil-line',
		'regrade'                  => 'refresh-cw',
		'reevaluate'               => 'scale',
		'release'                  => 'lock-open',
		'feedback_form'            => 'message-square-text',
		'questionnaire'            => 'clipboard-pen-line',
		'feedback_report'          => 'messages-square',
		'assignment'               => 'file-text',
		'question_version'         => 'copy',
		'problem_report'           => 'circle-alert',
		'grade_scale'              => 'percent',
		'review'                   => 'star',
		'skill'                    => 'lightbulb',
		'organisation'             => 'building-2',
		'unit'                     => 'network',
		'level'                    => 'layers',
		'structure_template'       => 'layout-template',
		'unit_role'                => 'user-cog',
		'seat_pool'                => 'armchair',
		'offering'                 => 'calendar-range',
		'cohort'                   => 'users',
		'plan'                     => 'credit-card',
		'job_role'                 => 'briefcase',
		'audience'                 => 'target',
		'access_template'          => 'table-properties',
		'bulk_enrol'               => 'user-plus',
		'registration_form'        => 'file-pen-line',
		'sales'                    => 'shopping-cart',
		'revenue'                  => 'banknote',
		'plan_bulk'                => 'stamp',
		'admission'                => 'inbox',
		'admission_flow'           => 'workflow',
		'choice_order'             => 'grip-vertical',
		'order_line'               => 'receipt',
		'add'                      => 'plus',
		'person'                   => 'id-card',
		'committee'                => 'users-round',
		'committee_type'           => 'shapes',
		'person_role'              => 'badge-check',
		'speciality'               => 'tags',
		'report'                   => 'chart-column',
		'favourite'                => 'book-marked',
		'certificate'              => 'award',
		'engagement'               => 'activity',
		'package'                  => 'package',
		'conversion'               => 'arrow-right-left',
		'lrs'                      => 'database',
		'statement'                => 'braces',
		'lti_tool'                 => 'plug',
		'placement'                => 'bot',
		'credit_account'           => 'wallet',
		'ledger'                   => 'receipt',
		'usage'                    => 'gauge',
		'launch'                   => 'rocket',
		'lti_settings'             => 'cog',
		'import'                   => 'import',
		'amelia_import'            => 'calendar-arrow-down',
		'eroom_import'             => 'door-open',
		'notification'             => 'bell',
		'reminder'                 => 'alarm-clock',
		'newsletter'               => 'newspaper',
		'privacy'                  => 'shield',
		'settings'                 => 'settings',
		'email_branding'           => 'mail',
		'portal'                   => 'layout-dashboard',
		'account_page'             => 'circle-user',
		'member_role'              => 'contact',
		'staff_access'             => 'user-lock',
		'certificate_verification' => 'shield-check',
		'appearance'               => 'palette',
		'video_hosting'            => 'film',
		'udemy'                    => 'external-link',
		'rakuten'                  => 'search',
	);

	public const SECTIONS = array(
		'home'       => 'house',
		'create'     => 'plus',
		'content'    => 'library',
		'assessment' => 'clipboard-check',
		'orgs'       => 'landmark',
		'progress'   => 'trending-up',
		'packages'   => 'boxes',
		'tools'      => 'settings',
	);

	public const UI = array(
		'book'     => 'book-marked',
		'help'     => 'circle-question-mark',
		'bulb'     => 'lightbulb',
		'external' => 'external-link',
		'caret'    => 'chevron-down',
		'search'   => 'search',
		'sparkle'  => 'sparkles',
		'pin'      => 'pin',
		'close'    => 'x',
		'grip'     => 'grip-vertical',
		'reset'    => 'rotate-ccw',
		'grid'     => 'layout-grid',
		'chat'     => 'message-square',
		'chevron'  => 'chevron-right',
		'check'    => 'check',
		'plus'     => 'plus',
		'lock'     => 'lock',
	);

	public const SHARED = array( 'settings', 'layout-template', 'plus', 'receipt' );

	private static ?array $data = null;

	public static function data(): array {
		if ( null === self::$data ) {
			$data       = require __DIR__ . '/data/icons.php';
			self::$data = is_array( $data ) ? $data : array();
		}
		return self::$data;
	}

	public static function exists( string $name ): bool {
		return isset( self::data()[ $name ] );
	}

	public static function of_entry( array $entry ): string {
		$key = (string) ( $entry['icon'] ?? '' );
		if ( isset( self::KEYS[ $key ] ) ) {
			return self::KEYS[ $key ];
		}
		if ( '' !== $key && self::exists( $key ) ) {
			return $key;
		}
		return self::SECTIONS[ (string) ( $entry['section'] ?? '' ) ] ?? '';
	}

	public static function entry( array $entry, int $size = 16 ): string {
		return self::svg( self::of_entry( $entry ), $size );
	}

	public static function section( string $key, int $size = 16, string $classes = '' ): string {
		return self::svg( self::SECTIONS[ $key ] ?? '', $size, $classes );
	}

	public static function svg( string $name, int $size = 16, string $classes = '' ): string {
		$shapes = self::data()[ $name ] ?? null;
		if ( null === $shapes ) {
			return '';
		}
		$inner = '';
		foreach ( $shapes as $shape ) {
			$inner .= '<' . tag_escape( (string) $shape[0] );
			for ( $i = 1, $n = count( $shape ) - 1; $i < $n; $i += 2 ) {
				$inner .= ' ' . tag_escape( (string) $shape[ $i ] ) . '="' . esc_attr( (string) $shape[ $i + 1 ] ) . '"';
			}
			$inner .= '/>';
		}
		$size = max( 8, min( 64, $size ) );
		return '<svg class="rooster-lms-ico' . ( '' !== $classes ? ' ' . esc_attr( $classes ) : '' ) . '" data-rl-icon="' . esc_attr( $name ) . '" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $inner . '</svg>';
	}

	public static function forget(): void {
		self::$data = null;
	}
}
