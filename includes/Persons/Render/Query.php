<?php

namespace RoosterLMS\Persons\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\OrgContext;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Core\Clock;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Collate;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Persons\ApparentRoot;
use RoosterLMS\Persons\GroupState;
use RoosterLMS\Persons\LinkState;
use RoosterLMS\Persons\Person;
use RoosterLMS\Persons\PersonGroup;
use RoosterLMS\Persons\PersonLink;
use RoosterLMS\Persons\PersonState;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\Persons\Vocabulary;

defined( 'ABSPATH' ) || exit;

final class Query {

	public const CAP = 2000;

	public const MAX_RENDER = 500;

	public const TARGET_ATTRIBUTES = array(
		'committees' => PersonTarget::COMMITTEE,
		'orgs'       => PersonTarget::ORG,
		'units'      => PersonTarget::ORG_UNIT,
		'courses'    => PersonTarget::COURSE,
		'lessons'    => PersonTarget::LESSON,
		'categories' => PersonTarget::CATEGORY,
	);

	public readonly string $lang;

	public readonly bool $is_default;

	public readonly string $today;

	private array $persons = array();

	private array $groups = array();

	private array $roles = array();

	private array $org_names = array();

	private array $data = array(
		'names'      => array(),
		'roles'      => array(),
		'labels'     => array(),
		'texts'      => array(),
		'tags'       => array(),
		'committees' => array(),
		'orgs'       => array(),
		'groups'     => array(),
		'types'      => array(),
	);

	private array $course_counts = array();

	public function __construct( string $lang = '', string $today = '' ) {
		$this->lang       = '' !== $lang ? $lang : Names::display_language();
		$this->is_default = Names::default_language() === $this->lang;
		$this->today      = '' !== $today ? $today : Clock::site_today();
	}

	public function load_course_counts( array $ids ): void {
		$this->course_counts = \RoosterLMS\Persons\CourseTeachers::counts( $ids ) + $this->course_counts;
	}

	public function course_count( int $id ): int {
		return $this->course_counts[ $id ] ?? 0;
	}

	public static function source( array $a, string $block ): string {
		$source = (string) ( $a['source'] ?? 'context' );
		if ( 'context' !== $source ) {
			return $source;
		}
		$has = static fn( string $key ): bool => '' !== (string) ( $a[ $key ] ?? '' );
		if ( 'persons' === $block && $has( 'persons' ) ) {
			return 'persons';
		}
		if ( $has( 'committees' ) ) {
			return 'committees';
		}
		foreach ( array( 'orgs', 'units', 'courses', 'lessons', 'categories' ) as $key ) {
			if ( $has( $key ) && ( 'persons' === $block || 'lessons' !== $key ) ) {
				return 'persons' === $block ? 'targets' : 'owners';
			}
		}
		return $has( 'committeeTypes' ) ? 'all' : 'context';
	}

	public function context_targets( ?\WP_Block $block, bool $with_categories = false ): array {
		$out     = array();
		$item_id = Context::item_id( array(), $block );
		$unit_id = $item_id > 0 ? (int) ( Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ]->unit_id ?? 0 ) : 0;
		if ( $unit_id > 0 ) {
			$out[] = array( PersonTarget::LESSON, $unit_id );
			if ( $with_categories ) {
				foreach ( Services::category_repo()->filings( ObjectType::UNIT, array( $unit_id ) )[ $unit_id ] ?? array() as $category ) {
					$out[] = array( PersonTarget::CATEGORY, (int) $category );
				}
			}
			return $out;
		}
		$course_id = Context::course_id( array(), $block );
		if ( $course_id > 0 ) {
			$out[] = array( PersonTarget::COURSE, $course_id );
			if ( $with_categories ) {
				foreach ( Services::category_repo()->filings( ObjectType::COURSE, array( $course_id ) )[ $course_id ] ?? array() as $category ) {
					$out[] = array( PersonTarget::CATEGORY, (int) $category );
				}
			}
			return $out;
		}
		foreach ( array( CategoryTaxonomy::COURSE, CategoryTaxonomy::LESSON ) as $taxonomy ) {
			$category = Context::category_id( array(), null, $taxonomy );
			if ( $category > 0 ) {
				return array( array( PersonTarget::CATEGORY, $category ) );
			}
		}
		$post_id = self::context_post_id( $block );
		if ( $post_id > 0 && PostTypes::COURSE !== get_post_type( $post_id ) ) {
			$portal = has_block( 'rooster-lms/org-portal', $post_id );
			$org_id = 0;
			if ( $portal && is_user_logged_in() ) {
				$org    = OrgContext::resolve();
				$org_id = null !== $org ? (int) $org->org->id : 0;
			}
			$groups = $this->groups_on_page( $post_id );
			if ( $portal ) {
				$groups = $this->owned_by_org( $groups, $org_id );
			}
			foreach ( $groups as $group ) {
				$out[] = array( PersonTarget::COMMITTEE, $group->id );
			}
			if ( array() !== $out ) {
				return $out;
			}
			if ( $org_id > 0 ) {
				return array( array( PersonTarget::ORG, $org_id ) );
			}
		}
		return array();
	}

	private function owned_by_org( array $groups, int $org_id ): array {
		if ( $org_id <= 0 || array() === $groups ) {
			return array();
		}
		$unit_ids = array();
		foreach ( $groups as $group ) {
			if ( PersonTarget::ORG_UNIT->value === $group->owner_type ) {
				$unit_ids[] = $group->owner_id;
			}
		}
		$units = array() !== $unit_ids ? Services::org_unit_repo()->get_many( $unit_ids ) : array();
		return array_values(
			array_filter(
				$groups,
				static fn( PersonGroup $g ): bool => ( PersonTarget::ORG->value === $g->owner_type && $g->owner_id === $org_id )
					|| ( PersonTarget::ORG_UNIT->value === $g->owner_type && isset( $units[ $g->owner_id ] ) && (int) $units[ $g->owner_id ]->org_id === $org_id )
			)
		);
	}

	public static function context_post_id( ?\WP_Block $block ): int {
		$id = null !== $block && isset( $block->context['postId'] ) ? (int) $block->context['postId'] : 0;
		if ( $id <= 0 && is_singular() ) {
			$id = (int) get_queried_object_id();
		}
		return max( 0, $id );
	}

	public function groups_on_page( int $post_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE page_id = %d AND state = %d ORDER BY owner_type, owner_id, position, id', Db::table( 'person_groups' ), $post_id, GroupState::ACTIVE->value ) as $row ) {
			$group                      = PersonGroup::from_row( $row );
			$this->groups[ $group->id ] = $group;
			$out[]                      = $group;
		}
		return $out;
	}

	public function targets( array $a, ?array $context = null ): array {
		$types = Attributes::ids( (string) ( $a['committeeTypes'] ?? '' ) );
		$named = null !== $context ? $context : $this->named_targets( $a );
		if ( ! empty( $a['subtree'] ) ) {
			$named = $this->with_subtrees( $named );
		}
		$with_groups = ! empty( $a['includeCommittees'] ) || array() !== $types;
		$owned       = $with_groups ? $this->owned_groups( $named, $types, array( GroupState::ACTIVE ) ) : array();
		$out         = array();
		foreach ( $named as $ref ) {
			if ( array() === $types ) {
				$out[] = $ref;
			}
			foreach ( $owned[ $ref[0]->value . ':' . $ref[1] ] ?? array() as $group ) {
				$out[] = array( PersonTarget::COMMITTEE, $group->id );
			}
		}
		return self::unique_refs( $out );
	}

	public function named_targets( array $a ): array {
		$named = array();
		foreach ( self::TARGET_ATTRIBUTES as $key => $type ) {
			if ( PersonTarget::COMMITTEE === $type ) {
				continue;
			}
			foreach ( self::canonical( $key, Attributes::ids( (string) ( $a[ $key ] ?? '' ) ) ) as $id ) {
				$named[] = array( $type, $id );
			}
		}
		return $this->visible_targets( $named );
	}

	public function owned_groups( array $owners, array $types, array $states ): array {
		$by_type = array();
		foreach ( $owners as $ref ) {
			if ( $ref[0]->can_own() ) {
				$by_type[ $ref[0]->value ][] = $ref[1];
			}
		}
		$out = array();
		foreach ( $by_type as $type => $ids ) {
			foreach ( Services::person_repo()->groups_of( (int) $type, $ids, $states, $types ) as $group ) {
				$this->groups[ $group->id ]                           = $group;
				$out[ $group->owner_type . ':' . $group->owner_id ][] = $group;
			}
		}
		return $out;
	}

	public function committees( array $a, ?\WP_Block $block ): array {
		$types  = Attributes::ids( (string) ( $a['committeeTypes'] ?? '' ) );
		$source = self::source( $a, 'person-groups' );
		$groups = array();
		if ( 'committees' === $source ) {
			foreach ( Services::person_repo()->groups( Attributes::ids( (string) $a['committees'] ) ) as $group ) {
				if ( GroupState::ARCHIVED !== $group->state && ( array() === $types || in_array( $group->type_id, $types, true ) ) ) {
					$groups[] = $group;
				}
			}
		} elseif ( 'all' === $source ) {
			$groups = array() !== $types ? Services::person_repo()->groups_of_types( $types, array( GroupState::ACTIVE ) ) : $this->all_groups();
		} else {
			$owners = 'owners' === $source ? $this->visible_targets( $this->owner_refs( $a ) ) : $this->context_owners( $block );
			if ( ! empty( $a['subtree'] ) ) {
				$owners = $this->with_subtrees( $owners );
			}
			foreach ( $owners as $ref ) {
				if ( PersonTarget::COMMITTEE === $ref[0] ) {
					$group = $this->groups[ $ref[1] ] ?? null;
					if ( null !== $group && ( array() === $types || in_array( $group->type_id, $types, true ) ) ) {
						$groups[] = $group;
					}
				}
			}
			$owned = $this->owned_groups( $owners, $types, array( GroupState::ACTIVE ) );
			foreach ( $owners as $ref ) {
				foreach ( $owned[ $ref[0]->value . ':' . $ref[1] ] ?? array() as $group ) {
					$groups[] = $group;
				}
			}
		}
		$seen = array();
		$out  = array();
		foreach ( $groups as $group ) {
			if ( isset( $seen[ $group->id ] ) || $this->group_above_root( $group ) ) {
				continue;
			}
			$seen[ $group->id ]         = true;
			$this->groups[ $group->id ] = $group;
			$out[]                      = $group;
		}
		if ( 'name' === ( $a['committeeOrder'] ?? 'manual' ) ) {
			$names = $this->group_names( array_map( static fn( PersonGroup $g ): int => $g->id, $out ) );
			$out   = Collate::sort( $out, static fn( PersonGroup $g ): string => (string) ( $names[ $g->id ] ?? $g->name ), $this->lang );
		}
		return $out;
	}

	private function owner_refs( array $a ): array {
		$out = array();
		foreach ( array( 'orgs', 'units', 'courses', 'categories' ) as $key ) {
			foreach ( self::canonical( $key, Attributes::ids( (string) ( $a[ $key ] ?? '' ) ) ) as $id ) {
				$out[] = array( self::TARGET_ATTRIBUTES[ $key ], $id );
			}
		}
		return $out;
	}

	public static function canonical( string $key, array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		$map = match ( $key ) {
			'courses' => Services::course_repo()->ids_for_posts( $ids ),
			'lessons' => Services::unit_repo()->ids_for_posts( $ids ),
			'categories' => Services::category_repo()->ids_for_terms( $ids ),
			default => array_combine( $ids, $ids ),
		};
		$out = array();
		foreach ( $ids as $id ) {
			$canonical = (int) ( $map[ $id ] ?? 0 );
			if ( $canonical > 0 && ! in_array( $canonical, $out, true ) ) {
				$out[] = $canonical;
			}
		}
		return $out;
	}

	private function context_owners( ?\WP_Block $block ): array {
		$out = array();
		foreach ( $this->context_targets( $block ) as $ref ) {
			if ( PersonTarget::LESSON === $ref[0] ) {
				$course = Context::course_id( array(), $block );
				if ( $course > 0 ) {
					$out[] = array( PersonTarget::COURSE, $course );
				}
				continue;
			}
			$out[] = $ref;
		}
		return $out;
	}

	private function all_groups(): array {
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE state = %d ORDER BY owner_type, owner_id, position, id LIMIT %d', Db::table( 'person_groups' ), GroupState::ACTIVE->value, self::CAP ) as $row ) {
			$out[] = PersonGroup::from_row( $row );
		}
		return $out;
	}

	private function group_above_root( PersonGroup $group ): bool {
		$owner = $group->owner();
		return null !== $owner && ApparentRoot::above( $owner, $group->owner_id );
	}

	public function visible_targets( array $refs ): array {
		$ids = array();
		foreach ( $refs as $ref ) {
			$ids[ $ref[0]->value ][] = $ref[1];
		}
		$ok = array();
		foreach ( $ids as $type => $list ) {
			switch ( PersonTarget::from( (int) $type ) ) {
				case PersonTarget::ORG:
					foreach ( Services::org_repo()->get_many( $list ) as $id => $org ) {
						$ok[ $type . ':' . $id ] = $org->is_active();
					}
					break;
				case PersonTarget::ORG_UNIT:
					$units = Services::org_unit_repo()->get_many( $list );
					$orgs  = Services::org_repo()->get_many( array_map( static fn( $u ): int => (int) $u->org_id, $units ) );
					foreach ( $units as $id => $unit ) {
						$ok[ $type . ':' . $id ] = $unit->is_active() && ( $orgs[ $unit->org_id ] ?? null )?->is_active();
					}
					break;
				case PersonTarget::COURSE:
					foreach ( Services::course_repo()->get_many( $list ) as $id => $course ) {
						$ok[ $type . ':' . $id ] = $course->is_active();
					}
					break;
				case PersonTarget::CATEGORY:
					foreach ( Services::category_repo()->get_many( $list ) as $id => $category ) {
						$ok[ $type . ':' . $id ] = $category->is_active();
					}
					break;
				case PersonTarget::LESSON:
					foreach ( array_keys( Services::unit_repo()->get_many( $list ) ) as $id ) {
						$ok[ $type . ':' . $id ] = true;
					}
					break;
				case PersonTarget::COMMITTEE:
					foreach ( Services::person_repo()->groups( $list ) as $id => $group ) {
						$this->groups[ $id ]     = $group;
						$ok[ $type . ':' . $id ] = GroupState::ARCHIVED !== $group->state;
					}
					break;
			}
		}
		$out = array();
		foreach ( $refs as $ref ) {
			if ( ! empty( $ok[ $ref[0]->value . ':' . $ref[1] ] ) && ( PersonTarget::COMMITTEE === $ref[0] || ! ApparentRoot::above( $ref[0], $ref[1] ) ) ) {
				$out[] = $ref;
			}
		}
		return $out;
	}

	private function with_subtrees( array $refs ): array {
		$out = array();
		foreach ( $refs as $ref ) {
			$out[] = $ref;
			if ( PersonTarget::CATEGORY === $ref[0] ) {
				foreach ( Services::category_repo()->subtree_ids( $ref[1] ) as $id ) {
					$out[] = array( PersonTarget::CATEGORY, (int) $id );
				}
			} elseif ( PersonTarget::ORG_UNIT === $ref[0] ) {
				foreach ( Services::org_unit_repo()->descendant_ids( $ref[1] ) as $id ) {
					$out[] = array( PersonTarget::ORG_UNIT, (int) $id );
				}
			}
		}
		return self::unique_refs( $out );
	}

	public static function unique_refs( array $refs ): array {
		$seen = array();
		$out  = array();
		foreach ( $refs as $ref ) {
			$key = $ref[0]->value . ':' . $ref[1];
			if ( $ref[1] > 0 && ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$out[]        = $ref;
			}
		}
		return $out;
	}

	public function persons_block( array $a, ?\WP_Block $block ): array {
		$source  = self::source( $a, 'persons' );
		$entries = array();
		if ( 'persons' === $source ) {
			$entries = $this->hand_picked( Attributes::ids( (string) $a['persons'] ), $a );
		} elseif ( 'all' === $source && '' === (string) $a['committeeTypes'] ) {
			$entries = $this->everyone( $a );
		} else {
			if ( 'all' === $source ) {
				$refs = array();
				foreach ( Services::person_repo()->groups_of_types( Attributes::ids( (string) $a['committeeTypes'] ), array( GroupState::ACTIVE ) ) as $group ) {
					if ( ! $this->group_above_root( $group ) ) {
						$this->groups[ $group->id ] = $group;
						$refs[]                     = array( PersonTarget::COMMITTEE, $group->id );
					}
				}
			} elseif ( 'committees' === $source ) {
				$refs  = array();
				$types = Attributes::ids( (string) $a['committeeTypes'] );
				foreach ( $this->visible_targets( array_map( static fn( int $id ): array => array( PersonTarget::COMMITTEE, $id ), Attributes::ids( (string) $a['committees'] ) ) ) as $ref ) {
					$group = $this->groups[ $ref[1] ] ?? null;
					if ( null !== $group && ! $this->group_above_root( $group ) && ( array() === $types || in_array( $group->type_id, $types, true ) ) ) {
						$refs[] = $ref;
					}
				}
			} elseif ( 'context' === $source ) {
				$context = $this->context_targets( $block, ! empty( $a['withCategories'] ) );
				$refs    = \RoosterLMS\Persons\LinkedTargets::any( $context ) ? $this->targets( $a, $context ) : array();
			} else {
				$named = $this->named_targets( $a );
				$refs  = $this->targets( $a, ! empty( $a['withCategories'] ) ? self::with_categories( $named ) : $named );
			}
			$entries = $this->match( $refs, $a );
		}
		return $this->order( $entries, (string) $a['orderBy'], ! in_array( $a['showFormer'] ?? 'no', array( 'mixed' ), true ) );
	}

	private static function with_categories( array $refs ): array {
		$out = array();
		foreach ( $refs as $ref ) {
			$out[] = $ref;
			$type  = PersonTarget::COURSE === $ref[0] ? ObjectType::COURSE : ( PersonTarget::LESSON === $ref[0] ? ObjectType::UNIT : null );
			if ( null !== $type ) {
				foreach ( Services::category_repo()->filings( $type, array( $ref[1] ) )[ $ref[1] ] ?? array() as $category ) {
					$out[] = array( PersonTarget::CATEGORY, (int) $category );
				}
			}
		}
		return self::unique_refs( $out );
	}

	public function members( array $groups, array $a ): array {
		$refs = array();
		foreach ( $groups as $group ) {
			$this->groups[ $group->id ] = $group;
			$refs[]                     = array( PersonTarget::COMMITTEE, $group->id );
		}
		$rows = $this->link_rows( $refs, ! empty( $a['showOrganisation'] ) );
		$out  = array();
		foreach ( $groups as $group ) {
			$own               = array_values( array_filter( $rows, static fn( array $r ): bool => $r['link']->target_id === $group->id ) );
			$out[ $group->id ] = $this->order( $this->entries( $own, $a ), (string) $a['orderBy'], ! in_array( $a['showFormer'] ?? 'no', array( 'mixed' ), true ) );
		}
		return $out;
	}

	public function match( array $refs, array $a ): array {
		return $this->entries( $this->link_rows( $refs, ! empty( $a['showOrganisation'] ) ), $a );
	}

	private function link_rows( array $refs, bool $with_orgs ): array {
		unset( $with_orgs );
		$refs = self::unique_refs( $refs );
		if ( array() === $refs ) {
			return array();
		}
		global $wpdb;
		$by_type = array();
		foreach ( $refs as $ref ) {
			$by_type[ $ref[0]->value ][] = $ref[1];
		}
		$where = array();
		foreach ( $by_type as $type => $ids ) {
			$where[] = SqlPart::of( '(' )->add( SqlPart::of( 'l.target_type = %d', $type ) )->add( SqlPart::and_in( 'l.target_id', $ids ) )->add( ')' );
		}
		$sql = SqlPart::of(
			'SELECT p.*, l.id AS lk_id, l.target_type AS lk_target_type, l.target_id AS lk_target_id, l.role_id AS lk_role_id, l.label AS lk_label, l.position AS lk_position, l.starts_on AS lk_starts_on, l.ends_on AS lk_ends_on, l.state AS lk_state, l.created_at AS lk_created_at,
				r.name AS rl_role_name, r.position AS rl_role_rank,
				g.id AS g_id, g.slug AS g_slug, g.type_id AS g_type_id, g.owner_type AS g_owner_type, g.owner_id AS g_owner_id, g.page_id AS g_page_id, g.name AS g_name, g.position AS g_position, g.state AS g_state,
				o.name AS rl_org_name, o.status AS rl_org_status
			FROM %i l
			JOIN %i p ON p.id = l.person_id AND p.state = %d
			LEFT JOIN %i r ON r.id = l.role_id
			LEFT JOIN %i g ON l.target_type = %d AND g.id = l.target_id
			LEFT JOIN %i o ON o.id = p.org_id
			WHERE l.state = %d AND ( l.target_type <> %d OR g.state IN ( %d, %d ) )',
			Db::table( 'person_links' ),
			Db::table( 'persons' ),
			PersonState::PUBLISHED->value,
			Db::table( 'person_roles' ),
			Db::table( 'person_groups' ),
			PersonTarget::COMMITTEE->value,
			Db::table( 'orgs' ),
			LinkState::ACTIVE->value,
			PersonTarget::COMMITTEE->value,
			GroupState::ACTIVE->value,
			GroupState::HIDDEN->value
		);
		$rows  = Db::rows( $sql->add( ' AND ( ' )->add( SqlPart::join( ' OR ', $where ) )->add( ' ) ' )->add( SqlPart::of( 'ORDER BY l.position, l.id LIMIT %d', self::CAP * 2 ) ) );
		$order = array();
		foreach ( $refs as $i => $ref ) {
			$order[ $ref[0]->value . ':' . $ref[1] ] = $i;
		}
		$out = array();
		foreach ( $rows as $row ) {
			$link = PersonLink::from_row(
				array(
					'id'          => $row['lk_id'],
					'person_id'   => $row['id'],
					'target_type' => $row['lk_target_type'],
					'target_id'   => $row['lk_target_id'],
					'role_id'     => $row['lk_role_id'],
					'label'       => $row['lk_label'],
					'position'    => $row['lk_position'],
					'starts_on'   => $row['lk_starts_on'],
					'ends_on'     => $row['lk_ends_on'],
					'state'       => $row['lk_state'],
					'created_at'  => $row['lk_created_at'],
				)
			);
			if ( null === $link ) {
				continue;
			}
			$person = $this->remember_person( $row, true );
			if ( $link->role_id > 0 && null !== $row['rl_role_name'] ) {
				$this->roles[ $link->role_id ] = array(
					'name' => (string) $row['rl_role_name'],
					'rank' => (int) $row['rl_role_rank'],
				);
			}
			if ( null !== $row['g_id'] && ! isset( $this->groups[ (int) $row['g_id'] ] ) ) {
				$this->groups[ (int) $row['g_id'] ] = PersonGroup::from_row(
					array(
						'id'         => $row['g_id'],
						'slug'       => $row['g_slug'],
						'type_id'    => $row['g_type_id'],
						'owner_type' => $row['g_owner_type'],
						'owner_id'   => $row['g_owner_id'],
						'page_id'    => $row['g_page_id'],
						'name'       => $row['g_name'],
						'position'   => $row['g_position'],
						'state'      => $row['g_state'],
					)
				);
			}
			$out[] = array(
				'link'   => $link,
				'person' => $person,
				'rank'   => $order[ $link->target_type->value . ':' . $link->target_id ] ?? PHP_INT_MAX,
			);
		}
		usort( $out, static fn( array $x, array $y ): int => array( $x['rank'], $x['link']->position, $x['link']->id ) <=> array( $y['rank'], $y['link']->position, $y['link']->id ) );
		return array_map(
			static fn( array $r ): array => array(
				'link'   => $r['link'],
				'person' => $r['person'],
			),
			$out
		);
	}

	private function remember_person( array $row, bool $with_orgs ): Person {
		$id = (int) $row['id'];
		if ( ! isset( $this->persons[ $id ] ) ) {
			$this->persons[ $id ] = Person::from_row( $row );
		}
		if ( $with_orgs && null !== ( $row['rl_org_name'] ?? null ) && OrgStatus::ACTIVE->value === (int) $row['rl_org_status'] && null !== $this->persons[ $id ]->org_id ) {
			$this->org_names[ $id ] = (string) $row['rl_org_name'];
		}
		return $this->persons[ $id ];
	}

	private function entries( array $rows, array $a ): array {
		$former_too = 'no' !== ( $a['showFormer'] ?? 'no' );
		$roles      = Attributes::ids( (string) ( $a['roles'] ?? '' ) );
		$kept       = array();
		$persons    = array();
		foreach ( $rows as $row ) {
			$link = $row['link'];
			if ( ! $link->is_current( $this->today ) && ! ( $former_too && $link->is_former( $this->today ) && ( null === $link->starts_on || $link->starts_on <= $this->today ) ) ) {
				continue;
			}
			if ( array() !== $roles && ! in_array( $link->role_id, $roles, true ) ) {
				continue;
			}
			$kept[]                        = $link;
			$persons[ $row['person']->id ] = $row['person'];
		}
		$kept = ApparentRoot::visible( $kept );
		$tags = Attributes::ids( (string) ( $a['specialities'] ?? '' ) );
		if ( array() !== $tags ) {
			$have = $this->load_tags( array_keys( $persons ) );
			$kept = array_values( array_filter( $kept, static fn( PersonLink $l ): bool => array() !== array_intersect( $tags, array_keys( $have[ $l->person_id ] ?? array() ) ) ) );
		}
		$out = array();
		foreach ( $kept as $link ) {
			$id = $link->person_id;
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array(
					'person' => $persons[ $id ],
					'links'  => array(),
					'former' => true,
				);
			}
			$out[ $id ]['links'][] = $link;
			if ( $link->is_current( $this->today ) ) {
				$out[ $id ]['former'] = false;
			}
		}
		return array_values( $out );
	}

	private function hand_picked( array $ids, array $a ): array {
		if ( array() === $ids ) {
			return array();
		}
		$rows = $this->person_rows( SqlPart::and_in( 'p.id', $ids ), ! empty( $a['showOrganisation'] ), SqlPart::of( '' ) );
		$out  = array();
		foreach ( $ids as $id ) {
			if ( isset( $rows[ $id ] ) ) {
				$out[ $id ] = $rows[ $id ];
			}
		}
		return $this->filter_unlinked( $out, $a );
	}

	private function everyone( array $a ): array {
		global $wpdb;
		return $this->filter_unlinked( $this->person_rows( SqlPart::of( '' ), ! empty( $a['showOrganisation'] ), SqlPart::of( ' ORDER BY p.name_key, p.id LIMIT %d', self::CAP ) ), $a );
	}

	private function person_rows( SqlPart $where, bool $with_orgs, SqlPart $tail ): array {
		global $wpdb;
		$sql = $with_orgs
			? SqlPart::of( 'SELECT p.*, o.name AS rl_org_name, o.status AS rl_org_status FROM %i p LEFT JOIN %i o ON o.id = p.org_id WHERE p.state = %d', Db::table( 'persons' ), Db::table( 'orgs' ), PersonState::PUBLISHED->value )
			: SqlPart::of( 'SELECT p.* FROM %i p WHERE p.state = %d', Db::table( 'persons' ), PersonState::PUBLISHED->value );
		$out = array();
		foreach ( Db::rows( $sql->add( $where )->add( $tail ) ) as $row ) {
			$person             = $this->remember_person( $row, $with_orgs );
			$out[ $person->id ] = array(
				'person' => $person,
				'links'  => array(),
				'former' => false,
			);
		}
		return $out;
	}

	private function drop_above_root( array $entries ): array {
		if ( array() === $entries || null === ApparentRoot::node() ) {
			return $entries;
		}
		global $wpdb;
		$links = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT * FROM %i WHERE state = %d', Db::table( 'person_links' ), LinkState::ACTIVE->value )->add( SqlPart::and_in( 'person_id', array_keys( $entries ) ) ) ) as $row ) {
			$link = PersonLink::from_row( $row );
			if ( null !== $link ) {
				$links[] = $link;
			}
		}
		$linked  = array();
		$visible = array();
		foreach ( $links as $link ) {
			$linked[ $link->person_id ] = true;
		}
		foreach ( ApparentRoot::visible( $links ) as $link ) {
			$visible[ $link->person_id ] = true;
		}
		return array_filter( $entries, static fn( array $e ): bool => ! isset( $linked[ $e['person']->id ] ) || isset( $visible[ $e['person']->id ] ) );
	}

	private function filter_unlinked( array $entries, array $a ): array {
		$entries = $this->drop_above_root( $entries );
		$roles   = Attributes::ids( (string) ( $a['roles'] ?? '' ) );
		if ( array() !== $roles && array() !== $entries ) {
			global $wpdb;
			$with = array();
			foreach ( Db::rows( SqlPart::of( 'SELECT person_id, starts_on, ends_on FROM %i WHERE state = %d', Db::table( 'person_links' ), LinkState::ACTIVE->value )->add( SqlPart::and_in( 'role_id', $roles ) )->add( SqlPart::and_in( 'person_id', array_keys( $entries ) ) ) ) as $row ) {
				$start = PersonLink::date( $row['starts_on'] );
				$end   = PersonLink::date( $row['ends_on'] );
				if ( ( null === $start || $start <= $this->today ) && ( null === $end || $end >= $this->today ) ) {
					$with[ (int) $row['person_id'] ] = true;
				}
			}
			$entries = array_intersect_key( $entries, $with );
		}
		$tags = Attributes::ids( (string) ( $a['specialities'] ?? '' ) );
		if ( array() !== $tags && array() !== $entries ) {
			$have    = $this->load_tags( array_keys( $entries ) );
			$entries = array_filter( $entries, static fn( array $e ): bool => array() !== array_intersect( $tags, array_keys( $have[ $e['person']->id ] ?? array() ) ) );
		}
		return array_values( $entries );
	}

	public function order( array $entries, string $order_by, bool $former_last = true ): array {
		$entries = array_slice( $entries, 0, self::CAP );
		if ( 'name' === $order_by && count( $entries ) > 1 ) {
			$names   = $this->names( array_map( static fn( array $e ): int => $e['person']->id, $entries ) );
			$written = 'written' === Settings::get( 'person_name_order' );
			$lang    = $this->lang;
			usort( $entries, static fn( array $x, array $y ): int => Person::compare_names( $names[ $x['person']->id ], $names[ $y['person']->id ], $written, $lang ) );
		} elseif ( 'role' === $order_by ) {
			$index = array();
			foreach ( $entries as $i => $e ) {
				$index[ $e['person']->id ] = array( $this->best_rank( $e['links'] ), $i );
			}
			usort( $entries, static fn( array $x, array $y ): int => $index[ $x['person']->id ] <=> $index[ $y['person']->id ] );
		}
		if ( ! $former_last ) {
			return array_values( $entries );
		}
		$current = array_values( array_filter( $entries, static fn( array $e ): bool => ! $e['former'] ) );
		$former  = array_values( array_filter( $entries, static fn( array $e ): bool => $e['former'] ) );
		return array_merge( $current, $former );
	}

	public function best_rank( array $links ): int {
		$best = PHP_INT_MAX;
		foreach ( $links as $link ) {
			if ( $link->role_id > 0 && isset( $this->roles[ $link->role_id ] ) ) {
				$best = min( $best, $this->roles[ $link->role_id ]['rank'] );
			}
		}
		return $best;
	}

	public function best_role( array $links ): int {
		$best = 0;
		$rank = PHP_INT_MAX;
		foreach ( $links as $link ) {
			if ( $link->role_id > 0 && isset( $this->roles[ $link->role_id ] ) && $this->roles[ $link->role_id ]['rank'] < $rank ) {
				$rank = $this->roles[ $link->role_id ]['rank'];
				$best = $link->role_id;
			}
		}
		return $best;
	}

	public function load( array $entries, array $a ): void {
		$ids = array();
		foreach ( $entries as $e ) {
			$ids[ $e['person']->id ] = true;
		}
		$ids = array_keys( $ids );
		if ( array() === $ids ) {
			return;
		}
		$links = array();
		foreach ( $entries as $e ) {
			foreach ( $e['links'] as $link ) {
				$links[] = $link;
			}
		}
		if ( ! empty( $a['showSummary'] ) ) {
			$texts = Services::person_texts()->texts( $ids, $this->lang );
			foreach ( $texts as $id => $text ) {
				$this->data['texts'][ (int) $id ] = $text;
			}
		}
		if ( 'none' !== ( $a['photoShape'] ?? 'circle' ) && ( ! isset( $a['showPhoto'] ) || ! empty( $a['showPhoto'] ) ) ) {
			$this->prime_photos( $ids );
		}
		$tags       = ! empty( $a['showSpecialities'] ) ? $this->load_tags( $ids ) : array();
		$committees = ! empty( $a['showCommittees'] ) ? $this->committee_rows( $ids ) : array();
		if ( ! $this->is_default ) {
			$sets = array( array( TextObject::PERSON, $this->name_defaults( $ids ) ) );
			if ( ! empty( $a['showRole'] ) ) {
				$sets = array_merge( $sets, $this->link_text_sets( $links ) );
			}
			$all = array();
			foreach ( $tags as $list ) {
				$all += $list;
			}
			$sets[] = array( Vocabulary::TAG->text_object(), self::single_field( $all ) );
			$group  = array();
			foreach ( array_unique( array_merge( array(), ...array_values( $committees ) ) ) as $gid ) {
				$group[ $gid ] = array( 'name' => $this->groups[ $gid ]->name );
			}
			$sets[] = array( TextObject::PERSON_GROUP, $group );
			if ( ! empty( $a['showOrganisation'] ) ) {
				$orgs = array();
				foreach ( $ids as $id ) {
					$org = $this->persons[ $id ]->org_id ?? null;
					if ( null !== $org && isset( $this->org_names[ $id ] ) ) {
						$orgs[ $org ] = $this->org_names[ $id ];
					}
				}
				$sets[] = array( TextObject::ORG, self::single_field( $orgs ) );
			}
			$this->prime_texts( $sets );
		}
		$this->names( $ids );
		if ( ! empty( $a['showRole'] ) ) {
			$this->role_names( $links );
			$this->labels( $links );
		}
		if ( ! empty( $a['showSpecialities'] ) ) {
			$this->tag_names( $ids );
		}
		if ( ! empty( $a['showCommittees'] ) ) {
			$this->committee_texts( $ids, $committees );
		}
		if ( ! empty( $a['showOrganisation'] ) ) {
			$this->organisations( $ids );
		}
	}

	public function prime_texts( array $sets ): void {
		if ( $this->is_default ) {
			return;
		}
		$sets = array_values( array_filter( $sets, static fn( array $set ): bool => array() !== $set[1] ) );
		if ( array() !== $sets ) {
			Services::strings()->prime_many( $sets, $this->lang );
		}
	}

	public static function single_field( array $names ): array {
		return array_map( static fn( $text ): array => array( '' => (string) $text ), $names );
	}

	public function name_defaults( array $ids ): array {
		$need = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $this->data['names'][ $id ] ) && isset( $this->persons[ $id ] ) ) {
				$p           = $this->persons[ $id ];
				$need[ $id ] = array(
					'given_name'  => $p->given_name,
					'family_name' => $p->family_name,
					'honorific'   => $p->honorific,
					'headline'    => $p->headline,
				);
			}
		}
		return $need;
	}

	public function link_text_sets( array $links ): array {
		$roles  = array();
		$labels = array();
		foreach ( $links as $link ) {
			if ( $link->role_id > 0 && isset( $this->roles[ $link->role_id ] ) ) {
				$roles[ $link->role_id ] = $this->roles[ $link->role_id ]['name'];
			}
			if ( '' !== $link->label ) {
				$labels[ $link->id ] = $link->label;
			}
		}
		return array(
			array( Vocabulary::ROLE->text_object(), self::single_field( $roles ) ),
			array( TextObject::PERSON_LINK, self::single_field( $labels ) ),
		);
	}

	public function names( array $ids ): array {
		$need = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $this->data['names'][ $id ] ) && isset( $this->persons[ $id ] ) ) {
				$p           = $this->persons[ $id ];
				$need[ $id ] = array(
					'given_name'  => $p->given_name,
					'family_name' => $p->family_name,
					'honorific'   => $p->honorific,
					'headline'    => $p->headline,
				);
			}
		}
		if ( array() !== $need ) {
			$found   = $this->is_default ? $need : Services::strings()->get_many_fields( TextObject::PERSON, $need, $this->lang );
			$default = Names::default_language();
			foreach ( $need as $id => $defaults ) {
				$row                        = $found[ $id ] ?? $defaults;
				$same                       = $row['given_name'] === $defaults['given_name'] && $row['family_name'] === $defaults['family_name'];
				$row['lang']                = ! $this->is_default && $same && 1 === preg_match( '/[^\x00-\x7F]/', $defaults['given_name'] . $defaults['family_name'] ) ? $default : '';
				$row['hl_lang']             = ! $this->is_default && '' !== $defaults['headline'] && $row['headline'] === $defaults['headline'] && 1 === preg_match( '/[^\x00-\x7F]/', $defaults['headline'] ) ? $default : '';
				$this->data['names'][ $id ] = $row;
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( $this->data['names'][ $id ] ) ) {
				$out[ $id ] = $this->data['names'][ $id ];
			}
		}
		return $out;
	}

	public function link_names( array $links ): void {
		$this->role_names( $links );
		$this->labels( $links );
	}

	private function role_names( array $links ): void {
		$need = array();
		foreach ( $links as $link ) {
			if ( $link->role_id > 0 && isset( $this->roles[ $link->role_id ] ) && ! isset( $this->data['roles'][ $link->role_id ] ) ) {
				$need[ $link->role_id ] = $this->roles[ $link->role_id ]['name'];
			}
		}
		if ( array() === $need ) {
			return;
		}
		$found = $this->is_default ? $need : Services::strings()->translate_many( Vocabulary::ROLE->text_object(), $need, $this->lang );
		foreach ( $need as $id => $name ) {
			$this->data['roles'][ $id ] = (string) ( $found[ $id ] ?? $name );
		}
	}

	private function labels( array $links ): void {
		$need = array();
		foreach ( $links as $link ) {
			if ( '' !== $link->label && ! isset( $this->data['labels'][ $link->id ] ) ) {
				$need[ $link->id ] = $link->label;
			}
		}
		if ( array() === $need ) {
			return;
		}
		$found = $this->is_default ? $need : Services::strings()->translate_many( TextObject::PERSON_LINK, $need, $this->lang );
		foreach ( $need as $id => $label ) {
			$this->data['labels'][ $id ] = (string) ( $found[ $id ] ?? $label );
		}
	}

	public function badges( array $links ): array {
		$out = array();
		foreach ( $links as $link ) {
			$text = '' !== $link->label ? (string) ( $this->data['labels'][ $link->id ] ?? $link->label ) : ( $link->role_id > 0 ? (string) ( $this->data['roles'][ $link->role_id ] ?? $this->roles[ $link->role_id ]['name'] ?? '' ) : '' );
			if ( '' !== $text && ! in_array( $text, $out, true ) ) {
				$out[] = $text;
			}
		}
		return $out;
	}

	public function role_name( int $role_id ): string {
		if ( ! isset( $this->data['roles'][ $role_id ] ) && isset( $this->roles[ $role_id ] ) ) {
			$this->role_names(
				array(
					new PersonLink( 0, 0, PersonTarget::COMMITTEE, 0, $role_id, '', 0, null, null, LinkState::ACTIVE, '' ),
				)
			);
		}
		return (string) ( $this->data['roles'][ $role_id ] ?? '' );
	}

	public function text( int $person_id ): ?array {
		return $this->data['texts'][ $person_id ] ?? null;
	}

	private function prime_photos( array $ids ): void {
		$photos = array();
		$users  = array();
		foreach ( $ids as $id ) {
			$p = $this->persons[ $id ] ?? null;
			if ( null === $p ) {
				continue;
			}
			if ( null !== $p->photo_id ) {
				$photos[] = $p->photo_id;
			} elseif ( null !== $p->user_id ) {
				$users[] = $p->user_id;
			}
		}
		if ( array() !== $photos ) {
			_prime_post_caches( array_values( array_unique( $photos ) ), false, true );
		}
		if ( array() !== $users ) {
			cache_users( array_values( array_unique( $users ) ) );
		}
	}

	private function load_tags( array $ids ): array {
		$need = array_values( array_filter( $ids, fn( int $id ): bool => ! isset( $this->data['tags'][ $id ] ) ) );
		if ( array() !== $need ) {
			global $wpdb;
			foreach ( $need as $id ) {
				$this->data['tags'][ $id ] = array();
			}
			$rows = Db::rows( SqlPart::of( 'SELECT m.person_id, t.id, t.name FROM %i m JOIN %i t ON t.id = m.tag_id WHERE 1 = 1', Db::table( 'person_tag_map' ), Db::table( 'person_tags' ) )->add( SqlPart::and_in( 'm.person_id', $need ) )->add( ' ORDER BY m.person_id, m.position, t.position, t.id' ) );
			foreach ( $rows as $row ) {
				$this->data['tags'][ (int) $row['person_id'] ][ (int) $row['id'] ] = (string) $row['name'];
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			$out[ $id ] = $this->data['tags'][ $id ] ?? array();
		}
		return $out;
	}

	public function tags_of( array $ids ): array {
		return $this->load_tags( $ids );
	}

	private function tag_names( array $ids ): void {
		$all  = array();
		$tags = $this->load_tags( $ids );
		foreach ( $tags as $list ) {
			$all += $list;
		}
		$names = array() === $all || $this->is_default ? $all : Services::strings()->translate_many( Vocabulary::TAG->text_object(), $all, $this->lang );
		foreach ( $tags as $id => $list ) {
			$shown = array();
			foreach ( array_keys( $list ) as $tag ) {
				$shown[] = (string) ( $names[ $tag ] ?? $list[ $tag ] );
			}
			$this->data['tags'][ $id ]      = $list;
			$this->data['tag_names'][ $id ] = $shown;
		}
	}

	public function specialities( int $person_id ): array {
		return $this->data['tag_names'][ $person_id ] ?? array();
	}

	private function committee_rows( array $ids ): array {
		global $wpdb;
		$rows = Db::rows(
			SqlPart::of(
				'SELECT l.person_id, l.starts_on, l.ends_on, g.* FROM %i l JOIN %i g ON g.id = l.target_id AND g.state = %d WHERE l.target_type = %d AND l.state = %d',
				Db::table( 'person_links' ),
				Db::table( 'person_groups' ),
				GroupState::ACTIVE->value,
				PersonTarget::COMMITTEE->value,
				LinkState::ACTIVE->value
			)->add( SqlPart::and_in( 'l.person_id', $ids ) )->add( ' ORDER BY l.person_id, g.owner_type, g.owner_id, g.position, g.id' )
		);
		$byp  = array();
		foreach ( $rows as $row ) {
			$start = PersonLink::date( $row['starts_on'] );
			$end   = PersonLink::date( $row['ends_on'] );
			if ( ( null !== $start && $start > $this->today ) || ( null !== $end && $end < $this->today ) ) {
				continue;
			}
			unset( $row['starts_on'], $row['ends_on'] );
			$person = (int) $row['person_id'];
			unset( $row['person_id'] );
			$group = PersonGroup::from_row( $row );
			if ( $this->group_above_root( $group ) ) {
				continue;
			}
			$this->groups[ $group->id ] = $group;
			$byp[ $person ][]           = $group->id;
		}
		return $byp;
	}

	private function committee_texts( array $ids, array $byp ): void {
		$all   = array_values( array_unique( array_merge( array(), ...array_values( $byp ) ) ) );
		$names = $this->group_names( $all );
		foreach ( $ids as $id ) {
			$this->data['committees'][ $id ] = array();
			foreach ( $byp[ $id ] ?? array() as $g ) {
				$this->data['committees'][ $id ][ $g ] = (string) ( $names[ $g ] ?? '' );
			}
		}
	}

	public function committee_names( int $person_id, array $first = array() ): array {
		$all     = $this->data['committees'][ $person_id ] ?? array();
		$ordered = array();
		foreach ( $first as $g ) {
			if ( isset( $all[ $g ] ) ) {
				$ordered[ $g ] = $all[ $g ];
			}
		}
		return array_values( array_unique( array_filter( $ordered + $all ) ) );
	}

	private function organisations( array $ids ): void {
		$stored = array();
		foreach ( $ids as $id ) {
			$org = $this->persons[ $id ]->org_id ?? null;
			if ( null !== $org && isset( $this->org_names[ $id ] ) ) {
				$stored[ $org ] = $this->org_names[ $id ];
			}
		}
		$names  = array() === $stored || $this->is_default ? $stored : Services::strings()->translate_many( TextObject::ORG, $stored, $this->lang );
		$hidden = array();
		if ( array() !== $names && null !== ApparentRoot::node() ) {
			$names  = \RoosterLMS\Orgs\ApparentRoot::labels( $names, $this->is_default ? '' : $this->lang );
			$hidden = array_flip( \RoosterLMS\Orgs\ApparentRoot::orgs_above() );
		}
		foreach ( $ids as $id ) {
			$org                       = $this->persons[ $id ]->org_id ?? null;
			$this->data['orgs'][ $id ] = null !== $org && isset( $stored[ $org ] ) && ! isset( $hidden[ $org ] ) ? (string) ( $names[ $org ] ?? $stored[ $org ] ) : '';
		}
	}

	public function organisation( int $person_id ): string {
		return (string) ( $this->data['orgs'][ $person_id ] ?? '' );
	}

	public function group_lang( int $id ): string {
		return (string) ( $this->data['groups'][ $id ]['lang'] ?? '' );
	}

	public function group_names( array $ids ): array {
		$this->group_texts( $ids, false );
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( $this->data['groups'][ $id ] ) ) {
				$out[ $id ] = $this->data['groups'][ $id ]['name'];
			}
		}
		return $out;
	}

	public function group_texts( array $ids, bool $with_html ): array {
		$need = array();
		foreach ( $ids as $id ) {
			$group = $this->groups[ $id ] ?? null;
			if ( null === $group ) {
				continue;
			}
			$have = $this->data['groups'][ $id ] ?? null;
			if ( null === $have || ( $with_html && ! $have['with_html'] ) ) {
				$need[ $id ] = $with_html && '' !== $group->html ? array(
					'name' => $group->name,
					'html' => $group->html,
				) : array( 'name' => $group->name );
			}
		}
		if ( array() !== $need ) {
			$found = $this->is_default ? $need : Services::strings()->get_many_fields( TextObject::PERSON_GROUP, $need, $this->lang );
			$default = Names::default_language();
			$fell    = fn( string $shown, string $stored ): string => ! $this->is_default && '' !== $stored && $shown === $stored && 1 === preg_match( '/[^\x00-\x7F]/', $stored ) ? $default : '';
			foreach ( $need as $id => $defaults ) {
				$name                        = (string) ( $found[ $id ]['name'] ?? $defaults['name'] );
				$html                        = (string) ( $found[ $id ]['html'] ?? ( $defaults['html'] ?? '' ) );
				$this->data['groups'][ $id ] = array(
					'name'      => $name,
					'html'      => $html,
					'lang'      => $fell( $name, (string) $defaults['name'] ),
					'html_lang' => $fell( $html, (string) ( $defaults['html'] ?? '' ) ),
					'with_html' => $with_html,
				);
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( $this->data['groups'][ $id ] ) ) {
				$out[ $id ] = array(
					'name'      => $this->data['groups'][ $id ]['name'],
					'html'      => $this->data['groups'][ $id ]['html'],
					'lang'      => $this->data['groups'][ $id ]['lang'],
					'html_lang' => $this->data['groups'][ $id ]['html_lang'],
				);
			}
		}
		return $out;
	}

	public function type_names( array $ids ): array {
		$ids = Attributes::ids( $ids );
		return array() === $ids ? array() : Services::person_vocabularies()->names( Vocabulary::GROUP_TYPE, $ids, $this->lang );
	}

	public function group( int $id ): ?PersonGroup {
		return $this->groups[ $id ] ?? null;
	}

	public function target_names( array $refs ): array {
		$by = array();
		foreach ( $refs as $ref ) {
			$by[ null === $ref[0] ? 0 : $ref[0]->value ][] = $ref[1];
		}
		$out = array();
		foreach ( $by as $type => $ids ) {
			$ids   = array_values( array_unique( $ids ) );
			$names = array();
			switch ( 0 === $type ? null : PersonTarget::from( (int) $type ) ) {
				case null:
					$names = array( 0 => wp_strip_all_tags( (string) get_bloginfo( 'name' ) ) );
					break;
				case PersonTarget::ORG:
					$names = Services::org_repo()->names( $ids, $this->is_default ? '' : $this->lang );
					break;
				case PersonTarget::ORG_UNIT:
					$names = Services::org_unit_repo()->names( $ids, $this->is_default ? '' : $this->lang );
					break;
				case PersonTarget::COURSE:
					$names = array_map( static fn( array $t ): string => $t['title'], Services::posts()->titles( ObjectType::COURSE, $ids, $this->lang ) );
					break;
				case PersonTarget::LESSON:
					$names = array_map( static fn( array $t ): string => $t['title'], Services::posts()->titles( ObjectType::UNIT, $ids, $this->lang ) );
					break;
				case PersonTarget::CATEGORY:
					$names = array_map( static fn( $n ): string => $n->name, Services::category_resolver()->nodes( $ids, $this->lang ) );
					break;
				case PersonTarget::COMMITTEE:
					$names = $this->group_names( $ids );
					break;
			}
			foreach ( $names as $id => $name ) {
				$out[ $type . ':' . $id ] = (string) $name;
			}
		}
		return $out;
	}

	public function person( int $id ): ?Person {
		return $this->persons[ $id ] ?? null;
	}

	public function add_person( Person $person ): void {
		$this->persons[ $person->id ] = $person;
	}

	public function add_roles( array $roles ): void {
		$this->roles = $roles + $this->roles;
	}

	public function add_group( PersonGroup $group ): void {
		$this->groups[ $group->id ] = $group;
	}

	public function load_person( Person $person, array $parts ): void {
		$this->add_person( $person );
		$this->load(
			array(
				array(
					'person' => $person,
					'links'  => array(),
					'former' => false,
				),
			),
			$parts
		);
	}

	public function load_text( int $person_id ): ?array {
		if ( ! array_key_exists( $person_id, $this->data['texts'] ) ) {
			$this->data['texts'][ $person_id ] = Services::person_texts()->texts( array( $person_id ), $this->lang )[ $person_id ] ?? null;
		}
		return $this->data['texts'][ $person_id ];
	}

	public function roles(): array {
		return $this->roles;
	}
}
