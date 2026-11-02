<?php

namespace RoosterLMS\Import\Lms;

defined( 'ABSPATH' ) || exit;

final class Group {

	public function __construct(
		public readonly int $home,
		public readonly array $members,
		public readonly int $trid = 0,
		public readonly int $parent_term = 0,
		public readonly int $depth = 0,
		public readonly string $provider = ''
	) {}

	public function ids(): array {
		$ids = array_values( array_map( 'intval', $this->members ) );
		sort( $ids );
		return $ids;
	}

	public function lang_of( int $id ): string {
		$lang = array_search( $id, $this->members, true );
		return false === $lang ? '' : (string) $lang;
	}

	public function home_lang(): string {
		return $this->lang_of( $this->home );
	}
}
