<?php

namespace RoosterLMS\Persons\Render;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Persons\Person;
use RoosterLMS\Persons\PersonsModule;

defined( 'ABSPATH' ) || exit;

final class PagePerson {

	private static array $memo = array();

	private static array $links = array();

	public static function for_post( int $post_id ): ?Person {
		if ( $post_id <= 0 ) {
			return null;
		}
		if ( ! array_key_exists( $post_id, self::$memo ) ) {
			self::$memo[ $post_id ] = null;
			if ( PersonsModule::POST_TYPE === get_post_type( $post_id ) ) {
				$row = Db::row( 'SELECT p.* FROM %i op JOIN %i p ON p.id = op.object_id WHERE op.post_id = %d AND op.object_type = %d', Db::table( 'object_posts' ), Db::table( 'persons' ), $post_id, ObjectType::PERSON->value );
				if ( null !== $row ) {
					self::$memo[ $post_id ] = Person::from_row( $row );
				}
			}
		}
		return self::$memo[ $post_id ];
	}

	public static function seed( int $post_id, Person $person ): void {
		if ( $post_id > 0 ) {
			self::$memo[ $post_id ] = $person;
		}
	}

	public static function current( ?\WP_Block $block = null ): ?Person {
		$post_id = null !== $block && isset( $block->context['postId'] ) ? (int) $block->context['postId'] : 0;
		if ( $post_id > 0 && PersonsModule::POST_TYPE === get_post_type( $post_id ) ) {
			return self::for_post( $post_id );
		}
		return is_singular( PersonsModule::POST_TYPE ) ? self::for_post( (int) get_queried_object_id() ) : null;
	}

	public static function link_rows( int $person_id ): array {
		if ( ! isset( self::$links[ $person_id ] ) ) {
			self::$links[ $person_id ] = Db::rows(

					'SELECT l.*, r.name AS rl_role_name, r.position AS rl_role_rank,
						g.id AS g_id, g.slug AS g_slug, g.type_id AS g_type_id, g.owner_type AS g_owner_type, g.owner_id AS g_owner_id, g.page_id AS g_page_id, g.name AS g_name, g.html AS g_html, g.position AS g_position, g.state AS g_state
					FROM %i l
					LEFT JOIN %i r ON r.id = l.role_id
					LEFT JOIN %i g ON l.target_type = %d AND g.id = l.target_id
					WHERE l.person_id = %d AND l.state = %d
					ORDER BY l.target_type, l.position, l.id',
					Db::table( 'person_links' ),
					Db::table( 'person_roles' ),
					Db::table( 'person_groups' ),
					\RoosterLMS\Persons\PersonTarget::COMMITTEE->value,
					$person_id,
					\RoosterLMS\Persons\LinkState::ACTIVE->value

			);
		}
		return self::$links[ $person_id ];
	}

	public static function forget(): void {
		self::$memo  = array();
		self::$links = array();
	}
}
