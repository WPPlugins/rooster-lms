<?php

namespace RoosterLMS\Account;

defined( 'ABSPATH' ) || exit;

final class AnalyticsScope {

	public function __construct(
		public readonly string $kind,
		public readonly int $org_id = 0,
		public readonly array $course_ids = array(),
		public readonly int $course_id = 0,
		public readonly array $org_ids = array()
	) {}

	public static function for_viewer( AccountViewer $viewer, int $org = 0, int $course = 0, string $view = '' ): ?self {
		$orgs = $viewer->report_org_ids();
		if ( $viewer->is_site_wide() ) {
			return $org > 0 ? new self( 'org', $org, array(), max( 0, $course ) ) : new self( 'site', 0, array(), max( 0, $course ) );
		}
		if ( 'courses' === $view && array() !== $viewer->staff_courses ) {
			$orgs = array();
		}
		if ( array() !== $orgs ) {
			$chosen = in_array( $org, $orgs, true ) ? $org : $orgs[0];
			return new self( 'org', $chosen, array(), max( 0, $course ), $orgs );
		}
		if ( array() !== $viewer->staff_courses ) {
			$course = in_array( $course, $viewer->staff_courses, true ) ? $course : 0;
			return new self( 'courses', 0, $viewer->staff_courses, $course );
		}
		return null;
	}

	public function with_course( int $course_id ): self {
		return new self( $this->kind, $this->org_id, $this->course_ids, max( 0, $course_id ), $this->org_ids );
	}

	public function to_array(): array {
		return array(
			'kind'    => $this->kind,
			'org'     => $this->org_id,
			'courses' => $this->course_ids,
			'course'  => $this->course_id,
		);
	}
}
