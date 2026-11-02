<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Domain\Uses;
use RoosterLMS\I18n\Slug;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

class GroupService {

	public const SLUG_MAX = 60;

	public const HTML_MAX = 20000;

	public function create( array $data, Actor $actor, string $lang = '' ): PersonGroup {
		list( $owner_type, $owner_id ) = self::owner( $data['owner_type'] ?? 'site', (int) ( $data['owner_id'] ?? 0 ) );
		PersonCaps::require( $actor, 'rooster_lms_create_person_group', $owner_type, $owner_id );
		if ( ! Targets::owner_exists( $owner_type, $owner_id ) ) {
			self::invalid_owner( $owner_type, $owner_id );
		}
		$name = self::clean_name( (string) ( $data['name'] ?? '' ) );
		if ( '' === $name ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
		}
		$html    = self::clean_html( (string) ( $data['html'] ?? '' ) );
		$type_id = self::type_id( (int) ( $data['type_id'] ?? 0 ), 0 );
		$page_id = self::page_id( (int) ( $data['page_id'] ?? 0 ), 0, $actor );
		$state   = self::state( $data['state'] ?? null ) ?? GroupState::ACTIVE;
		$typed   = isset( $data['slug'] ) && '' !== trim( (string) $data['slug'] );
		$base    = $typed ? Slug::clean( (string) $data['slug'], self::SLUG_MAX, '-' ) : self::slug_base( $name );
		if ( '' === $base ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'slug' ) );
		}
		try {
			$id = (int) Transaction::run(
				static function () use ( $owner_type, $owner_id, $name, $html, $type_id, $page_id, $state, $typed, $base ): int {
				$table = Db::table( 'person_groups' );
					$taken = static fn( string $c ): bool => null !== Db::value( 'SELECT id FROM %i WHERE owner_type = %d AND owner_id = %d AND slug = %s FOR UPDATE', $table, $owner_type, $owner_id, $c );
					if ( $typed && $taken( $base ) ) {
						DomainError::raise( ErrorCode::SLUG_TAKEN );
					}
					$slug     = $typed ? $base : Slug::unique( $base, $taken, self::SLUG_MAX, '-' );
					$position = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE owner_type = %d AND owner_id = %d FOR UPDATE', $table, $owner_type, $owner_id ) + 1;
					$now      = Transaction::now();
					return Sql::insert(
						'person_groups',
						array(
							'slug'       => $slug,
							'type_id'    => $type_id,
							'owner_type' => $owner_type,
							'owner_id'   => $owner_id,
							'page_id'    => $page_id > 0 ? $page_id : null,
							'name'       => $name,
							'html'       => '' !== $html ? $html : null,
							'position'   => $position,
							'state'      => $state->value,
							'created_at' => $now,
							'updated_at' => $now,
						)
					);
				}
			);
		} catch ( DbError $e ) {
			Sql::duplicate( $e, ErrorCode::SLUG_TAKEN );
		}
		$strings = Services::strings();
		$strings->register( TextObject::PERSON_GROUP, $id, $name, 'name' );
		$strings->created_in( TextObject::PERSON_GROUP, $id, $name, $lang, $actor, 'name' );
		if ( '' !== $html ) {
			$strings->register( TextObject::PERSON_GROUP, $id, $html, 'html' );
			$strings->created_in( TextObject::PERSON_GROUP, $id, $html, $lang, $actor, 'html' );
		}
		$this->changed();
		return $this->fresh( $id );
	}

	public function update( int $id, array $patch, Actor $actor, string $lang = '' ): PersonGroup {
		PersonCaps::require( $actor, 'rooster_lms_edit_person_group', $id );
		$old                           = $this->fresh( $id );
		$has                           = static fn( string $key ): bool => array_key_exists( $key, $patch ) && null !== $patch[ $key ];
		list( $owner_type, $owner_id ) = $has( 'owner_type' ) || $has( 'owner_id' )
			? self::owner( $has( 'owner_type' ) ? $patch['owner_type'] : $old->owner_type, $has( 'owner_id' ) ? (int) $patch['owner_id'] : $old->owner_id )
			: array( $old->owner_type, $old->owner_id );
		if ( $owner_type !== $old->owner_type || $owner_id !== $old->owner_id ) {
			PersonCaps::require( $actor, 'rooster_lms_create_person_group', $owner_type, $owner_id );
			if ( ! Targets::owner_exists( $owner_type, $owner_id ) ) {
				self::invalid_owner( $owner_type, $owner_id );
			}
		}
		$stored = Strings::writes_stored( $lang );
		$name   = $has( 'name' ) ? self::clean_name( (string) $patch['name'] ) : null;
		if ( $stored && '' === $name ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
		}
		$html     = $has( 'html' ) ? self::clean_html( (string) $patch['html'] ) : null;
		$type_id  = $has( 'type_id' ) ? self::type_id( (int) $patch['type_id'], $old->type_id ) : null;
		$page_id  = $has( 'page_id' ) ? self::page_id( (int) $patch['page_id'], (int) $old->page_id, $actor ) : null;
		$state    = self::state( $patch['state'] ?? null );
		$position = $has( 'position' ) ? max( 0, (int) $patch['position'] ) : null;
		$slug     = $has( 'slug' ) ? (string) $patch['slug'] : null;
		try {
			$set = Transaction::run(
				static function () use ( $id, $owner_type, $owner_id, $stored, $name, $html, $type_id, $page_id, $state, $position, $slug ): array {
				$table = Db::table( 'person_groups' );
					$row   = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', $table, $id );
					if ( null === $row ) {
						DomainError::raise( ErrorCode::NOT_FOUND );
					}
					$cur = PersonGroup::from_row( $row );
					$set = array();
					if ( $owner_type !== $cur->owner_type || $owner_id !== $cur->owner_id ) {
						$set['owner_type'] = $owner_type;
						$set['owner_id']   = $owner_id;
						$set['position']   = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE owner_type = %d AND owner_id = %d FOR UPDATE', $table, $owner_type, $owner_id ) + 1;
					}
					if ( $stored && null !== $name && $name !== $cur->name ) {
						$set['name'] = $name;
					}
					if ( $stored && null !== $html && $html !== $cur->html ) {
						$set['html'] = '' === $html ? null : $html;
					}
					$taken    = static fn( string $c ): bool => null !== Db::value( 'SELECT id FROM %i WHERE owner_type = %d AND owner_id = %d AND slug = %s AND id <> %d FOR UPDATE', $table, $owner_type, $owner_id, $c, $id );
					$new_slug = $cur->slug;
					if ( null !== $slug && '' !== trim( $slug ) ) {
						$new_slug = Slug::clean( $slug, self::SLUG_MAX, '-' );
						if ( '' === $new_slug ) {
							DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'slug' ) );
						}
						if ( $taken( $new_slug ) ) {
							DomainError::raise( ErrorCode::SLUG_TAKEN );
						}
					} elseif ( null !== $slug || ( isset( $set['name'] ) && Slug::follows( $cur->slug, $cur->name, self::SLUG_MAX, '-' ) ) ) {
						$new_slug = Slug::unique( self::slug_base( (string) ( $set['name'] ?? $cur->name ) ), $taken, self::SLUG_MAX, '-' );
					} elseif ( isset( $set['owner_type'] ) && $taken( $cur->slug ) ) {
						$new_slug = Slug::unique( $cur->slug, $taken, self::SLUG_MAX, '-' );
					}
					if ( $new_slug !== $cur->slug ) {
						$set['slug'] = $new_slug;
					}
					if ( null !== $type_id && $type_id !== $cur->type_id ) {
						$set['type_id'] = $type_id;
					}
					if ( null !== $page_id && $page_id !== (int) $cur->page_id ) {
						$set['page_id'] = $page_id > 0 ? $page_id : null;
					}
					if ( null !== $state && $state !== $cur->state ) {
						$set['state'] = $state->value;
					}
					$moved = false;
					if ( null !== $position && ! isset( $set['position'] ) && $position > 0 ) {
						$now = array();
						foreach ( Db::rows( 'SELECT id, position FROM %i WHERE owner_type = %d AND owner_id = %d AND state IN (%d, %d) AND id <> %d ORDER BY position, id FOR UPDATE', $table, $cur->owner_type, $cur->owner_id, GroupState::ACTIVE->value, GroupState::HIDDEN->value, $id ) as $r ) {
							$now[ (int) $r['id'] ] = (int) $r['position'];
						}
						$order = array_keys( $now );
						array_splice( $order, min( $position, count( $order ) + 1 ) - 1, 0, array( $id ) );
						foreach ( $order as $i => $other ) {
							if ( $other === $id ) {
								if ( $i + 1 !== $cur->position ) {
									$set['position'] = $i + 1;
								}
							} elseif ( $now[ $other ] !== $i + 1 ) {
								Db::query( 'UPDATE %i SET position = %d WHERE id = %d', $table, $i + 1, $other );
								$moved = true;
							}
						}
					}
					if ( array() !== $set ) {
						$set['updated_at'] = Transaction::now();
						Sql::update( 'person_groups', $id, $set );
					} elseif ( $moved ) {
						$set['position'] = $cur->position;
					}
					return $set;
				}
			);
		} catch ( DbError $e ) {
			Sql::duplicate( $e, ErrorCode::SLUG_TAKEN );
		}
		$strings    = Services::strings();
		$translated = false;
		foreach ( array(
			'name' => $name,
			'html' => $html,
		) as $field => $value ) {
			if ( null === $value ) {
				continue;
			}
			$base = 'name' === $field ? $old->name : $old->html;
			if ( $stored ) {
				if ( array_key_exists( $field, $set ) ) {
					$strings->register( TextObject::PERSON_GROUP, $id, $value, $field, $base );
				}
				continue;
			}
			if ( '' !== trim( $base ) && $strings->edit_value( TextObject::PERSON_GROUP, $id, $base, $lang, $field ) !== $value ) {
				$translated = $strings->save_translation( TextObject::PERSON_GROUP, $id, $base, $lang, $value, $actor, $field ) || $translated;
			}
		}
		if ( array() !== $set || $translated ) {
			if ( array() === $set ) {
				self::touch( $id );
			}
			$this->changed();
		}
		return $this->fresh( $id );
	}

	public function set_state( int $id, GroupState $state, Actor $actor ): PersonGroup {
		return $this->update( $id, array( 'state' => $state->slug() ), $actor );
	}

	public function delete( int $id, Actor $actor ): int {
		PersonCaps::require( $actor, 'rooster_lms_edit_person_group', $id );
		if ( $id <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$members = (int) Transaction::run(
			static function () use ( $id ): int {
			if ( null === Db::value( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'person_groups' ), $id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$members = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE target_type = %d AND target_id = %d FOR UPDATE', Db::table( 'person_links' ), PersonTarget::COMMITTEE->value, $id );
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'person_groups' ), $id );
				Uses::deleted( Uses::PERSON_GROUP, $id );
				return $members;
			}
		);
		$this->changed();
		return $members;
	}

	public function reorder( int $owner_type, int $owner_id, array $ids, Actor $actor ): void {
		PersonCaps::require( $actor, 'rooster_lms_create_person_group', $owner_type, $owner_id );
		$ids     = array_values( array_map( 'intval', $ids ) );
		$changed = (bool) Transaction::run(
			static function () use ( $owner_type, $owner_id, $ids ): bool {
			$current = array();
				foreach ( Db::rows( 'SELECT id, position FROM %i WHERE owner_type = %d AND owner_id = %d AND state IN (%d, %d) ORDER BY id FOR UPDATE', Db::table( 'person_groups' ), $owner_type, $owner_id, GroupState::ACTIVE->value, GroupState::HIDDEN->value ) as $row ) {
					$current[ (int) $row['id'] ] = (int) $row['position'];
				}
				$sorted = $ids;
				sort( $sorted );
				$have = array_keys( $current );
				sort( $have );
				if ( count( $ids ) !== count( array_unique( $ids ) ) || $sorted !== $have ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'ids' ) );
				}
				$changed = false;
				foreach ( $ids as $i => $id ) {
					if ( $current[ $id ] !== $i + 1 ) {
						Db::query( 'UPDATE %i SET position = %d WHERE id = %d', Db::table( 'person_groups' ), $i + 1, $id );
						$changed = true;
					}
				}
				return $changed;
			}
		);
		if ( $changed ) {
			$this->changed();
		}
	}

	public function orphan( int $owner_type, int $owner_id, bool $archive_only = false ): int {
		if ( $owner_id <= 0 || PersonTarget::SITE_OWNER === $owner_type ) {
			return 0;
		}
		$changed = (int) Transaction::run(
			static function () use ( $owner_type, $owner_id, $archive_only ): int {
			$table = Db::table( 'person_groups' );
				$rows  = Db::rows( 'SELECT id, slug, state FROM %i WHERE owner_type = %d AND owner_id = %d ORDER BY id FOR UPDATE', $table, $owner_type, $owner_id );
				if ( array() === $rows ) {
					return 0;
				}
				$now = Transaction::now();
				if ( $archive_only ) {
					return Db::query( 'UPDATE %i SET state = %d, updated_at = %s WHERE owner_type = %d AND owner_id = %d AND state <> %d', $table, GroupState::ARCHIVED->value, $now, $owner_type, $owner_id, GroupState::ARCHIVED->value );
				}
				$taken = array_map( 'strval', Db::col( 'SELECT slug FROM %i WHERE owner_type = %d AND owner_id = 0 FOR UPDATE', $table, PersonTarget::SITE_OWNER ) );
				$top   = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE owner_type = %d AND owner_id = 0 FOR UPDATE', $table, PersonTarget::SITE_OWNER );
				foreach ( $rows as $row ) {
					$slug    = Slug::unique( (string) $row['slug'], $taken, self::SLUG_MAX, '-' );
					$taken[] = $slug;
					++$top;
					Db::query( 'UPDATE %i SET owner_type = %d, owner_id = 0, slug = %s, position = %d, state = %d, updated_at = %s WHERE id = %d', $table, PersonTarget::SITE_OWNER, $slug, $top, GroupState::ARCHIVED->value, $now, (int) $row['id'] );
				}
				return count( $rows );
			}
		);
		if ( $changed > 0 ) {
			Services::person_repo()->forget();
			PersonCaps::forget();
			Cache::bump();
		}
		return $changed;
	}

	private static function owner( $type, int $owner_id ): array {
		if ( $type instanceof PersonTarget ) {
			$value = $type->value;
		} elseif ( is_int( $type ) || ( is_string( $type ) && is_numeric( $type ) ) ) {
			$value = (int) $type;
		} else {
			$value = 'site' === $type ? PersonTarget::SITE_OWNER : ( PersonTarget::from_slug( (string) $type )?->value ?? -1 );
		}
		if ( PersonTarget::SITE_OWNER === $value ) {
			return array( PersonTarget::SITE_OWNER, 0 );
		}
		$target = PersonTarget::tryFrom( $value );
		if ( null === $target || ! $target->can_own() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'owner_type' ) );
		}
		return array( $target->value, max( 0, $owner_id ) );
	}

	private static function type_id( int $type_id, int $current ): int {
		if ( $type_id <= 0 || $type_id === $current ) {
			return max( 0, $type_id );
		}
		$item = Services::person_vocabularies()->get_many( Vocabulary::GROUP_TYPE, array( $type_id ) )[ $type_id ] ?? null;
		if ( null === $item || VocabState::ACTIVE !== $item->state ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type_id' ) );
		}
		return $type_id;
	}

	private static function page_id( int $page_id, int $current, Actor $actor ): int {
		if ( $page_id <= 0 || $page_id === $current ) {
			return max( 0, $page_id );
		}
		$post = get_post( $page_id );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || ! is_post_type_viewable( $post->post_type ) || PersonsModule::POST_TYPE === $post->post_type ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'page_id' ) );
		}
		if ( ! $actor->is_trusted() && ! Users::can( $actor->user_id, PersonCaps::SITE_CAP ) && ! Users::can( $actor->user_id, 'edit_post', $page_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN, array( 'reason' => 'page_id' ) );
		}
		return $page_id;
	}

	private static function state( $state ): ?GroupState {
		if ( null === $state ) {
			return null;
		}
		$found = $state instanceof GroupState ? $state : GroupState::from_slug( (string) $state );
		if ( null === $found ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'state' ) );
		}
		return $found;
	}

	private static function slug_base( string $name ): string {
		$base = Slug::from_name( $name, self::SLUG_MAX, '-' );
		return '' !== $base ? $base : 'committee';
	}

	private static function clean_name( string $name ): string {
		return mb_substr( trim( sanitize_text_field( $name ) ), 0, 190 );
	}

	private static function clean_html( string $html ): string {
		$html = trim( wp_kses_post( $html ) );
		if ( mb_strlen( $html ) > self::HTML_MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'html' ) );
		}
		return $html;
	}

	private static function invalid_owner( int $owner_type, int $owner_id ): never {
		DomainError::raise(
			ErrorCode::INVALID_TARGET,
			array(
				'target_type' => PersonTarget::tryFrom( $owner_type )?->slug() ?? 'site',
				'target_id'   => $owner_id,
			)
		);
	}

	private static function touch( int $id ): void {
		Transaction::run(
			static function () use ( $id ): void {
			Db::query( 'UPDATE %i SET updated_at = %s WHERE id = %d', Db::table( 'person_groups' ), Transaction::now(), $id );
			}
		);
	}

	private function fresh( int $id ): PersonGroup {
		$repo = Services::person_repo();
		$repo->forget();
		$group = $repo->group( $id );
		if ( null === $group ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $group;
	}

	private function changed(): void {
		Services::person_repo()->forget();
		PersonCaps::forget();
		Cache::bump();
	}
}
