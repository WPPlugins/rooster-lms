<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class QuestionBlock {

	public function __construct(
		public readonly string $uuid,
		public readonly QuestionType $type,
		public readonly float $points,
		public readonly QuestionKey $key,
		public readonly array $options,
		public readonly string $text,
		public readonly string $explanation,
		public readonly int $revision = 0,
		public readonly ?int $time_limit = null,
		public readonly array $meta = array(),
		public readonly ?int $category_id = null,
		public readonly int $difficulty = 0,
		public readonly ?int $skill_id = null,
		public readonly ?int $expected_time = null,
		public readonly string $family = '',
		public readonly array $extra = array()
	) {}

	public function version_hash(): string {
		return self::hash_of( $this->key, $this->points, $this->display(), $this->revision );
	}

	public function display(): QuestionDisplay {
		return QuestionDisplay::from_block( $this );
	}

	public static function hash_of( QuestionKey $key, float $points, QuestionDisplay $display, int $revision ): string {
		$left  = $display->uuids( 0 );
		$right = $display->uuids( 1 );
		sort( $left, SORT_STRING );
		sort( $right, SORT_STRING );
		return sha1( $key->to_json() . '|' . number_format( $points, 2, '.', '' ) . '|' . implode( ',', $left ) . '/' . implode( ',', $right ) . ( $revision > 0 ? '|r' . $revision : '' ) );
	}
}
