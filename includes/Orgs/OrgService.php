<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\Lock;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\UnitStats;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Orgs\Registration\FieldSet;

defined( 'ABSPATH' ) || exit;

final class OrgService {

	public const MULTI_ORG_OPTION = 'rooster_lms_multi_org_used';

	private array $branding = array();

	public function create( string $name, string $slug, Actor $actor, string $external_id = '', int $parent_id = 0, string $lang = '', ?string $template = null ): Org {
		Authorize::site_admin( $actor );
		$template                   = Templates::creation_key( $template );
		list( $name, $slug, $auto ) = self::clean( $name, $slug );
		$external_id                = self::valid_external_id( $external_id );
		$normal                     = \RoosterLMS\I18n\Language::normalize( $lang );
		if ( '' !== trim( $lang ) && '' === $normal ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'lang' ) );
		}
		$under = 0;
		if ( 0 === $parent_id ) {
			$place     = ApparentRoot::placement();
			$parent_id = $place['parent_id'];
			$under     = $place['unit_id'];
		}
		if ( $parent_id < 0 || ( $parent_id > 0 && null === Services::org_repo()->get( $parent_id ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'parent' ) );
		}
		try {
			$org = Transaction::run(
				function () use ( $name, $slug, $auto, $actor, $external_id, $parent_id, $normal, $under, $template ): Org {
					$slug = self::available_slug( $slug, $auto, 0 );
					self::check_external_id( $external_id, 0 );
				$now = Transaction::now();
					Db::query(

							"INSERT INTO %i (parent_id, slug, external_id, name, status, lang, created_by, created_at, updated_at) VALUES (%d, %s, NULLIF(%s, ''), %s, %d, %s, %d, %s, %s)",
							Db::table( 'orgs' ),
							$parent_id,
							$slug,
							$external_id,
							$name,
							OrgStatus::ACTIVE->value,
							$normal,
							$actor->user_id,
							$now,
							$now

					);
					$id       = Db::insert_id();
					$settings = self::creation_settings( new OrgSettings( parent_unit: $under ), $template );
					if ( $settings->to_json() !== ( new OrgSettings() )->to_json() ) {
						Db::query( 'UPDATE %i SET settings = %s WHERE id = %d', Db::table( 'orgs' ), $settings->to_json(), $id );
					}
					Services::org_units()->create_root_in_tx( $id );
					UnitStats::created( $id );
					OrgUnitRepository::bump( $id );
					( new EventWriter() )->record( new Event( Verb::ORG_CREATED, $actor, 0, 0, 0, $id ) );
					Transaction::after_commit(
						static function () use ( $id, $actor ): void {
							do_action( 'rooster_lms_org_created', $id, $actor->user_id );
						}
					);
					return Templates::creation_apply( $id, $template, $actor ) ?? new Org( $id, $parent_id, $slug, $name, OrgStatus::ACTIVE, $now, $now, null, lang: $normal, settings: $settings, external_id: $external_id );
				}
			);
		} catch ( DbError $e ) {
			if ( 1062 === $e->errno ) {
				self::raise_duplicate( $external_id );
			}
			throw $e;
		}
		Services::strings()->register( TextObject::ORG, $org->id, $org->name );
		return $org;
	}

	private static function creation_settings( OrgSettings $settings, string $template ): OrgSettings {
		$levels = Templates::creation_levels( $template );
		return null === $levels ? $settings : $settings->with( array( 'levels' => $levels ) );
	}

	public function set_external_id( int $org_id, string $external_id, Actor $actor ): Org {
		Authorize::site_admin( $actor );
		$external_id = self::valid_external_id( $external_id );
		try {
			return Transaction::run(
				function () use ( $org_id, $external_id, $actor ): Org {
				$old = $this->locked( $org_id );
					if ( $old->external_id === $external_id ) {
						return $old;
					}
					self::check_external_id( $external_id, $org_id );
					Db::query( "UPDATE %i SET external_id = NULLIF(%s, ''), updated_at = %s WHERE id = %d", Db::table( 'orgs' ), $external_id, Transaction::now(), $org_id );
					( new EventWriter() )->record( new Event( Verb::ORG_UPDATED, $actor, 0, 0, 0, $org_id ) );
					$this->after_write( $org_id, $old );
					return $this->locked( $org_id );
				}
			);
		} catch ( DbError $e ) {
			if ( 1062 === $e->errno ) {
				self::raise_duplicate( $external_id );
			}
			throw $e;
		}
	}

	public static function external_id( string $external_id ): ?string {
		$external_id = trim( $external_id );
		if ( '' === $external_id ) {
			return '';
		}
		return 1 === preg_match( '/^[A-Za-z0-9._:-]{1,64}$/', $external_id ) ? $external_id : null;
	}

	public function update( int $org_id, string $name, string $slug, Actor $actor ): Org {
		Authorize::site_admin( $actor );
		list( $name, $slug, $auto ) = self::clean( $name, $slug );
		$org                        = Transaction::run(
			function () use ( $org_id, $name, $slug, $auto, $actor ): Org {
			$old = $this->locked( $org_id );
				if ( $old->name === $name && $old->slug === $slug ) {
					return $old;
				}
				if ( $old->slug !== $slug ) {
					$slug = self::available_slug( $slug, $auto, $org_id );
				}
				if ( $old->name === $name && $old->slug === $slug ) {
					return $old;
				}
				$now = Transaction::now();
				Db::query( 'UPDATE %i SET name = %s, slug = %s, updated_at = %s WHERE id = %d', Db::table( 'orgs' ), $name, $slug, $now, $org_id );
				( new EventWriter() )->record( new Event( Verb::ORG_UPDATED, $actor, 0, 0, 0, $org_id ) );
				$this->after_write( $org_id, $old );
				return $this->locked( $org_id );
			}
		);
		return $org;
	}

	public function archive( int $org_id, Actor $actor ): Org {
		return $this->set_status( $org_id, OrgStatus::ARCHIVED, $actor );
	}

	public function restore( int $org_id, Actor $actor ): Org {
		Authorize::site_admin( $actor );
		return Transaction::run(
			function () use ( $org_id, $actor ): Org {
				if ( OrgStatus::ARCHIVED !== $this->locked( $org_id )->status ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_archived' ) );
				}
				return $this->set_status( $org_id, OrgStatus::ACTIVE, $actor );
			}
		);
	}

	public function set_status( int $org_id, OrgStatus $status, Actor $actor ): Org {
		Authorize::site_admin( $actor );
		if ( OrgStatus::DELETED === $status ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'status' ) );
		}
		return Transaction::run(
			function () use ( $org_id, $status, $actor ): Org {
			$old = $this->locked( $org_id );
				if ( $old->status === $status ) {
					return $old;
				}
				if ( OrgDeletion::in_progress( $org_id ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => OrgDeletion::IN_PROGRESS ) );
				}
				$now      = Transaction::now();
				$archived = OrgStatus::ARCHIVED === $status ? $now : null;
				if ( null === $archived ) {
					Db::query( 'UPDATE %i SET status = %d, archived_at = NULL, updated_at = %s WHERE id = %d', Db::table( 'orgs' ), $status->value, $now, $org_id );
				} else {
					Db::query( 'UPDATE %i SET status = %d, archived_at = %s, updated_at = %s WHERE id = %d', Db::table( 'orgs' ), $status->value, $archived, $now, $org_id );
				}
				( new EventWriter() )->record( new Event( Verb::ORG_STATUS_CHANGED, $actor, 0, 0, 0, $org_id, 0, (float) $status->value ) );
				$this->after_write( $org_id, $old );
				return $this->locked( $org_id );
			}
		);
	}

	public function update_settings( int $org_id, array $patch, Actor $actor, bool $keep_translations = true ): Org {
		Authorize::org_write( $actor, $org_id );
		$levels = array_key_exists( 'levels', $patch );
		if ( $levels && null !== $patch['levels'] ) {
			$normal = Levels::normalize( $patch['levels'] );
			if ( null === $normal ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'levels' ) );
			}
			$patch['levels'] = $normal;
		}
		if ( array() !== array_intersect_key( $patch, array_flip( array( 'multi_unit', 'multi_org', 'types' ) ) ) && ! \RoosterLMS\Core\Migrator::placements_ready() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'schema' ) );
		}
		$tree_lock = array() !== array_intersect_key( $patch, array_flip( array( 'levels', 'types', 'types_next', 'template', 'multi_unit', 'multi_org' ) ) ) && ! Transaction::in_transaction();
		return Transaction::run(
			function () use ( $org_id, $patch, $actor, $levels, $tree_lock, $keep_translations ): Org {
			if ( $tree_lock ) {
					Lock::exclusive( Lock::ORG_TREE . $org_id );
				}
				$old = $this->locked( $org_id );
				$this->check_mode_patch( $org_id, $old->settings, $patch, $actor );
				$settings = $old->settings->with( $patch );
				$settings = self::regf_depths_removed( $old->settings, $settings, $patch );
				if ( $settings->to_json() === $old->settings->to_json() ) {
					return $old;
				}
				$this->check_types( $org_id, $old->settings, $settings, $actor );
				$this->check_multi_unit( $org_id, $old->settings, $settings, $actor );
				$this->check_multi_org( $org_id, $old->settings, $settings, $actor );
				if ( $levels && $settings->max_depth() < $old->settings->max_depth() ) {
					$deepest = (int) Db::value( 'SELECT COALESCE(MAX(depth), 0) FROM %i WHERE org_id = %d AND state = %d', Db::table( 'org_units' ), $org_id, OrgUnit::ACTIVE );
					if ( $deepest > $settings->max_depth() ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'depth' ) );
					}
				}
				if ( $levels ) {
					Levels::assert_levels_fit( $org_id, $old->settings, $settings );
				}
				Db::query( 'UPDATE %i SET settings = %s, updated_at = %s WHERE id = %d', Db::table( 'orgs' ), $settings->to_json(), Transaction::now(), $org_id );
				( new EventWriter() )->record( new Event( Verb::ORG_UPDATED, $actor, 0, 0, 0, $org_id ) );
				$this->after_write( $org_id, $old, $keep_translations );
				if ( array_key_exists( 'registration', $patch ) && ! MemberService::unique_fields_seen() ) {
					foreach ( \RoosterLMS\Orgs\Registration\FieldSet::for_settings( $settings )->fields() as $def ) {
						if ( $def->unique && \RoosterLMS\Orgs\Registration\FieldDef::OFF !== $def->mode ) {
							MemberService::note_unique_fields();
							break;
						}
					}
				}
				return $this->locked( $org_id );
			}
		);
	}

	public function may_switch_multi_org( int $org_id, Actor $actor, bool $on ): bool {
		if ( $actor->is_site_admin() ) {
			return true;
		}
		if ( ! $on ) {
			return false;
		}
		if ( $actor->is_trusted() ) {
			return true;
		}
		if ( $actor->user_id <= 0 ) {
			return false;
		}
		$ids = OrgScope::for_user( $actor->user_id )->org_ids( MemberRole::MANAGER->value );
		return in_array( $org_id, $ids, true ) && count( $ids ) >= 2;
	}

	private ?string $c1_write = null;

	public function tree_write( int $org_id, callable $write ): mixed {
		return Transaction::run(
			static function () use ( $org_id, $write ): mixed {
				Lock::exclusive( Lock::ORG_TREE . $org_id );
				return $write();
			}
		);
	}

	public function convert_to_types( int $org_id, Actor $actor ): Org {
		Authorize::org_write( $actor, $org_id );
		return Transaction::run(
			function () use ( $org_id, $actor ): Org {
			Lock::exclusive( Lock::ORG_TREE . $org_id );
				$old = $this->locked( $org_id );
				if ( $old->settings->type_mode() ) {
					return $old;
				}
				$default = Levels::default_labels_in( \RoosterLMS\I18n\Names::default_language() );
				$types   = array();
				$taken   = array();
				foreach ( $old->settings->types() as $type ) {
					$row = $type->to_array();
					if ( $type->default_labels && isset( $default[ $type->id ] ) ) {
						$row['singular'] = $default[ $type->id ][0];
						$row['plural']   = $default[ $type->id ][1];
					}
					$row['key']           = UnitTypes::key_for( (string) $row['singular'], $type->id, $taken );
					$taken[ $row['key'] ] = true;
					$types[]              = $row;
				}
				if ( null === UnitTypes::parse_list( $types ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'types' ) );
				}
				Db::query( 'UPDATE %i SET type_id = depth WHERE org_id = %d AND depth > 0', Db::table( 'org_units' ), $org_id );
				return $this->c1_write(
					'convert',
					fn(): Org => $this->update_settings(
						$org_id,
						array(
							'types'  => $types,
							'levels' => null,
						) + self::regf_remap( $old->settings, array_combine( array_column( $types, 'id' ), array_column( $types, 'id' ) ), true ),
						$actor
					)
				);
			}
		);
	}

	public function convert_to_levels( int $org_id, Actor $actor ): Org {
		Authorize::org_write( $actor, $org_id );
		return Transaction::run(
			function () use ( $org_id, $actor ): Org {
			Lock::exclusive( Lock::ORG_TREE . $org_id );
				$old = $this->locked( $org_id );
				if ( ! $old->settings->type_mode() ) {
					return $old;
				}
				$types = $old->settings->types();
				$n     = count( $types );
				$chain = $n >= 1 && $n <= OrgUnitService::MAX_DEPTH;
				foreach ( $types as $type ) {
					$want  = $type->id < $n ? array( $type->id + 1 ) : array();
					$chain = $chain && $type->id >= 1 && $type->id <= $n && ( $type->top ? 1 === $type->id : 1 !== $type->id ) && $want === $type->children;
				}
				$off = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND state = %d AND depth > 0 AND type_id <> depth FOR UPDATE', Db::table( 'org_units' ), $org_id, OrgUnit::ACTIVE );
				if ( ! $chain || $off > 0 ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason' => 'chain',
							'count'  => $off,
						)
					);
				}
				usort( $types, static fn( UnitType $a, UnitType $b ): int => $a->id <=> $b->id );
				$levels = array( Level::defaults()[0]->to_array() );
				foreach ( $types as $type ) {
					$levels[] = array(
						'depth'    => $type->id,
						'singular' => $type->singular,
						'plural'   => $type->plural,
						'icon'     => $type->icon,
						'flags'    => $type->flags,
					);
				}
				$org = $this->c1_write(
					'back',
					fn(): Org => $this->update_settings(
						$org_id,
						array(
							'levels' => $levels,
							'types'  => null,
						) + self::regf_remap( $old->settings, array_combine( array_map( static fn( UnitType $t ): int => $t->id, $types ), array_map( static fn( UnitType $t ): int => $t->id, $types ) ), false ),
						$actor
					)
				);
				Db::query( 'UPDATE %i SET type_id = 0 WHERE org_id = %d', Db::table( 'org_units' ), $org_id );
				return $org;
			}
		);
	}

	public function template_write( callable $work ): mixed {
		return $this->c1_write( 'template', $work );
	}

	private function c1_write( string $mark, callable $work ): mixed {
		$before         = $this->c1_write;
		$this->c1_write = $mark;
		try {
			return $work();
		} finally {
			$this->c1_write = $before;
		}
	}

	private function check_mode_patch( int $org_id, OrgSettings $old, array $patch, Actor $actor ): void {
		unset( $org_id, $actor );
		$types = array_key_exists( 'types', $patch );
		if ( $old->type_mode() ) {
			if ( ( array_key_exists( 'levels', $patch ) || ( $types && null === $patch['types'] ) ) && 'back' !== $this->c1_write ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type_mode' ) );
			}
		} elseif ( $types && null !== $patch['types'] && ! in_array( $this->c1_write, array( 'convert', 'template' ), true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type_mode' ) );
		}
		if ( $types && null !== $patch['types'] && null === UnitTypes::parse_list( $patch['types'] ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'types' ) );
		}
	}

	private function check_types( int $org_id, OrgSettings $old, OrgSettings $new, Actor $actor ): void { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.newFound -- the contract's signature (HC11-PLAN §13.2).
		unset( $actor );
		if ( ! $new->type_mode() ) {
			return;
		}
		if ( $old->type_mode() ) {
			foreach ( $new->types() as $type ) {
				if ( null === $old->type( $type->id ) && $type->id < $old->types_next ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'types' ) );
				}
			}
		}
		UnitTypes::assert_types_fit( $org_id, $old, $new );
	}

	private static function carried( int $org_id, OrgSettings $was, OrgSettings $now, array $before ): array {
		if ( $was->type_mode() === $now->type_mode() ) {
			return array();
		}
		$out     = array();
		$strings = Services::strings();
		foreach ( \RoosterLMS\I18n\Names::other_languages() as $lang ) {
			if ( $now->type_mode() ) {
				$found = $strings->translate_fields( TextObject::ORG, $org_id, array_intersect_key( $before, array_flip( array_keys( $was->level_texts() ) ) ), $lang );
				foreach ( $was->levels() as $level ) {
					if ( $level->depth < 1 ) {
						continue;
					}
					foreach ( array( 'singular', 'plural' ) as $i => $form ) {
						$from = 'level_' . $level->depth . '_' . $form;
						$text = $level->default_labels ? (string) ( Levels::default_labels_in( $lang )[ $level->depth ][ $i ] ?? '' ) : (string) ( $found[ $from ] ?? '' );
						if ( '' !== $text && ( $before[ $from ] ?? '' ) !== $text ) {
							$out[ 'type_' . $level->depth . '_' . $form ][ $lang ] = $text;
						}
					}
				}
				continue;
			}
			$fields = array();
			foreach ( $before as $field => $text ) {
				if ( str_starts_with( (string) $field, 'type_' ) ) {
					$fields[ $field ] = $text;
				}
			}
			$found = array() === $fields ? array() : $strings->translate_fields( TextObject::ORG, $org_id, $fields, $lang );
			foreach ( $fields as $field => $text ) {
				if ( '' !== (string) ( $found[ $field ] ?? '' ) && $found[ $field ] !== $text ) {
					$out[ 'level_' . substr( (string) $field, 5 ) ][ $lang ] = (string) $found[ $field ];
				}
			}
		}
		return $out;
	}

	private static function regf_remap( OrgSettings $old, array $map, bool $to_types ): array {
		if ( ! OrgSettings::regf_ready() ) {
			return array();
		}
		$out = array( 'types_epoch' => $old->types_epoch + 1 );
		if ( null !== $old->registration ) {
			$set                 = FieldSet::for_settings( $old )->remap_levels( $map, $to_types );
			$out['registration'] = $set->with( $set->entries, $set->rev + 1 )->to_array();
		}
		return $out;
	}

	private static function regf_depths_removed( OrgSettings $old, OrgSettings $now, array $patch ): OrgSettings {
		if ( ! array_key_exists( 'levels', $patch ) || array_key_exists( 'registration', $patch ) || $old->type_mode() || $now->type_mode() || $now->max_depth() >= $old->max_depth() ) {
			return $now;
		}
		$keep = array();
		foreach ( $now->types() as $type ) {
			$keep[ $type->id ] = $type->id;
		}
		return $now->with( self::regf_remap( $old, $keep, false ) );
	}

	private function check_multi_unit( int $org_id, OrgSettings $old, OrgSettings $new, Actor $actor ): void { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.newFound -- the contract's signature (HC11-PLAN §13.2).
		unset( $actor );
		if ( $new->multi_unit || ! $old->multi_unit ) {
			return;
		}
		$repo = Services::placement_repo();
		if ( $repo->has_extras_locked( $org_id ) ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason' => 'multi_unit_in_use',
					'count'  => $repo->extras_count( $org_id ),
				)
			);
		}
	}

	private function check_multi_org( int $org_id, OrgSettings $old, OrgSettings $new, Actor $actor ): void { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.newFound -- the contract's signature (HC11-PLAN §13.2).
		if ( $new->multi_org === $old->multi_org ) {
			return;
		}
		if ( ! $this->may_switch_multi_org( $org_id, $actor, $new->multi_org ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( $new->multi_org ) {
			self::mark_multi_org_used();
			return;
		}
		$repo = Services::member_repo();
		if ( $repo->shared_member_locked( $org_id ) ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason' => 'multi_org_in_use',
					'count'  => $repo->shared_member_count( $org_id ),
				)
			);
		}
	}

	public static function multi_org_used(): bool {
		$all = wp_load_alloptions();
		return ! empty( $all[ self::MULTI_ORG_OPTION ] );
	}

	public static function mark_multi_org_used(): void {
		if ( ! self::multi_org_used() ) {
			update_option( self::MULTI_ORG_OPTION, 1, true );
		}
	}

	public function set_branding( int $org_id, ?int $logo_id, string $color, string $footer, string $sender_name, Actor $actor ): Org {
		Authorize::org_write( $actor, $org_id );
		if ( null !== $logo_id && ( $logo_id <= 0 || 'attachment' !== get_post_type( $logo_id ) || ! wp_attachment_is_image( $logo_id ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'logo' ) );
		}
		$color = self::color( $color );
		if ( null === $color ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'color' ) );
		}
		return Transaction::run(
			function () use ( $org_id, $logo_id, $color, $footer, $sender_name, $actor ): Org {
			$old      = $this->locked( $org_id );
				$settings = $old->settings->with(
					array(
						'email_footer' => $footer,
						'sender_name'  => $sender_name,
					)
				);
				if ( $old->logo_id === $logo_id && $old->brand_color === $color && $settings->to_json() === $old->settings->to_json() ) {
					return $old;
				}
				$now = Transaction::now();
				if ( null === $logo_id ) {
					Db::query( 'UPDATE %i SET logo_id = NULL, brand_color = %s, settings = %s, updated_at = %s WHERE id = %d', Db::table( 'orgs' ), $color, $settings->to_json(), $now, $org_id );
				} else {
					Db::query( 'UPDATE %i SET logo_id = %d, brand_color = %s, settings = %s, updated_at = %s WHERE id = %d', Db::table( 'orgs' ), $logo_id, $color, $settings->to_json(), $now, $org_id );
				}
				( new EventWriter() )->record( new Event( Verb::ORG_UPDATED, $actor, 0, 0, 0, $org_id ) );
				$this->after_write( $org_id, $old );
				return $this->locked( $org_id );
			}
		);
	}

	public function set_translations( int $org_id, string $lang, array $values, Actor $actor ): Org {
		Authorize::org_write( $actor, $org_id );
		$lang      = Language::normalize( $lang );
		$languages = array_map( static fn( $code ): string => Language::normalize( (string) $code ), Providers::current()->languages() );
		if ( '' === $lang || OrgBranding::default_language() === $lang || ! in_array( $lang, $languages, true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'lang' ) );
		}
		$values = array_intersect_key( $values, array_flip( array_merge( array( 'name', OrgKind::FIELD ), OrgBranding::FIELDS ) ) );
		foreach ( $values as $field => $value ) {
			$values[ $field ] = OrgKind::FIELD === $field ? OrgKind::clean( $value ) : ( is_scalar( $value ) ? trim( (string) $value ) : '' );
		}
		$org = Services::org_repo()->get( $org_id );
		if ( null !== $org ) {
			$fill = array();
			foreach ( OrgBranding::default_texts( $org ) + array( OrgKind::FIELD => $org->settings->kind ) as $field => $default ) {
				if ( '' === trim( $default ) && '' !== ( $values[ $field ] ?? '' ) ) {
					$fill[ $field ] = $values[ $field ];
				}
			}
			if ( array() !== $fill ) {
				$org = $this->update_settings( $org_id, $fill, $actor );
			}
			foreach ( array( 'name' => $org->name ) + OrgBranding::default_texts( $org ) + array( OrgKind::FIELD => $org->settings->kind ) as $field => $default ) {
				if ( array_key_exists( $field, $values ) ) {
					if ( isset( $fill[ $field ] ) ) {
						Services::strings()->created_in( TextObject::ORG, $org_id, $default, $lang, $actor, $field );
					} else {
						Services::strings()->save_translation( TextObject::ORG, $org_id, $default, $lang, $values[ $field ], $actor, $field );
					}
					unset( $values[ $field ] );
				}
			}
		}
		if ( array() === $values ) {
			return $org ?? $this->locked( $org_id );
		}
		if ( array_key_exists( 'logo_id', $values ) ) {
			$logo = (int) $values['logo_id'];
			if ( $logo < 0 || ( $logo > 0 && ( 'attachment' !== get_post_type( $logo ) || ! wp_attachment_is_image( $logo ) ) ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'logo' ) );
			}
			$values['logo_id'] = $logo > 0 ? (string) $logo : '';
		}
		return Transaction::run(
			function () use ( $org_id, $lang, $values, $actor ): Org {
				$old     = $this->locked( $org_id );
				$strings = Services::strings();
				$strings->forget();
				$stored  = $strings->get_fields( TextObject::ORG, $org_id, array_keys( $values ), $lang );
				$changed = false;
				foreach ( $values as $field => $value ) {
					if ( ( $stored[ $field ] ?? '' ) !== $value ) {
						$strings->set( TextObject::ORG, $org_id, $field, $lang, $value, $actor );
						$changed = true;
					}
				}
				if ( ! $changed ) {
					return $old;
				}
				( new EventWriter() )->record( new Event( Verb::ORG_UPDATED, $actor, 0, 0, 0, $org_id ) );
				$this->after_write( $org_id, $old );
				return $old;
			}
		);
	}

	public function set_details( int $org_id, ?int $seat_limit, string $timezone, string $lang, Actor $actor ): Org {
		Authorize::site_admin( $actor );
		if ( null !== $seat_limit && $seat_limit < 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'seats' ) );
		}
		$timezone = trim( $timezone );
		if ( '' !== $timezone && ! in_array( $timezone, timezone_identifiers_list(), true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'timezone' ) );
		}
		$normal = \RoosterLMS\I18n\Language::normalize( $lang );
		if ( '' !== trim( $lang ) && '' === $normal ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'lang' ) );
		}
		return Transaction::run(
			function () use ( $org_id, $seat_limit, $timezone, $normal, $actor ): Org {
			$old = $this->locked( $org_id );
				if ( $old->seat_limit === $seat_limit && $old->timezone === $timezone && $old->lang === $normal ) {
					return $old;
				}
				$now = Transaction::now();
				if ( null === $seat_limit ) {
					Db::query( 'UPDATE %i SET seat_limit = NULL, timezone = %s, lang = %s, updated_at = %s WHERE id = %d', Db::table( 'orgs' ), $timezone, $normal, $now, $org_id );
				} else {
					Db::query( 'UPDATE %i SET seat_limit = %d, timezone = %s, lang = %s, updated_at = %s WHERE id = %d', Db::table( 'orgs' ), $seat_limit, $timezone, $normal, $now, $org_id );
				}
				( new EventWriter() )->record( new Event( Verb::ORG_UPDATED, $actor, 0, 0, 0, $org_id ) );
				$this->after_write( $org_id, $old );
				return $this->locked( $org_id );
			}
		);
	}

	public function create_with_id( int $id, string $name, string $slug, Actor $actor, ?string $template = null ): Org {
		if ( ! $actor->is_import() ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( $id <= 0 ) {
			DomainError::raise( ErrorCode::INVALID );
		}
		$template            = Templates::creation_key( $template );
		list( $name, $slug ) = self::clean( $name, $slug );
		return Transaction::run(
			function () use ( $id, $name, $slug, $actor, $template ): Org {
			if ( null !== Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'orgs' ), $id ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'id_taken' ) );
				}
				$slug = self::available_slug( $slug, true, 0 );
				$now  = Transaction::now();
				Db::query(

						'INSERT INTO %i (id, parent_id, slug, name, status, created_by, created_at, updated_at) VALUES (%d, 0, %s, %s, %d, 0, %s, %s)',
						Db::table( 'orgs' ),
						$id,
						$slug,
						$name,
						OrgStatus::ACTIVE->value,
						$now,
						$now

				);
				Services::org_units()->create_root_in_tx( $id );
				UnitStats::created( $id );
				$settings = self::creation_settings( new OrgSettings(), $template );
				if ( $settings->to_json() !== ( new OrgSettings() )->to_json() ) {
					Db::query( 'UPDATE %i SET settings = %s WHERE id = %d', Db::table( 'orgs' ), $settings->to_json(), $id );
				}
				( new EventWriter() )->record( new Event( Verb::ORG_CREATED, $actor, 0, 0, 0, $id, 0, null, $actor->ref_id ) );
				$this->after_write( $id );
				return Templates::creation_apply( $id, $template, $actor ) ?? new Org( $id, 0, $slug, $name, OrgStatus::ACTIVE, $now, $now, null, settings: $settings );
			}
		);
	}

	public function branding_for_user( int $user_id ): ?OrgBranding {
		if ( array_key_exists( $user_id, $this->branding ) ) {
			return $this->branding[ $user_id ];
		}
		$membership = $user_id > 0 ? $this->home_membership( $user_id ) : null;
		$org        = null === $membership ? null : Services::org_repo()->get( $membership->org_id );

		$this->branding[ $user_id ] = null === $org ? null : OrgBranding::of( $org, Services::notifier()->language_of( $user_id, $org->id ), $user_id );
		return $this->branding[ $user_id ];
	}

	public function home_membership( int $user_id ): ?Membership {
		return $user_id > 0 ? Services::member_repo()->current_for_user( $user_id ) : null;
	}

	public static function color( string $color ): ?string {
		$color = strtolower( trim( $color ) );
		if ( '' === $color ) {
			return '';
		}
		if ( 1 === preg_match( '/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $color, $m ) ) {
			return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
		}
		return 1 === preg_match( '/^#[0-9a-f]{6}$/', $color ) ? $color : null;
	}

	public function for_update( int $org_id ): Org {
		return $this->locked( $org_id );
	}

	private function locked( int $org_id ): Org {
		$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'orgs' ), $org_id );
		if ( null === $row || OrgStatus::DELETED->value === (int) $row['status'] ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return Org::from_row( $row );
	}

	private function after_write( int $org_id, ?Org $old = null, bool $keep_levels = true ): void {
		do_action( 'rooster_lms_org_changed', $org_id );
		$this->branding = array();
		Services::org_repo()->forget( $org_id );
		Levels::forget();
		OrgUnitRepository::bump( $org_id );
		$before = null === $old ? array() : array( 'name' => $old->name ) + OrgBranding::default_texts( $old ) + $old->settings->level_texts() + $old->settings->type_texts() + $old->settings->kind_texts();
		$was    = $old?->settings;
		Transaction::after_commit(
			static function () use ( $org_id, $before, $keep_levels, $was ): void {
				$org = Services::org_repo()->get( $org_id );
				if ( null === $org ) {
					return;
				}
				$now   = array( 'name' => $org->name ) + OrgBranding::default_texts( $org ) + $org->settings->level_texts() + $org->settings->type_texts() + $org->settings->kind_texts();
				$carry = null === $was ? array() : self::carried( $org_id, $was, $org->settings, $before );
				foreach ( $now as $field => $text ) {
					$previous = (string) ( $before[ $field ] ?? '' );
					$replaced = str_starts_with( (string) $field, 'level_' ) || str_starts_with( (string) $field, 'type_' ) || OrgKind::FIELD === $field;
					if ( ! $keep_levels && $replaced && '' !== $previous && $previous !== $text ) {
						Services::strings()->replace( TextObject::ORG, $org_id, $text, (string) $field );
					} else {
						Services::strings()->register( TextObject::ORG, $org_id, $text, (string) $field, $previous );
					}
				}
				foreach ( $carry as $field => $texts ) {
					foreach ( isset( $now[ $field ] ) ? $texts : array() as $lang => $text ) {
						Services::strings()->import_translation( TextObject::ORG, $org_id, $now[ $field ], (string) $lang, $text, false, (string) $field );
					}
				}
				$gone = array();
				foreach ( array_keys( $before ) as $field ) {
					foreach ( array( 'level_', 'type_', 'unit_word_', 'cohort_word_', 'manager_word_', 'top_word_' ) as $prefix ) {
						if ( str_starts_with( (string) $field, $prefix ) && ! isset( $now[ $field ] ) ) {
							$gone[] = (string) $field;
						}
					}
					if ( OrgKind::FIELD === $field && ! isset( $now[ $field ] ) ) {
						$gone[] = OrgKind::FIELD;
					}
				}
				if ( array() !== $gone ) {
					Services::strings()->unregister_fields( TextObject::ORG, $org_id, $gone );
				}
			}
		);
		Services::member_repo()->forget_org( $org_id );
		Services::visibility()->forget();
		Services::visibility()->bump( true );
		Transaction::after_commit(
			static function (): void {
				OrgScope::forget();
			}
		);
	}

	private static function valid_external_id( string $external_id ): string {
		$clean = self::external_id( $external_id );
		if ( null === $clean ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'external_id' ) );
		}
		return $clean;
	}

	private static function check_external_id( string $external_id, int $own_id ): void {
		if ( '' === $external_id ) {
			return;
		}
		$holder = (int) Db::value( 'SELECT id FROM %i WHERE external_id = %s FOR UPDATE', Db::table( 'orgs' ), $external_id );
		if ( $holder > 0 && $holder !== $own_id ) {
			DomainError::raise( ErrorCode::EXTERNAL_ID_TAKEN, array( 'org_id' => $holder ) );
		}
	}

	private static function raise_duplicate( string $external_id ): never {
		$holder = Services::org_repo()->find_by_external_id( $external_id );
		if ( null !== $holder ) {
			DomainError::raise( ErrorCode::EXTERNAL_ID_TAKEN, array( 'org_id' => $holder->id ) );
		}
		DomainError::raise( ErrorCode::SLUG_TAKEN );
	}

	private static function clean( string $name, string $slug ): array {
		$name = mb_substr( trim( sanitize_text_field( $name ) ), 0, 190 );
		$auto = '' === trim( $slug );
		$slug = self::slug( $auto ? $name : $slug );
		if ( '' === $name || '' === $slug ) {
			DomainError::raise( ErrorCode::INVALID );
		}
		return array( $name, $slug, $auto );
	}

	public static function slug( string $source, int $max = 100 ): string {
		$slug = sanitize_title( $source );
		if ( strlen( $slug ) <= $max ) {
			return $slug;
		}
		$out = '';
		foreach ( mb_str_split( rawurldecode( $slug ), 1, 'UTF-8' ) as $char ) {
			$piece = strlen( $char ) > 1 ? strtolower( rawurlencode( $char ) ) : $char;
			if ( strlen( $out ) + strlen( $piece ) > $max ) {
				break;
			}
			$out .= $piece;
		}
		return trim( $out, '-' );
	}

	private static function available_slug( string $slug, bool $auto, int $own_id ): string {
		$candidate = $slug;
		for ( $n = 2; $n <= 100; $n++ ) {
			$holder = Db::value( 'SELECT id FROM %i WHERE slug = %s FOR UPDATE', Db::table( 'orgs' ), $candidate );
			if ( null === $holder || (int) $holder === $own_id ) {
				return $candidate;
			}
			if ( ! $auto ) {
				break;
			}
			$suffix    = '-' . $n;
			$candidate = self::slug( rawurldecode( $slug ), 100 - strlen( $suffix ) ) . $suffix;
		}
		DomainError::raise( ErrorCode::SLUG_TAKEN );
	}
}
