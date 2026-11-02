<?php

namespace RoosterLMS\Certificates;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class TemplateMap {

	public const CHOICES_LIMIT = 100;

	private static bool $registered = false;

	private array $ids = array();

	private array $kinds = array();

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'save_post_' . PostTypes::CERTIFICATE_TPL, array( self::class, 'on_save' ), 10, 2 );
		add_action( 'wpml_after_save_post', array( self::class, 'on_translation_saved' ), 20, 1 );
		add_action( 'wpml_pro_translation_completed', array( self::class, 'on_translation_saved' ), 20, 1 );
		add_action( 'icl_make_duplicate', array( self::class, 'on_duplicate' ), 20, 4 );
		add_action( 'pll_save_post', array( self::class, 'on_translation_saved' ), 20, 1 );
		add_action( 'deleted_post', array( self::class, 'on_deleted' ), 10, 2 );
	}

	public static function on_save( $post_id, $post = null ): void {
		$post = $post instanceof \WP_Post ? $post : get_post( (int) $post_id );
		if ( ! $post instanceof \WP_Post || PostTypes::CERTIFICATE_TPL !== $post->post_type || in_array( $post->post_status, array( 'auto-draft', 'inherit' ), true ) ) {
			return;
		}
		Services::cert_templates()->ensure( (int) $post->ID );
	}

	public static function on_translation_saved( $post_id ): void {
		self::on_save( (int) $post_id );
		Services::cert_templates()->reconcile( (int) $post_id );
	}

	public static function on_duplicate( $master_post_id, $lang = '', $post_array = array(), $id = 0 ): void {
		unset( $master_post_id, $lang, $post_array );
		self::on_save( (int) $id );
	}

	public static function on_deleted( $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && PostTypes::CERTIFICATE_TPL !== $post->post_type ) {
			return;
		}
		Services::cert_templates()->forget_post( (int) $post_id );
	}

	public function id_for_post( int $post_id ): int {
		if ( $post_id <= 0 ) {
			return 0;
		}
		if ( ! array_key_exists( $post_id, $this->ids ) ) {
			$this->ids[ $post_id ] = (int) Db::value( 'SELECT object_id FROM %i WHERE post_id = %d AND object_type = %d', Db::table( 'object_posts' ), $post_id, ObjectType::CERT_TEMPLATE->value );
		}
		return $this->ids[ $post_id ];
	}

	public function ids_for_posts( array $post_ids ): array {
		$post_ids = CourseRepository::ids( $post_ids );
		$miss     = array_values( array_filter( $post_ids, fn( int $id ): bool => ! array_key_exists( $id, $this->ids ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->ids[ $id ] = 0;
			}
			foreach ( Db::rows( 'SELECT post_id, object_id FROM %i WHERE object_type = %d AND post_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')', array_merge( array( Db::table( 'object_posts' ), ObjectType::CERT_TEMPLATE->value ), $miss ) ) as $row ) {
				$this->ids[ (int) $row['post_id'] ] = (int) $row['object_id'];
			}
		}
		$out = array();
		foreach ( $post_ids as $id ) {
			if ( $this->ids[ $id ] > 0 ) {
				$out[ $id ] = $this->ids[ $id ];
			}
		}
		return $out;
	}

	public function posts_of( int $template_id ): array {
		if ( $template_id <= 0 ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT post_id, lang FROM %i WHERE object_type = %d AND object_id = %d ORDER BY post_id', Db::table( 'object_posts' ), ObjectType::CERT_TEMPLATE->value, $template_id ) as $row ) {
			$out[ Language::normalize( (string) $row['lang'] ) ] = (int) $row['post_id'];
		}
		return $out;
	}

	public function kind( int $template_id ): ?CertTemplateKind {
		if ( $template_id <= 0 ) {
			return null;
		}
		if ( ! array_key_exists( $template_id, $this->kinds ) ) {
			$value                       = Db::value( 'SELECT kind FROM %i WHERE id = %d', Db::table( 'cert_templates' ), $template_id );
			$this->kinds[ $template_id ] = null === $value ? null : ( CertTemplateKind::tryFrom( (int) $value ) ?? CertTemplateKind::COURSE );
		}
		return $this->kinds[ $template_id ];
	}

	public function kind_of( int $post_id, bool $ensure = true ): ?CertTemplateKind {
		if ( $post_id <= 0 ) {
			return null;
		}
		$id = $this->id_for_post( $post_id );
		if ( $id <= 0 && $ensure && PostTypes::CERTIFICATE_TPL === get_post_type( $post_id ) ) {
			$id = $this->ensure( $post_id );
		}
		return $id > 0 ? $this->kind( $id ) : null;
	}

	public function kinds_of_posts( array $post_ids ): array {
		$ids  = $this->ids_for_posts( $post_ids );
		$miss = array_values( array_unique( array_filter( $ids, fn( int $id ): bool => ! array_key_exists( $id, $this->kinds ) ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->kinds[ $id ] = null;
			}
			foreach ( Db::rows( 'SELECT id, kind FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')', array_merge( array( Db::table( 'cert_templates' ) ), $miss ) ) as $row ) {
				$this->kinds[ (int) $row['id'] ] = CertTemplateKind::tryFrom( (int) $row['kind'] ) ?? CertTemplateKind::COURSE;
			}
		}
		$out = array();
		foreach ( $ids as $post_id => $id ) {
			if ( null !== ( $this->kinds[ $id ] ?? null ) ) {
				$out[ $post_id ] = $this->kinds[ $id ];
			}
		}
		return $out;
	}

	public function ensure( int $post_id, CertTemplateKind $kind = CertTemplateKind::COURSE ): int {
		$existing = $this->id_for_post( $post_id );
		if ( $existing > 0 ) {
			return $existing;
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || PostTypes::CERTIFICATE_TPL !== $post->post_type ) {
			return 0;
		}
		$provider = Providers::current();
		$lang     = Language::normalize( $provider->post_language( $post_id ) );
		if ( '' === $lang ) {
			$lang = Language::site_language();
		}
		$siblings = CourseRepository::ids( array_values( array_diff( array_map( 'intval', $provider->post_translations( $post_id ) ), array( $post_id ) ) ) );
		$id       = (int) Transaction::run(
			static function () use ( $post_id, $lang, $siblings, $kind ): int {
			$row = Db::row( 'SELECT object_type, object_id FROM %i WHERE post_id = %d FOR UPDATE', Db::table( 'object_posts' ), $post_id );
				if ( null !== $row ) {
					return ObjectType::CERT_TEMPLATE->value === (int) $row['object_type'] ? (int) $row['object_id'] : 0;
				}
				$template = 0;
				if ( array() !== $siblings ) {
					$template = (int) Db::value( 'SELECT object_id FROM %i WHERE object_type = %d AND post_id IN (' . implode( ',', array_fill( 0, count( $siblings ), '%d' ) ) . ') ORDER BY object_id LIMIT 1 FOR UPDATE', array_merge( array( Db::table( 'object_posts' ), ObjectType::CERT_TEMPLATE->value ), $siblings ) );
					if ( $template > 0 && null !== Db::value( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d AND lang = %s FOR UPDATE', Db::table( 'object_posts' ), ObjectType::CERT_TEMPLATE->value, $template, $lang ) ) {
						$template = 0;
					}
				}
				if ( 0 === $template ) {
					$now = Transaction::now();
					Db::query( 'INSERT INTO %i (kind, created_at, updated_at) VALUES (%d, %s, %s)', Db::table( 'cert_templates' ), $kind->value, $now, $now );
					$template = Db::insert_id();
				}
				Db::query( 'INSERT IGNORE INTO %i (post_id, object_type, object_id, lang) VALUES (%d, %d, %d, %s)', Db::table( 'object_posts' ), $post_id, ObjectType::CERT_TEMPLATE->value, $template, $lang );
				return $template;
			}
		);
		$this->forget();
		return $id;
	}

	public function reconcile( int $post_id ): int {
		$own = $this->id_for_post( $post_id );
		if ( $own <= 0 ) {
			return 0;
		}
		$provider = Providers::current();
		$siblings = CourseRepository::ids( array_values( array_diff( array_map( 'intval', $provider->post_translations( $post_id ) ), array( $post_id ) ) ) );
		if ( array() === $siblings ) {
			return $own;
		}
		$lang = Language::normalize( $provider->post_language( $post_id ) );
		if ( '' === $lang ) {
			$lang = Language::site_language();
		}
		$id = (int) Transaction::run(
			static function () use ( $post_id, $own, $siblings, $lang ): int {
			$target = (int) Db::value( 'SELECT object_id FROM %i WHERE object_type = %d AND post_id IN (' . implode( ',', array_fill( 0, count( $siblings ), '%d' ) ) . ') AND object_id <> %d ORDER BY object_id LIMIT 1 FOR UPDATE', array_merge( array( Db::table( 'object_posts' ), ObjectType::CERT_TEMPLATE->value ), $siblings, array( $own ) ) );
				if ( $target <= 0 || $target === $own ) {
					return $own;
				}
				if ( null !== Db::value( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d AND lang = %s FOR UPDATE', Db::table( 'object_posts' ), ObjectType::CERT_TEMPLATE->value, $target, $lang ) ) {
					return $own;
				}
				Db::query( 'UPDATE %i SET object_id = %d, lang = %s WHERE post_id = %d AND object_type = %d', Db::table( 'object_posts' ), $target, $lang, $post_id, ObjectType::CERT_TEMPLATE->value );
				if ( null === Db::value( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d LIMIT 1 FOR UPDATE', Db::table( 'object_posts' ), ObjectType::CERT_TEMPLATE->value, $own ) ) {
					Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'cert_templates' ), $own );
				}
				return $target;
			}
		);
		$this->forget();
		return $id;
	}

	public function set_kind( int $post_id, CertTemplateKind $kind ): void {
		$id = $this->ensure( $post_id, $kind );
		if ( $id <= 0 ) {
			return;
		}
		Transaction::run(
			static function () use ( $id, $kind ): void {
			$current = Db::value( 'SELECT kind FROM %i WHERE id = %d FOR UPDATE', Db::table( 'cert_templates' ), $id );
				if ( null === $current || (int) $current === $kind->value ) {
					return;
				}
				Db::query( 'UPDATE %i SET kind = %d, updated_at = %s WHERE id = %d', Db::table( 'cert_templates' ), $kind->value, Transaction::now(), $id );
			}
		);
		$this->forget();
	}

	public function design_of( int $post_id ): CertificateDesign {
		$id = $post_id > 0 ? $this->id_for_post( $post_id ) : 0;
		if ( $id <= 0 ) {
			return new CertificateDesign();
		}
		return CertificateDesign::from( (string) Db::value( 'SELECT design FROM %i WHERE id = %d', Db::table( 'cert_templates' ), $id ) );
	}

	public function set_design( int $post_id, CertificateDesign $design ): void {
		$id = $this->ensure( $post_id );
		if ( $id <= 0 ) {
			return;
		}
		global $wpdb;
		$json = $design->is_plain() ? null : (string) wp_json_encode( $design->to_array() );
		Db::query(
			null === $json
				? SqlPart::of( 'UPDATE %i SET design = NULL, updated_at = %s WHERE id = %d', Db::table( 'cert_templates' ), Transaction::now(), $id )
				: SqlPart::of( 'UPDATE %i SET design = %s, updated_at = %s WHERE id = %d', Db::table( 'cert_templates' ), $json, Transaction::now(), $id )
		);
	}

	public function choices( CertTemplateKind $kind, string $lang = '', int $limit = self::CHOICES_LIMIT ): array {
		global $wpdb;
		$lang    = Language::normalize( '' !== $lang ? $lang : Switcher::current() );
		$default = Language::normalize( Providers::current()->default_language() );
		$limit   = max( 1, min( self::CHOICES_LIMIT, $limit ) );
		$rows    = Db::rows(

				"SELECT p.ID AS post_id, p.post_title, op.object_id AS template_id, op.lang, t.kind
				FROM %i p
				LEFT JOIN %i op ON op.post_id = p.ID AND op.object_type = %d
				LEFT JOIN %i t ON t.id = op.object_id
				WHERE p.post_type = %s AND p.post_status IN ('publish', 'private') AND COALESCE( t.kind, %d ) = %d
				ORDER BY p.post_date DESC, p.ID DESC LIMIT %d",
				$wpdb->posts,
				Db::table( 'object_posts' ),
				ObjectType::CERT_TEMPLATE->value,
				Db::table( 'cert_templates' ),
				PostTypes::CERTIFICATE_TPL,
				CertTemplateKind::COURSE->value,
				$kind->value,
				$limit * 4

		);
		$chosen = array();
		$rank   = array();
		$named  = array();
		foreach ( $rows as $row ) {
			$post_id  = (int) $row['post_id'];
			$template = (int) ( $row['template_id'] ?? 0 );
			$key      = $template > 0 ? 't' . $template : 'p' . $post_id;
			$row_lang = Language::normalize( (string) ( $row['lang'] ?? '' ) );
			$score    = $row_lang === $lang ? 3 : ( $row_lang === $default ? 2 : 1 );
			if ( isset( $rank[ $key ] ) && $rank[ $key ] >= $score ) {
				continue;
			}
			$rank[ $key ]   = $score;
			$chosen[ $key ] = array( $post_id, (string) $row['post_title'] );
		}
		foreach ( array_slice( $chosen, 0, $limit, true ) as $entry ) {
			$title                = trim( wp_strip_all_tags( html_entity_decode( $entry[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			$named[ $entry[0] ] = '' !== $title ? $title : __( '(no title)', 'rooster-lms' );
		}
		return Fold::sort_titles( $named );
	}

	public static function map_all(): int {
		global $wpdb;
		$posts = array_map(
			'intval',
			Db::col(

					"SELECT p.ID FROM %i p LEFT JOIN %i op ON op.post_id = p.ID WHERE p.post_type = %s AND p.post_status <> 'auto-draft' AND op.post_id IS NULL ORDER BY p.ID",
					$wpdb->posts,
					Db::table( 'object_posts' ),
					PostTypes::CERTIFICATE_TPL

			)
		);
		$map   = Services::cert_templates();
		$n     = 0;
		foreach ( $posts as $post_id ) {
			if ( $map->ensure( $post_id ) > 0 ) {
				++$n;
			}
		}
		return $n;
	}

	public function forget_post( int $post_id ): void {
		if ( $post_id <= 0 ) {
			return;
		}
		Transaction::run(
			static function () use ( $post_id ): void {
			$row = Db::row( 'SELECT object_type, object_id FROM %i WHERE post_id = %d FOR UPDATE', Db::table( 'object_posts' ), $post_id );
				if ( null === $row || ObjectType::CERT_TEMPLATE->value !== (int) $row['object_type'] ) {
					return;
				}
				$template = (int) $row['object_id'];
				Db::query( 'DELETE FROM %i WHERE post_id = %d', Db::table( 'object_posts' ), $post_id );
				if ( null === Db::value( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d LIMIT 1 FOR UPDATE', Db::table( 'object_posts' ), ObjectType::CERT_TEMPLATE->value, $template ) ) {
					Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'cert_templates' ), $template );
				}
			}
		);
		$this->forget();
	}

	public function forget(): void {
		$this->ids   = array();
		$this->kinds = array();
	}
}
