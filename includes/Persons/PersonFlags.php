<?php

namespace RoosterLMS\Persons;

defined( 'ABSPATH' ) || exit;

final class PersonFlags {

	public const HAS_PAGE = 1;

	public const NOINDEX = 2;

	public const ALL = 3;

	public const DEFAULT = self::HAS_PAGE;
}
