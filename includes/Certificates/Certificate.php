<?php

namespace RoosterLMS\Certificates;

use RoosterLMS\Core\Clock;

defined( 'ABSPATH' ) || exit;

final class Certificate {

	public function __construct(
		public readonly int $id,
		public readonly string $code,
		public readonly int $user_id,
		public readonly int $course_id,
		public readonly int $cycle,
		public readonly int $org_id,
		public readonly ?int $template_id,
		public readonly string $issued_at,
		public readonly ?string $expires_at,
		public readonly ?string $revoked_at,
		public readonly CertificateKind $kind = CertificateKind::COURSE,
		public readonly int $source_id = 0
	) {}

	public static function from_row( array $r ): self {
		return new self(
			(int) $r['id'],
			(string) $r['code'],
			(int) $r['user_id'],
			(int) $r['course_id'],
			(int) $r['cycle'],
			(int) $r['org_id'],
			isset( $r['template_id'] ) ? (int) $r['template_id'] : null,
			(string) $r['issued_at'],
			isset( $r['expires_at'] ) ? (string) $r['expires_at'] : null,
			isset( $r['revoked_at'] ) ? (string) $r['revoked_at'] : null,
			CertificateKind::tryFrom( (int) ( $r['kind'] ?? 1 ) ) ?? CertificateKind::COURSE,
			(int) ( $r['source_id'] ?? 0 )
		);
	}

	public function is_attendance(): bool {
		return $this->kind->is_attendance();
	}

	public function status(): string {
		if ( null !== $this->revoked_at ) {
			return 'revoked';
		}
		if ( null !== $this->expires_at && $this->expires_at <= Clock::now() ) {
			return 'expired';
		}
		return 'valid';
	}

	public function status_label(): string {
		return match ( $this->status() ) {
			'revoked' => __( 'Revoked', 'rooster-lms' ),
			'expired' => __( 'Expired', 'rooster-lms' ),
			default => __( 'Valid', 'rooster-lms' ),
		};
	}
}
