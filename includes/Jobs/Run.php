<?php

namespace RoosterLMS\Jobs;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Ledger\EventSource;

defined( 'ABSPATH' ) || exit;

final class Run {

	public const ERRORS = 'errors';

	public function __construct(
		public readonly int $id,
		public readonly string $kind,
		public readonly RunStatus $status,
		public readonly bool $dry_run,
		public readonly array $cursor,
		public readonly array $totals,
		public readonly array $options,
		public readonly int $actor_id,
		public readonly int $parent_id,
		public readonly RunControl $control,
		public readonly ?string $started_at,
		public readonly ?string $finished_at,
		public readonly ?string $locked_until,
		public readonly ?string $updated_at
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(string) $row['kind'],
			RunStatus::tryFrom( (int) $row['status'] ) ?? RunStatus::FAILED,
			(bool) (int) $row['dry_run'],
			self::json( $row['cursor_json'] ?? null ),
			self::json( $row['totals_json'] ?? null ),
			self::json( $row['options_json'] ?? null ),
			(int) $row['actor_id'],
			(int) ( $row['parent_id'] ?? 0 ),
			RunControl::tryFrom( (int) ( $row['control'] ?? 0 ) ) ?? RunControl::NONE,
			isset( $row['started_at'] ) ? (string) $row['started_at'] : null,
			isset( $row['finished_at'] ) ? (string) $row['finished_at'] : null,
			isset( $row['locked_until'] ) ? (string) $row['locked_until'] : null,
			isset( $row['updated_at'] ) ? (string) $row['updated_at'] : null
		);
	}

	public function handler_kind(): string {
		return (string) strtok( $this->kind, ':' );
	}

	public function subject(): string {
		$pos = strpos( $this->kind, ':' );
		return false === $pos ? '' : substr( $this->kind, $pos + 1 );
	}

	public function actor(): Actor {
		if ( in_array( $this->handler_kind(), array( 'import', 'import_undo' ), true ) ) {
			return Actor::import( $this->id );
		}
		$source = EventSource::tryFrom( (int) ( $this->options['_actor_source'] ?? EventSource::JOB->value ) ) ?? EventSource::JOB;
		return new Actor( $this->actor_id, $source );
	}

	public function ended_with_errors(): bool {
		return RunStatus::FAILED === $this->status && $this->errors() > 0;
	}

	public function errors(): int {
		return max( 0, (int) ( $this->totals[ self::ERRORS ] ?? 0 ) );
	}

	public function to_array(): array {
		return array(
			'id'          => $this->id,
			'kind'        => $this->kind,
			'status'      => $this->status->slug(),
			'totals'      => $this->totals,
			'started_at'  => $this->started_at,
			'finished_at' => $this->finished_at,
		);
	}

	private static function json( $json ): array {
		$data = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : null;
		return is_array( $data ) ? $data : array();
	}
}
