<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class PrereqPath {

	public function __construct(
		public readonly int $course_id,
		public readonly int $user_id,
		public readonly string $lang,
		public readonly bool $locked,
		public readonly ?PathLock $root_lock,
		public readonly array $nodes,
		public readonly bool $truncated
	) {}

	public function node( int $course_id ): ?PathNode {
		foreach ( $this->nodes as $node ) {
			if ( $node->course_id === $course_id ) {
				return $node;
			}
		}
		return null;
	}

	public function next(): ?PathNode {
		foreach ( $this->nodes as $node ) {
			if ( $node->next ) {
				return $node;
			}
		}
		return null;
	}

	public function immediate(): array {
		return array_values( array_filter( $this->nodes, fn( PathNode $node ): bool => in_array( $this->course_id, $node->needed_for, true ) ) );
	}

	public function done(): int {
		return count( array_filter( $this->nodes, static fn( PathNode $node ): bool => $node->met ) );
	}

	public function summary(): PathSummary {
		$unmet = array_values( array_filter( $this->nodes, static fn( PathNode $node ): bool => ! $node->met ) );
		$first = $this->next() ?? ( $unmet[0] ?? null );
		$only  = array() !== $unmet && array() === array_filter( $unmet, static fn( PathNode $node ): bool => ! $node->hidden );
		return new PathSummary(
			$first,
			null === $first ? 0 : max( 0, count( $unmet ) - 1 ),
			$only,
			PathLock::CYCLE === $this->root_lock || ( null !== $first && PathLock::CYCLE === $first->lock )
		);
	}
}
