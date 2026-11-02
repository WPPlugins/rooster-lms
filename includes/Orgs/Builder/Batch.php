<?php

namespace RoosterLMS\Orgs\Builder;

use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\ApparentRoot;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\OrgUnitService;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\Orgs\UnitTypes;
use RoosterLMS\Rest\LevelsController;
use RoosterLMS\Rest\Translations;
use RoosterLMS\UI\Looks;

defined( 'ABSPATH' ) || exit;

final class Batch {

	public const TOP_FIXED = array( 'unit.move', 'unit.type', 'unit.archive', 'unit.restore', 'unit.delete', 'unit.uncreate' );

	public const ROOT_ONLY = array( 'org.presets', 'mode.types', 'mode.levels' );

	private Org $org;

	private array $rows = array();

	private array $start = array();

	private bool $dirty = false;

	private array $ids = array();

	private array $undo = array();

	private string $undo_reason = '';

	private array $touched = array();

	private array $made = array(
		'created'     => array(),
		'removed'     => array(),
		'types_added' => array(),
	);

	private array $receipts = array();

	private bool $unarchive_queued = false;

	private array $report = array(
		'members_moved' => 0,
		'skipped'       => null,
		'moves'         => array(),
		'settings'      => false,
		'people'        => false,
		'converted'     => false,
	);

	private function __construct( Org $start, private readonly Actor $actor, private readonly array $req ) {
		$this->org = $start;
	}

	public static function run( Org $org, Actor $actor, array $req ): array {
		$answer = Services::orgs()->tree_write(
			$org->id,
			static function () use ( $org, $actor, $req ): array {
				return ( new self( $org, $actor, $req ) )->apply();
			}
		);
		Services::org_unit_repo()->forget( $org->id );
		Services::unit_settings()->forget();
		return $answer;
	}

	private function apply(): array {
		$org_id = $this->org->id;
		$row_id = 0;
		$seen   = Store::claim( $org_id, $this->req['op_key'], $this->actor->user_id, $row_id );
		if ( null !== $seen ) {
			if ( $seen['user_id'] !== $this->actor->user_id ) {
				$reused = new Conflict( Conflict::OP_KEY_REUSED );
				throw $reused;
			}
			return $this->replay( $seen['result'] );
		}
		$this->org   = Services::orgs()->for_update( $org_id );
		$this->rows  = Tree::rows( $org_id, true );
		$this->start = $this->rows;
		Services::unit_settings()->forget();
		$before = Tree::rev( $this->rows, $this->org->settings, Tree::looks( $this->org ), Tree::fingerprint( $org_id, true, \RoosterLMS\Orgs\InForce::day_in( $this->org->timezone ) ) );
		$behind = '' !== $this->req['base_rev'] && $this->req['base_rev'] !== $before;
		$this->check_branch();
		$this->check_expects();
		$this->check_cascades();
		foreach ( $this->req['ops'] as $i => $op ) {
			try {
				$this->op( $i, $op );
			} catch ( DomainError $e ) {
				$data = $e->data;
				if ( ! isset( $data['op'] ) ) {
					$data['op'] = $i;
				}
				DomainError::raise( $e->error, $data );
			}
		}
		return $this->answer( $row_id, $behind );
	}

	private function replay( array $result ): array {
		$this->org  = Services::orgs()->for_update( $this->org->id );
		$this->rows = Tree::rows( $this->org->id, true );
		$ids        = array();
		foreach ( array_merge( (array) ( $result['units'] ?? array() ), array_values( (array) ( $result['ids'] ?? array() ) ), (array) ( $result['created'] ?? array() ) ) as $id ) {
			if ( isset( $this->rows[ (int) $id ] ) ) {
				$ids[ (int) $id ] = true;
			}
		}
		$ctx = Tree::context( $this->org, $this->actor, $this->rows );
		$ids = array_values( array_intersect( Tree::visible_ids( $this->rows, $ctx['vis'], false ), array_keys( $ids ) ) );
		$out = array(
			'rev'     => (string) ( $result['rev'] ?? '' ),
			'ids'     => (object) ( (array) ( $result['ids'] ?? array() ) ),
			'changed' => array(
				'units'   => Tree::unit_shapes( $this->org, $ids, $ctx ),
				'removed' => array_values( array_map( 'intval', (array) ( $result['removed'] ?? array() ) ) ),
			),
			'undo'    => $result['undo'] ?? null,
		);
		if ( null === $out['undo'] ) {
			$out['undo_reason'] = (string) ( $result['undo_reason'] ?? 'not_undoable' );
		}
		$out['replayed'] = true;
		return $out;
	}

	private function check_expects(): void {
		$ranks  = Tree::ranks( $this->rows );
		$stored = Strings::writes_stored( $this->req['text_lang'] );
		foreach ( $this->req['ops'] as $i => $op ) {
			$expect = $op['expect'] ?? null;
			if ( ! is_array( $expect ) || array() === $expect ) {
				continue;
			}
			$name = (string) $op['op'];
			$ok   = true;
			$id   = is_int( $op['id'] ?? null ) ? $op['id'] : 0;
			$row  = $this->rows[ $id ] ?? null;
			switch ( $name ) {
				case 'unit.rename':
					if ( null !== $row && $stored ) {
						$ok = ( ! array_key_exists( 'name', $expect ) || (string) $expect['name'] === $row['name'] )
							&& ( ! array_key_exists( 'address', $expect ) || (string) $expect['address'] === $row['address'] );
					}
					break;
				case 'unit.move':
					if ( null !== $row ) {
						$ok = ( ! array_key_exists( 'parent', $expect ) || (int) $expect['parent'] === $row['parent_id'] )
							&& ( ! array_key_exists( 'position', $expect ) || ( $ranks[ $id ] ?? 0 ) === (int) $expect['position'] )
							&& ( ! array_key_exists( 'type_id', $expect ) || (int) $expect['type_id'] === $row['type_id'] )
							&& OrgUnit::ACTIVE === $row['state'];
					}
					break;
				case 'unit.reorder':
					if ( is_int( $op['parent'] ?? null ) && array_key_exists( 'ids', $expect ) ) {
						$ok = array_map( 'intval', (array) $expect['ids'] ) === $this->children( $op['parent'] );
					}
					break;
				case 'unit.pool':
					if ( null !== $row && array_key_exists( 'seat_limit', $expect ) ) {
						$ok = ( null === $expect['seat_limit'] ? null : (int) $expect['seat_limit'] ) === $row['seat_limit'];
					}
					break;
				case 'unit.type':
					if ( null !== $row && array_key_exists( 'type_id', $expect ) ) {
						$ok = (int) $expect['type_id'] === $row['type_id'];
					}
					break;
				case 'unit.archive':
					if ( null !== $row && array_key_exists( 'state', $expect ) ) {
						$ok = ( 'active' === $expect['state'] ) === ( OrgUnit::ACTIVE === $row['state'] );
					}
					break;
				case 'unit.look':
					if ( null !== $row && array_key_exists( 'ui_template', $expect ) ) {
						$ok = (string) ( Tree::looks( $this->org )[ $id ] ?? '' ) === (string) $expect['ui_template'];
					}
					break;
				case 'org.manager':
					if ( array_key_exists( 'roles', $expect ) && is_int( $op['user'] ?? null ) ) {
						Services::people()->lock( $op['user'] );
						$want = array_map( 'strval', (array) $expect['roles'] );
						$have = MemberRole::slugs( (int) Store::member_roles( $this->org->id, $op['user'] ) );
						sort( $want );
						sort( $have );
						$ok = $want === $have;
					}
					break;
				case 'type.update':
					$type = $id > 0 ? $this->org->settings->type( $id ) : null;
					if ( null !== $type ) {
						$now = $type->to_array() + array(
							'manager_singular' => '',
							'manager_plural'   => '',
						);
						$texts = Strings::writes_stored( $this->lang() ) ? array() : array( 'singular', 'plural', 'manager_singular', 'manager_plural' );
						foreach ( $expect as $field => $value ) {
							if ( array_key_exists( $field, $now ) && ! in_array( $field, $texts, true ) && ! self::same( $now[ $field ], $value ) ) {
								$ok = false;
							}
						}
					}
					break;
				case 'levels.set':
					if ( array_key_exists( 'levels', $expect ) && is_array( $expect['levels'] ) ) {
						$ok = self::levels_key( $expect['levels'] ) === self::levels_key( $this->levels_now( '' ) );
					}
					break;
			}
			if ( ! $ok ) {
				$conflict = new Conflict( Conflict::STRUCTURE, (int) $i, $expect, Tree::whole( $this->org, $this->actor, $this->lang(), true ) );
				throw $conflict;
			}
		}
	}

	private function check_branch(): void {
		$top = Tree::apparent_unit( $this->rows );
		if ( $top <= 0 ) {
			return;
		}
		$hidden = ApparentRoot::hides();
		foreach ( $this->req['ops'] as $i => $op ) {
			if ( $hidden && in_array( $op['op'], self::ROOT_ONLY, true ) ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'apparent_root',
						'op'     => $i,
					)
				);
			}
			if ( in_array( $op['op'], self::TOP_FIXED, true ) && ( $op['id'] ?? null ) === $top ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'apparent_root',
						'op'     => $i,
					)
				);
			}
			$refs = array( $op['id'] ?? null, $op['parent'] ?? null, $op['unit'] ?? null );
			if ( 'unit.reorder' === $op['op'] ) {
				$refs = array_merge( $refs, (array) ( $op['ids'] ?? array() ) );
			}
			if ( ! str_starts_with( (string) $op['op'], 'unit.' ) && 'role.assign' !== $op['op'] ) {
				continue;
			}
			foreach ( $refs as $ref ) {
				if ( is_int( $ref ) && isset( $this->rows[ $ref ] ) && ! $this->in_branch( $ref ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND, array( 'op' => $i ) );
				}
			}
		}
	}

	private function in_branch( int $id ): bool {
		$top = Tree::apparent_unit( $this->rows );
		return $top <= 0 || $id === $top || in_array( $top, Tree::ancestors( $this->rows, $id ), true );
	}

	private function check_cascades(): void {
		$total = count( $this->req['ops'] );
		foreach ( $this->req['ops'] as $i => $op ) {
			if ( 'unit.archive' !== $op['op'] || empty( $op['cascade'] ) || ! is_int( $op['id'] ?? null ) ) {
				continue;
			}
			$size = count( Tree::subtree( $this->rows, $op['id'], true ) );
			if ( $size > OrgUnitService::MAX_CASCADE || $total - 1 + $size > Ops::MAX_OPS ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'cascade_too_big',
						'count'  => $size,
						'op'     => $i,
					)
				);
			}
			$total += $size - 1;
		}
	}

	private function op( int $i, array $op ): void {
		unset( $i );
		$units  = Services::org_units();
		$org_id = $this->org->id;
		$lang   = $this->req['text_lang'];
		switch ( (string) $op['op'] ) {
			case 'unit.create':
				$this->create( $op );
				return;
			case 'unit.uncreate':
				$this->uncreate( (int) $op['id'] );
				return;
			case 'unit.rename':
				$this->rename( $op );
				return;
			case 'unit.move':
				$id     = $this->ref( $op['id'] );
				$row    = $this->row( $id, true );
				$parent = $this->unit( $op['parent'] );
				$back   = array(
					'op'       => 'unit.move',
					'id'       => $id,
					'parent'   => $row['parent_id'],
					'position' => $this->rank( $id ),
				);
				if ( isset( $op['type_id'] ) ) {
					$back['type_id'] = $row['type_id'];
				}
				$units->move( $id, $parent, max( 0, (int) $op['position'] ), $this->actor, isset( $op['type_id'] ) ? (int) $op['type_id'] : 0 );
				$this->report['moves'][] = array(
					'id'        => $id,
					'from'      => $row['parent_id'],
					'to'        => $parent,
					'type_from' => (int) $row['type_id'],
					'type_to'   => isset( $op['type_id'] ) ? (int) $op['type_id'] : (int) $row['type_id'],
				);
				$this->dirty             = true;
				$this->touch( $id, $row['parent_id'], $parent );
				$this->inverse( $back );
				return;
			case 'unit.reorder':
				$parent = $this->ref( $op['parent'] );
				$old    = $this->children( $parent );
				$units->reorder( $parent, array_map( 'intval', (array) $op['ids'] ), $this->actor );
				$this->dirty = true;
				$this->touch( ...$old );
				$this->inverse(
					array(
						'op'     => 'unit.reorder',
						'parent' => $parent,
						'ids'    => $old,
					)
				);
				return;
			case 'unit.pool':
				$id    = $this->ref( $op['id'] );
				$row   = $this->row( $id );
				$after = $units->set_seat_limit( $id, null === $op['seat_limit'] ? null : (int) $op['seat_limit'], $this->actor );
				$this->wrote( $id, $after->seat_limit !== $row['seat_limit'], array( 'seat_limit' => $after->seat_limit ) );
				$this->touch( $id );
				$this->inverse(
					array(
						'op'         => 'unit.pool',
						'id'         => $id,
						'seat_limit' => $row['seat_limit'],
					)
				);
				return;
			case 'unit.type':
				$id    = $this->ref( $op['id'] );
				$row   = $this->row( $id, true );
				$after = $units->set_type( $id, (int) $op['type_id'], $this->actor );
				$this->wrote( $id, $after->type_id !== $row['type_id'], array( 'type_id' => $after->type_id ) );
				$this->touch( $id );
				$this->inverse(
					array(
						'op'      => 'unit.type',
						'id'      => $id,
						'type_id' => $row['type_id'],
					)
				);
				return;
			case 'unit.archive':
				$this->archive( $this->ref( $op['id'] ), ! empty( $op['cascade'] ) );
				return;
			case 'unit.unarchive':
				$this->unarchive( (string) $op['of_op_key'] );
				return;
			case 'unit.restore':
				$id   = $this->unit( $op['id'] );
				$unit = $units->restore( $id, $this->actor, isset( $op['type_id'] ) ? (int) $op['type_id'] : 0 );
				if ( isset( $op['position'] ) && (int) $op['position'] > 0 ) {
					$units->move( $id, $unit->parent_id, (int) $op['position'], $this->actor );
				}
				$this->dirty = true;
				$this->touch( $id, $unit->parent_id );
				$this->inverse(
					array(
						'op'      => 'unit.archive',
						'id'      => $id,
						'cascade' => false,
					)
				);
				return;
			case 'unit.delete':
				$id  = $this->ref( $op['id'] );
				$row = $this->row( $id );
				$units->delete( $id, $this->actor );
				$this->made['removed'][] = $id;
				$this->dirty             = true;
				$this->touch( $row['parent_id'] );
				$this->no_undo();
				return;
			case 'unit.look':
				$id  = $this->unit( $op['id'] );
				$key = (string) $op['ui_template'];
				$old = Services::unit_settings()->set_look( $org_id, $id, $key, $this->actor );
				Services::unit_settings()->forget();
				$this->touch( $id );
				$this->settings_changed();
				$this->inverse(
					array(
						'op'          => 'unit.look',
						'id'          => $id,
						'ui_template' => $old,
					)
				);
				return;
			case 'role.assign':
				$this->assign( $op );
				return;
			case 'role.revoke':
				$this->revoke( (int) $op['assignment'] );
				return;
			case 'org.manager':
				$user = (int) $op['user'];
				Services::people()->lock( $user );
				$old = Store::member_roles( $org_id, $user );
				if ( null === $old ) {
					DomainError::raise( ErrorCode::NOT_A_MEMBER );
				}
				$mask = MemberRole::mask_from_slugs( array_map( 'strval', (array) $op['roles'] ) );
				if ( $mask <= 0 ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'roles' ) );
				}
				Services::members()->set_roles( $org_id, $user, $mask, $this->actor );
				$this->report['people'] = true;
				$this->inverse(
					array(
						'op'    => 'org.manager',
						'user'  => $user,
						'roles' => MemberRole::slugs( $old ),
					)
				);
				return;
			case 'type.add':
				$fields = array_intersect_key( $op, array_flip( array( 'key', 'singular', 'plural', 'icon', 'flags', 'top', 'children', 'manager_singular', 'manager_plural' ) ) );
				if ( isset( $op['parents'] ) ) {
					$fields['parents'] = array_map( fn( $p ): int => $this->ref( $p ), (array) $op['parents'] );
				}
				$type                             = TypeOps::add( $org_id, $fields, $this->actor, $lang );
				$this->ids[ (string) $op['tmp'] ] = $type->id;
				$this->made['types_added'][]      = $type->id;
				$this->settings_changed();
				$this->inverse(
					array(
						'op' => 'type.remove',
						'id' => $type->id,
					)
				);
				return;
			case 'type.update':
				$id     = $this->ref( $op['id'] );
				$fields = array_intersect_key( $op, array_flip( array( 'key', 'singular', 'plural', 'icon', 'flags', 'top', 'children', 'manager_singular', 'manager_plural' ) ) );
				$old    = TypeOps::update( $org_id, $id, $fields, $this->actor, $lang );
				$this->settings_changed();
				$this->inverse(
					array(
						'op' => 'type.update',
						'id' => $id,
					) + $old
				);
				return;
			case 'type.remove':
				$id = $this->ref( $op['id'] );
				if ( $this->req['undo'] && ! Store::recorded( $org_id, $id, 'types_added' ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'undo' ) );
				}
				TypeOps::remove( $org_id, $id, $this->actor );
				$this->settings_changed();
				$this->no_undo();
				return;
			case 'type.order':
				$old = TypeOps::order( $org_id, (array) $op['ids'], $this->actor );
				$this->settings_changed();
				$this->inverse(
					array(
						'op'  => 'type.order',
						'ids' => $old,
					)
				);
				return;
			case 'levels.set':
				$old = $this->levels_now( $lang );
				LevelsController::save( $org_id, is_array( $op['levels'] ) ? $op['levels'] : array(), $lang, $this->actor );
				$this->settings_changed();
				$this->inverse(
					array(
						'op'     => 'levels.set',
						'levels' => $old,
					)
				);
				return;
			case 'mode.types':
				if ( ! $this->org->settings->type_mode() ) {
					Services::orgs()->convert_to_types( $org_id, $this->actor );
					$this->report['converted'] = true;
					$this->dirty               = true;
					$this->settings_changed();
				}
				return;
			case 'mode.levels':
				Services::orgs()->convert_to_levels( $org_id, $this->actor );
				$this->dirty = true;
				$this->settings_changed();
				$this->no_undo();
				return;
			case 'org.words':
				if ( array_key_exists( 'manager_word', $op ) && Tree::apparent_unit( $this->rows ) > 0 ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'apparent_root' ) );
				}
				$words = array_intersect_key( $op, array_flip( LevelsController::WORDS ) );
				$old   = array();
				foreach ( array_keys( $words ) as $name ) {
					$singular     = UnitTypes::word( $this->org, $name, false, $lang );
					$old[ $name ] = null === $singular ? null : array(
						'singular' => $singular,
						'plural'   => (string) UnitTypes::word( $this->org, $name, true, $lang ),
					);
				}
				if ( array() !== $words ) {
					LevelsController::save_words( $org_id, $words, $lang, $this->actor );
				}
				$this->settings_changed();
				$this->inverse( array( 'op' => 'org.words' ) + $old );
				return;
			case 'org.presets':
				$patch = array();
				$old   = array();
				foreach ( array( 'multi_unit', 'multi_org' ) as $name ) {
					if ( array_key_exists( $name, $op ) ) {
						$patch[ $name ] = (bool) $op[ $name ];
						$old[ $name ]   = $this->org->settings->{$name};
					}
				}
				if ( ! empty( $patch['multi_org'] ) && OrgStatus::PENDING === $this->org->status && ! OrgScope::for_user( $this->actor->user_id )->is_site_wide() && ! $this->actor->is_trusted() ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
				if ( array() !== $patch ) {
					Services::orgs()->update_settings( $org_id, $patch, $this->actor );
				}
				$this->settings_changed();
				$this->inverse( array( 'op' => 'org.presets' ) + $old );
				return;
			case 'org.look':
				$key = (string) $op['ui_template'];
				if ( '' !== $key && ! Looks::exists( $key ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'look' ) );
				}
				$old = $this->org->settings->ui_template;
				Services::orgs()->update_settings( $org_id, array( 'ui_template' => $key ), $this->actor );
				$this->settings_changed();
				$this->inverse(
					array(
						'op'          => 'org.look',
						'ui_template' => $old,
					)
				);
				return;
		}
		DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'op' ) );
	}

	private function create( array $op ): void {
		$parent = $this->unit( $op['parent'] );
		$lang   = $this->req['text_lang'];
		$unit   = Services::org_units()->create( $this->org->id, $parent, (string) $op['name'], $this->actor, is_string( $op['address'] ?? null ) ? $op['address'] : '', null, isset( $op['type_id'] ) ? (int) $op['type_id'] : 0 );
		if ( isset( $op['position'] ) && (int) $op['position'] > 0 ) {
			Services::org_units()->move( $unit->id, $parent, (int) $op['position'], $this->actor );
		}
		$this->ids[ (string) $op['tmp'] ] = $unit->id;
		$this->made['created'][]          = $unit->id;
		$this->rows[ $unit->id ] = array(
			'id'         => $unit->id,
			'org_id'     => $unit->org_id,
			'parent_id'  => $unit->parent_id,
			'depth'      => $unit->depth,
			'position'   => $unit->position,
			'name'       => $unit->name,
			'address'    => $unit->address,
			'seat_limit' => $unit->seat_limit,
			'state'      => OrgUnit::ACTIVE,
			'type_id'    => $unit->type_id,
			'updated_at' => Transaction::now(),
		);
		if ( isset( $op['position'] ) && (int) $op['position'] > 0 ) {
			$this->dirty = true;
		}
		$this->touch( $unit->id, $parent );
		$names = is_array( $op['names'] ?? null ) ? Translations::split( null, $op['names'] )[1] : array();
		$actor = $this->actor;
		if ( array() !== $names || ! Strings::writes_stored( $lang ) ) {
			Transaction::after_commit(
				static function () use ( $unit, $names, $lang, $actor ): void {
					Services::strings()->created_in( TextObject::LOCATION, $unit->id, $unit->name, $lang, $actor );
					if ( '' !== $unit->address ) {
						Services::strings()->created_in( TextObject::LOCATION, $unit->id, $unit->address, $lang, $actor, 'address' );
					}
					if ( array() !== $names ) {
						Translations::save( TextObject::LOCATION, $unit->id, $names, $actor );
					}
				}
			);
		}
		$this->inverse(
			array(
				'op' => 'unit.uncreate',
				'id' => $unit->id,
			)
		);
	}

	private function uncreate( int $id ): void {
		if ( ! Store::recorded( $this->org->id, $id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'undo' ) );
		}
		$row  = $this->row( $id );
		$rank = $this->rank( $id );
		Services::org_units()->delete( $id, $this->actor );
		$this->made['removed'][] = $id;
		$this->dirty             = true;
		$this->touch( $row['parent_id'] );
		$again = array(
			'op'     => 'unit.create',
			'tmp'    => 'u' . $id,
			'parent' => $row['parent_id'],
			'name'   => $row['name'],
		);
		if ( '' !== $row['address'] ) {
			$again['address'] = $row['address'];
		}
		if ( $row['type_id'] > 0 && $this->org->settings->type_mode() ) {
			$again['type_id'] = $row['type_id'];
		}
		if ( $rank > 0 ) {
			$again['position'] = $rank;
		}
		$this->inverse( $again );
	}

	private function rename( array $op ): void {
		$id      = $this->ref( $op['id'] );
		$row     = $this->row( $id );
		$lang    = $this->req['text_lang'];
		$strings = Services::strings();
		$name    = is_string( $op['name'] ?? null ) ? $op['name'] : null;
		$address = is_string( $op['address'] ?? null ) ? $op['address'] : null;
		$names   = is_array( $op['names'] ?? null ) ? $op['names'] : array();
		$back    = array(
			'op' => 'unit.rename',
			'id' => $id,
		);
		$actor   = $this->actor;
		if ( Strings::writes_stored( $lang ) ) {
			list( $name, $names ) = Translations::split( $name, $names );
			if ( null !== $name ) {
				$back['name'] = $row['name'];
			}
			if ( null !== $address ) {
				$back['address'] = $row['address'];
			}
			if ( null !== $name || null !== $address ) {
				$unit = Services::org_units()->rename( $id, $name ?? $row['name'], $this->actor, $address );
				$this->wrote(
					$id,
					$unit->name !== $row['name'] || $unit->address !== $row['address'],
					array(
						'name'    => $unit->name,
						'address' => $unit->address,
					)
				);
			}
		} else {
			if ( 0 === $row['depth'] ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'root' ) );
			}
			Authorize::unit_write( $this->actor, $this->org->id, $id );
			$base = $row;
			if ( null !== $name ) {
				$back['name'] = $strings->edit_value( TextObject::LOCATION, $id, $row['name'], $lang );
			}
			$fresh_address = false;
			if ( null !== $address ) {
				$back['address'] = '' === trim( $row['address'] ) ? '' : $strings->edit_value( TextObject::LOCATION, $id, $row['address'], $lang, 'address' );
				if ( '' === trim( $row['address'] ) && '' !== trim( $address ) ) {
					$unit = Services::org_units()->rename( $id, $row['name'], $this->actor, $address );
					$this->wrote( $id, true, array( 'address' => $unit->address ) );
					$base['address'] = $unit->address;
					$fresh_address   = true;
				}
			}
			Transaction::after_commit(
				static function () use ( $id, $base, $name, $address, $lang, $actor, $fresh_address, $strings ): void {
					if ( null !== $name ) {
						$strings->save_translation( TextObject::LOCATION, $id, $base['name'], $lang, $name, $actor );
					}
					if ( null !== $address ) {
						if ( $fresh_address ) {
							$strings->created_in( TextObject::LOCATION, $id, $base['address'], $lang, $actor, 'address' );
						} else {
							$strings->save_translation( TextObject::LOCATION, $id, $base['address'], $lang, $address, $actor, 'address' );
						}
					}
				}
			);
		}
		if ( array() !== $names ) {
			$old = array();
			foreach ( array_keys( $names ) as $other ) {
				$old[ (string) $other ] = $strings->edit_value( TextObject::LOCATION, $id, $row['name'], (string) $other );
			}
			$back['names'] = $old;
			Transaction::after_commit(
				static function () use ( $id, $names, $actor ): void {
					Translations::save( TextObject::LOCATION, $id, $names, $actor );
				}
			);
		}
		$this->touch( $id );
		$this->inverse( $back );
	}

	private function archive( int $id, bool $cascade ): void {
		$row      = $this->row( $id );
		$receipts = array();
		if ( $cascade ) {
			$moved = Services::org_units()->archive_cascade( $id, $this->actor, OrgUnitService::MAX_CASCADE, $receipts );
		} else {
			$receipt  = null;
			$moved    = Services::org_units()->archive( $id, $this->actor, $receipt );
			$receipts = array( $receipt );
		}
		foreach ( $receipts as $receipt ) {
			if ( is_array( $receipt ) ) {
				$this->receipts[] = $receipt;
				$this->touch( (int) $receipt['unit_id'] );
				foreach ( (array) $receipt['moved'] as $line ) {
					$this->touch( (int) ( $line['to'] ?? 0 ) );
				}
			}
		}
		$this->report['members_moved'] += $moved;
		$this->report['people']         = true;
		$this->dirty                    = true;
		$this->touch( $row['parent_id'] );
		if ( ! $this->unarchive_queued ) {
			$this->unarchive_queued = true;
			$this->inverse(
				array(
					'op'        => 'unit.unarchive',
					'of_op_key' => $this->req['op_key'],
				)
			);
		}
	}

	private function unarchive( string $key ): void {
		if ( 1 !== preg_match( Ops::OP_KEY, $key ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'fields' ) );
		}
		$found = Store::receipt( $this->org->id, $key );
		if ( null === $found ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$done = Services::org_units()->unarchive( $found['receipt'], $this->actor );
		Store::spend( $found['id'] );
		$this->report['skipped'] = $done['skipped'];
		$this->report['people']  = true;
		$this->dirty             = true;
		$in                      = array_flip( $done['units'] );
		$tops                    = array();
		foreach ( $found['receipt'] as $receipt ) {
			$this->touch( (int) $receipt['unit_id'], (int) $receipt['parent_id'] );
			foreach ( (array) $receipt['moved'] as $line ) {
				$this->touch( (int) ( $line['to'] ?? 0 ) );
			}
			if ( ! isset( $in[ (int) $receipt['parent_id'] ] ) ) {
				$tops[ (int) $receipt['unit_id'] ] = true;
			}
		}
		foreach ( array_keys( $tops ) as $top ) {
			$this->inverse(
				array(
					'op'      => 'unit.archive',
					'id'      => $top,
					'cascade' => count( $done['units'] ) > count( $tops ),
				)
			);
		}
	}

	private function assign( array $op ): void {
		$unit = $this->unit( $op['unit'] );
		$user = isset( $op['user'] ) ? (int) $op['user'] : 0;
		if ( $user <= 0 && is_string( $op['email'] ?? null ) ) {
			$found = get_user_by( 'email', sanitize_email( $op['email'] ) );
			$user  = $found instanceof \WP_User ? (int) $found->ID : 0;
		}
		if ( $user <= 0 ) {
			DomainError::raise( ErrorCode::NOT_A_MEMBER );
		}
		$mask = MemberRole::mask_from_slugs( array_map( 'strval', (array) $op['roles'] ) );
		if ( $mask <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'roles' ) );
		}
		Services::people()->lock( $user );
		$before                 = Store::open_assignment( $this->org->id, $user, $unit );
		$row                    = Services::role_assignments()->assign( $this->org->id, $user, $unit, $mask, $this->actor, is_string( $op['starts_on'] ?? null ) ? $op['starts_on'] : null, is_string( $op['ends_on'] ?? null ) ? $op['ends_on'] : null );
		$this->report['people'] = true;
		$this->touch( $unit );
		if ( null === $before ) {
			$this->inverse(
				array(
					'op'         => 'role.revoke',
					'assignment' => $row->id,
				)
			);
			return;
		}
		$this->inverse(
			array(
				'op'        => 'role.assign',
				'unit'      => $unit,
				'user'      => $user,
				'roles'     => MemberRole::slugs( (int) $before['roles'] ),
				'starts_on' => null === $before['starts_on'] ? '' : (string) $before['starts_on'],
				'ends_on'   => null === $before['ends_on'] ? '' : (string) $before['ends_on'],
			)
		);
	}

	private function revoke( int $id ): void {
		$plain = Store::assignment( $this->org->id, $id, false );
		if ( null !== $plain ) {
			Services::people()->lock( (int) $plain['user_id'] );
		}
		$row = null === $plain ? null : Store::assignment( $this->org->id, $id );
		if ( null === $row || ! $this->in_branch( (int) $row['unit_id'] ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Services::role_assignments()->revoke( $id, $this->actor );
		$this->report['people'] = true;
		$this->touch( (int) $row['unit_id'] );
		if ( null === $row['open_slot'] ) {
			return;
		}
		$this->inverse(
			array(
				'op'        => 'role.assign',
				'unit'      => (int) $row['unit_id'],
				'user'      => (int) $row['user_id'],
				'roles'     => MemberRole::slugs( (int) $row['roles'] ),
				'starts_on' => null === $row['starts_on'] ? '' : (string) $row['starts_on'],
				'ends_on'   => null === $row['ends_on'] ? '' : (string) $row['ends_on'],
			)
		);
	}

	private function answer( int $row_id, bool $behind ): array {
		$org_id = $this->org->id;
		Services::unit_settings()->forget();
		$before = $this->start;
		if ( $this->dirty ) {
			$this->rows = Tree::rows( $org_id, true );
		}
		$ctx     = Tree::context( $this->org, $this->actor, $this->rows );
		$rev     = Tree::rev( $this->rows, $this->org->settings, $ctx['looks'], $ctx['people']['fingerprint'] );
		$changed = $this->touched;
		foreach ( $this->rows as $id => $row ) {
			$was = $before[ $id ] ?? null;
			if ( null === $was || $was['parent_id'] !== $row['parent_id'] || $was['position'] !== $row['position'] || $was['depth'] !== $row['depth'] || $was['state'] !== $row['state'] || $was['type_id'] !== $row['type_id'] || $was['seat_limit'] !== $row['seat_limit'] || $was['name'] !== $row['name'] || $was['address'] !== $row['address'] ) {
				$changed[ $id ] = true;
			}
		}
		if ( $this->report['people'] ) {
			foreach ( array_keys( $changed ) as $id ) {
				foreach ( Tree::ancestors( $this->rows, (int) $id ) as $up ) {
					$changed[ $up ] = true;
				}
			}
		}
		foreach ( $before as $id => $row ) {
			if ( ! isset( $this->rows[ $id ] ) && ! in_array( $id, $this->made['removed'], true ) ) {
				$this->made['removed'][] = $id;
			}
		}
		$visible      = Tree::visible_ids( $this->rows, $ctx['vis'], false );
		$archived     = Tree::visible_ids( $this->rows, $ctx['vis'], true );
		$ids          = array_values( array_intersect( array_values( array_unique( array_merge( $visible, $archived ) ) ), array_keys( $changed ) ) );
		$ctx['names'] = Tree::names( $this->rows, $ids );
		$lang         = $this->lang();
		$changed_out  = array(
			'units'   => Tree::unit_shapes( $this->org, $ids, $ctx ),
			'removed' => array_values( array_unique( $this->made['removed'] ) ),
		);
		if ( $this->report['settings'] ) {
			$changed_out       += Tree::kinds( $this->org, $lang );
			$changed_out       += array( 'levels' => null );
			$changed_out['org'] = Tree::org_shape( $this->org, $ctx, $lang );
		}
		$undo = $this->undo_entry();
		$out  = array(
			'rev'     => $rev,
			'ids'     => (object) $this->ids,
			'changed' => $changed_out,
			'undo'    => $undo,
		);
		if ( null === $undo ) {
			$out['undo_reason'] = '' !== $this->undo_reason ? $this->undo_reason : 'not_undoable';
		}
		if ( array() !== $this->report['moves'] ) {
			$out['impact'] = $this->move_impact( $ctx );
		}
		if ( $this->report['members_moved'] > 0 ) {
			$out['members_moved'] = $this->report['members_moved'];
		}
		if ( null !== $this->report['skipped'] ) {
			$out['skipped'] = $this->report['skipped'];
		}
		if ( $behind ) {
			$out['tree'] = array(
				'rev'   => $rev,
				'org'   => Tree::org_shape( $this->org, $ctx, $lang ),
				'units' => Tree::unit_shapes( $this->org, $visible, array( 'names' => Tree::names( $this->rows, $visible ) ) + $ctx ),
			) + Tree::kinds( $this->org, $lang );
		}
		$out['replayed'] = false;
		Store::finish(
			$row_id,
			array(
				'rev'         => $rev,
				'ids'         => $this->ids,
				'removed'     => $changed_out['removed'],
				'undo'        => $undo,
				'undo_reason' => $out['undo_reason'] ?? null,
				'created'     => $this->made['created'],
				'types_added' => $this->made['types_added'],
				'units'       => $ids,
			),
			$this->receipts
		);
		return $out;
	}

	private function undo_entry(): ?array {
		if ( '' !== $this->undo_reason || array() === $this->undo ) {
			if ( '' === $this->undo_reason ) {
				$this->undo_reason = 'not_undoable';
			}
			return null;
		}
		$ops = $this->undo;
		if ( $this->report['converted'] ) {
			$ops[] = array( 'op' => 'mode.levels' );
		}
		return array(
			'label' => $this->label(),
			'ops'   => $ops,
		);
	}

	private function move_impact( array $ctx ): array {
		$members  = Tree::subtree_members( $this->rows, $ctx['counts']['members'] ?? array() );
		$managers = array();
		foreach ( $ctx['people']['units'] as $unit_id => $list ) {
			$managers[ (int) $unit_id ] = count( $list );
		}
		$pool  = function ( int $at ): ?int {
			foreach ( array_merge( array( $at ), Tree::ancestors( $this->rows, $at ) ) as $id ) {
				if ( isset( $this->rows[ $id ] ) && null !== $this->rows[ $id ]['seat_limit'] && $this->rows[ $id ]['depth'] > 0 ) {
					return $id;
				}
			}
			return null;
		};
		$out   = array(
			'members_subtree' => 0,
			'managers_gained' => 0,
			'managers_lost'   => 0,
			'pool_from'       => null,
			'pool_to'         => null,
			'addons'          => array(),
		);
		$units = array();
		foreach ( $this->report['moves'] as $move ) {
			$out['members_subtree'] += $members[ $move['id'] ] ?? 0;
			$old                     = array_merge( array( $move['from'] ), Tree::ancestors( $this->rows, $move['from'] ) );
			$new                     = array_merge( array( $move['to'] ), Tree::ancestors( $this->rows, $move['to'] ) );
			foreach ( array_diff( $new, $old ) as $id ) {
				$out['managers_gained'] += $managers[ $id ] ?? 0;
			}
			foreach ( array_diff( $old, $new ) as $id ) {
				$out['managers_lost'] += $managers[ $id ] ?? 0;
			}
			$out['pool_from'] = $pool( $move['from'] );
			$out['pool_to']   = $pool( $move['to'] );
			$units            = array_merge( $units, Tree::subtree( $this->rows, $move['id'] ) );
		}
		$last          = end( $this->report['moves'] );
		$out['addons'] = Impact::addons(
			$this->org,
			array(
				'op'      => 'unit.move',
				'id'      => $last['id'],
				'parent'  => $last['to'],
				'type_id' => $last['type_to'],
				'expect'  => array(
					'parent'  => $last['from'],
					'type_id' => $last['type_from'],
				),
			),
			array_slice( array_values( array_unique( $units ) ), 0, OrgUnitService::MAX_CASCADE )
		);
		return $out;
	}

	private function label(): string {
		$ops   = array_values( array_filter( $this->req['ops'], static fn( array $op ): bool => 'mode.types' !== $op['op'] ) );
		$first = $ops[0] ?? array( 'op' => '' );
		$count = count( $ops );
		$name  = '';
		$id    = isset( $first['id'] ) ? ( is_int( $first['id'] ) ? $first['id'] : (int) ( $this->ids[ (string) $first['id'] ] ?? 0 ) ) : 0;
		if ( $id > 0 && isset( $this->rows[ $id ] ) ) {
			$name = (string) $this->rows[ $id ]['name'];
		}
		if ( 'unit.create' === $first['op'] && $count > 1 ) {
			/* translators: %s: number of units. */
			return sprintf( _n( 'Add %s unit', 'Add %s units', $count, 'rooster-lms' ), number_format_i18n( $count ) );
		}
		switch ( $first['op'] ) {
			case 'unit.create':
				/* translators: %s: unit name. */
				return sprintf( __( 'Add %s', 'rooster-lms' ), (string) $first['name'] );
			case 'unit.rename':
				/* translators: %s: unit name. */
				return sprintf( __( 'Rename %s', 'rooster-lms' ), $name );
			case 'unit.reorder':
				return __( 'Change the order', 'rooster-lms' );
			case 'unit.move':
				/* translators: %s: unit name. */
				return sprintf( __( 'Move %s', 'rooster-lms' ), $name );
			case 'unit.pool':
				/* translators: %s: unit name. */
				return sprintf( __( 'Seat pool of %s', 'rooster-lms' ), $name );
			case 'unit.type':
				/* translators: %s: unit name. */
				return sprintf( __( 'Change the type of %s', 'rooster-lms' ), $name );
			case 'unit.archive':
				/* translators: %s: unit name. */
				return sprintf( __( 'Archive %s', 'rooster-lms' ), $name );
			case 'unit.restore':
			case 'unit.unarchive':
				/* translators: %s: unit name. */
				return sprintf( __( 'Restore %s', 'rooster-lms' ), $name );
			case 'unit.look':
			case 'org.look':
				return _x( 'Change the look', 'UI template', 'rooster-lms' );
			case 'role.assign':
			case 'role.revoke':
			case 'org.manager':
				return __( 'Change the managers', 'rooster-lms' );
			case 'levels.set':
			case 'type.add':
			case 'type.update':
			case 'type.order':
				return __( 'Change the levels', 'rooster-lms' );
			case 'org.words':
				return __( 'Change the words', 'rooster-lms' );
			case 'org.presets':
				return __( 'Change the settings', 'rooster-lms' );
		}
		return __( 'Change the structure', 'rooster-lms' );
	}

	private function wrote( int $id, bool $changed, array $values ): void {
		if ( ! isset( $this->rows[ $id ] ) ) {
			$this->dirty = true;
			return;
		}
		$this->rows[ $id ] = $values + $this->rows[ $id ];
		if ( $changed ) {
			$this->rows[ $id ]['updated_at'] = Transaction::now();
		}
	}

	private function inverse( array $op ): void {
		array_unshift( $this->undo, $op );
	}

	private function no_undo(): void {
		$this->undo_reason = 'not_undoable';
	}

	private function settings_changed(): void {
		$this->report['settings'] = true;
		$this->org                = Services::orgs()->for_update( $this->org->id );
	}

	private function touch( int ...$ids ): void {
		foreach ( $ids as $id ) {
			if ( $id > 0 ) {
				$this->touched[ $id ] = true;
			}
		}
	}

	private function ref( $ref ): int {
		if ( is_string( $ref ) ) {
			return (int) ( $this->ids[ $ref ] ?? 0 );
		}
		return is_int( $ref ) ? $ref : 0;
	}

	private function unit( $ref ): int {
		$id = $this->ref( $ref );
		$this->row( $id );
		return $id;
	}

	private function row( int $id, bool $fresh = false ): array {
		if ( ( $fresh && $this->dirty ) || ! isset( $this->rows[ $id ] ) ) {
			$this->rows  = Tree::rows( $this->org->id, true );
			$this->dirty = false;
		}
		if ( ! isset( $this->rows[ $id ] ) || ! $this->in_branch( $id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $this->rows[ $id ];
	}

	private function rank( int $id ): int {
		$this->row( $id, true );
		return OrgUnit::ACTIVE === $this->rows[ $id ]['state'] ? (int) ( Tree::ranks( $this->rows )[ $id ] ?? 0 ) : 0;
	}

	private function children( int $parent_id ): array {
		$this->row( $parent_id, true );
		$ids = array();
		foreach ( $this->rows as $id => $row ) {
			if ( $row['parent_id'] === $parent_id && OrgUnit::ACTIVE === $row['state'] && $row['depth'] > 0 ) {
				$ids[] = $id;
			}
		}
		usort( $ids, fn( int $a, int $b ): int => array( $this->rows[ $a ]['position'], $a ) <=> array( $this->rows[ $b ]['position'], $b ) );
		return $ids;
	}

	private function levels_now( string $lang ): array {
		$out = array();
		foreach ( $this->org->settings->levels() as $level ) {
			$out[] = array(
				'depth'    => $level->depth,
				'singular' => '' === $lang ? $level->label_singular : UnitLabels::level( $this->org->id, $level->depth, false, $lang ),
				'plural'   => '' === $lang ? $level->label_plural : UnitLabels::level( $this->org->id, $level->depth, true, $lang ),
				'icon'     => $level->icon,
				'flags'    => $level->flags,
			);
		}
		return $out;
	}

	private static function levels_key( array $levels ): string {
		$out = array();
		foreach ( $levels as $level ) {
			if ( is_array( $level ) ) {
				$out[] = array( (int) ( $level['depth'] ?? 0 ), (string) ( $level['singular'] ?? '' ), (string) ( $level['plural'] ?? '' ), (int) ( $level['flags'] ?? 0 ) );
			}
		}
		return (string) wp_json_encode( $out );
	}

	private static function same( $now, $want ): bool {
		if ( is_array( $now ) || is_array( $want ) ) {
			return array_map( 'strval', (array) $now ) === array_map( 'strval', (array) $want );
		}
		if ( is_bool( $now ) ) {
			return (bool) $want === $now;
		}
		return (string) $now === (string) $want;
	}

	private function lang(): string {
		return Tree::lang( $this->req['text_lang'] );
	}
}
