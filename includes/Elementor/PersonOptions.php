<?php

namespace RoosterLMS\Elementor;

use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Collate;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Persons\GroupState;
use RoosterLMS\Persons\Person;
use RoosterLMS\Persons\PersonState;
use RoosterLMS\Persons\Render\Query;
use RoosterLMS\Persons\Vocabulary;

defined( 'ABSPATH' ) || exit;

final class PersonOptions {

	public static function for( string $source, bool $multiple ): ?array {
		if ( ! current_user_can( 'rooster_lms_pick_persons' ) && ! current_user_can( 'edit_posts' ) ) {
			return array();
		}
		$lang = Names::display_language();
		switch ( $source ) {
			case 'person':
				$list = self::persons( $lang );
				return null === $list ? null : ( $multiple ? $list : array( '0' => __( 'The person of the page', 'rooster-lms' ) ) + $list );
			case 'person_group':
				return self::committees( $lang );
			case 'person_group_type':
				return self::vocabulary( Vocabulary::GROUP_TYPE, $lang );
			case 'person_role':
				return self::vocabulary( Vocabulary::ROLE, $lang );
			case 'person_tag':
				return self::vocabulary( Vocabulary::TAG, $lang );
			case 'org_unit':
				return self::units( $lang );
			case 'category':
				return self::categories();
		}
		return array();
	}

	public static function persons( string $lang ): ?array {
		$ids = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE state = %d ORDER BY name_key, id LIMIT %d', Db::table( 'persons' ), PersonState::PUBLISHED->value, ControlMap::MAX_POSTS + 1 ) );
		if ( count( $ids ) > ControlMap::MAX_POSTS ) {
			return null;
		}
		$q = new Query( $lang );
		foreach ( Services::person_repo()->get_many( $ids ) as $person ) {
			$q->add_person( $person );
		}
		$names   = $q->names( $ids );
		$written = 'written' === \RoosterLMS\Core\Settings::get( 'person_name_order' );
		$keys    = array();
		$out     = array();
		foreach ( $names as $id => $n ) {
			$keys[ (string) $id ] = $n;
			$out[ (string) $id ]  = Person::full_name( $n['given_name'], $n['family_name'] );
		}
		uksort( $keys, static fn( $x, $y ): int => Person::compare_names( $keys[ $x ], $keys[ $y ], $written, $lang ) );
		$sorted = array();
		foreach ( array_keys( $keys ) as $id ) {
			$sorted[ (string) $id ] = $out[ (string) $id ];
		}
		return $sorted;
	}

	public static function committees( string $lang ): ?array {
		global $wpdb;
		$user  = get_current_user_id();
		$where = current_user_can( \RoosterLMS\Persons\PersonCaps::SITE_CAP ) // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster's persons capability.
			? SqlPart::of( 'g.state IN ( %d, %d )', GroupState::ACTIVE->value, GroupState::HIDDEN->value )
			: SqlPart::of( '( g.state = %d OR ( g.state = %d', GroupState::ACTIVE->value, GroupState::HIDDEN->value )->add( $user > 0 ? \RoosterLMS\Persons\Sql::managed_groups_where( $user ) : SqlPart::of( ' AND 1 = 0' ) )->add( ' ) )' );
		$rows  = Db::rows( SqlPart::of( 'SELECT g.* FROM %i g WHERE ', Db::table( 'person_groups' ) )->add( $where )->add( SqlPart::of( ' ORDER BY g.owner_type, g.owner_id, g.position, g.id LIMIT %d', ControlMap::MAX_POSTS + 1 ) ) );
		if ( count( $rows ) > ControlMap::MAX_POSTS ) {
			return null;
		}
		$q      = new Query( $lang );
		$owners = array();
		foreach ( $rows as $row ) {
			$group = \RoosterLMS\Persons\PersonGroup::from_row( $row );
			$q->add_group( $group );
			$owners[] = array( $group->owner(), $group->owner_id );
		}
		$names = $q->group_names( array_map( static fn( array $r ): int => (int) $r['id'], $rows ) );
		$own   = $q->target_names( $owners );
		$out   = array();
		foreach ( $rows as $row ) {
			$id    = (int) $row['id'];
			$owner = (string) ( $own[ (int) $row['owner_type'] . ':' . (int) $row['owner_id'] ] ?? '' );
			/* translators: 1: a committee's name, 2: its owner (an organisation, unit, course, category or the site). */
			$out[ (string) $id ] = '' !== $owner ? sprintf( __( '%1$s (%2$s)', 'rooster-lms' ), $names[ $id ] ?? $row['name'], $owner ) : (string) ( $names[ $id ] ?? $row['name'] );
		}
		return Collate::texts( $out, $lang );
	}

	public static function vocabulary( Vocabulary $vocabulary, string $lang ): array {
		$vocab = Services::person_vocabularies();
		$ids   = array_map( static fn( $item ): int => $item->id, $vocab->all( $vocabulary ) );
		$out   = array();
		foreach ( $vocab->names( $vocabulary, $ids, $lang ) as $id => $name ) {
			$out[ (string) $id ] = $name;
		}
		return Collate::texts( $out, $lang );
	}

	public static function units( string $lang ): ?array {
		global $wpdb;
		$scope = OrgScope::for_user( get_current_user_id() );
		$where = $scope->is_site_wide() ? SqlPart::of( '' ) : SqlPart::and_in( 'org_id', $scope->scoped_org_ids( \RoosterLMS\Orgs\MemberRole::MANAGER->value ) );
		if ( ! $scope->is_site_wide() && $where->is_empty() ) {
			return array();
		}
		$rows = Db::rows( SqlPart::of( 'SELECT id, org_id FROM %i WHERE state = 1 AND depth > 0', Db::table( 'org_units' ) )->add( $where )->add( SqlPart::of( ' ORDER BY org_id, depth, position, id LIMIT %d', ControlMap::MAX_POSTS + 1 ) ) );
		if ( count( $rows ) > ControlMap::MAX_POSTS ) {
			return null;
		}
		$ids   = array_map( static fn( array $r ): int => (int) $r['id'], $rows );
		$paths = Services::org_unit_repo()->path_labels( $ids, $lang, ' › ' );
		$orgs  = Services::org_repo()->names( array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['org_id'], $rows ) ) ), $lang );
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['id'] ] = trim( (string) ( $orgs[ (int) $row['org_id'] ] ?? '' ) . ' › ' . (string) ( $paths[ (int) $row['id'] ] ?? '' ), ' ›' );
		}
		return Collate::texts( $out, $lang );
	}

	public static function categories(): array {
		$out = array();
		foreach ( array(
			Taxonomies::COURSE_CATEGORY => __( 'Courses', 'rooster-lms' ),
			Taxonomies::LESSON_CATEGORY => __( 'Lessons', 'rooster-lms' ),
		) as $taxonomy => $kind ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'number'     => 1000,
					'orderby'    => 'name',
				)
			);
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( $term instanceof \WP_Term ) {
					/* translators: 1: a category's name, 2: Courses or Lessons. */
					$out[ (string) $term->term_id ] = sprintf( __( '%1$s (%2$s)', 'rooster-lms' ), $term->name, $kind );
				}
			}
		}
		return Collate::texts( $out );
	}
}
