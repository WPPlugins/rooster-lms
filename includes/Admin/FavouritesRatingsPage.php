<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\MA\Screen;
use RoosterLMS\Admin\Tables\ScreenTable;
use RoosterLMS\CourseBuilder\BuilderPage;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Reports\FavouritesRatings;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Tabs;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\ExportLink;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class FavouritesRatingsPage {

	public const CAP = AdminModule::REPORT_CAP;

	public const PAGE = 'favourites_ratings';

	public static function tabs(): array {
		return array(
			'favourites' => __( 'Favourites', 'rooster-lms' ),
			'ratings'    => __( 'Ratings', 'rooster-lms' ),
		);
	}

	public static function orgs( OrgScope $scope ): array {
		$lang = Names::display_language();
		if ( $scope->is_site_wide() || $scope->can_view_all_reports() ) {
			return Services::org_repo()->names_page( 0, 500, $lang );
		}
		$ids = $scope->org_ids( OrgScope::REPORT_MASK );
		return array() === $ids ? array() : Services::org_repo()->names( $ids, $lang );
	}

	public static function view( OrgScope $scope, array $orgs ): FavouritesRatings {
		$every = $scope->is_site_wide() || $scope->can_view_all_reports();
		$org   = Request::int( 'org' );
		if ( $org > 0 && ! isset( $orgs[ $org ] ) ) {
			$org = 0;
		}
		if ( 0 === $org && ! $every ) {
			$org = (int) ( array_key_first( $orgs ) ?? 0 );
		}
		$days = Request::int( 'days' );
		return new FavouritesRatings( $scope, $org, in_array( $days, FavouritesRatings::PERIODS, true ) ? $days : 0 );
	}

	public function render(): void {
		AdminPost::require_cap( self::CAP );
		$scope = OrgScope::for_user( get_current_user_id() );
		$orgs  = self::orgs( $scope );
		$view  = self::view( $scope, $orgs );
		$tab   = Tabs::current( self::tabs(), array( 'default' => 'favourites' ) );
		Page::open( self::PAGE, array( 'class' => 'rooster-lms-favourites-ratings' ) );
		Tabs::strip(
			self::PAGE,
			self::tabs(),
			$tab,
			array(
				'label'     => __( 'Favourites and ratings sections', 'rooster-lms' ),
				'base_args' => array_filter(
					array(
						'org'  => $view->org(),
						'days' => Request::int( 'days' ),
					)
				),
			)
		);
		Card::open( self::PAGE, 'filters' );
		self::filters( $scope, $orgs, $view, $tab );
		Card::close();
		if ( ! $view->allowed() ) {
			echo wp_kses( Notices::message_html( 'error', __( 'You cannot see these figures: choose an organisation whose reports you may view.', 'rooster-lms' ) ), Kses::admin() );
			Page::close();
			return;
		}
		if ( 'ratings' === $tab ) {
			self::ratings( $view, $orgs );
		} else {
			self::favourites( $view, $orgs );
		}
		Page::close();
	}

	private static function filters( OrgScope $scope, array $orgs, FavouritesRatings $view, string $tab ): void {
		$days = Request::int( 'days' );
		echo '<form method="get" action="' . esc_url( admin_url( AdminModule::PARENT ) ) . '" class="' . esc_attr( Ui::filters_class( 'rooster-lms-report-scope' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( AdminModule::FAVOURITES_SLUG ) . '" /><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '" />';
		echo wp_kses( Ui::filter_start( __( 'Organisation', 'rooster-lms' ), 'rooster-lms-fr-org' ), Kses::admin() ) . '<select id="rooster-lms-fr-org" name="org">';
		if ( $scope->is_site_wide() || $scope->can_view_all_reports() ) {
			echo '<option value="0"' . selected( $view->org(), 0, false ) . '>' . esc_html__( 'Every organisation', 'rooster-lms' ) . '</option>';
		}
		foreach ( $orgs as $id => $name ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $view->org(), $id, false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select>' . wp_kses( Ui::filter_end(), Kses::admin() );
		$periods = array(
			0   => __( 'All time', 'rooster-lms' ),
			30  => __( 'The last 30 days', 'rooster-lms' ),
			90  => __( 'The last 90 days', 'rooster-lms' ),
			365 => __( 'The last 12 months', 'rooster-lms' ),
		);
		echo wp_kses( Ui::filter_start( __( 'Period', 'rooster-lms' ), 'rooster-lms-fr-days' ), Kses::admin() ) . '<select id="rooster-lms-fr-days" name="days">';
		foreach ( $periods as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $days, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>' . wp_kses( Ui::filter_end(), Kses::admin() );
		echo wp_kses( Ui::filter_actions( Ui::button( __( 'Show', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) ), Kses::admin() ) . '</form>';
	}

	private static function favourites( FavouritesRatings $view, array $orgs ): void {
		$fav = $view->favourites();
		Card::open( self::PAGE, 'fav_summary' );
		echo wp_kses(
			'<div class="rooster-lms-stats">'
			. Ui::stat( number_format_i18n( $fav['saves'] ), __( 'Saves', 'rooster-lms' ), 'saves' )
			. Ui::stat( number_format_i18n( $fav['courses'] ), __( 'Courses saved', 'rooster-lms' ), 'courses' )
			. Ui::stat( number_format_i18n( $fav['savers'] ), __( 'Learners with favourites', 'rooster-lms' ), 'savers' )
			. '</div>',
			Kses::admin()
		);
		Card::close();
		$titles = Screen::course_titles( array_column( $fav['top'], 'course_id' ) );
		$rows   = array();
		foreach ( $fav['top'] as $i => $c ) {
			$share  = $fav['saves'] > 0 ? round( 100 * $c['saves'] / $fav['saves'], 1 ) : 0.0;
			$title  = (string) ( $titles[ $c['course_id'] ] ?? '#' . $c['course_id'] );
			$rows[] = ScreenTable::row_of(
				'<tr data-course="' . esc_attr( (string) $c['course_id'] ) . '"><td>' . esc_html( number_format_i18n( $i + 1 ) ) . '</td><td>' . self::course_link( $c['course_id'], $title ) . '</td><td>' . esc_html( number_format_i18n( $c['saves'] ) ) . '</td><td>' . self::bar( $share ) . '</td><td>' . esc_html( number_format_i18n( $c['enrolled'] ) ) . '</td></tr>',
				array(
					'rank'     => $i + 1,
					'course'   => $title,
					'saves'    => $c['saves'],
					'share'    => $share,
					'enrolled' => $c['enrolled'],
				),
				$title
			);
		}
		Card::open( self::PAGE, 'fav_courses', array( 'flush' => true ) );
		DataTable::display(
			new ScreenTable(
				'admin.favourites-courses',
				array(
					new Column( 'rank', __( '#', 'rooster-lms' ), true, 'end', false ),
					new Column( 'course', __( 'Course', 'rooster-lms' ), true, 'start', false ),
					new Column( 'saves', __( 'Saves', 'rooster-lms' ), true, 'end' ),
					new Column( 'share', __( 'Share of the saves', 'rooster-lms' ), true ),
					new Column( 'enrolled', __( 'Enrolled after saving', 'rooster-lms' ), true, 'end' ),
				),
				$rows,
				array(
					'caption' => __( 'Most saved courses', 'rooster-lms' ),
					'empty'   => __( 'No course has been saved yet.', 'rooster-lms' ),
					'cap'     => self::CAP,
					'search'  => __( 'Search courses', 'rooster-lms' ),
					'exports' => self::exports( $view ),
				)
			)
		);
		Card::close();
		$by = $view->by_org();
		if ( 0 === $view->org() && array() !== $by ) {
			$names = self::org_names( array_keys( $by ), $orgs );
			$rows  = array();
			foreach ( $by as $org => $o ) {
				$rows[] = ScreenTable::row_of(
					'<tr data-org="' . esc_attr( (string) $org ) . '"><td>' . esc_html( $names[ $org ] ?? '#' . $org ) . '</td><td>' . esc_html( number_format_i18n( $o['saves'] ) ) . '</td><td>' . esc_html( number_format_i18n( $o['savers'] ) ) . '</td></tr>',
					array(
						'org'    => (string) ( $names[ $org ] ?? '' ),
						'saves'  => $o['saves'],
						'savers' => $o['savers'],
					),
					(string) ( $names[ $org ] ?? '' )
				);
			}
			Card::open( self::PAGE, 'fav_orgs', array( 'flush' => true ) );
			DataTable::display(
				new ScreenTable(
					'admin.favourites-orgs',
					array(
						new Column( 'org', __( 'Organisation', 'rooster-lms' ), true, 'start', false ),
						new Column( 'saves', __( 'Saves', 'rooster-lms' ), true, 'end' ),
						new Column( 'savers', __( 'Learners with favourites', 'rooster-lms' ), true, 'end' ),
					),
					$rows,
					array(
						'caption' => __( 'Favourites by organisation', 'rooster-lms' ),
						'empty'   => __( 'No member of an organisation has saved a course yet.', 'rooster-lms' ),
						'cap'     => self::CAP,
					)
				)
			);
			Card::close();
		}
	}

	private static function ratings( FavouritesRatings $view, array $orgs ): void {
		$r = $view->ratings();
		Card::open( self::PAGE, 'rate_summary' );
		echo wp_kses(
			'<div class="rooster-lms-stats">'
			. Ui::stat( number_format_i18n( $r['reviews'] ), __( 'Approved reviews', 'rooster-lms' ), 'reviews' )
			. Ui::stat( number_format_i18n( $r['courses'] ), __( 'Rated courses', 'rooster-lms' ), 'courses' )
			. Ui::stat( null === $r['average'] ? '—' : number_format_i18n( $r['average'], 2 ) . ' ★', __( 'Average rating', 'rooster-lms' ), 'average' )
			. Ui::stat( number_format_i18n( $r['reviewers'] ), __( 'Reviewers', 'rooster-lms' ), 'reviewers' )
			. '</div>',
			Kses::admin()
		);
		Card::close();

		$rows = array();
		foreach ( $r['stars'] as $star => $n ) {
			$share  = $r['reviews'] > 0 ? round( 100 * $n / $r['reviews'], 1 ) : 0.0;
			/* translators: %s: number of stars. */
			$words  = sprintf( _n( '%s star', '%s stars', $star, 'rooster-lms' ), number_format_i18n( $star ) );
			$stars  = Ui::kit_markup() && class_exists( '\Rooster\Admin\Ui' )
				? \Rooster\Admin\Ui::stars(
					$star,
					array(
						'sm'    => true,
						'label' => $words,
					)
				)
				: '<span aria-hidden="true">' . esc_html( str_repeat( '★', $star ) ) . '</span><span class="screen-reader-text">' . esc_html( $words ) . '</span>';
			$rows[] = ScreenTable::row_of(
				'<tr data-star="' . esc_attr( (string) $star ) . '"><td>' . $stars . '</td><td>' . self::bar( $share ) . '</td><td>' . esc_html( number_format_i18n( $n ) ) . '</td></tr>',
				array(
					'star'  => $star,
					'share' => $share,
					'n'     => $n,
				)
			);
		}
		Card::open( self::PAGE, 'rate_stars', array( 'flush' => true ) );
		DataTable::display(
			new ScreenTable(
				'admin.ratings-stars',
				array(
					new Column( 'star', __( 'Rating', 'rooster-lms' ), true, 'start', false ),
					new Column( 'share', __( 'Share', 'rooster-lms' ), true ),
					new Column( 'n', __( 'Reviews', 'rooster-lms' ), true, 'end' ),
				),
				$rows,
				array(
					'caption' => __( 'Reviews per star', 'rooster-lms' ),
					'empty'   => __( 'No approved review yet.', 'rooster-lms' ),
					'cap'     => self::CAP,
				)
			)
		);
		Card::close();

		$ids    = array_unique( array_merge( array_column( $r['top'], 'course_id' ), array_column( $r['lowest'], 'course_id' ), array_column( $r['most'], 'course_id' ), array_keys( $r['per_course'] ) ) );
		$titles = Screen::course_titles( $ids );
		foreach ( array(
			'rate_top'    => array( $r['top'], __( 'Top rated courses', 'rooster-lms' ), 'admin.ratings-top' ),
			'rate_lowest' => array( $r['lowest'], __( 'Lowest rated courses', 'rooster-lms' ), 'admin.ratings-lowest' ),
			'rate_most'   => array( $r['most'], __( 'Most reviewed courses', 'rooster-lms' ), 'admin.ratings-most' ),
		) as $card => list( $list, $caption, $table ) ) {
			self::course_list( $card, $table, $caption, $list, $titles, 'rate_most' === $card );
		}

		$compare = $view->comparison( $r['per_course'] );
		$org_ids = array();
		foreach ( $compare as $c ) {
			$org_ids = array_merge( $org_ids, array_keys( $c['orgs'] ) );
		}
		if ( $view->org() > 0 ) {
			$org_ids[] = $view->org();
		}
		$org_ids = array_values( array_unique( $org_ids ) );
		sort( $org_ids );
		$names   = self::org_names( $org_ids, $orgs );
		$columns = array(
			new Column( 'course', __( 'Course', 'rooster-lms' ), true, 'start', false ),
			new Column( 'all', 0 === $view->org() ? __( 'Every rating', 'rooster-lms' ) : __( 'Every rating of the course', 'rooster-lms' ), true, 'end' ),
		);
		$shown   = array_slice( $org_ids, 0, 8 );
		foreach ( $shown as $org ) {
			$columns[] = new Column( 'o' . $org, (string) ( $names[ $org ] ?? '#' . $org ), true, 'end' );
		}
		$rows = array();
		foreach ( $compare as $course => $c ) {
			$title = (string) ( $titles[ $course ] ?? '#' . $course );
			$html  = '<tr data-course="' . esc_attr( (string) $course ) . '"><td>' . self::course_link( $course, $title ) . '</td><td>' . esc_html( self::rating_text( $c['all'] ) ) . '</td>';
			$sort  = array(
				'course' => $title,
				'all'    => null === $c['all'] ? -1 : $c['all']['average'],
			);
			foreach ( $shown as $org ) {
				$cell                = $c['orgs'][ $org ] ?? null;
				$html               .= '<td>' . esc_html( self::rating_text( $cell ) ) . '</td>';
				$sort[ 'o' . $org ] = null === $cell ? -1 : $cell['average'];
			}
			$rows[] = ScreenTable::row_of( $html . '</tr>', $sort, $title );
		}
		Card::open( self::PAGE, 'rate_compare', array( 'flush' => true ) );
		if ( count( $org_ids ) > count( $shown ) ) {
			Card::note( __( 'The first eight organisations are shown side by side: choose one above to compare it with every rating, or export every organisation.', 'rooster-lms' ) );
		}
		DataTable::display(
			new ScreenTable(
				'admin.ratings-compare',
				$columns,
				$rows,
				array(
					'caption' => __( 'How each organisation rates the courses', 'rooster-lms' ),
					'empty'   => __( 'No approved review yet.', 'rooster-lms' ),
					'cap'     => self::CAP,
					'search'  => __( 'Search courses', 'rooster-lms' ),
					'exports' => self::exports( $view ),
				)
			)
		);
		Card::close();

		$by = $view->by_org();
		if ( 0 === $view->org() && array() !== $by ) {
			$names = self::org_names( array_keys( $by ), $orgs );
			$rows  = array();
			foreach ( $by as $org => $o ) {
				if ( 0 === $o['reviews'] ) {
					continue;
				}
				$rows[] = ScreenTable::row_of(
					'<tr data-org="' . esc_attr( (string) $org ) . '"><td>' . esc_html( $names[ $org ] ?? '#' . $org ) . '</td><td>' . esc_html( number_format_i18n( $o['reviews'] ) ) . '</td><td>' . esc_html( null === $o['average'] ? '—' : number_format_i18n( $o['average'], 2 ) . ' ★' ) . '</td><td>' . esc_html( number_format_i18n( $o['reviewers'] ) ) . '</td></tr>',
					array(
						'org'       => (string) ( $names[ $org ] ?? '' ),
						'reviews'   => $o['reviews'],
						'average'   => (float) ( $o['average'] ?? -1 ),
						'reviewers' => $o['reviewers'],
					),
					(string) ( $names[ $org ] ?? '' )
				);
			}
			Card::open( self::PAGE, 'rate_orgs', array( 'flush' => true ) );
			DataTable::display(
				new ScreenTable(
					'admin.ratings-orgs',
					array(
						new Column( 'org', __( 'Organisation', 'rooster-lms' ), true, 'start', false ),
						new Column( 'reviews', __( 'Approved reviews', 'rooster-lms' ), true, 'end' ),
						new Column( 'average', __( 'Average rating', 'rooster-lms' ), true, 'end' ),
						new Column( 'reviewers', __( 'Reviewers', 'rooster-lms' ), true, 'end' ),
					),
					$rows,
					array(
						'caption' => __( 'Ratings by organisation', 'rooster-lms' ),
						'empty'   => __( 'No member of an organisation has reviewed a course yet.', 'rooster-lms' ),
						'cap'     => self::CAP,
					)
				)
			);
			Card::close();
		}

		$rows = array();
		foreach ( $r['coverage'] as $depth => $n ) {
			$share  = $r['active'] > 0 ? round( 100 * $n / $r['active'], 1 ) : 0.0;
			$rows[] = ScreenTable::row_of(
				'<tr data-depth="' . esc_attr( (string) $depth ) . '"><td>' . esc_html( sprintf( /* translators: %s: number of reviews. */ _n( '%s review or more', '%s reviews or more', $depth, 'rooster-lms' ), number_format_i18n( $depth ) ) ) . '</td><td>' . esc_html( number_format_i18n( $n ) ) . '</td><td>' . self::bar( $share ) . '</td></tr>',
				array(
					'depth' => $depth,
					'n'     => $n,
					'share' => $share,
				)
			);
		}
		Card::open( self::PAGE, 'rate_coverage', array( 'flush' => true ) );
		DataTable::display(
			new ScreenTable(
				'admin.ratings-coverage',
				array(
					new Column( 'depth', __( 'Reviews', 'rooster-lms' ), true, 'start', false ),
					new Column( 'n', __( 'Courses', 'rooster-lms' ), true, 'end' ),
					new Column( 'share', __( 'Of the active courses', 'rooster-lms' ), true ),
				),
				$rows,
				array(
					'caption' => sprintf( /* translators: %s: number of active courses. */ __( 'Rating coverage of the %s active courses', 'rooster-lms' ), number_format_i18n( $r['active'] ) ),
					'cap'     => self::CAP,
				)
			)
		);
		Card::close();
	}

	private static function course_list( string $card, string $table, string $caption, array $list, array $titles, bool $any ): void {
		$rows = array();
		foreach ( $list as $i => $c ) {
			$title  = (string) ( $titles[ $c['course_id'] ] ?? '#' . $c['course_id'] );
			$rows[] = ScreenTable::row_of(
				'<tr data-course="' . esc_attr( (string) $c['course_id'] ) . '"><td>' . esc_html( number_format_i18n( $i + 1 ) ) . '</td><td>' . self::course_link( $c['course_id'], $title ) . '</td><td>' . esc_html( number_format_i18n( $c['average'], 2 ) . ' ★' ) . '</td><td>' . esc_html( number_format_i18n( $c['n'] ) ) . '</td></tr>',
				array(
					'rank'    => $i + 1,
					'course'  => $title,
					'average' => $c['average'],
					'n'       => $c['n'],
				),
				$title
			);
		}
		Card::open( self::PAGE, $card, array( 'flush' => true ) );
		DataTable::display(
			new ScreenTable(
				$table,
				array(
					new Column( 'rank', __( '#', 'rooster-lms' ), true, 'end', false ),
					new Column( 'course', __( 'Course', 'rooster-lms' ), true, 'start', false ),
					new Column( 'average', __( 'Average rating', 'rooster-lms' ), true, 'end' ),
					new Column( 'n', __( 'Reviews', 'rooster-lms' ), true, 'end' ),
				),
				$rows,
				array(
					'caption' => $caption,
					'empty'   => $any
						? __( 'No approved review yet.', 'rooster-lms' )
						/* translators: %s: the smallest number of reviews. */
						: sprintf( __( 'No course has %s approved reviews yet.', 'rooster-lms' ), number_format_i18n( FavouritesRatings::MIN_REVIEWS ) ),
					'cap'     => self::CAP,
				)
			)
		);
		Card::close();
	}

	private static function course_link( int $course, string $title ): string {
		return '<a href="' . esc_url( BuilderPage::url( $course ) ) . '">' . esc_html( $title ) . '</a>';
	}

	private static function bar( float $percent ): string {
		$text = number_format_i18n( $percent, 1 ) . '%';
		if ( \RoosterLMS\UI\Ui::kit_markup() ) {
			return \Rooster\Admin\Ui::meter( min( 100, max( 0, $percent ) ), array( 'value_text' => $text ) );
		}
		return '<span class="rooster-lms-progress" role="img" aria-label="' . esc_attr( $text ) . '" style="display:inline-block;width:8em;vertical-align:middle"><span class="rooster-lms-progress__fill" style="width:' . esc_attr( (string) min( 100, max( 0, $percent ) ) ) . '%"></span></span> <span class="rooster-lms-progress__label">' . esc_html( $text ) . '</span>';
	}

	private static function rating_text( ?array $cell ): string {
		return null === $cell || $cell['n'] <= 0 ? '—' : number_format_i18n( $cell['average'], 2 ) . ' ★ (' . number_format_i18n( $cell['n'] ) . ')';
	}

	private static function org_names( array $ids, array $orgs ): array {
		$missing = array_values( array_diff( $ids, array_keys( $orgs ) ) );
		return $orgs + ( array() === $missing ? array() : Services::org_repo()->names( $missing, Names::display_language() ) );
	}

	private static function exports( FavouritesRatings $view ): array {
		$path = add_query_arg(
			array(
				'org'  => $view->org(),
				'days' => Request::int( 'days' ),
			),
			'reports/favourites/exports'
		);
		return array(
			new ExportLink( 'csv', __( 'Export to CSV', 'rooster-lms' ), ExportLink::REST_TOKEN, $path ),
			new ExportLink( 'xlsx', __( 'Export to Excel', 'rooster-lms' ), ExportLink::REST_TOKEN, $path ),
		);
	}
}
