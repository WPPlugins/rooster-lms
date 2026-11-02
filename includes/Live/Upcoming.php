<?php

namespace RoosterLMS\Live;

defined( 'ABSPATH' ) || exit;

final class Upcoming {

	public function __construct( public readonly Session $session, public readonly Occurrence $occurrence ) {}
}
