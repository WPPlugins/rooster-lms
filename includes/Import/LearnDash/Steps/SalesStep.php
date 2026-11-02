<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\Woo\SalesStep as WooSalesStep;

defined( 'ABSPATH' ) || exit;

final class SalesStep extends WooSalesStep {

	public static function linked(): array {
		global $wpdb;
		$out = array();
		foreach ( Db::rows( 'SELECT post_id, meta_key, meta_value FROM %i WHERE meta_key IN (%s, %s) ORDER BY meta_id', $wpdb->postmeta, '_related_course', '_related_group' ) as $row ) {
			$value = RawReader::value( (string) $row['meta_value'] );
			$ids   = RawReader::ids( is_array( $value ) ? $value : array( $value ) );
			if ( array() === $ids ) {
				continue;
			}
			$k                                  = '_related_course' === $row['meta_key'] ? 'courses' : 'groups';
			$out[ (int) $row['post_id'] ]     ??= array(
				'courses' => array(),
				'groups'  => array(),
			);
			$out[ (int) $row['post_id'] ][ $k ] = RawReader::ids( array_merge( $out[ (int) $row['post_id'] ][ $k ], $ids ) );
		}
		return $out;
	}

	protected function products( ImportContext $c ): array {
		$linked = self::linked();
		if ( array() === $linked ) {
			return array();
		}
		$site  = LdSite::of( $c );
		$gc    = $site->group_courses();
		$below = LdSite::descendants( $site->groups_all( $c->options ) );
		$keys  = array();
		foreach ( $linked as $p ) {
			foreach ( $p['groups'] as $gid ) {
				$keys[] = 'g:' . $gid;
			}
			foreach ( $p['courses'] as $post ) {
				$keys[] = 'c:' . $post;
			}
		}
		$plans = array();
		foreach ( array_chunk( array_values( array_unique( $keys ) ), 500 ) as $chunk ) {
			foreach ( $c->ledger->get_many( 'plan', $chunk ) as $key => $entry ) {
				$plans[ (string) $key ] = $entry->object_id;
			}
		}
		$out = array();
		foreach ( $linked as $product => $p ) {
			$posts = $p['courses'];
			foreach ( $p['groups'] as $gid ) {
				foreach ( $below[ $gid ] ?? array( $gid ) as $sub ) {
					$posts = array_merge( $posts, $gc[ $sub ] ?? array() );
				}
			}
			$bundle = '';
			$plan   = 0;
			if ( 1 === count( $p['groups'] ) && array() === $p['courses'] && isset( $plans[ 'g:' . $p['groups'][0] ] ) ) {
				$bundle = 'g:' . $p['groups'][0];
				$plan   = $plans[ $bundle ];
			}
			$out[ $product ] = array(
				'posts'             => RawReader::ids( $posts ),
				'groups'            => $p['groups'],
				'plan'              => $plan,
				'bundle'            => $bundle,
				'subscription_plan' => 1 === count( $p['courses'] ) && array() === $p['groups'] ? (int) ( $plans[ 'c:' . $p['courses'][0] ] ?? 0 ) : 0,
			);
		}
		return $out;
	}
}
