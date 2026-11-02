<?php

namespace RoosterLMS\Learn;

use RoosterLMS\Categories\TermRows;
use RoosterLMS\Content\Item;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Media\MediaSettings;
use RoosterLMS\Routing\Urls;

defined( 'ABSPATH' ) || exit;

final class AfterComplete {

	public const SAID = 'rl_said';

	public static function next_url( int $course_id, int $item_id ): string {
		$mode = MediaSettings::after_complete();
		if ( 'stay' === $mode ) {
			return '';
		}
		$outline = Services::curriculum_repo()->outline( $course_id );
		$next    = $outline->next_after( $item_id );
		$current = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $next || null === $current ) {
			return '';
		}
		if ( 'category' === $mode && ! self::same_group( $current, $next ) ) {
			return '';
		}
		$url = Urls::item_url( $course_id, $next->id );
		return '' === $url ? '' : add_query_arg( self::SAID, 'done-' . $item_id, $url );
	}

	public static function same_group( Item $a, Item $b ): bool {
		$posts = Services::posts()->for_objects( ObjectType::UNIT, array( $a->unit_id, $b->unit_id ), Switcher::current() );
		$ids   = array_values( array_filter( array( (int) ( $posts[ $a->unit_id ] ?? 0 ), (int) ( $posts[ $b->unit_id ] ?? 0 ) ) ) );
		$terms = array() === $ids ? array() : TermRows::object_terms_many( $ids, Taxonomies::LESSON_CATEGORY );
		$of_a  = $terms[ (int) ( $posts[ $a->unit_id ] ?? 0 ) ] ?? array();
		$of_b  = $terms[ (int) ( $posts[ $b->unit_id ] ?? 0 ) ] ?? array();
		if ( array() !== $of_a && array() !== $of_b ) {
			return array() !== array_intersect( $of_a, $of_b );
		}
		return $a->section_id === $b->section_id;
	}
}
