<?php

namespace RoosterLMS\Progress;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\GrantScope;

defined( 'ABSPATH' ) || exit;

final class ScopedProgress {

	private array $memo = array();

	public function for_learner( int $user_id, array $course_ids ): array {
		$course_ids = CourseRepository::ids( $course_ids );
		if ( $user_id <= 0 || array() === $course_ids || ! GrantScope::in_use() ) {
			return array();
		}
		$out = array();
		foreach ( $this->load( array_map( static fn( int $course_id ): array => array( $user_id, $course_id ), $course_ids ) ) as $view ) {
			$out[ $view->course_id ] = $view;
		}
		return $out;
	}

	public function one( int $user_id, int $course_id ): ?ScopedView {
		if ( $user_id <= 0 || $course_id <= 0 || ! GrantScope::in_use() || null === Services::grant_scope()->for_learner( $user_id, $course_id ) ) {
			return null;
		}
		return $this->load( array( array( $user_id, $course_id ) ) )[ $user_id . ':' . $course_id ] ?? null;
	}

	public function for_pairs( array $pairs ): array {
		if ( array() === $pairs || ! GrantScope::in_use() ) {
			return array();
		}
		return $this->load( $pairs, false );
	}

	public function forget( ?int $user_id = null ): void {
		if ( null === $user_id ) {
			$this->memo = array();
			return;
		}
		foreach ( array_keys( $this->memo ) as $key ) {
			if ( str_starts_with( $key, $user_id . ':' ) ) {
				unset( $this->memo[ $key ] );
			}
		}
	}

	private function load( array $pairs, bool $remember = true ): array {
		$miss = array();
		$out  = array();
		foreach ( $pairs as $pair ) {
			$user_id   = (int) ( $pair[0] ?? 0 );
			$course_id = (int) ( $pair[1] ?? 0 );
			if ( $user_id <= 0 || $course_id <= 0 ) {
				continue;
			}
			$key = $user_id . ':' . $course_id;
			if ( array_key_exists( $key, $this->memo ) ) {
				if ( null !== $this->memo[ $key ] ) {
					$out[ $key ] = $this->memo[ $key ];
				}
				continue;
			}
			$miss[ $key ] = array( $user_id, $course_id );
		}
		if ( array() === $miss ) {
			return $out;
		}
		$users   = array_values( array_unique( array_map( static fn( array $p ): int => $p[0], $miss ) ) );
		$courses = array_values( array_unique( array_map( static fn( array $p ): int => $p[1], $miss ) ) );
		$read    = ProgressService::in_scope_items( $users, $courses );
		$found   = $read['items'];
		if ( count( $read['programmed'] ) > 1 ) {
			Services::member_repo()->current_for_users( array_keys( $read['programmed'] ) );
		}
		foreach ( $miss as $key => $pair ) {
			list( $user_id, $course_id ) = $pair;
			if ( ! isset( $found[ $user_id ][ $course_id ] ) ) {
				if ( $remember ) {
					$this->memo[ $key ] = null;
				}
				continue;
			}
			$hidden = isset( $read['programmed'][ $user_id ] ) ? array_flip( Services::programme_gate()->hidden_items_many( $user_id, array_keys( $found[ $user_id ] ) )[ $course_id ] ?? array() ) : array();
			$total  = 0;
			$done   = 0;
			foreach ( $found[ $user_id ][ $course_id ] as $item_id => $is_done ) {
				if ( ! isset( $hidden[ $item_id ] ) ) {
					++$total;
					$done += $is_done ? 1 : 0;
				}
			}
			$out[ $key ] = new ScopedView( $user_id, $course_id, $done, $total );
			if ( $remember ) {
				$this->memo[ $key ] = $out[ $key ];
			}
		}
		return $out;
	}
}
