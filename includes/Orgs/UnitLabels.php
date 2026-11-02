<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class UnitLabels {

	public const INDENT = "\u{00A0}\u{00A0}\u{00A0}";

	public static function level( int $org_id, int $depth, bool $plural = false, string $lang = '' ): string {
		$labels = Levels::labels( $org_id, self::lang( $lang ), '' === $lang );
		if ( array() === $labels ) {
			$labels = '' === $lang ? Levels::default_labels() : Levels::default_labels_in( $lang );
		}
		$depth = max( 0, min( $depth, (int) max( array_keys( $labels ) ) ) );
		return (string) ( $labels[ $depth ][ $plural ? 1 : 0 ] ?? '' );
	}

	public static function counted( int $org_id, int $depth, int $count, string $lang = '' ): string {
		if ( 1 === $depth && self::plugin_words( $org_id, 1 ) ) {
			return self::in_language(
				self::lang( $lang ),
				/* translators: Label of a count of an organisation's first-level units with the default levels (HC-D20). */
				static fn(): string => _n( 'Location', 'Locations', $count, 'rooster-lms' )
			);
		}
		return self::level( $org_id, $depth, 1 !== $count, $lang );
	}

	public static function structure( int $org_id, string $lang = '' ): string {
		$org = Services::org_repo()->get( $org_id );
		if ( null !== $org && 1 === $org->settings->max_depth() ) {
			return self::level( $org_id, 1, true, $lang );
		}
		return self::in_language( self::lang( $lang ), static fn(): string => __( 'Structure', 'rooster-lms' ) );
	}

	public static function phrase( int $org_id, string $key, int $depth = 1, string $lang = '' ): string {
		$lang = self::lang( $lang );
		if ( 1 === $depth && ( $org_id <= 0 || self::plugin_words( $org_id, 1 ) ) ) {
			$natural = self::in_language( $lang, static fn(): string => self::natural( $key ) );
			if ( '' !== $natural ) {
				return $natural;
			}
		}
		$singular = $org_id > 0 ? self::level( $org_id, $depth, false, $lang ) : self::in_language( $lang, static fn(): string => Levels::default_labels()[1][0] );
		$plural   = $org_id > 0 ? self::level( $org_id, $depth, true, $lang ) : self::in_language( $lang, static fn(): string => Levels::default_labels()[1][1] );
		return self::in_language( $lang, static fn(): string => self::built( $key, $singular, $plural ) );
	}

	public static function first_level( int $org_id, string $lang = '' ): array {
		$org_id = $org_id > 0 && count( self::levels( $org_id ) ) > 1 ? $org_id : 0;
		return array(
			self::level( $org_id, 1, false, $lang ),
			self::level( $org_id, 1, true, $lang ),
			self::phrase( $org_id, 'any', 1, $lang ),
			self::phrase( $org_id, 'none', 1, $lang ),
		);
	}

	public static function paths( int $org_id, array $unit_ids, string $lang = '' ): array {
		$ids = array();
		foreach ( $unit_ids as $id ) {
			if ( (int) $id > 0 ) {
				$ids[ (int) $id ] = (int) $id;
			}
		}
		if ( array() === $ids || $org_id <= 0 ) {
			return array();
		}
		Services::org_unit_repo()->for_org( $org_id, true );
		$name_lang = '' === $lang || Strings::writes_stored( $lang ) ? '' : $lang;
		return array_filter( Services::org_unit_repo()->path_labels( array_values( $ids ), $name_lang ), static fn( string $label ): bool => '' !== $label );
	}

	public static function defaults( int $org_id ): bool {
		$org = $org_id > 0 ? Services::org_repo()->get( $org_id ) : null;
		return null === $org || $org->settings->default_levels();
	}

	public static function plugin_words( int $org_id, int $depth ): bool {
		$org = $org_id > 0 ? Services::org_repo()->get( $org_id ) : null;
		return null === $org || $org->settings->default_labels_at( $depth );
	}

	public static function levels( int $org_id ): array {
		$org = Services::org_repo()->get( $org_id );
		return null === $org ? Level::defaults() : $org->settings->levels();
	}

	public static function level_at( int $org_id, int $depth ): ?Level {
		return self::levels( $org_id )[ $depth ] ?? null;
	}

	public static function has_deeper( int $org_id, int $depth ): bool {
		return $depth + 1 <= min( OrgUnitService::MAX_DEPTH, count( self::levels( $org_id ) ) - 1 );
	}

	public static function allows( int $org_id, int $depth, int $flag ): bool {
		return self::level_at( $org_id, $depth )?->allows( $flag ) ?? false;
	}

	public static function any_level_allows( int $org_id, int $flag ): bool {
		foreach ( self::levels( $org_id ) as $level ) {
			if ( $level->depth > 0 && $level->allows( $flag ) ) {
				return true;
			}
		}
		return false;
	}

	public static function allows_unit( Org|int $org, OrgUnit|int $unit, int $flag ): bool {
		$unit = $unit instanceof OrgUnit ? $unit : Services::org_unit_repo()->get( $unit );
		if ( null === $unit ) {
			return false;
		}
		if ( $unit->is_root() && self::settings_of( $org )->type_mode() ) {
			return Level::defaults()[0]->allows( $flag );
		}
		return self::allows_type( $org, self::type_of( $org, $unit ), $flag );
	}

	public static function allows_type( Org|int $org, int $type_id, int $flag ): bool {
		$settings = self::settings_of( $org );
		if ( $settings->type_mode() ) {
			return $settings->type( $type_id )?->allows( $flag ) ?? false;
		}
		return ( self::levels_of( $org )[ $type_id ] ?? null )?->allows( $flag ) ?? false;
	}

	public static function any_type_allows( Org|int $org, int $flag ): bool {
		$settings = self::settings_of( $org );
		if ( $settings->type_mode() ) {
			foreach ( $settings->types() as $type ) {
				if ( $type->allows( $flag ) ) {
					return true;
				}
			}
			return false;
		}
		foreach ( self::levels_of( $org ) as $level ) {
			if ( $level->depth > 0 && $level->allows( $flag ) ) {
				return true;
			}
		}
		return false;
	}

	public static function type_of( Org|int $org, OrgUnit|int $unit ): int {
		$unit = $unit instanceof OrgUnit ? $unit : Services::org_unit_repo()->get( $unit );
		if ( null === $unit ) {
			return 0;
		}
		if ( self::settings_of( $org )->type_mode() ) {
			return $unit->is_root() ? 0 : $unit->type_id;
		}
		return $unit->depth;
	}

	public static function top_word( Org|int $org, bool $plural = false, string $lang = '' ): string {
		$word = UnitTypes::word( $org, 'top_word', $plural, $lang );
		if ( null !== $word && '' !== $word ) {
			return $word;
		}
		return $plural ? __( 'Organisations', 'rooster-lms' ) : __( 'Organisation', 'rooster-lms' );
	}

	public static function has_top_word( Org|int $org ): bool {
		return null !== UnitTypes::word( $org, 'top_word' );
	}

	public static function label( Org|int $org, OrgUnit|int $unit, bool $plural = false, string $lang = '' ): string {
		$org_id  = $org instanceof Org ? $org->id : $org;
		$type_id = $unit instanceof OrgUnit ? self::type_of( $org, $unit ) : $unit;
		if ( ! self::settings_of( $org )->type_mode() || $type_id <= 0 ) {
			return self::level( $org_id, $type_id, $plural, $lang );
		}
		$labels = UnitTypes::labels( $org instanceof Org ? $org : $org_id, self::lang( $lang ) );
		if ( isset( $labels[ $type_id ] ) ) {
			return $labels[ $type_id ][ $plural ? 1 : 0 ];
		}
		return self::unit_word( $org, $plural, $lang );
	}

	public static function child_types( Org|int $org, OrgUnit|int $unit ): array {
		$unit     = $unit instanceof OrgUnit ? $unit : Services::org_unit_repo()->get( $unit );
		$settings = self::settings_of( $org );
		if ( null === $unit || $unit->depth + 1 > OrgUnitService::MAX_DEPTH ) {
			return array();
		}
		if ( ! $settings->type_mode() ) {
			$child = $settings->type( $unit->depth + 1 );
			return null === $child ? array() : array( $child );
		}
		$out = array();
		if ( $unit->is_root() ) {
			foreach ( $settings->types() as $type ) {
				if ( $type->top ) {
					$out[] = $type;
				}
			}
			return $out;
		}
		foreach ( $settings->type( $unit->type_id )?->children ?? array() as $child ) {
			$type = $settings->type( $child );
			if ( null !== $type ) {
				$out[] = $type;
			}
		}
		return $out;
	}

	public static function phrase_for( Org|int $org, string $key, int $type_id, string $lang = '' ): string {
		if ( ! self::settings_of( $org )->type_mode() ) {
			return self::phrase( $org instanceof Org ? $org->id : $org, $key, $type_id, $lang );
		}
		$lang     = self::lang( $lang );
		$singular = self::label( $org, $type_id, false, $lang );
		$plural   = self::label( $org, $type_id, true, $lang );
		return self::in_language( $lang, static fn(): string => self::built( $key, $singular, $plural ) );
	}

	public static function member_column( Org|int $org, string $lang = '' ): array {
		if ( ! self::settings_of( $org )->type_mode() ) {
			return self::first_level( $org instanceof Org ? $org->id : $org, $lang );
		}
		$lang     = self::lang( $lang );
		$singular = self::unit_word( $org, false, $lang );
		$plural   = self::unit_word( $org, true, $lang );
		return array(
			$singular,
			$plural,
			self::in_language( $lang, static fn(): string => self::built( 'any', $singular, $plural ) ),
			self::in_language( $lang, static fn(): string => self::built( 'none', $singular, $plural ) ),
		);
	}

	public static function unit_word( Org|int $org, bool $plural = false, string $lang = '' ): string {
		$lang = self::lang( $lang );
		$word = UnitTypes::word( $org, 'unit_word', $plural, $lang );
		if ( null !== $word ) {
			return $word;
		}
		return self::in_language( $lang, static fn(): string => $plural ? __( 'Units', 'rooster-lms' ) : __( 'Unit', 'rooster-lms' ) );
	}

	public static function cohort_word( Org|int $org, bool $plural = false, string $lang = '' ): ?string {
		if ( null === self::settings_of( $org )->cohort_word ) {
			return null;
		}
		return UnitTypes::word( $org, 'cohort_word', $plural, self::lang( $lang ) );
	}

	public static function type_rows( Org|int $org, string $lang = '' ): array {
		$out = array();
		foreach ( self::settings_of( $org )->types() as $type ) {
			$allows = array();
			foreach ( self::flag_names() as $name => $flag ) {
				$allows[ $name ] = $type->allows( $flag );
			}
			$out[] = $type->to_array() + array(
				'label_singular' => self::label( $org, $type->id, false, $lang ),
				'label_plural'   => self::label( $org, $type->id, true, $lang ),
				'allows'         => $allows,
			);
		}
		return $out;
	}

	private static function settings_of( Org|int $org ): OrgSettings {
		if ( $org instanceof Org ) {
			return $org->settings;
		}
		return Services::org_repo()->get( $org )?->settings ?? new OrgSettings();
	}

	private static function levels_of( Org|int $org ): array {
		return $org instanceof Org ? $org->settings->levels() : self::levels( $org );
	}

	public static function depth_count( Org|int $org ): int {
		$settings = self::settings_of( $org );
		if ( ! $settings->type_mode() ) {
			return count( self::levels_of( $org ) ) - 1;
		}
		return $settings->max_depth();
	}

	public static function structure_for( Org|int $org, string $lang = '' ): string {
		$settings = self::settings_of( $org );
		if ( ! $settings->type_mode() ) {
			return self::structure( $org instanceof Org ? $org->id : $org, $lang );
		}
		$types = $settings->types();
		if ( 1 === count( $types ) && 1 === $settings->max_depth() ) {
			return self::label( $org, $types[0]->id, true, $lang );
		}
		return self::in_language( self::lang( $lang ), static fn(): string => __( 'Structure', 'rooster-lms' ) );
	}

	public static function units_phrase( Org|int $org, string $key, string $lang = '' ): string {
		if ( ! self::settings_of( $org )->type_mode() ) {
			return self::phrase( $org instanceof Org ? $org->id : $org, $key, 1, $lang );
		}
		$lang     = self::lang( $lang );
		$singular = self::unit_word( $org, false, $lang );
		$plural   = self::unit_word( $org, true, $lang );
		return self::in_language( $lang, static fn(): string => self::built( $key, $singular, $plural ) );
	}

	public static function types_at( Org|int $org, int $depth ): array {
		$settings = self::settings_of( $org );
		if ( ! $settings->type_mode() ) {
			return $depth >= 1 && null !== $settings->level( $depth ) ? array( $depth ) : array();
		}
		$at = array();
		foreach ( $settings->types() as $type ) {
			if ( $type->top ) {
				$at[ $type->id ] = $type->id;
			}
		}
		for ( $d = 1; $d < $depth && array() !== $at; $d++ ) {
			$next = array();
			foreach ( $at as $id ) {
				foreach ( $settings->type( $id )?->children ?? array() as $child ) {
					if ( null !== $settings->type( $child ) ) {
						$next[ $child ] = $child;
					}
				}
			}
			$at = $next;
		}
		ksort( $at );
		return array_values( $at );
	}

	public static function depth_label( Org|int $org, int $depth, bool $plural = false, string $lang = '' ): string {
		if ( ! self::settings_of( $org )->type_mode() ) {
			return self::level( $org instanceof Org ? $org->id : $org, $depth, $plural, $lang );
		}
		$types = self::types_at( $org, $depth );
		return 1 === count( $types ) ? self::label( $org, $types[0], $plural, $lang ) : self::unit_word( $org, $plural, $lang );
	}

	public static function depth_phrase( Org|int $org, string $key, int $depth, string $lang = '' ): string {
		if ( ! self::settings_of( $org )->type_mode() ) {
			return self::phrase( $org instanceof Org ? $org->id : $org, $key, $depth, $lang );
		}
		$types = self::types_at( $org, $depth );
		return 1 === count( $types ) ? self::phrase_for( $org, $key, $types[0], $lang ) : self::units_phrase( $org, $key, $lang );
	}

	public static function counted_for( Org|int $org, int $type_id, int $count, string $lang = '' ): string {
		if ( ! self::settings_of( $org )->type_mode() ) {
			return self::counted( $org instanceof Org ? $org->id : $org, $type_id, $count, $lang );
		}
		return self::label( $org, $type_id, 1 !== $count, $lang );
	}

	public static function depth_counted( Org|int $org, int $depth, int $count, string $lang = '' ): string {
		if ( ! self::settings_of( $org )->type_mode() ) {
			return self::counted( $org instanceof Org ? $org->id : $org, $depth, $count, $lang );
		}
		return self::depth_label( $org, $depth, 1 !== $count, $lang );
	}

	public static function classic_words( Org|int $org ): bool {
		if ( self::settings_of( $org )->type_mode() ) {
			return false;
		}
		return self::plugin_words( $org instanceof Org ? $org->id : $org, 1 );
	}

	public static function has_children_types( Org|int $org, OrgUnit|int $unit ): bool {
		$unit = $unit instanceof OrgUnit ? $unit : Services::org_unit_repo()->get( $unit );
		if ( null === $unit ) {
			return false;
		}
		if ( ! self::settings_of( $org )->type_mode() ) {
			return self::has_deeper( $org instanceof Org ? $org->id : $org, $unit->depth );
		}
		return array() !== self::child_types( $org, $unit );
	}

	public static function depth_labels( Org|int $org, string $lang = '' ): array {
		$org_id = $org instanceof Org ? $org->id : $org;
		if ( ! self::settings_of( $org )->type_mode() ) {
			return Levels::labels( $org_id, $lang );
		}
		$out   = array( 0 => array( self::label( $org, 0, false, $lang ), self::label( $org, 0, true, $lang ) ) );
		$count = self::depth_count( $org );
		for ( $depth = 1; $depth <= $count; $depth++ ) {
			$out[ $depth ] = array( self::depth_label( $org, $depth, false, $lang ), self::depth_label( $org, $depth, true, $lang ) );
		}
		return $out;
	}

	public static function units( int $org_id, ?array $scope = null, bool $archived = false, bool $root = false ): array {
		$out = array();
		foreach ( Services::org_unit_repo()->for_org( $org_id, $archived ) as $unit ) {
			if ( $unit->is_root() ) {
				if ( $root && null === $scope ) {
					$out[] = $unit;
				}
				continue;
			}
			if ( self::in_scope( $unit->id, $scope ) ) {
				$out[] = $unit;
			}
		}
		return $out;
	}

	public static function in_scope( int $unit_id, ?array $scope ): bool {
		if ( null === $scope ) {
			return true;
		}
		if ( array() === $scope || $unit_id <= 0 ) {
			return false;
		}
		return isset( OrgScope::subtrees( $scope )[ $unit_id ] );
	}

	public static function names( array $units, string $lang = '' ): array {
		$out = array();
		foreach ( $units as $unit ) {
			$out[ $unit->id ] = $unit->name;
		}
		$name_lang = '' === $lang || Strings::writes_stored( $lang ) ? '' : $lang;
		if ( '' === $name_lang || array() === $out ) {
			return $out;
		}
		$ids = array_keys( $out );
		return Services::org_unit_repo()->names( $ids, $name_lang ) + $out;
	}

	public static function options( int $org_id, array $units, string $lang = '', int $flag = 0, bool $keep_path = false ): array {
		$names = self::names( $units, $lang );
		$base  = PHP_INT_MAX;
		foreach ( $units as $unit ) {
			$base = min( $base, $unit->depth );
		}
		$out = array();
		foreach ( $units as $unit ) {
			if ( $flag > 0 && ! $keep_path && ! self::allows_unit( $org_id, $unit, $flag ) ) {
				continue;
			}
			$out[ $unit->id ] = str_repeat( self::INDENT, max( 0, $unit->depth - $base ) ) . ( $names[ $unit->id ] ?? $unit->name );
		}
		return $out;
	}

	public static function selectable( int $org_id, array $units, int $flag ): array {
		$out = array();
		foreach ( $units as $unit ) {
			if ( self::allows_unit( $org_id, $unit, $flag ) ) {
				$out[ $unit->id ] = true;
			}
		}
		return $out;
	}

	public static function path( int $unit_id, string $lang = '' ): string {
		if ( $unit_id <= 0 ) {
			return '';
		}
		$name_lang = '' === $lang || Strings::writes_stored( $lang ) ? '' : $lang;
		return (string) ( Services::org_unit_repo()->path_labels( array( $unit_id ), $name_lang )[ $unit_id ] ?? '' );
	}

	public static function level_rows( int $org_id, string $lang = '' ): array {
		$out = array();
		foreach ( self::levels( $org_id ) as $level ) {
			$out[] = $level->to_array() + array(
				'label_singular' => self::level( $org_id, $level->depth, false, $lang ),
				'label_plural'   => self::level( $org_id, $level->depth, true, $lang ),
				'allows'         => array(
					'members'   => $level->allows( Level::ALLOWS_MEMBERS ),
					'catalogue' => $level->allows( Level::ALLOWS_CATALOGUE ),
					'managers'  => $level->allows( Level::ALLOWS_MANAGERS ),
					'wallet'    => $level->allows( Level::ALLOWS_WALLET ),
				),
			);
		}
		return $out;
	}

	public static function flag_names(): array {
		return array(
			'members'   => Level::ALLOWS_MEMBERS,
			'catalogue' => Level::ALLOWS_CATALOGUE,
			'managers'  => Level::ALLOWS_MANAGERS,
			'wallet'    => Level::ALLOWS_WALLET,
		);
	}

	private static function natural( string $key ): string {
		return match ( $key ) {
			'add' => __( 'Add location', 'rooster-lms' ),
			'add_heading' => __( 'Add a location', 'rooster-lms' ),
			'new' => __( 'New location', 'rooster-lms' ),
			'any' => __( 'Any location', 'rooster-lms' ),
			'none' => __( 'No location', 'rooster-lms' ),
			'none_yet' => __( 'No locations yet.', 'rooster-lms' ),
			'by' => __( 'Members by location', 'rooster-lms' ),
			'learners' => __( 'Learners at these locations', 'rooster-lms' ),
			'name' => __( 'Location name', 'rooster-lms' ),
			'list' => __( 'Locations:', 'rooster-lms' ),
			'confirm_remove' => __( 'Remove this location? Its members keep their other details.', 'rooster-lms' ),
			'confirm_archive' => __( 'Archive this location? Members at this location lose it.', 'rooster-lms' ),
			'remove_hint' => __( 'Removing a location clears it from its members.', 'rooster-lms' ),
			'empty_hint' => __( 'Add the hotels, buildings or sites your staff work at.', 'rooster-lms' ),
			/* translators: %s: a number. */
			'kept' => __( 'Locations kept with the archived organisation: %s', 'rooster-lms' ),
			default => '',
		};
	}

	private static function built( string $key, string $singular, string $plural ): string {
		return match ( $key ) {
			/* translators: %s: the singular label of a level of the organisation's structure, e.g. "Hotel" (a button or heading: "Add Hotel"). */
			'add', 'add_heading' => sprintf( __( 'Add %s', 'rooster-lms' ), $singular ),
			/* translators: %s: the singular label of a level of the organisation's structure, e.g. "Hotel" (a field's label: "New Hotel"). */
			'new' => sprintf( __( 'New %s', 'rooster-lms' ), $singular ),
			/* translators: %s: the plural label of a level of the organisation's structure, e.g. "Hotels" (a filter's first choice: "All Hotels"). */
			'any' => sprintf( __( 'All %s', 'rooster-lms' ), $plural ),
			/* translators: %s: the singular label of a level of the organisation's structure, e.g. "Hotel" (a filter's choice: members placed at none). */
			'none' => sprintf( __( 'No %s', 'rooster-lms' ), $singular ),
			/* translators: %s: the plural label of a level of the organisation's structure, e.g. "Hotels", as written (it starts the sentence: no article or case needed). */
			'none_yet' => sprintf( __( '%s: none yet.', 'rooster-lms' ), $plural ),
			/* translators: %s: the singular label of a level of the organisation's structure, e.g. "Hotel", as written (in parentheses: no article or case needed). */
			'by' => sprintf( __( 'Members per unit (%s)', 'rooster-lms' ), $singular ),
			/* translators: %s: the plural label of a level of the organisation's structure, e.g. "Hotels", as written (in parentheses: no article or case needed). */
			'learners' => sprintf( __( 'Learners in these units (%s)', 'rooster-lms' ), $plural ),
			/* translators: %s: the singular label of a level of the organisation's structure, e.g. "Hotel" (a field's label: "Hotel name"). */
			'name' => sprintf( __( '%s name', 'rooster-lms' ), $singular ),
			/* translators: %s: the plural label of a level of the organisation's structure, e.g. "Hotels" (the start of a list: "Hotels:"). */
			'list' => sprintf( __( '%s:', 'rooster-lms' ), $plural ),
			/* translators: %s: the singular label of a level of the organisation's structure, e.g. "Hotel", as written (in parentheses: no article or case needed). */
			'confirm_remove' => sprintf( __( 'Remove this unit (%s)? Its members move to the nearest level above that takes members.', 'rooster-lms' ), $singular ),
			/* translators: %s: the singular label of a level of the organisation's structure, e.g. "Hotel", as written (in parentheses: no article or case needed). */
			'confirm_archive' => sprintf( __( 'Archive this unit (%s)? Its members move to the nearest level above that takes members.', 'rooster-lms' ), $singular ),
			/* translators: %s: the singular label of a level of the organisation's structure, e.g. "Hotel", as written (in parentheses: no article or case needed). */
			'remove_hint' => sprintf( __( 'Removing a unit (%s) moves its members to the nearest level above that takes members.', 'rooster-lms' ), $singular ),
			/* translators: %s: the plural label of a level of the organisation's structure, e.g. "Hotels", as written (in parentheses: no article or case needed). */
			'empty_hint' => sprintf( __( 'Add the units of this organisation (%s).', 'rooster-lms' ), $plural ),
			/* translators: 1: the plural label of a level of the organisation's structure, e.g. "Hotels", as written (it starts the sentence); 2: placeholder kept for a number. */
			'kept' => sprintf( __( '%1$s kept with the archived organisation: %2$s', 'rooster-lms' ), $plural, '%s' ),
			default => $singular,
		};
	}

	private static function lang( string $lang ): string {
		return '' !== $lang ? $lang : Switcher::current();
	}

	private static function in_language( string $lang, callable $work ): mixed {
		if ( '' === $lang || Names::match( $lang ) === Names::match( Switcher::current() ) ) {
			return $work();
		}
		return Switcher::with( $lang, $work );
	}
}
