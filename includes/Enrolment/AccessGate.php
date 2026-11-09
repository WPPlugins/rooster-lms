<?php

namespace RoosterLMS\Enrolment;

use RoosterLMS\Content\Course;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\Item;
use RoosterLMS\Content\ItemState;
use RoosterLMS\Content\Outline;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnlockRule;
use RoosterLMS\Core\Clock;
use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Services;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\Domain\Users;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class AccessGate {

	private array $memo = array();

	private array $scopes = array();

	private array $launch = array();

	public function can_view_course( int $user_id, int $course_id ): AccessDecision {
		return $this->memo(
			'course',
			$user_id,
			$course_id,
			function () use ( $user_id, $course_id ): AccessDecision {
				$course = Services::course_repo()->get( $course_id );
				$base   = $this->course_rule( $user_id, $course );
				if ( null !== $base ) {
					return $base;
				}
				if ( CourseVisibility::ORG_ONLY !== $course->visibility ) {
					return AccessDecision::allow();
				}
				if ( $this->active_enrolment( $user_id, $course_id ) ) {
					return AccessDecision::allow();
				}
				foreach ( Services::member_repo()->catalogue_org_ids( $user_id ) as $org_id ) {
					if ( Services::catalogue_repo()->contains( $org_id, array( $course_id ) )[ $course_id ] ?? false ) {
						return AccessDecision::allow();
					}
				}
				if ( $this->staff( $user_id, $course->home_post_id ) ) {
					return AccessDecision::allow( AccessReason::STAFF );
				}
				$scope = $this->staff_access( $user_id, $course_id );
				if ( null !== $scope ) {
					return AccessDecision::allow( $scope );
				}
				return AccessDecision::deny( $user_id > 0 ? AccessReason::NOT_VISIBLE : AccessReason::NOT_LOGGED_IN );
			}
		);
	}

	public function can_enrol( int $user_id, int $course_id ): AccessDecision {
		return $this->memo(
			'enrol',
			$user_id,
			$course_id,
			function () use ( $user_id, $course_id ): AccessDecision {
				if ( $user_id <= 0 ) {
					return AccessDecision::deny( AccessReason::NOT_LOGGED_IN );
				}
				$view = $this->can_view_course( $user_id, $course_id );
				if ( ! $view->allowed ) {
					return $view;
				}
				$course = Services::course_repo()->get( $course_id );
				if ( null === $course || ! $course->is_active() ) {
					return AccessDecision::deny( AccessReason::COURSE_NOT_ACTIVE );
				}
				if ( $this->active_enrolment( $user_id, $course_id ) ) {
					return AccessDecision::deny( AccessReason::ALREADY_ENROLLED );
				}
				if ( array() !== $this->missing_prerequisites( $user_id, $course_id ) ) {
					return AccessDecision::deny( AccessReason::LOCKED_PREREQUISITE );
				}
				if ( CourseVisibility::ORG_ONLY === $course->visibility || EnrolPolicy::OPEN !== $course->enrol_policy ) {
					return AccessDecision::deny( AccessReason::NOT_OPEN );
				}
				if ( ! \RoosterLMS\CourseInfo\ComingSoon::enrolment_open( $course, Clock::now() ) ) {
					return AccessDecision::deny( AccessReason::NOT_OPEN );
				}
				return AccessDecision::allow();
			}
		);
	}

	public function can_open_item( int $user_id, int $item_id ): AccessDecision {
		return $this->memo(
			'item',
			$user_id,
			$item_id,
			function () use ( $user_id, $item_id ): AccessDecision {
				$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
				if ( null === $item ) {
					return AccessDecision::deny( AccessReason::ITEM_NOT_FOUND );
				}
				return $this->item_rule( $user_id, $item );
			}
		);
	}

	public function can_open_unit( int $user_id, int $unit_id ): AccessDecision {
		return $this->memo(
			'unit',
			$user_id,
			$unit_id,
			function () use ( $user_id, $unit_id ): AccessDecision {
				$unit = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
				if ( null === $unit ) {
					return AccessDecision::deny( AccessReason::ITEM_NOT_FOUND );
				}
				$staff = $this->staff( $user_id, (int) $unit->home_post_id );
				if ( ! $unit->is_active() ) {
					return $staff ? AccessDecision::allow( AccessReason::STAFF ) : AccessDecision::deny( AccessReason::ITEM_REMOVED );
				}
				$placements = Services::curriculum_repo()->placements_for_units( array( $unit_id ) )[ $unit_id ] ?? array();
				$best       = null;
				foreach ( $placements as $item ) {
					$decision = $this->can_open_item( $user_id, $item->id );
					if ( null === $best || self::rank( $decision ) > self::rank( $best ) ) {
						$best = $decision;
					}
				}
				if ( null === $best ) {
					return $staff ? AccessDecision::allow( AccessReason::STAFF ) : AccessDecision::deny( AccessReason::ITEM_NOT_FOUND );
				}
				if ( ! $best->allowed && $staff ) {
					return AccessDecision::allow( AccessReason::STAFF );
				}
				return $best;
			}
		);
	}

	public function can_open_post( int $user_id, int $post_id ): AccessDecision {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, array( PostTypes::LESSON, PostTypes::QUIZ ), true ) ) {
			return AccessDecision::allow();
		}
		if ( $this->staff( $user_id, $post_id ) ) {
			return $this->filter( AccessDecision::allow( AccessReason::STAFF ), 'unit', $user_id, $post_id );
		}
		$unit_id = Services::unit_repo()->id_for_post( $post_id );
		if ( $unit_id <= 0 ) {
			return $this->filter( AccessDecision::deny( AccessReason::ITEM_NOT_FOUND ), 'unit', $user_id, $post_id );
		}
		return $this->can_open_unit( $user_id, $unit_id );
	}

	public function can_complete_item( int $user_id, int $item_id ): AccessDecision {
		return $this->memo(
			'complete',
			$user_id,
			$item_id,
			function () use ( $user_id, $item_id ): AccessDecision {
				$open = $this->can_open_item( $user_id, $item_id );
				if ( ! $open->allowed ) {
					return $open;
				}
				if ( AccessReason::PREVIEW === $open->reason && null !== $open->lock ) {
					return AccessDecision::deny( $open->lock );
				}
				if ( $user_id <= 0 ) {
					return AccessDecision::deny( AccessReason::NOT_LOGGED_IN );
				}
				$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
				if ( null === $item || ! $this->active_enrolment( $user_id, $item->course_id ) ) {
					return AccessDecision::deny( AccessReason::NOT_ENROLLED );
				}
				if ( in_array( $item->id, Services::programme_gate()->hidden_items( $user_id, $item->course_id ), true ) && null === $this->staff_access( $user_id, $item->course_id ) ) {
					return AccessDecision::deny( AccessReason::NOT_IN_PROGRAMME );
				}
				if ( in_array( $item->id, Services::grant_scope()->hidden_items( $user_id, $item->course_id ), true ) && null === $this->staff_access( $user_id, $item->course_id ) ) {
					return AccessDecision::deny( AccessReason::NOT_IN_SCOPE );
				}
				if ( $this->offering_closed( $user_id, $item->course_id ) ) {
					return AccessDecision::deny( AccessReason::OFFERING_CLOSED );
				}
				if ( Services::course_repo()->get( $item->course_id )?->is_archived() ) {
					return AccessDecision::deny( AccessReason::COURSE_ARCHIVED );
				}
				$unit = Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null;
				if ( null !== $unit && \RoosterLMS\Activities\Completion::content_controlled( $unit ) ) {
					return AccessDecision::deny( AccessReason::CONTENT_CONTROLLED );
				}
				return AccessDecision::allow();
			}
		);
	}

	public function can_complete_earlier( int $user_id, int $item_id, ?string $done_at ): AccessDecision {
		$decision = $this->can_complete_item( $user_id, $item_id );
		if ( $decision->allowed || ! self::read_only_reason( $decision->reason ) ) {
			return $decision;
		}
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item ) {
			return $decision;
		}
		if ( null !== $done_at ) {
			$closed_at = AccessReason::COURSE_ARCHIVED === $decision->reason
				? Services::course_repo()->get( $item->course_id )?->archived_at
				: ( $this->offering_of( $user_id, $item->course_id )['closed_at'] ?? null );
			if ( null === $closed_at || strcmp( $done_at, (string) $closed_at ) > 0 ) {
				return $decision;
			}
		}
		$unit = Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null;
		return null !== $unit && \RoosterLMS\Activities\Completion::content_controlled( $unit ) ? AccessDecision::deny( AccessReason::CONTENT_CONTROLLED ) : AccessDecision::allow();
	}

	public function can_complete_by_staff( int $user_id, int $item_id ): AccessDecision {
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item ) {
			return AccessDecision::deny( AccessReason::ITEM_NOT_FOUND );
		}
		if ( $user_id <= 0 || ! $this->active_enrolment( $user_id, $item->course_id ) ) {
			return AccessDecision::deny( AccessReason::NOT_ENROLLED );
		}
		if ( in_array( $item->id, Services::programme_gate()->hidden_items( $user_id, $item->course_id ), true ) ) {
			return AccessDecision::deny( AccessReason::NOT_IN_PROGRAMME );
		}
		if ( in_array( $item->id, Services::grant_scope()->hidden_items( $user_id, $item->course_id ), true ) ) {
			return AccessDecision::deny( AccessReason::NOT_IN_SCOPE );
		}
		return AccessDecision::allow();
	}

	public function open_items( int $user_id, Outline $outline ): array {
		$out = array();
		foreach ( $outline->items as $item ) {
			$out[ $item->id ] = $this->can_open_item( $user_id, $item->id );
		}
		return $out;
	}

	public function prime_posts( int $user_id, array $post_ids ): void {
		$unit_ids = array_values( Services::unit_repo()->ids_for_posts( $post_ids ) );
		if ( array() === $unit_ids ) {
			return;
		}
		Services::unit_repo()->get_many( $unit_ids );
		$courses = array();
		foreach ( Services::curriculum_repo()->placements_for_units( $unit_ids ) as $items ) {
			foreach ( $items as $item ) {
				$courses[] = $item->course_id;
			}
		}
		$courses = array_values( array_unique( $courses ) );
		if ( array() !== $courses ) {
			Services::course_repo()->get_many( $courses );
			Services::enrolment_repo()->for_user( $user_id, $courses );
			Services::programme_gate()->hidden_items_many( $user_id, $courses );
			Services::grant_scope()->prime( $user_id, $courses );
		}
	}

	public function staff_access( int $user_id, int $course_id ): ?AccessReason {
		if ( $user_id <= 0 || $course_id <= 0 ) {
			return null;
		}
		$key = $user_id . ':' . $course_id;
		if ( ! array_key_exists( $key, $this->scopes ) ) {
			$this->scopes[ $key ] = $this->scope_of( $user_id, $course_id );
		}
		return $this->scopes[ $key ];
	}

	public function launch_locked( int $user_id, int $course_id ): bool {
		$key = $user_id . ':' . $course_id;
		if ( ! array_key_exists( $key, $this->launch ) ) {
			$course               = Services::course_repo()->get( $course_id );
			$this->launch[ $key ] = null !== $course && $course->is_coming_soon( Clock::now() )
				&& ! ( $user_id > 0 && ( AccessReason::STAFF === $this->staff_access( $user_id, $course_id ) || $this->staff( $user_id, $course->home_post_id ) || null !== Services::course_staff()->role_of( $user_id, $course_id ) ) );
		}
		return $this->launch[ $key ];
	}

	private function scope_of( int $user_id, int $course_id ): ?AccessReason {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			return null;
		}
		$reason = null;
		if ( true === Settings::get( 'staff_course_access' )
			&& ( Users::can( $user_id, 'manage_options' ) || Users::can( $user_id, 'rooster_lms_manage_orgs' ) || $this->staff( $user_id, $course->home_post_id ) ) ) {
			$reason = AccessReason::STAFF;
		} elseif ( true === Settings::get( 'manager_course_access' ) && $course->is_active() && $this->directs( $user_id, $course_id ) ) {
			$reason = AccessReason::MANAGER;
		}
		$value = null === $reason ? '' : $reason->value;
		$filtered = apply_filters( 'rooster_lms_staff_access', $value, $user_id, $course_id );
		if ( $filtered === $value ) {
			return $reason;
		}
		return match ( $filtered ) {
			AccessReason::STAFF->value => AccessReason::STAFF,
			AccessReason::MANAGER->value => AccessReason::MANAGER,
			default => null,
		};
	}

	private function directs( int $user_id, int $course_id ): bool {
		$manages = false;
		foreach ( Services::member_repo()->current_for_users( array( $user_id ) )[ $user_id ] ?? array() as $membership ) {
			$manages = $manages || $membership->has( MemberRole::MANAGER );
		}
		if ( ! $manages ) {
			return false;
		}
		foreach ( OrgScope::for_user( $user_id )->org_ids( MemberRole::MANAGER->value ) as $org_id ) {
			if ( Services::catalogue_repo()->contains( $org_id, array( $course_id ) )[ $course_id ] ?? false ) {
				return true;
			}
		}
		return false;
	}

	public static function read_only_reason( ?AccessReason $reason ): bool {
		return AccessReason::OFFERING_CLOSED === $reason || AccessReason::COURSE_ARCHIVED === $reason;
	}

	public function read_only( int $user_id, int $course_id ): ?AccessReason {
		if ( $this->offering_closed( $user_id, $course_id ) ) {
			return AccessReason::OFFERING_CLOSED;
		}
		return $course_id > 0 && Services::course_repo()->get( $course_id )?->is_archived() ? AccessReason::COURSE_ARCHIVED : null;
	}

	public function offering_closed( int $user_id, int $course_id ): bool {
		$state = $this->offering_of( $user_id, $course_id );
		return null !== $state && \RoosterLMS\Orgs\OfferingEnrolment::ACTIVE === $state['status'] && \RoosterLMS\Orgs\Offering::OPEN !== $state['state'];
	}

	public function offering_of( int $user_id, int $course_id ): ?array {
		if ( $user_id <= 0 || $course_id <= 0 || ! \RoosterLMS\Orgs\OfferingService::used() ) {
			return null;
		}
		return Services::offering_repo()->states_for( $user_id, array( $course_id ) )[ $course_id ] ?? null;
	}

	public function forget(): void {
		$this->memo   = array();
		$this->scopes = array();
		$this->launch = array();
		Services::offering_repo()->forget_states();
		Services::prerequisite_paths()->forget();
		Services::policy_resolver()->forget();
	}

	public function previous_item( int $user_id, Item $item ): ?int {
		return $this->previous_required( $item->course_id, $item->id, Services::programme_gate()->hidden_items( $user_id, $item->course_id ) );
	}

	public function missing_prerequisites( int $user_id, int $course_id ): array {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course || $course->prereq_count <= 0 ) {
			return array();
		}
		$status = Services::prerequisite_repo()->status_many( $user_id, array( $course_id ) )[ $course_id ] ?? null;
		return null === $status || $status->met ? array() : $status->missing;
	}

	private function item_rule( int $user_id, Item $item ): AccessDecision {
		$course = Services::course_repo()->get( $item->course_id );
		if ( null === $course ) {
			return AccessDecision::deny( AccessReason::ITEM_NOT_FOUND );
		}
		$base = $this->course_rule( $user_id, $course );
		if ( null !== $base ) {
			return $base;
		}
		if ( $this->launch_locked( $user_id, $course->id ) ) {
			return AccessDecision::deny( AccessReason::NOT_LAUNCHED );
		}
		$unit = Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null;
		if ( ItemState::ACTIVE !== $item->state || null === $unit || ! $unit->is_active() ) {
			return null !== $unit && $this->staff( $user_id, (int) $unit->home_post_id )
				? AccessDecision::allow( AccessReason::STAFF )
				: AccessDecision::deny( AccessReason::ITEM_REMOVED );
		}
		$enrolment = $user_id > 0 ? ( Services::enrolment_repo()->for_user( $user_id, array( $item->course_id ) )[ $item->course_id ] ?? null ) : null;
		if ( null !== $enrolment && $enrolment->is_active() ) {
			if ( in_array( $item->id, Services::grant_scope()->hidden_items( $user_id, $item->course_id ), true ) ) {
				if ( null !== $this->staff_access( $user_id, $item->course_id ) ) {
					return AccessDecision::allow();
				}
				if ( $item->is_preview ) {
					return AccessDecision::allow( AccessReason::PREVIEW );
				}
				return $this->staff( $user_id, $course->home_post_id )
					? AccessDecision::allow( AccessReason::STAFF )
					: AccessDecision::deny( AccessReason::NOT_IN_SCOPE );
			}
			$hidden = Services::programme_gate()->hidden_items( $user_id, $item->course_id );
			if ( ! in_array( $item->id, $hidden, true ) ) {
				return $this->lock_rule( $user_id, $course, $item, $enrolment, $hidden );
			}
			if ( null !== $this->staff_access( $user_id, $item->course_id ) ) {
				return AccessDecision::allow();
			}
			if ( $item->is_preview ) {
				return AccessDecision::allow( AccessReason::PREVIEW );
			}
			return $this->staff( $user_id, $course->home_post_id )
				? AccessDecision::allow( AccessReason::STAFF )
				: AccessDecision::deny( AccessReason::NOT_IN_PROGRAMME );
		}
		$scope = $this->staff_access( $user_id, $item->course_id );
		if ( null !== $scope ) {
			return AccessDecision::allow( $scope );
		}
		if ( $item->is_preview && ( $user_id > 0 || Settings::get( 'guest_preview' ) ) && $this->can_view_course( $user_id, $item->course_id )->allowed ) {
			return AccessDecision::allow( AccessReason::PREVIEW );
		}
		if ( null !== $enrolment && EnrolmentStatus::ENDED === $enrolment->status ) {
			return AccessDecision::deny( AccessReason::ENROLMENT_ENDED );
		}
		if ( null !== $enrolment && ( EnrolmentStatus::EXPIRED === $enrolment->status || EnrolmentStatus::ACTIVE === $enrolment->status ) ) {
			return AccessDecision::deny( AccessReason::ENROLMENT_EXPIRED );
		}
		if ( $this->staff( $user_id, $course->home_post_id ) ) {
			return AccessDecision::allow( AccessReason::STAFF );
		}
		return AccessDecision::deny( $user_id > 0 ? AccessReason::NOT_ENROLLED : AccessReason::NOT_LOGGED_IN );
	}

	private function lock_rule( int $user_id, Course $course, Item $item, Enrolment $enrolment, array $hidden ): AccessDecision {
		$lock = null;
		if ( array() !== $this->missing_prerequisites( $user_id, $course->id ) ) {
			$own = Services::progress_repo()->for_user( $user_id, array( $course->id ) )[ $course->id ] ?? null;
			if ( null === $own || ProgressStatus::COMPLETED !== $own->status ) {
				$lock = AccessReason::LOCKED_PREREQUISITE;
			}
		}
		$rule = $item->rules->unlock;
		if ( null === $lock && ( $course->sequential || UnlockRule::NONE !== $rule ) ) {
			$statuses = Services::progress_repo()->item_statuses( $user_id, $course->id, $enrolment->cycle );
			if ( ProgressStatus::COMPLETED === ( $statuses[ $item->id ] ?? null ) ) {
				return AccessDecision::allow();
			}
			if ( $course->sequential || UnlockRule::AFTER_PREVIOUS === $rule ) {
				$previous = $this->previous_required( $course->id, $item->id, $hidden );
				if ( null !== $previous && ProgressStatus::COMPLETED !== ( $statuses[ $previous ] ?? null ) && ! $this->may_pass_awaiting( $user_id, $course->id, $enrolment->cycle, $previous ) ) {
					$lock = AccessReason::LOCKED_SEQUENCE;
				}
			}
			if ( null === $lock && UnlockRule::DAYS_AFTER_ENROLMENT === $rule ) {
				$opens = $item->rules->opens_at( $enrolment->enrolled_at );
				if ( null !== $opens && $opens > Clock::now() ) {
					$lock = AccessReason::LOCKED_DATE;
				}
			}
			if ( null === $lock && UnlockRule::ON_DATE === $rule && null !== $item->rules->at && $item->rules->at > Clock::now() ) {
				$lock = AccessReason::LOCKED_DATE;
			}
		}
		if ( null === $lock ) {
			return AccessDecision::allow();
		}
		if ( null !== $this->staff_access( $user_id, $course->id ) ) {
			return AccessDecision::allow();
		}
		if ( $item->is_preview ) {
			return new AccessDecision( true, AccessReason::PREVIEW, $lock );
		}
		return $this->staff( $user_id, $course->home_post_id ) ? AccessDecision::allow( AccessReason::STAFF ) : AccessDecision::deny( $lock );
	}

	private function may_pass_awaiting( int $user_id, int $course_id, int $cycle, int $item_id ): bool {
		$flags = Services::progress_repo()->item_flags( $user_id, $course_id, $cycle )[ $item_id ] ?? 0;
		$both  = \RoosterLMS\Progress\ProgressRepository::AWAITING_RESULTS | \RoosterLMS\Progress\ProgressRepository::MAY_CONTINUE;
		return ( $flags & $both ) === $both;
	}

	private function previous_required( int $course_id, int $item_id, array $hidden ): ?int {
		$previous = null;
		foreach ( Services::curriculum_repo()->outline( $course_id )->items as $candidate ) {
			if ( $candidate->id === $item_id ) {
				return $previous;
			}
			if ( $candidate->is_required && ! in_array( $candidate->id, $hidden, true ) ) {
				$previous = $candidate->id;
			}
		}
		return $previous;
	}

	private function course_rule( int $user_id, ?Course $course ): ?AccessDecision {
		if ( null === $course ) {
			return AccessDecision::deny( AccessReason::COURSE_NOT_FOUND );
		}
		if ( ! $course->is_active() ) {
			if ( $course->is_archived() && $user_id > 0 && null !== ( Services::enrolment_repo()->for_user( $user_id, array( $course->id ) )[ $course->id ] ?? null ) ) {
				return null;
			}
			return $this->staff( $user_id, $course->home_post_id )
				? AccessDecision::allow( AccessReason::STAFF )
				: AccessDecision::deny( AccessReason::COURSE_NOT_ACTIVE );
		}
		return null;
	}

	private function active_enrolment( int $user_id, int $course_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$e = Services::enrolment_repo()->for_user( $user_id, array( $course_id ) )[ $course_id ] ?? null;
		return null !== $e && $e->is_active();
	}

	private function staff( int $user_id, int $post_id ): bool {
		return $user_id > 0 && $post_id > 0 && Users::can( $user_id, 'edit_post', $post_id );
	}

	private static function rank( AccessDecision $d ): int {
		if ( ! $d->allowed ) {
			return 0;
		}
		return match ( $d->reason ) {
			AccessReason::OK => 3,
			AccessReason::PREVIEW => 2,
			default => 1,
		};
	}

	private function memo( string $kind, int $user_id, int $object_id, callable $decide ): AccessDecision {
		$key = $kind . ':' . $user_id . ':' . $object_id;
		if ( ! isset( $this->memo[ $key ] ) ) {
			$this->memo[ $key ] = $this->filter( $decide(), $kind, $user_id, $object_id );
		}
		return $this->memo[ $key ];
	}

	private function filter( AccessDecision $decision, string $kind, int $user_id, int $object_id ): AccessDecision {
		$filtered = apply_filters( 'rooster_lms_access_decision', $decision, $kind, $user_id, $object_id );
		return $filtered instanceof AccessDecision ? $filtered : $decision;
	}
}
