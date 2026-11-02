<?php

namespace RoosterLMS\Blocks\Tables;

use RoosterLMS\Blocks\Request;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\UI\CountToken;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\TableDefinition;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\TableRequest;

defined( 'ABSPATH' ) || exit;

abstract class PortalTable extends TableDefinition {

	public function __construct( int $org_id = 0 ) {
		if ( $org_id > 0 ) {
			$this->context = array( 'org' => $org_id );
		}
	}

	public function org_id(): int {
		return (int) ( $this->context['org'] ?? 0 );
	}

	protected function scope(): OrgScope {
		return OrgScope::for_user( get_current_user_id() );
	}

	public function arg_prefix(): string {
		return 'rl_';
	}

	public function mode(): string {
		return 'router';
	}

	public function live_frame(): bool {
		return true;
	}

	protected function live_definition(): static {
		return $this;
	}

	public function live_host( array $attrs, string $token ): ?array {
		unset( $attrs );
		$d      = $this->live_definition();
		$q      = $d->request_query();
		$counts = CountToken::counts( $token, $d->id(), $d->context(), $q->hash() );
		if ( null !== $counts && isset( $counts['n'] ) && is_int( $counts['n'] ) && $counts['n'] >= 0 ) {
			$q = $q->with( array( 'known_total' => $counts['n'] ) );
		}
		return array(
			'html'   => DataTable::render( $d, $q ),
			'reload' => false,
		);
	}

	public function interactive(): string {
		return \RoosterLMS\Blocks\Interactivity::ORG_STORE;
	}

	public function search_transport(): string {
		return 'post';
	}

	public function per_page_options(): array {
		return array( 25, 50, 100, 200 );
	}

	public function base_url(): string {
		return Request::url();
	}

	public function request_query( array $defaults = array() ): TableQuery {
		$get  = TableRequest::args( $this ) + $defaults;
		$body = TableRequest::posted_search( $this );
		if ( array() === $body && '' !== Request::search_term() ) {
			$body = array( TableQuery::arg_names( $this )['search'] => Request::search_term() );
		}
		return TableQuery::from_args( $this, $get, $body );
	}
}
