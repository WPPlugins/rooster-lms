<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\MemberRole;

defined( 'ABSPATH' ) || exit;

final class StaffPersons {

	public static function candidates(): array {
		$staff    = Db::col( 'SELECT DISTINCT user_id FROM %i', Db::table( 'course_staff' ) );
		$managers = Db::col( 'SELECT DISTINCT user_id FROM %i WHERE ( roles & %d ) <> 0 AND left_at IS NULL', Db::table( 'org_members' ), MemberRole::MANAGER->value );
		return array_values( array_unique( array_filter( array_map( 'intval', array_merge( $staff, $managers ) ) ) ) );
	}

	public static function ensure( array $user_ids, bool $dry = false ): array {
		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
		$out      = array(
			'created' => 0,
			'linked'  => 0,
			'skipped' => 0,
		);
		if ( array() === $user_ids ) {
			return $out;
		}
		$have = Services::person_repo()->for_users( $user_ids );
		foreach ( $user_ids as $user_id ) {
			if ( isset( $have[ $user_id ] ) ) {
				continue;
			}
			$user = get_userdata( $user_id );
			if ( ! $user instanceof \WP_User ) {
				continue;
			}
			list( $given, $family ) = self::names( $user );
			if ( '' === $family ) {
				++$out['skipped'];
				continue;
			}
			$matches = self::unlinked_matches( (string) $user->user_email, $given, $family );
			if ( count( $matches ) > 1 ) {
				++$out['skipped'];
				continue;
			}
			if ( $dry ) {
				$key = array() === $matches ? 'created' : 'linked';
				++$out[ $key ];
				continue;
			}
			try {
				if ( 1 === count( $matches ) ) {
					Services::persons()->update( $matches[0], array( 'user_id' => $user_id ), Actor::system() );
					++$out['linked'];
					continue;
				}
				Services::persons()->create(
					array(
						'user_id'     => $user_id,
						'given_name'  => $given,
						'family_name' => $family,
					),
					Actor::system()
				);
				++$out['created'];
			} catch ( DomainError $e ) {
				unset( $e );
				++$out['skipped'];
			}
		}
		return $out;
	}

	public static function unlinked_matches( string $email, string $given, string $family ): array {
		$table = Db::table( 'persons' );
		if ( '' !== trim( $email ) ) {
			$ids = Db::col( 'SELECT id FROM %i WHERE user_id IS NULL AND email = %s LIMIT 3', $table, trim( $email ) );
			if ( array() !== $ids ) {
				return array_map( 'intval', $ids );
			}
		}
		return array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE user_id IS NULL AND name_key = %s LIMIT 3', $table, PersonService::name_key( $family, $given ) ) );
	}

	public static function names( \WP_User $user ): array {
		$given  = trim( (string) $user->first_name );
		$family = trim( (string) $user->last_name );
		if ( '' !== $family ) {
			return array( $given, $family );
		}
		return PersonService::split_name( (string) $user->display_name );
	}
}
