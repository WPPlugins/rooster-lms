<?php

namespace RoosterLMS\Categories;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\Lock;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class CategoryService {

	private const CHUNK = 500;

	private const MAX_SET = 5000;

	private static int $bulk_depth = 0;

	private static array $dirty = array();

	private static array $deleting = array();

	private static array $parents_before = array();

	private static bool $job = false;

	private static bool $remirroring = false;

	public function sync_term( int $term_id, string $taxonomy ): int {
		$tax = CategoryTaxonomy::from_taxonomy( $taxonomy );
		if ( null === $tax || $term_id <= 0 ) {
			return 0;
		}
		$row = TermRows::terms( array( $term_id ) )[ $term_id ] ?? null;
		if ( null === $row || $row['taxonomy'] !== $taxonomy || '' === self::term_lang( $term_id ) ) {
			unset( self::$parents_before[ $term_id ] );
			return 0;
		}
		$before = self::$parents_before[ $term_id ] ?? null;
		unset( self::$parents_before[ $term_id ] );
		$mirror = array();
		$id     = (int) Transaction::run(
			function () use ( $term_id, $tax, $before, &$mirror ): int {
				Lock::exclusive( $tax->lock_name() );
				$visited = array();
				$id      = $this->sync_locked( $term_id, $tax, $visited, $before, $mirror );
				if ( $id > 0 ) {
					$this->reconcile_locked( $term_id, $tax );
				}
				return $id;
			}
		);
		if ( array() !== $mirror ) {
			$this->queue_mirror_terms( $tax, $mirror );
		}
		return $id;
	}

	public function term_deleting( int $term_id, string $taxonomy ): void {
		if ( null !== CategoryTaxonomy::from_taxonomy( $taxonomy ) && $term_id > 0 ) {
			self::$deleting[ $term_id ] = true;
		}
	}

	public static function note_parent_before( int $term_id, int $parent_term ): void {
		if ( $term_id > 0 ) {
			self::$parents_before[ $term_id ] = max( 0, $parent_term );
		}
	}

	public function forget_term( int $term_id, string $taxonomy ): void {
		$tax = CategoryTaxonomy::from_taxonomy( $taxonomy );
		unset( self::$deleting[ $term_id ], self::$parents_before[ $term_id ] );
		if ( null === $tax || $term_id <= 0 ) {
			return;
		}
		$mirror = array();
		Transaction::run(
			function () use ( $term_id, $tax, &$mirror ): void {
			Lock::exclusive( $tax->lock_name() );
				$row = Db::row( 'SELECT category_id FROM %i WHERE term_id = %d FOR UPDATE', Db::table( 'category_terms' ), $term_id );
				if ( null === $row ) {
					return;
				}
				$category_id = (int) $row['category_id'];
				Db::query( 'DELETE FROM %i WHERE term_id = %d', Db::table( 'category_terms' ), $term_id );
				$left = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE category_id = %d FOR UPDATE', Db::table( 'category_terms' ), $category_id );
				$this->forget_memos();
				if ( $left > 0 ) {
					$mirror = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE parent_id = %d AND state = 1 FOR UPDATE', Db::table( 'categories' ), $category_id ) );
					return;
				}
				$mirror = $this->delete_locked( $category_id, $tax, $this->actor() );
			}
		);
		if ( array() !== $mirror ) {
			$this->queue_mirror_terms( $tax, $mirror );
		}
	}

	public function split_term( int $old_term_id, int $new_term_id, string $taxonomy ): void {
		$tax = CategoryTaxonomy::from_taxonomy( $taxonomy );
		if ( null === $tax || $old_term_id <= 0 || $new_term_id <= 0 ) {
			return;
		}
		Transaction::run(
			function () use ( $old_term_id, $new_term_id, $tax ): void {
			Lock::exclusive( $tax->lock_name() );
				$row = Db::row(

						'SELECT ct.category_id FROM %i ct JOIN %i c ON c.id = ct.category_id AND c.taxonomy = %d WHERE ct.term_id = %d FOR UPDATE',
						Db::table( 'category_terms' ),
						Db::table( 'categories' ),
						$tax->value,
						$old_term_id

				);
				if ( null === $row ) {
					return;
				}
				Db::query( 'UPDATE %i SET term_id = %d WHERE term_id = %d', Db::table( 'category_terms' ), $new_term_id, $old_term_id );
				$this->forget_memos();
			}
		);
	}

	public function reconcile_term( int $term_id ): void {
		$category = Services::category_repo()->for_term( $term_id );
		if ( null === $category ) {
			return;
		}
		$tax = $category->taxonomy;
		Transaction::run(
			function () use ( $term_id, $tax ): void {
				Lock::exclusive( $tax->lock_name() );
				$this->reconcile_locked( $term_id, $tax );
			}
		);
	}

	public function merge( int $from_id, int $into_id, Actor $actor ): Category {
		Authorize::manage_categories( $actor );
		$from = Services::category_repo()->get( $from_id );
		if ( null === $from || $from_id === $into_id ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$tax    = $from->taxonomy;
		$mirror = array();
		Transaction::run(
			function () use ( $from_id, $into_id, $tax, $actor, &$mirror ): void {
				Lock::exclusive( $tax->lock_name() );
				$mirror = $this->merge_locked( $from_id, $into_id, $tax, $actor, true );
			}
		);
		if ( array() !== $mirror ) {
			$this->queue_mirror_terms( $tax, $mirror );
		}
		Services::category_repo()->forget();
		$into = Services::category_repo()->get( $into_id );
		if ( null === $into ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $into;
	}

	public function sync_object_terms( int $post_id, string $taxonomy ): bool {
		$tax  = CategoryTaxonomy::from_taxonomy( $taxonomy );
		$post = null === $tax ? null : get_post( $post_id );
		if ( null === $tax || ! $post instanceof \WP_Post || ! in_array( $post->post_type, $tax->post_types(), true ) ) {
			return false;
		}
		$map = self::post_map( $post_id );
		if ( null === $map || $map['type'] !== $tax->object_type() ) {
			return false;
		}
		$this->map_terms( TermRows::object_terms( $post_id, $taxonomy ), $tax );
		return $this->file_from_post( $tax, $map['object_id'], $post_id, $map['lang'], false, $this->actor() );
	}

	public function sync_post_filings( int $post_id, bool $joined ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$map = self::post_map( $post_id );
		if ( null === $map ) {
			return;
		}
		foreach ( CategoryTaxonomy::cases() as $tax ) {
			if ( ! in_array( $post->post_type, $tax->post_types(), true ) || $map['type'] !== $tax->object_type() ) {
				continue;
			}
			$this->map_terms( TermRows::object_terms( $post_id, $tax->taxonomy() ), $tax );
			$this->file_from_post( $tax, $map['object_id'], $post_id, $map['lang'], $joined, $this->actor() );
		}
	}

	public function mirror_object( ObjectType $type, int $object_id ): void {
		$tax = CategoryTaxonomy::for_object_type( $type );
		if ( $object_id <= 0 || ! taxonomy_exists( $tax->taxonomy() ) ) {
			return;
		}
		$this->remirror_on_failure(
			$tax,
			fn() => $this->mirror_object_once( $type, $object_id, $tax )
		);
	}

	private function mirror_object_once( ObjectType $type, int $object_id, CategoryTaxonomy $tax ): void {
		Transaction::run(
			function () use ( $type, $object_id, $tax ): void {
			Lock::shared( $tax->lock_name() );
				if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', self::object_table( $type ), $object_id ) ) {
					return;
				}
				$filing = array_map( 'intval', Db::col( 'SELECT category_id FROM %i WHERE object_type = %d AND object_id = %d LOCK IN SHARE MODE', Db::table( 'category_objects' ), $type->value, $object_id ) );
				$posts  = array();
				foreach ( Db::rows( 'SELECT post_id, lang FROM %i WHERE object_type = %d AND object_id = %d ORDER BY post_id LOCK IN SHARE MODE', Db::table( 'object_posts' ), $type->value, $object_id ) as $row ) {
					$post = get_post( (int) $row['post_id'] );
					if ( $post instanceof \WP_Post && in_array( $post->post_type, $tax->post_types(), true ) ) {
						$posts[ (int) $row['post_id'] ] = (string) $row['lang'];
					}
				}
				if ( array() === $posts ) {
					return;
				}
				$wanted  = $this->category_terms_locked( $filing );
				$current = TermRows::object_terms_many( array_keys( $posts ), $tax->taxonomy() );
				$all     = array();
				foreach ( $current as $terms ) {
					$all = array_merge( $all, $terms );
				}
				$term_cats = $this->term_categories_locked( $all );
				foreach ( $posts as $post_id => $lang ) {
					$have    = $current[ $post_id ] ?? array();
					$desired = self::desired_terms( $filing, $wanted, $lang, $have, $term_cats );
					if ( $desired !== $have ) {
						Switcher::with(
							$lang,
							static fn() => CategorySync::mirroring(
								static fn() => self::core_write( static fn() => wp_set_object_terms( $post_id, $desired, $tax->taxonomy(), false ) )
							)
						);
					}
				}
			}
		);
	}

	private static function core_write( callable $write ): mixed {
		global $wpdb;
		$failed = static function () use ( $wpdb ): int {
			if ( '' === (string) $wpdb->last_error ) {
				return 0;
			}
			$errno = Db::errno();
			return in_array( $errno, DbError::RETRYABLE, true ) ? $errno : 0;
		};
		$doomed = 0;
		$watch  = static function ( $sql ) use ( $failed, &$doomed ) {
			if ( 0 === $doomed ) {
				$doomed = Transaction::is_doomed() ? 1213 : $failed();
			}
			if ( 0 !== $doomed ) {
				Transaction::note_error( $doomed );
				return '';
			}
			return $sql;
		};
		add_filter( 'query', $watch, PHP_INT_MAX );
		try {
			$result = $write();
		} finally {
			remove_filter( 'query', $watch, PHP_INT_MAX );
		}
		if ( 0 === $doomed ) {
			$doomed = $failed();
		}
		if ( 0 !== $doomed ) {
			Transaction::note_error( $doomed );
		}
		return $result;
	}

	public function mirror_terms( array $category_ids, bool $subtrees = false ): void {
		$by_tax = array();
		foreach ( Services::category_repo()->get_many( $category_ids ) as $category ) {
			$by_tax[ $category->taxonomy->value ][] = $category->id;
		}
		ksort( $by_tax );
		foreach ( $by_tax as $value => $ids ) {
			$tax = CategoryTaxonomy::from( $value );
			if ( ! taxonomy_exists( $tax->taxonomy() ) ) {
				continue;
			}
			$this->remirror_on_failure(
				$tax,
				function () use ( $tax, $ids, $subtrees ): void {
					Transaction::run(
						function () use ( $tax, $ids, $subtrees ): void {
							global $wpdb;
							Lock::shared( $tax->lock_name() );
							if ( $subtrees ) {
								$ids = $this->subtrees_locked( $ids );
							}
							$wanted = $this->mirror_parents_locked( $ids );
							$terms  = array();
							foreach ( $wanted as $by_term ) {
								$terms = array_merge( $terms, array_keys( $by_term ) );
							}
							$rows    = TermRows::terms( $terms );
							$changed = array();
							foreach ( $wanted as $by_term ) {
								foreach ( $by_term as $term_id => $parent ) {
									$row = $rows[ $term_id ] ?? null;
									if ( null === $row || $row['taxonomy'] !== $tax->taxonomy() || $row['parent'] === $parent ) {
										continue;
									}
									Db::query( 'UPDATE %i SET parent = %d WHERE term_taxonomy_id = %d', $wpdb->term_taxonomy, $parent, $row['tt_id'] );
									$changed[] = $term_id;
								}
							}
							if ( array() === $changed ) {
								return;
							}
							$taxonomy = $tax->taxonomy();
							Transaction::after_commit(
								static function () use ( $changed, $taxonomy ): void {
									clean_term_cache( $changed, $taxonomy );
								}
							);
						}
					);
				}
			);
		}
	}

	private function remirror_on_failure( CategoryTaxonomy $tax, callable $work ): void {
		try {
			$work();
		} catch ( DbError $e ) {
			if ( ! self::$remirroring ) {
				try {
					$this->schedule_remirror( $tax );
				} catch ( \Throwable $inner ) {
					unset( $inner );
				}
			}
			throw $e;
		}
	}

	private function subtrees_locked( array $category_ids ): array {
		$category_ids = CourseRepository::ids( $category_ids );
		if ( array() === $category_ids ) {
			return array();
		}
		$out = array_map(
			'intval',
			Db::col(

					'SELECT DISTINCT descendant_id FROM %i WHERE ancestor_id IN (' . implode( ',', array_fill( 0, count( $category_ids ), '%d' ) ) . ') ORDER BY descendant_id LOCK IN SHARE MODE',
					array_merge( array( Db::table( 'category_paths' ) ), $category_ids )

			)
		);
		return CourseRepository::ids( array_merge( $category_ids, $out ) );
	}

	public function forget_image( int $attachment_id ): void {
		if ( $attachment_id <= 0 ) {
			return;
		}
		global $wpdb;
		$candidates = array_map( 'intval', Db::col( 'SELECT /* outside-tx */ id FROM %i WHERE image_id = %d ORDER BY id', Db::table( 'categories' ), $attachment_id ) );
		if ( array() === $candidates ) {
			return;
		}
		$changed = array();
		Transaction::run(
			function () use ( $attachment_id, $candidates, &$changed ): void {
				foreach ( CategoryTaxonomy::cases() as $tax ) {
					Lock::shared( $tax->lock_name() );
				}
				$rows   = Db::rows(

						'SELECT id, taxonomy, image_id FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $candidates ), '%d' ) ) . ') ORDER BY id FOR UPDATE',
						array_merge( array( Db::table( 'categories' ) ), $candidates )

				);
				$events = array();
				foreach ( $rows as $row ) {
					if ( (int) $row['image_id'] === $attachment_id ) {
						$changed[] = (int) $row['id'];
						$events[]  = $this->category_event( Verb::CATEGORY_UPDATED, $this->actor(), (int) $row['id'], (int) $row['taxonomy'] );
					}
				}
				if ( array() === $changed ) {
					return;
				}
				Db::query(

						'UPDATE %i SET image_id = NULL WHERE id IN (' . implode( ',', array_fill( 0, count( $changed ), '%d' ) ) . ')',
						array_merge( array( Db::table( 'categories' ) ), $changed )

				);
				( new EventWriter() )->record( ...$events );
				$this->forget_memos();
				foreach ( $changed as $id ) {
					$this->changed_hook( $id, 'updated', $this->actor() );
				}
			}
		);
	}

	public function set_attributes( int $category_id, CategoryAttributes $patch, Actor $actor ): Category {
		Authorize::manage_categories( $actor );
		$category = Services::category_repo()->get( $category_id );
		if ( null === $category || ! $category->is_active() ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$changes = $patch->changes();
		if ( array_key_exists( 'image_id', $changes ) && null !== $changes['image_id'] && ! wp_attachment_is_image( (int) $changes['image_id'] ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'image' ) );
		}
		if ( array_key_exists( 'icon', $changes ) && 1 !== preg_match( '/^[a-z0-9-]{0,64}$/', (string) $changes['icon'] ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'icon' ) );
		}
		if ( array_key_exists( 'color', $changes ) ) {
			$changes['color'] = strtolower( (string) $changes['color'] );
			if ( '' !== $changes['color'] && 1 !== preg_match( '/^#[0-9a-f]{6}$/', $changes['color'] ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'color' ) );
			}
		}
		if ( array() === $changes ) {
			return $category;
		}
		$tax = $category->taxonomy;
		Transaction::run(
			function () use ( $category_id, $changes, $tax, $actor ): void {
				global $wpdb;
				Lock::shared( $tax->lock_name() );
				$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'categories' ), $category_id );
				if ( null === $row || CategoryState::ACTIVE->value !== (int) $row['state'] ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$current = Category::from_row( $row );
				$set     = array();
				if ( array_key_exists( 'image_id', $changes ) && $changes['image_id'] !== $current->image_id ) {
					$set[] = null === $changes['image_id'] ? SqlPart::of( 'image_id = NULL' ) : SqlPart::of( 'image_id = %d', $changes['image_id'] );
				}
				if ( array_key_exists( 'icon', $changes ) && $changes['icon'] !== $current->icon ) {
					$set[] = SqlPart::of( 'icon = %s', $changes['icon'] );
				}
				if ( array_key_exists( 'color', $changes ) && $changes['color'] !== $current->color ) {
					$set[] = SqlPart::of( 'color = %s', $changes['color'] );
				}
				if ( array_key_exists( 'course_order', $changes ) && $changes['course_order'] !== $current->course_order ) {
					$set[] = SqlPart::of( 'course_order = %d', $changes['course_order']->value );
				}
				if ( array() === $set ) {
					return;
				}
				Db::query( SqlPart::of( 'UPDATE %i SET ', Db::table( 'categories' ) )->add( SqlPart::join( ', ', $set ) )->add( SqlPart::of( ' WHERE id = %d', $category_id ) ) );
				( new EventWriter() )->record( $this->category_event( Verb::CATEGORY_UPDATED, $actor, $category_id, $tax->value ) );
				$this->forget_memos();
				$this->changed_hook( $category_id, 'updated', $actor );
			}
		);
		Services::category_repo()->forget();
		$out = Services::category_repo()->get( $category_id );
		if ( null === $out ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $out;
	}

	public function move( int $category_id, int $parent_id, int $position, Actor $actor ): Category {
		Authorize::manage_categories( $actor );
		$category = Services::category_repo()->get( $category_id );
		if ( null === $category || ! $category->is_active() ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$tax    = $category->taxonomy;
		$mirror = false;
		Transaction::run(
			function () use ( $category_id, $parent_id, $position, $tax, $actor, &$mirror ): void {
				Lock::exclusive( $tax->lock_name() );
				$mirror = $this->move_validated( $category_id, $parent_id, $position, $tax, $actor );
			}
		);
		if ( $mirror ) {
			$this->queue_mirror_terms( $tax, array( $category_id ) );
		}
		Services::category_repo()->forget();
		return Services::category_repo()->get( $category_id ) ?? $category;
	}

	public function reorder_children( CategoryTaxonomy $taxonomy, int $parent_id, array $category_ids, Actor $actor ): void {
		Authorize::manage_categories( $actor );
		$ids = array_map( 'intval', array_values( $category_ids ) );
		if ( count( $ids ) > self::MAX_SET ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'set_mismatch' ) );
		}
		Transaction::run(
			function () use ( $taxonomy, $parent_id, $ids, $actor ): void {
			Lock::exclusive( $taxonomy->lock_name() );
				$rows    = Db::rows( 'SELECT id, position FROM %i WHERE taxonomy = %d AND parent_id = %d AND state = 1 ORDER BY position, id FOR UPDATE', Db::table( 'categories' ), $taxonomy->value, $parent_id );
				$current = array_map( static fn( array $row ): int => (int) $row['id'], $rows );
				if ( ! self::same_set( $current, $ids ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'set_mismatch' ) );
				}
				$positions = array();
				foreach ( $rows as $row ) {
					$positions[ (int) $row['id'] ] = (int) $row['position'];
				}
				$want = array();
				foreach ( $ids as $i => $id ) {
					if ( $positions[ $id ] !== $i + 1 ) {
						$want[ $id ] = $i + 1;
					}
				}
				if ( $current === $ids && array() === $want ) {
					return;
				}
				$this->write_positions( 'categories', $want );
				$this->renumber( $taxonomy );
				( new EventWriter() )->record( $this->category_event( Verb::CATEGORY_REORDERED, $actor, $parent_id, $taxonomy->value ) );
				$this->forget_memos();
				$this->changed_hook( $parent_id, 'reordered', $actor );
			}
		);
	}

	public function reorder_objects( int $category_id, array $object_ids, Actor $actor ): void {
		Authorize::manage_categories( $actor );
		$ids = array_map( 'intval', array_values( $object_ids ) );
		if ( count( $ids ) > self::MAX_SET ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'set_mismatch' ) );
		}
		$this->order_objects(
			$category_id,
			$actor,
			static function ( array $current ) use ( $ids ): array {
				if ( ! self::same_set( $current, $ids ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'set_mismatch' ) );
				}
				return $ids;
			}
		);
	}

	public function move_object( int $category_id, int $object_id, int $position, Actor $actor ): void {
		Authorize::manage_categories( $actor );
		$this->order_objects(
			$category_id,
			$actor,
			static function ( array $current ) use ( $object_id, $position ): array {
				$at = array_search( $object_id, $current, true );
				if ( false === $at ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$rest = $current;
				array_splice( $rest, (int) $at, 1 );
				$index = $position <= 0 || $position > count( $rest ) + 1 ? count( $rest ) : $position - 1;
				array_splice( $rest, $index, 0, array( $object_id ) );
				return $rest;
			}
		);
	}

	public function set_filing( ObjectType $type, int $object_id, array $category_ids, Actor $actor ): bool {
		$tax = CategoryTaxonomy::for_object_type( $type );
		if ( ! $actor->is_trusted() ) {
			$home = ObjectType::COURSE === $type
				? (int) ( Services::course_repo()->get( $object_id )->home_post_id ?? 0 )
				: (int) ( Services::unit_repo()->get_many( array( $object_id ) )[ $object_id ]->home_post_id ?? 0 );
			if ( $home <= 0 ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			Authorize::edit_post( $actor, $home );
			$object = get_taxonomy( $tax->taxonomy() );
			$cap    = $object instanceof \WP_Taxonomy ? (string) $object->cap->assign_terms : ( ObjectType::COURSE === $type ? 'edit_rooster_courses' : 'edit_rooster_lessons' );
			if ( ! Users::can( $actor->user_id, $cap ) ) {
				DomainError::raise( ErrorCode::FORBIDDEN );
			}
		}
		$wanted = CourseRepository::ids( $category_ids );
		$result = $this->write_filing(
			$tax,
			$object_id,
			function ( array $old ) use ( $wanted, $tax ): array {
				unset( $old );
				if ( array() === $wanted ) {
					return array();
				}
			$rows  = Db::rows(

						'SELECT /* stable under tree lock */ id, taxonomy, state FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $wanted ), '%d' ) ) . ')',
						array_merge( array( Db::table( 'categories' ) ), $wanted )

				);
				$found = array();
				foreach ( $rows as $row ) {
					$found[ (int) $row['id'] ] = $row;
				}
				foreach ( $wanted as $id ) {
					if ( ! isset( $found[ $id ] ) || CategoryState::ACTIVE->value !== (int) $found[ $id ]['state'] ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_active' ) );
					}
					if ( $tax->value !== (int) $found[ $id ]['taxonomy'] ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'taxonomy' ) );
					}
				}
				return $wanted;
			},
			$actor,
			false
		);
		if ( null === $result ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $result;
	}

	public function adopt_terms( CategoryTaxonomy $tax, array $groups, Actor $actor ): array {
		Authorize::manage_categories( $actor );
		return $this->bulk(
			function () use ( $tax, $groups, $actor ): array {
				$out = array();
				foreach ( $groups as $group ) {
					$terms = array();
					foreach ( (array) ( $group['terms'] ?? array() ) as $lang => $term_id ) {
						$lang = Language::normalize( (string) $lang );
						if ( '' !== $lang && (int) $term_id > 0 ) {
							$terms[ $lang ] = (int) $term_id;
						}
					}
					if ( array() === $terms ) {
						continue;
					}
					$parent_term = max( 0, (int) ( $group['parent_term_id'] ?? 0 ) );
					$category_id = (int) Transaction::run(
						function () use ( $tax, $terms, $parent_term, $actor ): int {
					Lock::exclusive( $tax->lock_name() );
							$ids      = array_values( $terms );
							$mapped   = array();
							$category = 0;
							foreach ( Db::rows( 'SELECT term_id, category_id FROM %i WHERE term_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY category_id FOR UPDATE', array_merge( array( Db::table( 'category_terms' ) ), $ids ) ) as $row ) {
								$mapped[ (int) $row['term_id'] ] = true;
								$category                        = 0 === $category ? (int) $row['category_id'] : $category;
							}
							if ( 0 === $category ) {
								$parent   = $parent_term > 0 ? (int) Db::value( 'SELECT category_id FROM %i WHERE term_id = %d FOR UPDATE', Db::table( 'category_terms' ), $parent_term ) : 0;
								$category = $this->create_locked( $tax, $parent );
								( new EventWriter() )->record( $this->category_event( Verb::CATEGORY_CREATED, $actor, $category, $tax->value ) );
								$this->changed_hook( $category, 'created', $actor );
							}
							foreach ( $terms as $lang => $term_id ) {
								if ( ! isset( $mapped[ $term_id ] ) && $this->slot_free_locked( $category, $lang, $term_id ) ) {
									Db::query( 'INSERT INTO %i (term_id, category_id, lang) VALUES (%d, %d, %s)', Db::table( 'category_terms' ), $term_id, $category, $lang );
								}
							}
							$this->forget_memos();
							return $category;
						}
					);
					foreach ( $terms as $term_id ) {
						$out[ $term_id ] = $category_id;
					}
				}
				return $out;
			}
		);
	}

	public function bulk( callable $callback ): mixed {
		$this->bulk_enter();
		try {
			return $callback();
		} finally {
			$this->bulk_exit();
		}
	}

	public function bulk_enter(): void {
		++self::$bulk_depth;
	}

	public function bulk_exit(): void {
		if ( self::$bulk_depth <= 0 ) {
			return;
		}
		--self::$bulk_depth;
		if ( self::$bulk_depth > 0 || self::$job ) {
			return;
		}
		$dirty       = array_keys( self::$dirty );
		self::$dirty = array();
		sort( $dirty );
		foreach ( $dirty as $value ) {
			$this->flush( CategoryTaxonomy::from( $value ) );
		}
	}

	public function in_bulk(): bool {
		return self::$bulk_depth > 0;
	}

	public function schedule_rebuild( CategoryTaxonomy $taxonomy ): void {
		self::queue_run( CategoryJobs::kind( CategoryJobs::HOOK, $taxonomy ), CategoryJobs::HOOK, $taxonomy );
	}

	public function schedule_remirror( CategoryTaxonomy $taxonomy ): void {
		self::queue_run( CategoryJobs::kind( CategoryJobs::MIRROR_HOOK, $taxonomy ), CategoryJobs::MIRROR_HOOK, $taxonomy );
	}

	public function rebuild_batch( CategoryTaxonomy $taxonomy, array $cursor, int $limit ): ?array {
		$phase     = max( 1, (int) ( $cursor['phase'] ?? 1 ) );
		$after     = max( 0, (int) ( $cursor['after'] ?? 0 ) );
		$limit     = max( 1, $limit );
		$was       = self::$job;
		self::$job = true;
		try {
			if ( 1 === $phase ) {
				$terms = TermRows::taxonomy_terms( $taxonomy->taxonomy(), $after, $limit );
				foreach ( $terms as $term ) {
					$this->sync_term( $term['term_id'], $taxonomy->taxonomy() );
				}
				foreach ( $terms as $term ) {
					$this->reconcile_term( $term['term_id'] );
				}
				self::$dirty[ $taxonomy->value ] = true;
				return count( $terms ) < $limit ? array(
					'phase' => 2,
					'after' => 0,
				) : array(
					'phase' => 1,
					'after' => (int) end( $terms )['term_id'],
				);
			}
			if ( 2 === $phase ) {
				$type = $taxonomy->object_type();
				global $wpdb;
				$objects = array_map( 'intval', Db::col( 'SELECT /* outside-tx */ DISTINCT object_id FROM %i WHERE object_type = %d AND object_id > %d ORDER BY object_id LIMIT %d', Db::table( 'object_posts' ), $type->value, $after, $limit ) );
				foreach ( $objects as $object_id ) {
					$this->rebuild_object( $taxonomy, $object_id );
				}
				return count( $objects ) < $limit ? array(
					'phase' => 3,
					'after' => 0,
				) : array(
					'phase' => 2,
					'after' => (int) end( $objects ),
				);
			}
			self::$job = false;
			unset( self::$dirty[ $taxonomy->value ] );
			if ( 0 === $after ) {
				Transaction::run(
					function () use ( $taxonomy ): void {
						Lock::exclusive( $taxonomy->lock_name() );
						$this->renumber( $taxonomy );
					}
				);
			}
			global $wpdb;
			$ids = array_map( 'intval', Db::col( 'SELECT /* outside-tx */ id FROM %i WHERE taxonomy = %d AND state = 1 AND id > %d ORDER BY id LIMIT %d', Db::table( 'categories' ), $taxonomy->value, $after, CategoryCounts::CHUNK ) );
			if ( array() !== $ids ) {
				Transaction::run(
					static function () use ( $taxonomy, $ids ): void {
						Lock::exclusive( $taxonomy->lock_name() );
						Services::category_counts()->recount( $taxonomy, $ids );
					}
				);
			}
			$this->forget_memos();
			return count( $ids ) < CategoryCounts::CHUNK ? null : array(
				'phase' => 3,
				'after' => (int) end( $ids ),
			);
		} finally {
			self::$job = $was;
		}
	}

	public function remirror_batch( CategoryTaxonomy $taxonomy, array $cursor, int $limit ): ?array {
		$was               = self::$remirroring;
		self::$remirroring = true;
		try {
			return $this->remirror_step( $taxonomy, $cursor, $limit );
		} finally {
			self::$remirroring = $was;
		}
	}

	private function remirror_step( CategoryTaxonomy $taxonomy, array $cursor, int $limit ): ?array {
		$phase = max( 1, (int) ( $cursor['phase'] ?? 1 ) );
		$after = max( 0, (int) ( $cursor['after'] ?? 0 ) );
		$limit = max( 1, $limit );
		if ( 1 === $phase ) {
			$ids = array_map( 'intval', Db::col( 'SELECT /* outside-tx */ id FROM %i WHERE taxonomy = %d AND state = 1 AND id > %d ORDER BY id LIMIT %d', Db::table( 'categories' ), $taxonomy->value, $after, $limit ) );
			if ( array() !== $ids ) {
				$this->mirror_terms( $ids );
			}
			return count( $ids ) < $limit ? array(
				'phase' => 2,
				'after' => 0,
			) : array(
				'phase' => 1,
				'after' => (int) end( $ids ),
			);
		}
		$type    = $taxonomy->object_type();
		$objects = array_map( 'intval', Db::col( 'SELECT /* outside-tx */ DISTINCT object_id FROM %i WHERE object_type = %d AND object_id > %d ORDER BY object_id LIMIT %d', Db::table( 'object_posts' ), $type->value, $after, $limit ) );
		foreach ( $objects as $object_id ) {
			$this->mirror_object( $type, $object_id );
		}
		return count( $objects ) < $limit ? null : array(
			'phase' => 2,
			'after' => (int) end( $objects ),
		);
	}

	private function sync_locked( int $term_id, CategoryTaxonomy $tax, array &$visited, ?int $before, array &$mirror ): int {
		$visited[ $term_id ] = true;
		$row                 = TermRows::terms( array( $term_id ) )[ $term_id ] ?? null;
		$lang                = self::term_lang( $term_id );
		if ( null === $row || $row['taxonomy'] !== $tax->taxonomy() || '' === $lang ) {
			return 0;
		}
		$mapped = Db::row( 'SELECT category_id, lang FROM %i WHERE term_id = %d FOR UPDATE', Db::table( 'category_terms' ), $term_id );
		if ( null !== $mapped ) {
			$category_id = (int) $mapped['category_id'];
			if ( $lang !== (string) $mapped['lang'] && $this->slot_free_locked( $category_id, $lang, $term_id ) ) {
				Db::query( 'UPDATE %i SET lang = %s WHERE term_id = %d', Db::table( 'category_terms' ), $lang, $term_id );
				$this->forget_memos();
			}
			if ( null !== $before && $before !== $row['parent'] ) {
				$this->parent_rule_locked( $category_id, $term_id, $row['parent'], $lang, $tax, $visited, $mirror );
			}
			return $category_id;
		}
		$translations = array_values(
			array_diff( array_map( 'intval', Providers::current()->term_translations( $term_id ) ), array( $term_id ) )
		);
		if ( array() !== $translations ) {
			$rows = Db::rows(

					'SELECT ct.category_id FROM %i ct JOIN %i c ON c.id = ct.category_id AND c.taxonomy = %d AND c.state = 1
					WHERE ct.term_id IN (' . implode( ',', array_fill( 0, count( $translations ), '%d' ) ) . ') ORDER BY ct.category_id FOR UPDATE',
					array_merge( array( Db::table( 'category_terms' ), Db::table( 'categories' ), $tax->value ), $translations )

			);
			foreach ( $rows as $candidate ) {
				$category_id = (int) $candidate['category_id'];
				if ( $this->slot_free_locked( $category_id, $lang, $term_id ) ) {
					Db::query( 'INSERT INTO %i (term_id, category_id, lang) VALUES (%d, %d, %s)', Db::table( 'category_terms' ), $term_id, $category_id, $lang );
					$this->forget_memos();
					$mirror[] = $category_id;
					return $category_id;
				}
			}
		}
		$parent_category = 0;
		$parent_term     = $row['parent'];
		if ( $parent_term > 0 && ! isset( $visited[ $parent_term ] ) ) {
			$parent_row = TermRows::terms( array( $parent_term ) )[ $parent_term ] ?? null;
			if ( null !== $parent_row && $parent_row['taxonomy'] === $tax->taxonomy() ) {
				$parent_category = $this->sync_locked( $parent_term, $tax, $visited, null, $mirror );
			}
		}
		$category_id = $this->create_locked( $tax, $parent_category );
		Db::query( 'INSERT INTO %i (term_id, category_id, lang) VALUES (%d, %d, %s)', Db::table( 'category_terms' ), $term_id, $category_id, $lang );
		$actor = $this->actor();
		( new EventWriter() )->record( $this->category_event( Verb::CATEGORY_CREATED, $actor, $category_id, $tax->value ) );
		$this->forget_memos();
		$this->changed_hook( $category_id, 'created', $actor );
		return $category_id;
	}

	private function parent_rule_locked( int $category_id, int $term_id, int $parent_term, string $lang, CategoryTaxonomy $tax, array &$visited, array &$mirror ): void {
		$expected = $this->mirror_parents_locked( array( $category_id ) )[ $category_id ][ $term_id ] ?? 0;
		if ( $parent_term === $expected ) {
			return;
		}
		$provider = Providers::current();
		if ( 0 === $parent_term ) {
			if ( 'none' !== $provider->id() && Language::normalize( $provider->default_language() ) !== $lang ) {
				$mirror[] = $category_id;
				return;
			}
			$target = 0;
		} else {
			$parent_row = TermRows::terms( array( $parent_term ) )[ $parent_term ] ?? null;
			if ( null === $parent_row || $parent_row['taxonomy'] !== $tax->taxonomy() ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'taxonomy' ) );
			}
			$target = $this->sync_locked( $parent_term, $tax, $visited, null, $mirror );
			if ( $target <= 0 ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_active' ) );
			}
		}
		$current = Category::from_row( (array) $this->category_row_locked( $category_id ) );
		if ( $current->parent_id === $target ) {
			$mirror[] = $category_id;
			return;
		}
		$this->move_validated( $category_id, $target, 0, $tax, $this->actor() );
		$mirror[] = $category_id;
	}

	private function move_validated( int $category_id, int $parent_id, int $position, CategoryTaxonomy $tax, Actor $actor ): bool {
		$node = $this->category_row_locked( $category_id );
		if ( null === $node || CategoryState::ACTIVE->value !== (int) $node['state'] || $tax->value !== (int) $node['taxonomy'] ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $parent_id > 0 ) {
			if ( $parent_id === $category_id ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cycle' ) );
			}
			$parent = $this->category_row_locked( $parent_id );
			if ( null === $parent || CategoryState::ACTIVE->value !== (int) $parent['state'] ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_active' ) );
			}
			if ( $tax->value !== (int) $parent['taxonomy'] ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'taxonomy' ) );
			}
			if ( null !== Db::value( 'SELECT depth FROM %i WHERE ancestor_id = %d AND descendant_id = %d FOR UPDATE', Db::table( 'category_paths' ), $category_id, $parent_id ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cycle' ) );
			}
		}
		$old_parent   = (int) $node['parent_id'];
		$old_position = (int) $node['position'];
		$affected     = $this->move_locked( $category_id, $parent_id, $position, $tax );
		if ( null === $affected ) {
			return false;
		}
		$this->renumber( $tax );
		if ( array() !== $affected ) {
			$this->recount( $tax, $affected );
		}
		( new EventWriter() )->record( $this->category_event( Verb::CATEGORY_MOVED, $actor, $category_id, $tax->value, $old_parent, $old_position ) );
		$this->forget_memos();
		$this->changed_hook( $category_id, 'moved', $actor );
		return true;
	}

	private function move_locked( int $node, int $parent_id, int $position, CategoryTaxonomy $tax ): ?array {
		global $wpdb;
		$row        = (array) $this->category_row_locked( $node );
		$old_parent = (int) $row['parent_id'];
		$siblings   = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE taxonomy = %d AND parent_id = %d AND state = 1 ORDER BY position, id FOR UPDATE', Db::table( 'categories' ), $tax->value, $parent_id ) );
		$others     = array_values( array_diff( $siblings, array( $node ) ) );
		$index      = $position <= 0 || $position > count( $others ) + 1 ? count( $others ) : $position - 1;
		$new_order  = $others;
		array_splice( $new_order, $index, 0, array( $node ) );
		if ( $old_parent === $parent_id ) {
			$current = $this->positions_of( $siblings );
			$want    = array();
			foreach ( $new_order as $i => $id ) {
				if ( ( $current[ $id ] ?? 0 ) !== $i + 1 ) {
					$want[ $id ] = $i + 1;
				}
			}
			if ( $siblings === $new_order && array() === $want ) {
				return null;
			}
			$this->write_positions( 'categories', $want );
			return array();
		}
		$subtree = array();
		foreach ( Db::rows( 'SELECT descendant_id, depth FROM %i WHERE ancestor_id = %d FOR UPDATE', Db::table( 'category_paths' ), $node ) as $path ) {
			$subtree[ (int) $path['descendant_id'] ] = (int) $path['depth'];
		}
		$old_ancestors = array_map( 'intval', Db::col( 'SELECT ancestor_id FROM %i WHERE descendant_id = %d AND depth > 0 FOR UPDATE', Db::table( 'category_paths' ), $node ) );
		$s_ids         = array_keys( $subtree );
		if ( array() !== $old_ancestors ) {
			Db::query(

					'DELETE FROM %i WHERE descendant_id IN (' . implode( ',', array_fill( 0, count( $s_ids ), '%d' ) ) . ') AND ancestor_id IN (' . implode( ',', array_fill( 0, count( $old_ancestors ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'category_paths' ) ), $s_ids, $old_ancestors )

			);
		}
		$new_ancestors = array();
		$new_depth     = 0;
		if ( $parent_id > 0 ) {
			foreach ( Db::rows( 'SELECT ancestor_id, depth FROM %i WHERE descendant_id = %d FOR UPDATE', Db::table( 'category_paths' ), $parent_id ) as $path ) {
				$new_ancestors[ (int) $path['ancestor_id'] ] = (int) $path['depth'];
			}
			$new_depth = (int) ( $this->category_row_locked( $parent_id )['depth'] ?? 0 ) + 1;
		}
		$values = array();
		foreach ( $new_ancestors as $ancestor => $a_depth ) {
			foreach ( $subtree as $descendant => $s_depth ) {
				$values[] = SqlPart::of( '(%d, %d, %d)', $ancestor, $descendant, $a_depth + $s_depth + 1 );
			}
		}
		foreach ( array_chunk( $values, self::CHUNK ) as $chunk ) {
			Db::query( SqlPart::of( 'INSERT INTO %i (ancestor_id, descendant_id, depth) VALUES ', Db::table( 'category_paths' ) )->add( SqlPart::join( ', ', $chunk ) ) );
		}
		Db::query( 'UPDATE %i SET parent_id = %d WHERE id = %d', Db::table( 'categories' ), $parent_id, $node );
		Db::query(

				'UPDATE %i c JOIN %i p ON p.descendant_id = c.id AND p.ancestor_id = %d SET c.depth = %d + p.depth',
				Db::table( 'categories' ),
				Db::table( 'category_paths' ),
				$node,
				$new_depth

		);
		$old_group = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE taxonomy = %d AND parent_id = %d AND state = 1 AND id <> %d ORDER BY position, id FOR UPDATE', Db::table( 'categories' ), $tax->value, $old_parent, $node ) );
		$want      = array();
		$current   = $this->positions_of( array_merge( $old_group, $new_order ) );
		foreach ( $old_group as $i => $id ) {
			if ( ( $current[ $id ] ?? 0 ) !== $i + 1 ) {
				$want[ $id ] = $i + 1;
			}
		}
		foreach ( $new_order as $i => $id ) {
			if ( $id === $node || ( $current[ $id ] ?? 0 ) !== $i + 1 ) {
				$want[ $id ] = $i + 1;
			}
		}
		$this->write_positions( 'categories', $want );
		return array_values( array_unique( array_merge( $old_ancestors, array_keys( $new_ancestors ) ) ) );
	}

	private function create_locked( CategoryTaxonomy $tax, int $parent_id ): int {
		$depth = 0;
		if ( $parent_id > 0 ) {
			$parent = $this->category_row_locked( $parent_id );
			if ( null === $parent || CategoryState::ACTIVE->value !== (int) $parent['state'] ) {
				$parent_id = 0;
			} else {
				$depth = (int) $parent['depth'] + 1;
			}
		}
		$position = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE taxonomy = %d AND parent_id = %d AND state = 1 FOR UPDATE', Db::table( 'categories' ), $tax->value, $parent_id ) + 1;
		Db::query(

				'INSERT INTO %i (taxonomy, parent_id, position, depth, tree_rank, course_order, state) VALUES (%d, %d, %d, %d, 0, %d, %d)',
				Db::table( 'categories' ),
				$tax->value,
				$parent_id,
				$position,
				$depth,
				CourseOrder::MANUAL->value,
				CategoryState::ACTIVE->value

		);
		$id = Db::insert_id();
		Db::query( 'INSERT INTO %i (ancestor_id, descendant_id, depth) VALUES (%d, %d, 0)', Db::table( 'category_paths' ), $id, $id );
		if ( $parent_id > 0 ) {
			Db::query(

					'INSERT INTO %i (ancestor_id, descendant_id, depth) SELECT ancestor_id, %d, depth + 1 FROM %i WHERE descendant_id = %d',
					Db::table( 'category_paths' ),
					$id,
					Db::table( 'category_paths' ),
					$parent_id

			);
		}
		if ( $this->deferring() ) {
			self::$dirty[ $tax->value ] = true;
			return $id;
		}
		if ( $parent_id > 0 ) {
			$after = (int) Db::value(

					'SELECT COALESCE(MAX(c.tree_rank), 0) FROM %i p JOIN %i c ON c.id = p.descendant_id AND c.state = 1 WHERE p.ancestor_id = %d AND c.id <> %d FOR UPDATE',
					Db::table( 'category_paths' ),
					Db::table( 'categories' ),
					$parent_id,
					$id

			);
		} else {
			$after = (int) Db::value( 'SELECT COALESCE(MAX(tree_rank), 0) FROM %i WHERE taxonomy = %d AND state = 1 AND id <> %d FOR UPDATE', Db::table( 'categories' ), $tax->value, $id );
		}
		$rank = $after + 1;
		Db::query( 'UPDATE %i SET tree_rank = tree_rank + 1 WHERE taxonomy = %d AND state = 1 AND tree_rank >= %d AND id <> %d', Db::table( 'categories' ), $tax->value, $rank, $id );
		Db::query( 'UPDATE %i SET tree_rank = %d WHERE id = %d', Db::table( 'categories' ), $rank, $id );
		return $id;
	}

	private function delete_locked( int $node, CategoryTaxonomy $tax, Actor $actor ): array {
		$row = $this->category_row_locked( $node );
		if ( null === $row || CategoryState::ACTIVE->value !== (int) $row['state'] ) {
			return array();
		}
		$parent    = (int) $row['parent_id'];
		$position  = (int) $row['position'];
		$ancestors = array_map( 'intval', Db::col( 'SELECT ancestor_id FROM %i WHERE descendant_id = %d AND depth > 0 FOR UPDATE', Db::table( 'category_paths' ), $node ) );
		$subtree   = array_values( array_diff( array_map( 'intval', Db::col( 'SELECT descendant_id FROM %i WHERE ancestor_id = %d FOR UPDATE', Db::table( 'category_paths' ), $node ) ), array( $node ) ) );
		Db::query( 'DELETE FROM %i WHERE ancestor_id = %d OR descendant_id = %d', Db::table( 'category_paths' ), $node, $node );
		if ( array() !== $subtree ) {
			if ( array() !== $ancestors ) {
				Db::query(

						'UPDATE %i SET depth = depth - 1 WHERE ancestor_id IN (' . implode( ',', array_fill( 0, count( $ancestors ), '%d' ) ) . ') AND descendant_id IN (' . implode( ',', array_fill( 0, count( $subtree ), '%d' ) ) . ')',
						array_merge( array( Db::table( 'category_paths' ) ), $ancestors, $subtree )

				);
			}
			Db::query(

					'UPDATE %i SET depth = GREATEST(0, CAST(depth AS SIGNED) - 1) WHERE id IN (' . implode( ',', array_fill( 0, count( $subtree ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'categories' ) ), $subtree )

			);
		}
		$children = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE parent_id = %d AND state = 1 ORDER BY position, id FOR UPDATE', Db::table( 'categories' ), $node ) );
		if ( array() !== $children ) {
			Db::query(

					'UPDATE %i SET parent_id = %d WHERE id IN (' . implode( ',', array_fill( 0, count( $children ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'categories' ), $parent ), $children )

			);
		}
		$siblings = array_values(
			array_diff(
				array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE taxonomy = %d AND parent_id = %d AND state = 1 AND id <> %d ORDER BY position, id FOR UPDATE', Db::table( 'categories' ), $tax->value, $parent, $node ) ),
				$children
			)
		);
		$index    = 0;
		foreach ( $siblings as $i => $id ) {
			if ( $this->positions_of( array( $id ) )[ $id ] < $position ) {
				$index = $i + 1;
			}
		}
		array_splice( $siblings, $index, 0, $children );
		$current = $this->positions_of( $siblings );
		$want    = array();
		foreach ( $siblings as $i => $id ) {
			if ( ( $current[ $id ] ?? 0 ) !== $i + 1 ) {
				$want[ $id ] = $i + 1;
			}
		}
		$this->write_positions( 'categories', $want );
		$filed = Db::rows( 'SELECT object_type, object_id FROM %i WHERE category_id = %d FOR UPDATE', Db::table( 'category_objects' ), $node );
		if ( array() !== $filed ) {
			Db::query( 'DELETE FROM %i WHERE category_id = %d', Db::table( 'category_objects' ), $node );
			$events = array();
			foreach ( $filed as $filing ) {
				if ( ObjectType::COURSE->value === (int) $filing['object_type'] ) {
					$events[] = new Event( Verb::COURSE_UNFILED, $actor, 0, (int) $filing['object_id'], 0, 0, 0, null, $node );
				}
			}
			if ( array() !== $events ) {
				( new EventWriter() )->record( ...$events );
			}
		}
		Db::query( 'UPDATE %i SET state = %d, direct_count = 0, subtree_count = 0, tree_rank = 0 WHERE id = %d', Db::table( 'categories' ), CategoryState::DELETED->value, $node );
		\RoosterLMS\Persons\Impact::target_deleted( \RoosterLMS\Persons\PersonTarget::CATEGORY, $node );
		\RoosterLMS\CourseInfo\Cleanup::category_deleted( $node );
		$this->renumber( $tax );
		if ( array() !== $ancestors ) {
			$this->recount( $tax, $ancestors );
		}
		( new EventWriter() )->record( $this->category_event( Verb::CATEGORY_DELETED, $actor, $node, $tax->value, $parent ) );
		$this->forget_memos();
		$this->changed_hook( $node, 'deleted', $actor );
		return $children;
	}

	private function merge_locked( int $from_id, int $into_id, CategoryTaxonomy $tax, Actor $actor, bool $strict ): array {
		$rows = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE id IN (%d, %d) ORDER BY id FOR UPDATE', Db::table( 'categories' ), $from_id, $into_id ) as $row ) {
			$rows[ (int) $row['id'] ] = $row;
		}
		$from = $rows[ $from_id ] ?? null;
		$into = $rows[ $into_id ] ?? null;
		if ( null === $from || null === $into ) {
			if ( $strict ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			return array();
		}
		if ( CategoryState::ACTIVE->value !== (int) $from['state'] ) {
			return array();
		}
		$refusal = null;
		if ( (int) $from['taxonomy'] !== (int) $into['taxonomy'] || $tax->value !== (int) $from['taxonomy'] ) {
			$refusal = 'taxonomy';
		} elseif ( CategoryState::ACTIVE->value !== (int) $into['state'] ) {
			$refusal = 'not_active';
		} elseif ( $from_id === $into_id || null !== Db::value( 'SELECT depth FROM %i WHERE ancestor_id = %d AND descendant_id = %d FOR UPDATE', Db::table( 'category_paths' ), $from_id, $into_id ) ) {
			$refusal = 'cycle';
		} else {
			$langs = array();
			foreach ( Db::rows( 'SELECT category_id, lang FROM %i WHERE category_id IN (%d, %d) FOR UPDATE', Db::table( 'category_terms' ), $from_id, $into_id ) as $row ) {
				$langs[ (int) $row['category_id'] ][] = (string) $row['lang'];
			}
			if ( array() !== array_intersect( $langs[ $from_id ] ?? array(), $langs[ $into_id ] ?? array() ) ) {
				$refusal = 'conflict';
			}
		}
		if ( null !== $refusal ) {
			if ( $strict ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => $refusal ) );
			}
			return array();
		}
		$from_ancestors = array_map( 'intval', Db::col( 'SELECT ancestor_id FROM %i WHERE descendant_id = %d AND depth > 0 FOR UPDATE', Db::table( 'category_paths' ), $from_id ) );
		Db::query( 'UPDATE %i SET category_id = %d WHERE category_id = %d', Db::table( 'category_terms' ), $into_id, $from_id );
		$children = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE parent_id = %d AND state = 1 ORDER BY position, id FOR UPDATE', Db::table( 'categories' ), $from_id ) );
		$affected = $from_ancestors;
		foreach ( $children as $child ) {
			$affected = array_merge( $affected, (array) $this->move_locked( $child, $into_id, 0, $tax ) );
		}
		$from_objects = Db::rows( 'SELECT object_type, object_id FROM %i WHERE category_id = %d FOR UPDATE', Db::table( 'category_objects' ), $from_id );
		$into_objects = array();
		foreach ( Db::rows( 'SELECT object_type, object_id FROM %i WHERE category_id = %d FOR UPDATE', Db::table( 'category_objects' ), $into_id ) as $row ) {
			$into_objects[ $row['object_type'] . ':' . $row['object_id'] ] = true;
		}
		$events = array();
		if ( array() !== $from_objects ) {
			Db::query(

					'INSERT IGNORE INTO %i (category_id, object_type, object_id, position) SELECT %d, object_type, object_id, 0 FROM %i WHERE category_id = %d',
					Db::table( 'category_objects' ),
					$into_id,
					Db::table( 'category_objects' ),
					$from_id

			);
			Db::query( 'DELETE FROM %i WHERE category_id = %d', Db::table( 'category_objects' ), $from_id );
			foreach ( $from_objects as $row ) {
				if ( ObjectType::COURSE->value !== (int) $row['object_type'] ) {
					continue;
				}
				$events[] = new Event( Verb::COURSE_UNFILED, $actor, 0, (int) $row['object_id'], 0, 0, 0, null, $from_id );
				if ( ! isset( $into_objects[ $row['object_type'] . ':' . $row['object_id'] ] ) ) {
					$events[] = new Event( Verb::COURSE_FILED, $actor, 0, (int) $row['object_id'], 0, 0, 0, null, $into_id );
				}
			}
		}
		Db::query( 'DELETE FROM %i WHERE ancestor_id = %d OR descendant_id = %d', Db::table( 'category_paths' ), $from_id, $from_id );
		Db::query( 'UPDATE %i SET state = %d, direct_count = 0, subtree_count = 0, tree_rank = 0 WHERE id = %d', Db::table( 'categories' ), CategoryState::DELETED->value, $from_id );
		\RoosterLMS\Persons\Impact::target_merged( \RoosterLMS\Persons\PersonTarget::CATEGORY, $from_id, $into_id );
		\RoosterLMS\CourseInfo\Cleanup::category_merged( $from_id, $into_id );
		if ( ! self::$job && array() !== $from_objects ) {
			$objects = array();
			foreach ( $from_objects as $row ) {
				$objects[] = array( ObjectType::from( (int) $row['object_type'] ), (int) $row['object_id'] );
			}
			Transaction::after_commit(
				function () use ( $objects, $tax ): void {
					foreach ( $objects as $object ) {
						CategorySync::guard( fn() => $this->mirror_object( $object[0], $object[1] ), $tax->taxonomy() );
					}
				}
			);
		}
		$this->renumber( $tax );
		$into_chain = array_map( 'intval', Db::col( 'SELECT ancestor_id FROM %i WHERE descendant_id = %d FOR UPDATE', Db::table( 'category_paths' ), $into_id ) );
		$this->recount( $tax, array_values( array_unique( array_merge( $affected, $into_chain ) ) ) );
		$events[] = $this->category_event( Verb::CATEGORY_DELETED, $actor, $from_id, $tax->value, $into_id );
		$events[] = $this->category_event( Verb::CATEGORY_UPDATED, $actor, $into_id, $tax->value );
		( new EventWriter() )->record( ...$events );
		$this->forget_memos();
		$this->changed_hook( $from_id, 'deleted', $actor );
		$this->changed_hook( $into_id, 'updated', $actor );
		return array_merge( array( $into_id ), $children );
	}

	private function reconcile_locked( int $term_id, CategoryTaxonomy $tax ): void {
		$own = Db::value( 'SELECT category_id FROM %i WHERE term_id = %d FOR UPDATE', Db::table( 'category_terms' ), $term_id );
		if ( null === $own ) {
			return;
		}
		$category     = (int) $own;
		$translations = array_values( array_diff( array_map( 'intval', Providers::current()->term_translations( $term_id ) ), array( $term_id ) ) );
		if ( array() === $translations ) {
			return;
		}
		$others = array_map(
			'intval',
			Db::col(

					'SELECT DISTINCT ct.category_id FROM %i ct JOIN %i c ON c.id = ct.category_id AND c.taxonomy = %d AND c.state = 1
					WHERE ct.term_id IN (' . implode( ',', array_fill( 0, count( $translations ), '%d' ) ) . ') AND ct.category_id <> %d ORDER BY ct.category_id FOR UPDATE',
					array_merge( array( Db::table( 'category_terms' ), Db::table( 'categories' ), $tax->value ), $translations, array( $category ) )

			)
		);
		$mirror = array();
		foreach ( $others as $other ) {
			$older  = min( $category, $other );
			$newer  = max( $category, $other );
			$merged = $this->merge_locked( $newer, $older, $tax, $this->actor(), false );
			if ( array() !== $merged ) {
				$category = $older;
				$mirror   = array_merge( $mirror, $merged );
			}
		}
		if ( array() !== $mirror ) {
			$this->queue_mirror_terms( $tax, $mirror );
		}
	}

	private function file_from_post( CategoryTaxonomy $tax, int $object_id, int $post_id, string $lang, bool $joined, Actor $actor ): bool {
		return (bool) $this->write_filing(
			$tax,
			$object_id,
			function ( array $old ) use ( $tax, $post_id, $lang, $joined ): array {
				$from_terms = $this->categories_of_terms_locked( TermRows::object_terms( $post_id, $tax->taxonomy() ), $tax );
				if ( $joined ) {
					return array_values( array_unique( array_merge( $old, $from_terms ) ) );
				}
				$expressible = $this->expressible_locked( $old, $lang );
				return array_values( array_unique( array_merge( $from_terms, array_diff( $old, $expressible ) ) ) );
			},
			$actor,
			$joined
		);
	}

	private function write_filing( CategoryTaxonomy $tax, int $object_id, callable $compute, Actor $actor, bool $force_mirror ): ?bool {
		$type = $tax->object_type();
		return Transaction::run(
			function () use ( $tax, $type, $object_id, $compute, $actor, $force_mirror ): ?bool {
			Lock::shared( $tax->lock_name() );
				$row = ObjectType::COURSE === $type
					? Db::row( 'SELECT id, state, visibility FROM %i WHERE id = %d FOR UPDATE', Db::table( 'courses' ), $object_id )
					: Db::row( 'SELECT id, state FROM %i WHERE id = %d FOR UPDATE', Db::table( 'units' ), $object_id );
				if ( null === $row ) {
					return null;
				}
				$countable = CategoryCounts::countable_row( $type, $row );
				$old       = array_map( 'intval', Db::col( 'SELECT category_id FROM %i WHERE object_type = %d AND object_id = %d ORDER BY category_id FOR UPDATE', Db::table( 'category_objects' ), $type->value, $object_id ) );
				$new       = CourseRepository::ids( $compute( $old ) );
				sort( $new );
				$changed = $new !== $old;
				if ( $changed ) {
					$this->apply_filing_change( $type, $object_id, $old, $new, $countable, $actor );
				}
				if ( ! self::$job && ( $changed || $force_mirror ) ) {
					Transaction::after_commit(
						function () use ( $type, $object_id, $tax ): void {
							CategorySync::guard( fn() => $this->mirror_object( $type, $object_id ), $tax->taxonomy() );
						}
					);
				}
				if ( ! self::$job && $changed ) {
					$added   = array_values( array_diff( $new, $old ) );
					$removed = array_values( array_diff( $old, $new ) );
					Transaction::after_commit(
						static function () use ( $type, $object_id, $added, $removed, $actor ): void {
							do_action( 'rooster_lms_filing_changed', ObjectType::COURSE === $type ? 'course' : 'unit', $object_id, $added, $removed, $actor->user_id );
						}
					);
				}
				return $changed;
			}
		);
	}

	public function apply_filing_change( ObjectType $type, int $object_id, array $old_filing, array $new_filing, bool $countable, Actor $actor ): void {
		global $wpdb;
		$old     = $old_filing;
		$new     = $new_filing;
		$added   = array_values( array_diff( $new, $old ) );
		$removed = array_values( array_diff( $old, $new ) );
		if ( array() === $added && array() === $removed ) {
			return;
		}
		if ( array() !== $added ) {
			$values = array();
			foreach ( $added as $category_id ) {
				$values[] = SqlPart::of( '(%d, %d, %d, 0)', $category_id, $type->value, $object_id );
			}
			Db::query( SqlPart::of( 'INSERT INTO %i (category_id, object_type, object_id, position) VALUES ', Db::table( 'category_objects' ) )->add( SqlPart::join( ', ', $values ) ) );
		}
		if ( array() !== $removed ) {
			Db::query(

					'DELETE FROM %i WHERE object_type = %d AND object_id = %d AND category_id IN (' . implode( ',', array_fill( 0, count( $removed ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'category_objects' ), $type->value, $object_id ), $removed )

			);
		}
		Services::category_counts()->apply( $type, $object_id, $old, $countable, $new, $countable );
		if ( ObjectType::COURSE === $type ) {
			$actor  = self::$job ? Actor::job() : $actor;
			$events = array();
			foreach ( $added as $category_id ) {
				$events[] = new Event( Verb::COURSE_FILED, $actor, 0, $object_id, 0, 0, 0, null, $category_id );
			}
			foreach ( $removed as $category_id ) {
				$events[] = new Event( Verb::COURSE_UNFILED, $actor, 0, $object_id, 0, 0, 0, null, $category_id );
			}
			( new EventWriter() )->record( ...$events );
		}
		$this->forget_memos();
	}

	private function rebuild_object( CategoryTaxonomy $tax, int $object_id ): void {
		$type = $tax->object_type();
		$posts = array();
		foreach ( array_map( 'intval', Db::col( 'SELECT /* outside-tx */ post_id FROM %i WHERE object_type = %d AND object_id = %d ORDER BY post_id', Db::table( 'object_posts' ), $type->value, $object_id ) ) as $post_id ) {
			$post_type = get_post_type( $post_id );
			if ( false !== $post_type && in_array( $post_type, $tax->post_types(), true ) ) {
				$posts[] = $post_id;
			}
		}
		if ( array() === $posts ) {
			return;
		}
		$this->write_filing(
			$tax,
			$object_id,
			function () use ( $posts, $tax ): array {
				$terms = array();
				foreach ( TermRows::object_terms_many( $posts, $tax->taxonomy() ) as $list ) {
					$terms = array_merge( $terms, $list );
				}
				return $this->categories_of_terms_locked( $terms, $tax );
			},
			Actor::job(),
			false
		);
	}

	private function order_objects( int $category_id, Actor $actor, callable $order ): void {
		$category = Services::category_repo()->get( $category_id );
		if ( null === $category || ! $category->is_active() ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$tax  = $category->taxonomy;
		$type = $tax->object_type();
		Transaction::run(
			function () use ( $category_id, $actor, $order, $tax, $type ): void {
				global $wpdb;
				Lock::shared( $tax->lock_name() );
				$state = Db::value( 'SELECT /* stable under tree lock */ state FROM %i WHERE id = %d', Db::table( 'categories' ), $category_id );
				if ( null === $state || CategoryState::ACTIVE->value !== (int) $state ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$rows      = Db::rows(

						'SELECT object_id, position FROM %i WHERE category_id = %d AND object_type = %d ORDER BY position = 0, position, object_id DESC FOR UPDATE',
						Db::table( 'category_objects' ),
						$category_id,
						$type->value

				);
				$current   = array_map( static fn( array $row ): int => (int) $row['object_id'], $rows );
				$positions = array();
				foreach ( $rows as $row ) {
					$positions[ (int) $row['object_id'] ] = (int) $row['position'];
				}
				$new  = array_map( 'intval', $order( $current ) );
				$want = array();
				foreach ( $new as $i => $object_id ) {
					if ( ( $positions[ $object_id ] ?? -1 ) !== $i + 1 ) {
						$want[ $object_id ] = $i + 1;
					}
				}
				if ( array() === $want ) {
					return;
				}
				foreach ( array_chunk( $want, self::CHUNK, true ) as $chunk ) {
					$case = SqlPart::of( '' );
					foreach ( $chunk as $object_id => $position ) {
						$case = $case->add( SqlPart::of( ' WHEN %d THEN %d', $object_id, $position ) );
					}
					Db::query(
						SqlPart::of( 'UPDATE %i SET position = CASE object_id', Db::table( 'category_objects' ) )->add( $case->add( ' ELSE position END' ) )->add( SqlPart::of(
							' WHERE category_id = %d AND object_type = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
							array_merge( array( $category_id, $type->value ), array_keys( $chunk ) )
						) )
					);
				}
				( new EventWriter() )->record( $this->category_event( Verb::CATEGORY_OBJECTS_REORDERED, $actor, $category_id, $tax->value ) );
				$this->forget_memos();
				$this->changed_hook( $category_id, 'objects_reordered', $actor );
			}
		);
	}

	private function renumber( CategoryTaxonomy $tax ): void {
		if ( $this->deferring() ) {
			self::$dirty[ $tax->value ] = true;
			return;
		}
		global $wpdb;
		$rows     = Db::rows( 'SELECT id, parent_id, position, tree_rank FROM %i WHERE taxonomy = %d AND state = 1 FOR UPDATE', Db::table( 'categories' ), $tax->value );
		$known    = array();
		$children = array();
		foreach ( $rows as $row ) {
			$known[ (int) $row['id'] ] = $row;
		}
		foreach ( $rows as $row ) {
			$parent                = isset( $known[ (int) $row['parent_id'] ] ) ? (int) $row['parent_id'] : 0;
			$children[ $parent ][] = $row;
		}
		$want_position = array();
		foreach ( $children as &$list ) {
			usort( $list, static fn( array $a, array $b ): int => array( (int) $a['position'], (int) $a['id'] ) <=> array( (int) $b['position'], (int) $b['id'] ) );
			foreach ( $list as $i => $row ) {
				if ( (int) $row['position'] !== $i + 1 ) {
					$want_position[ (int) $row['id'] ] = $i + 1;
				}
			}
		}
		unset( $list );
		$want_rank = array();
		$rank      = 0;
		$stack     = array_reverse( $children[0] ?? array() );
		$seen      = array();
		while ( array() !== $stack ) {
			$row = array_pop( $stack );
			$id  = (int) $row['id'];
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			++$rank;
			if ( (int) $row['tree_rank'] !== $rank ) {
				$want_rank[ $id ] = $rank;
			}
			foreach ( array_reverse( $children[ $id ] ?? array() ) as $child ) {
				$stack[] = $child;
			}
		}
		$this->write_positions( 'categories', $want_position );
		foreach ( array_chunk( $want_rank, self::CHUNK, true ) as $chunk ) {
			$case = SqlPart::of( '' );
			foreach ( $chunk as $id => $value ) {
				$case = $case->add( SqlPart::of( ' WHEN %d THEN %d', $id, $value ) );
			}
			Db::query(
				SqlPart::of( 'UPDATE %i SET tree_rank = CASE id', Db::table( 'categories' ) )->add( $case )->add( ' ELSE tree_rank END' )->add( SqlPart::of( ' WHERE id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_keys( $chunk ) ) )
			);
		}
	}

	private function recount( CategoryTaxonomy $tax, array $ids ): void {
		if ( $this->deferring() ) {
			self::$dirty[ $tax->value ] = true;
			return;
		}
		Services::category_counts()->recount( $tax, $ids );
	}

	private function flush( CategoryTaxonomy $tax ): void {
		Transaction::run(
			function () use ( $tax ): void {
				Lock::exclusive( $tax->lock_name() );
				$this->renumber( $tax );
			}
		);
		$after = 0;
		do {
			$ids = array_map( 'intval', Db::col( 'SELECT /* outside-tx */ id FROM %i WHERE taxonomy = %d AND state = 1 AND id > %d ORDER BY id LIMIT %d', Db::table( 'categories' ), $tax->value, $after, CategoryCounts::CHUNK ) );
			if ( array() === $ids ) {
				break;
			}
			Transaction::run(
				static function () use ( $tax, $ids ): void {
					Lock::exclusive( $tax->lock_name() );
					Services::category_counts()->recount( $tax, $ids );
				}
			);
			$after = (int) end( $ids );
			$full  = count( $ids ) === CategoryCounts::CHUNK;
		} while ( $full );
		$this->forget_memos();
	}

	private function deferring(): bool {
		return self::$bulk_depth > 0 || self::$job;
	}

	private function write_positions( string $table, array $want ): void {
		global $wpdb;
		foreach ( array_chunk( $want, self::CHUNK, true ) as $chunk ) {
			$case = SqlPart::of( '' );
			foreach ( $chunk as $id => $position ) {
				$case = $case->add( SqlPart::of( ' WHEN %d THEN %d', $id, $position ) );
			}
			Db::query(
				SqlPart::of( 'UPDATE %i SET position = CASE id', Db::table( $table ) )->add( $case )->add( ' ELSE position END' )->add( SqlPart::of( ' WHERE id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_keys( $chunk ) ) )
			);
		}
	}

	private function positions_of( array $ids ): array {
		$ids = CourseRepository::ids( $ids );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, position FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') FOR UPDATE', array_merge( array( Db::table( 'categories' ) ), $ids ) ) as $row ) {
			$out[ (int) $row['id'] ] = (int) $row['position'];
		}
		return $out;
	}

	private function category_row_locked( int $category_id ): ?array {
		return Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'categories' ), $category_id );
	}

	private function slot_free_locked( int $category_id, string $lang, int $term_id ): bool {
		$holder = Db::value( 'SELECT term_id FROM %i WHERE category_id = %d AND lang = %s FOR UPDATE', Db::table( 'category_terms' ), $category_id, $lang );
		return null === $holder || (int) $holder === $term_id;
	}

	private function categories_of_terms_locked( array $term_ids, CategoryTaxonomy $tax ): array {
		$term_ids = CourseRepository::ids( $term_ids );
		if ( array() === $term_ids ) {
			return array();
		}
		$ids = array_values(
			array_unique(
				array_map(
					'intval',
					Db::col(

							'SELECT category_id FROM %i WHERE term_id IN (' . implode( ',', array_fill( 0, count( $term_ids ), '%d' ) ) . ') LOCK IN SHARE MODE',
							array_merge( array( Db::table( 'category_terms' ) ), $term_ids )

					)
				)
			)
		);
		if ( array() === $ids ) {
			return array();
		}
		return array_map(
			'intval',
			Db::col(

					'SELECT /* stable under tree lock */ id FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND taxonomy = %d AND state = 1 ORDER BY id',
					array_merge( array( Db::table( 'categories' ) ), $ids, array( $tax->value ) )

			)
		);
	}

	private function expressible_locked( array $filing, string $lang ): array {
		if ( array() === $filing ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows(

				'SELECT category_id, term_id FROM %i WHERE category_id IN (' . implode( ',', array_fill( 0, count( $filing ), '%d' ) ) . ') AND lang = %s LOCK IN SHARE MODE',
				array_merge( array( Db::table( 'category_terms' ) ), $filing, array( $lang ) )

		) as $row ) {
			if ( ! isset( self::$deleting[ (int) $row['term_id'] ] ) ) {
				$out[] = (int) $row['category_id'];
			}
		}
		return array_values( array_unique( $out ) );
	}

	private function category_terms_locked( array $category_ids ): array {
		$category_ids = CourseRepository::ids( $category_ids );
		if ( array() === $category_ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows(

				'SELECT category_id, lang, term_id FROM %i WHERE category_id IN (' . implode( ',', array_fill( 0, count( $category_ids ), '%d' ) ) . ') LOCK IN SHARE MODE',
				array_merge( array( Db::table( 'category_terms' ) ), $category_ids )

		) as $row ) {
			$out[ (int) $row['category_id'] ][ (string) $row['lang'] ] = (int) $row['term_id'];
		}
		return $out;
	}

	private function term_categories_locked( array $term_ids ): array {
		$term_ids = CourseRepository::ids( $term_ids );
		if ( array() === $term_ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows(

				'SELECT term_id, category_id FROM %i WHERE term_id IN (' . implode( ',', array_fill( 0, count( $term_ids ), '%d' ) ) . ') LOCK IN SHARE MODE',
				array_merge( array( Db::table( 'category_terms' ) ), $term_ids )

		) as $row ) {
			$out[ (int) $row['term_id'] ] = (int) $row['category_id'];
		}
		return $out;
	}

	private function mirror_parents_locked( array $category_ids ): array {
		$category_ids = CourseRepository::ids( $category_ids );
		if ( array() === $category_ids ) {
			return array();
		}
		$chains = array();
		foreach ( Db::rows(

				'SELECT descendant_id, ancestor_id FROM %i WHERE descendant_id IN (' . implode( ',', array_fill( 0, count( $category_ids ), '%d' ) ) . ') AND depth > 0 ORDER BY descendant_id, depth LOCK IN SHARE MODE',
				array_merge( array( Db::table( 'category_paths' ) ), $category_ids )

		) as $row ) {
			$chains[ (int) $row['descendant_id'] ][] = (int) $row['ancestor_id'];
		}
		$all = $category_ids;
		foreach ( $chains as $chain ) {
			$all = array_merge( $all, $chain );
		}
		$terms = $this->category_terms_locked( array_values( array_unique( $all ) ) );
		$out   = array();
		foreach ( $category_ids as $id ) {
			foreach ( $terms[ $id ] ?? array() as $lang => $term_id ) {
				$parent = 0;
				foreach ( $chains[ $id ] ?? array() as $ancestor ) {
					if ( isset( $terms[ $ancestor ][ $lang ] ) ) {
						$parent = $terms[ $ancestor ][ $lang ];
						break;
					}
				}
				$out[ $id ][ $term_id ] = $parent;
			}
		}
		return $out;
	}

	private static function desired_terms( array $filing, array $wanted, string $lang, array $have, array $term_cats ): array {
		$out = array();
		foreach ( $filing as $category_id ) {
			if ( isset( $wanted[ $category_id ][ $lang ] ) ) {
				$out[] = $wanted[ $category_id ][ $lang ];
				continue;
			}
			foreach ( $have as $term_id ) {
				if ( ( $term_cats[ $term_id ] ?? 0 ) === $category_id ) {
					$out[] = $term_id;
				}
			}
		}
		foreach ( $have as $term_id ) {
			if ( ! isset( $term_cats[ $term_id ] ) ) {
				$out[] = $term_id;
			}
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		return $out;
	}

	private function map_terms( array $term_ids, CategoryTaxonomy $tax ): void {
		$term_ids = CourseRepository::ids( $term_ids );
		if ( array() === $term_ids ) {
			return;
		}
		$mapped = Services::category_repo()->ids_for_terms( $term_ids );
		foreach ( $term_ids as $term_id ) {
			if ( ! isset( $mapped[ $term_id ] ) ) {
				$this->sync_term( $term_id, $tax->taxonomy() );
			}
		}
	}

	private static function post_map( int $post_id ): ?array {
		$row  = Db::row( 'SELECT /* outside-tx */ object_type, object_id, lang FROM %i WHERE post_id = %d', Db::table( 'object_posts' ), $post_id );
		$type = null === $row ? null : ObjectType::tryFrom( (int) $row['object_type'] );
		return null === $type ? null : array(
			'type'      => $type,
			'object_id' => (int) $row['object_id'],
			'lang'      => (string) $row['lang'],
		);
	}

	private static function term_lang( int $term_id ): string {
		$provider = Providers::current();
		$lang     = Language::normalize( $provider->term_language( $term_id ) );
		if ( '' === $lang && 'none' === $provider->id() ) {
			$lang = Language::site_language();
		}
		return $lang;
	}

	private static function queue_run( string $kind, string $hook, CategoryTaxonomy $tax ): void {
		Transaction::run(
			static function () use ( $kind, $hook, $tax ): void {
			$row = Db::row( 'SELECT id, status, cursor_json FROM %i WHERE kind = %s ORDER BY id DESC LIMIT 1 FOR UPDATE', Db::table( 'runs' ), $kind );
				if ( null === $row ) {
					$cursor = CategoryJobs::cursor( '' );
					Db::query( 'INSERT INTO %i (kind, status, cursor_json, actor_id) VALUES (%s, 1, %s, 0)', Db::table( 'runs' ), $kind, wp_json_encode( $cursor ) );
				} else {
					$cursor        = CategoryJobs::cursor( (string) $row['cursor_json'] );
					$cursor['gen'] = $cursor['gen'] + 1;
					if ( 3 === (int) $row['status'] ) {
						$cursor['phase'] = 1;
						$cursor['after'] = 0;
						Db::query( 'UPDATE %i SET status = 1, cursor_json = %s, started_at = NULL, finished_at = NULL WHERE id = %d', Db::table( 'runs' ), wp_json_encode( $cursor ), (int) $row['id'] );
					} else {
						Db::query( 'UPDATE %i SET cursor_json = %s WHERE id = %d', Db::table( 'runs' ), wp_json_encode( $cursor ), (int) $row['id'] );
					}
				}
				Transaction::after_commit(
					static function () use ( $hook, $tax ): void {
						CategoryJobs::ensure_queued( $hook, $tax );
					}
				);
			}
		);
	}

	private function queue_mirror_terms( CategoryTaxonomy $tax, array $ids ): void {
		if ( self::$job ) {
			return;
		}
		$ids = CourseRepository::ids( $ids );
		if ( array() === $ids ) {
			return;
		}
		Transaction::after_commit(
			function () use ( $tax, $ids ): void {
				CategorySync::guard( fn() => $this->mirror_terms( $ids, true ), $tax->taxonomy() );
			}
		);
	}

	private function changed_hook( int $category_id, string $change, Actor $actor ): void {
		if ( self::$job ) {
			return;
		}
		Transaction::after_commit(
			static function () use ( $category_id, $change, $actor ): void {
				do_action( 'rooster_lms_category_changed', $category_id, $change, $actor->user_id );
			}
		);
	}

	private function category_event( Verb $verb, Actor $actor, int $category_id, int $taxonomy, int $item_id = 0, int $cycle = 0 ): Event {
		return new Event( $verb, self::$job ? Actor::job() : $actor, 0, 0, $item_id, 0, min( 65535, max( 0, $cycle ) ), (float) $taxonomy, $category_id );
	}

	private function actor(): Actor {
		return self::$job ? Actor::job() : Actor::system();
	}

	private static function same_set( array $current, array $given ): bool {
		if ( count( $given ) !== count( array_unique( $given ) ) || count( $given ) !== count( $current ) ) {
			return false;
		}
		$a = $current;
		$b = $given;
		sort( $a );
		sort( $b );
		return $a === $b;
	}

	private static function object_table( ObjectType $type ): string {
		return ObjectType::COURSE === $type ? Db::table( 'courses' ) : Db::table( 'units' );
	}

	private function forget_memos(): void {
		Services::category_repo()->forget();
		Services::category_resolver()->forget();
	}
}
