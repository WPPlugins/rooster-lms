<?php

namespace RoosterLMS\Import;

defined( 'ABSPATH' ) || exit;

interface Source {

	public function id(): string;

	public function label(): string;

	public function detect(): Detection;

	public function steps(): array;

	public function preflight( ImportContext $c ): array;
}
