<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\UI\TableDefinition;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\TableSource;

defined( 'ABSPATH' ) || exit;

abstract class AdminTable extends TableDefinition implements TableSource {

	abstract protected function slug(): string;

	protected function page_args(): array {
		return array();
	}

	public function base_url(): string {
		$url = AdminModule::page_url( $this->slug(), $this->page_args() );
		return '' !== $this->language() ? EditLanguage::keep( $url ) : $url;
	}

	public function screens(): array {
		return array( $this->slug() );
	}

	public function source(): TableSource {
		return $this;
	}

	protected function ctx( string $key ): int {
		return (int) ( $this->context[ $key ] ?? 0 );
	}

	private ?array $counted = null;

	protected function counted( TableQuery $q, int $rows, callable $count ): int {
		$total         = $q->known_total ?? ( 1 === $q->page && $rows < $q->per_page ? $rows : (int) $count() );
		$this->counted = array( $total, $q->filtered() );
		return $total;
	}

	public function total(): int {
		return null === $this->counted ? 0 : $this->counted[0];
	}

	public function found_nothing(): bool {
		return null !== $this->counted && 0 === $this->counted[0] && ! $this->counted[1];
	}

	public static function user_can( int $user_id, string $cap, ...$args ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.Capabilities.Undetermined -- one of the AdminModule / screen capability constants.
		return get_current_user_id() === $user_id ? current_user_can( $cap, ...$args ) : user_can( $user_id, $cap, ...$args );
	}
}
