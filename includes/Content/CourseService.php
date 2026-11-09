<?php

namespace RoosterLMS\Content;

use RoosterLMS\Categories\CategoryCounts;
use RoosterLMS\Categories\CategorySync;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Lock;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class CourseService {

	public const EXTERNAL_RULES = array( 'score', 'launch' );

	private static array $created = array();

	public function ensure_course_for_post( int $post_id ): int {
		return $this->ensure( ObjectType::COURSE, $post_id );
	}

	public function ensure_unit_for_post( int $post_id ): int {
		return $this->ensure( ObjectType::UNIT, $post_id );
	}

	public function unit_for_post( int $post_id ): UnitLookup {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post || 'auto-draft' === $post->post_status ) {
			return new UnitLookup( 0, UnitLookup::NOT_FOUND );
		}
		if ( ObjectType::UNIT !== self::type_of( $post ) ) {
			return new UnitLookup( 0, UnitLookup::WRONG_TYPE );
		}
		$mapped = Services::unit_repo()->id_for_post( $post_id );
		if ( $mapped > 0 ) {
			return new UnitLookup( $mapped );
		}
		if ( 'trash' === $post->post_status ) {
			return new UnitLookup( 0, UnitLookup::TRASHED );
		}
		$provider = Providers::current();
		if ( 'none' !== $provider->id() && '' === Language::normalize( $provider->post_language( $post_id ) ) ) {
			return new UnitLookup( 0, UnitLookup::NO_LANGUAGE );
		}
		$id = $this->ensure_unit_for_post( $post_id );
		if ( $id > 0 ) {
			Services::courses()->sync_post_state( $post_id );
		}
		return $id > 0 ? new UnitLookup( $id ) : new UnitLookup( 0, UnitLookup::NOT_FOUND );
	}

	public function set_unit_type( int $unit_id, UnitType $type, Actor $actor ): bool {
		self::authorize_units( $actor );
		$allowed = array( UnitType::LESSON, UnitType::PACKAGE, UnitType::EXTERNAL, UnitType::LIVE, UnitType::ASSIGNMENT, UnitType::H5P );
		if ( ! in_array( $type, $allowed, true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unit_type' ) );
		}
		$changed = (bool) Transaction::run(
			static function () use ( $unit_id, $type, $allowed ): bool {
			$row = Db::row( 'SELECT unit_type FROM %i WHERE id = %d FOR UPDATE', Db::table( 'units' ), $unit_id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$old = UnitType::tryFrom( (int) $row['unit_type'] );
				if ( $old === $type ) {
					return false;
				}
				if ( ! in_array( $old, $allowed, true ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unit_type' ) );
				}
				Db::query( 'UPDATE %i SET unit_type = %d, updated_at = %s WHERE id = %d', Db::table( 'units' ), $type->value, Transaction::now(), $unit_id );
				return true;
			}
		);
		if ( $changed ) {
			Services::unit_repo()->forget( array( $unit_id ) );
			Services::gate()->forget();
		}
		return $changed;
	}

	public function set_unit_settings( int $unit_id, array $settings, Actor $actor ): bool {
		self::authorize_units( $actor );
		$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		if ( null === $unit ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( UnitType::EXTERNAL === $unit->type ) {
			$placement = $settings['placement_id'] ?? null;
			$rule      = $settings['complete_on'] ?? null;
			if ( ! is_int( $placement ) || $placement < 1 || array() !== array_diff( array_keys( $settings ), array( 'placement_id', 'complete_on' ) )
				|| ( null !== $rule && ! in_array( $rule, self::EXTERNAL_RULES, true ) ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'settings' ) );
			}
			$clean = null === $rule ? array( 'placement_id' => $placement ) : array(
				'placement_id' => $placement,
				'complete_on'  => $rule,
			);
		} elseif ( UnitType::H5P === $unit->type ) {
			$clean = \RoosterLMS\H5P\H5PProvider::clean( $settings );
		} elseif ( UnitType::LIVE === $unit->type && array() !== $settings ) {
			$session = $settings['session_id'] ?? null;
			if ( array( 'session_id' ) !== array_keys( $settings ) || ! is_int( $session ) || $session < 1 ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'settings' ) );
			}
			$clean = array( 'session_id' => $session );
		} elseif ( array() === $settings ) {
			$clean = array();
		} else {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'settings' ) );
		}
		$json    = array() === $clean ? null : (string) wp_json_encode( $clean );
		$changed = (bool) Transaction::run(
			static function () use ( $unit_id, $json ): bool {
			$row = Db::row( 'SELECT settings FROM %i WHERE id = %d FOR UPDATE', Db::table( 'units' ), $unit_id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( ( null === $row['settings'] ? null : (string) $row['settings'] ) === $json ) {
					return false;
				}
				if ( null === $json ) {
					Db::query( 'UPDATE %i SET settings = NULL, updated_at = %s WHERE id = %d', Db::table( 'units' ), Transaction::now(), $unit_id );
				} else {
					Db::query( 'UPDATE %i SET settings = %s, updated_at = %s WHERE id = %d', Db::table( 'units' ), $json, Transaction::now(), $unit_id );
				}
				return true;
			}
		);
		if ( $changed ) {
			Services::unit_repo()->forget( array( $unit_id ) );
		}
		return $changed;
	}

	public function register_group( ObjectType $type, array $post_by_lang, int $home_post_id, Actor $actor ): int {
		if ( ! $actor->is_trusted() ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$posts = array();
		foreach ( $post_by_lang as $lang => $post_id ) {
			$lang = Language::normalize( (string) $lang );
			if ( '' !== $lang && (int) $post_id > 0 ) {
				$posts[ $lang ] = (int) $post_id;
			}
		}
		if ( array() === $posts || ! in_array( $home_post_id, $posts, true ) ) {
			DomainError::raise( ErrorCode::INVALID );
		}
		$id = (int) Transaction::run(
			function () use ( $type, $posts, $home_post_id ): int {
			$ids    = array_values( $posts );
				$mapped = Db::rows( 'SELECT post_id, object_type, object_id FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY object_id FOR UPDATE', array_merge( array( Db::table( 'object_posts' ) ), $ids ) );
				$object = 0;
				$have   = array();
				foreach ( $mapped as $row ) {
					if ( (int) $row['object_type'] !== $type->value ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'wrong_type' ) );
					}
					$have[ (int) $row['post_id'] ] = true;
					$object                        = 0 === $object ? (int) $row['object_id'] : $object;
				}
				if ( 0 === $object ) {
					$now   = Transaction::now();
					$state = self::state_of_status( (string) get_post_status( $home_post_id ) );
					foreach ( $posts as $post_id ) {
						if ( 'publish' === get_post_status( $post_id ) ) {
							$state = ObjectState::ACTIVE;
						}
					}
					if ( ObjectType::COURSE === $type ) {
						Db::query( 'INSERT INTO %i (home_post_id, visibility, state, created_by, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %s)', Db::table( 'courses' ), $home_post_id, CourseVisibility::PUBLIC->value, $state->value, (int) get_post_field( 'post_author', $home_post_id ), $now, $now );
					} else {
						$unit_type = PostTypes::QUIZ === get_post_type( $home_post_id ) ? UnitType::QUIZ : UnitType::LESSON;
						Db::query( 'INSERT INTO %i (unit_type, home_post_id, state, created_at, updated_at) VALUES (%d, %d, %d, %s, %s)', Db::table( 'units' ), $unit_type->value, $home_post_id, $state->value, $now, $now );
					}
					$object = Db::insert_id();
					if ( ObjectType::COURSE === $type ) {
						Services::course_staff()->seed_principal( $object, (int) get_post_field( 'post_author', $home_post_id ) );
					}
				}
				foreach ( $posts as $lang => $post_id ) {
					if ( isset( $have[ $post_id ] ) || ! $this->slot_free( $type, $object, $lang, $post_id ) ) {
						continue;
					}
					$this->insert_map( $type, $object, $post_id, $lang, $post_id !== $home_post_id );
				}
				return $object;
			}
		);
		Transaction::after_commit(
			function () use ( $home_post_id ): void {
				$this->sync_post_state( $home_post_id );
			}
		);
		return $id;
	}

	private static function authorize_units( Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->user_id <= 0 || ! \RoosterLMS\Domain\Users::can( $actor->user_id, 'rooster_lms_manage_settings' ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	public function resolve_post( int $post_id ): int {
		return $this->resolve( ObjectType::COURSE, $post_id );
	}

	public function resolve_unit_post( int $post_id ): int {
		return $this->resolve( ObjectType::UNIT, $post_id );
	}

	public function reconcile_translation( int $post_id ): void {
		$post = get_post( $post_id );
		$type = $post instanceof \WP_Post ? self::type_of( $post ) : null;
		if ( null === $type ) {
			return;
		}
		$mapping = $this->mapping( $post_id );
		if ( null === $mapping || $mapping[0] !== $type || empty( self::$created[ $type->value . ':' . $mapping[1] ] ) ) {
			return;
		}
		$own    = $mapping[1];
		$lang   = Language::normalize( Providers::current()->post_language( $post_id ) );
		$target = $this->sibling_object( $type, $post_id, false, $own );
		if ( '' === $lang || $target <= 0 ) {
			return;
		}
		Transaction::run(
			function () use ( $type, $post_id, $own, $target, $lang ): void {
			Lock::shared( self::tree_lock( $type ) );
				$table = self::table( $type );
				$row   = $this->object_row_locked( $type, $own );
				if ( null === $row ) {
					return;
				}
				if ( $this->has_content( $type, $own ) || ! $this->slot_free( $type, $target, $lang, $post_id ) ) {
					return;
				}
				Db::query( 'UPDATE %i SET object_id = %d, lang = %s WHERE post_id = %d', Db::table( 'object_posts' ), $target, $lang, $post_id );
				$left = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE object_type = %d AND object_id = %d FOR UPDATE', Db::table( 'object_posts' ), $type->value, $own );
				if ( 0 === $left ) {
					$this->remove_filings( $type, $own, CategoryCounts::countable_row( $type, $row ) );
					Db::query( 'DELETE FROM %i WHERE id = %d', $table, $own );
					\RoosterLMS\Persons\Impact::target_deleted( ObjectType::COURSE === $type ? \RoosterLMS\Persons\PersonTarget::COURSE : \RoosterLMS\Persons\PersonTarget::LESSON, $own );
					\RoosterLMS\CourseInfo\Cleanup::content_deleted( ObjectType::COURSE === $type, $own );
					if ( ObjectType::UNIT === $type ) {
						self::delete_question_rows( $own );
					}
					if ( ObjectType::COURSE === $type ) {
						Db::query( 'DELETE FROM %i WHERE course_id = %d', Db::table( 'course_staff' ), $own );
						CourseStaffService::invalidate_staff_users();
						Services::course_staff()->forget();
					}
				}
				unset( self::$created[ $type->value . ':' . $own ] );
				$this->forget_memos( $type, array( $own, $target ), array( $post_id ) );
				$this->file_after_commit( $type, $post_id, true );
			}
		);
	}

	public function translation_conflict( int $post_id ): bool {
		$post = get_post( $post_id );
		$type = $post instanceof \WP_Post ? self::type_of( $post ) : null;
		if ( null === $type ) {
			return false;
		}
		$mapping = $this->mapping( $post_id );
		if ( null === $mapping || $mapping[0] !== $type ) {
			return false;
		}
		return $this->sibling_object( $type, $post_id, false, $mapping[1] ) > 0;
	}

	public function language_conflict( int $post_id ): bool {
		$row = Db::row( 'SELECT lang FROM %i WHERE post_id = %d', Db::table( 'object_posts' ), $post_id );
		if ( null === $row ) {
			return false;
		}
		$lang = Language::normalize( Providers::current()->post_language( $post_id ) );
		return '' !== $lang && $lang !== (string) $row['lang'];
	}

	public function sync_post_state( int $post_id ): void {
		$mapping = $this->mapping( $post_id );
		if ( null === $mapping ) {
			return;
		}
		Transaction::run(
			function () use ( $mapping ): void {
				Lock::shared( self::tree_lock( $mapping[0] ) );
				$this->sync_object( $mapping[0], $mapping[1] );
			}
		);
	}

	public function forget_post( int $post_id ): void {
		$mapping = $this->mapping( $post_id );
		if ( null === $mapping ) {
			return;
		}
		Transaction::run(
			function () use ( $mapping, $post_id ): void {
				Lock::shared( self::tree_lock( $mapping[0] ) );
				Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', self::table( $mapping[0] ), $mapping[1] );
				Db::query( 'DELETE FROM %i WHERE post_id = %d', Db::table( 'object_posts' ), $post_id );
				$this->forget_memos( $mapping[0], array( $mapping[1] ), array( $post_id ) );
				$this->sync_object( $mapping[0], $mapping[1] );
			}
		);
	}

	public function update_settings( int $course_id, CourseSettings $settings, Actor $actor ): Course {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $course->home_post_id );
		if ( $settings->completion_percent < 1 || $settings->completion_percent > 100 ) {
			DomainError::raise( ErrorCode::INVALID );
		}
		$template = $settings->certificate_tpl_id;
		if ( null !== $template && $template > 0 && PostTypes::CERTIFICATE_TPL !== get_post_type( $template ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'certificate_template' ) );
		}
		if ( null !== $template && $template < -1 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'certificate_template' ) );
		}
		return Transaction::run(
			function () use ( $course_id, $settings, $actor ): Course {
			Lock::shared( CategoryTaxonomy::COURSE->lock_name() );
				$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'courses' ), $course_id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$old        = Course::from_row( $row );
				$sequential = $settings->sequential ?? $old->sequential;
				$template   = null === $settings->certificate_tpl_id ? $old->certificate_tpl_id : ( $settings->certificate_tpl_id < 0 ? null : $settings->certificate_tpl_id );
				if ( $old->visibility === $settings->visibility && $old->enrol_policy === $settings->enrol_policy
					&& $old->completion_rule === $settings->completion_rule && $old->completion_percent === $settings->completion_percent
					&& $old->sequential === $sequential && $old->certificate_tpl_id === $template ) {
					return $old;
				}
				Db::query(

						'UPDATE %i SET visibility = %d, enrol_policy = %d, completion_rule = %d, completion_percent = %d, sequential = %d, updated_at = %s WHERE id = %d',
						Db::table( 'courses' ),
						$settings->visibility->value,
						$settings->enrol_policy->value,
						$settings->completion_rule->value,
						$settings->completion_percent,
						$sequential ? 1 : 0,
						Transaction::now(),
						$course_id

				);
				if ( $old->certificate_tpl_id !== $template ) {
					if ( null === $template ) {
						Db::query( 'UPDATE %i SET certificate_tpl_id = NULL WHERE id = %d', Db::table( 'courses' ), $course_id );
					} else {
						Db::query( 'UPDATE %i SET certificate_tpl_id = %d WHERE id = %d', Db::table( 'courses' ), $template, $course_id );
					}
				}
				( new EventWriter() )->record( new Event( Verb::COURSE_SETTINGS_CHANGED, $actor, 0, $course_id ) );
				if ( $old->completion_rule !== $settings->completion_rule || $old->completion_percent !== $settings->completion_percent ) {
					Services::progress()->schedule_recompute( $course_id );
				}
				$was = CategoryCounts::countable_course( $old );
				$now = $old->is_active() && CourseVisibility::PUBLIC === $settings->visibility;
				if ( $was !== $now ) {
					$filing = $this->filing_locked( ObjectType::COURSE, $course_id );
					Services::category_counts()->apply( ObjectType::COURSE, $course_id, $filing, $was, $filing, $now );
				}
				Services::course_repo()->forget( array( $course_id ) );
				CourseCatalogue::forget_counts();
				if ( $old->visibility !== $settings->visibility ) {
					Services::visibility()->forget();
					Services::visibility()->bump();
				}
				if ( $old->sequential !== $sequential ) {
					Services::gate()->forget();
				}
				return Course::from_row(
					array_merge(
						$row,
						array(
							'visibility'         => $settings->visibility->value,
							'enrol_policy'       => $settings->enrol_policy->value,
							'completion_rule'    => $settings->completion_rule->value,
							'completion_percent' => $settings->completion_percent,
							'sequential'         => $sequential ? 1 : 0,
							'certificate_tpl_id' => $template,
						)
					)
				);
			}
		);
	}

	public static function type_of( \WP_Post $post ): ?ObjectType {
		return match ( $post->post_type ) {
			PostTypes::COURSE => ObjectType::COURSE,
			PostTypes::LESSON, PostTypes::QUIZ => ObjectType::UNIT,
			default => null,
		};
	}

	private function ensure( ObjectType $type, int $post_id ): int {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || self::type_of( $post ) !== $type || 'auto-draft' === $post->post_status || wp_is_post_revision( $post ) ) {
			return 0;
		}
		$provider = Providers::current();
		$lang     = Language::normalize( $provider->post_language( $post_id ) );
		return Transaction::run(
			function () use ( $type, $post, $provider, $lang ): int {
			$post_id = (int) $post->ID;
				$row     = Db::row( 'SELECT object_type, object_id, lang FROM %i WHERE post_id = %d FOR UPDATE', Db::table( 'object_posts' ), $post_id );
				if ( null !== $row ) {
					if ( (int) $row['object_type'] !== $type->value ) {
						return 0;
					}
					$object = (int) $row['object_id'];
					if ( '' !== $lang && $lang !== (string) $row['lang'] && $this->slot_free( $type, $object, $lang, $post_id ) ) {
						Db::query( 'UPDATE %i SET lang = %s WHERE post_id = %d', Db::table( 'object_posts' ), $lang, $post_id );
						$this->forget_memos( $type, array( $object ), array( $post_id ) );
					}
					return $object;
				}
				if ( 'trash' === $post->post_status ) {
					return 0;
				}
				if ( '' === $lang ) {
					if ( 'none' !== $provider->id() ) {
						return 0;
					}
					$lang = Language::site_language();
				}
				$sibling = $this->sibling_object( $type, $post_id, true );
				if ( $sibling > 0 && $this->slot_free( $type, $sibling, $lang, $post_id ) ) {
					$this->insert_map( $type, $sibling, $post_id, $lang, true );
					return $sibling;
				}
				$table    = self::table( $type );
				$existing = Db::value( 'SELECT id FROM %i WHERE home_post_id = %d FOR UPDATE', $table, $post_id );
				if ( null !== $existing ) {
					$object = (int) $existing;
				} else {
					$now   = Transaction::now();
					$state = self::state_of_status( (string) $post->post_status );
					if ( ObjectType::COURSE === $type ) {
						$visibility = CourseVisibility::PUBLIC->value;
						if ( $sibling > 0 ) {
							$copied     = Db::value( 'SELECT visibility FROM %i WHERE id = %d LOCK IN SHARE MODE', $table, $sibling );
							$visibility = null === $copied ? $visibility : (int) $copied;
						}
						Db::query( 'INSERT INTO %i (home_post_id, visibility, state, created_by, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %s)', $table, $post_id, $visibility, $state->value, (int) $post->post_author, $now, $now );
					} else {
						$unit_type = PostTypes::QUIZ === $post->post_type ? UnitType::QUIZ : UnitType::LESSON;
						Db::query( 'INSERT INTO %i (unit_type, home_post_id, state, created_at, updated_at) VALUES (%d, %d, %d, %s, %s)', $table, $unit_type->value, $post_id, $state->value, $now, $now );
					}
					$object                                        = Db::insert_id();
					self::$created[ $type->value . ':' . $object ] = true;
					if ( ObjectType::COURSE === $type ) {
						Services::course_staff()->seed_principal( $object, (int) $post->post_author );
					}
				}
				$this->insert_map( $type, $object, $post_id, $lang, false );
				return $object;
			}
		);
	}

	private function resolve( ObjectType $type, int $post_id ): int {
		$repo = ObjectType::COURSE === $type ? Services::course_repo() : Services::unit_repo();
		$id   = $repo->id_for_post( $post_id );
		if ( $id > 0 ) {
			return $id;
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || self::type_of( $post ) !== $type || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return 0;
		}
		if ( $this->sibling_object( $type, $post_id, false ) <= 0 ) {
			return 0;
		}
		$lang = Language::normalize( Providers::current()->post_language( $post_id ) );
		if ( '' === $lang ) {
			return 0;
		}
		return (int) Transaction::run(
			function () use ( $type, $post_id, $lang ): int {
			$row = Db::row( 'SELECT object_type, object_id FROM %i WHERE post_id = %d FOR UPDATE', Db::table( 'object_posts' ), $post_id );
				if ( null !== $row ) {
					return (int) $row['object_type'] === $type->value ? (int) $row['object_id'] : 0;
				}
				$sibling = $this->sibling_object( $type, $post_id, true );
				if ( $sibling <= 0 || ! $this->slot_free( $type, $sibling, $lang, $post_id ) ) {
					return 0;
				}
				$this->insert_map( $type, $sibling, $post_id, $lang, true );
				return $sibling;
			}
		);
	}

	public function set_archived( ObjectType $type, int $object_id, bool $archived ): bool {
		return (bool) Transaction::run(
			function () use ( $type, $object_id, $archived ): bool {
				Lock::shared( self::tree_lock( $type ) );
				$row = $this->object_row_locked( $type, $object_id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( $archived === ( null !== $row['archived_at'] ) ) {
					return false;
				}
				if ( $archived && ObjectState::TRASHED->value === (int) $row['state'] ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'trashed' ) );
				}
				if ( $archived ) {
					Db::query( 'UPDATE %i SET archived_at = %s, updated_at = %s WHERE id = %d', self::table( $type ), Transaction::now(), Transaction::now(), $object_id );
				} else {
					Db::query( 'UPDATE %i SET archived_at = NULL, updated_at = %s WHERE id = %d', self::table( $type ), Transaction::now(), $object_id );
				}
				$this->forget_memos( $type, array( $object_id ), array() );
				$this->sync_object( $type, $object_id );
				return true;
			}
		);
	}

	private function sync_object( ObjectType $type, int $object_id ): void {
		Transaction::run(
			function () use ( $type, $object_id ): void {
			Lock::shared( self::tree_lock( $type ) );
				$table = self::table( $type );
				$row   = $this->object_row_locked( $type, $object_id );
				if ( null === $row ) {
					return;
				}
				$maps     = Db::rows( 'SELECT post_id, lang FROM %i WHERE object_type = %d AND object_id = %d ORDER BY post_id FOR UPDATE', Db::table( 'object_posts' ), $type->value, $object_id );
				$statuses = array();
				$langs    = array();
				foreach ( $maps as $map ) {
					$status = get_post_status( (int) $map['post_id'] );
					if ( false !== $status ) {
						$statuses[ (int) $map['post_id'] ] = (string) $status;
						$langs[ (int) $map['post_id'] ]    = (string) $map['lang'];
					}
				}
				$live = array_filter( $statuses, static fn( string $s ): bool => 'trash' !== $s );
				if ( array() === $live ) {
					$state = ObjectState::TRASHED;
				} elseif ( null !== ( $row['archived_at'] ?? null ) ) {
					$state = ObjectState::ARCHIVED;
				} elseif ( in_array( 'publish', $live, true ) ) {
					$state = ObjectState::ACTIVE;
				} else {
					$state = ObjectState::DRAFT;
				}
				$home = (int) $row['home_post_id'];
				if ( ! isset( $live[ $home ] ) ) {
					$pool = array() !== $live ? $live : ( isset( $statuses[ $home ] ) ? array() : $statuses );
					if ( array() !== $pool ) {
						$home = self::preferred_home( $pool, $langs );
					}
				}
				$old_state     = ObjectState::tryFrom( (int) $row['state'] );
				$old_countable = CategoryCounts::countable_row( $type, $row );
				$new_countable = CategoryCounts::countable_row( $type, array_merge( $row, array( 'state' => $state->value ) ) );
				if ( array() === $maps ) {
					$this->remove_filings( $type, $object_id, $old_countable );
					\RoosterLMS\Persons\Impact::target_deleted( ObjectType::COURSE === $type ? \RoosterLMS\Persons\PersonTarget::COURSE : \RoosterLMS\Persons\PersonTarget::LESSON, $object_id );
					\RoosterLMS\CourseInfo\Cleanup::content_deleted( ObjectType::COURSE === $type, $object_id );
					$old_countable = false;
					$new_countable = false;
				}
				if ( $old_state === $state && (int) $row['home_post_id'] === $home ) {
					return;
				}
				Db::query( 'UPDATE %i SET state = %d, home_post_id = %d, updated_at = %s WHERE id = %d', $table, $state->value, $home, Transaction::now(), $object_id );
				if ( $old_countable !== $new_countable ) {
					$filing = $this->filing_locked( $type, $object_id );
					Services::category_counts()->apply( $type, $object_id, $filing, $old_countable, $filing, $new_countable );
				}
				$this->forget_memos( $type, array( $object_id ), array() );
				if ( ObjectType::COURSE === $type && $old_state !== $state ) {
					$old_value = null === $old_state ? 0 : $old_state->value;
					$new_value = $state->value;
					Transaction::after_commit(
						static function () use ( $object_id, $old_value, $new_value ): void {
							do_action( 'rooster_lms_course_state_changed', $object_id, $old_value, $new_value );
						}
					);
				}
				if ( ObjectType::UNIT === $type && $old_state !== $state ) {
					foreach ( Services::curriculum_repo()->course_ids_for_units( array( $object_id ) ) as $course_id ) {
						Services::progress()->schedule_recompute( $course_id );
					}
				}
			}
		);
	}

	private static function preferred_home( array $statuses, array $langs ): int {
		$default = Providers::current()->default_language();
		$ids     = array_keys( $statuses );
		usort(
			$ids,
			static fn( int $a, int $b ): int => array( 'publish' === $statuses[ $a ] ? 0 : 1, ( $langs[ $a ] ?? '' ) === $default ? 0 : 1, $a )
				<=> array( 'publish' === $statuses[ $b ] ? 0 : 1, ( $langs[ $b ] ?? '' ) === $default ? 0 : 1, $b )
		);
		return (int) $ids[0];
	}

	private function sibling_object( ObjectType $type, int $post_id, bool $lock, int $except = 0 ): int {
		$others = array_values( array_diff( array_map( 'intval', Providers::current()->post_translations( $post_id ) ), array( $post_id ) ) );
		$others = CourseRepository::ids( $others );
		if ( array() === $others ) {
			return 0;
		}
		global $wpdb;
		$ids = Db::col( SqlPart::of( 'SELECT object_id FROM %i WHERE object_type = %d AND post_id IN (' . implode( ',', array_fill( 0, count( $others ), '%d' ) ) . ') AND object_id <> %d ORDER BY object_id', array_merge( array( Db::table( 'object_posts' ), $type->value ), $others, array( $except ) ) )->add( ( $lock ? ' FOR UPDATE' : '' ) ) );
		return array() === $ids ? 0 : (int) $ids[0];
	}

	private function slot_free( ObjectType $type, int $object_id, string $lang, int $post_id ): bool {
		$holder = Db::value( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d AND lang = %s FOR UPDATE', Db::table( 'object_posts' ), $type->value, $object_id, $lang );
		return null === $holder || (int) $holder === $post_id;
	}

	private static function delete_question_rows( int $unit_id ): void {
		$ids = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE unit_id = %d FOR UPDATE', Db::table( 'questions' ), $unit_id ) );
		if ( array() === $ids ) {
			return;
		}
		$versions = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE question_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') FOR UPDATE', array_merge( array( Db::table( 'question_versions' ) ), $ids ) ) );
		Db::query( 'DELETE FROM %i WHERE unit_id = %d', Db::table( 'questions' ), $unit_id );
		Db::query( 'DELETE FROM %i WHERE question_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'question_versions' ) ), $ids ) );
		if ( array() !== $versions ) {
			Db::query( 'DELETE FROM %i WHERE version_id IN (' . implode( ',', array_fill( 0, count( $versions ), '%d' ) ) . ')', array_merge( array( Db::table( 'question_snapshots' ) ), $versions ) );
		}
		Db::query( 'DELETE FROM %i WHERE question_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'question_options' ) ), $ids ) );
		\RoosterLMS\Domain\Uses::questions_deleted( $ids );
		Services::quiz_repo()->forget( $unit_id );
	}

	private function has_content( ObjectType $type, int $object_id ): bool {
		if ( ObjectType::UNIT === $type ) {
			return null !== Db::value( 'SELECT 1 FROM %i WHERE unit_id = %d LIMIT 1', Db::table( 'items' ), $object_id );
		}
		$checks = array(
			array( 'items', 'course_id' ),
			array( 'sections', 'course_id' ),
			array( 'grants', 'course_id' ),
			array( 'enrolments', 'course_id' ),
			array( 'org_catalogue', 'course_id' ),
			array( 'course_stats', 'course_id' ),
			array( 'org_course_stats', 'course_id' ),
		);
		foreach ( $checks as $check ) {
			if ( null !== Db::value( 'SELECT 1 FROM %i WHERE %i = %d LIMIT 1', Db::table( $check[0] ), $check[1], $object_id ) ) {
				return true;
			}
		}
		return false;
	}

	private function insert_map( ObjectType $type, int $object_id, int $post_id, string $lang, bool $joined ): void {
		Db::query( 'INSERT INTO %i (post_id, object_type, object_id, lang) VALUES (%d, %d, %d, %s)', Db::table( 'object_posts' ), $post_id, $type->value, $object_id, $lang );
		$this->forget_memos( $type, array( $object_id ), array( $post_id ) );
		$this->file_after_commit( $type, $post_id, $joined );
	}

	private function file_after_commit( ObjectType $type, int $post_id, bool $joined ): void {
		Transaction::after_commit(
			static function () use ( $type, $post_id, $joined ): void {
				CategorySync::guard(
					static fn() => Services::categories()->sync_post_filings( $post_id, $joined ),
					CategoryTaxonomy::for_object_type( $type )->taxonomy()
				);
			}
		);
	}

	private function remove_filings( ObjectType $type, int $object_id, bool $countable ): void {
		$filing = $this->filing_locked( $type, $object_id );
		if ( array() !== $filing ) {
			Services::categories()->apply_filing_change( $type, $object_id, $filing, array(), $countable, Actor::system() );
		}
	}

	private function filing_locked( ObjectType $type, int $object_id ): array {
		return array_map( 'intval', Db::col( 'SELECT category_id FROM %i WHERE object_type = %d AND object_id = %d ORDER BY category_id FOR UPDATE', Db::table( 'category_objects' ), $type->value, $object_id ) );
	}

	private function object_row_locked( ObjectType $type, int $object_id ): ?array {
		return ObjectType::COURSE === $type
			? Db::row( 'SELECT id, home_post_id, state, visibility, archived_at FROM %i WHERE id = %d FOR UPDATE', Db::table( 'courses' ), $object_id )
			: Db::row( 'SELECT id, home_post_id, state, archived_at FROM %i WHERE id = %d FOR UPDATE', Db::table( 'units' ), $object_id );
	}

	private static function tree_lock( ObjectType $type ): string {
		return CategoryTaxonomy::for_object_type( $type )->lock_name();
	}

	private function mapping( int $post_id ): ?array {
		$row = Db::row( 'SELECT object_type, object_id FROM %i WHERE post_id = %d', Db::table( 'object_posts' ), $post_id );
		if ( null === $row ) {
			return null;
		}
		$type = ObjectType::tryFrom( (int) $row['object_type'] );
		return null === $type ? null : array( $type, (int) $row['object_id'] );
	}

	private function forget_memos( ObjectType $type, array $object_ids, array $post_ids ): void {
		if ( ObjectType::COURSE === $type ) {
			Services::course_repo()->forget( $object_ids, $post_ids );
			CourseCatalogue::forget_counts();
		} else {
			Services::unit_repo()->forget( $object_ids, $post_ids );
		}
		Services::curriculum_repo()->forget();
		Services::posts()->forget();
		Services::gate()->forget();
		Services::visibility()->forget();
		Services::visibility()->bump();
	}

	private static function table( ObjectType $type ): string {
		return ObjectType::COURSE === $type ? Db::table( 'courses' ) : Db::table( 'units' );
	}

	private static function state_of_status( string $status ): ObjectState {
		return match ( $status ) {
			'publish' => ObjectState::ACTIVE,
			'trash' => ObjectState::TRASHED,
			default => ObjectState::DRAFT,
		};
	}
}
