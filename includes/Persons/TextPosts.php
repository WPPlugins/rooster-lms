<?php

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's and Polylang's own hooks.

namespace RoosterLMS\Persons;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Slug;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

class TextPosts {

	public const CV_MAX = 50000;

	public const SUMMARY_MAX = 500;

	private static bool $writing = false;

	public function ensure( int $person_id ): array {
		$repo = Services::person_repo();
		$repo->forget();
		$person = $repo->get( $person_id );
		if ( null === $person ) {
			return array();
		}
		$posts = $repo->post_ids( $person_id );
		if ( $person->is_published() ) {
			foreach ( Names::languages() as $lang ) {
				if ( ! isset( $posts[ $lang ] ) ) {
					$id = $this->create_post( $person, $lang, $posts );
					if ( $id > 0 ) {
						$posts[ $lang ] = $id;
					}
				}
			}
		}
		$this->mirror_posts( $person, $posts );
		return $posts;
	}

	public function mirror( int $person_id ): void {
		$repo = Services::person_repo();
		$repo->forget();
		$person = $repo->get( $person_id );
		if ( null !== $person ) {
			$this->mirror_posts( $person, $repo->post_ids( $person_id ) );
		}
	}

	public function texts( array $person_ids, string $lang ): array {
		$person_ids = PersonRepository::ids( $person_ids );
		if ( array() === $person_ids ) {
			return array();
		}
		$default = Names::default_language();
		$lang    = Language::normalize( $lang );
		$lang    = '' !== $lang ? $lang : $default;
		global $wpdb;
		$langs = array_values( array_unique( array( $lang, $default ) ) );
		$rows  = Db::rows(
			SqlPart::of(
				'SELECT op.object_id, op.lang, p.post_excerpt, p.post_content FROM %i op JOIN %i p ON p.ID = op.post_id WHERE op.object_type = %d AND op.lang IN (' . implode( ',', array_fill( 0, count( $langs ), '%s' ) ) . ')',
				array_merge( array( Db::table( 'object_posts' ), $wpdb->posts, ObjectType::PERSON->value ), $langs )
			)->add( SqlPart::and_in( 'op.object_id', $person_ids ) )
		);
		$found = array();
		foreach ( $rows as $row ) {
			$found[ (int) $row['object_id'] ][ (string) $row['lang'] ] = array(
				'summary' => (string) $row['post_excerpt'],
				'cv'      => (string) $row['post_content'],
			);
		}
		$out = array();
		foreach ( $person_ids as $id ) {
			if ( ! isset( $found[ $id ] ) ) {
				continue;
			}
			$own        = $found[ $id ][ $lang ] ?? null;
			$def        = $found[ $id ][ $default ] ?? null;
			$pick       = static function ( string $field ) use ( $own, $def, $lang, $default ): array {
				if ( null !== $own && '' !== trim( $own[ $field ] ) ) {
					return array( $own[ $field ], $lang );
				}
				if ( null !== $def && '' !== trim( $def[ $field ] ) ) {
					return array( $def[ $field ], $default );
				}
				return array( '', null !== $own ? $lang : ( null !== $def ? $default : $lang ) );
			};
			$summary    = $pick( 'summary' );
			$cv         = $pick( 'cv' );
			$out[ $id ] = array(
				'summary'      => $summary[0],
				'cv'           => $cv[0],
				'summary_lang' => $summary[1],
				'cv_lang'      => $cv[1],
				'lang'         => $summary[1],
			);
		}
		return $out;
	}

	public function save_text( int $person_id, string $lang, string $summary, string $cv, Actor $actor ): void {
		PersonCaps::require( $actor, 'rooster_lms_edit_person', $person_id );
		$person = Services::person_repo()->get( $person_id );
		if ( null === $person ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $this->write_text( $person, $lang, $summary, $cv ) ) {
			Transaction::run(
				static function () use ( $person_id ): void {
				Db::query( 'UPDATE %i SET updated_at = %s WHERE id = %d', Db::table( 'persons' ), Transaction::now(), $person_id );
				}
			);
			Services::person_repo()->forget();
			Cache::bump();
		}
	}

	public function write_text( Person $person, string $lang, ?string $summary, ?string $cv ): bool {
		if ( null === $summary && null === $cv ) {
			return false;
		}
		$summary = null === $summary ? null : self::clean_summary( $summary );
		$cv      = null === $cv ? null : self::clean_cv( $cv );
		if ( null !== $cv && mb_strlen( $cv ) > self::CV_MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cv' ) );
		}
		$lang  = self::slot( $lang );
		$posts = Services::person_repo()->post_ids( $person->id );
		$post  = isset( $posts[ $lang ] ) ? get_post( $posts[ $lang ] ) : null;
		if ( ! $post instanceof \WP_Post ) {
			if ( ( null === $summary || '' === $summary ) && ( null === $cv || '' === $cv ) ) {
				return false;
			}
			$id   = $this->create_post( $person, $lang, $posts );
			$post = $id > 0 ? get_post( $id ) : null;
			if ( ! $post instanceof \WP_Post ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'post' ) );
			}
		}
		$change = array();
		if ( null !== $summary && $summary !== (string) $post->post_excerpt ) {
			$change['post_excerpt'] = $summary;
		}
		if ( null !== $cv && $cv !== (string) $post->post_content ) {
			$change['post_content'] = $cv;
		}
		if ( array() === $change ) {
			return false;
		}
		$this->update_post( (int) $post->ID, $change );
		return true;
	}

	public function delete_posts( array $post_ids ): int {
		$done          = 0;
		self::$writing = true;
		try {
			foreach ( PersonRepository::ids( $post_ids ) as $post_id ) {
				if ( PersonsModule::POST_TYPE === get_post_type( $post_id ) && wp_delete_post( $post_id, true ) ) {
					++$done;
				}
			}
		} finally {
			self::$writing = false;
		}
		return $done;
	}

	public function status(): array {
		global $wpdb;
		$langs   = Names::languages();
		$persons = array_map(
			'intval',
			Db::col(

					'SELECT p.id FROM %i p LEFT JOIN %i op ON op.object_type = %d AND op.object_id = p.id AND op.lang IN (' . implode( ',', array_fill( 0, count( $langs ), '%s' ) ) . ') WHERE p.state = %d GROUP BY p.id HAVING COUNT(op.post_id) < %d ORDER BY p.id LIMIT 500',
					array_merge( array( Db::table( 'persons' ), Db::table( 'object_posts' ), ObjectType::PERSON->value ), $langs, array( PersonState::PUBLISHED->value, count( $langs ) ) )

			)
		);
		$orphans = (int) Db::value( 'SELECT COUNT(*) FROM %i p LEFT JOIN %i op ON op.post_id = p.ID WHERE p.post_type = %s AND p.post_status NOT IN (%s, %s) AND op.post_id IS NULL', $wpdb->posts, Db::table( 'object_posts' ), PersonsModule::POST_TYPE, 'auto-draft', 'inherit' );
		return array(
			'missing' => count( $persons ),
			'orphans' => $orphans,
			'persons' => $persons,
		);
	}

	public function ensure_missing(): int {
		$made = 0;
		foreach ( $this->status()['persons'] as $person_id ) {
			$before = count( Services::person_repo()->post_ids( $person_id ) );
			$made  += max( 0, count( $this->ensure( $person_id ) ) - $before );
		}
		if ( $made > 0 ) {
			Cache::bump();
		}
		return $made;
	}

	public static function on_save( $post_id, $post = null ): void {
		$post_id = (int) $post_id;
		if ( self::$writing || $post_id <= 0 || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( $post instanceof \WP_Post && PersonsModule::POST_TYPE !== $post->post_type ) {
			return;
		}
		$person_id = Services::person_repo()->person_for_post( $post_id );
		if ( $person_id <= 0 ) {
			return;
		}
		self::import_title( $person_id, $post_id );
		Cache::bump();
	}

	public static function on_translation_saved( $post_id ): void {
		$post_id = (int) $post_id;
		if ( self::$writing || $post_id <= 0 || PersonsModule::POST_TYPE !== get_post_type( $post_id ) ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || 'auto-draft' === $post->post_status || wp_is_post_revision( $post ) ) {
			return;
		}
		$repo = Services::person_repo();
		$lang = Language::normalize( Providers::current()->post_language( $post_id ) );
		if ( '' === $lang ) {
			return;
		}
		$mapped = $repo->person_for_post( $post_id );
		if ( $mapped > 0 ) {
			self::import_title( $mapped, $post_id );
			Cache::bump();
			return;
		}
		$siblings = array_values( array_diff( array_map( 'intval', Providers::current()->post_translations( $post_id ) ), array( $post_id ) ) );
		if ( array() === $siblings ) {
			return;
		}
		$person = (int) Transaction::run(
			static function () use ( $post_id, $lang, $siblings ): int {
				global $wpdb;
				$person = (int) Db::value( SqlPart::of( 'SELECT object_id FROM %i WHERE object_type = %d', Db::table( 'object_posts' ), ObjectType::PERSON->value )->add( SqlPart::and_in( 'post_id', $siblings ) )->add( ' ORDER BY object_id LIMIT 1 FOR UPDATE' ) );
				if ( $person <= 0 ) {
					return 0;
				}
				$taken = Db::value( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d AND lang = %s FOR UPDATE', Db::table( 'object_posts' ), ObjectType::PERSON->value, $person, $lang );
				if ( null !== $taken ) {
					return 0;
				}
				Db::query( 'INSERT IGNORE INTO %i (post_id, object_type, object_id, lang) VALUES (%d, %d, %d, %s)', Db::table( 'object_posts' ), $post_id, ObjectType::PERSON->value, $person, $lang );
				return $person;
			}
		);
		if ( $person > 0 ) {
			$repo->forget();
			self::import_title( $person, $post_id );
			Services::person_texts()->mirror( $person );
			Cache::bump();
		}
	}

	public static function on_deleted( $post_id, $post = null ): void {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || ( $post instanceof \WP_Post && PersonsModule::POST_TYPE !== $post->post_type ) ) {
			return;
		}
		if ( ! $post instanceof \WP_Post && Services::person_repo()->person_for_post( $post_id ) <= 0 ) {
			return;
		}
		Transaction::run(
			static function () use ( $post_id ): void {
			Db::query( 'DELETE FROM %i WHERE post_id = %d AND object_type = %d', Db::table( 'object_posts' ), $post_id, ObjectType::PERSON->value );
			}
		);
		Services::person_repo()->forget();
		Cache::bump();
	}

	public static function allowed_html(): array {
		return array(
			'p'          => array(),
			'br'         => array(),
			'h3'         => array(),
			'h4'         => array(),
			'strong'     => array(),
			'b'          => array(),
			'em'         => array(),
			'i'          => array(),
			'ul'         => array(),
			'ol'         => array(),
			'li'         => array(),
			'blockquote' => array(),
			'a'          => array(
				'href'     => true,
				'title'    => true,
				'rel'      => true,
				'hreflang' => true,
			),
		);
	}

	public static function clean_cv( string $html ): string {
		$html = (string) preg_replace( '/<!--\s*\/?wp:[^>]*-->/', '', $html );
		return trim( wp_kses( $html, self::allowed_html(), array( 'http', 'https', 'mailto' ) ) );
	}

	public static function clean_summary( string $text ): string {
		return mb_substr( trim( sanitize_textarea_field( $text ) ), 0, self::SUMMARY_MAX );
	}

	public static function repeats( string $summary, string $headline ): bool {
		$key  = static fn( string $text ): string => str_replace( ' ', '', Fold::fold( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ) ) );
		$head = $key( $headline );
		return '' !== $head && $key( $summary ) === $head;
	}

	public static function status_of( Person $person ): string {
		if ( ! $person->is_published() ) {
			return 'draft';
		}
		return $person->has_page() ? 'publish' : 'private';
	}

	private static function slot( string $lang ): string {
		$match = Names::match( $lang );
		return '' !== $match ? $match : Names::default_language();
	}

	private static function titles( Person $person, array $langs ): array {
		$defaults = array(
			'given_name'  => $person->given_name,
			'family_name' => $person->family_name,
			'honorific'   => $person->honorific,
		);
		$out      = array();
		$default  = Names::default_language();
		foreach ( $langs as $lang ) {
			$names        = $default === $lang ? $defaults : ( Services::strings()->get_many_fields( TextObject::PERSON, array( $person->id => $defaults ), $lang )[ $person->id ] ?? $defaults );
			$out[ $lang ] = Person::full_name( (string) $names['given_name'], (string) $names['family_name'], (string) $names['honorific'] );
		}
		return $out;
	}

	private function create_post( Person $person, string $lang, array $posts ): int {
		$title         = self::titles( $person, array( $lang ) )[ $lang ];
		self::$writing = true;
		try {
			$id = wp_insert_post(
				array(
					'post_type'    => PersonsModule::POST_TYPE,
					'post_title'   => $title,
					'post_name'    => $person->slug,
					'post_status'  => self::status_of( $person ),
					'post_excerpt' => '',
					'post_content' => '',
					'post_author'  => 0,
				),
				true
			);
			if ( is_wp_error( $id ) || (int) $id <= 0 ) {
				return 0;
			}
			$id = (int) $id;
			Providers::current()->set_post_language( $id, $lang, (int) ( array_values( $posts )[0] ?? 0 ) );
			if ( null !== $person->photo_id ) {
				set_post_thumbnail( $id, $person->photo_id );
			}
		} finally {
			self::$writing = false;
		}
		Transaction::run(
			static function () use ( $id, $person, $lang ): void {
			Db::query( 'INSERT IGNORE INTO %i (post_id, object_type, object_id, lang) VALUES (%d, %d, %d, %s)', Db::table( 'object_posts' ), $id, ObjectType::PERSON->value, $person->id, $lang );
			}
		);
		Services::person_repo()->forget();
		if ( self::native_editor( $id ) ) {
			$this->update_post( $id, array() );
		}
		return $id;
	}

	private function mirror_posts( Person $person, array $posts ): void {
		if ( array() === $posts ) {
			return;
		}
		$titles = self::titles( $person, array_keys( $posts ) );
		$status = self::status_of( $person );
		_prime_post_caches( array_values( $posts ), false, true );
		foreach ( $posts as $lang => $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$change = array();
			if ( $titles[ $lang ] !== $post->post_title ) {
				$change['post_title'] = $titles[ $lang ];
			}
			if ( $post->post_name !== $person->slug && ! Slug::is_form_of( (string) $post->post_name, $person->slug, 200, '-' ) ) {
				$change['post_name'] = $person->slug;
			}
			if ( $status !== $post->post_status ) {
				$change['post_status'] = $status;
			}
			if ( array() !== $change ) {
				$this->update_post( (int) $post_id, $change );
			}
			$thumb = (int) get_post_thumbnail_id( $post_id );
			if ( null !== $person->photo_id && $thumb !== $person->photo_id ) {
				set_post_thumbnail( $post_id, $person->photo_id );
			} elseif ( null === $person->photo_id && $thumb > 0 ) {
				delete_post_thumbnail( $post_id );
			}
		}
	}

	private function update_post( int $post_id, array $change ): void {
		$native = static function ( $is_native, $id = 0 ) use ( $post_id ) {
			return (int) $id === $post_id ? true : $is_native;
		};
		$mark   = self::native_editor( $post_id );
		if ( $mark ) {
			add_filter( 'wpml_pb_is_editing_translation_with_native_editor', $native, 10, 2 );
		}
		self::$writing = true;
		try {
			wp_update_post( wp_slash( array( 'ID' => $post_id ) + $change ) );
		} finally {
			self::$writing = false;
			if ( $mark ) {
				remove_filter( 'wpml_pb_is_editing_translation_with_native_editor', $native, 10 );
			}
		}
	}

	private static function native_editor( int $post_id ): bool {
		$provider = Providers::current();
		if ( 'wpml' !== $provider->id() ) {
			return false;
		}
		$lang = Language::normalize( $provider->post_language( $post_id ) );
		return '' !== $lang && Names::default_language() !== $lang;
	}

	private static function import_title( int $person_id, int $post_id ): void {
		$repo   = Services::person_repo();
		$person = $repo->get( $person_id );
		$lang   = '';
		foreach ( $repo->post_ids( $person_id ) as $l => $id ) {
			if ( $id === $post_id ) {
				$lang = (string) $l;
			}
		}
		if ( null === $person || '' === $lang || Names::default_language() === $lang ) {
			return;
		}
		$title   = trim( (string) get_post_field( 'post_title', $post_id ) );
		$strings = Services::strings();
		$has     = $strings->has_translations( TextObject::PERSON, array( $person_id => $person->family_name ), $lang, 'family_name' );
		if ( '' === $title || ! empty( $has[ $person_id ] ) || Person::full_name( $person->given_name, $person->family_name, $person->honorific ) === $title ) {
			return;
		}
		$honorific = $strings->translate_many( TextObject::PERSON, array( $person_id => $person->honorific ), $lang, 'honorific' )[ $person_id ] ?? $person->honorific;
		if ( '' !== $honorific && str_starts_with( $title, $honorific . ' ' ) ) {
			$title = trim( mb_substr( $title, mb_strlen( $honorific ) ) );
		}
		list( $given, $family ) = PersonService::split_name( $title );
		if ( '' !== $family && $family !== $person->family_name ) {
			$strings->import_translation( TextObject::PERSON, $person_id, $person->family_name, $lang, $family, false, 'family_name' );
		}
		if ( '' !== $given && $given !== $person->given_name && '' !== $person->given_name ) {
			$strings->import_translation( TextObject::PERSON, $person_id, $person->given_name, $lang, $given, false, 'given_name' );
		}
	}
}
