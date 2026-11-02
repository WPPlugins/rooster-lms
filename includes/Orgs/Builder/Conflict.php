<?php

namespace RoosterLMS\Orgs\Builder;

defined( 'ABSPATH' ) || exit;

final class Conflict extends \RuntimeException {

	public const STRUCTURE = 'rooster_lms_structure_conflict';

	public const OP_KEY_REUSED = 'rooster_lms_op_key_reused';

	public function __construct(
		public readonly string $error_code,
		public readonly int $op = -1,
		public readonly array $expect = array(),
		public readonly ?array $tree = null
	) {
		parent::__construct( $error_code );
	}

	public function message(): string {
		return self::OP_KEY_REUSED === $this->error_code
			? __( 'This change was already sent by someone else. Reload the structure.', 'rooster-lms' )
			: __( 'Someone else changed this part of the structure meanwhile. Your change was not applied.', 'rooster-lms' );
	}

	public function data(): array {
		$data = array( 'status' => 409 );
		if ( self::STRUCTURE === $this->error_code ) {
			$data['op']     = $this->op;
			$data['expect'] = $this->expect;
			$data['tree']   = $this->tree;
		}
		return $data;
	}
}
