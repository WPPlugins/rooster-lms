<?php

namespace RoosterLMS\Orgs\Registration;

use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgSettings;

defined( 'ABSPATH' ) || exit;

final class FieldRules {

	public const REASONS = array( 'reg_entry', 'reg_dup', 'reg_type', 'reg_members', 'reg_no_roles', 'reg_caps', 'reg_key', 'reg_label', 'reg_label_taken', 'reg_kind_values', 'reg_unique_max', 'reg_unique_dupes', 'reg_origin' );

	public const WARNING = 'reg_reach';

	public const CAP_STORED = 40;

	public static function check( FieldSet $set, OrgSettings $settings, array $context = array() ): array {
		$out   = array();
		$types = array();
		foreach ( $settings->types() as $type ) {
			$types[ $type->id ] = $type;
		}
		$seen = array();
		foreach ( $set->entries as $def ) {
			if ( isset( $seen[ $def->ref() ] ) ) {
				$out[] = self::problem( 'reg_dup', $def );
			}
			$seen[ $def->ref() ] = true;
			if ( FieldDef::LEVEL === $def->entry && ( ! isset( $types[ $def->type_id ] ) || $def->depth_ref === $settings->type_mode() ) ) {
				$out[] = self::problem( 'reg_type', $def );
			}
		}
		if ( $set->place_required() && array() === $types ) {
			$out[] = array( 'reason' => 'reg_type' );
		}
		foreach ( self::members( $set, $settings ) as $type_id ) {
			$out[] = array(
				'reason' => 'reg_members',
				'type'   => $type_id,
			);
		}
		if ( isset( $context['roles'] ) && 0 === (int) $context['roles'] && $set->core_required( 'job_role' ) ) {
			$out[] = array(
				'reason' => 'reg_no_roles',
				'key'    => 'job_role',
			);
		}
		$out = array_merge( $out, self::caps( $set ) );
		$labels = self::normal_set( $context['labels'] ?? self::stored_labels( $settings ) );
		$tkeys  = array();
		foreach ( $types as $type ) {
			$tkeys[ ReservedKeys::normal( $type->key ) ] = true;
		}
		$keys   = array();
		$fields = array();
		foreach ( $set->fields() as $def ) {
			$normal = ReservedKeys::normal( $def->key );
			if ( ReservedKeys::reserved( $def->key ) || isset( $tkeys[ $normal ] ) || isset( $labels[ $normal ] ) || isset( $keys[ $normal ] ) ) {
				$out[] = self::problem( 'reg_key', $def );
			}
			$keys[ $normal ] = true;
			if ( '' === trim( $def->label ) || mb_strlen( $def->label ) > FieldDef::LABEL_MAX ) {
				$out[] = self::problem( 'reg_label', $def );
			}
			$label = ReservedKeys::normal( $def->label );
			if ( ReservedKeys::reserved( $def->label ) || isset( $labels[ $label ] ) || isset( $fields[ $label ] ) ) {
				$out[] = self::problem( 'reg_label_taken', $def );
			}
			$fields[ $label ] = true;
			if ( $def->unique && 'text' === $def->kind && $def->max > FieldDef::UNIQUE_MAX ) {
				$out[] = self::problem( 'reg_unique_max', $def );
			}
		}
		$before = $context['before'] ?? null;
		if ( $before instanceof FieldSet ) {
			$org_id = (int) ( $context['org_id'] ?? 0 );
			$probe  = $context['has_values'] ?? static fn( int $field_id ): bool => $org_id > 0 && FieldValues::exists_any( $org_id, $field_id );
			foreach ( $set->fields() as $def ) {
				$was = $before->field( $def->id );
				if ( null !== $was && $was->kind !== $def->kind && $probe( $def->id ) ) {
					$out[] = self::problem( 'reg_kind_values', $def );
				}
			}
		}
		return $out;
	}

	public static function unique_dupes( Org $org, ?FieldSet $before, FieldSet $after ): array {
		$out = array();
		foreach ( self::switched_unique( $before, $after ) as $def ) {
			$count = FieldValues::duplicate_count( $org->id, $def->id );
			if ( $count > 0 ) {
				$out[] = self::problem( 'reg_unique_dupes', $def ) + array( 'count' => $count );
			}
		}
		return $out;
	}

	public static function switched_unique( ?FieldSet $before, FieldSet $after ): array {
		$out = array();
		foreach ( $after->fields() as $def ) {
			$was = $before?->field( $def->id );
			if ( $def->unique && null !== $was && ( ! $was->unique || ( $def->asked() && ! $was->asked() ) ) ) {
				$out[] = $def;
			}
		}
		return $out;
	}

	public static function members( FieldSet $set, OrgSettings $settings ): array {
		$types = array();
		foreach ( $settings->types() as $type ) {
			$types[ $type->id ] = $type;
		}
		$required = array();
		foreach ( $set->levels() as $def ) {
			if ( $def->required() ) {
				$required[ $def->type_id ] = true;
			}
		}
		$covered = static function ( int $id, array $seen ) use ( &$covered, $types, $required ): bool {
			$children = $types[ $id ]->children ?? array();
			if ( array() === $children ) {
				return false;
			}
			foreach ( $children as $child ) {
				if ( isset( $required[ $child ] ) || isset( $seen[ $child ] ) ) {
					continue;
				}
				if ( ! isset( $types[ $child ] ) || ! $covered( $child, $seen + array( $child => true ) ) ) {
					return false;
				}
			}
			return true;
		};
		$out = array();
		foreach ( $set->levels() as $def ) {
			$type = $types[ $def->type_id ] ?? null;
			if ( null !== $type && $def->asked() && ! $type->allows( Level::ALLOWS_MEMBERS ) && ! $covered( $type->id, array( $type->id => true ) ) ) {
				$out[] = $type->id;
			}
		}
		return $out;
	}

	public static function reach( FieldSet $set, OrgSettings $settings, ?array $visible = null ): array {
		$types = array();
		foreach ( $settings->types() as $type ) {
			$types[ $type->id ] = $type;
		}
		$out = array();
		foreach ( $types as $type ) {
			if ( ! $type->allows( Level::ALLOWS_MEMBERS ) || ( null !== $visible && ! isset( $visible[ $type->id ] ) ) ) {
				continue;
			}
			$def = $set->level( $type->id );
			if ( null === $def || ! $def->asked() ) {
				$out[] = array(
					'reason' => self::WARNING,
					'type'   => $type->id,
					'why'    => 'nameable',
				);
				continue;
			}
			foreach ( self::below( $types, $type->id ) as $below ) {
				$level = $set->level( $below );
				if ( null !== $level && $level->required() && ! $level->above ) {
					$out[] = array(
						'reason' => self::WARNING,
						'type'   => $type->id,
						'why'    => 'placeable',
					);
					break;
				}
			}
		}
		return $out;
	}

	private static function below( array $types, int $id ): array {
		$out  = array();
		$todo = $types[ $id ]->children ?? array();
		while ( array() !== $todo ) {
			$child = (int) array_shift( $todo );
			if ( $child === $id || isset( $out[ $child ] ) || ! isset( $types[ $child ] ) ) {
				continue;
			}
			$out[ $child ] = true;
			foreach ( $types[ $child ]->children as $next ) {
				$todo[] = $next;
			}
		}
		return array_keys( $out );
	}

	private static function caps( FieldSet $set ): array {
		$out   = array();
		$asked = 0;
		$opts  = 0;
		foreach ( $set->fields() as $def ) {
			$asked += $def->asked() ? 1 : 0;
			$opts  += count( $def->opts );
			if ( count( $def->opts ) > FieldSet::CAP_OPTS || count( $def->aka ) > FieldSet::CAP_AKA ) {
				$out[] = self::problem( 'reg_caps', $def );
			}
		}
		if ( $asked > FieldSet::CAP_FIELDS || count( $set->fields() ) > self::CAP_STORED || $opts > FieldSet::CAP_OPTS_ORG ) {
			$out[] = array( 'reason' => 'reg_caps' );
		}
		return $out;
	}

	public static function settle( FieldSet $merged, OrgSettings $settings, int $roles, array $context = array() ): array {
		$adjusted = array();
		$skipped  = array();
		$labels   = self::normal_set( $context['labels'] ?? self::stored_labels( $settings ) );
		$tkeys    = array();
		foreach ( $settings->types() as $type ) {
			$tkeys[ ReservedKeys::normal( $type->key ) ] = true;
		}
		$order = array();
		foreach ( $merged->entries as $i => $def ) {
			$order[ $i ] = FieldDef::FIELD === $def->entry && '' !== $def->origin ? 1 : 0;
		}
		$keys    = array();
		$taken   = array();
		$fields  = array();
		$stored  = 0;
		$asked   = 0;
		$opts    = 0;
		$entries = $merged->entries;
		foreach ( array( 0, 1 ) as $pass ) {
			foreach ( $entries as $i => $def ) {
				if ( null === $def || FieldDef::FIELD !== $def->entry || $order[ $i ] !== $pass ) {
					continue;
				}
				if ( $stored >= self::CAP_STORED ) {
					$skipped[]     = self::problem( 'caps', $def );
					$entries[ $i ] = null;
					continue;
				}
				++$stored;
				$changes = array();
				if ( $def->asked() && $asked >= FieldSet::CAP_FIELDS ) {
					$changes['mode'] = FieldDef::OFF;
					$skipped[]       = self::problem( 'caps', $def );
				} elseif ( $def->asked() ) {
					++$asked;
				}
				$keep = array();
				foreach ( $def->opts as $opt ) {
					if ( count( $keep ) >= FieldSet::CAP_OPTS || $opts >= FieldSet::CAP_OPTS_ORG ) {
						$skipped[] = self::problem( 'caps', $def ) + array( 'option' => (int) $opt['id'] );
						continue;
					}
					$keep[] = $opt;
					++$opts;
				}
				if ( count( $keep ) !== count( $def->opts ) ) {
					$changes['opts'] = $keep;
				}
				$key = $def->key;
				if ( ReservedKeys::reserved( $key ) || isset( $tkeys[ ReservedKeys::normal( $key ) ] ) || isset( $labels[ ReservedKeys::normal( $key ) ] ) || isset( $keys[ ReservedKeys::normal( $key ) ] ) ) {
					$key = \RoosterLMS\I18n\Slug::unique(
						$key,
						static fn( string $k ): bool => ReservedKeys::reserved( $k ) || isset( $tkeys[ ReservedKeys::normal( $k ) ] ) || isset( $labels[ ReservedKeys::normal( $k ) ] ) || isset( $keys[ ReservedKeys::normal( $k ) ] ) || isset( $taken[ $k ] ),
						FieldDef::KEY_MAX
					);
					$changes['key'] = $key;
					$adjusted[]     = self::problem( 'key', $def );
				}
				$keys[ ReservedKeys::normal( $key ) ] = true;
				$taken[ $key ]                        = true;
				$label                                = $def->label;
				if ( ReservedKeys::reserved( $label ) || isset( $labels[ ReservedKeys::normal( $label ) ] ) || isset( $fields[ ReservedKeys::normal( $label ) ] ) ) {
					for ( $n = 2; $n < 100; $n++ ) {
						$try = mb_substr( $def->label, 0, FieldDef::LABEL_MAX - 5 ) . ' (' . $n . ')';
						if ( ! isset( $labels[ ReservedKeys::normal( $try ) ] ) && ! isset( $fields[ ReservedKeys::normal( $try ) ] ) ) {
							$label = $try;
							break;
						}
					}
					$changes['label'] = $label;
					$adjusted[]       = self::problem( 'label', $def );
				}
				$fields[ ReservedKeys::normal( $label ) ] = true;
				if ( array() !== $changes ) {
					$entries[ $i ] = $def->copy( $changes );
				}
			}
		}
		$out = array();
		foreach ( $entries as $def ) {
			if ( null === $def ) {
				continue;
			}
			if ( FieldDef::CORE === $def->entry && 'job_role' === $def->core && $def->required() && 0 === $roles ) {
				$def        = $def->with_mode( FieldDef::OPTIONAL );
				$adjusted[] = array(
					'reason' => 'no_roles',
					'key'    => 'job_role',
				);
			}
			$out[] = $def;
		}
		$place = $merged->place;
		if ( $merged->place_required() && array() === $settings->types() ) {
			$place      = FieldSet::PLACE_OPTIONAL;
			$adjusted[] = array( 'reason' => 'place' );
		}
		return array(
			'set'      => $merged->with( $out, null, $place ),
			'adjusted' => $adjusted,
			'skipped'  => $skipped,
		);
	}

	private static function problem( string $reason, FieldDef $def ): array {
		return array(
			'reason' => $reason,
			'key'    => $def->sheet_key(),
		);
	}

	private static function stored_labels( OrgSettings $settings ): array {
		$out = array();
		foreach ( $settings->types() as $type ) {
			$out[] = $type->singular;
			$out[] = $type->plural;
		}
		return $out;
	}

	private static function normal_set( array $texts ): array {
		$out = array();
		foreach ( $texts as $text ) {
			$normal = ReservedKeys::normal( (string) $text );
			if ( '' !== $normal ) {
				$out[ $normal ] = true;
			}
		}
		return $out;
	}
}
