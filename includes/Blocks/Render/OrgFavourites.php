<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\OrgView;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Reports\FavouritesRatings;
use RoosterLMS\UI\Assets;

defined( 'ABSPATH' ) || exit;

final class OrgFavourites {

	public const BLOCK = 'org-favourites';

	public const TAB = 'favourites';

	public const DAYS_ARG = 'rl_days';

	public const TOP = 10;

	public static function tab( $tabs ) {
		if ( ! is_array( $tabs ) || isset( $tabs[ self::TAB ] ) ) {
			return $tabs;
		}
		$tabs[ self::TAB ] = array(
			'label'  => __( 'Favourites and ratings', 'rooster-lms' ),
			'access' => 'reports',
			'render' => array( self::class, 'render_tab' ),
		);
		return $tabs;
	}

	public static function render_tab( int $org_id ): string {
		return self::render( array( 'orgId' => $org_id ) );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$ctx = OrgView::open( self::BLOCK, $attributes, $block, false );
		if ( is_string( $ctx ) ) {
			return $ctx;
		}
		$days = Request::int( self::DAYS_ARG );
		$days = in_array( $days, FavouritesRatings::PERIODS, true ) ? $days : 0;
		$view = new FavouritesRatings( $ctx->scope, $ctx->org->id, $days );
		$fav  = $view->favourites();
		$r    = $view->ratings();
		$cmp  = $view->comparison( $r['per_course'] );
		$ids  = array_values( array_unique( array_merge( array_column( $fav['top'], 'course_id' ), array_keys( $r['per_course'] ) ) ) );
		$info = array() === $ids ? array() : Services::posts()->titles( ObjectType::COURSE, $ids, Switcher::current() );

		$html  = '<h3>' . esc_html__( 'Favourites and ratings', 'rooster-lms' ) . '</h3>'
			. '<p>' . esc_html__( 'Which courses your learners save to their favourites and how they rate them.', 'rooster-lms' ) . '</p>'
			. self::periods( $days );
		$html .= '<ul class="rooster-lms-stats rooster-lms-org-favourites__tiles">'
			. self::tile( 'saves', $fav['saves'], __( 'Saves', 'rooster-lms' ) )
			. self::tile( 'courses_saved', $fav['courses'], __( 'Courses saved', 'rooster-lms' ) )
			. self::tile( 'savers', $fav['savers'], __( 'Learners with favourites', 'rooster-lms' ) )
			. self::tile( 'reviews', $r['reviews'], __( 'Approved reviews', 'rooster-lms' ) )
			. self::tile( 'average', null === $r['average'] ? '—' : number_format_i18n( $r['average'], 2 ) . ' ★', __( 'Average rating', 'rooster-lms' ) )
			. self::tile( 'reviewers', $r['reviewers'], __( 'Reviewers', 'rooster-lms' ) )
			. '</ul>';

		$rows = '';
		foreach ( array_slice( $fav['top'], 0, self::TOP ) as $i => $c ) {
			$share = $fav['saves'] > 0 ? round( 100 * $c['saves'] / $fav['saves'], 1 ) : 0.0;
			$rows .= '<tr data-course="' . esc_attr( (string) $c['course_id'] ) . '"><td>' . esc_html( Format::number( $i + 1 ) ) . '</td><th scope="row">' . self::course( $c['course_id'], $info ) . '</th><td>' . esc_html( Format::number( $c['saves'] ) ) . '</td><td>' . self::bar( $share ) . '</td><td>' . esc_html( Format::number( $c['enrolled'] ) ) . '</td></tr>';
		}
		$html .= self::table(
			'saved',
			__( 'Most saved courses', 'rooster-lms' ),
			array( __( '#', 'rooster-lms' ), __( 'Course', 'rooster-lms' ), __( 'Saves', 'rooster-lms' ), __( 'Share of the saves', 'rooster-lms' ), __( 'Enrolled after saving', 'rooster-lms' ) ),
			$rows,
			__( 'None of your learners has saved a course yet.', 'rooster-lms' ),
			'1 3 5'
		);

		$rows = '';
		foreach ( $r['stars'] as $star => $n ) {
			$share = $r['reviews'] > 0 ? round( 100 * $n / $r['reviews'], 1 ) : 0.0;
			$rows .= '<tr data-star="' . esc_attr( (string) $star ) . '"><th scope="row"><span aria-hidden="true">' . esc_html( str_repeat( '★', $star ) ) . '</span><span class="screen-reader-text">' . esc_html( sprintf( /* translators: %s: number of stars. */ _n( '%s star', '%s stars', $star, 'rooster-lms' ), Format::number( $star ) ) ) . '</span></th><td>' . self::bar( $share ) . '</td><td>' . esc_html( Format::number( $n ) ) . '</td></tr>';
		}
		$html .= self::table(
			'stars',
			__( 'Reviews per star', 'rooster-lms' ),
			array( __( 'Rating', 'rooster-lms' ), __( 'Share', 'rooster-lms' ), __( 'Reviews', 'rooster-lms' ) ),
			$r['reviews'] > 0 ? $rows : '',
			__( 'None of your learners has reviewed a course yet.', 'rooster-lms' ),
			'3'
		);

		/* translators: %s: the smallest number of reviews. */
		$few = sprintf( __( 'No course has %s approved reviews from your learners yet.', 'rooster-lms' ), Format::number( FavouritesRatings::MIN_REVIEWS ) );
		foreach ( array(
			'top'    => array( $r['top'], __( 'Top rated courses', 'rooster-lms' ) ),
			'lowest' => array( $r['lowest'], __( 'Lowest rated courses', 'rooster-lms' ) ),
		) as $key => list( $list, $caption ) ) {
			$rows = '';
			foreach ( array_slice( $list, 0, self::TOP ) as $i => $c ) {
				$rows .= '<tr data-course="' . esc_attr( (string) $c['course_id'] ) . '"><td>' . esc_html( Format::number( $i + 1 ) ) . '</td><th scope="row">' . self::course( $c['course_id'], $info ) . '</th><td>' . esc_html( number_format_i18n( $c['average'], 2 ) . ' ★' ) . '</td><td>' . esc_html( Format::number( $c['n'] ) ) . '</td></tr>';
			}
			$html .= self::table( $key, $caption, array( __( '#', 'rooster-lms' ), __( 'Course', 'rooster-lms' ), __( 'Average rating', 'rooster-lms' ), __( 'Reviews', 'rooster-lms' ) ), $rows, $few, '1 3 4' );
		}

		$rows = '';
		foreach ( $cmp as $course => $c ) {
			$mine  = $c['orgs'][ $ctx->org->id ] ?? null;
			$rows .= '<tr data-course="' . esc_attr( (string) $course ) . '"><th scope="row">' . self::course( $course, $info ) . '</th><td>' . esc_html( self::rating( $mine ) ) . '</td><td>' . esc_html( self::rating( $c['all'] ) ) . '</td></tr>';
		}
		$html .= self::table(
			'compare',
			__( 'Your learners beside every rating', 'rooster-lms' ),
			array( __( 'Course', 'rooster-lms' ), __( 'Your learners', 'rooster-lms' ), __( 'Every rating of the course', 'rooster-lms' ) ),
			$rows,
			__( 'None of your learners has reviewed a course yet.', 'rooster-lms' ),
			'2 3'
		);

		Assets::enqueue_styles();
		return '<div ' . Markup::wrapper( self::BLOCK, $block, array( 'class' => 'rooster-lms-report' ) ) . '>' . $html . '</div>';
	}

	private static function periods( int $days ): string {
		$labels = array(
			0   => __( 'All time', 'rooster-lms' ),
			30  => __( 'The last 30 days', 'rooster-lms' ),
			90  => __( 'The last 90 days', 'rooster-lms' ),
			365 => __( 'The last 12 months', 'rooster-lms' ),
		);
		$items  = '';
		foreach ( FavouritesRatings::PERIODS as $period ) {
			$url    = 0 === $period ? Request::url( array(), array( self::DAYS_ARG ) ) : Request::url( array( self::DAYS_ARG => $period ) );
			$items .= '<li data-view="' . esc_attr( (string) $period ) . '"><a href="' . esc_url( $url ) . '"' . ( $period === $days ? ' aria-current="page"' : '' ) . '>' . esc_html( $labels[ $period ] ?? (string) $period ) . '</a></li>';
		}
		return '<nav class="rooster-lms-tabs rooster-lms-org-portal__views" aria-label="' . esc_attr__( 'Period', 'rooster-lms' ) . '"><ul>' . $items . '</ul></nav>';
	}

	private static function tile( string $key, int|string $value, string $label ): string {
		$text = is_int( $value ) ? Format::number( $value ) : $value;
		return '<li class="rooster-lms-stat" data-count="' . esc_attr( $key ) . '" data-value="' . esc_attr( (string) $value ) . '"><strong class="rooster-lms-stat__value">' . esc_html( $text ) . '</strong> <span class="rooster-lms-stat__label">' . esc_html( $label ) . '</span></li>';
	}

	private static function table( string $key, string $caption, array $heads, string $rows, string $none, string $num_cols ): string {
		$html = '<section class="rooster-lms-org-favourites__list" data-rl-list="' . esc_attr( $key ) . '"><h4>' . esc_html( $caption ) . '</h4>';
		if ( '' === $rows ) {
			return $html . '<p class="rooster-lms-empty">' . esc_html( $none ) . '</p></section>';
		}
		$html .= '<div class="rooster-lms-table__scroll rooster-lms-report__table-wrap"><table class="rooster-lms-table rooster-lms-report__table" data-rl-num="' . esc_attr( $num_cols ) . '"><thead><tr>';
		foreach ( $heads as $head ) {
			$html .= '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		return $html . '</tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
	}

	private static function course( int $course, array $info ): string {
		$title = (string) ( $info[ $course ]['title'] ?? '#' . $course );
		$post  = (int) ( $info[ $course ]['post_id'] ?? 0 );
		$url   = $post > 0 ? (string) get_permalink( $post ) : '';
		return '' === $url ? esc_html( $title ) : '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>';
	}

	private static function bar( float $percent ): string {
		$text = number_format_i18n( $percent, 1 ) . '%';
		return '<span class="rooster-lms-progress" role="img" aria-label="' . esc_attr( $text ) . '"><span class="rooster-lms-progress__fill" style="width:' . esc_attr( (string) min( 100, max( 0, $percent ) ) ) . '%"></span></span> <span class="rooster-lms-progress__label">' . esc_html( $text ) . '</span>';
	}

	private static function rating( ?array $cell ): string {
		return null === $cell || $cell['n'] <= 0 ? '—' : number_format_i18n( $cell['average'], 2 ) . ' ★ (' . Format::number( $cell['n'] ) . ')';
	}
}
