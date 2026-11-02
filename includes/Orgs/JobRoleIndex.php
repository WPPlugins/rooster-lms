<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Slug;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class JobRoleIndex {

	public const AMBIGUOUS = -1;

	private function __construct( private readonly array $tiers ) {}

	public static function for_org( int $org_id ): self {
		$roles = Services::job_role_repo()->for_org( $org_id );
		if ( array() === $roles ) {
			return new self( array() );
		}
		$slugs = array();
		$names = array();
		foreach ( $roles as $role ) {
			$slugs[ $role->id ] = strtolower( (string) $role->slug );
			$names[ $role->id ] = (string) $role->name;
		}
		$translated = array();
		foreach ( Names::other_languages() as $lang ) {
			$translated[] = Services::strings()->translate_many( TextObject::JOB_ROLE, $names, $lang );
		}
		$tiers = array( array(), array(), array(), array() );
		$add   = static function ( int $tier, string $key, int $id ) use ( &$tiers ): void {
			if ( '' === $key ) {
				return;
			}
			if ( ! isset( $tiers[ $tier ][ $key ] ) ) {
				$tiers[ $tier ][ $key ] = $id;
			} elseif ( $tiers[ $tier ][ $key ] !== $id ) {
				$tiers[ $tier ][ $key ] = self::AMBIGUOUS;
			}
		};
		foreach ( $slugs as $id => $slug ) {
			$add( 0, $slug, $id );
		}
		foreach ( $names as $id => $name ) {
			$add( 1, Fold::fold( $name ), $id );
		}
		foreach ( $translated as $pass ) {
			foreach ( $pass as $id => $name ) {
				$add( 2, Fold::fold( (string) $name ), (int) $id );
			}
		}
		foreach ( array_merge( array( $names ), $translated ) as $pass ) {
			foreach ( $pass as $id => $name ) {
				$key = Fold::fold( Slug::transliterate( (string) $name ) );
				if ( ! isset( $tiers[1][ $key ] ) && ! isset( $tiers[2][ $key ] ) ) {
					$add( 3, $key, (int) $id );
				}
			}
		}
		return new self( $tiers );
	}

	public function find( string $value ): int {
		$value = trim( $value );
		if ( '' === $value ) {
			return 0;
		}
		$keys = array( strtolower( $value ), Fold::fold( $value ), Fold::fold( $value ), Fold::fold( $value ) );
		foreach ( $this->tiers as $tier => $map ) {
			if ( isset( $map[ $keys[ $tier ] ] ) ) {
				return $map[ $keys[ $tier ] ];
			}
		}
		return 0;
	}
}
