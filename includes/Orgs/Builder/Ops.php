<?php

namespace RoosterLMS\Orgs\Builder;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Orgs\Org;

defined( 'ABSPATH' ) || exit;

final class Ops {

	public const MAX_OPS = 100;

	public const OPS = array(
		'unit.create'    => array( array( 'tmp', 'parent', 'name' ), array( 'names', 'address', 'type_id', 'position' ) ),
		'unit.uncreate'  => array( array( 'id' ), array() ),
		'unit.rename'    => array( array( 'id' ), array( 'name', 'address', 'names' ) ),
		'unit.move'      => array( array( 'id', 'parent', 'position' ), array( 'type_id' ) ),
		'unit.reorder'   => array( array( 'parent', 'ids' ), array() ),
		'unit.pool'      => array( array( 'id', 'seat_limit' ), array() ),
		'unit.type'      => array( array( 'id', 'type_id' ), array() ),
		'unit.archive'   => array( array( 'id', 'cascade' ), array() ),
		'unit.unarchive' => array( array( 'of_op_key' ), array() ),
		'unit.restore'   => array( array( 'id' ), array( 'type_id', 'position' ) ),
		'unit.delete'    => array( array( 'id' ), array() ),
		'unit.look'      => array( array( 'id', 'ui_template' ), array() ),
		'role.assign'    => array( array( 'unit', 'roles' ), array( 'user', 'email', 'starts_on', 'ends_on' ) ),
		'role.revoke'    => array( array( 'assignment' ), array() ),
		'org.manager'    => array( array( 'user', 'roles' ), array() ),
		'type.add'       => array( array( 'tmp', 'singular', 'plural' ), array( 'key', 'icon', 'flags', 'top', 'children', 'parents', 'manager_singular', 'manager_plural' ) ),
		'type.update'    => array( array( 'id' ), array( 'key', 'singular', 'plural', 'icon', 'flags', 'top', 'children', 'manager_singular', 'manager_plural' ) ),
		'type.remove'    => array( array( 'id' ), array() ),
		'type.order'     => array( array( 'ids' ), array() ),
		'levels.set'     => array( array( 'levels' ), array() ),
		'mode.types'     => array( array(), array() ),
		'mode.levels'    => array( array(), array() ),
		'org.words'      => array( array(), array( 'unit_word', 'cohort_word', 'manager_word' ) ),
		'org.presets'    => array( array(), array( 'multi_unit', 'multi_org' ) ),
		'org.look'       => array( array( 'ui_template' ), array() ),
	);

	public const UNDO_ONLY = array( 'unit.uncreate', 'unit.unarchive', 'mode.levels' );

	public const NOT_IN_UNDO = array( 'unit.delete' );

	public const TMP = '/^[A-Za-z0-9_-]{1,32}$/';

	public const OP_KEY = '/^[0-9a-f]{32}$/';

	public const UNDO_REASONS = array( 'not_undoable', 'levels_shape', 'not_built' );

	public static function run( Org $org, Actor $actor, array $req ): array {
		return Batch::run( $org, $actor, self::envelope( $req ) );
	}

	public static function envelope( array $req ): array {
		$op_key = is_string( $req['op_key'] ?? null ) ? $req['op_key'] : '';
		if ( 1 !== preg_match( self::OP_KEY, $op_key ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'op_key' ) );
		}
		$base_rev = is_string( $req['base_rev'] ?? null ) ? $req['base_rev'] : '';
		if ( '' !== $base_rev && 1 !== preg_match( Rev::PATTERN, $base_rev ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'base_rev' ) );
		}
		$ops = $req['ops'] ?? null;
		if ( ! is_array( $ops ) || ! array_is_list( $ops ) || array() === $ops || count( $ops ) > self::MAX_OPS ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'ops' ) );
		}
		$undo = ! empty( $req['undo'] );
		$last = count( $ops ) - 1;
		$tmps = array();
		$out  = array();
		foreach ( $ops as $i => $op ) {
			$name = is_array( $op ) && is_string( $op['op'] ?? null ) ? $op['op'] : '';
			if ( ! isset( self::OPS[ $name ] ) ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'op',
						'op'     => $i,
					)
				);
			}
			list( $required, $optional ) = self::OPS[ $name ];
			$fields                      = array_diff( array_keys( $op ), array( 'op', 'expect' ) );
			if ( array() !== array_diff( $required, $fields ) || array() !== array_diff( $fields, $required, $optional )
				|| ( isset( $op['expect'] ) && ! is_array( $op['expect'] ) ) ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'fields',
						'op'     => $i,
					)
				);
			}
			if ( ( 'mode.types' === $name && 0 !== $i ) || ( 'mode.levels' === $name && $i !== $last ) ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'mode',
						'op'     => $i,
					)
				);
			}
			if ( ( ! $undo && in_array( $name, self::UNDO_ONLY, true ) ) || ( $undo && in_array( $name, self::NOT_IN_UNDO, true ) ) ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'undo',
						'op'     => $i,
					)
				);
			}
			foreach ( self::refs( $name, $op ) as $ref ) {
				if ( is_string( $ref ) ? ! isset( $tmps[ $ref ] ) : ( ! is_int( $ref ) || $ref <= 0 ) ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason' => 'ref',
							'op'     => $i,
						)
					);
				}
			}
			if ( isset( $op['tmp'] ) ) {
				if ( ! is_string( $op['tmp'] ) || 1 !== preg_match( self::TMP, $op['tmp'] ) || isset( $tmps[ $op['tmp'] ] ) ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason' => 'tmp',
							'op'     => $i,
						)
					);
				}
				$tmps[ $op['tmp'] ] = true;
			}
			$out[] = $op;
		}
		return array(
			'base_rev'  => $base_rev,
			'op_key'    => $op_key,
			'text_lang' => is_string( $req['text_lang'] ?? null ) ? $req['text_lang'] : '',
			'undo'      => $undo,
			'ops'       => $out,
		);
	}

	private static function refs( string $name, array $op ): array {
		$keys = match ( $name ) {
			'unit.create' => array( 'parent' ),
			'unit.move' => array( 'id', 'parent' ),
			'unit.rename', 'unit.pool', 'unit.type', 'unit.look', 'unit.archive', 'type.update' => array( 'id' ),
			'role.assign' => array( 'unit' ),
			default => array(),
		};
		$out = array();
		foreach ( $keys as $key ) {
			$out[] = is_numeric( $op[ $key ] ?? null ) && ! is_string( $op[ $key ] ) ? (int) $op[ $key ] : ( is_string( $op[ $key ] ?? null ) ? $op[ $key ] : 0 );
		}
		if ( 'type.add' === $name && isset( $op['parents'] ) ) {
			foreach ( is_array( $op['parents'] ) ? $op['parents'] : array( 0 ) as $parent ) {
				$out[] = is_string( $parent ) ? $parent : ( is_int( $parent ) ? $parent : 0 );
			}
		}
		return $out;
	}
}
