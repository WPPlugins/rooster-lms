<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Domain\Uses;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Slug;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgStatus;

defined( 'ABSPATH' ) || exit;

class PersonService {

	public const NAME_MAX = 190;

	public const HONORIFIC_MAX = 60;

	public const HEADLINE_MAX = 255;

	public const SLUG_MAX = 100;

	private const NAME_FIELDS = array(
		'given_name'  => self::NAME_MAX,
		'family_name' => self::NAME_MAX,
		'honorific'   => self::HONORIFIC_MAX,
		'headline'    => self::HEADLINE_MAX,
	);

	private const LIST_MAX = 50;

	public function create( array $data, Actor $actor, string $lang = '' ): Person {
		$org_id = max( 0, (int) ( $data['org_id'] ?? 0 ) );
		PersonCaps::require( $actor, 'rooster_lms_create_person', $org_id );
		$names = self::names( $data );
		if ( '' === ( $names['family_name'] ?? '' ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'family_name' ) );
		}
		$names  += array(
			'given_name' => '',
			'honorific'  => '',
			'headline'   => '',
		);
		$v       = $this->clean( $data, null, $actor );
		$typed   = isset( $data['slug'] ) && '' !== trim( (string) $data['slug'] );
		$base    = $typed ? Slug::clean( (string) $data['slug'], self::SLUG_MAX, '-' ) : self::slug_base( $names['given_name'], $names['family_name'] );
		$tags    = array_key_exists( 'tags', $data ) && null !== $data['tags'] ? self::tags( $data['tags'] ) : array();
		$files   = array_key_exists( 'files', $data ) && null !== $data['files'] ? self::files( $data['files'], $actor ) : array();
		$user_id = (int) ( $v['user_id'] ?? 0 );
		try {
			$id = (int) Transaction::run(
				static function () use ( $names, $v, $base, $typed, $tags, $files, $user_id, $actor ): int {
				$table = Db::table( 'persons' );
					$taken = static fn( string $c ): bool => null !== Db::value( 'SELECT id FROM %i WHERE slug = %s FOR UPDATE', $table, $c );
					if ( $typed && ( '' === $base || $taken( $base ) ) ) {
						DomainError::raise( '' === $base ? ErrorCode::INVALID : ErrorCode::SLUG_TAKEN, '' === $base ? array( 'reason' => 'slug' ) : array() );
					}
					if ( $user_id > 0 && null !== Db::value( 'SELECT id FROM %i WHERE user_id = %d FOR UPDATE', $table, $user_id ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'user_linked' ) );
					}
					$slug = $typed ? $base : Slug::unique( $base, $taken, self::SLUG_MAX, '-' );
					$now  = Transaction::now();
					$row  = array(
						'slug'        => $slug,
						'user_id'     => $user_id > 0 ? $user_id : null,
						'org_id'      => ( $v['org_id'] ?? 0 ) > 0 ? (int) $v['org_id'] : null,
						'given_name'  => $names['given_name'],
						'family_name' => $names['family_name'],
						'honorific'   => $names['honorific'],
						'headline'    => $names['headline'],
						'name_key'    => self::name_key( $names['family_name'], $names['given_name'] ),
						'photo_id'    => ( $v['photo_id'] ?? 0 ) > 0 ? (int) $v['photo_id'] : null,
						'photo_focus' => (int) ( $v['photo_focus'] ?? 50 ),
						'links'       => (string) ( $v['links'] ?? '' ),
						'email'       => $v['email'] ?? null,
						'flags'       => (int) ( $v['flags'] ?? PersonFlags::DEFAULT ),
						'state'       => (int) ( $v['state'] ?? PersonState::DRAFT->value ),
						'consent_at'  => $v['consent_at'] ?? null,
						'created_by'  => max( 0, $actor->user_id ),
						'created_at'  => $now,
						'updated_at'  => $now,
					);
					$id   = Sql::insert( 'persons', $row );
					self::write_tags( $id, $tags, array() );
					self::write_files( $id, $files, array() );
					return $id;
				}
			);
		} catch ( DbError $e ) {
			$account = str_contains( $e->getMessage(), 'user_id' );
			Sql::duplicate( $e, $account ? ErrorCode::INVALID : ErrorCode::SLUG_TAKEN, $account ? array( 'reason' => 'user_linked' ) : array() );
		}
		$strings = Services::strings();
		foreach ( array_keys( self::NAME_FIELDS ) as $field ) {
			$strings->register( TextObject::PERSON, $id, $names[ $field ], $field );
			$strings->created_in( TextObject::PERSON, $id, $names[ $field ], $lang, $actor, $field );
		}
		$this->register_files( $id );
		$this->changed();
		$person = $this->fresh( $id );
		$texts  = Services::person_texts();
		$texts->write_text( $person, $lang, isset( $data['summary'] ) ? (string) $data['summary'] : null, isset( $data['cv'] ) ? (string) $data['cv'] : null );
		$texts->ensure( $id );
		self::adopt( $id, array_merge( array( (int) ( $v['photo_id'] ?? 0 ) ), array_column( $files, 'attachment_id' ) ), $actor );
		$this->changed();
		return $this->fresh( $id );
	}

	public function update( int $id, array $patch, Actor $actor, string $lang = '', string $expect_updated = '' ): Person {
		PersonCaps::require( $actor, 'rooster_lms_edit_person', $id );
		$old = $this->fresh( $id );
		if ( array_key_exists( 'org_id', $patch ) && null !== $patch['org_id'] && (int) $patch['org_id'] !== (int) $old->org_id ) {
			PersonCaps::require( $actor, 'rooster_lms_create_person', max( 0, (int) $patch['org_id'] ) );
		}
		$names  = self::names( $patch );
		$stored = Strings::writes_stored( $lang );
		if ( $stored && isset( $names['family_name'] ) && '' === $names['family_name'] ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'family_name' ) );
		}
		$v     = $this->clean( $patch, $old, $actor );
		$tags  = array_key_exists( 'tags', $patch ) && null !== $patch['tags'] ? self::tags( $patch['tags'] ) : null;
		$had   = null;
		$files = null;
		if ( array_key_exists( 'files', $patch ) && null !== $patch['files'] ) {
			$had   = array_map( static fn( PersonFile $f ): int => (int) $f->attachment_id, Services::person_repo()->files_of( array( $id ) )[ $id ] ?? array() );
			$files = self::files( $patch['files'], $actor, $had );
		}
		$slug = array_key_exists( 'slug', $patch ) && null !== $patch['slug'] ? (string) $patch['slug'] : null;
		try {
			$result = Transaction::run(
				static function () use ( $id, $names, $stored, $v, $tags, $files, $slug, $expect_updated ): array {
				$table = Db::table( 'persons' );
					$row   = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', $table, $id );
					if ( null === $row ) {
						DomainError::raise( ErrorCode::NOT_FOUND );
					}
					$cur = Person::from_row( $row );
					if ( '' !== $expect_updated && $expect_updated !== $cur->updated_at ) {
						DomainError::raise( ErrorCode::CONFLICT, array( 'updated_at' => $cur->updated_at ) );
					}
					$set = array();
					if ( $stored ) {
						foreach ( $names as $field => $value ) {
							if ( $value !== $cur->{$field} ) {
								$set[ $field ] = $value;
							}
						}
					}
					$given  = (string) ( $set['given_name'] ?? $cur->given_name );
					$family = (string) ( $set['family_name'] ?? $cur->family_name );
					if ( isset( $set['given_name'] ) || isset( $set['family_name'] ) ) {
						$set['name_key'] = self::name_key( $family, $given );
					}
					$taken    = static fn( string $c ): bool => null !== Db::value( 'SELECT id FROM %i WHERE slug = %s AND id <> %d FOR UPDATE', $table, $c, $id );
					$new_slug = $cur->slug;
					if ( null !== $slug ) {
						if ( '' === trim( $slug ) ) {
							$new_slug = Slug::unique( self::slug_base( $given, $family ), $taken, self::SLUG_MAX, '-' );
						} else {
							$new_slug = Slug::clean( $slug, self::SLUG_MAX, '-' );
							if ( '' === $new_slug ) {
								DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'slug' ) );
							}
							if ( $new_slug !== $cur->slug && $taken( $new_slug ) ) {
								DomainError::raise( ErrorCode::SLUG_TAKEN );
							}
						}
					} elseif ( ( isset( $set['given_name'] ) || isset( $set['family_name'] ) ) && Slug::follows( $cur->slug, trim( $cur->given_name . ' ' . $cur->family_name ), self::SLUG_MAX, '-' ) ) {
						$new_slug = Slug::unique( self::slug_base( $given, $family ), $taken, self::SLUG_MAX, '-' );
					}
					if ( $new_slug !== $cur->slug ) {
						$set['slug'] = $new_slug;
					}
					foreach ( $v as $column => $value ) {
						$now_value = match ( $column ) {
							'org_id' => (int) $cur->org_id,
							'user_id' => (int) $cur->user_id,
							'photo_id' => (int) $cur->photo_id,
							'photo_focus' => $cur->photo_focus,
							'links' => SocialKind::encode( $cur->links ),
							'email' => $cur->email,
							'flags' => $cur->flags,
							'state' => $cur->state->value,
							'consent_at' => $cur->consent_at,
							default => null,
						};
						if ( $value !== $now_value ) {
							$set[ $column ] = in_array( $column, array( 'org_id', 'user_id', 'photo_id' ), true ) && 0 === $value ? null : $value;
						}
					}
					if ( isset( $set['user_id'] ) && null !== Db::value( 'SELECT id FROM %i WHERE user_id = %d AND id <> %d FOR UPDATE', $table, (int) $set['user_id'], $id ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'user_linked' ) );
					}
					$listed = false;
					if ( null !== $tags ) {
						$have   = array_map( 'intval', Db::col( 'SELECT tag_id FROM %i WHERE person_id = %d ORDER BY position, tag_id FOR UPDATE', Db::table( 'person_tag_map' ), $id ) );
						$listed = self::write_tags( $id, $tags, $have ) || $listed;
					}
					if ( null !== $files ) {
						$have   = Db::rows( 'SELECT * FROM %i WHERE person_id = %d ORDER BY position, id FOR UPDATE', Db::table( 'person_files' ), $id );
						$listed = self::write_files( $id, $files, $have ) || $listed;
					}
					if ( array() !== $set || $listed ) {
						$set['updated_at'] = Transaction::now();
						Sql::update( 'persons', $id, $set );
					}
					return array( $cur, $set, $listed );
				}
			);
		} catch ( DbError $e ) {
			$account = str_contains( $e->getMessage(), 'user_id' );
			Sql::duplicate( $e, $account ? ErrorCode::INVALID : ErrorCode::SLUG_TAKEN, $account ? array( 'reason' => 'user_linked' ) : array() );
		}
		list( $cur, $set, $listed ) = $result;
		$strings                    = Services::strings();
		$translated                 = false;
		foreach ( $names as $field => $value ) {
			if ( $stored ) {
				if ( isset( $set[ $field ] ) ) {
					$strings->register( TextObject::PERSON, $id, $value, $field, (string) $cur->{$field} );
				}
				continue;
			}
			$base = (string) $cur->{$field};
			if ( '' === trim( $base ) ) {
				continue;
			}
			$now = $strings->edit_value( TextObject::PERSON, $id, $base, $lang, $field );
			if ( $now !== $value ) {
				$translated = $strings->save_translation( TextObject::PERSON, $id, $base, $lang, $value, $actor, $field ) || $translated;
			}
		}
		if ( $listed && null !== $files ) {
			$this->register_files( $id );
		}
		$this->changed();
		$person = $this->fresh( $id );
		$texts  = Services::person_texts();
		$wrote  = $texts->write_text( $person, $lang, isset( $patch['summary'] ) ? (string) $patch['summary'] : null, isset( $patch['cv'] ) ? (string) $patch['cv'] : null );
		if ( ( $wrote || $translated ) && array() === $set && ! $listed ) {
			self::touch( $id );
		}
		$mirror = $translated || array() !== array_intersect( array_keys( $set ), array( 'given_name', 'family_name', 'honorific', 'slug', 'state', 'flags', 'photo_id' ) );
		if ( $mirror ) {
			$texts->ensure( $id );
		}
		$new_media = isset( $set['photo_id'] ) ? array( (int) $set['photo_id'] ) : array();
		if ( $listed && null !== $files ) {
			$new_media = array_merge( $new_media, array_diff( array_column( $files, 'attachment_id' ), (array) $had ) );
		}
		self::adopt( $id, $new_media, $actor );
		if ( array() !== $set || $listed || $wrote || $translated ) {
			$this->changed();
		}
		return $this->fresh( $id );
	}

	public function set_state( int $id, PersonState $state, Actor $actor ): Person {
		return $this->update( $id, array( 'state' => $state->slug() ), $actor );
	}

	public function delete( int $id, Actor $actor, bool $erase = false ): array {
		PersonCaps::require( $actor, 'rooster_lms_edit_person', $id );
		if ( $id <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		list( $links, $posts, $attachments ) = Transaction::run(
			static function () use ( $id ): array {
			$row = Db::row( 'SELECT id, photo_id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'persons' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$links       = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE person_id = %d ORDER BY id FOR UPDATE', Db::table( 'person_links' ), $id ) );
				$files       = Db::rows( 'SELECT id, attachment_id FROM %i WHERE person_id = %d ORDER BY id FOR UPDATE', Db::table( 'person_files' ), $id );
				$posts       = array_map( 'intval', Db::col( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d ORDER BY post_id FOR UPDATE', Db::table( 'object_posts' ), ObjectType::PERSON->value, $id ) );
				$attachments = array_filter( array_merge( array( (int) ( $row['photo_id'] ?? 0 ) ), array_map( static fn( array $f ): int => (int) ( $f['attachment_id'] ?? 0 ), $files ) ) );
				if ( array() !== $links ) {
					Db::query( 'DELETE FROM %i WHERE person_id = %d', Db::table( 'person_links' ), $id );
					Services::strings()->delete_objects( TextObject::PERSON_LINK, $links );
				}
				Db::query( 'DELETE FROM %i WHERE person_id = %d', Db::table( 'person_tag_map' ), $id );
				if ( array() !== $files ) {
					Db::query( 'DELETE FROM %i WHERE person_id = %d', Db::table( 'person_files' ), $id );
					Services::strings()->delete_objects( TextObject::PERSON_FILE, array_map( static fn( array $f ): int => (int) $f['id'], $files ) );
				}
				if ( array() !== $posts ) {
					Db::query( 'DELETE FROM %i WHERE object_type = %d AND object_id = %d', Db::table( 'object_posts' ), ObjectType::PERSON->value, $id );
				}
				Db::query( 'UPDATE %i SET object_id = 0 WHERE object_type = %d AND object_id = %d', Db::table( 'import_map' ), ImportObject::PERSON->value, $id );
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'persons' ), $id );
				Uses::deleted( Uses::PERSON, $id );
				return array( count( $links ), $posts, array_values( array_unique( $attachments ) ) );
			}
		);
		$this->changed();
		$owned   = $erase ? array_values( array_filter( $attachments, static fn( int $a ): bool => in_array( (int) wp_get_post_parent_id( $a ), $posts, true ) ) ) : array();
		$deleted = Services::person_texts()->delete_posts( $posts );
		$gone    = $erase ? self::delete_unreferenced( $owned ) : 0;
		Services::staff_profiles()->forget();
		$this->changed();
		$out = array(
			'links'       => (int) $links,
			'posts'       => $deleted,
			'attachments' => $gone,
		);
		return $erase ? $out + array( 'retained' => count( $attachments ) - $gone ) : $out;
	}

	public function link_account( int $id, int $user_id, Actor $actor ): Person {
		return $this->update( $id, array( 'user_id' => max( 0, $user_id ) ), $actor );
	}

	public function forget_attachment( int $attachment_id ): int {
		if ( $attachment_id <= 0 ) {
			return 0;
		}
		$changed = (int) Transaction::run(
			static function () use ( $attachment_id ): int {
			$persons = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE photo_id = %d ORDER BY id FOR UPDATE', Db::table( 'persons' ), $attachment_id ) );
				$files   = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE attachment_id = %d ORDER BY id FOR UPDATE', Db::table( 'person_files' ), $attachment_id ) );
				if ( array() !== $persons ) {
					Db::query( 'UPDATE %i SET photo_id = NULL, updated_at = %s WHERE photo_id = %d', Db::table( 'persons' ), Transaction::now(), $attachment_id );
				}
				if ( array() !== $files ) {
					Db::query( 'DELETE FROM %i WHERE attachment_id = %d', Db::table( 'person_files' ), $attachment_id );
					Services::strings()->delete_objects( TextObject::PERSON_FILE, $files );
				}
				return count( $persons ) + count( $files );
			}
		);
		if ( $changed > 0 ) {
			$this->changed();
		}
		return $changed;
	}

	public function forget_user( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		$changed = (int) Transaction::run(
			static function () use ( $user_id ): int {
			return Db::query( 'UPDATE %i SET user_id = NULL, updated_at = %s WHERE user_id = %d', Db::table( 'persons' ), Transaction::now(), $user_id );
			}
		);
		if ( $changed > 0 ) {
			Services::staff_profiles()->forget();
			$this->changed();
		}
		return $changed;
	}

	public static function may_link_account( Actor $actor, int $user_id ): bool {
		if ( $actor->is_trusted() ) {
			return true;
		}
		if ( $actor->user_id <= 0 || $actor->is_learner() ) {
			return false;
		}
		if ( Users::can( $actor->user_id, 'list_users' ) ) {
			return true;
		}
		$scope = OrgScope::for_user( $actor->user_id );
		if ( $scope->is_site_wide() ) {
			return true;
		}
		$target = OrgScope::for_user( $user_id );
		if ( Users::can( $user_id, PersonCaps::SITE_CAP ) || Users::can( $user_id, 'list_users' ) || $target->is_site_wide() ) {
			return false;
		}
		$orgs = array_map( 'intval', Db::col( 'SELECT org_id FROM %i WHERE user_id = %d AND left_at IS NULL ORDER BY org_id', Db::table( 'org_members' ), $user_id ) );
		if ( array() === $orgs ) {
			return false;
		}
		foreach ( $orgs as $org_id ) {
			if ( ! $scope->can_manage( $org_id ) ) {
				return false;
			}
			if ( $user_id !== $actor->user_id && ! $scope->outranks( $org_id, $target->roles_in( $org_id ), $target->unit_roles( $org_id ) ) ) {
				return false;
			}
		}
		return true;
	}

	public static function may_use_attachment( Actor $actor, int $attachment_id ): bool {
		if ( $actor->is_trusted() ) {
			return true;
		}
		if ( $actor->user_id <= 0 || $actor->is_learner() ) {
			return false;
		}
		return Users::can( $actor->user_id, PersonCaps::SITE_CAP ) || Users::can( $actor->user_id, 'edit_post', $attachment_id ) || (int) get_post_field( 'post_author', $attachment_id ) === $actor->user_id;
	}

	public static function split_name( string $full ): array {
		$full = trim( (string) preg_replace( '/\s+/u', ' ', $full ) );
		$at   = mb_strrpos( $full, ' ' );
		if ( false === $at ) {
			return array( '', $full );
		}
		return array( mb_substr( $full, 0, $at ), mb_substr( $full, $at + 1 ) );
	}

	public static function name_key( string $family, string $given ): string {
		return mb_substr( trim( Fold::fold( trim( $family ) . ' ' . trim( $given ) ) ), 0, self::NAME_MAX );
	}

	private static function names( array $data ): array {
		$out = array();
		foreach ( self::NAME_FIELDS as $field => $max ) {
			if ( array_key_exists( $field, $data ) && null !== $data[ $field ] ) {
				$out[ $field ] = mb_substr( trim( sanitize_text_field( (string) $data[ $field ] ) ), 0, $max );
			}
		}
		return $out;
	}

	private static function slug_base( string $given, string $family ): string {
		$base = Slug::from_name( trim( $given . ' ' . $family ), self::SLUG_MAX, '-' );
		return '' !== $base ? $base : 'person';
	}

	private function clean( array $data, ?Person $old, Actor $actor ): array {
		$v   = array();
		$has = static fn( string $key ): bool => array_key_exists( $key, $data ) && null !== $data[ $key ];
		if ( $has( 'org_id' ) ) {
			$org = max( 0, (int) $data['org_id'] );
			if ( $org > 0 ) {
				$found = Services::org_repo()->get( $org );
				if ( null === $found || OrgStatus::DELETED === $found->status ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'org_id' ) );
				}
			}
			$v['org_id'] = $org;
		}
		if ( $has( 'user_id' ) ) {
			$user = max( 0, (int) $data['user_id'] );
			if ( $user > 0 && $user !== (int) $old?->user_id ) {
				if ( ! get_userdata( $user ) instanceof \WP_User ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'user_id' ) );
				}
				if ( ! self::may_link_account( $actor, $user ) ) {
					DomainError::raise( ErrorCode::FORBIDDEN, array( 'reason' => 'user_id' ) );
				}
			}
			$v['user_id'] = $user;
		}
		if ( $has( 'photo_id' ) ) {
			$photo = max( 0, (int) $data['photo_id'] );
			if ( $photo > 0 && $photo !== (int) $old?->photo_id ) {
				if ( 'attachment' !== get_post_type( $photo ) || ! wp_attachment_is_image( $photo ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'photo_id' ) );
				}
				if ( ! self::may_use_attachment( $actor, $photo ) ) {
					DomainError::raise( ErrorCode::FORBIDDEN, array( 'reason' => 'photo_id' ) );
				}
			}
			$v['photo_id'] = $photo;
		}
		if ( $has( 'photo_focus' ) ) {
			$focus = $data['photo_focus'];
			if ( ! is_numeric( $focus ) || (float) $focus !== floor( (float) $focus ) || (int) $focus < 0 || (int) $focus > 100 ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'photo_focus' ) );
			}
			$v['photo_focus'] = (int) $focus;
		}
		if ( $has( 'links' ) ) {
			$v['links'] = SocialKind::encode( $data['links'] );
		}
		if ( $has( 'email' ) ) {
			$email = trim( (string) $data['email'] );
			if ( '' !== $email ) {
				$email = sanitize_email( $email );
				if ( ! is_email( $email ) || strlen( $email ) > 190 ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'email' ) );
				}
				$email = strtolower( $email );
			}
			$v['email'] = '' === $email ? null : $email;
		}
		$flags = $old?->flags ?? PersonFlags::DEFAULT;
		$set   = false;
		if ( $has( 'flags' ) ) {
			$flags = (int) $data['flags'] & PersonFlags::ALL;
			$set   = true;
		}
		foreach ( array(
			'has_page' => PersonFlags::HAS_PAGE,
			'noindex'  => PersonFlags::NOINDEX,
		) as $key => $bit ) {
			if ( $has( $key ) ) {
				$flags = rest_sanitize_boolean( $data[ $key ] ) ? ( $flags | $bit ) : ( $flags & ~$bit );
				$set   = true;
			}
		}
		if ( $set ) {
			$v['flags'] = $flags;
		}
		if ( $has( 'state' ) ) {
			$state = $data['state'] instanceof PersonState ? $data['state'] : PersonState::from_slug( (string) $data['state'] );
			if ( null === $state ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'state' ) );
			}
			$v['state'] = $state->value;
		}
		if ( $has( 'consent_at' ) ) {
			$consent = trim( (string) $data['consent_at'] );
			if ( '' !== $consent && 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $consent ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'consent_at' ) );
			}
			$v['consent_at'] = '' === $consent ? null : $consent;
		}
		return $v;
	}

	private static function tags( $raw ): array {
		$ids = PersonRepository::ids( is_array( $raw ) ? $raw : array() );
		if ( ! is_array( $raw ) || count( $ids ) > self::LIST_MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'tags' ) );
		}
		if ( count( Services::person_vocabularies()->get_many( Vocabulary::TAG, $ids ) ) !== count( $ids ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'tags' ) );
		}
		return $ids;
	}

	private static function files( $raw, Actor $actor, array $have = array() ): array {
		if ( ! is_array( $raw ) || count( $raw ) > self::LIST_MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'files' ) );
		}
		$out = array();
		foreach ( array_values( $raw ) as $i => $row ) {
			$row        = is_array( $row ) ? $row : array();
			$attachment = max( 0, (int) ( $row['attachment_id'] ?? 0 ) );
			$url        = is_string( $row['url'] ?? null ) ? trim( $row['url'] ) : '';
			$url        = '' === $url ? '' : esc_url_raw( $url, array( 'http', 'https' ) );
			if ( ( $attachment > 0 && 'attachment' !== get_post_type( $attachment ) ) || ( $attachment <= 0 && '' === $url ) || strlen( $url ) > 2048 ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'files',
						'row'    => $i,
					)
				);
			}
			if ( $attachment > 0 ) {
				$url = '';
				if ( ! in_array( $attachment, $have, true ) && ! self::may_use_attachment( $actor, $attachment ) ) {
					DomainError::raise(
						ErrorCode::FORBIDDEN,
						array(
							'reason' => 'files',
							'row'    => $i,
						)
					);
				}
			}
			$title = mb_substr( trim( sanitize_text_field( is_scalar( $row['title'] ?? '' ) ? (string) ( $row['title'] ?? '' ) : '' ) ), 0, 190 );
			if ( '' === $title ) {
				$title = $attachment > 0 ? (string) get_the_title( $attachment ) : (string) wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
				$title = mb_substr( trim( sanitize_text_field( $title ) ), 0, 190 );
			}
			$out[] = array(
				'id'            => max( 0, (int) ( $row['id'] ?? 0 ) ),
				'attachment_id' => $attachment,
				'url'           => $url,
				'title'         => $title,
			);
		}
		return $out;
	}

	private static function write_tags( int $id, array $want, array $have ): bool {
		if ( $want === $have ) {
			return false;
		}
		global $wpdb;
		if ( array() !== $have ) {
			Db::query( 'DELETE FROM %i WHERE person_id = %d', Db::table( 'person_tag_map' ), $id );
		}
		if ( array() !== $want ) {
			$values = array();
			foreach ( $want as $i => $tag ) {
				$values[] = SqlPart::of( '(%d, %d, %d)', $id, $tag, $i );
			}
			Db::query( SqlPart::of( 'INSERT INTO %i (person_id, tag_id, position) VALUES ', Db::table( 'person_tag_map' ) )->add( SqlPart::join( ', ', $values ) ) );
		}
		return true;
	}

	private static function write_files( int $id, array $want, array $have ): bool {
		global $wpdb;
		$current = array();
		foreach ( $have as $row ) {
			$current[ (int) $row['id'] ] = PersonFile::from_row( $row );
		}
		$kept    = array();
		$changed = false;
		$insert  = array();
		foreach ( $want as $i => $file ) {
			$old = $file['id'] > 0 ? ( $current[ $file['id'] ] ?? null ) : null;
			if ( null === $old || isset( $kept[ $old->id ] ) ) {
				$insert[] = $file['attachment_id'] > 0 ? SqlPart::of( '(%d, %d, %s, %s, %d)', $id, $file['attachment_id'], $file['url'], $file['title'], $i ) : SqlPart::of( '(%d, NULL, %s, %s, %d)', $id, $file['url'], $file['title'], $i );
				continue;
			}
			$kept[ $old->id ] = true;
			$set              = array();
			if ( (int) $old->attachment_id !== $file['attachment_id'] ) {
				$set['attachment_id'] = $file['attachment_id'] > 0 ? $file['attachment_id'] : null;
			}
			if ( $old->url !== $file['url'] ) {
				$set['url'] = $file['url'];
			}
			if ( $old->title !== $file['title'] ) {
				$set['title'] = $file['title'];
			}
			if ( $old->position !== $i ) {
				$set['position'] = $i;
			}
			if ( array() !== $set ) {
				Sql::update( 'person_files', $old->id, $set );
				$changed = true;
			}
		}
		$gone = array_values( array_diff( array_keys( $current ), array_keys( $kept ) ) );
		if ( array() !== $gone ) {
			Db::query( SqlPart::of( 'DELETE FROM %i WHERE person_id = %d', Db::table( 'person_files' ), $id )->add( SqlPart::and_in( 'id', $gone ) ) );
			Services::strings()->delete_objects( TextObject::PERSON_FILE, $gone );
			$changed = true;
		}
		if ( array() !== $insert ) {
			Db::query( SqlPart::of( 'INSERT INTO %i (person_id, attachment_id, url, title, position) VALUES ', Db::table( 'person_files' ) )->add( SqlPart::join( ', ', $insert ) ) );
			$changed = true;
		}
		return $changed;
	}

	private function register_files( int $id ): void {
		Services::person_repo()->forget();
		foreach ( Services::person_repo()->files_of( array( $id ) )[ $id ] ?? array() as $file ) {
			Services::strings()->register( TextObject::PERSON_FILE, $file->id, $file->title );
		}
	}

	private static function touch( int $id ): void {
		Transaction::run(
			static function () use ( $id ): void {
			Db::query( 'UPDATE %i SET updated_at = %s WHERE id = %d', Db::table( 'persons' ), Transaction::now(), $id );
			}
		);
	}

	private static function adopt( int $person_id, array $attachments, Actor $actor ): void {
		$attachments = PersonRepository::ids( $attachments );
		if ( array() === $attachments || $actor->user_id <= 0 ) {
			return;
		}
		$candidates = array();
		foreach ( $attachments as $attachment ) {
			$post = get_post( $attachment );
			if ( $post instanceof \WP_Post && 'attachment' === $post->post_type && 0 === (int) $post->post_parent && (int) $post->post_author === $actor->user_id
				&& time() - (int) strtotime( $post->post_date_gmt . ' UTC' ) <= DAY_IN_SECONDS ) {
				$candidates[] = $attachment;
			}
		}
		if ( array() === $candidates ) {
			return;
		}
		$posts  = Services::person_repo()->post_ids( $person_id );
		$parent = (int) ( $posts[ \RoosterLMS\I18n\Names::default_language() ] ?? ( array() !== $posts ? reset( $posts ) : 0 ) );
		if ( $parent <= 0 ) {
			return;
		}
		global $wpdb;
		foreach ( $candidates as $attachment ) {
			Db::query( 'UPDATE %i SET post_parent = %d WHERE ID = %d AND post_parent = 0', $wpdb->posts, $parent, $attachment );
			clean_post_cache( $attachment );
		}
	}

	private static function delete_unreferenced( array $attachments ): int {
		$attachments = PersonRepository::ids( $attachments );
		if ( array() === $attachments ) {
			return 0;
		}
		global $wpdb;
		$used = array_merge(
			Db::col( SqlPart::of( 'SELECT photo_id FROM %i WHERE 1 = 1', Db::table( 'persons' ) )->add( SqlPart::and_in( 'photo_id', $attachments ) ) ),
			Db::col( SqlPart::of( 'SELECT attachment_id FROM %i WHERE 1 = 1', Db::table( 'person_files' ) )->add( SqlPart::and_in( 'attachment_id', $attachments ) ) ),
			Db::col( SqlPart::of( 'SELECT image_id FROM %i WHERE 1 = 1', Db::table( 'categories' ) )->add( SqlPart::and_in( 'image_id', $attachments ) ) ),
			Db::col( SqlPart::of( 'SELECT logo_id FROM %i WHERE 1 = 1', Db::table( 'orgs' ) )->add( SqlPart::and_in( 'logo_id', $attachments ) ) ),
			Db::col( 'SELECT meta_value FROM %i WHERE meta_key = %s AND meta_value IN (' . implode( ',', array_fill( 0, count( $attachments ), '%s' ) ) . ')', array_merge( array( $wpdb->postmeta, '_thumbnail_id' ), array_map( 'strval', $attachments ) ) ),
			array( get_theme_mod( 'custom_logo' ), get_option( 'site_icon' ), get_option( 'site_logo' ) )
		);
		$used = array_map( 'intval', $used );
		$gone = 0;
		foreach ( $attachments as $attachment ) {
			if ( in_array( $attachment, $used, true ) || 'attachment' !== get_post_type( $attachment ) ) {
				continue;
			}
			if ( wp_delete_attachment( $attachment, true ) ) {
				++$gone;
			}
		}
		return $gone;
	}

	private function fresh( int $id ): Person {
		$repo = Services::person_repo();
		$repo->forget();
		$person = $repo->get( $id );
		if ( null === $person ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $person;
	}

	private function changed(): void {
		Services::person_repo()->forget();
		PersonCaps::forget();
		Services::staff_profiles()->forget();
		Cache::bump();
	}
}
