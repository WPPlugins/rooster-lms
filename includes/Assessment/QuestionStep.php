<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class QuestionStep {

	public function __construct(
		public readonly Attempt $attempt,
		public readonly int $seq,
		public readonly int $total,
		public readonly ?QuestionView $question,
		public readonly ?int $remaining_ms,
		public readonly int $limit_ms,
		public readonly bool $can_back,
		public readonly bool $done,
		public readonly ?array $feedback,
		public readonly ?string $release_at,
		public readonly array $answered
	) {}

	public function to_array(): array {
		$answered = array();
		foreach ( $this->answered as $seq => $final ) {
			$answered[ (string) $seq ] = (bool) $final;
		}
		$payload = $this->payload( $answered );
		$filtered = apply_filters( 'rooster_lms_question_step', $payload, $this, $this->attempt );
		$payload  = is_array( $filtered ) ? $filtered : $payload;
		$payload['ext'] = (object) ( is_array( $payload['ext'] ?? null ) || is_object( $payload['ext'] ?? null ) ? (array) $payload['ext'] : array() );
		return $payload;
	}

	private function payload( array $answered ): array {
		return array(
			'attempt'      => array(
				'id'          => $this->attempt->id,
				'status'      => $this->attempt->withheld() ? 'withheld' : $this->attempt->status->slug(),
				'current_seq' => $this->attempt->current_seq,
				'deadline_at' => $this->attempt->deadline_at,
				'delivery'    => $this->attempt->delivery->slug(),
				'disclosure'  => $this->attempt->disclosure->slug(),
			),
			'seq'          => $this->seq,
			'total'        => $this->total,
			'question'     => null === $this->question ? null : $this->question->to_array(),
			'remaining_ms' => $this->remaining_ms,
			'limit_ms'     => $this->limit_ms,
			'can_back'     => $this->can_back,
			'done'         => $this->done,
			'feedback'     => $this->feedback,
			'release_at'   => $this->release_at,
			'answered'     => (object) $answered,
			'ext'          => array(),
		);
	}
}
