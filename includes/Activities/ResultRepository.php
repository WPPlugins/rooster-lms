<?php

namespace RoosterLMS\Activities;

defined( 'ABSPATH' ) || exit;

interface ResultRepository {

	public function exists( ActivityResult $result ): bool;

	public function attempt_count( ActivityResult $result ): int;

	public function insert( ActivityResult $result, int $attempt_no ): int;

	public function percents( ActivityResult $result ): array;
}
