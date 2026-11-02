<?php

namespace RoosterLMS\Faq;

use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Domain\Uses;

defined( 'ABSPATH' ) || exit;

final class FaqLinks {

	public const KIND_FAQ = 1;

	public const KIND_GROUP = 2;

	public const MAX_LINKS = 200;

	private array $memo = array();

	public function links( FaqTarget $target, int $id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT kind, ref_id, position FROM %i WHERE target_type = %d AND target_id = %d ORDER BY position, kind, ref_id', Db::table( 'faq_links' ), $target->value, self::target_id( $target, $id ) ) as $row ) {
			$out[] = array(
				'kind'     => (int) $row['kind'],
				'ref_id'   => (int) $row['ref_id'],
				'position' => (int) $row['position'],
			);
		}
		return $out;
	}

	public function resolve( FaqTarget $target, int $id ): array {
		$id  = self::target_id( $target, $id );
		$key = $target->value . ':' . $id;
		if ( isset( $this->memo[ $key ] ) ) {
			return $this->memo[ $key ];
		}
		$links  = $this->links( $target, $id );
		$faqs   = array();
		$groups = array();
		foreach ( $links as $link ) {
			if ( self::KIND_FAQ === $link['kind'] ) {
				$faqs[] = $link['ref_id'];
			} else {
				$groups[] = $link['ref_id'];
			}
		}
		$out = array();
		if ( array() !== $links ) {
			global $wpdb;
			$where = array();
			if ( array() !== $faqs ) {
				$where[] = SqlPart::of( '1 = 1' )->add( SqlPart::and_in( 'f.id', $faqs ) );
			}
			if ( array() !== $groups ) {
				$where[] = SqlPart::of( 'g.state = %d', FaqGroup::ACTIVE )->add( SqlPart::and_in( 'f.group_id', $groups ) );
			}
			$rows    = Db::rows(
				SqlPart::of( 'SELECT f.* FROM %i f LEFT JOIN %i g ON g.id = f.group_id WHERE f.state = %d', Db::table( 'faqs' ), Db::table( 'faq_groups' ), Faq::PUBLISHED )->add( ' AND ( ( ' )->add( SqlPart::join( ' ) OR ( ', $where ) )->add( ' ) ) ORDER BY f.position, f.id' )
			);
			$by_id    = array();
			$by_group = array();
			foreach ( $rows as $row ) {
				$faq               = Faq::from_row( $row );
				$by_id[ $faq->id ] = $faq;
				if ( in_array( $faq->group_id, $groups, true ) ) {
					$by_group[ $faq->group_id ][] = $faq;
				}
			}
			$seen = array();
			foreach ( $links as $link ) {
				$list = self::KIND_FAQ === $link['kind']
					? ( isset( $by_id[ $link['ref_id'] ] ) && in_array( $link['ref_id'], $faqs, true ) ? array( $by_id[ $link['ref_id'] ] ) : array() )
					: ( $by_group[ $link['ref_id'] ] ?? array() );
				foreach ( $list as $faq ) {
					if ( ! isset( $seen[ $faq->id ] ) ) {
						$seen[ $faq->id ] = true;
						$out[]            = $faq;
					}
				}
			}
		}
		$this->memo[ $key ] = $out;
		return $out;
	}

	public function set( FaqTarget $target, int $id, array $links, Actor $actor ): void {
		$id = self::target_id( $target, $id );
		$this->authorize( $target, $id, $actor );
		$clean = self::clean_links( $links );
		$faqs  = array();
		$grps  = array();
		foreach ( $clean as $link ) {
			if ( self::KIND_FAQ === $link[0] ) {
				$faqs[] = $link[1];
			} else {
				$grps[] = $link[1];
			}
		}
		if ( count( Services::faqs()->get_many( $faqs ) ) !== count( array_unique( $faqs ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'ref' ) );
		}
		foreach ( $grps as $group ) {
			if ( null === Services::faqs()->group( $group ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'ref' ) );
			}
		}
		$this->write( $target, $id, $clean );
	}

	public function write( FaqTarget $target, int $id, array $links ): void {
		Transaction::run(
			static function () use ( $target, $id, $links ): void {
				global $wpdb;
				$table = Db::table( 'faq_links' );
				Db::query( 'DELETE FROM %i WHERE target_type = %d AND target_id = %d', $table, $target->value, $id );
				$values = array();
				foreach ( $links as $i => $link ) {
					$values[] = SqlPart::of( '(%d, %d, %d, %d, %d)', $target->value, $id, $link[0], $link[1], $i );
				}
				if ( array() !== $values ) {
					Db::query( SqlPart::of( 'INSERT INTO %i (target_type, target_id, kind, ref_id, position) VALUES ', $table )->add( SqlPart::join( ', ', $values ) ) );
				}
			}
		);
		$this->forget();
	}

	public function append( FaqTarget $target, int $id, int $kind, int $ref_id ): void {
		$table = Db::table( 'faq_links' );
		$pos   = (int) Db::value( 'SELECT COALESCE(MAX(position) + 1, 0) FROM %i WHERE target_type = %d AND target_id = %d', $table, $target->value, $id );
		Db::query( 'INSERT IGNORE INTO %i (target_type, target_id, kind, ref_id, position) VALUES (%d, %d, %d, %d, %d)', $table, $target->value, $id, $kind, $ref_id, $pos );
		$this->forget();
	}

	public function where_used( int $kind, int $ref_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT target_type, target_id FROM %i WHERE kind = %d AND ref_id = %d ORDER BY target_type, target_id LIMIT 500', Db::table( 'faq_links' ), $kind, $ref_id ) as $row ) {
			$target = FaqTarget::tryFrom( (int) $row['target_type'] );
			if ( null !== $target ) {
				$out[] = array(
					'target'    => $target->slug(),
					'target_id' => (int) $row['target_id'],
				);
			}
		}
		return $out;
	}

	public static function exists( FaqTarget $target, int $id ): bool {
		return match ( $target ) {
			FaqTarget::SITE => true,
			FaqTarget::COURSE => null !== Services::course_repo()->get( $id ),
			FaqTarget::LESSON => array() !== Services::unit_repo()->get_many( array( $id ) ),
			FaqTarget::CATEGORY => null !== Services::category_repo()->get( $id ),
			FaqTarget::ORG => null !== Services::org_repo()->get( $id ),
			FaqTarget::ORG_UNIT => null !== Services::org_unit_repo()->get( $id ),
			FaqTarget::PLAN => null !== Services::plan_repo()->get( $id ),
		};
	}

	public static function can_link( FaqTarget $target, int $id, int $user_id ): bool {
		if ( $user_id <= 0 || ! self::exists( $target, $id ) ) {
			return false;
		}
		try {
			self::authorize_target( $target, $id, Actor::admin( $user_id ) );
			return true;
		} catch ( DomainError $e ) {
			unset( $e );
			return false;
		}
	}

	public static function can_read( FaqTarget $target, int $id, int $user_id ): bool {
		if ( ! self::exists( $target, $id ) ) {
			return false;
		}
		$public = match ( $target ) {
			FaqTarget::SITE, FaqTarget::CATEGORY => $user_id > 0 || ! Settings::get( 'private_catalogue' ),
			FaqTarget::COURSE => Services::gate()->can_view_course( $user_id, $id )->allowed,
			FaqTarget::LESSON => $user_id > 0 && Services::gate()->can_open_unit( $user_id, $id )->allowed,
			FaqTarget::ORG => \RoosterLMS\Orgs\OrgScope::target( $id, $user_id )['member'],
			FaqTarget::ORG_UNIT => self::in_unit( $id, $user_id ),
			FaqTarget::PLAN => self::sees_plan( $id, $user_id ),
		};
		return $public || self::can_link( $target, $id, $user_id );
	}

	private static function in_unit( int $unit_id, int $user_id ): bool {
		$unit = Services::org_unit_repo()->get( $unit_id );
		if ( null === $unit || $user_id <= 0 ) {
			return false;
		}
		$facts = \RoosterLMS\Orgs\OrgScope::target( $unit->org_id, $user_id );
		if ( ! $facts['member'] ) {
			return false;
		}
		$scope = \RoosterLMS\Orgs\OrgScope::for_user( $user_id );
		foreach ( array_unique( array_merge( array( $facts['unit'] ), array_keys( $facts['units'] ), $facts['extras'] ) ) as $placed ) {
			if ( $placed > 0 && in_array( $unit_id, $scope->chain( (int) $placed ), true ) ) {
				return true;
			}
		}
		return false;
	}

	private static function sees_plan( int $plan_id, int $user_id ): bool {
		$plan = Services::plan_repo()->get( $plan_id );
		if ( null === $plan ) {
			return false;
		}
		if ( \RoosterLMS\Plans\PlanStatus::ACTIVE === $plan->status ) {
			return $user_id > 0 || ! Settings::get( 'private_catalogue' );
		}
		if ( $user_id <= 0 ) {
			return false;
		}
		return null !== Db::value( 'SELECT a.id FROM %i a WHERE a.plan_id = %d AND a.open_slot = 1 AND ( ( a.org_id = 0 AND a.user_id = %d ) OR a.org_id IN ( SELECT m.org_id FROM %i m WHERE m.user_id = %d AND m.left_at IS NULL ) ) LIMIT 1', Db::table( 'plan_assignments' ), $plan_id, $user_id, Db::table( 'org_members' ), $user_id );
	}

	private function authorize( FaqTarget $target, int $id, Actor $actor ): void {
		if ( ! self::exists( $target, $id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		self::authorize_target( $target, $id, $actor );
	}

	private static function authorize_target( FaqTarget $target, int $id, Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		switch ( $target ) {
			case FaqTarget::SITE:
				if ( ! Users::can( $actor->user_id, FaqService::CAP_EDIT_ALL ) ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
				return;
			case FaqTarget::COURSE:
				Authorize::edit_post( $actor, (int) ( Services::course_repo()->get( $id )->home_post_id ?? 0 ) );
				return;
			case FaqTarget::LESSON:
				Authorize::edit_post( $actor, (int) ( Services::unit_repo()->get_many( array( $id ) )[ $id ]->home_post_id ?? 0 ) );
				return;
			case FaqTarget::CATEGORY:
				Authorize::manage_categories( $actor );
				return;
			case FaqTarget::ORG:
				Authorize::org_write( $actor, $id );
				return;
			case FaqTarget::ORG_UNIT:
				$unit = Services::org_unit_repo()->get( $id );
				Authorize::unit_write( $actor, (int) ( $unit->org_id ?? 0 ), $id );
				return;
			case FaqTarget::PLAN:
				\RoosterLMS\Plans\PlanService::authorize( $actor );
				return;
		}
	}

	public static function clean_links( array $links ): array {
		$out  = array();
		$seen = array();
		foreach ( $links as $link ) {
			if ( ! is_array( $link ) ) {
				continue;
			}
			$kind = $link['kind'] ?? self::KIND_FAQ;
			$kind = match ( true ) {
				'group' === $kind, self::KIND_GROUP === (int) $kind => self::KIND_GROUP,
				default => self::KIND_FAQ,
			};
			$ref = (int) ( $link['id'] ?? $link['ref_id'] ?? 0 );
			if ( $ref <= 0 || isset( $seen[ $kind . ':' . $ref ] ) ) {
				continue;
			}
			$seen[ $kind . ':' . $ref ] = true;
			$out[]                      = array( $kind, $ref );
		}
		if ( count( $out ) > self::MAX_LINKS ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'limit' ) );
		}
		return $out;
	}

	private static function target_id( FaqTarget $target, int $id ): int {
		return FaqTarget::SITE === $target ? 0 : max( 0, $id );
	}

	public static function remove_target( FaqTarget $target, int $id ): void {
		if ( $id <= 0 ) {
			return;
		}
		Db::query( 'DELETE FROM %i WHERE target_type = %d AND target_id = %d', Db::table( 'faq_links' ), $target->value, $id );
		Services::faq_links()->forget();
	}

	public static function merge_category( int $from, int $into ): void {
		if ( $from <= 0 || $into <= 0 || $from === $into ) {
			return;
		}
		$table = Db::table( 'faq_links' );
		$top   = (int) Db::value( 'SELECT COALESCE(MAX(position) + 1, 0) FROM %i WHERE target_type = %d AND target_id = %d', $table, FaqTarget::CATEGORY->value, $into );
		Db::query( 'UPDATE IGNORE %i SET target_id = %d, position = position + %d WHERE target_type = %d AND target_id = %d', $table, $into, $top, FaqTarget::CATEGORY->value, $from );
		Db::query( 'DELETE FROM %i WHERE target_type = %d AND target_id = %d', $table, FaqTarget::CATEGORY->value, $from );
		Services::faq_links()->forget();
	}

	public static function object_deleted( $kind, $id ): void {
		$target = match ( (string) $kind ) {
			Uses::ORG => FaqTarget::ORG,
			Uses::ORG_UNIT => FaqTarget::ORG_UNIT,
			Uses::PLAN => FaqTarget::PLAN,
			default => null,
		};
		if ( null !== $target ) {
			self::remove_target( $target, (int) $id );
		}
	}

	public static function org_deleting( $org_id, $context = array() ): void {
		self::remove_target( FaqTarget::ORG, (int) $org_id );
		foreach ( is_array( $context ) ? (array) ( $context['unit_ids'] ?? array() ) : array() as $unit ) {
			self::remove_target( FaqTarget::ORG_UNIT, (int) $unit );
		}
	}

	public function forget(): void {
		$this->memo = array();
	}
}
