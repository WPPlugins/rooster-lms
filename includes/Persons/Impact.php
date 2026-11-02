<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Uses;
use RoosterLMS\Media\AttachmentRefs;

defined( 'ABSPATH' ) || exit;

final class Impact {

	public static function deleted( string $kind, int $id ): void {
		if ( $id <= 0 ) {
			return;
		}
		switch ( $kind ) {
			case Uses::ORG_UNIT:
				self::target_deleted( PersonTarget::ORG_UNIT, $id );
				return;
			case Uses::ORG:
				$groups = Services::person_groups();
				$groups->orphan( PersonTarget::ORG->value, $id, true );
				foreach ( array_map( 'intval', Db::col( 'SELECT DISTINCT g.owner_id FROM %i g JOIN %i u ON u.id = g.owner_id WHERE g.owner_type = %d AND u.org_id = %d ORDER BY g.owner_id', Db::table( 'person_groups' ), Db::table( 'org_units' ), PersonTarget::ORG_UNIT->value, $id ) ) as $unit_id ) {
					$groups->orphan( PersonTarget::ORG_UNIT->value, $unit_id, true );
				}
				return;
			case Uses::PERSON_GROUP:
				Services::person_links()->remove_target( PersonTarget::COMMITTEE, $id );
				return;
			default:
				return;
		}
	}

	public static function org_deleting( $org_id, $context = array() ): void {
		unset( $org_id );
		$units = is_array( $context ) ? (array) ( $context['unit_ids'] ?? array() ) : array();
		foreach ( PersonRepository::ids( $units ) as $unit ) {
			self::target_deleted( PersonTarget::ORG_UNIT, $unit );
		}
	}

	public static function target_deleted( PersonTarget $type, int $id ): void {
		if ( $id <= 0 ) {
			return;
		}
		Services::person_links()->remove_target( $type, $id );
		if ( $type->can_own() ) {
			Services::person_groups()->orphan( $type->value, $id );
		}
	}

	public static function target_merged( PersonTarget $type, int $from, int $into ): void {
		if ( $from <= 0 || $into <= 0 || $from === $into ) {
			return;
		}
		global $wpdb;
		$links  = Db::table( 'person_links' );
		$groups = Db::table( 'person_groups' );
		$there  = array_map( 'intval', Db::col( 'SELECT DISTINCT person_id FROM %i WHERE target_type = %d AND target_id = %d FOR UPDATE', $links, $type->value, $into ) );
		$moved  = Db::rows( 'SELECT id, person_id FROM %i WHERE target_type = %d AND target_id = %d ORDER BY position, id FOR UPDATE', $links, $type->value, $from );
		if ( array() !== $moved ) {
			$drop = array();
			foreach ( $moved as $row ) {
				if ( in_array( (int) $row['person_id'], $there, true ) ) {
					$drop[] = (int) $row['id'];
				}
			}
			if ( array() !== $drop ) {
				Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', $links )->add( SqlPart::and_in( 'id', $drop ) ) );
				Services::strings()->delete_objects( \RoosterLMS\I18n\TextObject::PERSON_LINK, $drop );
			}
			$top = (int) Db::value( 'SELECT COALESCE(MAX(position), -1) FROM %i WHERE target_type = %d AND target_id = %d FOR UPDATE', $links, $type->value, $into );
			Db::query( 'UPDATE %i SET target_id = %d, position = position + %d WHERE target_type = %d AND target_id = %d', $links, $into, $top + 1, $type->value, $from );
		}
		if ( $type->can_own() ) {
			$owned = Db::rows( 'SELECT id, slug FROM %i WHERE owner_type = %d AND owner_id = %d ORDER BY position, id FOR UPDATE', $groups, $type->value, $from );
			if ( array() !== $owned ) {
				$taken = array_map( 'strval', Db::col( 'SELECT slug FROM %i WHERE owner_type = %d AND owner_id = %d FOR UPDATE', $groups, $type->value, $into ) );
				$top   = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE owner_type = %d AND owner_id = %d FOR UPDATE', $groups, $type->value, $into );
				foreach ( $owned as $row ) {
					$slug    = \RoosterLMS\I18n\Slug::unique( (string) $row['slug'], $taken, GroupService::SLUG_MAX, '-' );
					$taken[] = $slug;
					++$top;
					Db::query( 'UPDATE %i SET owner_id = %d, slug = %s, position = %d WHERE id = %d', $groups, $into, $slug, $top, (int) $row['id'] );
				}
			}
		}
		Services::person_repo()->forget();
		PersonCaps::forget();
		Cache::bump();
	}

	public static function attachment_deleted( $attachment_id ): void {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id > 0 ) {
			AttachmentRefs::guard( 'persons', $attachment_id, static fn( int $id ) => Services::persons()->forget_attachment( $id ) );
		}
	}

	public static function counts( PersonTarget $type, int $id ): array {
		$out = array(
			'committees' => 0,
			'links'      => 0,
		);
		if ( $id <= 0 ) {
			return $out;
		}
		$groups = Db::table( 'person_groups' );
		$links  = Db::table( 'person_links' );
		if ( PersonTarget::ORG === $type ) {
			$out['committees'] = (int) Db::value( 'SELECT COUNT(*) FROM %i g LEFT JOIN %i u ON g.owner_type = %d AND u.id = g.owner_id WHERE ( g.owner_type = %d AND g.owner_id = %d ) OR u.org_id = %d', $groups, Db::table( 'org_units' ), PersonTarget::ORG_UNIT->value, PersonTarget::ORG->value, $id, $id );
			$out['links']      = (int) Db::value( 'SELECT COUNT(*) FROM %i l LEFT JOIN %i u ON l.target_type = %d AND u.id = l.target_id WHERE ( l.target_type = %d AND l.target_id = %d ) OR u.org_id = %d', $links, Db::table( 'org_units' ), PersonTarget::ORG_UNIT->value, PersonTarget::ORG->value, $id, $id );
			return $out;
		}
		if ( PersonTarget::ORG_UNIT === $type ) {
			$out['committees'] = (int) Db::value( 'SELECT COUNT(*) FROM %i g JOIN %i p ON p.descendant_id = g.owner_id WHERE g.owner_type = %d AND p.ancestor_id = %d', $groups, Db::table( 'org_unit_paths' ), PersonTarget::ORG_UNIT->value, $id );
			$out['links']      = (int) Db::value( 'SELECT COUNT(*) FROM %i l JOIN %i p ON p.descendant_id = l.target_id WHERE l.target_type = %d AND p.ancestor_id = %d', $links, Db::table( 'org_unit_paths' ), PersonTarget::ORG_UNIT->value, $id );
			return $out;
		}
		if ( $type->can_own() ) {
			$out['committees'] = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE owner_type = %d AND owner_id = %d', $groups, $type->value, $id );
		}
		$out['links'] = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE target_type = %d AND target_id = %d', $links, $type->value, $id );
		return $out;
	}

	public static function unit_lines( $lines, $org = null, $op = array(), $unit_ids = array() ) {
		unset( $org );
		$name = is_array( $op ) && is_string( $op['op'] ?? null ) ? $op['op'] : '';
		$ids  = PersonRepository::ids( is_array( $unit_ids ) ? $unit_ids : array() );
		if ( ! is_array( $lines ) || array() === $ids || ! in_array( $name, array( 'unit.archive', 'unit.delete' ), true ) ) {
			return $lines;
		}
		global $wpdb;
		$row        = Db::row(
			SqlPart::of( 'SELECT ( SELECT COUNT(*) FROM %i WHERE owner_type = %d AND owner_id', Db::table( 'person_groups' ), PersonTarget::ORG_UNIT->value )->add( Sql::in( $ids ) )->add( SqlPart::of( ' ) AS c, ( SELECT COUNT(*) FROM %i WHERE target_type = %d AND target_id', Db::table( 'person_links' ), PersonTarget::ORG_UNIT->value ) )->add( Sql::in( $ids ) )->add( ' ) AS l' )
		);
		$committees = (int) ( $row['c'] ?? 0 );
		$links      = (int) ( $row['l'] ?? 0 );
		if ( $committees + $links <= 0 ) {
			return $lines;
		}
		$lines[] = array(
			'key'   => 'persons',
			'label' => self::label( $committees, $links ),
			'count' => $committees + $links,
		);
		return $lines;
	}

	public static function label( int $committees, int $links ): string {
		$parts = array();
		if ( $committees > 0 ) {
			/* translators: %s: number of committees (Persons). */
			$parts[] = sprintf( _n( '%s committee', '%s committees', $committees, 'rooster-lms' ), number_format_i18n( $committees ) );
		}
		if ( $links > 0 ) {
			/* translators: %s: number of person links (persons shown on a unit, an organisation, a course …). */
			$parts[] = sprintf( _n( '%s person link', '%s person links', $links, 'rooster-lms' ), number_format_i18n( $links ) );
		}
		return implode( _x( ', ', 'list separator', 'rooster-lms' ), $parts );
	}

	public static function kinds(): array {
		return array( Uses::ORG, Uses::ORG_UNIT, Uses::PERSON_GROUP );
	}
}
