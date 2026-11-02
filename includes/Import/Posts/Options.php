<?php

namespace RoosterLMS\Import\Posts;

use RoosterLMS\Data\Db;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\Ledger;
use RoosterLMS\Import\LedgerMode;

defined( 'ABSPATH' ) || exit;

final class Options {

	public const TYPE = 'config';

	public const SAVED = 'saved';

	public const STATUSES = array( 'publish', 'private', 'draft', 'pending', 'future' );

	private const DETECT_SHARE = 0.8;

	public const DEFAULTS = array(
		'categories'     => array(),
		'headline_key'   => 'person_title',
		'email_key'      => '',
		'drop_excerpt'   => true,
		'match_accounts' => true,
		'state'          => 'source',
	);

	private static array $stats = array();

	public static function normalize( array $in ): array {
		$out = self::DEFAULTS;
		foreach ( array( 'headline_key', 'email_key' ) as $key ) {
			if ( isset( $in[ $key ] ) && is_string( $in[ $key ] ) ) {
				$out[ $key ] = self::meta_key( $in[ $key ] );
			}
		}
		foreach ( array( 'drop_excerpt', 'match_accounts' ) as $key ) {
			if ( array_key_exists( $key, $in ) ) {
				$out[ $key ] = (bool) $in[ $key ];
			}
		}
		if ( isset( $in['state'] ) && in_array( $in['state'], array( 'source', 'draft' ), true ) ) {
			$out['state'] = $in['state'];
		}
		$categories = array();
		foreach ( is_array( $in['categories'] ?? null ) ? $in['categories'] : array() as $term => $choice ) {
			$term = (int) $term;
			if ( $term <= 0 || ! is_array( $choice ) ) {
				continue;
			}
			$as = (string) ( $choice['as'] ?? 'ignore' );
			if ( ! in_array( $as, array( 'committee', 'owner', 'ignore' ), true ) ) {
				continue;
			}
			$owner = trim( (string) ( $choice['owner'] ?? '' ) );
			if ( ! self::valid_owner( $owner, $as ) ) {
				$owner = 'owner' === $as ? 'new' : 'parent';
			}
			$type = trim( (string) ( $choice['type'] ?? 'auto' ) );
			if ( ! in_array( $type, array( 'auto', 'none' ), true ) && ! ( ctype_digit( $type ) && (int) $type > 0 ) ) {
				$type = 'auto';
			}
			$name                = trim( sanitize_text_field( (string) ( $choice['name'] ?? '' ) ) );
			$categories[ $term ] = array(
				'as'    => $as,
				'owner' => $owner,
				'name'  => mb_substr( $name, 0, 190 ),
				'type'  => $type,
			);
		}
		ksort( $categories );
		$out['categories'] = $categories;
		return $out;
	}

	public static function valid_owner( string $owner, string $role ): bool {
		if ( 'site' === $owner ) {
			return true;
		}
		if ( 'parent' === $owner ) {
			return 'committee' === $role;
		}
		if ( 'new' === $owner ) {
			return 'owner' === $role;
		}
		return 1 === preg_match( '/^(org|category):([1-9]\d{0,18})$/', $owner );
	}

	public static function meta_key( string $key ): string {
		return mb_substr( (string) preg_replace( '/[^A-Za-z0-9_\-:.]/', '', trim( $key ) ), 0, 190 );
	}

	public static function detected(): array {
		$out     = self::DEFAULTS;
		$stats   = self::stats( (string) $out['headline_key'] );
		$default = (int) get_option( 'default_category', 0 );
		$by_id   = array();
		foreach ( $stats as $row ) {
			$by_id[ $row['term_id'] ] = $row;
		}
		$categories = array();
		foreach ( $stats as $row ) {
			if ( $row['term_id'] === $default ) {
				continue;
			}
			if ( $row['posts'] > 0 && $row['with_key'] >= self::DETECT_SHARE * $row['posts'] ) {
				$categories[ $row['term_id'] ] = array(
					'as'    => 'committee',
					'owner' => 'parent',
					'name'  => '',
					'type'  => 'auto',
				);
			}
		}
		foreach ( array_keys( $categories ) as $term ) {
			$parent = $by_id[ $term ]['parent'];
			if ( $parent > 0 && $parent !== $default && isset( $by_id[ $parent ] ) && ! isset( $categories[ $parent ] ) ) {
				$org                   = OrgMatch::best( $by_id[ $parent ]['name'], OrgMatch::orgs() );
				$categories[ $parent ] = array(
					'as'    => 'owner',
					'owner' => $org > 0 ? 'org:' . $org : 'new',
					'name'  => html_entity_decode( $by_id[ $parent ]['name'], ENT_QUOTES, 'UTF-8' ),
					'type'  => 'auto',
				);
			}
		}
		$out['categories'] = $categories;
		return self::normalize( $out );
	}

	public static function stats( string $headline_key ): array {
		if ( isset( self::$stats[ $headline_key ] ) ) {
			return self::$stats[ $headline_key ];
		}
		global $wpdb;
		$rows = Db::rows(

				"SELECT tt.term_id, tt.parent, t.name, t.slug, COUNT(DISTINCT p.ID) AS posts, COUNT(DISTINCT m.post_id) AS with_key
				FROM %i tt JOIN %i t ON t.term_id = tt.term_id
				LEFT JOIN %i tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
				LEFT JOIN %i p ON p.ID = tr.object_id AND p.post_type = 'post' AND p.post_status IN (" . implode( ',', array_fill( 0, count( self::STATUSES ), '%s' ) ) . ')
				LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE tt.taxonomy = %s GROUP BY tt.term_id, tt.parent, t.name, t.slug ORDER BY tt.parent, t.name, tt.term_id',
				array_merge( array( $wpdb->term_taxonomy, $wpdb->terms, $wpdb->term_relationships, $wpdb->posts ), self::STATUSES, array( $wpdb->postmeta, '' === $headline_key ? '-' : $headline_key, 'category' ) )

		);
		$out  = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'term_id'  => (int) $row['term_id'],
				'parent'   => (int) $row['parent'],
				'name'     => (string) $row['name'],
				'slug'     => (string) $row['slug'],
				'posts'    => (int) $row['posts'],
				'with_key' => '' === $headline_key ? 0 : (int) $row['with_key'],
			);
		}
		self::$stats[ $headline_key ] = $out;
		return $out;
	}

	public static function meta_keys( array $terms ): array {
		$terms = array_values( array_filter( array_map( 'intval', $terms ), static fn( int $t ): bool => $t > 0 ) );
		if ( array() === $terms ) {
			return array();
		}
		global $wpdb;
		return array_map(
			'strval',
			Db::col(

					"SELECT m.meta_key FROM %i m JOIN %i tr ON tr.object_id = m.post_id JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
					WHERE tt.taxonomy = 'category' AND tt.term_id IN (" . implode( ',', array_fill( 0, count( $terms ), '%d' ) ) . ') AND m.meta_key NOT LIKE %s
					GROUP BY m.meta_key ORDER BY COUNT(*) DESC, m.meta_key LIMIT 20',
					array_merge( array( $wpdb->postmeta, $wpdb->term_relationships, $wpdb->term_taxonomy ), $terms, array( $wpdb->esc_like( '_' ) . '%' ) )

			)
		);
	}

	public static function saved(): array {
		$entry = self::ledger()->get_many( self::TYPE, array( self::SAVED ) )[ self::SAVED ] ?? null;
		return is_array( $entry?->prev ) ? self::normalize( $entry->prev ) : self::detected();
	}

	public static function has_saved(): bool {
		return array() !== self::ledger()->get_many( self::TYPE, array( self::SAVED ) );
	}

	public static function save( array $choices ): array {
		$choices = self::normalize( $choices );
		$ledger  = self::ledger();
		$ledger->put( self::TYPE, self::SAVED, ImportObject::SETTING, 0, sha1( (string) wp_json_encode( $choices ) ), LedgerMode::EXTERNAL, $choices, 0 );
		$ledger->refresh_prev( self::TYPE, self::SAVED, $choices, 0 );
		return $choices;
	}

	public static function for_context( ImportContext $c ): array {
		if ( is_array( $c->options['persons'] ?? null ) ) {
			return self::normalize( $c->options['persons'] );
		}
		if ( $c->run->id > 0 ) {
			$key   = 'run:' . $c->run->id;
			$entry = self::ledger()->get_many( self::TYPE, array( $key ) )[ $key ] ?? null;
			if ( null !== $entry && is_array( $entry->prev ) ) {
				return self::normalize( $entry->prev );
			}
		}
		return self::saved();
	}

	public static function snapshot( ImportContext $c ): void {
		if ( $c->dry_run || $c->run->id <= 0 || is_array( $c->options['persons'] ?? null ) ) {
			return;
		}
		$choices = self::for_context( $c );
		self::ledger()->put( self::TYPE, 'run:' . $c->run->id, ImportObject::SETTING, 0, sha1( (string) wp_json_encode( $choices ) ), LedgerMode::EXTERNAL, $choices, $c->run->id );
	}

	public static function committees( array $choices ): array {
		return self::terms_as( $choices, 'committee' );
	}

	public static function owners( array $choices ): array {
		return self::terms_as( $choices, 'owner' );
	}

	public static function forget(): void {
		self::$stats = array();
		OrgMatch::forget();
	}

	private static function terms_as( array $choices, string $role ): array {
		$out = array();
		foreach ( (array) ( $choices['categories'] ?? array() ) as $term => $choice ) {
			if ( is_array( $choice ) && ( $choice['as'] ?? '' ) === $role ) {
				$out[] = (int) $term;
			}
		}
		sort( $out );
		return $out;
	}

	private static function ledger(): Ledger {
		return new Ledger( PersonsSource::ID );
	}
}
