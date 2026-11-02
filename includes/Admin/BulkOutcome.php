<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Uses;

defined( 'ABSPATH' ) || exit;

final class BulkOutcome {

	public const VERBS = array( 'archived', 'restored', 'deleted', 'trashed' );

	private array $done = array();

	private array $in_use = array();

	private array $failed = array();

	public function __construct( private readonly string $action = '' ) {}

	public function done( int $id ): void {
		$this->done[] = $id;
	}

	public function in_use( int $id, string $name, array $lines ): void {
		$this->in_use[ $id ] = array(
			'name'     => self::name_of( $id, $name ),
			'sentence' => Uses::sentence( $lines ),
		);
	}

	public function failed( int $id, string $name, string $message ): void {
		$this->failed[ $id ] = array(
			'name'     => self::name_of( $id, $name ),
			'sentence' => $message,
		);
	}

	public function apply( int $id, callable $call, string $name = '' ): bool {
		try {
			$call( $id );
		} catch ( DomainError $e ) {
			if ( ErrorCode::IN_USE === $e->error ) {
				$uses = Uses::of_error( $e );
				$this->in_use( $id, '' !== $name ? $name : $uses['name'], $uses['uses'] );
			} else {
				$this->failed( $id, $name, $e->error->message() );
			}
			return false;
		} catch ( DbError $e ) {
			$this->failed( $id, $name, ErrorCode::DB->message() );
			return false;
		}
		$this->done( $id );
		return true;
	}

	public function counts(): array {
		return array( count( $this->done ), count( $this->in_use ), count( $this->failed ) );
	}

	public function in_use_ids(): array {
		return array_keys( $this->in_use );
	}

	public function archive_url( string $op = Bulk::ARCHIVE, ?callable $archivable = null ): string {
		$ids = $this->in_use_ids();
		if ( null !== $archivable && '' !== $op ) {
			$ids = array_values( array_filter( $ids, static fn( int $id ): bool => true === (bool) $archivable( $id ) ) );
		}
		if ( '' === $this->action || '' === $op || array() === $ids ) {
			return '';
		}
		return add_query_arg(
			array(
				'action'   => rawurlencode( $this->action ),
				'rl_bulk'  => rawurlencode( $op ),
				'rl_ids'   => rawurlencode( implode( ',', $ids ) ),
				'_wpnonce' => wp_create_nonce( AdminPost::nonce_action( $this->action ) ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	public function finish( string $verb, string $archive_op = Bulk::ARCHIVE, ?callable $archivable = null ): array {
		if ( ! in_array( $verb, self::VERBS, true ) ) {
			_doing_it_wrong( __METHOD__, esc_html( 'Unknown bulk verb: use archived, restored, deleted or trashed.' ), '1.0.0' );
			$verb = 'deleted';
		}
		$key   = 'bulk_' . $verb;
		$items = array_values( array_merge( array_values( $this->in_use ), array_values( $this->failed ) ) );
		if ( array() !== $items ) {
			$url = $this->archive_url( $archive_op, $archivable );
			Notices::set_detail(
				$key,
				array(
					'items'        => $items,
					'action_url'   => $url,
					'action_label' => '' === $url ? '' : __( 'Archive these', 'rooster-lms' ),
				)
			);
		}
		return array( $key, array_values( $this->counts() ) );
	}

	public function redirect( string $url, string $verb, string $archive_op = Bulk::ARCHIVE, ?callable $archivable = null ): void {
		list( $key, $counts ) = $this->finish( $verb, $archive_op, $archivable );
		AdminPost::redirect( $url, $key, $counts );
	}

	private static function name_of( int $id, string $name ): string {
		return '' !== $name ? $name : '#' . $id;
	}
}
