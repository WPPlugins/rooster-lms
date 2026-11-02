<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

class StaffProfiles {

	private array $persons = array();

	private array $memo = array();

	public function for_users( array $user_ids, string $lang = '' ): array {
		$user_ids = PersonRepository::ids( $user_ids );
		if ( array() === $user_ids ) {
			return array();
		}
		$lang = Names::match( '' !== $lang ? $lang : Switcher::current() );
		$lang = '' !== $lang ? $lang : Names::default_language();
		$miss = array_values( array_filter( $user_ids, fn( int $id ): bool => ! array_key_exists( $id, $this->persons ) ) );
		if ( array() !== $miss ) {
			$found = Services::person_repo()->for_users( $miss );
			foreach ( $miss as $user_id ) {
				$person                    = $found[ $user_id ] ?? null;
				$this->persons[ $user_id ] = null !== $person && $person->is_published() && $person->has_page() ? $person : null;
			}
		}
		$todo = array();
		foreach ( $user_ids as $user_id ) {
			if ( null !== $this->persons[ $user_id ] && ! isset( $this->memo[ $lang . ':' . $user_id ] ) ) {
				$todo[ $user_id ] = $this->persons[ $user_id ];
			}
		}
		if ( array() !== $todo ) {
			$defaults = array();
			foreach ( $todo as $person ) {
				$defaults[ $person->id ] = array(
					'given_name'  => $person->given_name,
					'family_name' => $person->family_name,
					'honorific'   => $person->honorific,
				);
			}
			$names = Names::default_language() === $lang ? $defaults : Services::strings()->get_many_fields( TextObject::PERSON, $defaults, $lang );
			foreach ( $todo as $user_id => $person ) {
				$parts                                = $names[ $person->id ] ?? $defaults[ $person->id ];
				$this->memo[ $lang . ':' . $user_id ] = array(
					'person_id' => $person->id,
					'url'       => Urls::profile( $person->slug, $lang ),
					'photo_id'  => (int) $person->photo_id,
					'name'      => Person::full_name( (string) $parts['given_name'], (string) $parts['family_name'], (string) $parts['honorific'] ),
				);
			}
		}
		$out = array();
		foreach ( $user_ids as $user_id ) {
			if ( isset( $this->memo[ $lang . ':' . $user_id ] ) ) {
				$out[ $user_id ] = $this->memo[ $lang . ':' . $user_id ];
			}
		}
		return $out;
	}

	public function forget(): void {
		$this->persons = array();
		$this->memo    = array();
	}
}
