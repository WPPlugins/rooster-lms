<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class QuestionView {

	public function __construct(
		public readonly int $id,
		public readonly string $uuid,
		public readonly QuestionType $type,
		public readonly float $points,
		public readonly string $text,
		public readonly array $options,
		public readonly array $targets,
		public readonly int $gap_count,
		public readonly array $gaps = array(),
		public readonly array $meta = array()
	) {}

	public function to_array(): array {
		$map = static fn( OptionView $o ): array => array(
			'uuid'  => $o->uuid,
			'label' => $o->label,
		) + ( $o->image > 0 ? array( 'image' => $o->image ) : array() );
		$out = array(
			'id'        => $this->id,
			'uuid'      => $this->uuid,
			'type'      => $this->type->slug(),
			'points'    => $this->points,
			'text'      => $this->text,
			'options'   => array_map( $map, $this->options ),
			'targets'   => array_map( $map, $this->targets ),
			'gap_count' => $this->gap_count,
			'gaps'      => array_values( $this->gaps ),
		);
		if ( array() !== $this->meta ) {
			$out['meta'] = $this->meta;
		}
		return $out;
	}
}
