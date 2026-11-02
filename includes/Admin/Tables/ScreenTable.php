<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\I18n\Fold;
use RoosterLMS\UI\BulkAction;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\ExportLink;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TableDefinition;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\TableSource;

defined( 'ABSPATH' ) || exit;

final class ScreenTable extends TableDefinition implements TableSource {

	public function __construct(
		private readonly string $table_id,
		private readonly array $cols,
		private readonly array $rows,
		private readonly array $opts = array()
	) {}

	public static function row_of( string|\Closure $html, array $sort = array(), string $search = '', array $filters = array() ): array {
		return array(
			'html'    => $html,
			'sort'    => $sort,
			'search'  => $search,
			'filters' => $filters,
		);
	}

	public function id(): string {
		return $this->table_id;
	}

	public function columns(): array {
		return $this->cols;
	}

	public function source(): TableSource {
		return $this;
	}

	public function filters(): array {
		return array_values( array_filter( (array) ( $this->opts['filters'] ?? array() ), static fn( $f ): bool => $f instanceof Filter ) );
	}

	public function search_label(): string {
		return (string) ( $this->opts['search'] ?? '' );
	}

	public function exports(): array {
		return array_values( array_filter( (array) ( $this->opts['exports'] ?? array() ), static fn( $e ): bool => $e instanceof ExportLink ) );
	}

	public function paging(): string {
		return empty( $this->opts['paged'] ) ? 'none' : 'offset';
	}

	public function mode(): string {
		return ! empty( $this->opts['paged'] ) || 'none' === ( $this->opts['mode'] ?? 'local' ) ? 'none' : 'local';
	}

	public function arg_prefix(): string {
		return (string) ( $this->opts['prefix'] ?? '' );
	}

	public function caption(): string {
		return (string) ( $this->opts['caption'] ?? '' );
	}

	public function show_caption(): bool {
		return ! empty( $this->opts['show_caption'] );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return parent::empty_text( true );
		}
		return isset( $this->opts['empty'] ) ? (string) $this->opts['empty'] : parent::empty_text( false );
	}

	public function bulk(): array {
		return array_values( array_filter( (array) ( $this->opts['bulk'] ?? array() ), static fn( $b ): bool => $b instanceof BulkAction ) );
	}

	public function bulk_fields(): array {
		$out = array();
		foreach ( (array) ( $this->opts['bulk_fields'] ?? array() ) as $name => $value ) {
			if ( is_string( $name ) && is_scalar( $value ) ) {
				$out[ $name ] = (string) $value;
			}
		}
		return $out;
	}

	public function table_class(): string {
		return (string) ( $this->opts['class'] ?? '' );
	}

	public function text_size(): ?bool {
		return isset( $this->opts['text_size'] ) ? (bool) $this->opts['text_size'] : null;
	}

	public function base_url(): string {
		return isset( $this->opts['base'] ) ? (string) $this->opts['base'] : parent::base_url();
	}

	public function can_view( int $user_id, array $context ): bool {
		$cap = (string) ( $this->opts['cap'] ?? '' );
		return '' === $cap || AdminTable::user_can( $user_id, $cap );
	}

	public function page( TableQuery $q ): TablePage {
		$needle = '' === trim( $q->search ) ? '' : Fold::fold( trim( $q->search ) );
		$rows   = array();
		foreach ( $this->rows as $row ) {
			$keep = true;
			foreach ( $this->filters() as $filter ) {
				$want = $q->filter( $filter->key );
				if ( is_array( $want ) ) {
					$keep = $keep && ( array() === $want || in_array( (string) ( $row['filters'][ $filter->key ] ?? '' ), $want, true ) );
				} elseif ( '' !== $want ) {
					$keep = $keep && (string) ( $row['filters'][ $filter->key ] ?? '' ) === $want;
				}
			}
			if ( $keep && '' !== $needle ) {
				$keep = str_contains( Fold::fold( (string) ( $row['search'] ?? '' ) ), $needle );
			}
			if ( $keep ) {
				$rows[] = $row;
			}
		}
		$key = $q->orderby;
		if ( '' !== $key ) {
			$keys = array();
			foreach ( $rows as $i => $row ) {
				$value      = $row['sort'][ $key ] ?? null;
				$keys[ $i ] = is_int( $value ) || is_float( $value ) ? $value : ( null === $value || '' === $value ? null : Fold::fold( (string) $value ) );
			}
			$desc  = 'desc' === $q->order;
			$order = array_keys( $rows );
			usort(
				$order,
				static function ( int $a, int $b ) use ( $keys, $desc ): int {
					$x = $keys[ $a ];
					$y = $keys[ $b ];
					if ( null === $x || null === $y ) {
						return null === $x && null === $y ? $a <=> $b : ( null === $x ? 1 : -1 );
					}
					$cmp = is_string( $x ) || is_string( $y ) ? strnatcmp( (string) $x, (string) $y ) : $x <=> $y;
					return 0 === $cmp ? $a <=> $b : ( $desc ? -$cmp : $cmp );
				}
			);
			$rows = array_map( static fn( int $i ): array => $rows[ $i ], $order );
		}
		$total = count( $rows );
		return new TablePage( 'offset' === $this->paging() ? array_slice( $rows, $q->offset(), $q->per_page ) : $rows, $total );
	}

	public function row( mixed $row ): string {
		$html = is_array( $row ) ? ( $row['html'] ?? null ) : null;
		if ( $html instanceof \Closure ) {
			$html = $html();
		}
		return is_string( $html ) ? $html : '';
	}
}
