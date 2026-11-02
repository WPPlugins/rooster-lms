<?php

namespace RoosterLMS\Admin\Lessons;

use RoosterLMS\Admin\Request;

defined( 'ABSPATH' ) || exit;

final class LessonsFilter {

	public const VIEW     = 'status';
	public const COURSE   = 'rl_course';
	public const CATEGORY = 'rl_category';
	public const TYPE     = 'rl_type';
	public const ORPHANS  = 'rl_orphans';

	public function __construct(
		public readonly string $view = 'all',
		public readonly int $course = 0,
		public readonly int $category = 0,
		public readonly string $type = '',
		public readonly bool $orphans = false,
		public readonly string $search = '',
		public readonly int $page = 1,
		public readonly string $orderby = '',
		public readonly string $order = 'asc'
	) {}

	public const ORDERS = array( 'title', 'created', 'updated', 'editor' );

	public static function from_request(): self {
		$view = Request::key( self::VIEW );
		$type = Request::key( self::TYPE );
		$cat  = Request::key( self::CATEGORY );
		return new self(
			isset( LessonsQuery::VIEWS[ $view ] ) ? $view : 'all',
			Request::int( self::COURSE ),
			'none' === $cat ? -1 : Request::int( self::CATEGORY ),
			isset( LessonsQuery::TYPES[ $type ] ) ? $type : '',
			Request::flag( self::ORPHANS ),
			Request::search(),
			max( 1, Request::paged() ),
			in_array( Request::key( 'orderby' ), self::ORDERS, true ) ? Request::key( 'orderby' ) : '',
			'desc' === Request::key( 'order' ) ? 'desc' : 'asc'
		);
	}

	public function args(): array {
		$out = array();
		if ( $this->course > 0 ) {
			$out[ self::COURSE ] = $this->course;
		}
		if ( 0 !== $this->category ) {
			$out[ self::CATEGORY ] = -1 === $this->category ? 'none' : $this->category;
		}
		if ( '' !== $this->type ) {
			$out[ self::TYPE ] = $this->type;
		}
		if ( $this->orphans ) {
			$out[ self::ORPHANS ] = 1;
		}
		if ( '' !== $this->search ) {
			$out['s'] = $this->search;
		}
		if ( '' !== $this->orderby ) {
			$out['orderby'] = $this->orderby;
			$out['order']   = $this->order;
		}
		return $out;
	}

	public function narrowed(): bool {
		return array() !== $this->args();
	}
}
