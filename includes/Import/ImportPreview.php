<?php

namespace RoosterLMS\Import;

defined( 'ABSPATH' ) || exit;

final class ImportPreview {

	public function __construct( public readonly array $steps, public readonly array $blocking, public readonly array $components ) {}

	public function to_array(): array {
		$steps = array();
		foreach ( $this->steps as $key => $count ) {
			$steps[ $key ] = array(
				'total'     => $count->total,
				'breakdown' => $count->breakdown,
			);
			if ( array() !== $count->details ) {
				$steps[ $key ]['details'] = $count->details;
			}
		}
		return array(
			'steps'      => $steps,
			'blocking'   => $this->blocking,
			'components' => $this->components,
		);
	}
}
