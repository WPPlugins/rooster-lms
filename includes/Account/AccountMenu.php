<?php

namespace RoosterLMS\Account;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\OrgContext;
use RoosterLMS\Blocks\Render\ContinueLearning;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\CourseBuilder\Portal\Teaching;
use RoosterLMS\Elementor\AccountLinks;
use RoosterLMS\I18n\Format;
use RoosterLMS\Orgs\AdminGuard;
use RoosterLMS\UI\Theme;

defined( 'ABSPATH' ) || exit;

final class AccountMenu {

	public const GROUPS = array(
		'learning' => array( 'dashboard', 'courses', 'my-courses', 'saved', 'calendar', 'quizzes', 'certificates' ),
		'inbox'    => array( 'notifications', 'announcements', 'invitations' ),
		'activity' => array( 'reviews', 'points' ),
		'foot'     => array( 'settings', 'account' ),
	);

	private const FALLBACK = array(
		'main'          => 'learning',
		'communication' => 'inbox',
		'progress'      => 'activity',
		'account'       => 'activity',
	);

	public const TEACHING = array( 'dashboard', 'teaching', 'organisation', 'portal', 'calendar', 'announcements', 'students', 'grading', 'analytics' );

	private const ICONS = array(
		'dashboard'      => array( 'home', 'home' ),
		'courses'        => array( 'book-open', 'book' ),
		'my-courses'     => array( 'book-open', 'book' ),
		'saved'          => array( 'book-marked', 'bookmark' ),
		'calendar'       => array( 'calendar', 'calendar' ),
		'quizzes'        => array( 'clipboard-check', 'quiz' ),
		'certificates'   => array( 'award', 'award' ),
		'notifications'  => array( 'bell', 'bell' ),
		'announcements'  => array( 'megaphone', 'megaphone' ),
		'invitations'    => array( 'mail', 'mail' ),
		'reviews'        => array( 'message-square', 'message' ),
		'points'         => array( 'star', 'star' ),
		'settings'       => array( 'sliders-horizontal', 'sliders' ),
		'account'        => array( 'sliders-horizontal', 'sliders' ),
		'logout'         => array( 'log-out', 'logout' ),
		'teaching'       => array( 'presentation', 'presentation' ),
		'organisation'   => array( 'building-2', 'organisation' ),
		'portal'         => array( 'building-2', 'organisation' ),
		'students'       => array( 'users', 'users' ),
		'grading'        => array( 'check', 'check' ),
		'analytics'      => array( 'chart-column', 'chart' ),
		'admin-courses'  => array( 'layers', 'layers' ),
		'admin-orgs'     => array( 'building-2', 'organisation' ),
		'admin-reports'  => array( 'file-text', 'file' ),
		'admin-settings' => array( 'sliders-horizontal', 'sliders' ),
		'close'          => array( 'x', 'close' ),
	);

	public static function links( AccountViewer $viewer, array $settings = array() ): array {
		$out = array(
			'learn' => array(),
			'staff' => array(),
			'admin' => self::admin_links( $viewer ),
		);
		if ( ! AccountUrls::has_page() ) {
			$courses = AccountLinks::page_url( $settings['myCoursesPage'] ?? 0 );
			if ( '' !== $courses ) {
				$out['learn'][] = self::link( 'my-courses', self::text( $settings, 'myCoursesLabel', __( 'My courses', 'rooster-lms' ) ), $courses, 'book', null, 'learning' );
			}
			$out['learn'][] = self::link( 'account', self::text( $settings, 'accountLabel', __( 'My account', 'rooster-lms' ) ), AccountUrls::url(), 'gear', null, 'foot' );
			$portal         = AdminGuard::portal_url();
			$ctx            = '' !== $portal ? OrgContext::resolve() : null;
			if ( null !== $ctx && array() !== $ctx->tabs() ) {
				$portal         = self::with_org( $viewer, $portal );
				$out['staff'][] = self::link( 'portal', self::text( $settings, 'portalLabel', __( 'Organisation portal', 'rooster-lms' ) ), $portal, 'organisation', null, 'teaching' );
			}
			return $out;
		}
		$staff = $viewer->is_staff();
		$here  = self::here( $viewer );
		$learn = array();
		foreach ( Sections::for_viewer( $viewer, AccountMode::LEARNER ) as $section ) {
			if ( $section->is_link() ) {
				continue;
			}
			$current = array( AccountMode::LEARNER->value, $section->slug ) === $here;
			$link    = self::link( $section->slug, $section->label, AccountUrls::url( $section->slug, $staff ? AccountMode::LEARNER->value : '' ), $section->icon, $section->badge( $viewer ), self::group_of( $section ), $current );
			if ( Teaching::SLUG === $section->slug ) {
				$link['group']  = 'teaching';
				$out['staff'][] = $link;
				continue;
			}
			$learn[] = $link;
		}
		$out['learn'] = self::ordered( $learn, array_merge( ...array_values( self::GROUPS ) ), array_keys( self::GROUPS ) );
		if ( $staff ) {
			foreach ( Sections::for_viewer( $viewer, AccountMode::STAFF ) as $section ) {
				if ( 'both' === $section->mode || $section->is_link() ) {
					continue;
				}
				$current        = array( AccountMode::STAFF->value, $section->slug ) === $here;
				$out['staff'][] = self::link( $section->slug, $section->label, AccountUrls::url( $section->slug, AccountMode::STAFF->value, OrgChoice::link_args( $viewer ) ), $section->icon, $section->badge( $viewer ), 'teaching', $current );
			}
		}
		$out['staff'] = self::ordered( $out['staff'], self::TEACHING, array( 'teaching' ) );
		return $out;
	}

	public static function admin_links( AccountViewer $viewer ): array {
		if ( AdminGuard::is_guarded( $viewer->id() ) ) {
			return array();
		}
		$out = array();
		if ( $viewer->can( 'edit_rooster_courses' ) ) {
			$out[] = self::link( 'admin-courses', __( 'Courses', 'rooster-lms' ), admin_url( 'edit.php?post_type=' . PostTypes::COURSE ), 'book', null, 'admin' );
		}
		if ( $viewer->can( AdminModule::ORGS_CAP ) ) {
			$out[] = self::link( 'admin-orgs', __( 'Organisations', 'rooster-lms' ), AdminModule::page_url( AdminModule::ORGS_SLUG ), 'organisation', null, 'admin' );
		}
		if ( $viewer->can( AdminModule::REPORT_CAP ) ) {
			$out[] = self::link( 'admin-reports', __( 'Reports', 'rooster-lms' ), AdminModule::page_url( AdminModule::REPORT_SLUG ), 'chart', null, 'admin' );
		}
		if ( $viewer->can( AdminModule::SETTINGS_CAP ) ) {
			$out[] = self::link( 'admin-settings', __( 'Settings', 'rooster-lms' ), AdminModule::page_url( AdminModule::SETTINGS_SLUG ), 'gear', null, 'admin' );
		}
		return $out;
	}

	public static function roles( bool $teaches, bool $administers ): string {
		if ( $teaches && $administers ) {
			return __( 'Learner, instructor and administrator', 'rooster-lms' );
		}
		if ( $teaches ) {
			return __( 'Learner and instructor', 'rooster-lms' );
		}
		return $administers ? __( 'Learner and administrator', 'rooster-lms' ) : __( 'Learner', 'rooster-lms' );
	}

	public static function heads(): string {
		$stack    = '';
		$families = function_exists( 'wp_get_global_settings' ) ? wp_get_global_settings( array( 'typography', 'fontFamilies' ) ) : array();
		foreach ( array( 'custom', 'theme', 'default' ) as $origin ) {
			foreach ( is_array( $families[ $origin ] ?? null ) ? $families[ $origin ] : array() as $family ) {
				if ( is_array( $family ) && 'heading' === ( $family['slug'] ?? '' ) ) {
					$stack = (string) ( $family['fontFamily'] ?? '' );
					break 2;
				}
			}
		}
		$parts   = explode( ',', $stack );
		$generic = strtolower( trim( (string) end( $parts ), " \t\"'" ) );
		$heads = apply_filters( 'rooster_lms_account_menu_heads', 'serif' === $generic ? 'display' : 'label' );
		return 'display' === $heads ? 'display' : 'label';
	}

	public static function phone(): bool {
		return function_exists( 'rooster_device_class' ) ? 'mobile' === rooster_device_class() : wp_is_mobile();
	}

	public static function render( AccountViewer $viewer, array $settings, string $id, bool $phone ): string {
		$links  = self::links( $viewer, $settings );
		$teach  = $links['staff'];
		$admin  = $links['admin'];
		$groups = array_fill_keys( array_keys( self::GROUPS ), array() );
		foreach ( $links['learn'] as $link ) {
			$groups[ $link['group'] ][] = $link;
		}
		$staff  = array() !== $teach || array() !== $admin;
		$css    = 'rooster-lms-umenu rooster-lms-umenu--' . ( $phone ? 'sheet' : 'panel' ) . ' rooster-lms-umenu--heads-' . self::heads() . ( $staff ? ' rooster-lms-umenu--staff' : '' );
		$size   = $phone ? 20 : 18;
		$head   = '<div class="rooster-lms-umenu__who"><h2 class="rooster-lms-umenu__name" id="' . esc_attr( $id ) . '-name">' . esc_html( $viewer->name() ) . '</h2>'
			. '<p class="rooster-lms-umenu__roles">' . esc_html( self::roles( array() !== $teach, array() !== array_diff( array_column( $admin, 'key' ), array( 'admin-courses' ) ) ) ) . '</p></div>';
		$resume = self::resume( ContinueLearning::where( $viewer->id() ) );
		$foot   = '<div class="rooster-lms-umenu__foot">';
		foreach ( $groups['foot'] as $link ) {
			$foot .= self::anchor( $link, $size );
		}
		$foot .= self::anchor( self::link( 'logout', self::text( $settings, 'logoutLabel', __( 'Log out', 'rooster-lms' ) ), AccountUrls::logout_url(), 'logout', null, 'foot' ), $size, ' rooster-lms-umenu__out' ) . '</div>';

		if ( ! $phone ) {
			$learn = self::group( $id, 'learning', __( 'Learning', 'rooster-lms' ), $groups['learning'], $size );
			$pair  = self::group( $id, 'inbox', __( 'Inbox', 'rooster-lms' ), $groups['inbox'], $size ) . self::group( $id, 'activity', __( 'Activity', 'rooster-lms' ), $groups['activity'], $size );
			$html  = '<div class="rooster-lms-umenu__head">' . $head . '</div>'
				. '<div class="rooster-lms-umenu__learn">' . $learn . ( '' !== $pair ? '<div class="rooster-lms-umenu__pair">' . $pair . '</div>' : '' ) . '</div>'
				. $resume . $foot;
			if ( $staff ) {
				$area  = array() !== $teach ? 'teaching' : 'admin';
				$html .= '<div class="rooster-lms-umenu__side"><h3 class="rooster-lms-umenu__area-head" id="' . esc_attr( $id ) . '-h-' . $area . '">' . esc_html( array() !== $teach ? __( 'Teaching', 'rooster-lms' ) : __( 'Administration', 'rooster-lms' ) ) . '</h3>'
					. '<div class="rooster-lms-umenu__side-body">'
					. ( array() !== $teach ? self::group( $id, 'teaching', '', $teach, $size ) : '' )
					. ( array() !== $admin ? self::group( $id, 'admin', array() !== $teach ? __( 'Administration', 'rooster-lms' ) : '', $admin, $size ) : '' )
					. '</div></div>';
			}
			return '<div class="' . esc_attr( $css ) . '" id="' . esc_attr( $id ) . '-menu" data-rl-umenu="panel"' . Markup::ui_attr( 'account-menu/panel' ) . ' hidden>' . $html . '</div>';
		}

		$areas = array( 'learn' => __( 'Learning', 'rooster-lms' ) );
		if ( array() !== $teach ) {
			$areas['teach'] = __( 'Teaching', 'rooster-lms' );
		}
		if ( array() !== $admin ) {
			$areas['admin'] = __( 'Administration', 'rooster-lms' );
		}
		$tabs = count( $areas ) > 1;
		$open = in_array( true, array_column( $teach, 'current' ), true ) ? 'teach' : 'learn';
		$html = '<div class="rooster-lms-umenu__head">' . $head
			. '<button type="button" class="rooster-lms-umenu__close" data-rl-close>' . self::icon( 'close', '', 24 ) . '<span class="screen-reader-text">' . esc_html__( 'Close the menu', 'rooster-lms' ) . '</span></button></div>'
			. $resume;
		if ( $tabs ) {
			$html .= '<div class="rooster-lms-umenu__tabs" role="tablist" aria-label="' . esc_attr__( 'Areas of the menu', 'rooster-lms' ) . '">';
			foreach ( $areas as $area => $label ) {
				$count = 'teach' === $area ? array_sum( array_map( static fn( array $l ): int => (int) $l['badge'], $teach ) ) : 0;
				$html .= '<button type="button" role="tab" class="rooster-lms-umenu__tab" id="' . esc_attr( $id ) . '-tab-' . $area . '" aria-controls="' . esc_attr( $id ) . '-area-' . $area . '" aria-selected="' . ( $open === $area ? 'true' : 'false' ) . '"' . ( $open === $area ? '' : ' tabindex="-1"' ) . '>'
					. '<span class="rooster-lms-umenu__label">' . esc_html( $label ) . '</span>' . ( $count > 0 ? self::count( $count, 'badge' ) : '' ) . '</button>';
			}
			$html .= '</div>';
		}
		$parts = array(
			'learn' => self::group( $id, 'learning', __( 'Learning', 'rooster-lms' ), $groups['learning'], $size, true )
				. self::group( $id, 'inbox', __( 'Inbox', 'rooster-lms' ), $groups['inbox'], $size )
				. self::group( $id, 'activity', __( 'Activity', 'rooster-lms' ), $groups['activity'], $size ),
			'teach' => self::group( $id, 'teaching', __( 'Teaching', 'rooster-lms' ), $teach, $size, true ),
			'admin' => self::group( $id, 'admin', __( 'Administration', 'rooster-lms' ), $admin, $size, true ),
		);
		foreach ( array_keys( $areas ) as $area ) {
			$html .= '<div class="rooster-lms-umenu__area rooster-lms-umenu__area--' . $area . '" id="' . esc_attr( $id ) . '-area-' . $area . '"'
				. ( $tabs ? ' role="tabpanel" aria-labelledby="' . esc_attr( $id ) . '-tab-' . $area . '"' . ( $open === $area ? '' : ' hidden' ) : '' ) . '>' . $parts[ $area ] . '</div>';
		}
		return '<dialog class="' . esc_attr( $css ) . '" id="' . esc_attr( $id ) . '-menu" data-rl-umenu="sheet" aria-labelledby="' . esc_attr( $id ) . '-name"' . Markup::ui_attr( 'account-menu/sheet' ) . '>'
			. '<div class="rooster-lms-umenu__in">' . $html . $foot . '</div></dialog>';
	}

	private static function with_org( AccountViewer $viewer, string $url ): string {
		$args = OrgChoice::link_args( $viewer );
		return array() === $args ? $url : add_query_arg( $args, $url );
	}

	private static function link( string $key, string $label, string $url, string $icon = '', ?int $badge = null, string $group = 'learning', bool $current = false ): array {
		return array(
			'key'     => $key,
			'label'   => $label,
			'url'     => $url,
			'icon'    => $icon,
			'badge'   => $badge,
			'group'   => $group,
			'current' => $current,
		);
	}

	private static function group_of( Section $section ): string {
		foreach ( self::GROUPS as $group => $slugs ) {
			if ( in_array( $section->slug, $slugs, true ) ) {
				return $group;
			}
		}
		return self::FALLBACK[ $section->group ] ?? 'activity';
	}

	private static function ordered( array $links, array $order, array $groups ): array {
		$rank = array();
		foreach ( $links as $i => $link ) {
			$at         = array_search( $link['key'], $order, true );
			$rank[ $i ] = array( (int) array_search( $link['group'], $groups, true ), false === $at ? PHP_INT_MAX : (int) $at, $i );
		}
		uksort( $rank, static fn( int $a, int $b ): int => $rank[ $a ] <=> $rank[ $b ] );
		return array_values( array_map( static fn( int $i ): array => $links[ $i ], array_keys( $rank ) ) );
	}

	private static function here( AccountViewer $viewer ): array {
		if ( ! AccountUrls::is_account_request() ) {
			return array();
		}
		$mode = AccountMode::tryFrom( Request::key( AccountUrls::MODE_ARG ) ) ?? $viewer->mode();
		$slug = Teaching::requested() ? Teaching::SLUG : Request::key( AccountUrls::SECTION_ARG );
		return array( $mode->value, '' !== $slug ? $slug : 'dashboard' );
	}

	private static function text( array $settings, string $key, string $fallback ): string {
		$value = isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) ? trim( sanitize_text_field( (string) $settings[ $key ] ) ) : '';
		return '' !== $value ? $value : $fallback;
	}

	private static function group( string $id, string $key, string $title, array $links, int $size, bool $quiet = false ): string {
		if ( array() === $links ) {
			return '';
		}
		$head  = $id . '-h-' . $key;
		$items = '';
		foreach ( $links as $link ) {
			$items .= '<li>' . self::anchor( $link, $size ) . '</li>';
		}
		return '<nav class="rooster-lms-umenu__group rooster-lms-umenu__group--' . esc_attr( $key ) . '" aria-labelledby="' . esc_attr( $head ) . '">'
			. ( '' !== $title ? '<h3 class="rooster-lms-umenu__h' . ( $quiet ? ' screen-reader-text' : '' ) . '" id="' . esc_attr( $head ) . '">' . esc_html( $title ) . '</h3>' : '' )
			. '<ul class="rooster-lms-umenu__list">' . $items . '</ul></nav>';
	}

	private static function anchor( array $link, int $size, string $extra = '' ): string {
		$tab = str_starts_with( $link['url'], admin_url() );
		return '<a class="rooster-lms-umenu__link rooster-lms-umenu__link--' . esc_attr( $link['key'] ) . esc_attr( $extra ) . '" href="' . esc_url( $link['url'] ) . '"' . ( $tab ? ' target="_blank" rel="noopener"' : '' ) . ( $link['current'] ? ' aria-current="page"' : '' ) . '>'
			. self::icon( $link['key'], $link['icon'], $size ) . '<span class="rooster-lms-umenu__label">' . esc_html( $link['label'] ) . '</span>'
			. ( $tab ? '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span>' : '' )
			. ( null !== $link['badge'] && $link['badge'] > 0 ? self::count( $link['badge'], 'inbox' === $link['group'] ? 'count' : 'badge' ) : '' )
			. '</a>';
	}

	private static function count( int $n, string $kind ): string {
		$said = 'count' === $kind
			/* translators: %s: how many (a number). */
			? sprintf( _n( '%s new item', '%s new items', $n, 'rooster-lms' ), Format::number( $n ) )
			/* translators: %s: how many (a number). */
			: sprintf( __( '%s waiting', 'rooster-lms' ), Format::number( $n ) );
		return '<span class="rooster-lms-umenu__' . $kind . '" aria-hidden="true">' . esc_html( Format::number( $n ) ) . '</span><span class="screen-reader-text"> ' . esc_html( $said ) . '</span>';
	}

	private static function resume( ?array $where ): string {
		if ( null === $where ) {
			return '';
		}
		$next = $where['next'];
		$url  = null !== $next ? $next['url'] : $where['url'];
		if ( '' === $url ) {
			return '';
		}
		$lesson = '';
		if ( null !== $next ) {
			$lesson = '' !== $next['title']
				/* translators: 1: the lesson's number in the course, 2: its title. */
				? sprintf( __( 'Lesson %1$s, %2$s', 'rooster-lms' ), Format::number( $next['number'] ), $next['title'] )
				/* translators: %s: the lesson's number in the course. */
				: sprintf( __( 'Lesson %s', 'rooster-lms' ), Format::number( $next['number'] ) );
		}
		$progress = '';
		if ( $where['total'] > 0 || $where['scoped'] ) {
			if ( $where['total'] > 0 ) {
				$value = $where['done'];
				$max   = $where['total'];
				/* translators: 1: lessons done, 2: lessons in the course ("8 of 18"). */
				$figures = sprintf( __( '%1$s of %2$s', 'rooster-lms' ), Format::number( $where['done'] ), Format::number( $where['total'] ) );
				/* translators: 1: lessons done, 2: lessons in the course. */
				$said = sprintf( _n( '%1$s of %2$s lesson done', '%1$s of %2$s lessons done', $where['total'], 'rooster-lms' ), Format::number( $where['done'] ), Format::number( $where['total'] ) );
			} else {
				$value = $where['percent'];
				$max   = 100;
				/* translators: %s: a percentage ("44%"). */
				$figures = sprintf( __( '%s%%', 'rooster-lms' ), Format::number( $where['percent'] ) );
				/* translators: %s: a percentage ("44%"). */
				$said = sprintf( __( 'Your progress: %s', 'rooster-lms' ), $figures );
			}
			$progress = '<span class="rooster-lms-umenu__resume-progress" aria-hidden="true"><progress class="rooster-lms-umenu__bar" value="' . esc_attr( (string) $value ) . '" max="' . esc_attr( (string) $max ) . '"></progress>'
				. '<span class="rooster-lms-umenu__resume-figures">' . esc_html( $figures ) . '</span></span>'
				. '<span class="screen-reader-text">' . esc_html( $said ) . '</span>';
		}
		return '<a class="rooster-lms-umenu__resume" href="' . esc_url( $url ) . '">'
			. '<span class="rooster-lms-umenu__resume-kicker">' . esc_html__( 'Where you stopped', 'rooster-lms' ) . '</span>'
			. '<span class="rooster-lms-umenu__resume-title">' . esc_html( $where['title'] ) . '</span>'
			. ( '' !== $lesson ? '<span class="rooster-lms-umenu__resume-lesson">' . esc_html( $lesson ) . '</span>' : '' )
			. $progress . '</a>';
	}

	private static function icon( string $key, string $own, int $size ): string {
		$theme = self::ICONS[ $key ][0] ?? '';
		if ( '' !== $theme && self::theme_icons() && rooster_has_icon( $theme ) ) {
			$icon = (string) rooster_icon(
				$theme,
				array(
					'width'  => $size,
					'height' => $size,
					'class'  => 'rooster-lms-umenu__glyph',
				)
			);
			if ( '' !== $icon ) {
				return $icon;
			}
		}
		$name = self::ICONS[ $key ][1] ?? ( '' !== $own ? $own : 'dot' );
		$svg  = Icons::svg( $name, 'rooster-lms-umenu__glyph' );
		return '' !== $svg ? $svg : Icons::svg( 'dot', 'rooster-lms-umenu__glyph' );
	}

	private static function theme_icons(): bool {
		return function_exists( 'rooster_icon' ) && function_exists( 'rooster_has_icon' ) && Theme::declares( 'C11' );
	}
}
