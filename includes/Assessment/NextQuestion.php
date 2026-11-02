<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

interface NextQuestion {

	public function next( Attempt $attempt, array $draw, array $served, ?AnswerFact $last ): ?array;
}
