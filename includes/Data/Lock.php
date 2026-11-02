<?php

namespace RoosterLMS\Data;

defined( 'ABSPATH' ) || exit;

final class Lock {

	public const CATEGORY_TREE = 'category_tree:';

	public const ORG_TREE = 'org_tree:';

	public const REGF = 'regf:';

	public static function shared( string $name ): void {
		self::take( $name, 'S' );
	}

	public static function exclusive( string $name ): void {
		self::take( $name, 'X' );
	}

	public static function held( string $name ): bool {
		return Transaction::in_transaction() && 'X' === Transaction::lock_mode( $name );
	}

	public static function can_take( string $name, bool $exclusive = true ): bool {
		if ( ! Transaction::in_transaction() ) {
			return true;
		}
		$held = Transaction::lock_mode( $name );
		if ( 'X' === $held || ( 'S' === $held && ! $exclusive ) ) {
			return true;
		}
		if ( 'S' === $held ) {
			return false;
		}
		return Transaction::statements() === Transaction::lock_statements();
	}

	public static function regf( int $org_id ): string {
		return self::REGF . $org_id;
	}

	public static function ensure( string $name ): void {
		Db::query( 'INSERT IGNORE INTO %i (name) VALUES (%s)', Db::table( 'locks' ), $name );
	}

	private static function take( string $name, string $mode ): void {
		if ( ! Transaction::in_transaction() ) {
			throw new \LogicException( 'Lock outside a transaction' );
		}
		$held = Transaction::lock_mode( $name );
		if ( 'X' === $held || ( 'S' === $held && 'S' === $mode ) ) {
			return;
		}
		if ( 'S' === $held ) {
			throw new \LogicException( 'Lock upgrade from shared to exclusive' );
		}
		if ( Transaction::statements() !== Transaction::lock_statements() ) {
			throw new \LogicException( 'Tree lock after row locks' );
		}
		global $wpdb;
		$sql = 'X' === $mode
			? SqlPart::of( 'SELECT name FROM %i WHERE name = %s FOR UPDATE', Db::table( 'locks' ), $name )
			: SqlPart::of( 'SELECT name FROM %i WHERE name = %s LOCK IN SHARE MODE', Db::table( 'locks' ), $name );
		$row = Db::value( $sql );
		Transaction::note_statement( true );
		if ( null === $row ) {
			Db::query( 'INSERT INTO %i (name) VALUES (%s) ON DUPLICATE KEY UPDATE name = name', Db::table( 'locks' ), $name );
			Transaction::note_statement( true );
			$mode = 'X';
		}
		Transaction::note_lock( $name, $mode );
	}
}
