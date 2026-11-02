<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Persons\LinkService;
use RoosterLMS\Persons\Person;
use RoosterLMS\Persons\PersonCaps;
use RoosterLMS\Persons\PersonGroup;
use RoosterLMS\Persons\PersonLink;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\Persons\Targets;
use RoosterLMS\Persons\Urls;
use RoosterLMS\Persons\VocabItem;
use RoosterLMS\Persons\Vocabulary;

defined( 'ABSPATH' ) || exit;

final class PersonShapes {

	public const NAME_FIELDS = array( 'given_name', 'family_name', 'honorific', 'headline' );

	public static function actor(): Actor {
		$user = get_current_user_id();
		return Users::can( $user, PersonCaps::SITE_CAP ) ? Actor::admin( $user ) : Actor::manager( $user );
	}

	public static function names( array $persons, string $lang ): array {
		$defaults = array();
		foreach ( $persons as $person ) {
			$defaults[ $person->id ] = array(
				'given_name'  => $person->given_name,
				'family_name' => $person->family_name,
				'honorific'   => $person->honorific,
				'headline'    => $person->headline,
			);
		}
		if ( array() === $defaults || Strings::writes_stored( $lang ) ) {
			return $defaults;
		}
		return Services::strings()->get_many_fields( TextObject::PERSON, $defaults, Strings::edit_language( $lang ) );
	}

	public static function photos( array $ids ): array {
		$ids = array_values( array_filter( array_unique( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		_prime_post_caches( $ids, false, true );
		$out = array();
		foreach ( $ids as $id ) {
			$url        = wp_get_attachment_image_url( $id, 'thumbnail' );
			$out[ $id ] = is_string( $url ) ? $url : '';
		}
		return $out;
	}

	public static function summaries( array $persons, string $lang, bool $with_account = true ): array {
		$names  = self::names( $persons, $lang );
		$photos = self::photos( array_map( static fn( Person $p ): int => (int) $p->photo_id, $persons ) );
		$out    = array();
		foreach ( $persons as $person ) {
			$n     = $names[ $person->id ];
			$out[] = array(
				'id'           => $person->id,
				'slug'         => $person->slug,
				'state'        => $person->state->slug(),
				'display_name' => Person::full_name( $n['given_name'], $n['family_name'], $n['honorific'] ),
				'given_name'   => $n['given_name'],
				'family_name'  => $n['family_name'],
				'honorific'    => $n['honorific'],
				'headline'     => $n['headline'],
				'photo_url'    => (string) ( $photos[ (int) $person->photo_id ] ?? '' ),
				'org_id'       => $person->org_id,
				'user_id'      => $with_account ? $person->user_id : null,
				'url'          => Urls::profile( $person->slug, $lang ),
				'updated_at'   => $person->updated_at,
			);
		}
		return $out;
	}

	public static function person( Person $person, string $lang, string $text_lang ): array {
		$out  = self::summaries( array( $person ), $lang )[0];
		$repo = Services::person_repo();
		unset( $out['photo_url'] );
		$out['photo_id']   = $person->photo_id;
		$out['photo_url']  = (string) ( self::photos( array( (int) $person->photo_id ) )[ (int) $person->photo_id ] ?? '' );
		$out['links']      = $person->links;
		$out['email']      = $person->email;
		$out['consent_at'] = $person->consent_at;
		$out['has_page']   = $person->has_page();
		$out['noindex']    = $person->noindex();
		$out['tags']       = $repo->tags_of( array( $person->id ) )[ $person->id ] ?? array();
		$out['files']      = array_map(
			static fn( $file ): array => array(
				'id'            => $file->id,
				'attachment_id' => $file->attachment_id,
				'url'           => null !== $file->attachment_id ? (string) wp_get_attachment_url( $file->attachment_id ) : $file->url,
				'title'         => $file->title,
				'position'      => $file->position,
			),
			$repo->files_of( array( $person->id ) )[ $person->id ] ?? array()
		);
		$names             = array();
		$strings           = Services::strings();
		foreach ( self::NAME_FIELDS as $field ) {
			foreach ( $strings->translations_of( TextObject::PERSON, $person->id, (string) $person->{$field}, $field ) as $other => $text ) {
				$names[ $other ][ $field ] = $text;
			}
		}
		$out['names']       = (object) $names;
		$want               = '' !== $text_lang ? $text_lang : Names::default_language();
		$want               = '' !== Names::match( $want ) ? Names::match( $want ) : Names::default_language();
		$text               = Services::person_texts()->texts( array( $person->id ), $want )[ $person->id ] ?? array(
			'summary' => '',
			'cv'      => '',
			'lang'    => $want,
		);
		$out['text']        = array(
			'lang'     => $text['lang'],
			'summary'  => $text['summary'],
			'cv'       => $text['cv'],
			'fallback' => $text['lang'] !== $want,
		);
		$out['links_count'] = count( $repo->links_of( $person->id ) );
		return $out;
	}

	public static function links( array $links, string $lang, bool $with_person ): array {
		if ( array() === $links ) {
			return array();
		}
		$by_type = array();
		foreach ( $links as $link ) {
			$by_type[ $link->target_type->value ][] = $link->target_id;
		}
		$target_names = array();
		foreach ( $by_type as $value => $ids ) {
			$target_names[ $value ] = Targets::names( PersonTarget::from( (int) $value ), $ids, $lang );
		}
		$roles   = Services::person_vocabularies()->names( Vocabulary::ROLE, array_map( static fn( PersonLink $l ): int => $l->role_id, $links ), $lang );
		$today   = Clock::site_today();
		$persons = array();
		if ( $with_person ) {
			$found = Services::person_repo()->get_many( array_map( static fn( PersonLink $l ): int => $l->person_id, $links ) );
			foreach ( self::summaries( array_values( $found ), $lang ) as $summary ) {
				$persons[ (int) $summary['id'] ] = array(
					'id'           => $summary['id'],
					'display_name' => $summary['display_name'],
					'photo_url'    => $summary['photo_url'],
					'state'        => $summary['state'],
					'url'          => $summary['url'],
				);
			}
		}
		$out = array();
		foreach ( $links as $link ) {
			$row                = $link->to_array();
			$row['target_name'] = (string) ( $target_names[ $link->target_type->value ][ $link->target_id ] ?? '' );
			$row['role_name']   = (string) ( $roles[ $link->role_id ] ?? '' );
			$row['current']     = $link->is_current( $today );
			if ( $with_person && isset( $persons[ $link->person_id ] ) ) {
				$row['person'] = $persons[ $link->person_id ];
			}
			$out[] = $row;
		}
		return $out;
	}

	public static function set( array $set, string $lang, array $of ): array {
		$out          = $of;
		$out['hash']  = $set['hash'];
		$out['links'] = self::links( $set['links'], $lang, ! isset( $of['person_id'] ) );
		if ( array_key_exists( 'changed', $set ) ) {
			$out['changed'] = (bool) $set['changed'];
		}
		return $out;
	}

	public static function conflict( DomainError $e, string $lang, array $of = array() ): \WP_Error {
		$data = array( 'status' => ErrorCode::CONFLICT->http_status() );
		if ( isset( $e->data['links'] ) && is_array( $e->data['links'] ) ) {
			$data += self::set(
				array(
					'links' => $e->data['links'],
					'hash'  => (string) ( $e->data['hash'] ?? LinkService::hash( $e->data['links'] ) ),
				),
				$lang,
				$of
			);
		}
		if ( isset( $e->data['updated_at'] ) ) {
			$data['updated_at'] = (string) $e->data['updated_at'];
		}
		return new \WP_Error( ErrorCode::CONFLICT->value, ErrorCode::CONFLICT->message(), $data );
	}

	public static function groups( array $groups, string $lang ): array {
		if ( array() === $groups ) {
			return array();
		}
		$ids     = array_map( static fn( PersonGroup $g ): int => $g->id, $groups );
		$counts  = self::member_counts( $ids );
		$strings = Services::strings();
		$names   = $strings->get_many_fields(
			TextObject::PERSON_GROUP,
			array_combine(
				$ids,
				array_map(
					static fn( PersonGroup $g ): array => array(
						'name' => $g->name,
						'html' => $g->html,
					),
					$groups
				)
			),
			Strings::writes_stored( $lang ) ? Names::default_language() : Strings::edit_language( $lang )
		);
		$types   = Services::person_vocabularies()->names( Vocabulary::GROUP_TYPE, array_map( static fn( PersonGroup $g ): int => $g->type_id, $groups ), $lang );
		$owners  = array();
		foreach ( $groups as $group ) {
			if ( null !== $group->owner() ) {
				$owners[ $group->owner_type ][] = $group->owner_id;
			}
		}
		$owner_names = array();
		foreach ( $owners as $value => $owner_ids ) {
			$owner_names[ $value ] = Targets::names( PersonTarget::from( (int) $value ), $owner_ids, $lang );
		}
		$out = array();
		foreach ( $groups as $group ) {
			$row                    = $group->to_array();
			$row['name']            = (string) ( $names[ $group->id ]['name'] ?? $group->name );
			$row['html']            = (string) ( $names[ $group->id ]['html'] ?? $group->html );
			$row['type_name']       = (string) ( $types[ $group->type_id ] ?? '' );
			$row['owner_name']      = null === $group->owner() ? Targets::owner_name( $group, $lang ) : (string) ( $owner_names[ $group->owner_type ][ $group->owner_id ] ?? '' );
			$row['url']             = Urls::committee( $group, $lang );
			$row['members_current'] = (int) ( $counts[ $group->id ]['current'] ?? 0 );
			$row['members_former']  = (int) ( $counts[ $group->id ]['former'] ?? 0 );
			$out[]                  = $row;
		}
		return $out;
	}

	public static function group( PersonGroup $group, string $lang ): array {
		$out     = self::groups( array( $group ), $lang )[0];
		$names   = array();
		$strings = Services::strings();
		foreach ( array(
			'name' => $group->name,
			'html' => $group->html,
		) as $field => $base ) {
			if ( '' === $base ) {
				continue;
			}
			foreach ( $strings->translations_of( TextObject::PERSON_GROUP, $group->id, $base, $field ) as $other => $text ) {
				$names[ $other ][ $field ] = $text;
			}
		}
		$out['names']   = (object) $names;
		$members        = Services::person_repo()->links_to( PersonTarget::COMMITTEE, array( $group->id ), null );
		$out['members'] = self::links( $members, $lang, true );
		$out['hash']    = LinkService::hash( $members );
		return $out;
	}

	public static function member_counts( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$today = Clock::site_today();
		$rows  = Db::rows(
			SqlPart::of(
				'SELECT target_id, COUNT(DISTINCT CASE WHEN ends_on IS NOT NULL AND ends_on < %s THEN NULL WHEN starts_on IS NOT NULL AND starts_on > %s THEN NULL ELSE person_id END) AS cur, COUNT(DISTINCT CASE WHEN ends_on IS NOT NULL AND ends_on < %s THEN person_id END) AS former FROM %i WHERE target_type = %d AND state = 1',
				$today,
				$today,
				$today,
				Db::table( 'person_links' ),
				PersonTarget::COMMITTEE->value
			)->add( SqlPart::and_in( 'target_id', $ids ) )->add( ' GROUP BY target_id' )
		);
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['target_id'] ] = array(
				'current' => (int) $row['cur'],
				'former'  => (int) $row['former'],
			);
		}
		return $out;
	}

	public static function items( Vocabulary $vocabulary, array $items, string $lang, bool $names, bool $uses ): array {
		if ( array() === $items ) {
			return array();
		}
		$ids     = array_map( static fn( VocabItem $i ): int => $i->id, $items );
		$label   = Services::person_vocabularies()->names( $vocabulary, $ids, $lang );
		$counts  = $uses ? self::uses( $vocabulary, $ids ) : array();
		$strings = Services::strings();
		$out     = array();
		foreach ( $items as $item ) {
			$row         = $item->to_array();
			$row['name'] = (string) ( $label[ $item->id ] ?? $item->name );
			if ( $names ) {
				$row['names'] = (object) $strings->translations_of( $vocabulary->text_object(), $item->id, $item->name );
			}
			if ( $uses ) {
				$row['uses'] = (int) ( $counts[ $item->id ] ?? 0 );
			}
			$out[] = $row;
		}
		return $out;
	}

	public static function uses( Vocabulary $vocabulary, array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		list( $table, $column ) = match ( $vocabulary ) {
			Vocabulary::ROLE => array( 'person_links', 'role_id' ),
			Vocabulary::TAG => array( 'person_tag_map', 'tag_id' ),
			Vocabulary::GROUP_TYPE => array( 'person_groups', 'type_id' ),
		};
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT %i AS item, COUNT(*) AS n FROM %i WHERE 1 = 1', $column, Db::table( $table ) )->add( SqlPart::and_in( $column, $ids ) )->add( SqlPart::of( ' GROUP BY %i', $column ) ) ) as $row ) {
			$out[ (int) $row['item'] ] = (int) $row['n'];
		}
		return $out;
	}
}
