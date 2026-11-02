<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class StaffRow {

	public function __construct(
		public readonly int $sheet_row,
		public readonly string $first_name,
		public readonly string $last_name,
		public readonly string $email,
		public readonly string $job_role,
		public readonly string $location,
		public readonly ?bool $is_manager,
		public readonly ?bool $is_instructor,
		public readonly ?MemberStatus $status,
		public readonly ?string $active_until,
		public readonly string $lang,
		public readonly array $problems = array(),
		public readonly array $unit_path = array(),
		public readonly array $manages = array(),
		public readonly array $teaches = array(),
		public readonly bool $by_id = false,
		public readonly array $siblings = array(),
		public readonly array $also_at = array(),
		public readonly array $extra_unit_ids = array(),
		public readonly array $cells = array()
	) {}

	public function to_array(): array {
		return array(
			'sheet_row'      => $this->sheet_row,
			'first_name'     => $this->first_name,
			'last_name'      => $this->last_name,
			'email'          => $this->email,
			'job_role'       => $this->job_role,
			'location'       => $this->location,
			'is_manager'     => $this->is_manager,
			'is_instructor'  => $this->is_instructor,
			'status'         => null === $this->status ? null : $this->status->slug(),
			'active_until'   => $this->active_until,
			'lang'           => $this->lang,
			'problems'       => array_values( $this->problems ),
			'unit_path'      => array_values( $this->unit_path ),
			'manages'        => array_values( $this->manages ),
			'teaches'        => array_values( $this->teaches ),
			'by_id'          => $this->by_id,
			'siblings'       => array_values( $this->siblings ),
			'also_at'        => array_values( array_map( static fn( array $path ): array => array_values( $path ), $this->also_at ) ),
			'extra_unit_ids' => array_values( array_map( 'intval', $this->extra_unit_ids ) ),
			'cells'          => self::cells_of( $this->cells ),
		);
	}

	public static function from_array( array $data ): self {
		return new self(
			(int) ( $data['sheet_row'] ?? 0 ),
			(string) ( $data['first_name'] ?? '' ),
			(string) ( $data['last_name'] ?? '' ),
			(string) ( $data['email'] ?? '' ),
			(string) ( $data['job_role'] ?? '' ),
			(string) ( $data['location'] ?? '' ),
			self::flag( $data, 'is_manager' ),
			self::flag( $data, 'is_instructor' ),
			isset( $data['status'] ) && is_string( $data['status'] ) ? MemberStatus::from_slug( $data['status'] ) : null,
			isset( $data['active_until'] ) && is_string( $data['active_until'] ) && '' !== $data['active_until'] ? $data['active_until'] : null,
			(string) ( $data['lang'] ?? '' ),
			self::strings( $data['problems'] ?? array() ),
			self::strings( $data['unit_path'] ?? array() ),
			self::strings( $data['manages'] ?? array() ),
			self::strings( $data['teaches'] ?? array() ),
			! empty( $data['by_id'] ),
			self::strings( $data['siblings'] ?? array() ),
			array_values( array_map( array( self::class, 'strings' ), array_filter( (array) ( $data['also_at'] ?? array() ), 'is_array' ) ) ),
			array_values( array_filter( array_map( 'intval', array_filter( (array) ( $data['extra_unit_ids'] ?? array() ), 'is_scalar' ) ), static fn( int $id ): bool => $id > 0 ) ),
			self::cells_of( $data['cells'] ?? array() )
		);
	}

	public static function cells_of( $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $key => $cell ) {
			if ( is_string( $key ) && 1 === preg_match( '/^[a-z0-9_]{1,40}$/', $key ) && is_scalar( $cell ) ) {
				$out[ $key ] = (string) $cell;
			}
		}
		return $out;
	}

	private static function flag( array $data, string $key ): ?bool {
		return array_key_exists( $key, $data ) && null === $data[ $key ] ? null : ! empty( $data[ $key ] );
	}

	private static function strings( $value ): array {
		return array_values( array_map( 'strval', array_filter( (array) $value, 'is_scalar' ) ) );
	}
}
