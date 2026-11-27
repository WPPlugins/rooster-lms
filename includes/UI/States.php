<?php

namespace RoosterLMS\UI;

defined( 'ABSPATH' ) || exit;

final class States {

	public const DONE = array( 'done', 'refused', 'failed', 'empty', 'dragging', 'changed' );

	public const STATUS = array(
		'upcoming',
		'live',
		'ended',
		'recorded',
		'today',
		'available',
		'few',
		'full',
		'unavailable',
		'locked',
		'guest',
		'enrolled',
		'not-enrolled',
		'requested',
		'expired',
		'revoked',
		'cancelled',
		'not-started',
		'in-progress',
		'completed',
		'passed',
		'failed',
		'submitted',
		'pending',
		'needs-review',
		'approved',
		'rejected',
		'withheld',
		'graded',
		'active',
		'inactive',
		'archived',
		'past',
		'graduated',
		'former',
		'not-assigned',
		'open',
		'abandoned',
		'answered',
		'closed',
		'try',
		'valid',
		'none',
		'questionnaire',
		'paid',
		'approved-free',
		'payment-required',
		'withdrawn',
	);

	public const VIEW = array( 'current', 'enrol', 'start', 'continue', 'prerequisite', 'opens', 'closed', 'retired', 'request', 'todo', 'media', 'try', 'preview', 'window', 'ready', 'open', 'exhausted', 'practice', 'read-only', 'off', 'join', 'quiz', 'staff', 'draft', 'missing', 'all', 'some', 'none', 'unbound', 'running', 'unscheduled', 'visible', 'hidden', 'free', 'price', 'progress' );

	public static function word( string $slug ): string {
		return strtolower( str_replace( '_', '-', $slug ) );
	}

	public static function view( string $word ): ?string {
		return in_array( $word, self::VIEW, true ) ? $word : null;
	}

	public static function view_beside( string $word ): string {
		return null !== self::view( $word ) ? ' data-view="' . esc_attr( $word ) . '"' : '';
	}

	public static function status_beside( string $word ): string {
		$word = self::word( $word );
		return in_array( $word, self::STATUS, true ) ? ' data-status="' . esc_attr( $word ) . '"' : '';
	}

	public static function state_beside( string $state ): string {
		return null !== self::view( $state ) ? self::view_beside( $state ) : self::status_beside( $state );
	}

	public static function beside( array $attrs ): array {
		$view = isset( $attrs['data-state'] ) && is_scalar( $attrs['data-state'] ) ? self::view( (string) $attrs['data-state'] ) : null;
		if ( null !== $view && ! isset( $attrs['data-view'] ) ) {
			$attrs['data-view'] = $view;
		}
		if ( isset( $attrs['data-status'] ) ) {
			return $attrs;
		}
		foreach ( array( 'data-state', 'data-phase', 'data-result' ) as $key ) {
			if ( 'data-state' === $key && null !== $view ) {
				continue;
			}
			$word = isset( $attrs[ $key ] ) && is_scalar( $attrs[ $key ] ) ? self::word( (string) $attrs[ $key ] ) : '';
			if ( in_array( $word, self::STATUS, true ) ) {
				$attrs['data-status'] = $word;
				break;
			}
		}
		return $attrs;
	}
}
