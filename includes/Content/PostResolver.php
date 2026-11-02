<?php

namespace RoosterLMS\Content;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class PostResolver {

	private array $choices = array();

	private array $permalinks = array();

	private array $langs = array();

	public function for_objects( ObjectType $type, array $object_ids, string $lang = '', bool $with_meta = false ): array {
		$object_ids = CourseRepository::ids( $object_ids );
		$provider   = Providers::current();
		$lang       = '' !== $lang ? $lang : Switcher::current();
		$default    = $provider->default_language();
		$prefix     = $type->value . ':' . $lang . ':';
		$miss       = array();
		foreach ( $object_ids as $id ) {
			if ( ! isset( $this->choices[ $prefix . $id ] ) ) {
				$miss[] = $id;
			}
		}
		if ( array() !== $miss ) {
			global $wpdb;
			$table     = ObjectType::COURSE === $type ? Db::table( 'courses' ) : Db::table( 'units' );
			$rows      = Db::rows(

					'SELECT op.object_id, op.post_id, op.lang, o.home_post_id, p.post_status
					FROM %i op
					JOIN %i o ON o.id = op.object_id
					JOIN %i p ON p.ID = op.post_id
					WHERE op.object_type = %d AND op.object_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'object_posts' ), $table, $wpdb->posts, $type->value ), $miss )

			);
			$known     = array();
			$by_object = array();
			foreach ( $rows as $row ) {
				$post_id                 = (int) $row['post_id'];
				$object                  = (int) $row['object_id'];
				$known[ $post_id ]       = ObjectType::COURSE === $type ? $object : array( $object, (string) $row['lang'] );
				$this->langs[ $post_id ] = (string) $row['lang'];
				if ( ! $this->readable( $post_id, (string) $row['post_status'] ) ) {
					continue;
				}
				$by_object[ $object ][ (string) $row['lang'] ] = $post_id;
				if ( (int) $row['home_post_id'] === $post_id ) {
					$by_object[ $object ]['@home'] = $post_id;
				}
			}
			if ( ObjectType::COURSE === $type ) {
				Services::course_repo()->remember_posts( $known );
			} else {
				Services::unit_repo()->remember_posts( $known );
			}
			$chosen = array();
			foreach ( $miss as $id ) {
				$posts                          = $by_object[ $id ] ?? array();
				$this->choices[ $prefix . $id ] = $posts[ $lang ] ?? $posts[ $default ] ?? $posts['@home'] ?? 0;
				if ( $this->choices[ $prefix . $id ] > 0 ) {
					$chosen[] = $this->choices[ $prefix . $id ];
				}
			}
			if ( array() !== $chosen ) {
				_prime_post_caches( array_values( array_unique( $chosen ) ), 'polylang' === $provider->id(), false );
			}
		}
		$out = array();
		foreach ( $object_ids as $id ) {
			if ( $this->choices[ $prefix . $id ] > 0 ) {
				$out[ $id ] = $this->choices[ $prefix . $id ];
			}
		}
		if ( $with_meta && array() !== $out ) {
			update_postmeta_cache( array_values( array_unique( $out ) ) );
		}
		return $out;
	}

	public function language_of( int $post_id ): string {
		return $this->langs[ $post_id ] ?? '';
	}

	public function permalink( int $post_id ): string {
		if ( ! isset( $this->permalinks[ $post_id ] ) ) {
			$link                         = get_permalink( $post_id );
			$this->permalinks[ $post_id ] = is_string( $link ) ? $link : '';
		}
		return $this->permalinks[ $post_id ];
	}

	public function title( int $post_id ): string {
		return html_entity_decode( (string) get_post_field( 'post_title', $post_id, 'raw' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	public function titles( ObjectType $type, array $ids, string $lang = '' ): array {
		$ids = CourseRepository::ids( $ids );
		if ( array() === $ids ) {
			return array();
		}
		$posts = $this->for_objects( $type, $ids, $lang );
		$out   = array();
		foreach ( $ids as $id ) {
			$post_id = $posts[ $id ] ?? 0;
			if ( $post_id > 0 ) {
				$title = wp_strip_all_tags( $this->title( $post_id ) );
				$title = '' !== trim( $title ) ? $title : __( '(no title)', 'rooster-lms' );
			} else {
				$title = ObjectType::COURSE === $type
					/* translators: %d: course ID. */
					? sprintf( __( 'Unavailable course #%d', 'rooster-lms' ), $id )
					/* translators: %d: lesson ID. */
					: sprintf( __( 'Unavailable lesson #%d', 'rooster-lms' ), $id );
			}
			$out[ $id ] = array(
				'title'   => $title,
				'post_id' => $post_id,
			);
		}
		return $out;
	}

	public function forget(): void {
		$this->choices    = array();
		$this->permalinks = array();
		$this->langs      = array();
	}

	private function readable( int $post_id, string $status ): bool {
		if ( 'publish' === $status ) {
			return true;
		}
		if ( in_array( $status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return false;
		}
		return current_user_can( 'read_post', $post_id );
	}
}
