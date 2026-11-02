<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ItemState;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Uses;
use RoosterLMS\Enrolment\ChangeResult;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class AccessTemplateService {

	public function create_master( string $name, Actor $actor ): AccessTemplate {
		Authorize::site_admin( $actor );
		return $this->insert( 0, self::name( $name ), null, $actor );
	}

	public function create_instance( int $org_id, string $name, ?int $master_id, Actor $actor ): AccessTemplate {
		Authorize::org_write( $actor, $org_id );
		if ( $org_id <= 0 ) {
			DomainError::raise( ErrorCode::INVALID );
		}
		if ( null !== $master_id ) {
			$master = Services::access_rule_repo()->template( $master_id );
			if ( null === $master || ! $master->is_master() ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
		}
		return $this->insert( $org_id, self::name( $name ), $master_id, $actor );
	}

	public function rename( int $id, string $name, Actor $actor ): AccessTemplate {
		$template = $this->authorized( $id, $actor );
		$name     = self::name( $name );
		if ( $template->name !== $name ) {
			Transaction::run(
				static function () use ( $id, $name ): void {
				Db::query( 'UPDATE %i SET name = %s, updated_at = %s WHERE id = %d', Db::table( 'access_templates' ), $name, Transaction::now(), $id );
				}
			);
			Services::access_rule_repo()->forget();
			Services::strings()->register( TextObject::TEMPLATE, $id, $name, '', $template->name );
		}
		return Services::access_rule_repo()->template( $id ) ?? $template;
	}

	public function archive( int $id, Actor $actor ): AccessTemplate {
		return $this->set_state( $id, AccessTemplate::ARCHIVED, $actor );
	}

	public function restore( int $id, Actor $actor ): AccessTemplate {
		return $this->set_state( $id, AccessTemplate::ACTIVE, $actor );
	}

	public function uses( int $id ): array {
		$orgs  = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE access_tpl_id = %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $id );
		$plans = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE access_template_id = %d LOCK IN SHARE MODE', Db::table( 'plans' ), $id );
		return Uses::of(
			Uses::ACCESS_TEMPLATE,
			$id,
			array(
				/* translators: %s: number of organisations. */
				Uses::line( sprintf( _n( 'active in %s organisation', 'active in %s organisations', $orgs, 'rooster-lms' ), number_format_i18n( $orgs ) ), $orgs ),
				/* translators: %s: number of plans. */
				Uses::line( sprintf( _n( 'used by %s plan', 'used by %s plans', $plans, 'rooster-lms' ), number_format_i18n( $plans ) ), $plans ),
			)
		);
	}

	public function delete( int $id, Actor $actor ): void {
		$template = $this->authorized( $id, $actor );
		Transaction::run(
			function () use ( $id, $template ): void {
			if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'access_templates' ), $id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				Uses::refuse( $template->name, $this->uses( $id ) );
				do {
					$gone = Db::query( 'DELETE FROM %i WHERE template_id = %d LIMIT %d', Db::table( 'access_rules' ), $id, 1000 );
				} while ( $gone >= 1000 );
				Db::query( 'UPDATE %i SET source_id = NULL WHERE source_id = %d', Db::table( 'access_templates' ), $id );
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'access_templates' ), $id );
				Uses::deleted( Uses::ACCESS_TEMPLATE, $id );
			}
		);
		Services::access_rule_repo()->forget();
	}

	private function set_state( int $id, int $state, Actor $actor ): AccessTemplate {
		$template = $this->authorized( $id, $actor );
		if ( $template->state !== $state ) {
			Transaction::run(
				static function () use ( $id, $state ): void {
				if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'access_templates' ), $id ) ) {
						DomainError::raise( ErrorCode::NOT_FOUND );
					}
					Db::query( 'UPDATE %i SET state = %d WHERE id = %d', Db::table( 'access_templates' ), $state, $id );
				}
			);
			Services::access_rule_repo()->forget();
		}
		return Services::access_rule_repo()->template( $id ) ?? $template;
	}

	public function save_rules( int $template_id, RuleDiff $diff, Actor $actor, string $confirm = '' ): ChangeResult {
		$template = $this->authorized( $template_id, $actor );
		if ( $diff->is_empty() ) {
			return ChangeResult::none();
		}
		$this->validate( $template, $diff->add );
		$org_id = $template->org_id;
		if ( $org_id > 0 ) {
			Services::org_repo()->forget( $org_id );
		}
		$active = $org_id > 0 && Services::org_repo()->get( $org_id )?->access_tpl_id === $template_id;
		if ( $active ) {
			$estimate = Services::programme()->estimate( $org_id, $this->removed_pairs( $template_id, $org_id, $diff ), 'matrix:' . $template_id );
			if ( $estimate->needs_confirmation && ! hash_equals( $estimate->confirm, $confirm ) ) {
				return $estimate;
			}
		}
		Transaction::run(
			static function () use ( $template_id, $org_id, $diff, $actor ): void {
				global $wpdb;
				if ( $org_id > 0 ) {
					Db::row( 'SELECT id FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $org_id );
				}
				if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'access_templates' ), $template_id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( ! JobRoleService::hold( array_map( static fn( AccessRule $r ): int => $r->job_role_id, $diff->add ) ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'rule' ) );
				}
				if ( array() !== $diff->remove ) {
					$tuples = array();
					foreach ( $diff->remove as $rule ) {
						$tuples[] = SqlPart::of( '(%d, %d, %d)', $rule->job_role_id, $rule->course_id, $rule->item_id );
					}
					Db::query( SqlPart::of( 'DELETE FROM %i WHERE template_id = %d AND (job_role_id, course_id, item_id) IN ', Db::table( 'access_rules' ), $template_id )->add( SqlPart::of( '(' )->add( SqlPart::join( ', ', $tuples ) )->add( ')' ) ) );
				}
				if ( array() !== $diff->add ) {
					$values = array();
					foreach ( $diff->add as $rule ) {
						$values[] = SqlPart::of( '(%d, %d, %d, %d)', $template_id, $rule->job_role_id, $rule->course_id, $rule->item_id );
					}
					Db::query( SqlPart::of( 'INSERT IGNORE INTO %i (template_id, job_role_id, course_id, item_id) VALUES ', Db::table( 'access_rules' ) )->add( SqlPart::join( ', ', $values ) ) );
				}
				Db::query( 'UPDATE %i SET updated_at = %s WHERE id = %d', Db::table( 'access_templates' ), Transaction::now(), $template_id );
				( new EventWriter() )->record( new Event( Verb::MATRIX_CHANGED, $actor, 0, 0, 0, $org_id, 0, (float) ( count( $diff->add ) + count( $diff->remove ) ), $template_id ) );
				self::matrix_hook( $org_id, $template_id, $actor );
			}
		);
		Services::access_rule_repo()->forget();
		Services::programme_gate()->forget();
		if ( ! $active ) {
			return ChangeResult::none();
		}
		return Services::programme()->apply( $org_id, Services::programme()->learners_with_roles( $org_id, $diff->job_role_ids() ), $actor );
	}

	public function set_active( int $org_id, ?int $template_id, Actor $actor, string $confirm = '' ): ChangeResult {
		Authorize::org_write( $actor, $org_id );
		Services::org_repo()->forget( $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( null !== $template_id ) {
			$template = Services::access_rule_repo()->template( $template_id );
			if ( null === $template || $template->org_id !== $org_id ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
		}
		if ( $org->access_tpl_id === $template_id ) {
			return ChangeResult::none();
		}
		$roles = Services::job_role_repo()->org_ids( $org_id );
		$pairs = array();
		foreach ( $roles as $role ) {
			$before = null === $org->access_tpl_id ? array() : array_keys( Services::access_rule_repo()->for_job_role( $org->access_tpl_id, $role ) );
			$after  = null === $template_id ? array() : array_keys( Services::access_rule_repo()->for_job_role( $template_id, $role ) );
			$lost   = array_diff( $before, $after, Services::audience_repo()->courses_for_job_role( $org_id, $role ) );
			if ( array() !== $lost ) {
				$pairs[ $role ] = array_values( $lost );
			}
		}
		$estimate = Services::programme()->estimate( $org_id, $pairs, 'template' );
		if ( $estimate->needs_confirmation && ! hash_equals( $estimate->confirm, $confirm ) ) {
			return $estimate;
		}
		Transaction::run(
			static function () use ( $org_id, $template_id, $actor ): void {
				if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d AND status <> %d FOR UPDATE', Db::table( 'orgs' ), $org_id, OrgStatus::DELETED->value ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( null !== $template_id && null === Db::row( 'SELECT id FROM %i WHERE id = %d AND org_id = %d LOCK IN SHARE MODE', Db::table( 'access_templates' ), $template_id, $org_id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( null === $template_id ) {
					Db::query( 'UPDATE %i SET access_tpl_id = NULL, updated_at = %s WHERE id = %d', Db::table( 'orgs' ), Transaction::now(), $org_id );
				} else {
					Db::query( 'UPDATE %i SET access_tpl_id = %d, updated_at = %s WHERE id = %d', Db::table( 'orgs' ), $template_id, Transaction::now(), $org_id );
				}
				( new EventWriter() )->record( new Event( Verb::MATRIX_CHANGED, $actor, 0, 0, 0, $org_id, 0, null, (int) $template_id ) );
				self::matrix_hook( $org_id, (int) $template_id, $actor );
			}
		);
		Services::org_repo()->forget( $org_id );
		Services::programme_gate()->forget();
		return Services::programme()->apply( $org_id, Services::programme()->learners_with_roles( $org_id, $roles ), $actor );
	}

	public function resync_from_master( int $instance_id, Actor $actor, string $confirm = '' ): ChangeResult {
		$instance = $this->authorized( $instance_id, $actor );
		$master   = null === $instance->source_id ? null : Services::access_rule_repo()->template( $instance->source_id );
		if ( $instance->is_master() || null === $master ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'no_master' ) );
		}
		$want = array();
		foreach ( $this->filtered_rules( $master->id, $instance->org_id ) as $rule ) {
			$want[ $rule->key() ] = $rule;
		}
		$have = array();
		foreach ( Services::access_rule_repo()->all_rules( $instance_id ) as $rule ) {
			$have[ $rule->key() ] = $rule;
		}
		return $this->save_rules( $instance_id, new RuleDiff( array_values( array_diff_key( $want, $have ) ), array_values( array_diff_key( $have, $want ) ) ), $actor, $confirm );
	}

	public function preview_import( int $org_id, int $master_id, array $extra_courses, Actor $actor ): array {
		Authorize::site_admin( $actor );
		$master = Services::access_rule_repo()->template( $master_id );
		Services::org_repo()->forget( $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $master || ! $master->is_master() || null === $org ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$instance = null;
		foreach ( Services::access_rule_repo()->templates( $org_id ) as $template ) {
			if ( $template->source_id === $master_id ) {
				$instance = $template;
			}
		}
		$rules   = Services::access_rule_repo()->all_rules( $master_id );
		$roles   = array_flip( Services::job_role_repo()->org_ids( $org_id ) );
		$in_cat  = Services::catalogue_repo()->contains( $org_id, array_map( static fn( AccessRule $r ): int => $r->course_id, $rules ) );
		$extra   = array_flip( CourseRepository::ids( $extra_courses ) );
		$items   = Services::curriculum_repo()->items( array_map( static fn( AccessRule $r ): int => $r->item_id, $rules ) );
		$want    = array();
		$after   = array();
		$courses = array();
		foreach ( $rules as $rule ) {
			$item = $items[ $rule->item_id ] ?? null;
			if ( isset( $roles[ $rule->job_role_id ] ) && ( ( $in_cat[ $rule->course_id ] ?? false ) || isset( $extra[ $rule->course_id ] ) )
				&& ( 0 === $rule->item_id || ( null !== $item && $item->course_id === $rule->course_id && ItemState::ACTIVE === $item->state ) ) ) {
				$want[ $rule->key() ]                            = true;
				$after[ $rule->job_role_id ][ $rule->course_id ] = true;
				$courses[ $rule->course_id ]                     = true;
			}
		}
		$have = array();
		if ( null !== $instance ) {
			foreach ( Services::access_rule_repo()->all_rules( $instance->id ) as $rule ) {
				$have[ $rule->key() ] = true;
			}
		}
		$before_courses = array();
		$pairs          = array();
		foreach ( array_keys( $roles ) as $role ) {
			$before = null === $org->access_tpl_id ? array() : array_keys( Services::access_rule_repo()->for_job_role( $org->access_tpl_id, (int) $role ) );
			foreach ( $before as $course ) {
				$before_courses[ (int) $course ] = true;
			}
			$lost = array_diff( $before, array_keys( $after[ $role ] ?? array() ), Services::audience_repo()->courses_for_job_role( $org_id, (int) $role ) );
			if ( array() !== $lost ) {
				$pairs[ (int) $role ] = array_values( array_map( 'intval', $lost ) );
			}
		}
		$added   = array_values( array_map( 'intval', array_keys( array_diff_key( $courses, $before_courses ) ) ) );
		$removed = array_values( array_map( 'intval', array_keys( array_diff_key( $before_courses, $courses ) ) ) );
		sort( $added );
		sort( $removed );
		return array(
			'instance_id'     => null === $instance ? 0 : $instance->id,
			'create'          => null === $instance,
			'activate'        => null === $instance || $org->access_tpl_id !== $instance->id,
			'courses_added'   => $added,
			'courses_removed' => $removed,
			'rules_added'     => count( array_diff_key( $want, $have ) ),
			'rules_removed'   => count( array_diff_key( $have, $want ) ),
			'estimate'        => array() === $pairs ? new ChangeResult( false, false, '', 0, 0, 0 ) : Services::programme()->estimate( $org_id, $pairs, 'template' ),
		);
	}

	private function insert( int $org_id, string $name, ?int $master_id, Actor $actor ): AccessTemplate {
		if ( '' === $name ) {
			DomainError::raise( ErrorCode::INVALID );
		}
		$rules    = null === $master_id ? array() : $this->filtered_rules( $master_id, $org_id );
		$template = Transaction::run(
			static function () use ( $org_id, $name, $master_id, $rules, $actor ): AccessTemplate {
				global $wpdb;
				$now = Transaction::now();
				if ( $org_id > 0 && null === Db::row( 'SELECT id FROM %i WHERE id = %d AND status <> %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $org_id, OrgStatus::DELETED->value ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( null !== $master_id && null === Db::row( 'SELECT id FROM %i WHERE id = %d AND org_id = 0 LOCK IN SHARE MODE', Db::table( 'access_templates' ), $master_id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( null === $master_id ) {
					Db::query( 'INSERT INTO %i (org_id, source_id, name, updated_at) VALUES (%d, NULL, %s, %s)', Db::table( 'access_templates' ), $org_id, $name, $now );
				} else {
					Db::query( 'INSERT INTO %i (org_id, source_id, name, updated_at) VALUES (%d, %d, %s, %s)', Db::table( 'access_templates' ), $org_id, $master_id, $name, $now );
				}
				$id = Db::insert_id();
				if ( array() !== $rules ) {
					$values = array();
					foreach ( $rules as $rule ) {
						$values[] = SqlPart::of( '(%d, %d, %d, %d)', $id, $rule->job_role_id, $rule->course_id, $rule->item_id );
					}
					Db::query( SqlPart::of( 'INSERT IGNORE INTO %i (template_id, job_role_id, course_id, item_id) VALUES ', Db::table( 'access_rules' ) )->add( SqlPart::join( ', ', $values ) ) );
				}
				( new EventWriter() )->record( new Event( Verb::MATRIX_CHANGED, $actor, 0, 0, 0, $org_id, 0, (float) count( $rules ), $id ) );
				return new AccessTemplate( $id, $org_id, $master_id, $name, $now );
			}
		);
		Services::access_rule_repo()->forget();
		Services::strings()->register( TextObject::TEMPLATE, $template->id, $template->name );
		return $template;
	}

	private function filtered_rules( int $master_id, int $org_id ): array {
		$rules = Services::access_rule_repo()->all_rules( $master_id );
		if ( array() === $rules || $org_id <= 0 ) {
			return $rules;
		}
		$roles   = array_flip( array_map( static fn( JobRole $r ): int => $r->id, Services::job_role_repo()->for_org( $org_id ) ) );
		$courses = Services::catalogue_repo()->contains( $org_id, array_map( static fn( AccessRule $r ): int => $r->course_id, $rules ) );
		$items   = Services::curriculum_repo()->items( array_map( static fn( AccessRule $r ): int => $r->item_id, $rules ) );
		$out     = array();
		foreach ( $rules as $rule ) {
			$item = $items[ $rule->item_id ] ?? null;
			if ( isset( $roles[ $rule->job_role_id ] ) && ( $courses[ $rule->course_id ] ?? false )
				&& ( 0 === $rule->item_id || ( null !== $item && $item->course_id === $rule->course_id && ItemState::ACTIVE === $item->state ) ) ) {
				$out[] = $rule;
			}
		}
		return $out;
	}

	private function validate( AccessTemplate $template, array $rules ): void {
		if ( array() === $rules ) {
			return;
		}
		$course_ids = CourseRepository::ids( array_map( static fn( AccessRule $r ): int => $r->course_id, $rules ) );
		if ( $template->is_master() ) {
			$roles = array();
			foreach ( Services::job_role_repo()->all() as $role ) {
				$roles[ $role->id ] = true;
			}
			$courses = array();
			foreach ( Services::course_repo()->get_many( $course_ids ) as $id => $course ) {
				$courses[ $id ] = $course->is_active();
			}
		} else {
			$roles   = array_fill_keys( array_map( static fn( JobRole $r ): int => $r->id, Services::job_role_repo()->for_org( $template->org_id ) ), true );
			$courses = Services::catalogue_repo()->contains( $template->org_id, $course_ids );
		}
		$items = Services::curriculum_repo()->items( array_map( static fn( AccessRule $r ): int => $r->item_id, $rules ) );
		foreach ( $rules as $rule ) {
			$item = $items[ $rule->item_id ] ?? null;
			$ok   = isset( $roles[ $rule->job_role_id ] ) && ( $courses[ $rule->course_id ] ?? false )
				&& ( 0 === $rule->item_id || ( null !== $item && $item->course_id === $rule->course_id && ItemState::ACTIVE === $item->state ) );
			if ( ! $ok ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason'      => 'rule',
						'job_role_id' => $rule->job_role_id,
						'course_id'   => $rule->course_id,
						'item_id'     => $rule->item_id,
					)
				);
			}
		}
	}

	private function removed_pairs( int $template_id, int $org_id, RuleDiff $diff ): array {
		if ( array() === $diff->remove ) {
			return array();
		}
		$pairs = array();
		foreach ( $diff->remove as $rule ) {
			$pairs[ $rule->job_role_id ][ $rule->course_id ] = true;
		}
		$out = array();
		foreach ( $pairs as $role => $courses ) {
			$after = Services::access_rule_repo()->for_job_role( $template_id, $role );
			foreach ( $diff->remove as $rule ) {
				if ( $rule->job_role_id === $role && isset( $after[ $rule->course_id ] ) ) {
					$after[ $rule->course_id ] = array_values( array_diff( $after[ $rule->course_id ], array( $rule->item_id ) ) );
				}
			}
			foreach ( $diff->add as $rule ) {
				if ( $rule->job_role_id === $role ) {
					$after[ $rule->course_id ][] = $rule->item_id;
				}
			}
			$audience = array_flip( Services::audience_repo()->courses_for_job_role( $org_id, $role ) );
			foreach ( array_keys( $courses ) as $course_id ) {
				if ( array() === ( $after[ $course_id ] ?? array() ) && ! isset( $audience[ $course_id ] ) ) {
					$out[ $role ][] = (int) $course_id;
				}
			}
		}
		return $out;
	}

	private function authorized( int $id, Actor $actor ): AccessTemplate {
		Services::access_rule_repo()->forget();
		$template = Services::access_rule_repo()->template( $id );
		if ( null === $template ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $template->is_master() ) {
			Authorize::site_admin( $actor );
		} else {
			Authorize::org_write( $actor, $template->org_id );
		}
		return $template;
	}

	private static function matrix_hook( int $org_id, int $template_id, Actor $actor ): void {
		Transaction::after_commit(
			static function () use ( $org_id, $template_id, $actor ): void {
				do_action( 'rooster_lms_matrix_changed', $org_id, $template_id, $actor->user_id );
			}
		);
	}

	public function bulk_diff( AccessTemplate $template, int $job_role_id, int $category_id, bool $subtree, bool $grant ): RuleDiff {
		if ( $template->is_master() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'bulk' ) );
		}
		$roles = array_map( static fn( JobRole $r ): int => $r->id, Services::job_role_repo()->for_org( $template->org_id ) );
		if ( $job_role_id > 0 ) {
			if ( ! in_array( $job_role_id, $roles, true ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'job_role' ) );
			}
			$roles = array( $job_role_id );
		}
		$courses = array_map( 'intval', Db::col( 'SELECT course_id FROM %i WHERE org_id = %d ORDER BY course_id /* outside-tx */', Db::table( 'org_catalogue' ), $template->org_id ) );
		if ( $category_id > 0 && array() !== $courses ) {
			$wanted  = $subtree ? Services::category_repo()->subtree_ids( $category_id ) : array( $category_id );
			$filings = Services::category_repo()->filings( \RoosterLMS\Content\ObjectType::COURSE, $courses );
			$courses = array_values( array_filter( $courses, static fn( int $id ): bool => array() !== array_intersect( $filings[ $id ] ?? array(), $wanted ) ) );
		}
		$add    = array();
		$remove = array();
		if ( array() === $courses || array() === $roles ) {
			return new RuleDiff( $add, $remove );
		}
		if ( $grant ) {
			foreach ( $courses as $course_id ) {
				foreach ( $roles as $role_id ) {
					$add[] = new AccessRule( $role_id, $course_id, 0 );
				}
			}
			return new RuleDiff( $add, $remove );
		}
		$rows = Db::rows(

				'SELECT job_role_id, course_id, item_id /* outside-tx */ FROM %i WHERE template_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') AND job_role_id IN (' . implode( ',', array_fill( 0, count( $roles ), '%d' ) ) . ')',
				array_merge( array( Db::table( 'access_rules' ), $template->id ), $courses, $roles )

		);
		foreach ( $rows as $row ) {
			$remove[] = new AccessRule( (int) $row['job_role_id'], (int) $row['course_id'], (int) $row['item_id'] );
		}
		return new RuleDiff( $add, $remove );
	}

	private static function name( string $name ): string {
		return mb_substr( trim( sanitize_text_field( $name ) ), 0, 190 );
	}
}
