<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\LiveData;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Upcoming;

defined( 'ABSPATH' ) || exit;

final class LiveSessions {

	public const MAX = 50;

	public static function attributes( array $attributes ): array {
		$scope  = (string) ( $attributes['scope'] ?? 'mine' );
		$layout = (string) ( $attributes['layout'] ?? 'list' );
		return array(
			'scope'        => in_array( $scope, array( 'mine', 'course', 'org', 'all' ), true ) ? $scope : 'mine',
			'coursePost'   => max( 0, (int) ( $attributes['coursePost'] ?? 0 ) ),
			'orgId'        => max( 0, (int) ( $attributes['orgId'] ?? 0 ) ),
			'count'        => max( 1, min( self::MAX, (int) ( $attributes['count'] ?? 5 ) ) ),
			'layout'       => 'grid' === $layout ? 'grid' : 'list',
			'mode'         => 'series' === ( $attributes['mode'] ?? '' ) ? 'series' : 'upcoming',
			'categoryTerm' => max( 0, (int) ( $attributes['categoryTerm'] ?? 0 ) ),
			'editions'     => ! isset( $attributes['editions'] ) || (bool) $attributes['editions'],
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a       = self::attributes( $attributes );
		$user_id = get_current_user_id();
		$extra   = array(
			'data-scope'  => $a['scope'],
			'data-layout' => $a['layout'],
		);
		if ( 'series' === $a['mode'] ) {
			return self::series( $a, $block, $extra );
		}
		if ( $user_id <= 0 ) {
			return '<div ' . Markup::wrapper( 'live-sessions', $block, $extra ) . '>' . Markup::login_prompt( __( 'Log in to see your live sessions.', 'rooster-lms' ) ) . '</div>';
		}
		Interactivity::no_page_cache();
		$course_id = 0;
		$org_id    = 0;
		if ( 'course' === $a['scope'] ) {
			$course_id = Context::course_id( $a, $block );
			if ( $course_id <= 0 ) {
				return '';
			}
		} elseif ( 'org' === $a['scope'] ) {
			$org_id = $a['orgId'] > 0 ? $a['orgId'] : \RoosterLMS\Account\OrgChoice::for_user( $user_id );
			if ( $org_id <= 0 ) {
				return '';
			}
		}
		$entries = LiveData::upcoming( $user_id, $a['count'], $course_id, $org_id );
		return '<div ' . Markup::wrapper( 'live-sessions', $block, $extra ) . '>'
			. LiveMarkup::list( self::rows( $entries ), $a['layout'], __( 'No live session is coming up.', 'rooster-lms' ) ) . '</div>';
	}

	private static function series( array $a, ?\WP_Block $block, array $extra ): string {
		$course   = Context::course_id( $a, $block );
		$category = (int) $a['categoryTerm'] > 0 ? (int) ( Services::category_repo()->for_term( (int) $a['categoryTerm'] )?->id ?? 0 ) : 0;
		$found    = \RoosterLMS\Live\Lesson\SeriesNext::find( \RoosterLMS\Live\Lesson\SeriesNext::courses( $course, (bool) $a['editions'], $category ) );
		$extra    = array( 'data-mode' => 'series' ) + $extra;
		if ( null === $found ) {
			return '<div ' . Markup::wrapper( 'live-sessions', $block, $extra ) . '>' . Markup::notice( __( 'No live lesson is coming up.', 'rooster-lms' ) ) . '</div>';
		}
		return '<div ' . Markup::wrapper( 'live-sessions', $block, $extra ) . '>' . \RoosterLMS\Live\Lesson\SeriesNext::card( $found ) . '</div>';
	}

	public static function rows( array $entries ): string {
		if ( array() === $entries ) {
			return '';
		}
		$sessions = array();
		foreach ( $entries as $entry ) {
			$sessions[ $entry->session->id ] = $entry->session;
		}
		$sessions = array_values( $sessions );
		$titles   = LiveData::titles( $sessions );
		$links    = LiveData::links( $sessions );
		$now      = LiveData::now();
		$html     = '';
		foreach ( $entries as $entry ) {
			$id    = $entry->session->id;
			$html .= LiveMarkup::row( $entry->session, $entry->occurrence, $titles[ $id ], $links[ $id ] ?? '', true, $now );
		}
		return $html;
	}
}
