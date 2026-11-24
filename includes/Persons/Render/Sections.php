<?php

namespace RoosterLMS\Persons\Render;

use RoosterLMS\I18n\Format;
use RoosterLMS\Persons\PersonTarget;

defined( 'ABSPATH' ) || exit;

final class Sections {

	public const ID_TOKEN = '%%rl-persons-id%%';

	public static function finish( string $html ): string {
		return str_contains( $html, self::ID_TOKEN ) ? str_replace( self::ID_TOKEN, wp_unique_id( 'rl-persons-' ), $html ) : $html;
	}

	public static function heading( int $level, string $text, string $css_class, string $id = '', string $attrs = '' ): string {
		$level = max( 1, min( 6, $level ) );
		return '<h' . $level . ' class="' . esc_attr( $css_class ) . '"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . $attrs . '>' . esc_html( $text ) . '</h' . $level . '>';
	}

	public static function cards( array $entries, Query $q, array $a, int $nearest ): string {
		$items = '';
		$lead = 'lead' === ( $a['layout'] ?? '' );
		foreach ( $entries as $entry ) {
			$items .= Card::html( $entry, $q, $lead ? array( '@lead' => true ) + $a : $a, $nearest );
			$lead   = false;
		}
		return '<ul class="rooster-lms-persons__list" role="list">' . $items . '</ul>';
	}

	public static function count_text( int $n ): string {
		/* translators: %s: number of persons. */
		return sprintf( _nx( '%s person', '%s persons', $n, 'persons', 'rooster-lms' ), Format::number( $n ) );
	}

	public static function members_text( int $n ): string {
		/* translators: %s: number of members of a committee. */
		return sprintf( _n( '%s member', '%s members', $n, 'rooster-lms' ), Format::number( $n ) );
	}

	public static function group( array $entries, Query $q, string $group_by ): array {
		if ( 'none' === $group_by || array() === $entries ) {
			return array(
				array(
					'title'   => '',
					'entries' => $entries,
				),
			);
		}
		$groups = array();
		$titles = array();
		$other  = array();
		$refs   = array();
		foreach ( $entries as $entry ) {
			$keys = array();
			foreach ( $entry['links'] as $link ) {
				$key = '';
				if ( 'role' === $group_by ) {
					$role = $q->best_role( $entry['links'] );
					$key  = $role > 0 ? 'role:' . $role : '';
				} elseif ( PersonTarget::COMMITTEE === $link->target_type ) {
					$group = $q->group( $link->target_id );
					if ( null !== $group ) {
						if ( 'committee' === $group_by ) {
							$key = 'committee:' . $group->id;
						} elseif ( 'type' === $group_by ) {
							$key = $group->type_id > 0 ? 'type:' . $group->type_id : '';
						} else {
							$key    = 'owner:' . $group->owner_type . ':' . $group->owner_id;
							$refs[] = array( $group->owner(), $group->owner_id );
						}
					}
				} elseif ( 'owner' === $group_by ) {
					$key    = 'owner:' . $link->target_type->value . ':' . $link->target_id;
					$refs[] = array( $link->target_type, $link->target_id );
				}
				if ( '' !== $key && ! in_array( $key, $keys, true ) ) {
					$keys[] = $key;
				}
			}
			if ( array() === $keys ) {
				$other[] = $entry;
			}
			foreach ( $keys as $key ) {
				$groups[ $key ][] = $entry;
			}
		}
		$ids = array();
		foreach ( array_keys( $groups ) as $key ) {
			$parts              = explode( ':', $key );
			$ids[ $parts[0] ][] = (int) $parts[1];
		}
		if ( isset( $ids['committee'] ) ) {
			foreach ( $q->group_names( $ids['committee'] ) as $id => $name ) {
				$titles[ 'committee:' . $id ] = $name;
			}
		}
		if ( isset( $ids['type'] ) ) {
			foreach ( $q->type_names( $ids['type'] ) as $id => $name ) {
				$titles[ 'type:' . $id ] = $name;
			}
		}
		if ( isset( $ids['role'] ) ) {
			foreach ( $ids['role'] as $id ) {
				$titles[ 'role:' . $id ] = $q->role_name( $id );
			}
		}
		if ( array() !== $refs ) {
			foreach ( $q->target_names( $refs ) as $key => $name ) {
				$titles[ 'owner:' . $key ] = $name;
			}
		}
		$out = array();
		if ( 'role' === $group_by ) {
			$ranks = $q->roles();
			uksort( $groups, static fn( string $x, string $y ): int => ( $ranks[ (int) substr( $x, 5 ) ]['rank'] ?? PHP_INT_MAX ) <=> ( $ranks[ (int) substr( $y, 5 ) ]['rank'] ?? PHP_INT_MAX ) );
		}
		foreach ( $groups as $key => $list ) {
			$out[] = array(
				'title'   => (string) ( $titles[ $key ] ?? '' ),
				'entries' => $list,
			);
		}
		if ( array() !== $other ) {
			$out[] = array(
				'title'   => _x( 'Others', 'persons without a role or committee in a grouped list', 'rooster-lms' ),
				'entries' => $other,
			);
		}
		return $out;
	}
}
