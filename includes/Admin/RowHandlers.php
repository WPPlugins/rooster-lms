<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Uses;

defined( 'ABSPATH' ) || exit;

final class RowHandlers {

	private const VERBS = array(
		Bulk::ARCHIVE => 'archived',
		Bulk::RESTORE => 'restored',
		Bulk::DELETE  => 'deleted',
		Bulk::TRASH   => 'trashed',
	);

	public static function row( string $action, string $cap, callable $call, string|callable $fallback, array $reasons = array() ): void {
		$id     = AdminPost::verify( $action, $cap );
		$back   = AdminPost::back( is_callable( $fallback ) ? (string) $fallback( $id ) : $fallback );
		$result = AdminPost::attempt( static fn() => $call( $id ), $reasons );
		AdminPost::redirect( $back, $result[0], $result[1] );
	}

	public static function delete( string $action, string $cap, callable $call, string|callable $fallback, ?callable $archive = null, array $reasons = array() ): void {
		$id      = AdminPost::verify( $action, $cap );
		$back    = AdminPost::back( is_callable( $fallback ) ? (string) $fallback( $id ) : $fallback );
		$instead = null === $archive ? '' : (string) $archive( $id );
		try {
			$call( $id );
			$key = 'object_deleted';
			if ( 'edit' === self::query_arg( $back, 'action' ) && self::query_arg( $back, 'id' ) === (string) $id ) {
				$back = remove_query_arg( array( 'action', 'id' ), $back );
			}
		} catch ( DomainError $e ) {
			$key = ErrorCode::IN_USE === $e->error
				? AdminPost::in_use( $e, '' === $instead ? '' : RowActions::url( $instead, $id ) )
				: AdminPost::error_key( $e, $reasons );
		} catch ( DbError $e ) {
			$key = ErrorCode::DB->value;
		}
		AdminPost::redirect( $back, $key );
	}

	private static function query_arg( string $url, string $name ): string {
		$args = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		return is_scalar( $args[ $name ] ?? null ) ? (string) $args[ $name ] : '';
	}

	public static function bulk( string $action, string $cap, array $calls, string $fallback, ?callable $before = null, ?callable $name = null, array $failures = array(), ?callable $archivable = null ): void {
		$request = Bulk::read( $action, $cap );
		$back    = AdminPost::back( $fallback );
		$op      = $request['op'];
		if ( ! isset( $calls[ $op ], self::VERBS[ $op ] ) || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		if ( null !== $before ) {
			$before( $request['ids'], $op );
		}
		$outcome = new BulkOutcome( $action );
		foreach ( $request['ids'] as $id ) {
			$label = static fn(): string => null === $name ? '' : (string) $name( $id );
			try {
				$calls[ $op ]( $id );
				$outcome->done( $id );
			} catch ( DomainError $e ) {
				$reason = is_string( $e->data['reason'] ?? null ) ? (string) $e->data['reason'] : '';
				if ( ErrorCode::IN_USE === $e->error ) {
					$uses = Uses::of_error( $e );
					$outcome->in_use( $id, '' !== $uses['name'] ? $uses['name'] : $label(), $uses['uses'] );
				} elseif ( ErrorCode::INVALID === $e->error && isset( $failures[ $reason ] ) ) {
					$outcome->failed( $id, $label(), self::failure( $failures[ $reason ], $e ) );
				} else {
					$outcome->failed( $id, $label(), $e->error->message() );
				}
			} catch ( DbError $e ) {
				$outcome->failed( $id, $label(), ErrorCode::DB->message() );
			}
		}
		$outcome->redirect( $back, self::VERBS[ $op ], Bulk::DELETE === $op && isset( $calls[ Bulk::ARCHIVE ] ) ? Bulk::ARCHIVE : '', $archivable );
	}

	private static function failure( callable|string $failure, DomainError $e ): string {
		if ( is_string( $failure ) ) {
			$notice = Notices::get( $failure );
			return null !== $notice && '' !== (string) $notice['message'] ? (string) $notice['message'] : $e->error->message();
		}
		return (string) $failure( $e );
	}
}
