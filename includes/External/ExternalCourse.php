<?php

namespace RoosterLMS\External;

defined( 'ABSPATH' ) || exit;

final class ExternalCourse {

	public function __construct(
		public readonly int $course_id,
		public readonly ExternalProvider $provider,
		public readonly string $ref,
		public readonly string $url,
		public readonly string $affiliate_url,
		public readonly string $button_label,
		public readonly ?int $price_minor,
		public readonly ?int $sale_price_minor,
		public readonly string $currency,
		public readonly ?float $rating_avg,
		public readonly ?int $rating_count,
		public readonly array $rating_dist,
		public readonly ?int $students,
		public readonly ?int $lectures,
		public readonly ?int $quizzes,
		public readonly ?int $content_sec,
		public readonly bool $has_certificate,
		public readonly array $caption_langs,
		public readonly string $instructors_label,
		public readonly string $image_url,
		public readonly array $outline,
		public readonly ExternalOrigin $origin,
		public readonly int $account_id,
		public readonly int $feed_id,
		public readonly int $clicks,
		public readonly ExternalState $state,
		public readonly ?string $synced_at
	) {}

	public static function from_row( array $row ): self {
		$int  = static fn( string $k ): ?int => isset( $row[ $k ] ) && null !== $row[ $k ] && '' !== $row[ $k ] ? (int) $row[ $k ] : null;
		$json = static function ( string $k ) use ( $row ): array {
			$v = isset( $row[ $k ] ) && is_string( $row[ $k ] ) && '' !== $row[ $k ] ? json_decode( $row[ $k ], true ) : null;
			return is_array( $v ) ? $v : array();
		};
		return new self(
			(int) $row['course_id'],
			ExternalProvider::tryFrom( (int) $row['provider'] ) ?? ExternalProvider::OTHER,
			(string) $row['ref'],
			(string) $row['url'],
			(string) ( $row['affiliate_url'] ?? '' ),
			(string) $row['button_label'],
			$int( 'price_minor' ),
			$int( 'sale_price_minor' ),
			(string) $row['currency'],
			isset( $row['rating_avg'] ) && null !== $row['rating_avg'] ? (float) $row['rating_avg'] : null,
			$int( 'rating_count' ),
			array_values( array_map( 'intval', $json( 'rating_dist' ) ) ),
			$int( 'students' ),
			$int( 'lectures' ),
			$int( 'quizzes' ),
			$int( 'content_sec' ),
			(bool) (int) $row['has_certificate'],
			array_values( array_map( 'strval', $json( 'caption_langs' ) ) ),
			(string) $row['instructors_label'],
			(string) ( $row['image_url'] ?? '' ),
			ExternalCourses::clean_outline( $json( 'outline' ) ),
			ExternalOrigin::tryFrom( (int) $row['source'] ) ?? ExternalOrigin::MANUAL,
			(int) ( $row['account_id'] ?? 0 ),
			(int) ( $row['feed_id'] ?? 0 ),
			(int) $row['clicks'],
			ExternalState::tryFrom( (int) $row['state'] ) ?? ExternalState::LISTED,
			isset( $row['synced_at'] ) && null !== $row['synced_at'] ? (string) $row['synced_at'] : null
		);
	}
}
