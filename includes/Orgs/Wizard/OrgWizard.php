<?php

namespace RoosterLMS\Orgs\Wizard;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Lock;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\Orgs\Levels;
use RoosterLMS\Orgs\OrgSettings;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\Templates;

defined( 'ABSPATH' ) || exit;

final class OrgWizard {

	public const RUN = 'org_wizard';

	public const UNDO = 'org_wizard_undo';

	public static function contexts(): array {
		$lang    = Names::display_language();
		$words   = Levels::default_labels_in( $lang );
		$v1      = Levels::v1_templates();
		$v2      = Templates::v2();
		$default = Templates::default_key();
		$out     = array();
		foreach ( Templates::all() as $key => $template ) {
			if ( empty( $template['offered'] ) ) {
				continue;
			}
			$levels = array( (string) $words[0][0] );
			if ( isset( $v2[ $key ] ) ) {
				$levels = array_merge( $levels, self::type_names( $v2[ $key ], $lang ) );
			} else {
				foreach ( (array) ( $v1[ $key ]['levels'] ?? array() ) as $level ) {
					$depth = (int) ( $level['depth'] ?? 0 );
					if ( $depth < 1 ) {
						continue;
					}
					if ( ! empty( $level['default_labels'] ) && isset( $words[ $depth ] ) ) {
						$levels[] = (string) $words[ $depth ][0];
					} else {
						$levels[] = (string) ( $level['i18n'][ $lang ]['singular'] ?? $level['singular'] ?? '' );
					}
				}
			}
			$out[] = array(
				'key'     => (string) $key,
				'label'   => (string) $template['label'],
				'kind'    => (string) $template['kind'],
				'levels'  => array_values( array_filter( $levels, static fn( string $l ): bool => '' !== $l ) ),
				'builtin' => 'builtin' === $template['kind'],
				'default' => $default === $key,
				'type'    => 'builtin' === $template['kind'] || in_array( (string) $key, Templates::BUILTINS, true ) ? '' : \RoosterLMS\Orgs\OrgKind::clean( $template['label'] ),
			);
		}
		return $out;
	}

	private static function type_names( array $payload, string $lang ): array {
		$types = array();
		foreach ( (array) ( $payload['types'] ?? array() ) as $type ) {
			if ( is_array( $type ) && is_string( $type['key'] ?? null ) ) {
				$types[ $type['key'] ] = $type;
			}
		}
		$name = static fn( array $t ): string => Templates::text( $t['singular'] ?? null, $lang, (string) $t['key'] );
		$tops = array_filter( $types, static fn( array $t ): bool => ! empty( $t['top'] ) );
		if ( null !== Templates::chain( $payload ) ) {
			$out = array();
			$key = (string) array_key_first( $tops );
			while ( isset( $types[ $key ] ) && count( $out ) < count( $types ) ) {
				$out[]    = $name( $types[ $key ] );
				$children = array_values( array_diff( array_map( 'strval', (array) ( $types[ $key ]['children'] ?? array() ) ), array( $key ) ) );
				$key      = $children[0] ?? '';
			}
			return $out;
		}
		return array() === $tops ? array() : array( implode( ' / ', array_map( $name, array_values( $tops ) ) ) );
	}

	public function existing( Actor $actor ): array {
		Authorize::site_admin( $actor );
		global $wpdb;
		$rows = Db::rows( 'SELECT id, name, status, settings FROM %i WHERE status IN (%d, %d, %d) ORDER BY name, id /* outside-tx */', Db::table( 'orgs' ), OrgStatus::ACTIVE->value, OrgStatus::SUSPENDED->value, OrgStatus::ARCHIVED->value );
		if ( array() === $rows ) {
			return array();
		}
		$ids     = array_map( static fn( array $r ): int => (int) $r['id'], $rows );
		$units   = array();
		$members = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT org_id, COUNT(*) AS n FROM %i WHERE state = %d AND depth > 0', Db::table( 'org_units' ), OrgUnit::ACTIVE )->add( SqlPart::and_in( 'org_id', $ids ) )->add( ' GROUP BY org_id /* outside-tx */' ) ) as $row ) {
			$units[ (int) $row['org_id'] ] = (int) $row['n'];
		}
		foreach ( Db::rows( SqlPart::of( 'SELECT org_id, COUNT(*) AS n FROM %i WHERE left_at IS NULL', Db::table( 'org_members' ) )->add( SqlPart::and_in( 'org_id', $ids ) )->add( ' GROUP BY org_id /* outside-tx */' ) ) as $row ) {
			$members[ (int) $row['org_id'] ] = (int) $row['n'];
		}
		$names     = array();
		$settings  = array();
		$templates = Templates::all();
		foreach ( $rows as $row ) {
			$names[ (int) $row['id'] ]    = (string) $row['name'];
			$settings[ (int) $row['id'] ] = OrgSettings::from_json( null === $row['settings'] ? null : (string) $row['settings'] );
		}
		$shown = Services::strings()->translate_many( TextObject::ORG, $names, Names::display_language() );
		$out   = array();
		foreach ( $rows as $row ) {
			$id       = (int) $row['id'];
			$template = $settings[ $id ]->template;
			$out[]    = array(
				'id'             => $id,
				'name'           => (string) ( $shown[ $id ] ?? $names[ $id ] ),
				'status'         => ( OrgStatus::tryFrom( (int) $row['status'] ) ?? OrgStatus::ACTIVE )->slug(),
				'template'       => $template,
				'template_label' => '' === $template ? '' : (string) ( $templates[ $template ]['label'] ?? $template ),
				'units'          => $units[ $id ] ?? 0,
				'members'        => $members[ $id ] ?? 0,
				'categories'     => array_map( static fn( array $e ): int => (int) $e['id'], (array) $settings[ $id ]->source_categories ),
			);
		}
		return $out;
	}

	public function categories( Actor $actor ): array {
		Authorize::site_admin( $actor );
		$tree = Services::category_repo()->tree( CategoryTaxonomy::COURSE );
		$top  = array();
		$of   = array();
		foreach ( $tree as $category ) {
			if ( ! $category->is_active() ) {
				continue;
			}
			if ( 0 === $category->depth ) {
				$top[ $category->id ] = $category;
				$of[ $category->id ]  = $category->id;
			} elseif ( isset( $of[ $category->parent_id ] ) ) {
				$of[ $category->id ] = $of[ $category->parent_id ];
			}
		}
		if ( array() === $top ) {
			return array();
		}
		$subs = array();
		foreach ( $of as $id => $root ) {
			if ( $id !== $root ) {
				$subs[ $root ] = ( $subs[ $root ] ?? 0 ) + 1;
			}
		}
		global $wpdb;
		$courses = array();
		$rows    = Db::rows(
			SqlPart::of( 'SELECT DISTINCT co.category_id, co.object_id FROM %i co JOIN %i c ON c.id = co.object_id AND c.state = %d WHERE co.object_type = %d', Db::table( 'category_objects' ), Db::table( 'courses' ), ObjectState::ACTIVE->value, ObjectType::COURSE->value )->add( SqlPart::and_in( 'co.category_id', array_keys( $of ) ) )->add( ' /* outside-tx */' )
		);
		foreach ( $rows as $row ) {
			$courses[ $of[ (int) $row['category_id'] ] ][ (int) $row['object_id'] ] = true;
		}
		$learners = array();
		$parts    = array();
		foreach ( $courses as $root => $set ) {
			$parts[] = SqlPart::of( 'SELECT %d AS cat, COUNT(DISTINCT user_id) AS n FROM %i WHERE status = %d', $root, Db::table( 'enrolments' ), EnrolmentStatus::ACTIVE->value )->add( SqlPart::and_in( 'course_id', array_keys( $set ) ) );
		}
		if ( array() !== $parts ) {
			foreach ( Db::rows( SqlPart::join( ' UNION ALL ', $parts )->add( ' /* outside-tx */' ) ) as $row ) {
				$learners[ (int) $row['cat'] ] = (int) $row['n'];
			}
		}
		$links  = CategoryLinks::linked();
		$orgs   = array();
		foreach ( Services::org_repo()->get_many( array_values( array_intersect_key( $links, $top ) ) ) as $org ) {
			$orgs[ $org->id ] = $org->name;
		}
		$org_names = array() === $orgs ? array() : Services::strings()->translate_many( TextObject::ORG, $orgs, Names::display_language() );
		$names     = WizardPlanner::category_names( array_keys( $top ), Names::display_language() );
		$out       = array();
		foreach ( $top as $id => $category ) {
			$linked = (int) ( $links[ $id ] ?? 0 );
			$linked = isset( $orgs[ $linked ] ) ? $linked : 0;
			$out[]  = array(
				'id'              => $id,
				'name'            => (string) ( $names[ $id ] ?? '' ),
				'image_id'        => (int) ( $category->image_id ?? 0 ),
				'subcategories'   => $subs[ $id ] ?? 0,
				'courses'         => count( $courses[ $id ] ?? array() ),
				'learners'        => $learners[ $id ] ?? 0,
				'linked_org_id'   => $linked,
				'linked_org_name' => $linked > 0 ? (string) ( $org_names[ $linked ] ?? $orgs[ $linked ] ) : '',
			);
		}
		return $out;
	}

	public function preview( WizardRequest $req, Actor $actor ): array {
		Authorize::site_admin( $actor );
		WizardPlanner::validate( $req );
		$names    = WizardPlanner::name_index();
		$category = WizardRequest::PATH_CATEGORIES === $req->path;
		$labels   = $category ? WizardPlanner::category_names( $req->category_ids ) : array();
		$images   = array();
		$planned  = array();
		$entries  = array();
		$findings = array();
		$counts   = array();
		$all      = array();
		$fits     = array();
		if ( $category ) {
			foreach ( Services::category_repo()->get_many( $req->category_ids ) as $cat ) {
				$images[ $cat->id ] = (int) ( $cat->image_id ?? 0 );
			}
		}
		if ( WizardRequest::PATH_INHERIT === $req->path ) {
			Services::org_repo()->get_many( $req->org_ids );
		}
		$found_all = array();
		foreach ( array_keys( $req->items() ) as $i ) {
			$found_all[ $i ] = WizardPlanner::resolve( $req, $i, $names, $labels );
		}
		$orgs_by_id = Services::org_repo()->get_many( array_values( array_filter( array_map( static fn( array $f ): int => (int) $f['org_id'], $found_all ) ) ) );
		$courses    = $category ? WizardPlanner::courses_many( $req->category_ids, $req->subtree ) : array();
		foreach ( $found_all as $i => $found ) {
			$entry = array(
				'org_id'      => $found['org_id'],
				'category_id' => $found['category_id'],
				'skipped'     => false,
			);
			$fold  = Fold::fold( $found['name'] );
			if ( 'create' === $found['action'] && isset( $planned[ $fold ] ) ) {
				$found['action'] = 'link';
				$found['found']  = 'name_exists';
				$entry['same']   = $planned[ $fold ];
			} elseif ( 'create' === $found['action'] ) {
				$planned[ $fold ] = $i;
			}
			if ( '' !== $found['found'] ) {
				$findings[] = WizardRunHandler::finding( $found['found'], 1, $found['org_id'], $found['category_id'] );
			}
			$org = $found['org_id'] > 0 ? ( $orgs_by_id[ (int) $found['org_id'] ] ?? null ) : null;
			if ( null !== $org && ( 'apply' === $found['action'] || OrgStatus::ACTIVE === $org->status ) ) {
				$memo          = $org->id . '|' . $req->template;
				$fits[ $memo ] ??= StructureFit::plan( $org->id, $req->template, $actor );
				$fit           = $fits[ $memo ];
				if ( StructureFit::SKIPPED === $fit['status'] ) {
					$entry['skipped'] = true;
					$findings[]       = WizardRunHandler::finding( 'structure_needs_mapping', 1, $org->id, $found['category_id'] );
				} elseif ( StructureFit::KEPT === $fit['status'] ) {
					$findings[] = WizardRunHandler::finding( 'units_kept', $fit['units'], $org->id, $found['category_id'] );
				}
			}
			$count = 0;
			if ( $found['category_id'] > 0 && ! $entry['skipped'] ) {
				$list  = $courses[ (int) $found['category_id'] ] ?? array();
				$count = count( $list );
				foreach ( $list as $course ) {
					$all[ $course ] = true;
				}
				if ( 0 === $count ) {
					$findings[] = WizardRunHandler::finding( 'no_courses', 1, $found['org_id'], $found['category_id'] );
				}
				if ( $req->logos && ( $images[ $found['category_id'] ] ?? 0 ) > 0 && null !== $org && null !== $org->logo_id ) {
					$findings[] = WizardRunHandler::finding( 'logo_kept', 1, $org->id, $found['category_id'] );
				}
			}
			$counts[ $i ]  = $count;
			$entries[ $i ] = $entry + array( 'found' => $found );
		}
		$rows_in = array();
		foreach ( $entries as $i => $entry ) {
			$rows_in[ $i ] = array_diff_key( $entry, array( 'found' => true ) );
		}
		$desired = WizardRunHandler::desired( $req, $rows_in, $courses );
		$orgs    = WizardRunHandler::run_orgs( $rows_in );
		$keys    = array();
		foreach ( $entries as $i => $entry ) {
			if ( ! $entry['skipped'] && 0 === (int) $entry['org_id'] && ! isset( $entry['same'] ) ) {
				$keys[ $i ] = 0;
			}
		}
		$merged = WizardRunHandler::merge_desired( $desired, $rows_in, $orgs );
		foreach ( $desired as $i => $wanted ) {
			$owner = (int) ( $entries[ $i ]['same'] ?? $i );
			if ( ! array_key_exists( $owner, $keys ) ) {
				continue;
			}
			foreach ( $wanted as $user => $bits ) {
				$merged[ $owner ][ $user ] = ( $merged[ $owner ][ $user ] ?? 0 ) | (int) $bits;
			}
		}
		$plan = WizardPlanner::member_plan( $merged, $orgs + $keys );
		if ( array() !== $plan['elsewhere'] ) {
			$findings[] = WizardRunHandler::finding( 'member_elsewhere', count( $plan['elsewhere'] ) );
		}
		$multi = array();
		foreach ( $plan['multi'] as $key ) {
			$multi[ (int) ( $orgs[ $key ] ?? 0 ) > 0 ? 'o' . $orgs[ $key ] : 'k' . $key ] = true;
		}
		$rows     = array();
		$new      = 0;
		$existing = 0;
		$counted  = array();
		foreach ( $entries as $i => $entry ) {
			$found = $entry['found'];
			if ( 'create' === $found['action'] ) {
				++$new;
			} elseif ( ! $entry['skipped'] && ! isset( $entry['same'] ) && ! isset( $counted[ (int) $found['org_id'] ] ) ) {
				++$existing;
				$counted[ (int) $found['org_id'] ] = true;
			}
			$rows[] = array(
				'action'      => $found['action'],
				'org_id'      => (int) $found['org_id'],
				'name'        => (string) $found['name'],
				'category_id' => (int) $found['category_id'],
				'template'    => $req->template,
				'members'     => isset( $entry['same'] ) ? 0 : count( $plan['adds'][ $i ] ?? array() ),
				'courses'     => $counts[ $i ] ?? 0,
			);
		}
		return array(
			'orgs'     => $rows,
			'totals'   => array(
				'orgs_new'      => $new,
				'orgs_existing' => $existing,
				'members'       => $plan['people'],
				'memberships'   => $plan['memberships'],
				'courses'       => count( $all ),
				'multi_org'     => count( $multi ),
			),
			'findings' => $findings,
		);
	}

	public function start( WizardRequest $req, Actor $actor ): Run {
		Authorize::site_admin( $actor );
		WizardPlanner::validate( $req );
		$run = Transaction::run(
			static function () use ( $req, $actor ): Run {
			Lock::exclusive( WizardRunHandler::LOCK );
				$busy = Db::value( 'SELECT id FROM %i WHERE kind = %s AND status IN (%d, %d, %d) LIMIT 1 /* stable under tree lock */', Db::table( 'runs' ), self::RUN, RunStatus::QUEUED->value, RunStatus::RUNNING->value, RunStatus::PAUSED->value );
				if ( null !== $busy ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'busy' ) );
				}
				return Services::runs()->create( self::RUN, $req->to_array(), $actor );
			}
		);
		Services::runs()->enqueue( $run->id );
		return $run;
	}

	public function result( int $run_id, Actor $actor ): array {
		Authorize::site_admin( $actor );
		$run = Services::runs()->get( $run_id );
		if ( null === $run || self::RUN !== $run->kind ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$entries = array_values( array_filter( (array) ( $run->cursor['orgs'] ?? array() ), 'is_array' ) );
		$stored  = array();
		foreach ( $entries as $entry ) {
			if ( (int) ( $entry['org_id'] ?? 0 ) > 0 ) {
				$stored[ (int) $entry['org_id'] ] = (string) ( $entry['name'] ?? '' );
			}
		}
		$current = array();
		foreach ( Services::org_repo()->get_many( array_keys( $stored ) ) as $org ) {
			$current[ $org->id ] = $org->name;
		}
		$shown = array() === $current ? array() : Services::strings()->translate_many( TextObject::ORG, $current, Names::display_language() );
		$orgs  = array();
		foreach ( $entries as $entry ) {
			if ( ! empty( $entry['skipped'] ) ) {
				continue;
			}
			$id     = (int) ( $entry['org_id'] ?? 0 );
			$orgs[] = array(
				'org_id' => $id,
				'name'   => (string) ( $shown[ $id ] ?? $stored[ $id ] ?? '' ),
				'action' => ! empty( $entry['created'] ) ? 'create' : (string) ( $entry['action'] ?? 'link' ),
			);
		}
		$totals   = WizardRunHandler::totals( $run->cursor );
		$findings = array_values( (array) ( $totals['findings'] ?? array() ) );
		$applied = count( array_filter( $entries, static fn( array $e ): bool => empty( $e['skipped'] ) && empty( $e['created'] ) && in_array( (string) ( $e['structure'] ?? '' ), array( StructureFit::APPLIED, StructureFit::KEPT ), true ) ) );
		if ( $applied > 0 ) {
			$findings[] = WizardRunHandler::finding( 'template_kept', $applied );
		}
		$undo    = $this->latest_undo( $run_id );
		$undone  = RunStatus::UNDONE === $run->status || ( null !== $undo && RunStatus::DONE === $undo->status );
		$pending = null !== $undo && ! in_array( $undo->status, array( RunStatus::FAILED, RunStatus::CANCELLED ), true );
		$check   = $this->undo_check( $run );
		$kept = null !== $undo ? (int) ( $undo->totals['multi_org_kept'] ?? 0 ) : 0;
		if ( $kept > 0 ) {
			$findings[] = WizardRunHandler::finding( 'multi_org_kept', $kept );
		}
		return array(
			'status'   => $run->status->slug(),
			'orgs'     => $orgs,
			'totals'   => array(
				'orgs_new'      => (int) ( $totals['orgs_new'] ?? 0 ),
				'orgs_existing' => (int) ( $totals['orgs_existing'] ?? 0 ),
				'members'       => (int) ( $totals['members'] ?? 0 ),
				'memberships'   => (int) ( $totals['memberships'] ?? 0 ),
				'courses'       => (int) ( $totals['courses'] ?? 0 ),
			),
			'findings' => $findings,
			'undo'     => array(
				'possible' => ! $undone && ! $pending && self::undoable_status( $run->status ) && array() !== $check['orgs'],
				'refusals' => $check['refusals'],
			),
			'undone'   => $undone,
		);
	}

	public function undo( int $run_id, Actor $actor ): Run {
		Authorize::site_admin( $actor );
		$run = Services::runs()->get( $run_id );
		if ( null === $run || self::RUN !== $run->kind ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$undo = Transaction::run(
			function () use ( $run_id, $actor ): Run {
			Db::value( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'runs' ), $run_id );
				$run    = Services::runs()->get( $run_id ) ?? DomainError::raise( ErrorCode::NOT_FOUND );
				$latest = $this->latest_undo( $run_id );
				if ( RunStatus::UNDONE === $run->status || ( null !== $latest && ! in_array( $latest->status, array( RunStatus::FAILED, RunStatus::CANCELLED ), true ) ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'undone' ) );
				}
				if ( ! self::undoable_status( $run->status ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_finished' ) );
				}
				$check = $this->undo_check( $run );
				if ( array() === $check['orgs'] ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'nothing' ) );
				}
				return Services::runs()->create(
					self::UNDO,
					array(
						'run'  => $run_id,
						'orgs' => $check['orgs'],
					),
					$actor,
					$run_id
				);
			}
		);
		Services::runs()->enqueue( $undo->id );
		return $undo;
	}

	private static function undoable_status( RunStatus $status ): bool {
		return in_array( $status, array( RunStatus::DONE, RunStatus::CANCELLED, RunStatus::FAILED ), true );
	}

	private function undo_check( Run $run ): array {
		$refused  = WizardUndoHandler::refusals( $run );
		$multi    = array_map( 'intval', (array) ( $run->cursor['multi'] ?? array() ) );
		$orgs     = array();
		$refusals = array();
		foreach ( WizardUndoHandler::entries( $run ) as $entry ) {
			$id = (int) $entry['org_id'];
			if ( isset( $refused[ $id ] ) ) {
				$refusals[ $id ] = array(
					'org_id' => $id,
					'reason' => $refused[ $id ],
				);
			} elseif ( WizardUndoHandler::undoable( $entry, $multi ) && ! in_array( $id, $orgs, true ) ) {
				$orgs[] = $id;
			}
		}
		return array(
			'orgs'     => $orgs,
			'refusals' => array_values( $refusals ),
		);
	}

	private function latest_undo( int $run_id ): ?Run {
		$id = (int) Db::value( 'SELECT id FROM %i WHERE kind = %s AND parent_id = %d ORDER BY id DESC LIMIT 1 /* outside-tx */', Db::table( 'runs' ), self::UNDO, $run_id );
		return $id > 0 ? Services::runs()->get( $id ) : null;
	}
}
