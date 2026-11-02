<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class ManagerTitles {

	private static array $memo = array();

	public static function for_unit( int $unit_id, string $lang = '' ): array {
		$unit = $unit_id > 0 ? Services::org_unit_repo()->get( $unit_id ) : null;
		$org  = null === $unit ? null : Services::org_repo()->get( $unit->org_id );
		if ( null === $unit || null === $org ) {
			return self::neutral( $lang );
		}
		return $unit->is_root() ? self::for_org( $org, $lang ) : self::for_type( $org, $org->settings->type_mode() ? $unit->type_id : $unit->depth, $lang );
	}

	public static function for_type( Org|OrgSettings $org, int $type_id, string $lang = '' ): array {
		$lang     = self::lang( $lang );
		$settings = $org instanceof Org ? $org->settings : $org;
		$type     = $settings->type_mode() ? $settings->type( $type_id ) : null;
		if ( null === $type || ! $type->has_manager_title() ) {
			return self::neutral( $lang );
		}
		if ( ! $org instanceof Org || Names::match( $lang ) === Names::match( Names::default_language() ) ) {
			return array(
				'singular' => $type->manager_singular,
				'plural'   => $type->manager_plural,
			);
		}
		$key = 'type:' . $org->id . ':' . $type_id . ':' . $lang . ':' . md5( $type->manager_singular . "\n" . $type->manager_plural );
		if ( ! isset( self::$memo[ $key ] ) ) {
			$titles             = UnitTypes::manager_titles( $org, $lang )[ $type_id ] ?? array( $type->manager_singular, $type->manager_plural );
			self::$memo[ $key ] = array(
				'singular' => $titles[0],
				'plural'   => $titles[1],
			);
		}
		return self::$memo[ $key ];
	}

	public static function for_settings( int $org_id, OrgSettings $settings, int $type_id, int $depth = 1, string $lang = '' ): array {
		$lang    = self::lang( $lang );
		$default = Names::match( $lang ) === Names::match( Names::default_language() );
		if ( $depth <= 0 ) {
			if ( null === $settings->manager_word ) {
				return self::neutral( $lang );
			}
			$texts = $default ? array() : UnitTypes::texts_of( $org_id, $settings, $lang );
			return array(
				'singular' => (string) ( $texts['manager_word_singular'] ?? $settings->manager_word( false ) ),
				'plural'   => (string) ( $texts['manager_word_plural'] ?? $settings->manager_word( true ) ),
			);
		}
		$type = $settings->type_mode() ? $settings->type( $type_id ) : null;
		if ( null === $type || ! $type->has_manager_title() ) {
			return self::neutral( $lang );
		}
		$texts = $default ? array() : UnitTypes::texts_of( $org_id, $settings, $lang );
		return array(
			'singular' => (string) ( $texts[ 'type_' . $type->id . '_manager_singular' ] ?? $type->manager_singular ),
			'plural'   => (string) ( $texts[ 'type_' . $type->id . '_manager_plural' ] ?? $type->manager_plural ),
		);
	}

	public static function for_org( Org $org, string $lang = '' ): array {
		$lang = self::lang( $lang );
		if ( null === $org->settings->manager_word ) {
			return self::neutral( $lang );
		}
		$key = 'org:' . $org->id . ':' . $lang . ':' . md5( (string) wp_json_encode( $org->settings->manager_word ) );
		if ( ! isset( self::$memo[ $key ] ) ) {
			$default            = Names::match( $lang ) === Names::match( Names::default_language() );
			self::$memo[ $key ] = array(
				'singular' => (string) ( $default ? $org->settings->manager_word( false ) : UnitTypes::word( $org, 'manager_word', false, $lang ) ),
				'plural'   => (string) ( $default ? $org->settings->manager_word( true ) : UnitTypes::word( $org, 'manager_word', true, $lang ) ),
			);
		}
		return self::$memo[ $key ];
	}

	public static function neutral( string $lang = '' ): array {
		$lang = self::lang( $lang );
		$key  = 'neutral:' . $lang;
		if ( ! isset( self::$memo[ $key ] ) ) {
			$work               = static fn(): array => array(
				'singular' => _x( 'Manager', 'the title of the manager of a unit or an organisation', 'rooster-lms' ),
				'plural'   => _x( 'Managers', 'the title of the managers of a unit or an organisation', 'rooster-lms' ),
			);
			self::$memo[ $key ] = Names::match( $lang ) === Names::match( Switcher::current() ) ? $work() : Switcher::with( $lang, $work );
		}
		return self::$memo[ $key ];
	}

	public static function role_label( MemberRole $role, ?Org $org = null, int $unit_id = 0, string $lang = '' ): string {
		if ( MemberRole::MANAGER !== $role ) {
			return $role->label();
		}
		$title = $unit_id > 0 ? self::for_unit( $unit_id, $lang ) : ( null !== $org ? self::for_org( $org, $lang ) : null );
		return null === $title || self::is_neutral( $title, $lang ) ? $role->label() : $title['singular'];
	}

	public static function role_labels( int $mask, ?Org $org = null, int $unit_id = 0, string $lang = '' ): array {
		return array_map( static fn( MemberRole $role ): string => self::role_label( $role, $org, $unit_id, $lang ), MemberRole::from_mask( $mask ) );
	}

	public static function labels_with( int $mask, array $title, string $lang = '' ): array {
		$named = ! self::is_neutral( $title, $lang );
		return array_map( static fn( MemberRole $role ): string => MemberRole::MANAGER === $role && $named ? $title['singular'] : $role->label(), MemberRole::from_mask( $mask ) );
	}

	public static function plural_of( Org $org, int $unit_id = 0, string $lang = '' ): string {
		return ( $unit_id > 0 ? self::for_unit( $unit_id, $lang ) : self::for_org( $org, $lang ) )['plural'];
	}

	public static function is_neutral( array $title, string $lang = '' ): bool {
		return self::neutral( $lang )['singular'] === $title['singular'];
	}

	public static function forget(): void {
		self::$memo = array();
	}

	private static function lang( string $lang ): string {
		return '' !== $lang ? $lang : Switcher::current();
	}
}
