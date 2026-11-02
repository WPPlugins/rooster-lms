<?php

namespace RoosterLMS\Categories;

defined( 'ABSPATH' ) || exit;

final class CategoryAttributes {

	private const KEYS = array( 'image_id', 'icon', 'color', 'course_order' );

	private function __construct( private readonly array $changes ) {}

	public static function patch( array $changes ): self {
		$out = array();
		foreach ( $changes as $key => $value ) {
			if ( ! in_array( $key, self::KEYS, true ) ) {
				throw new \InvalidArgumentException( 'Unknown category attribute' );
			}
			switch ( $key ) {
				case 'image_id':
					if ( null !== $value && ! is_int( $value ) ) {
						throw new \InvalidArgumentException( 'image_id' );
					}
					$out[ $key ] = null === $value || $value <= 0 ? null : $value;
					break;
				case 'course_order':
					if ( ! $value instanceof CourseOrder ) {
						throw new \InvalidArgumentException( 'course_order' );
					}
					$out[ $key ] = $value;
					break;
				default:
					if ( ! is_string( $value ) ) {
						throw new \InvalidArgumentException( 'A string is expected' );
					}
					$out[ $key ] = $value;
			}
		}
		return new self( $out );
	}

	public function changes(): array {
		return $this->changes;
	}

	public function is_empty(): bool {
		return array() === $this->changes;
	}
}
