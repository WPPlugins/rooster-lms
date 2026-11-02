<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

class PersonRepository {

	private array $persons = array();

	private array $groups = array();

	public function get( int $id ): ?Person {
		return $this->get_many( array( $id ) )[ $id ] ?? null;
	}

	public function get_many( array $ids ): array {
		$ids  = self::ids( $ids );
		$miss = array_values( array_filter( $ids, fn( int $id ): bool => ! array_key_exists( $id, $this->persons ) ) );
		if ( array() !== $miss ) {
			global $wpdb;
			foreach ( $miss as $id ) {
				$this->persons[ $id ] = null;
			}
			foreach ( Db::rows( SqlPart::of( 'SELECT * FROM %i WHERE 1 = 1', Db::table( 'persons' ) )->add( SqlPart::and_in( 'id', $miss ) ) ) as $row ) {
				$person                       = Person::from_row( $row );
				$this->persons[ $person->id ] = $person;
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( null !== $this->persons[ $id ] ) {
				$out[ $id ] = $this->persons[ $id ];
			}
		}
		return $out;
	}

	public function by_slug( string $slug ): ?Person {
		$row = '' === $slug ? null : Db::row( 'SELECT * FROM %i WHERE slug = %s', Db::table( 'persons' ), $slug );
		return null === $row ? null : $this->remember( Person::from_row( $row ) );
	}

	public function by_user( int $user_id ): ?Person {
		return $this->for_users( array( $user_id ) )[ $user_id ] ?? null;
	}

	public function for_users( array $user_ids ): array {
		$user_ids = self::ids( $user_ids );
		if ( array() === $user_ids ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT * FROM %i WHERE 1 = 1', Db::table( 'persons' ) )->add( SqlPart::and_in( 'user_id', $user_ids ) ) ) as $row ) {
			$person = $this->remember( Person::from_row( $row ) );
			if ( null !== $person->user_id ) {
				$out[ $person->user_id ] = $person;
			}
		}
		return $out;
	}

	public function links_of( int $person_id ): array {
		return self::links( Db::rows( 'SELECT * FROM %i WHERE person_id = %d ORDER BY target_type, target_id, position, id', Db::table( 'person_links' ), $person_id ) );
	}

	public function links_to( PersonTarget $type, array $target_ids, ?LinkState $state = LinkState::ACTIVE ): array {
		$target_ids = self::ids( $target_ids );
		if ( array() === $target_ids ) {
			return array();
		}
		global $wpdb;
		$sql   = SqlPart::of( 'SELECT * FROM %i WHERE target_type = %d', Db::table( 'person_links' ), $type->value )->add( SqlPart::and_in( 'target_id', $target_ids ) )->add( null === $state ? SqlPart::of( '' ) : SqlPart::of( ' AND state = %d', $state->value ) );
		$links = self::links( Db::rows( $sql->add( ' ORDER BY position, id' ) ) );
		$order = array_flip( $target_ids );
		usort( $links, static fn( PersonLink $a, PersonLink $b ): int => array( $order[ $a->target_id ], $a->position, $a->id ) <=> array( $order[ $b->target_id ], $b->position, $b->id ) );
		return $links;
	}

	public function group( int $id ): ?PersonGroup {
		return $this->groups( array( $id ) )[ $id ] ?? null;
	}

	public function groups( array $ids ): array {
		$ids  = self::ids( $ids );
		$miss = array_values( array_filter( $ids, fn( int $id ): bool => ! array_key_exists( $id, $this->groups ) ) );
		if ( array() !== $miss ) {
			global $wpdb;
			foreach ( $miss as $id ) {
				$this->groups[ $id ] = null;
			}
			foreach ( Db::rows( SqlPart::of( 'SELECT * FROM %i WHERE 1 = 1', Db::table( 'person_groups' ) )->add( SqlPart::and_in( 'id', $miss ) ) ) as $row ) {
				$group                      = PersonGroup::from_row( $row );
				$this->groups[ $group->id ] = $group;
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( null !== $this->groups[ $id ] ) {
				$out[ $id ] = $this->groups[ $id ];
			}
		}
		return $out;
	}

	public function groups_of( int $owner_type, array $owner_ids, array $states = array( GroupState::ACTIVE, GroupState::HIDDEN ), array $type_ids = array() ): array {
		$owner_ids = array_values( array_unique( array_map( 'intval', $owner_ids ) ) );
		if ( array() === $owner_ids ) {
			return array();
		}
		global $wpdb;
		$sql    = SqlPart::of( 'SELECT * FROM %i WHERE owner_type = %d', Db::table( 'person_groups' ), $owner_type )->add( SqlPart::and_in( 'owner_id', $owner_ids ) )->add( SqlPart::and_in( 'state', array_map( static fn( GroupState $s ): int => $s->value, $states ) ) )->add( SqlPart::and_in( 'type_id', self::ids( $type_ids ) ) );
		$groups = array();
		foreach ( Db::rows( $sql->add( ' ORDER BY position, id' ) ) as $row ) {
			$group                      = PersonGroup::from_row( $row );
			$this->groups[ $group->id ] = $group;
			$groups[]                   = $group;
		}
		$order = array_flip( $owner_ids );
		usort( $groups, static fn( PersonGroup $a, PersonGroup $b ): int => array( $order[ $a->owner_id ] ?? 0, $a->position, $a->id ) <=> array( $order[ $b->owner_id ] ?? 0, $b->position, $b->id ) );
		return $groups;
	}

	public function groups_of_types( array $type_ids, array $states = array( GroupState::ACTIVE, GroupState::HIDDEN ) ): array {
		$type_ids = self::ids( $type_ids );
		if ( array() === $type_ids ) {
			return array();
		}
		global $wpdb;
		$sql    = SqlPart::of( 'SELECT * FROM %i WHERE 1 = 1', Db::table( 'person_groups' ) )->add( SqlPart::and_in( 'type_id', $type_ids ) )->add( SqlPart::and_in( 'state', array_map( static fn( GroupState $s ): int => $s->value, $states ) ) );
		$groups = array();
		foreach ( Db::rows( $sql->add( ' ORDER BY owner_type, owner_id, position, id' ) ) as $row ) {
			$group                      = PersonGroup::from_row( $row );
			$this->groups[ $group->id ] = $group;
			$groups[]                   = $group;
		}
		return $groups;
	}

	public function files_of( array $person_ids ): array {
		$person_ids = self::ids( $person_ids );
		if ( array() === $person_ids ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT * FROM %i WHERE 1 = 1', Db::table( 'person_files' ) )->add( SqlPart::and_in( 'person_id', $person_ids ) )->add( ' ORDER BY person_id, position, id' ) ) as $row ) {
			$file                      = PersonFile::from_row( $row );
			$out[ $file->person_id ][] = $file;
		}
		return $out;
	}

	public function tags_of( array $person_ids ): array {
		$person_ids = self::ids( $person_ids );
		if ( array() === $person_ids ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT person_id, tag_id FROM %i WHERE 1 = 1', Db::table( 'person_tag_map' ) )->add( SqlPart::and_in( 'person_id', $person_ids ) )->add( ' ORDER BY person_id, position, tag_id' ) ) as $row ) {
			$out[ (int) $row['person_id'] ][] = (int) $row['tag_id'];
		}
		return $out;
	}

	public function post_ids( int $person_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT post_id, lang FROM %i WHERE object_type = %d AND object_id = %d ORDER BY lang', Db::table( 'object_posts' ), ObjectType::PERSON->value, $person_id ) as $row ) {
			$out[ (string) $row['lang'] ] = (int) $row['post_id'];
		}
		return $out;
	}

	public function person_for_post( int $post_id ): int {
		return (int) Db::value( 'SELECT object_id FROM %i WHERE post_id = %d AND object_type = %d', Db::table( 'object_posts' ), $post_id, ObjectType::PERSON->value );
	}

	public function forget(): void {
		$this->persons = array();
		$this->groups  = array();
	}

	private function remember( Person $person ): Person {
		$this->persons[ $person->id ] = $person;
		return $person;
	}

	private static function links( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$link = PersonLink::from_row( $row );
			if ( null !== $link ) {
				$out[] = $link;
			}
		}
		return $out;
	}

	public static function ids( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}
}
