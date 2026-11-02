<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Uses;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Slug;
use RoosterLMS\I18n\Strings;

defined( 'ABSPATH' ) || exit;

class Vocabularies {

	private array $items = array();

	public function all( Vocabulary $vocabulary, bool $with_archived = false ): array {
		return array_values( array_filter( $this->load( $vocabulary ), static fn( VocabItem $item ): bool => $with_archived || VocabState::ACTIVE === $item->state ) );
	}

	public function get_many( Vocabulary $vocabulary, array $ids ): array {
		$items = $this->load( $vocabulary );
		$out   = array();
		foreach ( PersonRepository::ids( $ids ) as $id ) {
			if ( isset( $items[ $id ] ) ) {
				$out[ $id ] = $items[ $id ];
			}
		}
		return $out;
	}

	public function names( Vocabulary $vocabulary, array $ids, string $lang ): array {
		$defaults = array_map( static fn( VocabItem $item ): string => $item->name, $this->get_many( $vocabulary, $ids ) );
		return array() === $defaults ? array() : Services::strings()->translate_many( $vocabulary->text_object(), $defaults, $lang );
	}

	public function create( Vocabulary $vocabulary, string $name, Actor $actor, string $slug = '', string $lang = '' ): VocabItem {
		PersonCaps::require( $actor, PersonCaps::SITE_CAP );
		$name = self::clean_name( $name );
		if ( '' === $name ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
		}
		$same = $this->find_by_name( $vocabulary, $name, $lang );
		if ( null !== $same ) {
			return $same;
		}
		$typed = '' !== trim( $slug );
		$base  = $typed ? Slug::clean( $slug, Vocabulary::SLUG_MAX, '-' ) : Slug::from_name( $name, Vocabulary::SLUG_MAX, '-' );
		if ( '' === $base ) {
			$base = str_replace( '_', '-', $vocabulary->value );
		}
		try {
			$id = (int) Transaction::run(
				static function () use ( $vocabulary, $name, $base, $typed ): int {
				$table = Db::table( $vocabulary->table() );
					$taken = static fn( string $candidate ): bool => null !== Db::value( 'SELECT id FROM %i WHERE slug = %s FOR UPDATE', $table, $candidate );
					if ( $typed && $taken( $base ) ) {
						DomainError::raise( ErrorCode::SLUG_TAKEN );
					}
					$slug     = $typed ? $base : Slug::unique( $base, $taken, Vocabulary::SLUG_MAX, '-' );
					$position = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i FOR UPDATE', $table ) + 1;
					Db::query( 'INSERT INTO %i (slug, name, position, state) VALUES (%s, %s, %d, %d)', $table, $slug, $name, $position, VocabState::ACTIVE->value );
					return Db::insert_id();
				}
			);
		} catch ( DbError $e ) {
			Sql::duplicate( $e, ErrorCode::SLUG_TAKEN );
		}
		Services::strings()->register( $vocabulary->text_object(), $id, $name );
		Services::strings()->created_in( $vocabulary->text_object(), $id, $name, $lang, $actor );
		$this->changed();
		return $this->fresh( $vocabulary, $id );
	}

	public function update( Vocabulary $vocabulary, int $id, array $patch, Actor $actor, string $lang = '' ): VocabItem {
		PersonCaps::require( $actor, PersonCaps::SITE_CAP );
		$name = isset( $patch['name'] ) ? self::clean_name( (string) $patch['name'] ) : null;
		if ( '' === $name ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
		}
		$state = null;
		if ( isset( $patch['state'] ) ) {
			$state = $patch['state'] instanceof VocabState ? $patch['state'] : VocabState::from_slug( (string) $patch['state'] );
			if ( null === $state ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'state' ) );
			}
		}
		$stored   = Strings::writes_stored( $lang );
		$slug     = isset( $patch['slug'] ) ? (string) $patch['slug'] : null;
		$position = isset( $patch['position'] ) ? max( 0, (int) $patch['position'] ) : null;
		try {
			$old = Transaction::run(
				static function () use ( $vocabulary, $id, $name, $stored, $state, $slug, $position ): VocabItem {
				$table = Db::table( $vocabulary->table() );
					$row   = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', $table, $id );
					if ( null === $row ) {
						DomainError::raise( ErrorCode::NOT_FOUND );
					}
					$old   = VocabItem::from_row( $vocabulary, $row );
					$set   = array();
					$taken = static fn( string $c ): bool => null !== Db::value( 'SELECT id FROM %i WHERE slug = %s AND id <> %d FOR UPDATE', $table, $c, $id );
					if ( null !== $name && $stored && $name !== $old->name ) {
						$set['name'] = $name;
					}
					$new_slug = $old->slug;
					if ( null !== $slug && '' !== trim( $slug ) ) {
						$new_slug = Slug::clean( $slug, Vocabulary::SLUG_MAX, '-' );
						if ( '' === $new_slug ) {
							DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'slug' ) );
						}
						if ( $new_slug !== $old->slug && $taken( $new_slug ) ) {
							DomainError::raise( ErrorCode::SLUG_TAKEN );
						}
					} elseif ( isset( $set['name'] ) && Slug::follows( $old->slug, $old->name, Vocabulary::SLUG_MAX, '-' ) ) {
						$base     = Slug::from_name( (string) $set['name'], Vocabulary::SLUG_MAX, '-' );
						$new_slug = '' === $base ? $old->slug : Slug::unique( $base, $taken, Vocabulary::SLUG_MAX, '-' );
					}
					if ( $new_slug !== $old->slug ) {
						$set['slug'] = $new_slug;
					}
					if ( null !== $position && $position !== $old->position ) {
						$set['position'] = $position;
					}
					if ( null !== $state && $state !== $old->state ) {
						$set['state'] = $state->value;
					}
					Sql::update( $vocabulary->table(), $id, $set );
					return $old;
				}
			);
		} catch ( DbError $e ) {
			Sql::duplicate( $e, ErrorCode::SLUG_TAKEN );
		}
		if ( null !== $name ) {
			if ( $stored ) {
				if ( $name !== $old->name ) {
					Services::strings()->register( $vocabulary->text_object(), $id, $name, '', $old->name );
				}
			} else {
				Services::strings()->save_translation( $vocabulary->text_object(), $id, $old->name, $lang, $name, $actor );
			}
		}
		$this->changed();
		return $this->fresh( $vocabulary, $id );
	}

	public function uses( Vocabulary $vocabulary, int $id ): array {
		switch ( $vocabulary ) {
			case Vocabulary::ROLE:
				$n = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE role_id = %d FOR UPDATE', Db::table( 'person_links' ), $id );
				/* translators: %s: number of person links (memberships, allocations) with this person role. */
				$line = Uses::line( sprintf( _n( 'given to %s person link', 'given to %s person links', $n, 'rooster-lms' ), number_format_i18n( $n ) ), $n );
				break;
			case Vocabulary::TAG:
				$n = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE tag_id = %d FOR UPDATE', Db::table( 'person_tag_map' ), $id );
				/* translators: %s: number of persons with this speciality. */
				$line = Uses::line( sprintf( _n( 'held by %s person', 'held by %s persons', $n, 'rooster-lms' ), number_format_i18n( $n ) ), $n );
				break;
			default:
				$n = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE type_id = %d FOR UPDATE', Db::table( 'person_groups' ), $id );
				/* translators: %s: number of committees of this committee type. */
				$line = Uses::line( sprintf( _n( 'the type of %s committee', 'the type of %s committees', $n, 'rooster-lms' ), number_format_i18n( $n ) ), $n );
		}
		return Uses::of( $vocabulary->uses_kind(), $id, array( $line ) );
	}

	public function delete( Vocabulary $vocabulary, int $id, Actor $actor ): void {
		PersonCaps::require( $actor, PersonCaps::SITE_CAP );
		if ( $id <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Transaction::run(
			function () use ( $vocabulary, $id ): void {
			$table = Db::table( $vocabulary->table() );
				$row   = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', $table, $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				Uses::refuse( (string) $row['name'], $this->uses( $vocabulary, $id ) );
				Db::query( 'DELETE FROM %i WHERE id = %d', $table, $id );
				Uses::deleted( $vocabulary->uses_kind(), $id );
			}
		);
		$this->changed();
	}

	public function reorder( Vocabulary $vocabulary, array $ids, Actor $actor ): void {
		PersonCaps::require( $actor, PersonCaps::SITE_CAP );
		$ids = array_values( array_map( 'intval', $ids ) );
		Transaction::run(
			static function () use ( $vocabulary, $ids ): void {
			$table   = Db::table( $vocabulary->table() );
				$current = array();
				foreach ( Db::rows( 'SELECT id, position FROM %i ORDER BY id FOR UPDATE', $table ) as $row ) {
					$current[ (int) $row['id'] ] = (int) $row['position'];
				}
				$sorted = $ids;
				sort( $sorted );
				$have = array_keys( $current );
				sort( $have );
				if ( count( $ids ) !== count( array_unique( $ids ) ) || $sorted !== $have ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'ids' ) );
				}
				foreach ( $ids as $i => $id ) {
					if ( $current[ $id ] !== $i + 1 ) {
						Db::query( 'UPDATE %i SET position = %d WHERE id = %d', $table, $i + 1, $id );
					}
				}
			}
		);
		$this->changed();
	}

	public function forget(): void {
		$this->items = array();
	}

	private function find_by_name( Vocabulary $vocabulary, string $name, string $lang ): ?VocabItem {
		$want  = Fold::fold( $name );
		$items = $this->load( $vocabulary );
		foreach ( $items as $item ) {
			if ( Fold::fold( $item->name ) === $want ) {
				return $item;
			}
		}
		if ( ! Strings::writes_stored( $lang ) && array() !== $items ) {
			foreach ( $this->names( $vocabulary, array_keys( $items ), Strings::edit_language( $lang ) ) as $id => $text ) {
				if ( Fold::fold( $text ) === $want ) {
					return $items[ $id ];
				}
			}
		}
		return null;
	}

	private function fresh( Vocabulary $vocabulary, int $id ): VocabItem {
		$item = $this->get_many( $vocabulary, array( $id ) )[ $id ] ?? null;
		if ( null === $item ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $item;
	}

	private static function clean_name( string $name ): string {
		return mb_substr( trim( sanitize_text_field( $name ) ), 0, 190 );
	}

	private function changed(): void {
		$this->forget();
		Cache::bump();
	}

	private function load( Vocabulary $vocabulary ): array {
		if ( ! isset( $this->items[ $vocabulary->value ] ) ) {
			$this->items[ $vocabulary->value ] = array();
			foreach ( Db::rows( 'SELECT * FROM %i ORDER BY position, id', Db::table( $vocabulary->table() ) ) as $row ) {
				$item = VocabItem::from_row( $vocabulary, $row );
				$this->items[ $vocabulary->value ][ $item->id ] = $item;
			}
		}
		return $this->items[ $vocabulary->value ];
	}
}
