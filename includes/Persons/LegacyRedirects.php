<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\Ledger;
use RoosterLMS\Import\Posts\PersonsSource;

defined( 'ABSPATH' ) || exit;

final class LegacyRedirects {

	public const IMPORTED_OPTION = 'rooster_lms_persons_imported';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'template_redirect', array( self::class, 'maybe_redirect' ), 4 );
		add_action( 'rooster_lms_import_finished', array( self::class, 'import_finished' ), 10, 3 );
	}

	public static function imported(): bool {
		$all = wp_load_alloptions();
		return ! empty( $all[ self::IMPORTED_OPTION ] );
	}

	public static function import_finished( $run_id, $source, $status ): void {
		if ( \RoosterLMS\Import\Posts\PersonsSource::ID !== $source ) {
			return;
		}
		if ( 'done' === $status || ( 'failed' === $status && true === Services::runs()->get( (int) $run_id )?->ended_with_errors() ) ) {
			if ( ! self::imported() ) {
				update_option( self::IMPORTED_OPTION, 1, true );
			}
			return;
		}
		if ( 'undone' === $status && null === Services::imports()->finished( \RoosterLMS\Import\Posts\PersonsSource::ID ) ) {
			delete_option( self::IMPORTED_OPTION );
		}
	}

	public static function maybe_redirect(): void {
		$target = self::redirect_target();
		if ( '' !== $target && wp_safe_redirect( \RoosterLMS\Admin\View::sign( $target ), 301, 'Rooster LMS' ) ) {
			exit;
		}
	}

	public static function redirect_target(): string {
		if ( is_admin() || ! Settings::get( 'person_redirects' ) || ! self::imported() ) {
			return '';
		}
		return self::target();
	}

	public static function target(): string {
		if ( is_singular( 'post' ) ) {
			return self::person_url( (int) get_queried_object_id() );
		}
		if ( is_category() ) {
			return self::committee_url( (int) get_queried_object_id() );
		}
		if ( ! is_404() ) {
			return '';
		}
		$id = (int) get_query_var( 'p' );
		if ( $id <= 0 ) {
			$name = (string) get_query_var( 'name' );
			$id   = '' === $name ? 0 : self::post_named( $name );
		}
		if ( $id > 0 ) {
			return self::person_url( $id );
		}
		$path = trim( (string) get_query_var( 'category_name' ), '/' );
		if ( '' !== $path ) {
			$parts = explode( '/', $path );
			$term  = get_term_by( 'slug', sanitize_title( (string) end( $parts ) ), 'category' );
			return $term instanceof \WP_Term ? self::committee_url( (int) $term->term_id ) : '';
		}
		return '';
	}

	public static function person_url( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}
		$entry = ( new Ledger( PersonsSource::ID ) )->get_many( 'post', array( (string) $post_id ) )[ (string) $post_id ] ?? null;
		if ( null === $entry || $entry->object_id <= 0 ) {
			return '';
		}
		$person = Services::person_repo()->get( $entry->object_id );
		if ( null === $person || ! $person->is_published() || ! $person->has_page() ) {
			return '';
		}
		return Urls::profile( $person->slug );
	}

	public static function committee_url( int $term_id ): string {
		if ( $term_id <= 0 ) {
			return '';
		}
		$entry = ( new Ledger( PersonsSource::ID ) )->get_many( 'term', array( (string) $term_id ) )[ (string) $term_id ] ?? null;
		if ( null === $entry || $entry->object_id <= 0 ) {
			return '';
		}
		$group = Services::person_repo()->group( $entry->object_id );
		return null === $group || GroupState::ARCHIVED === $group->state ? '' : Urls::committee( $group );
	}

	private static function post_named( string $name ): int {
		global $wpdb;
		$names = array_values( array_unique( array( $name, sanitize_title( $name ), strtolower( rawurlencode( rawurldecode( $name ) ) ) ) ) );
		return (int) Db::value(

				"SELECT p.ID FROM %i p JOIN %i im ON im.source_lms = %s AND im.source_type = 'post' AND im.source_key = CAST(p.ID AS CHAR)
				WHERE p.post_type = 'post' AND p.post_name IN (" . implode( ',', array_fill( 0, count( $names ), '%s' ) ) . ') ORDER BY p.ID LIMIT 1',
				array_merge( array( $wpdb->posts, Db::table( 'import_map' ), PersonsSource::ID ), $names )

		);
	}
}
