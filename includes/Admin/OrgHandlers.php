<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Blocks\PortalTabs;
use RoosterLMS\Blocks\Render\OrgRegistrationFields;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\ChangeResult;
use RoosterLMS\Enrolment\GrantOutcome;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\Levels;
use RoosterLMS\Orgs\MemberOutcome;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\FieldStore;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\OrgUnitService;
use RoosterLMS\Orgs\TemplateMapping;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\Rest\LevelsController;

defined( 'ABSPATH' ) || exit;

final class OrgHandlers {

	public const ACTIONS = array(
		'rooster_lms_org_save'              => 'save_org',
		'rooster_lms_member_add'            => 'add_member',
		'rooster_lms_member_roles'          => 'set_roles',
		'rooster_lms_member_remove'         => 'remove_member',
		'rooster_lms_catalogue_add'         => 'add_to_catalogue',
		'rooster_lms_catalogue_remove'      => 'remove_from_catalogue',
		'rooster_lms_grant_add'             => 'grant',
		'rooster_lms_grant_revoke'          => 'revoke',
		'rooster_lms_org_branding'          => 'save_branding',
		'rooster_lms_org_signatures'        => 'save_signatures',
		'rooster_lms_location_add'          => 'add_unit',
		'rooster_lms_locations_save'        => 'save_units',
		'rooster_lms_location_archive'      => 'archive_unit',
		'rooster_lms_org_job_roles'         => 'save_job_roles',
		'rooster_lms_org_registration'      => 'save_registration',
		'rooster_lms_programme_activate'    => 'activate_programme',
		'rooster_lms_template_instance_add' => 'add_instance',
		'rooster_lms_template_resync'       => 'resync_instance',
		'rooster_lms_org_settings'          => 'save_settings',
		'rooster_lms_catalogue_category'    => 'add_category',
		'rooster_lms_org_tab_save'          => 'save_extension_tab',
		'rooster_lms_unit_add'              => 'add_unit',
		'rooster_lms_unit_save'             => 'save_units',
		'rooster_lms_unit_archive'          => 'archive_unit',
		'rooster_lms_unit_move'             => 'move_unit',
		'rooster_lms_unit_pool'             => 'set_pool',
		'rooster_lms_levels_save'           => 'save_levels',
		'rooster_lms_role_assign'           => 'assign_role',
		'rooster_lms_role_revoke'           => 'revoke_role',
		'rooster_lms_member_units'          => 'set_placements',
		'rooster_lms_structure_settings'    => 'save_structure_settings',
		'rooster_lms_unit_type_save'        => 'save_unit_type',
		'rooster_lms_types_save'            => 'save_types',
	);

	private const PLACEMENT_REASONS = array(
		'unit'              => 'placement_unit',
		'duplicate'         => 'placement_unit',
		'max_units'         => 'placement_max',
		'unit_seats'        => 'placement_seats',
		'multi_unit'        => 'placement_off',
		'multi_unit_in_use' => 'multi_unit_in_use',
		'multi_org_in_use'  => 'multi_org_in_use',
		'not_available'     => 'switch_not_available',
	);

	private const LEGACY_KEYS = array(
		'rooster_lms_location_add'     => 'location_added',
		'rooster_lms_locations_save'   => 'location_saved',
		'rooster_lms_location_archive' => 'location_archived',
	);

	private const UNIT_REASONS = array(
		'has_children' => 'unit_has_children',
		'depth'        => 'unit_too_deep',
		'cycle'        => 'unit_cycle',
		'level'        => 'unit_pool_refused',
		'levels'       => 'levels_invalid',
		'level_flags'  => 'levels_in_use',
		'pool'         => 'unit_pool_nested',
		'unit_seats'   => 'unit_pool_full',
	) + self::TYPE_REASONS;

	private const TYPE_REASONS = array(
		'type'          => 'unit_type_invalid',
		'type_children' => 'unit_type_children',
		'type_flags'    => 'types_flags_in_use',
		'type_rule'     => 'types_rule_in_use',
		'type_in_use'   => 'types_in_use',
		'map'           => 'template_map_invalid',
		'type_mode'     => 'types_mode',
		'types'         => 'types_invalid',
		'chain'         => 'types_not_chain',
		'sections'      => 'template_sections_invalid',
		'word'          => 'types_word_invalid',
	);

	private static function reasons_in( array $reasons, int $org_id ): array {
		return Notices::in_mode( $reasons, (bool) Services::org_repo()->get( $org_id )?->settings->type_mode() );
	}

	private const ROLE_REASONS = array(
		'level' => 'role_level_refused',
		'dates' => 'role_dates_invalid',
		'roles' => 'role_roles_missing',
	);

	public static function nonce_action( string $action ): string {
		return $action;
	}

	public static function hidden_fields( string $action, int $org_id, string $tab = 'details' ): string {
		$html  = '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		$html .= '<input type="hidden" name="org" value="' . esc_attr( (string) $org_id ) . '" />';
		$html .= '<input type="hidden" name="tab" value="' . esc_attr( $tab ) . '" />';
		$paged = Request::paged();
		if ( $paged > 1 ) {
			$html .= '<input type="hidden" name="paged" value="' . esc_attr( (string) $paged ) . '" />';
		}
		$search = Request::search();
		if ( '' !== $search ) {
			$html .= '<input type="hidden" name="s" value="' . esc_attr( $search ) . '" />';
		}
		$html .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::nonce_action( $action ) ) ) . '" />';
		return $html . NameFields::hidden();
	}

	public static function link_url( string $action, int $org_id, string $tab, array $args = array() ): string {
		$query = array(
			'action' => $action,
			'org'    => $org_id,
			'tab'    => $tab,
		);
		$paged = Request::paged();
		if ( $paged > 1 ) {
			$query['paged'] = $paged;
		}
		$search = Request::search();
		if ( '' !== $search ) {
			$query['s'] = $search;
		}
		$query                         += $args;
		$query['_wpnonce']              = wp_create_nonce( self::nonce_action( $action ) );
		$query[ NameFields::LANG_FIELD ] = NameFields::language();
		return add_query_arg( urlencode_deep( $query ), admin_url( 'admin-post.php' ) );
	}

	public function save_org(): void {
		$in     = $this->input( 'rooster_lms_org_save' );
		$actor  = $this->actor();
		$status = OrgStatus::tryFrom( $in['status'] ) ?? OrgStatus::ACTIVE;
		$org_id = $in['org'];
		$key    = 'org_saved';
		$template = Request::posted_key( 'structure_template' );
		$kind = Request::posted_has( 'kind' ) ? \RoosterLMS\Orgs\OrgKind::clean( Request::posted_text( 'kind' ) ) : null;
		$changes = $org_id > 0 && OrgStatus::ARCHIVED !== $status && ( $in['status'] > 0 || '' === NameFields::posted_language() );
		if ( $changes && ! Request::posted_flag( 'confirm_partial_restore' ) && null !== \RoosterLMS\Orgs\OrgDeletion::partly_deleted( $org_id ) ) {
			$this->redirect(
				array(
					'action' => 'edit',
					'org'    => $org_id,
					'tab'    => 'details',
				),
				'org_partly_deleted'
			);
			return;
		}
		try {
			$org_id = (int) Transaction::run(
				static function () use ( $in, $actor, $status, $template, $kind ): int {
					$orgs = Services::orgs();
					$lang = NameFields::posted_language();
					if ( $in['org'] > 0 && '' !== $lang ) {
						$orgs->set_translations( $in['org'], $lang, array( 'name' => $in['name'] ) + ( null === $kind ? array() : array( \RoosterLMS\Orgs\OrgKind::FIELD => $kind ) ), $actor );
						$current = Services::org_repo()->get( $in['org'] );
						if ( null !== $current && '' !== $in['slug'] ) {
							$orgs->update( $in['org'], $current->name, $in['slug'], $actor );
						}
						if ( $in['status'] > 0 ) {
							$orgs->set_status( $in['org'], $status, $actor );
						}
						if ( null !== $in['external_id'] ) {
							$orgs->set_external_id( $in['org'], $in['external_id'], $actor );
						}
						return $in['org'];
					}
					if ( $in['org'] > 0 ) {
						$org = $orgs->update( $in['org'], $in['name'], $in['slug'], $actor );
					} else {
						$org = $orgs->create( $in['name'], $in['slug'], $actor, '', 0, '', isset( Levels::templates()[ $template ] ) ? $template : null );
						NameFields::created( TextObject::ORG, $org->id, $org->name );
					}
					if ( null !== $kind && $kind !== $org->settings->kind ) {
						$org = $orgs->update_settings( $org->id, array( \RoosterLMS\Orgs\OrgKind::FIELD => $kind ), $actor );
						if ( $in['org'] <= 0 ) {
							NameFields::created( TextObject::ORG, $org->id, $kind, \RoosterLMS\Orgs\OrgKind::FIELD );
						}
					}
					$orgs->set_status( $org->id, $status, $actor );
					if ( null !== $in['external_id'] ) {
						$orgs->set_external_id( $org->id, $in['external_id'], $actor );
					}
					return $org->id;
				}
			);
		} catch ( DomainError $e ) {
			$key = $e->error->value;
		} catch ( DbError $e ) {
			$key = ErrorCode::DB->value;
		}
		$args = $org_id > 0
			? array(
				'action' => 'edit',
				'org'    => $org_id,
				'tab'    => 'details',
			)
			: array( 'action' => 'new' );
		$this->redirect( $args, $key );
	}

	public function add_member(): void {
		$in   = $this->input( 'rooster_lms_member_add' );
		$user = self::find_user( $in['identifier'] );
		if ( null === $user ) {
			$this->redirect( $this->tab_args( $in ), 'user_not_found' );
			return;
		}
		$key = $this->attempt(
			static function () use ( $in, $user ): string {
				$result = Services::members()->add( $in['org'], $user->ID, $in['roles'], Actor::admin( get_current_user_id() ) );
				return match ( $result->outcome ) {
					MemberOutcome::ADDED, MemberOutcome::REJOINED => 'member_added',
					MemberOutcome::ROLES_CHANGED => 'member_saved',
					default => 'member_unchanged',
				};
			}
		);
		$this->redirect( $this->tab_args( $in ), $key );
	}

	public function set_roles(): void {
		$in  = $this->input( 'rooster_lms_member_roles' );
		$key = $this->attempt(
			static function () use ( $in ): string {
				$result = Services::members()->set_roles( $in['org'], $in['user'], $in['roles'], Actor::admin( get_current_user_id() ) );
				return MemberOutcome::UNCHANGED === $result->outcome ? 'member_unchanged' : 'member_saved';
			}
		);
		$this->redirect( $this->tab_args( $in ), $key );
	}

	public function remove_member(): void {
		$in  = $this->input( 'rooster_lms_member_remove' );
		$key = $this->attempt(
			static function () use ( $in ): string {
				$result = Services::members()->remove( $in['org'], $in['user'], Actor::admin( get_current_user_id() ) );
				return MemberOutcome::REMOVED === $result->outcome ? 'member_removed' : 'member_unchanged';
			}
		);
		$this->redirect( $this->tab_args( $in ), $key );
	}

	public function add_to_catalogue(): void {
		$in  = $this->input( 'rooster_lms_catalogue_add' );
		$key = array() === $in['courses'] ? ErrorCode::INVALID->value : $this->attempt(
			static function () use ( $in ): string {
				Services::catalogue()->add( $in['org'], $in['courses'], Actor::admin( get_current_user_id() ) );
				return 'catalogue_saved';
			}
		);
		$this->redirect( $this->tab_args( $in ), $key );
	}

	public function remove_from_catalogue(): void {
		$in  = $this->input( 'rooster_lms_catalogue_remove' );
		$key = array() === $in['courses'] ? ErrorCode::INVALID->value : $this->attempt(
			static function () use ( $in ): string {
				Services::catalogue()->remove( $in['org'], $in['courses'], Actor::admin( get_current_user_id() ) );
				return 'catalogue_saved';
			}
		);
		$this->redirect( $this->tab_args( $in ), $key );
	}

	public function grant(): void {
		$in  = $this->input( 'rooster_lms_grant_add' );
		$key = $this->attempt(
			static function () use ( $in ): string {
				$result = Services::grants()->grant( $in['org'], $in['user'], $in['course'], GrantSource::MANUAL, Actor::admin( get_current_user_id() ) );
				return $result->changed() ? 'grant_added' : 'grant_unchanged';
			}
		);
		$this->redirect( $this->tab_args( $in ), $key );
	}

	public function revoke(): void {
		$in  = $this->input( 'rooster_lms_grant_revoke' );
		$key = $this->attempt(
			static function () use ( $in ): string {
				$result = Services::grants()->revoke( $in['org'], $in['user'], $in['course'], null, Actor::admin( get_current_user_id() ) );
				return GrantOutcome::UNCHANGED === $result->outcome ? 'grant_unchanged' : 'grant_revoked';
			}
		);
		$this->redirect( $this->tab_args( $in ), $key );
	}

	public function save_branding(): void {
		$in      = $this->input( 'rooster_lms_org_branding' );
		$logo    = Request::posted_optional_int( 'logo_id' );
		$color   = Request::posted_text( 'color', 7 );
		$color   = '' === $color || str_starts_with( $color, '#' ) ? $color : '#' . $color;
		$footer  = Request::posted_textarea( 'email_footer', 2000 );
		$sender  = Request::posted_text( 'sender_name', 100 );
		$display = Request::posted_text( 'display_name', 190 );
		$i18n    = array();
		$shown   = array_map( 'strval', Request::posted_array( 'i18n_langs' ) );
		foreach ( JobRolesPage::other_languages() as $lang ) {
			if ( in_array( $lang, $shown, true ) ) {
				$suffix = '__' . sanitize_key( $lang );
				$i18n[ $lang ] = array( 'logo_id' => (int) Request::posted_optional_int( 'logo_id' . $suffix ) );
			}
		}
		$lang = NameFields::posted_language();
		if ( '' !== $lang ) {
			$this->redirect( $this->tab_args( $in ), $this->attempt( static fn(): string => self::save_branding_in( $in['org'], $lang, $logo, $display, $sender, $footer, $color ) ) );
			return;
		}
		$key = $this->attempt(
			static function () use ( $in, $logo, $color, $footer, $sender, $display, $i18n ): string {
				Transaction::run(
					static function () use ( $in, $logo, $color, $footer, $sender, $display, $i18n ): void {
						$actor = Actor::admin( get_current_user_id() );
						Services::orgs()->set_branding( $in['org'], null === $logo || 0 === $logo ? null : $logo, $color, $footer, $sender, $actor );
						Services::orgs()->update_settings( $in['org'], array( 'display_name' => $display ), $actor );
						foreach ( $i18n as $lang => $values ) {
							Services::orgs()->set_translations( $in['org'], $lang, $values, $actor );
						}
					}
				);
				return 'branding_saved';
			}
		);
		$this->redirect( $this->tab_args( $in ), $key );
	}

	private static function save_branding_in( int $org_id, string $lang, ?int $logo, string $display, string $sender, string $footer, string $color = '' ): string {
		Transaction::run(
			static function () use ( $org_id, $lang, $logo, $display, $sender, $footer, $color ): void {
				$org = Services::org_repo()->get( $org_id );
				if ( null === $org ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$posted = array(
					'display_name' => $display,
					'sender_name'  => $sender,
					'email_footer' => $footer,
				);
				$bases  = \RoosterLMS\Orgs\OrgBranding::default_texts( $org );
				$shown  = Services::strings()->translate_fields( TextObject::ORG, $org_id, $bases, $lang );
				$values = array( 'logo_id' => (int) $logo );
				foreach ( $bases as $field => $base ) {
					if ( $posted[ $field ] !== $shown[ $field ] ) {
						$values[ $field ] = $posted[ $field ];
					}
				}
				Services::orgs()->set_translations( $org_id, $lang, $values, Actor::admin( get_current_user_id() ) );
				if ( $color !== $org->brand_color ) {
					Services::orgs()->set_branding( $org_id, null !== $org->logo_id && $org->logo_id > 0 && wp_attachment_is_image( $org->logo_id ) ? $org->logo_id : null, $color, $bases['email_footer'], $bases['sender_name'], Actor::admin( get_current_user_id() ) );
				}
			}
		);
		return 'branding_saved';
	}

	public function save_signatures(): void {
		$in    = $this->input( OrgSignaturesCard::ACTION );
		$lang  = NameFields::posted_language();
		$slots = array();
		foreach ( \RoosterLMS\Orgs\OrgSignatures::SLOTS as $slot ) {
			$slots[ $slot ] = array(
				'image' => (int) Request::posted_optional_int( OrgSignaturesCard::image_field( $slot ) ),
				'name'  => Request::posted_text( \RoosterLMS\Orgs\OrgSignatures::field( $slot, 'name' ), \RoosterLMS\Orgs\OrgSignatures::MAX_LENGTH ),
				'role'  => Request::posted_text( \RoosterLMS\Orgs\OrgSignatures::field( $slot, 'role' ), \RoosterLMS\Orgs\OrgSignatures::MAX_LENGTH ),
			);
		}
		$key = $this->attempt(
			static function () use ( $in, $lang, $slots ): string {
				Transaction::run(
					static function () use ( $in, $lang, $slots ): void {
						$actor = Actor::admin( get_current_user_id() );
						foreach ( $slots as $slot => $values ) {
							if ( '' === $lang ) {
								\RoosterLMS\Orgs\OrgSignatures::set( $in['org'], $slot, $values['image'], $values['name'], $values['role'], $actor );
							} else {
								\RoosterLMS\Orgs\OrgSignatures::set_in( $in['org'], $slot, $lang, $values['image'], $values['name'], $values['role'], $actor );
							}
						}
					}
				);
				return 'signatures_saved';
			}
		);
		$this->redirect( $this->tab_args( $in ), $key );
	}

	public function add_unit(): void {
		$in      = $this->input( 'rooster_lms_unit_add', 'rooster_lms_location_add' );
		$parent  = Request::posted_int( 'parent' );
		$address = Request::posted_text( 'address', 255 );
		$seats   = Request::posted_optional_int( 'seat_limit' );
		$type    = Request::posted_int( 'type_id' );
		$result  = AdminPost::attempt(
			static function () use ( $in, $parent, $address, $seats, $type ): string {
				$parent_id = $parent > 0 ? $parent : (int) Services::org_unit_repo()->root( $in['org'] )?->id;
				if ( $parent_id <= 0 ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$unit = Services::org_units()->create( $in['org'], $parent_id, $in['name'], Actor::admin( get_current_user_id() ), $address, $seats, $type );
				NameFields::created( TextObject::LOCATION, $unit->id, $unit->name, 'name' );
				NameFields::created( TextObject::LOCATION, $unit->id, $unit->address, 'address' );
				return self::LEGACY_KEYS[ $in['action'] ] ?? 'unit_added';
			},
			self::reasons_in( self::UNIT_REASONS, $in['org'] )
		);
		$this->redirect( $this->tab_args( $in ), $result[0] );
	}

	public function save_units(): void {
		$in     = $this->input( 'rooster_lms_unit_save', 'rooster_lms_locations_save' );
		$names  = Request::posted_array( 'names' );
		$addrs  = Request::posted_array( 'addresses' );
		$order  = Request::posted_array( 'order' );
		$result = AdminPost::attempt(
			static function () use ( $in, $names, $addrs, $order ): string {
				$changed = (bool) Transaction::run( static fn(): bool => self::save_units_in( $in['org'], $names, $addrs, $order ) );
				return $changed ? ( self::LEGACY_KEYS[ $in['action'] ] ?? 'unit_saved' ) : 'nothing_changed';
			},
			self::reasons_in( self::UNIT_REASONS, $in['org'] )
		);
		$this->redirect( $this->tab_args( $in ), $result[0] );
	}

	private static function save_units_in( int $org_id, array $names, array $addrs, array $order ): bool {
		$actor = Actor::admin( get_current_user_id() );
		$repo  = Services::org_unit_repo();
		$repo->forget( $org_id );
		$units   = array_values( array_filter( $repo->for_org( $org_id ), static fn( OrgUnit $u ): bool => ! $u->is_root() ) );
		$lang    = NameFields::posted_language();
		$changed = false;
		if ( '' !== $lang && array() !== $units ) {
			$ids = array_map( static fn( OrgUnit $u ): int => $u->id, $units );
			Services::strings()->translate_many( TextObject::LOCATION, array_combine( $ids, array_map( static fn( OrgUnit $u ): string => $u->name, $units ) ), $lang, 'name' );
			Services::strings()->translate_many( TextObject::LOCATION, array_combine( $ids, array_map( static fn( OrgUnit $u ): string => $u->address, $units ) ), $lang, 'address' );
		}
		$groups = array();
		foreach ( $units as $unit ) {
			$posted  = isset( $names[ $unit->id ] ) && is_string( $names[ $unit->id ] ) ? mb_substr( trim( $names[ $unit->id ] ), 0, 190 ) : null;
			$address = isset( $addrs[ $unit->id ] ) && is_string( $addrs[ $unit->id ] ) ? mb_substr( trim( sanitize_text_field( $addrs[ $unit->id ] ) ), 0, 255 ) : null;
			if ( '' !== $lang ) {
				$changed = self::unit_translations( $unit, $posted, $address, $lang, $actor ) || $changed;
			} else {
				$name = null !== $posted && '' !== $posted ? $posted : $unit->name;
				if ( $name !== $unit->name || ( null !== $address && $address !== $unit->address ) ) {
					$id = $unit->id;
					OrgUnitService::within_outer( static fn() => Services::org_units()->rename( $id, $name, $actor, $address ) );
					$changed = true;
				}
			}
			$groups[ $unit->parent_id ][] = $unit->id;
		}
		foreach ( $groups as $parent_id => $ids ) {
			$rank = array();
			foreach ( $ids as $i => $id ) {
				$wanted      = isset( $order[ $id ] ) && is_scalar( $order[ $id ] ) ? absint( $order[ $id ] ) : 0;
				$rank[ $id ] = array( $wanted > 0 ? $wanted : PHP_INT_MAX, $i );
			}
			uasort( $rank, static fn( array $a, array $b ): int => $a <=> $b );
			if ( array_keys( $rank ) !== $ids ) {
				$sorted = array_keys( $rank );
				$parent = (int) $parent_id;
				OrgUnitService::within_outer( static fn() => Services::org_units()->reorder( $parent, $sorted, $actor ) );
				$changed = true;
			}
		}
		return $changed;
	}

	private static function unit_translations( OrgUnit $unit, ?string $name, ?string $address, string $lang, Actor $actor ): bool {
		$changed = false;
		foreach ( array(
			'name'    => array( $unit->name, $name ),
			'address' => array( $unit->address, $address ),
		) as $field => list( $base, $text ) ) {
			if ( null === $text ) {
				continue;
			}
			$text  = trim( sanitize_text_field( $text ) );
			$shown = Services::strings()->edit_value( TextObject::LOCATION, $unit->id, $base, $lang, $field );
			if ( $shown === $text ) {
				continue;
			}
			if ( 'address' === $field && '' === trim( $base ) ) {
				$id   = $unit->id;
				$kept = $unit->name;
				OrgUnitService::within_outer( static fn() => Services::org_units()->rename( $id, $kept, $actor, $text ) );
				Services::strings()->created_in( TextObject::LOCATION, $unit->id, $text, $lang, $actor, 'address' );
			} else {
				NameFields::save( TextObject::LOCATION, $unit->id, $base, $text, static function (): void {}, $field );
			}
			$changed = true;
		}
		return $changed;
	}

	public function archive_unit(): void {
		if ( Request::is_link() ) {
			RowHandlers::row(
				'rooster_lms_unit_archive',
				AdminModule::ORGS_CAP,
				static fn( int $id ): array => array( 'unit_archived', array( Services::org_units()->archive( $id, Actor::admin( get_current_user_id() ) ) ) ),
				static fn( int $id ): string => UnitActions::tab_of( $id ),
				self::UNIT_REASONS
			);
			return;
		}
		$in     = $this->input( 'rooster_lms_unit_archive', 'rooster_lms_location_archive' );
		$unit   = Request::posted_int( 'unit' );
		$unit   = $unit > 0 ? $unit : Request::posted_int( 'location' );
		$result = AdminPost::attempt(
			static function () use ( $in, $unit ): array {
				self::unit_of( $in['org'], $unit );
				$moved = Services::org_units()->archive( $unit, Actor::admin( get_current_user_id() ) );
				return array( self::LEGACY_KEYS[ $in['action'] ] ?? 'unit_archived', array( $moved ) );
			},
			self::reasons_in( self::UNIT_REASONS, $in['org'] )
		);
		$this->redirect( $this->tab_args( $in ), $result[0], $result[1] );
	}

	public function move_unit(): void {
		$in       = $this->input( 'rooster_lms_unit_move' );
		$unit     = Request::posted_int( 'unit' );
		$parent   = Request::posted_int( 'parent' );
		$position = Request::posted_int( 'position' );
		$result   = AdminPost::attempt(
			static function () use ( $in, $unit, $parent, $position ): string {
				$found  = self::unit_of( $in['org'], $unit );
				$target = $parent > 0 ? self::unit_of( $in['org'], $parent ) : Services::org_unit_repo()->root( $in['org'] );
				if ( null === $target ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$moved = Services::org_units()->move( $found->id, $target->id, $position, Actor::admin( get_current_user_id() ) );
				return $moved->parent_id === $found->parent_id && $moved->position === $found->position ? 'nothing_changed' : 'unit_moved';
			},
			self::reasons_in( self::UNIT_REASONS, $in['org'] )
		);
		$this->redirect( $this->unit_args( $in, $unit, $result[0] ), $result[0] );
	}

	public function set_pool(): void {
		$in     = $this->input( 'rooster_lms_unit_pool' );
		$unit   = Request::posted_int( 'unit' );
		$seats  = Request::posted_optional_int( 'seat_limit' );
		$result = AdminPost::attempt(
			static function () use ( $in, $unit, $seats ): string {
				$found = self::unit_of( $in['org'], $unit );
				if ( $found->seat_limit === $seats ) {
					return 'nothing_changed';
				}
				Services::org_units()->set_seat_limit( $found->id, $seats, Actor::admin( get_current_user_id() ) );
				return 'unit_pool_saved';
			},
			self::reasons_in( self::UNIT_REASONS, $in['org'] )
		);
		$this->redirect( $this->unit_args( $in, $unit, $result[0] ), $result[0] );
	}

	public function save_levels(): void {
		$in       = $this->input( 'rooster_lms_levels_save' );
		$template = Request::posted_key( 'template' );
		$raw      = Request::posted_array( 'levels' );
		$lang     = NameFields::posted_language();
		$map = self::template_map( $in['org'], $template );
		if ( false === $map ) {
			$this->redirect( $this->tab_args( $in ) + array( 'apply_template' => $template ), '' );
			return;
		}
		$refused = array();
		$result = AdminPost::attempt(
			static function () use ( $in, $template, $raw, $lang, $map, &$refused ): string {
				$actor = Actor::admin( get_current_user_id() );
				if ( '' !== $template ) {
					$before = Services::org_repo()->get( $in['org'] )?->settings->to_json();
					try {
						LevelsController::save_structure( $in['org'], array( 'template' => $template ) + ( null === $map ? array() : array( 'map' => $map ) ), $lang, $actor );
					} catch ( DomainError $e ) {
						$refused = $e->data;
						throw $e;
					}
					$after = Services::org_repo()->get( $in['org'] )?->settings->to_json();
					return $before === $after ? 'nothing_changed' : 'template_applied';
				}
				return LevelsController::save( $in['org'], self::posted_levels( $in['org'], $raw ), $lang, $actor ) ? 'levels_saved' : 'nothing_changed';
			},
			self::reasons_in( self::UNIT_REASONS, $in['org'] )
		);
		Levels::forget();
		self::type_detail( $result[0], $refused, $in['org'] );
		$args = $this->tab_args( $in ) + ( 'template_map_invalid' === $result[0] ? array( 'apply_template' => $template ) : array() );
		$this->redirect( $args, $result[0] );
	}

	private static function posted_levels( int $org_id, array $raw ): array {
		$deepest = count( UnitLabels::levels( $org_id ) ) - 1;
		$bits    = UnitLabels::flag_names();
		$depths  = array();
		foreach ( array_keys( $raw ) as $key ) {
			if ( is_int( $key ) || ( is_string( $key ) && ctype_digit( $key ) ) ) {
				$depths[] = (int) $key;
			}
		}
		sort( $depths );
		$out = array();
		foreach ( $depths as $depth ) {
			$item = $raw[ $depth ] ?? null;
			if ( ! is_array( $item ) ) {
				continue;
			}
			$singular = is_string( $item['singular'] ?? null ) ? trim( $item['singular'] ) : '';
			$plural   = is_string( $item['plural'] ?? null ) ? trim( $item['plural'] ) : '';
			if ( $depth > $deepest && '' === $singular && '' === $plural ) {
				continue;
			}
			if ( $depth === $deepest && $depth > 0 && '1' === (string) ( $item['remove'] ?? '' ) ) {
				continue;
			}
			$flags = 0;
			foreach ( is_array( $item['flags'] ?? null ) ? $item['flags'] : array() as $name ) {
				$flags |= is_string( $name ) ? ( $bits[ $name ] ?? 0 ) : 0;
			}
			$out[] = array(
				'depth'    => $depth,
				'singular' => $singular,
				'plural'   => $plural,
				'icon'     => (string) preg_replace( '/^dashicons-/', '', sanitize_key( is_string( $item['icon'] ?? null ) ? $item['icon'] : '' ) ),
				'flags'    => 0 === $depth ? Level::ALL : $flags,
			);
		}
		return $out;
	}

	public function assign_role(): void {
		$in     = $this->input( 'rooster_lms_role_assign' );
		$unit   = Request::posted_int( 'unit' );
		$starts = Request::posted_text( 'starts_on', 10 );
		$ends   = Request::posted_text( 'ends_on', 10 );
		$user   = self::find_user( $in['identifier'] );
		$result = AdminPost::attempt(
			static function () use ( $in, $unit, $starts, $ends, $user ): string {
				self::unit_of( $in['org'], $unit );
				if ( null === $user ) {
					return 'user_not_found';
				}
				$before = null;
				foreach ( Services::role_assignment_repo()->open_for_user( (int) $user->ID ) as $open ) {
					if ( $open->org_id === $in['org'] && $open->unit_id === $unit ) {
						$before = $open;
					}
				}
				$after = Services::role_assignments()->assign( $in['org'], (int) $user->ID, $unit, $in['roles'], Actor::admin( get_current_user_id() ), '' === $starts ? null : $starts, '' === $ends ? null : $ends );
				$same  = null !== $before && $before->roles === $after->roles && $before->starts_on === $after->starts_on && $before->ends_on === $after->ends_on;
				return $same ? 'nothing_changed' : 'role_assigned';
			},
			self::reasons_in( self::ROLE_REASONS, $in['org'] )
		);
		$this->redirect( $this->unit_args( $in, $unit, $result[0] ), $result[0] );
	}

	public function revoke_role(): void {
		$in     = $this->input( 'rooster_lms_role_revoke' );
		$id     = Request::posted_int( 'assignment' );
		$found  = $id > 0 ? Services::role_assignment_repo()->get( $id ) : null;
		$result = AdminPost::attempt(
			static function () use ( $in, $id, $found ): string {
				if ( null === $found || $found->org_id !== $in['org'] ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				return Services::role_assignments()->revoke( $id, Actor::admin( get_current_user_id() ) ) ? 'role_revoked' : 'nothing_changed';
			},
			self::reasons_in( self::ROLE_REASONS, $in['org'] )
		);
		$unit   = null !== $found && $found->org_id === $in['org'] ? $found->unit_id : 0;
		$this->redirect( $this->unit_args( $in, $unit, $result[0] ), $result[0] );
	}

	private static function unit_of( int $org_id, int $unit_id ): OrgUnit {
		$unit = $unit_id > 0 ? Services::org_unit_repo()->get( $unit_id ) : null;
		if ( null === $unit || $unit->org_id !== $org_id ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $unit;
	}

	public function save_job_roles(): void {
		$in      = $this->input( 'rooster_lms_org_job_roles' );
		$ids     = Request::posted_ints( 'job_roles' );
		$confirm = Request::posted_text( 'confirm', 128 );
		$result  = AdminPost::attempt(
			function () use ( $in, $ids, $confirm ): array {
				return $this->change( Services::job_roles()->set_org_roles( $in['org'], $ids, Actor::admin( get_current_user_id() ), $confirm ), 'rooster_lms_org_job_roles', $in, array( 'job_roles' ) );
			}
		);
		$this->redirect( $this->tab_args( $in ), $result[0], $result[1] );
	}

	public function save_registration(): void {
		$in    = $this->input( 'rooster_lms_org_registration' );
		$lang  = EditLanguage::posted();
		$modes = self::posted_map( 'mode' );
		$above = self::posted_map( 'above' );
		$order = Request::posted_keys( 'order' );
		$place = Request::posted_text( 'place', 16 );
		$rev   = Request::posted_int( 'rev' );
		$key   = 'registration_saved';
		try {
			$org = Services::org_repo()->get( $in['org'] );
			if ( null === $org ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			$view  = FieldStore::view( $org, Names::match( $lang ) === Names::match( Names::default_language() ) ? '' : $lang, FieldSet::hidden_root( $org->id ), true );
			$input = OrgRegistrationFields::input_from_view( $view, $modes, $above, $place, $order, $rev );
			FieldStore::save( $org, $input, $lang, Actor::admin( get_current_user_id() ) );
		} catch ( DomainError $e ) {
			$key    = $e->error->value;
			$reason = (string) ( $e->data['reason'] ?? '' );
			$texts  = OrgRegistrationFields::reasons();
			if ( isset( $texts[ $reason ] ) ) {
				Notices::set_detail( $key, array( 'message' => $texts[ $reason ] ) );
			}
		} catch ( DbError $e ) {
			$key = ErrorCode::DB->value;
		}
		$this->redirect( $this->tab_args( $in ), $key );
	}

	private static function posted_map( string $name ): array {
		$out = array();
		foreach ( Request::posted_array( $name ) as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$out[ sanitize_key( (string) $key ) ] = sanitize_key( (string) $value );
			}
		}
		return $out;
	}

	public function activate_programme(): void {
		$in       = $this->input( 'rooster_lms_programme_activate' );
		$template = Request::posted_int( 'template' );
		$confirm  = Request::posted_text( 'confirm', 128 );
		$result   = AdminPost::attempt(
			function () use ( $in, $template, $confirm ): array {
				return $this->change( Services::access_templates()->set_active( $in['org'], $template > 0 ? $template : null, Actor::admin( get_current_user_id() ), $confirm ), 'rooster_lms_programme_activate', $in, array( 'template' ) );
			}
		);
		$this->redirect( $this->tab_args( $in ), $result[0], $result[1] );
	}

	public function add_instance(): void {
		$in     = $this->input( 'rooster_lms_template_instance_add' );
		$master = Request::posted_int( 'master' );
		$key    = $this->attempt(
			static function () use ( $in, $master ): string {
				$template = Services::access_templates()->create_instance( $in['org'], $in['name'], $master > 0 ? $master : null, Actor::admin( get_current_user_id() ) );
				NameFields::created( TextObject::TEMPLATE, $template->id, $template->name );
				return 'template_added';
			}
		);
		$this->redirect( $this->tab_args( $in ), $key );
	}

	public function resync_instance(): void {
		$in       = $this->input( 'rooster_lms_template_resync' );
		$template = Request::posted_int( 'template' );
		$confirm  = Request::posted_text( 'confirm', 128 );
		$result   = AdminPost::attempt(
			function () use ( $in, $template, $confirm ): array {
				$found = $template > 0 ? Services::access_rule_repo()->template( $template ) : null;
				if ( null === $found || $found->org_id !== $in['org'] ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				return $this->change( Services::access_templates()->resync_from_master( $template, Actor::admin( get_current_user_id() ), $confirm ), 'rooster_lms_template_resync', $in, array( 'template' ) );
			}
		);
		$this->redirect( $this->tab_args( $in ), $result[0], $result[1] );
	}

	public function save_settings(): void {
		$in      = $this->input( 'rooster_lms_org_settings' );
		$seats   = Request::posted_optional_int( 'seat_limit' );
		$zone    = Request::posted_text( 'timezone', 64 );
		$lang    = Request::posted_text( 'lang', 35 );
		$raw     = Request::posted_key( 'catalogue_listing' );
		$listing = '1' === $raw ? true : ( '0' === $raw ? false : null );
		$patch   = array( 'catalogue_listing' => $listing );
		if ( Request::posted_flag( 'instructor_reports_shown' ) ) {
			$patch['instructor_reports'] = Request::posted_flag( 'instructor_reports' );
		}
		if ( Request::posted_flag( 'notify_above_root_shown' ) ) {
			$patch['notify_above_root'] = Request::posted_flag( 'notify_above_root' );
		}
		if ( Request::posted_flag( 'portal_tabs_marker' ) ) {
			$patch['portal_tabs'] = self::posted_portal_tabs( $in['org'] );
		}
		if ( Request::posted_flag( 'lesson_buttons_marker' ) ) {
			$buttons = array();
			foreach ( Request::posted_fields( 'lesson_buttons' ) as $key => $choice ) {
				if ( '1' === $choice || '0' === $choice ) {
					$buttons[ $key ] = '1' === $choice;
				}
			}
			$patch['lesson_buttons'] = $buttons;
			if ( array() !== $buttons ) {
				\RoosterLMS\Learn\LessonButtons::note_org_override();
			}
		}
		$key = $this->attempt(
			static function () use ( $in, $seats, $zone, $lang, $patch ): string {
				Transaction::run(
					static function () use ( $in, $seats, $zone, $lang, $patch ): void {
						$actor = Actor::admin( get_current_user_id() );
						Services::orgs()->set_details( $in['org'], $seats, $zone, $lang, $actor );
						Services::orgs()->update_settings( $in['org'], $patch, $actor );
					}
				);
				return 'org_settings_saved';
			}
		);
		$this->redirect( $this->tab_args( $in ), $key );
	}

	private static function posted_portal_tabs( int $org_id ): array {
		$org     = Services::org_repo()->get( $org_id );
		$stored  = null === $org ? array() : ( $org->settings->portal_tabs ?? array() );
		$offered = array_keys( PortalTabs::offered( $org_id ) );
		$out     = array_diff_key( $stored, array_flip( $offered ) );
		foreach ( Request::posted_fields( 'portal_tabs' ) as $slug => $choice ) {
			if ( '1' === $choice || '0' === $choice ) {
				$out[ $slug ] = '1' === $choice;
			}
		}
		return $out;
	}

	public function add_category(): void {
		$in       = $this->input( 'rooster_lms_catalogue_category' );
		$category = Request::posted_int( 'category' );
		$subtree  = Request::posted_flag( 'subtree' );
		$result   = AdminPost::attempt(
			static function () use ( $in, $category, $subtree ): array {
				if ( $category <= 0 ) {
					DomainError::raise( ErrorCode::INVALID );
				}
				return array( 'catalogue_category_added', array( Services::catalogue()->add_category( $in['org'], $category, $subtree, Actor::admin( get_current_user_id() ) ) ) );
			}
		);
		$this->redirect( $this->tab_args( $in ), $result[0], $result[1] );
	}

	public function save_extension_tab(): void {
		$in  = $this->input( 'rooster_lms_org_tab_save' );
		$tab = Request::posted_key( 'tab' );
		$org = $in['org'] > 0 ? Services::org_repo()->get( $in['org'] ) : null;
		if ( null === $org ) {
			$this->redirect( array(), ErrorCode::NOT_FOUND->value );
			return;
		}
		if ( ! OrgTabs::is_extension( $org, $tab ) ) {
			$this->redirect( $this->tab_args( $in ), ErrorCode::INVALID->value );
			return;
		}
		$key         = $this->attempt(
			static function () use ( $org, $tab ): string {
				do_action( 'rooster_lms_org_admin_save_' . $tab, $org );
				return 'org_tab_saved';
			}
		);
		$args        = $this->tab_args( $in );
		$args['tab'] = $tab;
		$this->redirect( $args, $key );
	}

	public function set_placements(): void {
		$in      = $this->input( 'rooster_lms_member_units' );
		$units   = Request::posted_ints( 'units' );
		$primary = Request::posted_int( 'primary' );
		$held  = Services::placement_repo()->units_of( $in['org'], $in['user'] );
		$units = array_values( array_unique( array_merge( $units, array_diff( $held, Request::posted_ints( 'shown' ) ) ) ) );
		if ( $primary <= 0 && array() !== $held && in_array( $held[0], $units, true ) ) {
			$primary = $held[0];
		}
		if ( $primary > 0 && in_array( $primary, $units, true ) ) {
			$units = array_values( array_unique( array_merge( array( $primary ), $units ) ) );
		}
		$result = AdminPost::attempt(
			static function () use ( $in, $units ): string {
				Services::placements()->set( $in['org'], $in['user'], $units, Actor::admin( get_current_user_id() ) );
				return 'member_units_saved';
			},
			self::PLACEMENT_REASONS
		);
		$this->redirect( $this->tab_args( $in ), $result[0], $result[1] );
	}

	public function save_structure_settings(): void {
		$in    = $this->input( 'rooster_lms_structure_settings' );
		$org   = $in['org'] > 0 ? Services::org_repo()->get( $in['org'] ) : null;
		$patch = array();
		if ( null !== $org ) {
			foreach ( array( 'multi_unit', 'multi_org' ) as $key ) {
				$on = Request::posted_flag( $key );
				if ( Request::posted_flag( $key . '_shown' ) && $on !== $org->settings->{$key} ) {
					$patch[ $key ] = $on;
				}
			}
		}
		if ( null === $org || array() === $patch ) {
			$this->redirect( $this->tab_args( $in ), null === $org ? ErrorCode::NOT_FOUND->value : 'structure_settings_saved' );
			return;
		}
		$count  = 0;
		$result = AdminPost::attempt(
			static function () use ( $in, $patch, &$count ): string {
				try {
					Services::orgs()->update_settings( $in['org'], $patch, Actor::admin( get_current_user_id() ) );
				} catch ( DomainError $e ) {
					$count = max( 0, (int) ( $e->data['count'] ?? 0 ) );
					throw $e;
				}
				return 'structure_settings_saved';
			},
			self::PLACEMENT_REASONS
		);
		if ( 'multi_unit_in_use' === $result[0] ) {
			Notices::set_detail(
				'multi_unit_in_use',
				array(
					'action_url'   => AdminModule::page_url(
						AdminModule::ORGS_SLUG,
						array(
							'action'     => 'edit',
							'org'        => $in['org'],
							'tab'        => 'members',
							'has_extras' => '1',
						)
					),
					'action_label' => __( 'Show the members with several units', 'rooster-lms' ),
				)
			);
		}
		$this->redirect( $this->tab_args( $in ), $result[0], in_array( $result[0], array( 'multi_unit_in_use', 'multi_org_in_use' ), true ) ? array( $count ) : $result[1] );
	}

	public function save_unit_type(): void {
		$in      = $this->input( 'rooster_lms_unit_type_save' );
		$unit    = Request::posted_int( 'unit' );
		$type    = Request::posted_int( 'type_id' );
		$refused = array();
		$result  = AdminPost::attempt(
			static function () use ( $in, $unit, $type, &$refused ): string {
				$found = self::unit_of( $in['org'], $unit );
				if ( $found->type_id === $type ) {
					return 'nothing_changed';
				}
				try {
					Services::org_units()->set_type( $found->id, $type, Actor::admin( get_current_user_id() ) );
				} catch ( DomainError $e ) {
					$refused = $e->data;
					throw $e;
				}
				return 'unit_type_saved';
			},
			self::reasons_in( self::UNIT_REASONS, $in['org'] )
		);
		self::type_detail( $result[0], $refused, $in['org'] );
		$this->redirect( $this->unit_args( $in, $unit, $result[0] ), $result[0] );
	}

	public function save_types(): void {
		$in      = $this->input( 'rooster_lms_types_save' );
		$mode    = Request::posted_key( 'mode' );
		$lang    = NameFields::posted_language();
		$input   = in_array( $mode, array( 'types', 'levels' ), true )
			? array( 'mode' => $mode )
			: array(
				'types'        => self::posted_types( $in['org'], Request::posted_array( 'types' ) ),
				'unit_word'    => self::posted_word( Request::posted_array( 'unit_word' ) ),
				'cohort_word'  => self::posted_word( Request::posted_array( 'cohort_word' ) ),
				'manager_word' => self::posted_word( Request::posted_array( 'manager_word' ) ),
				'top_word'     => self::posted_word( Request::posted_array( 'top_word' ) ),
			);
		$refused = array();
		$result  = AdminPost::attempt(
			static function () use ( $in, $input, $lang, &$refused ): string {
				$before = Services::org_repo()->get( $in['org'] )?->settings->to_json();
				try {
					LevelsController::save_structure( $in['org'], $input, $lang, Actor::admin( get_current_user_id() ) );
				} catch ( DomainError $e ) {
					$refused = $e->data;
					throw $e;
				}
				if ( isset( $input['mode'] ) ) {
					return 'types' === $input['mode'] ? 'types_converted' : 'levels_converted';
				}
				$after = Services::org_repo()->get( $in['org'] )?->settings->to_json();
				return $before === $after && Strings::writes_stored( $lang ) ? 'nothing_changed' : 'types_saved';
			},
			self::reasons_in( self::UNIT_REASONS, $in['org'] )
		);
		Levels::forget();
		self::type_detail( $result[0], $refused, $in['org'] );
		$this->redirect( $this->tab_args( $in ), $result[0] );
	}

	private static function posted_types( int $org_id, array $raw ): array {
		unset( $org_id );
		$bits = UnitLabels::flag_names();
		$gone = array();
		foreach ( $raw as $slot => $row ) {
			if ( is_array( $row ) && ! empty( $row['remove'] ) && (int) $slot > 0 ) {
				$gone[ (int) $slot ] = true;
			}
		}
		$out = array();
		foreach ( $raw as $slot => $row ) {
			if ( ! is_array( $row ) || isset( $gone[ (int) $slot ] ) ) {
				continue;
			}
			$singular = sanitize_text_field( (string) ( is_scalar( $row['singular'] ?? null ) ? $row['singular'] : '' ) );
			$plural   = sanitize_text_field( (string) ( is_scalar( $row['plural'] ?? null ) ? $row['plural'] : '' ) );
			$id       = 'new' === (string) $slot ? 0 : (int) $slot;
			if ( 0 === $id && '' === trim( $singular ) && '' === trim( $plural ) ) {
				continue;
			}
			$flags = 0;
			foreach ( (array) ( $row['flags'] ?? array() ) as $name ) {
				$flags |= $bits[ sanitize_key( (string) $name ) ] ?? 0;
			}
			$entry = array(
				'key'              => \RoosterLMS\Orgs\UnitTypes::clean_key( sanitize_text_field( (string) ( is_scalar( $row['key'] ?? null ) ? $row['key'] : '' ) ) ),
				'singular'         => $singular,
				'plural'           => $plural,
				'manager_singular' => sanitize_text_field( (string) ( is_scalar( $row['manager_singular'] ?? null ) ? $row['manager_singular'] : '' ) ),
				'manager_plural'   => sanitize_text_field( (string) ( is_scalar( $row['manager_plural'] ?? null ) ? $row['manager_plural'] : '' ) ),
				'icon'             => sanitize_key( str_replace( 'dashicons-', '', (string) ( is_scalar( $row['icon'] ?? null ) ? $row['icon'] : '' ) ) ),
				'flags'            => $flags,
				'children'         => array_values( array_filter( array_map( 'intval', (array) ( $row['children'] ?? array() ) ), static fn( int $child ): bool => $child > 0 && ! isset( $gone[ $child ] ) ) ),
				'top'              => ! empty( $row['top'] ),
			);
			$out[] = $id > 0 ? array( 'id' => $id ) + $entry : $entry;
		}
		return $out;
	}

	private static function posted_word( array $raw ): ?array {
		$singular = trim( (string) ( is_scalar( $raw['singular'] ?? null ) ? $raw['singular'] : '' ) );
		$plural   = trim( (string) ( is_scalar( $raw['plural'] ?? null ) ? $raw['plural'] : '' ) );
		return '' === $singular && '' === $plural ? null : array(
			'singular' => $singular,
			'plural'   => $plural,
		);
	}

	private static function template_map( int $org_id, string $template ): array|false|null {
		$org = '' === $template ? null : Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			return null;
		}
		$typed = $org->settings->type_mode();
		if ( Request::posted_flag( 'map_step' ) ) {
			return TemplateMapping::clean( Request::posted_array( 'map' ), $typed );
		}
		$version = (int) ( Levels::templates()[ $template ]['version'] ?? 1 );
		if ( TemplateMapping::needs_map( $org, $version, array() !== UnitLabels::units( $org_id ) ) ) {
			return false;
		}
		return $typed ? array() : null;
	}

	private static function type_detail( string $key, array $data, int $org_id ): void {
		$count = max( 0, (int) ( $data['count'] ?? 0 ) );
		$quote = static fn( int $type ): string => '“' . UnitLabels::label( $org_id, $type ) . '”';
		$flags = array(
			'members'   => __( 'Members', 'rooster-lms' ),
			'catalogue' => __( 'Own catalogue', 'rooster-lms' ),
			'managers'  => __( 'Managers', 'rooster-lms' ),
			'wallet'    => __( 'Seat pool', 'rooster-lms' ),
		);
		$num   = number_format_i18n( $count );
		switch ( $key ) {
			case 'types_in_use':
				/* translators: 1: a type's name, already in quotes; 2: number of units. */
				$text = sprintf( _n( 'Type %1$s still has %2$s active unit.', 'Type %1$s still has %2$s active units.', $count, 'rooster-lms' ), $quote( (int) ( $data['type_id'] ?? 0 ) ), $num );
				break;
			case 'types_rule_in_use':
				$parent = (int) ( $data['parent_type'] ?? 0 );
				$text   = 0 === $parent
					/* translators: 1: number of units; 2: a type's name, already in quotes. */
					? sprintf( _n( '%1$s unit of type %2$s sits directly under the organisation.', '%1$s units of type %2$s sit directly under the organisation.', $count, 'rooster-lms' ), $num, $quote( (int) ( $data['child_type'] ?? 0 ) ) )
					/* translators: 1: number of units; 2: a type's name, already in quotes; 3: another type's name, already in quotes. */
					: sprintf( _n( '%1$s unit of type %2$s sits under a unit of type %3$s.', '%1$s units of type %2$s sit under units of type %3$s.', $count, 'rooster-lms' ), $num, $quote( (int) ( $data['child_type'] ?? 0 ) ), $quote( $parent ) );
				break;
			case 'types_flags_in_use':
				/* translators: 1: a type's name, already in quotes; 2: what its units hold ("Members", "Seat pool", "Managers"); 3: a number. */
				$text = sprintf( __( 'Type %1$s, %2$s: %3$s.', 'rooster-lms' ), $quote( (int) ( $data['type'] ?? 0 ) ), $flags[ (string) ( $data['flag'] ?? '' ) ] ?? (string) ( $data['flag'] ?? '' ), $num );
				break;
			case 'unit_type_children':
				/* translators: 1: number of units; 2: a type's name, already in quotes. */
				$text = sprintf( _n( '%1$s unit below it has type %2$s.', '%1$s units below it have type %2$s.', $count, 'rooster-lms' ), $num, $quote( (int) ( $data['type_id'] ?? 0 ) ) );
				break;
			case 'template_map_invalid':
				$ids   = TemplateMapping::refused_units( $data );
				$count = count( $ids );
				if ( 0 === $count ) {
					return;
				}
				/* translators: 1: number of units; 2: their IDs, comma-separated. */
				$text = sprintf( _n( '%1$s unit does not fit (ID: %2$s).', '%1$s units do not fit (IDs: %2$s).', $count, 'rooster-lms' ), number_format_i18n( $count ), implode( ', ', array_slice( $ids, 0, 50 ) ) );
				break;
			default:
				return;
		}
		if ( $count <= 0 ) {
			return;
		}
		Notices::set_detail(
			$key,
			array(
				'type'    => 'error',
				'message' => $text,
			)
		);
	}

	private function change( ChangeResult $result, string $action, array $in, array $fields ): array {
		if ( $result->needs_confirmation && ! $result->applied ) {
			Confirmation::ask( $result, self::nonce_action( $action ), AdminModule::page_url( AdminModule::ORGS_SLUG, $this->tab_args( $in ) ), array_merge( array( 'org', 'tab' ), $fields ) );
		}
		return Notices::of_change( $result );
	}

	public static function find_user( string $identifier ): ?\WP_User {
		$identifier = trim( $identifier );
		if ( '' === $identifier ) {
			return null;
		}
		if ( ctype_digit( $identifier ) ) {
			$user = get_userdata( (int) $identifier );
		} else {
			$email = sanitize_email( $identifier );
			$user  = is_email( $email ) ? get_user_by( 'email', $email ) : false;
		}
		return $user instanceof \WP_User ? $user : null;
	}

	private function attempt( callable $callback ): string {
		try {
			return $callback();
		} catch ( DomainError $e ) {
			return $e->error->value;
		} catch ( DbError $e ) {
			return ErrorCode::DB->value;
		}
	}

	private function actor(): Actor {
		return Actor::admin( get_current_user_id() );
	}

	private function input( string ...$actions ): array {
		if ( ! current_user_can( AdminModule::ORGS_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			wp_die( esc_html__( 'Sorry, you are not allowed to manage organisations.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$action = Request::check_referer_any( self::candidate_actions( $actions ) );
		$posted = Request::posted_key( 'action' );
		if ( '' !== $posted && in_array( $posted, $actions, true ) && $posted !== $action ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$org = Request::posted_int( 'org' );

		$text = static fn( string $key, int $max ): string => Request::posted_text( $key, $max );
		$int  = static fn( string $key ): int => Request::posted_int( $key );
		$list = static fn( string $key ): array => array_values( array_filter( array_map( static fn( $value ): ?string => is_scalar( $value ) ? sanitize_key( (string) $value ) : null, Request::posted_array( $key ) ), 'is_string' ) );

		$tab = sanitize_key( $text( 'tab', 20 ) );
		$external = Request::posted_has( 'external_id' ) ? $text( 'external_id', 100 ) : null;
		return array(
			'action'      => $action,
			'org'         => $org,
			'tab'         => in_array( $tab, Request::ORG_TABS, true ) ? $tab : 'details',
			'paged'       => $int( 'paged' ),
			's'           => $text( 's', Request::SEARCH_MAX ),
			'name'        => $text( 'name', 190 ),
			'slug'        => Request::posted_slug( 'slug', 100 ),
			'status'      => $int( 'status' ),
			'external_id' => $external,
			'identifier'  => $text( 'identifier', 100 ),
			'user'        => $int( 'user' ),
			'roles'       => MemberRole::mask_from_slugs( $list( 'roles' ) ),
			'course'      => $int( 'course' ),
			'courses'     => array_values( array_filter( array_map( 'absint', $list( 'courses' ) ) ) ),
		);
	}

	private static function candidate_actions( array $actions ): array {
		$hook = (string) current_action();
		if ( str_starts_with( $hook, 'admin_post_' ) && in_array( substr( $hook, 11 ), $actions, true ) ) {
			return array( substr( $hook, 11 ) );
		}
		return array() !== $actions ? array_values( $actions ) : array( 'rooster_lms_none' );
	}

	private function unit_args( array $in, int $unit, string $key ): array {
		$args = $this->tab_args( $in );
		if ( $unit > 0 && ErrorCode::NOT_FOUND->value !== $key ) {
			$args['unit'] = $unit;
		}
		return $args;
	}

	private function tab_args( array $in ): array {
		$args = array(
			'action' => 'edit',
			'org'    => $in['org'],
			'tab'    => $in['tab'],
		);
		if ( $in['paged'] > 1 ) {
			$args['paged'] = $in['paged'];
		}
		if ( '' !== $in['s'] ) {
			$args['s'] = $in['s'];
		}
		return $args;
	}

	private function redirect( array $args, string $key, array $counts = array() ): void {
		$url = AdminPost::posted_back( AdminModule::page_url( AdminModule::ORGS_SLUG, $args ), array_diff_key( $args, array_flip( array( 'action', 'org', 'tab', 'paged', 's' ) ) ) );
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( Notices::url( EditLanguage::back( $url ), $key, $counts ) ) );
		exit;
	}
}
