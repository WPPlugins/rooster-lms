<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\AttemptOutcome;
use RoosterLMS\Assessment\GradingRow;
use RoosterLMS\Assessment\RegradeRow;
use RoosterLMS\Categories\CategoryNode;
use RoosterLMS\Certificates\Certificate;
use RoosterLMS\Certificates\CertificateCode;
use RoosterLMS\Content\CatalogueFacet;
use RoosterLMS\Content\CatalogueRow;
use RoosterLMS\Core\Clock;
use RoosterLMS\Enrolment\Enrolment;
use RoosterLMS\Enrolment\Grant;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Orgs\AccessTemplate;
use RoosterLMS\Orgs\Audience;
use RoosterLMS\Orgs\JobRole;
use RoosterLMS\Orgs\Location;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\MemberRow;
use RoosterLMS\Orgs\Membership;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\StaffStatus;
use RoosterLMS\Progress\ProgressSnapshot;
use RoosterLMS\Progress\ScopedView;
use RoosterLMS\Reports\MyCoursesRow;
use RoosterLMS\Reports\ReportCounts;
use RoosterLMS\Reports\ReportRow;

defined( 'ABSPATH' ) || exit;

final class Presenter {

	public static function progress( ProgressSnapshot $progress, ?ScopedView $scope = null ): array {
		return $progress->with_scope( $scope );
	}

	public static function category( CategoryNode $node, ?array $image, ?array $counts = null, ?array $edit = null ): array {
		$category = $node->category;
		$out      = array(
			'id'           => $category->id,
			'parent_id'    => $category->parent_id,
			'position'     => $category->position,
			'depth'        => $category->depth,
			'taxonomy'     => $category->taxonomy->slug(),
			'name'         => $node->name,
			'slug'         => $node->slug,
			'url'          => $node->url,
			'description'  => '' === trim( $node->description ) ? '' : wp_kses_post( wpautop( $node->description ) ),
			'image'        => $image,
			'icon'         => $category->icon,
			'color'        => $category->color,
			'course_order' => $category->course_order->slug(),
		);
		if ( null !== $counts ) {
			$out['counts'] = array(
				'direct'  => (int) $counts['direct'],
				'subtree' => (int) $counts['subtree'],
			);
		}
		if ( null !== $edit ) {
			$out['terms']    = (object) $edit['terms'];
			$out['edit_url'] = $edit['edit_url'];
		}
		return $out;
	}

	public static function image( ?int $attachment_id ): ?array {
		if ( null === $attachment_id || $attachment_id <= 0 ) {
			return null;
		}
		$src = wp_get_attachment_image_src( $attachment_id, 'medium' );
		if ( ! is_array( $src ) || ! is_string( $src[0] ?? null ) || '' === $src[0] ) {
			return null;
		}
		return array(
			'id'     => $attachment_id,
			'url'    => $src[0],
			'width'  => (int) ( $src[1] ?? 0 ),
			'height' => (int) ( $src[2] ?? 0 ),
		);
	}

	public static function facet( CatalogueFacet $facet ): array {
		return array(
			'category_id' => $facet->category_id,
			'name'        => $facet->name,
			'url'         => $facet->url,
			'count'       => $facet->count,
		);
	}

	public static function catalogue_row( CatalogueRow $row, ?ProgressSnapshot $progress, ?ScopedView $scope = null ): array {
		$thumbnail = null;
		if ( null !== $row->thumbnail_id ) {
			$url       = wp_get_attachment_image_url( $row->thumbnail_id, 'medium' );
			$thumbnail = is_string( $url ) && '' !== $url ? array(
				'id'  => $row->thumbnail_id,
				'url' => $url,
			) : null;
		}
		$out = array(
			'course_id' => $row->course_id,
			'title'     => $row->title,
			'url'       => $row->url,
			'excerpt'   => $row->excerpt,
			'thumbnail' => $thumbnail,
		);
		if ( null !== $row->learners ) {
			$out['learners'] = (int) $row->learners;
		}
		$out['enrolment'] = null === $row->enrolment_status ? null : array( 'status' => $row->enrolment_status->slug() );
		$out['progress']  = null === $row->enrolment_status || null === $progress ? null : self::progress( $progress, $scope );
		$out['archived']  = $row->archived;
		return $out;
	}

	public static function enrolment( ?Enrolment $enrolment ): ?array {
		if ( null === $enrolment ) {
			return null;
		}
		return array(
			'status'      => $enrolment->status->slug(),
			'enrolled_at' => $enrolment->enrolled_at,
		);
	}

	public static function org( Org $org, int $roles ): array {
		$shown = \RoosterLMS\Orgs\ApparentRoot::org_label( $org->id );
		return array(
			'id'     => $org->id,
			'slug'   => null === $shown ? $org->slug : \RoosterLMS\Orgs\ApparentRoot::slug(),
			'name'   => $shown ?? $org->name,
			'status' => $org->status->slug(),
			'roles'  => MemberRole::slugs( $roles ),
		);
	}

	public static function org_record( Org $org, int $roles, array $names, string $lang, ?int $members ): array {
		$hidden = \RoosterLMS\Orgs\ApparentRoot::hides();
		$shown  = \RoosterLMS\Orgs\ApparentRoot::org_label( $org->id, $lang );
		$out    = self::org( $org, $roles ) + array(
			'external_id' => $org->external_id,
			'parent_id'   => $hidden && in_array( $org->parent_id, \RoosterLMS\Orgs\ApparentRoot::orgs_above(), true ) ? 0 : $org->parent_id,
			'lang'        => $org->lang,
			'label'       => $shown ?? Translations::label( $org->name, $names, $lang ),
			'names'       => null === $shown ? (object) $names : (object) array(),
		);
		if ( null !== $members ) {
			$out['members'] = $members;
		}
		return $out + array(
			'created_at'  => $org->created_at,
			'updated_at'  => $org->updated_at,
			'archived_at' => $org->archived_at,
		);
	}

	public static function member_row( MemberRow $row ): array {
		return self::member( $row->membership, $row->display_name, $row->email, $row->staff_status );
	}

	public static function member( Membership $membership, string $display_name, string $email, ?string $staff_status = null ): array {
		return array(
			'user_id'      => $membership->user_id,
			'display_name' => $display_name,
			'email'        => $email,
			'roles'        => MemberRole::slugs( $membership->roles ),
			'status'       => $membership->is_current() ? $membership->status->slug() : 'left',
			'joined_at'    => $membership->joined_at,
			'job_role_id'  => $membership->job_role_id,
			'location_id'  => $membership->location_id,
			'active_until' => $membership->active_until,
			'staff_status' => $staff_status ?? StaffStatus::effective( $membership, Clock::org_today( $membership->org_id ) ),
		);
	}

	public static function job_role( JobRole $role, array $names = array(), string $lang = '' ): array {
		return array(
			'id'       => $role->id,
			'slug'     => $role->slug,
			'name'     => $role->name,
			'label'    => Translations::label( $role->name, $names, $lang ),
			'names'    => (object) $names,
			'position' => $role->position,
			'state'    => $role->is_active() ? 'active' : 'archived',
		);
	}

	public static function location( Location $location, array $names = array(), string $lang = '', string $address_label = '' ): array {
		return array(
			'id'            => $location->id,
			'org_id'        => $location->org_id,
			'name'          => $location->name,
			'address'       => $location->address,
			'label'         => Translations::label( $location->name, $names, $lang ),
			'address_label' => '' !== $address_label ? $address_label : $location->address,
			'names'         => (object) $names,
			'position'      => $location->position,
			'state'         => $location->is_active() ? 'active' : 'archived',
		);
	}

	public static function audience( Audience $audience, array $names = array(), string $lang = '' ): array {
		return array(
			'id'           => $audience->id,
			'slug'         => $audience->slug,
			'name'         => $audience->name,
			'label'        => Translations::label( $audience->name, $names, $lang ),
			'names'        => (object) $names,
			'position'     => $audience->position,
			'job_role_ids' => array_values( array_map( 'intval', $audience->job_role_ids ) ),
			'state'        => $audience->is_active() ? 'active' : 'archived',
		);
	}

	public static function template( AccessTemplate $template, bool $active ): array {
		return array(
			'id'         => $template->id,
			'org_id'     => $template->org_id,
			'source_id'  => $template->source_id,
			'name'       => $template->name,
			'updated_at' => $template->updated_at,
			'active'     => $active,
			'state'      => $template->is_active() ? 'active' : 'archived',
		);
	}

	public static function grant( Grant $grant ): array {
		return array(
			'id'         => $grant->id,
			'user_id'    => $grant->user_id,
			'course_id'  => $grant->course_id,
			'sources'    => self::sources( $grant->sources ),
			'granted_at' => $grant->granted_at,
		);
	}

	public static function sources( int $sources ): array {
		return GrantSource::slugs( $sources );
	}

	public static function report_row( ReportRow $row ): array {
		return array(
			'user_id'          => $row->user_id,
			'display_name'     => $row->display_name,
			'email'            => $row->email,
			'course_id'        => $row->course_id,
			'course_title'     => $row->course_title,
			'course_url'       => $row->course_url,
			'status'           => $row->status->slug(),
			'percent'          => $row->percent,
			'items_done'       => $row->items_done,
			'items_total'      => $row->items_total,
			'enrolled_at'      => $row->enrolled_at,
			'completed_at'     => $row->completed_at,
			'last_activity_at' => $row->last_activity_at,
			'job_role_id'      => $row->job_role_id,
			'location_id'      => $row->location_id,
			'staff_status'     => $row->staff_status,
			'extra'            => (object) $row->extra,
		) + ( null === $row->scope ? array() : array( 'scope' => $row->scope->to_array() ) );
	}

	public static function counts( ReportCounts $counts ): array {
		return array(
			'assigned'    => $counts->assigned,
			'not_started' => $counts->not_started,
			'in_progress' => $counts->in_progress,
			'completed'   => $counts->completed,
		);
	}

	public static function my_course( MyCoursesRow $row ): array {
		return array(
			'course_id'        => $row->course_id,
			'title'            => $row->title,
			'url'              => $row->url,
			'status'           => $row->status->slug(),
			'percent'          => $row->percent,
			'items_done'       => $row->items_done,
			'items_total'      => $row->items_total,
			'enrolled_at'      => $row->enrolled_at,
			'completed_at'     => $row->completed_at,
			'last_activity_at' => $row->last_activity_at,
		) + ( null === $row->scope ? array() : array( 'scope' => $row->scope->to_array() ) );
	}

	public static function attempt( Attempt $attempt ): array {
		return $attempt->to_array();
	}

	public static function started_attempt( Attempt $attempt ): array {
		return array(
			'id'           => $attempt->id,
			'token'        => $attempt->token,
			'attempt_no'   => $attempt->attempt_no,
			'deadline_at'  => $attempt->deadline_at,
			'status'       => $attempt->status->slug(),
			'mode'         => $attempt->mode->slug(),
			'pass_percent' => $attempt->pass_percent,
		);
	}

	public static function outcome( AttemptOutcome $outcome, array $review, string $html ): array {
		return array(
			'attempt'              => self::attempt( $outcome->attempt ),
			'replayed'             => $outcome->replayed,
			'item_completed_now'   => $outcome->item_completed_now,
			'course_completed_now' => $outcome->course_completed_now,
			'attempts_left'        => $outcome->attempts_left,
			'review'               => $review,
			'review_html'          => $html,
		);
	}

	public static function grading_row( GradingRow $row, string $name, string $course_title, string $quiz_title ): array {
		return array(
			'attempt_id'   => $row->attempt_id,
			'user_id'      => $row->user_id,
			'name'         => $name,
			'course_id'    => $row->course_id,
			'course_title' => $course_title,
			'item_id'      => $row->item_id,
			'unit_id'      => $row->unit_id,
			'quiz_title'   => $quiz_title,
			'submitted_at' => $row->submitted_at,
			'pending'      => $row->pending,
		);
	}

	public static function regrade_row( RegradeRow $row, string $name ): array {
		return array_merge( $row->to_array(), array( 'name' => $name ) );
	}

	public static function certificate( Certificate $certificate, string $course_title, string $print_url, string $title = '' ): array {
		return array(
			'id'           => $certificate->id,
			'code'         => CertificateCode::display( $certificate->code ),
			'kind'         => $certificate->kind->value,
			'source_id'    => $certificate->source_id,
			'title'        => '' !== $title ? $title : $course_title,
			'course_id'    => $certificate->course_id,
			'course_title' => $course_title,
			'cycle'        => $certificate->cycle,
			'issued_at'    => $certificate->issued_at,
			'expires_at'   => $certificate->expires_at,
			'status'       => $certificate->status(),
			'print_url'    => $print_url,
		);
	}
}
