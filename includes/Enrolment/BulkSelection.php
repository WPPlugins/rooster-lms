<?php

namespace RoosterLMS\Enrolment;

use RoosterLMS\Content\CourseRepository;

defined( 'ABSPATH' ) || exit;

final class BulkSelection {

	public function __construct(
		public readonly int $org_id,
		public readonly array $wp_roles = array(),
		public readonly array $job_role_ids = array(),
		public readonly array $location_ids = array(),
		public readonly array $user_ids = array(),
		public readonly array $course_ids = array(),
		public readonly array $category_ids = array(),
		public readonly bool $subcategories = true,
		public readonly array $unit_ids = array()
	) {}

	public function to_array(): array {
		$roles = array_values( array_unique( array_map( 'sanitize_key', $this->wp_roles ) ) );
		sort( $roles );
		$ids = static function ( array $values ): array {
			$values = CourseRepository::ids( $values );
			sort( $values );
			return $values;
		};
		return array(
			'org_id'        => $this->org_id,
			'wp_roles'      => $roles,
			'job_role_ids'  => $ids( $this->job_role_ids ),
			'location_ids'  => $ids( $this->location_ids ),
			'user_ids'      => $ids( $this->user_ids ),
			'course_ids'    => $ids( $this->course_ids ),
			'category_ids'  => $ids( $this->category_ids ),
			'subcategories' => $this->subcategories,
			'unit_ids'      => $ids( $this->unit_ids ),
		);
	}

	public static function from_array( array $data ): self {
		return new self(
			(int) ( $data['org_id'] ?? 0 ),
			array_map( 'strval', (array) ( $data['wp_roles'] ?? array() ) ),
			array_map( 'intval', (array) ( $data['job_role_ids'] ?? array() ) ),
			array_map( 'intval', (array) ( $data['location_ids'] ?? array() ) ),
			array_map( 'intval', (array) ( $data['user_ids'] ?? array() ) ),
			array_map( 'intval', (array) ( $data['course_ids'] ?? array() ) ),
			array_map( 'intval', (array) ( $data['category_ids'] ?? array() ) ),
			! isset( $data['subcategories'] ) || (bool) $data['subcategories'],
			array_map( 'intval', (array) ( $data['unit_ids'] ?? array() ) )
		);
	}

	public function units(): array {
		$units = CourseRepository::ids( array_merge( $this->location_ids, $this->unit_ids ) );
		sort( $units );
		return $units;
	}
}
