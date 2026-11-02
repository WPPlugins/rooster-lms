<?php

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

namespace RoosterLMS\Categories;

use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class CategorySync {

	private const NOTICE_ARG = 'rooster_lms_notice';

	private static bool $registered = false;

	private static int $mirroring = 0;

	private static array $deleting_posts = array();

	private static bool $deferred = false;

	private static array $notices = array();

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'saved_term', array( $this, 'on_saved_term' ), 20, 5 );
		add_action( 'edit_term_taxonomy', array( $this, 'on_edit_term_taxonomy' ), 10, 3 );
		add_action( 'pre_delete_term', array( $this, 'on_pre_delete_term' ), 10, 2 );
		add_action( 'delete_term', array( $this, 'on_delete_term' ), 10, 5 );
		add_action( 'split_shared_term', array( $this, 'on_split_shared_term' ), 10, 4 );
		add_action( 'set_object_terms', array( $this, 'on_set_object_terms' ), 10, 6 );
		add_action( 'deleted_term_relationships', array( $this, 'on_deleted_term_relationships' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'on_before_delete_post' ), 10, 2 );
		add_action( 'deleted_post', array( $this, 'on_deleted_post' ), 10, 2 );
		add_action( 'pll_save_term', array( $this, 'on_provider_term' ), 10, 3 );
		add_action( 'icl_save_term_translation', array( $this, 'on_wpml_term_translation' ), 10, 2 );
		add_action( 'delete_attachment', array( $this, 'on_delete_attachment' ), 10, 2 );
		add_filter( 'redirect_term_location', array( $this, 'notice_location' ), 10, 2 );
		add_action( 'shutdown', array( $this, 'on_shutdown' ), 1, 0 );
	}

	public static function mirroring( callable $callback ): mixed {
		++self::$mirroring;
		try {
			return $callback();
		} finally {
			--self::$mirroring;
		}
	}

	public static function is_mirroring(): bool {
		return self::$mirroring > 0;
	}

	public static function guard( callable $callback, string $taxonomy, int $term_id = 0 ): mixed {
		try {
			return $callback();
		} catch ( DomainError $e ) {
			$reason = (string) ( $e->data['reason'] ?? '' );
			if ( ErrorCode::INVALID === $e->error && in_array( $reason, array( 'cycle', 'taxonomy', 'not_active' ), true ) && $term_id > 0 ) {
				self::$notices[] = 'category_parent_kept';
				try {
					Services::reset();
					$category = Services::category_repo()->for_term( $term_id );
					if ( null !== $category ) {
						Services::categories()->mirror_terms( array( $category->id ) );
					}
				} catch ( \Throwable $inner ) {
					self::failed( $inner, $taxonomy );
				}
				return null;
			}
			self::failed( $e, $taxonomy );
			return null;
		} catch ( \Throwable $e ) {
			self::failed( $e, $taxonomy );
			return null;
		}
	}

	public static function notices(): array {
		return self::$notices;
	}

	public static function forget_notices(): void {
		self::$notices = array();
	}

	public function on_saved_term( $term_id, $tt_id = 0, $taxonomy = '', $update = false, $args = array() ): void {
		unset( $tt_id, $update, $args );
		if ( ! self::ours( $taxonomy ) || self::is_mirroring() ) {
			return;
		}
		$this->defer_scope();
		$term_id = (int) $term_id;
		self::guard( static fn() => Services::categories()->sync_term( $term_id, (string) $taxonomy ), (string) $taxonomy, $term_id );
	}

	public function on_edit_term_taxonomy( $tt_id, $taxonomy = '', $args = array() ): void {
		unset( $args );
		if ( ! self::ours( $taxonomy ) || self::is_mirroring() ) {
			return;
		}
		self::guard(
			static function () use ( $tt_id ): void {
				$row = TermRows::by_tt( (int) $tt_id );
				if ( null !== $row ) {
					CategoryService::note_parent_before( $row['term_id'], $row['parent'] );
				}
			},
			(string) $taxonomy
		);
	}

	public function on_pre_delete_term( $term_id, $taxonomy = '' ): void {
		if ( ! self::ours( $taxonomy ) ) {
			return;
		}
		Services::categories()->term_deleting( (int) $term_id, (string) $taxonomy );
	}

	public function on_delete_term( $term_id, $tt_id = 0, $taxonomy = '', $deleted_term = null, $object_ids = array() ): void {
		unset( $tt_id, $deleted_term, $object_ids );
		if ( ! self::ours( $taxonomy ) ) {
			return;
		}
		$this->defer_scope();
		$term_id = (int) $term_id;
		self::guard( static fn() => Services::categories()->forget_term( $term_id, (string) $taxonomy ), (string) $taxonomy, $term_id );
	}

	public function on_split_shared_term( $term_id, $new_term_id = 0, $tt_id = 0, $taxonomy = '' ): void {
		unset( $tt_id );
		if ( ! self::ours( $taxonomy ) ) {
			return;
		}
		self::guard( static fn() => Services::categories()->split_term( (int) $term_id, (int) $new_term_id, (string) $taxonomy ), (string) $taxonomy, (int) $new_term_id );
	}

	public function on_set_object_terms( $object_id, $terms = array(), $tt_ids = array(), $taxonomy = '', $append = false, $old_tt_ids = array() ): void {
		unset( $terms, $tt_ids, $append, $old_tt_ids );
		if ( ! self::ours( $taxonomy ) || self::is_mirroring() ) {
			return;
		}
		$this->defer_scope();
		$object_id = (int) $object_id;
		self::guard( static fn() => Services::categories()->sync_object_terms( $object_id, (string) $taxonomy ), (string) $taxonomy );
	}

	public function on_deleted_term_relationships( $object_id, $tt_ids = array(), $taxonomy = '' ): void {
		unset( $tt_ids );
		$object_id = (int) $object_id;
		if ( ! self::ours( $taxonomy ) || self::is_mirroring() || isset( self::$deleting_posts[ $object_id ] ) ) {
			return;
		}
		$this->defer_scope();
		self::guard( static fn() => Services::categories()->sync_object_terms( $object_id, (string) $taxonomy ), (string) $taxonomy );
	}

	public function on_before_delete_post( $post_id, $post = null ): void {
		unset( $post );
		self::$deleting_posts[ (int) $post_id ] = true;
	}

	public function on_deleted_post( $post_id, $post = null ): void {
		unset( $post );
		unset( self::$deleting_posts[ (int) $post_id ] );
	}

	public function on_provider_term( $term_id, $taxonomy = '', $translations = array() ): void {
		unset( $translations );
		if ( ! self::ours( $taxonomy ) || self::is_mirroring() ) {
			return;
		}
		$term_id = (int) $term_id;
		self::guard(
			static function () use ( $term_id, $taxonomy ): void {
				Services::categories()->sync_term( $term_id, (string) $taxonomy );
				Services::categories()->reconcile_term( $term_id );
			},
			(string) $taxonomy,
			$term_id
		);
	}

	public function on_wpml_term_translation( $original = null, $translated = null ): void {
		if ( self::is_mirroring() ) {
			return;
		}
		foreach ( array( $translated, $original ) as $term ) {
			$data     = is_object( $term ) ? get_object_vars( $term ) : ( is_array( $term ) ? $term : array( 'term_id' => $term ) );
			$term_id  = (int) ( $data['term_id'] ?? 0 );
			$row      = $term_id > 0 ? ( TermRows::terms( array( $term_id ) )[ $term_id ] ?? null ) : null;
			$taxonomy = null === $row ? '' : $row['taxonomy'];
			if ( ! self::ours( $taxonomy ) ) {
				continue;
			}
			self::guard(
				static function () use ( $term_id, $taxonomy ): void {
					Services::categories()->sync_term( $term_id, $taxonomy );
					Services::categories()->reconcile_term( $term_id );
				},
				$taxonomy,
				$term_id
			);
		}
	}

	public function on_delete_attachment( $post_id, $post = null ): void {
		unset( $post );
		$post_id = (int) $post_id;
		self::guard( static fn() => Services::categories()->forget_image( $post_id ), CategoryTaxonomy::COURSE->taxonomy() );
	}

	public function notice_location( $location, $tax = null ) {
		unset( $tax );
		if ( ! is_string( $location ) || ! in_array( 'category_parent_kept', self::$notices, true ) ) {
			return $location;
		}
		return add_query_arg( self::NOTICE_ARG, 'category_parent_kept', $location );
	}

	public function on_shutdown(): void {
		if ( self::$deferred ) {
			self::$deferred = false;
			self::guard( static fn() => Services::categories()->bulk_exit(), CategoryTaxonomy::COURSE->taxonomy() );
		}
	}

	private function defer_scope(): void {
		$defer = wp_defer_term_counting();
		if ( $defer && ! self::$deferred && ! Services::categories()->in_bulk() ) {
			self::$deferred = true;
			Services::categories()->bulk_enter();
		} elseif ( ! $defer && self::$deferred ) {
			self::$deferred = false;
			self::guard( static fn() => Services::categories()->bulk_exit(), CategoryTaxonomy::COURSE->taxonomy() );
		}
	}

	private static function ours( $taxonomy ): bool {
		return is_string( $taxonomy ) && null !== CategoryTaxonomy::from_taxonomy( $taxonomy );
	}

	private static function failed( \Throwable $e, string $taxonomy ): void {
		if ( ! $e instanceof DbError && defined( 'ROOSTER_LMS_STRICT_LOCKS' ) && ROOSTER_LMS_STRICT_LOCKS ) {
			throw $e;
		}
		if ( $e instanceof DbError ) {
			error_log( 'rooster-lms: category sync failed, errno ' . (int) $e->errno ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log line, IDs and numbers only (P10).
		} else {
			error_log( 'rooster-lms: category sync failed, ' . get_class( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log line, the class name only (P10).
		}
		$tax = CategoryTaxonomy::from_taxonomy( $taxonomy );
		if ( null === $tax ) {
			return;
		}
		try {
			Services::reset();
			Services::categories()->schedule_rebuild( $tax );
		} catch ( \Throwable $inner ) {
			unset( $inner );
		}
	}
}
