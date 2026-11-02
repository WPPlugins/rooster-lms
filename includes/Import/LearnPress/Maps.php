<?php

namespace RoosterLMS\Import\LearnPress;

use RoosterLMS\Content\ItemState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Import\Lms\RawReader;

defined( 'ABSPATH' ) || exit;

final class Maps {

	public static function objects( ObjectType $type, array $posts ): array {
		$out = array();
		foreach ( array_chunk( RawReader::ids( $posts ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT post_id, object_id FROM %i WHERE object_type = %d AND post_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Db::table( 'object_posts' ), $type->value ), $chunk ) ) as $row ) {
				$out[ (int) $row['post_id'] ] = (int) $row['object_id'];
			}
		}
		return $out;
	}

	public static function courses( array $posts ): array {
		return self::objects( ObjectType::COURSE, $posts );
	}

	public static function units( array $posts ): array {
		return self::objects( ObjectType::UNIT, $posts );
	}

	public static function langs( array $posts ): array {
		$out = array();
		foreach ( array_chunk( RawReader::ids( $posts ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT post_id, lang FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Db::table( 'object_posts' ) ), $chunk ) ) as $row ) {
				$out[ (int) $row['post_id'] ] = (string) $row['lang'];
			}
		}
		return $out;
	}

	public static function items( array $courses ): array {
		$out = array();
		foreach ( array_chunk( RawReader::ids( $courses ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT id, course_id, unit_id FROM %i WHERE state = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY id', array_merge( array( Db::table( 'items' ), ItemState::ACTIVE->value ), $chunk ) ) as $row ) {
				$out[ (int) $row['course_id'] . ':' . (int) $row['unit_id'] ] = (int) $row['id'];
			}
		}
		return $out;
	}

	public static function placements( array $units ): array {
		$out = array();
		foreach ( array_chunk( RawReader::ids( $units ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT id, course_id, unit_id FROM %i WHERE state = %d AND unit_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY id', array_merge( array( Db::table( 'items' ), ItemState::ACTIVE->value ), $chunk ) ) as $row ) {
				$out[ (int) $row['unit_id'] ][] = array(
					'item'   => (int) $row['id'],
					'course' => (int) $row['course_id'],
				);
			}
		}
		return $out;
	}

	public static function enrolments( array $users, array $courses ): array {
		$out     = array();
		$courses = RawReader::ids( $courses );
		if ( array() === $courses ) {
			return $out;
		}
		foreach ( array_chunk( RawReader::ids( $users ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT id, user_id, course_id, cycle, status, enrolled_at FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ')', array_merge( array( Db::table( 'enrolments' ) ), $chunk, $courses ) ) as $row ) {
				$out[ (int) $row['user_id'] . ':' . (int) $row['course_id'] ] = array(
					'id'          => (int) $row['id'],
					'cycle'       => max( 1, (int) $row['cycle'] ),
					'status'      => (int) $row['status'],
					'enrolled_at' => (string) $row['enrolled_at'],
				);
			}
		}
		return $out;
	}

	public static function posts_of( ObjectType $type, array $objects ): array {
		$out = array();
		foreach ( array_chunk( RawReader::ids( $objects ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT post_id, object_id FROM %i WHERE object_type = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY post_id', array_merge( array( Db::table( 'object_posts' ), $type->value ), $chunk ) ) as $row ) {
				$out[ (int) $row['object_id'] ][] = (int) $row['post_id'];
			}
		}
		return $out;
	}
}
