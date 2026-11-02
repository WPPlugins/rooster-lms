<?php

namespace RoosterLMS\Import\Posts;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Slug;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Persons\LinkState;
use RoosterLMS\Persons\Person;
use RoosterLMS\Persons\PersonGroup;
use RoosterLMS\Persons\PersonLink;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\Persons\Vocabulary;

defined( 'ABSPATH' ) || exit;

class Writer {

	private static ?Writer $instance = null;

	public static function get(): Writer {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public static function swap( ?Writer $writer ): void {
		self::$instance = $writer;
	}

	public function create_org( string $name, Actor $actor ): int {
		return Services::orgs()->create( $name, Slug::from_name( $name, 60, '-' ), $actor )->id;
	}

	public function org_alive( int $org_id ): bool {
		$org = $org_id > 0 ? Services::org_repo()->get( $org_id ) : null;
		return null !== $org && OrgStatus::DELETED !== $org->status;
	}

	public function create_type( string $name, Actor $actor ): int {
		return Services::person_vocabularies()->create( Vocabulary::GROUP_TYPE, $name, $actor )->id;
	}

	public function delete_type( int $id, Actor $actor ): bool {
		try {
			Services::person_vocabularies()->delete( Vocabulary::GROUP_TYPE, $id, $actor );
			return true;
		} catch ( DomainError $e ) {
			if ( ErrorCode::NOT_FOUND === $e->error ) {
				return true;
			}
			if ( ErrorCode::IN_USE === $e->error ) {
				return false;
			}
			throw $e;
		}
	}

	public function create_group( array $data, Actor $actor ): PersonGroup {
		return Services::person_groups()->create( $data, $actor );
	}

	public function update_group( int $id, array $patch, Actor $actor ): PersonGroup {
		return Services::person_groups()->update( $id, $patch, $actor );
	}

	public function delete_group( int $id, Actor $actor ): void {
		try {
			Services::person_groups()->delete( $id, $actor );
		} catch ( DomainError $e ) {
			if ( ErrorCode::NOT_FOUND !== $e->error ) {
				throw $e;
			}
		}
	}

	public function create_person( array $data, Actor $actor ): Person {
		return Services::persons()->create( $data, $actor, Names::default_language() );
	}

	public function update_person( int $id, array $patch, Actor $actor ): Person {
		return Services::persons()->update( $id, $patch, $actor, Names::default_language() );
	}

	public function delete_person( int $id, Actor $actor ): void {
		try {
			Services::persons()->delete( $id, $actor );
		} catch ( DomainError $e ) {
			if ( ErrorCode::NOT_FOUND !== $e->error ) {
				throw $e;
			}
		}
	}

	public function add_link( int $person_id, PersonTarget $type, int $target_id, Actor $actor, bool &$created = false ): PersonLink {
		list( $link, $created ) = Services::person_links()->add_tracked( $person_id, $type, $target_id, array( 'role_id' => 0 ), $actor );
		return $link;
	}

	public function remove_link( PersonLink $link, Actor $actor ): void {
		$rows = array();
		foreach ( Services::person_repo()->links_to( $link->target_type, array( $link->target_id ), null ) as $other ) {
			if ( $other->id === $link->id ) {
				continue;
			}
			$rows[] = array(
				'person_id' => $other->person_id,
				'role_id'   => $other->role_id,
				'label'     => $other->label,
				'starts_on' => $other->starts_on,
				'ends_on'   => $other->ends_on,
				'state'     => LinkState::ARCHIVED === $other->state ? 'archived' : 'active',
			);
		}
		Services::person_links()->replace_for_target( $link->target_type, $link->target_id, $rows, $actor );
	}

	public function link_account( int $person_id, int $user_id, Actor $actor ): Person {
		return Services::persons()->link_account( $person_id, $user_id, $actor );
	}

	public function texts( array $person_ids ): array {
		$out = array();
		foreach ( Services::person_texts()->texts( $person_ids, Names::default_language() ) as $id => $text ) {
			$out[ (int) $id ] = array(
				'summary' => (string) ( $text['summary'] ?? '' ),
				'cv'      => (string) ( $text['cv'] ?? '' ),
			);
		}
		return $out;
	}
}
