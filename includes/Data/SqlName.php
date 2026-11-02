<?php

namespace RoosterLMS\Data;

defined( 'ABSPATH' ) || exit;

final class SqlName {

	private const NAME = '[A-Za-z_][A-Za-z0-9_]*';

	public static function column( string $column ): string {
		if ( 1 !== preg_match( '/^' . self::NAME . '(?:\.' . self::NAME . ')?$/D', $column ) ) {
			throw new \InvalidArgumentException( 'Not a column reference.' );
		}
		return $column;
	}

	public static function alias( string $alias ): string {
		if ( 1 !== preg_match( '/^' . self::NAME . '$/D', $alias ) ) {
			throw new \InvalidArgumentException( 'Not a table alias.' );
		}
		return $alias;
	}
}
