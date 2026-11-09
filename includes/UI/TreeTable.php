<?php

namespace RoosterLMS\UI;

use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Language;

defined( 'ABSPATH' ) || exit;

final class TreeTable {

	public const BLOCK = 'rooster-lms-tree';

	public const MAX_LEVEL = 8;

	private static int $count = 0;

	public const PREFS_JS = '(function(f){try{var s=JSON.parse(f.getAttribute("data-rl-tree-config")),p=JSON.parse(window.localStorage.getItem("rooster-lms-table:"+s.id)||"{}"),t=f.querySelector("table");if(t&&Array.isArray(p.hide)){t.setAttribute("data-rl-hide",s.columns.filter(function(c){return c.hideable&&p.hide.indexOf(c.key)>-1;}).map(function(c){return c.index;}).join(" "));}}catch(e){}})(document.getElementById(%s));';

	private static array $scripts = array();

	public static function render( array $args ): string {
		Assets::enqueue_tree_table();
		$id      = isset( $args['id'] ) && '' !== $args['id'] ? sanitize_html_class( (string) $args['id'] ) : 'rooster-lms-tree-' . ( ++self::$count );
		$columns = self::columns( $args['columns'] ?? array() );
		$select  = ! empty( $args['select'] );
		$menu    = $args['menu'] ?? true;
		$rows    = self::normalise( $args['rows'] ?? array(), $columns );
		$facets  = array_filter( is_array( $args['facets'] ?? null ) ? $args['facets'] : array(), static fn( $v ): bool => null !== $v && '' !== $v && array() !== $v );
		$allowed = null;
		if ( array() !== $facets ) {
			list( $allowed, $opened ) = self::facet_rows( $rows, $facets );
			foreach ( $rows as $i => $r ) {
				if ( isset( $opened[ $r['id'] ] ) ) {
					$rows[ $i ]['open'] = true;
				}
			}
		}
		$tree = self::tree( $rows );
		$count  = array_values( array_filter( array_map( 'strval', (array) ( $args['count_kind'] ?? array() ) ), 'strlen' ) );
		$pages  = is_array( $args['pages'] ?? null ) && (int) ( $args['pages']['size'] ?? 0 ) > 0 && array() !== $count && Ui::kit_markup() ? $args['pages'] : null;
		$paging = null;
		if ( null !== $pages ) {
			$paging  = self::page_rows( $tree, $rows, $allowed, $count, (int) $pages['size'], (int) ( $pages['paged'] ?? 1 ) );
			$allowed = $paging['allowed'];
		}
		$kinds   = $args['kinds'] ?? array();
		$l10n    = array_merge( self::l10n(), array_map( 'strval', $args['l10n'] ?? array() ) );
		$counted = self::counted( $rows, $count );
		$offset  = $select ? 1 : 0;
		$config  = array(
			'id'      => $id,
			'columns' => array_map(
				static fn( array $c, int $i ): array => array(
					'key'      => $c['key'],
					'sticky'   => $c['sticky'],
					'edit'     => $c['edit'],
					'search'   => $c['search'],
					'class'    => $c['class'],
					'hideable' => $c['hideable'],
					'index'    => $i + 1 + $offset,
					'sort'     => $c['sort'],
				),
				$columns,
				array_keys( $columns )
			),
			'kinds'   => self::kinds( $kinds ),
			'actions' => self::actions_config( $args['actions'] ?? array() ),
			'rules'   => self::rules( $args['rules'] ?? array() ),
			'select'  => $select,
			'menu'    => (bool) $menu,
			'count'   => 1 < count( $count ) ? $count : (string) ( $count[0] ?? '' ),
			'kit'     => Ui::kit_markup(),
			'l10n'    => $l10n,
		);
		if ( array() !== $facets ) {
			$config['facets'] = (object) $facets;
		}
		if ( null !== $paging ) {
			$config['pages'] = array(
				'size'    => (int) $pages['size'],
				'paged'   => $paging['paged'],
				'chevron' => Pager::chevron(),
				'l10n'    => array(
					/* translators: 1: first row number, 2: last row number, 3: number of rows. */
					'summary' => __( 'Showing %1$s–%2$s of %3$s', 'rooster-lms' ),
					'label'   => __( 'Pages', 'rooster-lms' ),
					'prev'    => __( 'Previous page', 'rooster-lms' ),
					'next'    => __( 'Next page', 'rooster-lms' ),
					/* translators: %s: page number. */
					'page'    => __( 'Page %s', 'rooster-lms' ),
				),
			);
		}
		$sort = self::sort_args( $args['sort'] ?? null );
		if ( null !== $sort ) {
			$config['sort'] = array(
				'mode'  => $sort['mode'],
				'kinds' => $sort['kinds'],
			);
			if ( $sort['address'] ) {
				$config['sort'] += array(
					'address' => true,
					'key'     => $sort['key'],
					'dir'     => $sort['dir'],
					'none'    => $sort['none'],
				);
			}
		}
		if ( ! empty( $args['save'] ) ) {
			$config['save'] = self::user_locale( esc_url_raw( (string) $args['save'] ) );
		}
		if ( ! empty( $args['children'] ) ) {
			$marks              = array(
				'{id}'   => 'rl-tree-id-mark',
				'{kind}' => 'rl-tree-kind-mark',
			);
			$config['children'] = self::user_locale( strtr( esc_url_raw( strtr( (string) $args['children'], $marks ) ), array_flip( $marks ) ) );
		}
		if ( ! empty( $args['batch'] ) ) {
			$config['childrenMany'] = self::user_locale( esc_url_raw( (string) $args['batch'] ) );
		}
		if ( isset( $config['save'] ) || isset( $config['children'] ) || isset( $config['childrenMany'] ) ) {
			$config['nonce'] = is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '';
		}

		$search = $args['search'] ?? true;
		$html   = '<div class="' . esc_attr( trim( self::BLOCK . ' ' . (string) ( $args['class'] ?? '' ) ) ) . '" id="' . esc_attr( $id ) . '" data-rl-tree'
			. ' data-rl-tree-config="' . esc_attr( (string) wp_json_encode( $config ) ) . '">';
		$html  .= '<div class="' . self::BLOCK . '__card">';
		$html  .= '<div class="' . self::BLOCK . '__toolbar">';
		if ( false !== $search ) {
			$html .= self::search_field( $id, self::BLOCK, 'data-rl-tree', $l10n['searchLabel'], is_string( $search ) ? $search : $l10n['searchPlaceholder'] );
		}
		/* translators: %s: number of rows. */
		$html .= '<span class="' . self::BLOCK . '__count" data-rl-tree-count>' . esc_html( self::fill( 1 === $counted ? $l10n['countOne'] : $l10n['countMany'], array( Format::number( $counted ) ) ) ) . '</span>';
		if ( $select ) {
			$html .= '<span class="' . self::BLOCK . '__bulk" data-rl-tree-bulk hidden><span class="' . self::BLOCK . '__selected" data-rl-tree-selected></span>'
				. ( isset( $args['bulk'] ) ? wp_kses( (string) $args['bulk'], is_admin() ? Kses::admin() : Kses::front() ) : '' )
				. Ui::button(
					$l10n['clear'],
					'ghost',
					array(
						'size'               => 'sm',
						'data-rl-tree-clear' => true,
					)
				) . '</span>';
		}
		$scaled = ! empty( $args['text_size'] ) && ! empty( $args['id'] ) && Ui::kit_markup() && method_exists( '\Rooster\Admin\Ui', 'text_size_button' );
		$sizer  = $scaled ? \Rooster\Admin\Ui::text_size_button(
			$id . '-rows',
			array(
				'key'     => $id,
				'product' => 'rooster-lms',
				'size'    => 'md',
			)
		) : '';
		if ( $args['tools'] ?? true ) {
			$html .= self::expand_tools( self::BLOCK, 'data-rl-tree', $sizer );
		} elseif ( $scaled ) {
			$html .= '<span class="' . self::BLOCK . '__tools">' . $sizer . '</span>';
		}
		$hideable = array();
		foreach ( $columns as $i => $column ) {
			if ( $column['hideable'] ) {
				$hideable[] = array(
					'key'     => $column['key'],
					'label'   => $column['label'],
					'index'   => $i + 1 + $offset,
					'visible' => $column['visible'],
				);
			}
		}
		if ( array() !== $hideable ) {
			$html                .= '<div class="' . self::BLOCK . '__columns"><div class="' . ( Ui::kit_markup() ? 'rooster-admin-row' : 'rooster-lms-table__toolgroup' ) . '" data-rl-js="1">' . DataTable::columns_tool( $id, $hideable, count( array_filter( $columns, static fn( array $c ): bool => '' !== (string) $c['label'] ) ) - count( $hideable ) ) . '</div></div>';
			self::$scripts[ $id ] = $id;
		}
		$html .= '</div><div class="' . self::BLOCK . '__scroll">';
		$editable = array() !== array_filter( $rows, static fn( array $r ): bool => array() !== $r['edit'] );
		$hidden   = array();
		foreach ( $columns as $i => $column ) {
			if ( $column['hideable'] && ! $column['visible'] ) {
				$hidden[] = $i + 1 + $offset;
			}
		}
		$html .= '<table class="' . self::BLOCK . '__table" role="treegrid"' . ( $scaled ? ' id="' . esc_attr( $id . '-rows' ) . '" data-ra-text-size="' . (int) \Rooster\Admin\Ui::text_size( $id, 'rooster-lms' ) . '"' : '' ) . ( $editable ? '' : ' aria-readonly="true"' ) . ( $select ? ' aria-multiselectable="true"' : '' ) . ( array() !== $hideable ? ' data-rl-hide="' . esc_attr( implode( ' ', $hidden ) ) . '"' : '' ) . ' data-ra-legacy-table="tree: a hierarchy with lazy children and kinds">'
			. '<caption class="screen-reader-text">' . esc_html( (string) ( $args['caption'] ?? '' ) ) . '</caption>';
		$html .= self::head( $columns, $select, (bool) $menu, $l10n, $sort ) . '<tbody>';
		$first = true;
		self::walk(
			$tree,
			'',
			1,
			true,
			static function ( array $row, int $level, int $pos, int $size, bool $shown, bool $loaded, int $kids ) use ( &$html, &$first, $columns, $kinds, $select, $menu, $l10n, $editable, $allowed ): void {
				$shown = $shown && ( null === $allowed || isset( $allowed[ $row['id'] ] ) );
				$at    = array(
					'level'  => $level,
					'pos'    => $pos,
					'size'   => $size,
					'shown'  => $shown,
					'loaded' => $loaded,
					'kids'   => $kids,
					'focus'  => $first && $shown,
					'grid'   => $editable,
				);
				$html .= self::row( $row, $at, $columns, $kinds, $select, (bool) $menu, $l10n );
				if ( $shown ) {
					$first = false;
				}
			}
		);
		$html .= '</tbody></table>';
		if ( false === strpos( $html, self::BLOCK . '__grip"' ) ) {
			$html = str_replace( '<table class="' . self::BLOCK . '__table"', '<table class="' . self::BLOCK . '__table is-static"', $html );
		}
		$words = array() === $rows ? $l10n['empty'] : $l10n['noMatch'];
		$shown = array() === $rows ? '' : ' hidden';
		if ( Ui::kit_markup() ) {
			$parts = preg_split( '/(?<=[.!?])\s/u', $words, 2 );
			$html .= '<div class="' . self::BLOCK . '__empty" data-rl-tree-empty' . $shown . '>' . Ui::empty_state( (string) ( $parts[0] ?? $words ), (string) ( $parts[1] ?? '' ) ) . '</div>';
		} else {
			$html .= '<p class="' . self::BLOCK . '__empty" data-rl-tree-empty' . $shown . '>' . esc_html( $words ) . '</p>';
		}
		$html .= '</div>';
		if ( null !== $paging ) {
			$html .= '<div class="' . self::BLOCK . '__pages" data-rl-tree-pager>' . Pager::with_summary( $paging['paged'], (int) $pages['size'], $paging['on_page'], $paging['matched'], $pages['url'] ?? static fn( int $n ): string => (string) add_query_arg( 'paged', $n > 1 ? $n : false ) ) . '</div>';
		}
		$html .= '</div>';
		$html .= '<p class="screen-reader-text" data-rl-tree-live role="status" aria-live="polite"></p>';
		$html .= '<div class="' . self::BLOCK . '__toasts" data-rl-tree-toasts></div>';
		return $html . '</div>';
	}

	public static function print_scripts(): void {
		$ids           = self::$scripts;
		self::$scripts = array();
		foreach ( $ids as $id ) {
			wp_print_inline_script_tag( sprintf( self::PREFS_JS, wp_json_encode( $id ) ) );
		}
	}

	public static function rows_json( array $rows, array $columns ): array {
		$columns = self::columns( $columns );
		$out     = array();
		foreach ( self::normalise( $rows, $columns, false ) as $row ) {
			$cells = array();
			foreach ( $row['cells'] as $key => $cell ) {
				$cells[ $key ] = is_array( $cell )
					? array_filter(
						array(
							'html' => isset( $cell['html'] ) ? wp_kses( (string) $cell['html'], is_admin() ? Kses::admin() : Kses::front() ) : esc_html( (string) ( $cell['text'] ?? '' ) ),
							'sort' => isset( $cell['sort'] ) && is_scalar( $cell['sort'] ) ? (string) $cell['sort'] : null,
						),
						static fn( $v ): bool => null !== $v
					)
					: $cell;
			}
			$item = array(
				'id'      => $row['id'],
				'kind'    => $row['kind'],
				'title'   => $row['title'],
				'cells'   => $cells,
				'movable' => $row['movable'],
				'lazy'    => $row['lazy'],
				'count'   => $row['count'],
			);
			if ( null !== $row['parent'] ) {
				$item['parent'] = $row['parent'];
			}
			foreach ( array( 'href', 'search', 'class' ) as $key ) {
				if ( '' !== $row[ $key ] ) {
					$item[ $key ] = 'href' === $key ? esc_url_raw( $row[ $key ] ) : $row[ $key ];
				}
			}
			if ( array() !== $row['edit'] ) {
				$item['edit'] = $row['edit'];
			}
			if ( array() !== $row['actions'] ) {
				$item['actions'] = $row['actions'];
			}
			if ( ! $row['selectable'] ) {
				$item['selectable'] = false;
			}
			if ( $row['open'] ) {
				$item['open'] = true;
			}
			if ( array() !== $row['data'] ) {
				$item['data'] = $row['data'];
			}
			if ( null !== $row['lang'] ) {
				$item['lang'] = $row['lang'];
			}
			if ( array() !== $row['facets'] ) {
				$item['facets'] = $row['facets'];
			}
			if ( array() !== $row['sort'] ) {
				$item['sort'] = $row['sort'];
			}
			if ( '' !== $row['icon'] ) {
				$item['icon'] = array(
					'kind' => $row['icon'],
					'html' => KindIcon::svg( $row['icon'] ),
				);
			}
			$out[] = $item;
		}
		return $out;
	}

	public static function user_locale( string $url ): string {
		if ( '' === $url || ! is_admin() || str_contains( $url, '_locale=' ) ) {
			return $url;
		}
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . '_locale=user';
	}

	public static function search_field( string $id, string $block, string $attr, string $label, string $placeholder ): string {
		if ( Ui::kit_markup() ) {
			return '<div class="' . esc_attr( $block ) . '__search"><label class="screen-reader-text" for="' . esc_attr( $id ) . '-search">' . esc_html( $label ) . '</label>'
				. '<span class="rooster-admin-inputwrap">' . \Rooster\Admin\Icons::svg( 'search', 15, 'rooster-admin-inputwrap__icon' )
				. '<input type="search" class="rooster-admin-input" id="' . esc_attr( $id ) . '-search" placeholder="' . esc_attr( $placeholder ) . '" autocomplete="off" ' . esc_attr( $attr ) . '-search /></span></div>';
		}
		return '<div class="' . esc_attr( $block ) . '__search"><label class="screen-reader-text" for="' . esc_attr( $id ) . '-search">' . esc_html( $label ) . '</label>'
			. '<svg class="' . esc_attr( $block ) . '__search-icon" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><circle cx="7" cy="7" r="4.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M10.5 10.5 14 14" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>'
			. '<input type="search" class="rooster-lms-input" id="' . esc_attr( $id ) . '-search" placeholder="' . esc_attr( $placeholder ) . '" autocomplete="off" ' . esc_attr( $attr ) . '-search></div>';
	}

	public static function expand_tools( string $block, string $attr, string $lead = '' ): string {
		if ( Ui::kit_markup() ) {
			return '<span class="' . esc_attr( $block ) . '__tools">' . $lead
				. Ui::button( __( 'Expand all', 'rooster-lms' ), 'outline', array( $attr . '-expand' => '1' ) )
				. Ui::button( __( 'Collapse all', 'rooster-lms' ), 'outline', array( $attr . '-expand' => '0' ) )
				. '</span>';
		}
		return '<span class="' . esc_attr( $block ) . '__tools">'
			. '<button type="button" class="rooster-lms-button rooster-lms-button--outline" ' . esc_attr( $attr ) . '-expand="1">' . esc_html__( 'Expand all', 'rooster-lms' ) . '</button>'
			. '<button type="button" class="rooster-lms-button rooster-lms-button--outline" ' . esc_attr( $attr ) . '-expand="0">' . esc_html__( 'Collapse all', 'rooster-lms' ) . '</button>'
			. '</span>';
	}

	public static function chevron( string $css_class ): string {
		return '<svg class="' . esc_attr( $css_class ) . '" viewBox="0 0 16 16" width="14" height="14" aria-hidden="true" focusable="false"><path d="M6 3.5 10.5 8 6 12.5" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>';
	}

	public static function l10n(): array {
		return array(
			/* translators: 1: column name, 2: "ascending" or "descending". */
			'sortedBy'          => __( 'Sorted by %1$s, %2$s.', 'rooster-lms' ),
			'ascending'         => __( 'ascending', 'rooster-lms' ),
			'descending'        => __( 'descending', 'rooster-lms' ),
			'manualOrder'       => __( 'The order you set is back.', 'rooster-lms' ),
			'sortedNoMove'      => __( 'Click the sorted column until the order you set is back to move rows.', 'rooster-lms' ),
			'searchLabel'       => __( 'Search the rows', 'rooster-lms' ),
			'searchPlaceholder' => __( 'Search…', 'rooster-lms' ),
			/* translators: %s: number of rows. */
			'countOne'          => _n( '%s row', '%s rows', 1, 'rooster-lms' ),
			/* translators: %s: number of rows. */
			'countMany'         => _n( '%s row', '%s rows', 2, 'rooster-lms' ),
			/* translators: 1: rows found, 2: rows in all. */
			'countSome'         => __( '%1$s of %2$s rows', 'rooster-lms' ),
			'empty'             => __( 'Nothing here yet.', 'rooster-lms' ),
			'noMatch'           => __( 'Nothing matches the search.', 'rooster-lms' ),
			'actions'           => __( 'Actions', 'rooster-lms' ),
			/* translators: %s: row title. */
			'actionsFor'        => __( 'Actions for %s', 'rooster-lms' ),
			'newTab'            => __( '(opens in a new tab)', 'rooster-lms' ),
			/* translators: %s: row title. */
			'rowsUnder'         => __( 'Rows under %s', 'rooster-lms' ),
			/* translators: %s: row title. */
			'grip'              => __( 'Move %s: drag, or press Alt with the up or down arrow', 'rooster-lms' ),
			/* translators: %s: row title. */
			'select'            => __( 'Select %s', 'rooster-lms' ),
			'selectAll'         => __( 'Select all rows shown', 'rooster-lms' ),
			/* translators: %s: number of selected rows. */
			'selectedOne'       => _n( '%s row selected', '%s rows selected', 1, 'rooster-lms' ),
			/* translators: %s: number of selected rows. */
			'selectedMany'      => _n( '%s row selected', '%s rows selected', 2, 'rooster-lms' ),
			'clear'             => __( 'Clear selection', 'rooster-lms' ),
			'rename'            => __( 'Rename', 'rooster-lms' ),
			'moveUp'            => __( 'Move up', 'rooster-lms' ),
			'moveDown'          => __( 'Move down', 'rooster-lms' ),
			'moveTo'            => __( 'Move to…', 'rooster-lms' ),
			/* translators: %s: row title. */
			'moveTitle'         => __( 'Move “%s”', 'rooster-lms' ),
			'destination'       => __( 'Destination', 'rooster-lms' ),
			'position'          => __( 'Position', 'rooster-lms' ),
			'topLevel'          => __( 'Top level', 'rooster-lms' ),
			'move'              => __( 'Move', 'rooster-lms' ),
			'cancel'            => __( 'Cancel', 'rooster-lms' ),
			'nowhere'           => __( 'There is nowhere else this row can go.', 'rooster-lms' ),
			/* translators: 1: row title, 2: new position, 3: rows in that place, 4: the parent row's title. */
			'moved'             => __( 'Moved “%1$s” to position %2$s of %3$s in “%4$s”.', 'rooster-lms' ),
			/* translators: 1: row title, 2: new position, 3: rows at the top level. */
			'movedTop'          => __( 'Moved “%1$s” to position %2$s of %3$s.', 'rooster-lms' ),
			/* translators: 1: old text, 2: new text. */
			'renamed'           => __( 'Renamed “%1$s” to “%2$s”.', 'rooster-lms' ),
			/* translators: %s: row title. */
			'editLabel'         => __( 'Edit “%s”', 'rooster-lms' ),
			'undo'              => __( 'Undo', 'rooster-lms' ),
			'undone'            => __( 'Undone.', 'rooster-lms' ),
			'close'             => __( 'Close', 'rooster-lms' ),
			'saving'            => __( 'Saving…', 'rooster-lms' ),
			/* translators: %s: the reason the server gave. */
			'failedMove'        => __( 'Not saved: %s The row is back where it was.', 'rooster-lms' ),
			/* translators: %s: the reason the server gave. */
			'failedEdit'        => __( 'Not saved: %s The previous text is back.', 'rooster-lms' ),
			'noAnswer'          => __( 'The site did not answer.', 'rooster-lms' ),
			'loading'           => __( 'Loading…', 'rooster-lms' ),
			/* translators: 1: row title, 2: the reason. */
			'loadFailed'        => __( 'The rows under “%1$s” did not load: %2$s', 'rooster-lms' ),
			'retry'             => __( 'Try again', 'rooster-lms' ),
			/* translators: %s: row title. */
			'locked'            => __( '“%s” cannot be moved.', 'rooster-lms' ),
			'cycle'             => __( 'A row cannot go inside itself.', 'rooster-lms' ),
			/* translators: %s: row title. */
			'kind'              => __( '“%s” cannot go there.', 'rooster-lms' ),
			/* translators: %s: row title. */
			'parent'            => __( '“%s” can only change places within its group.', 'rooster-lms' ),
			/* translators: %s: row title. */
			'unloaded'          => __( 'Open “%s” first.', 'rooster-lms' ),
			/* translators: %s: row title. */
			'first'             => __( '“%s” is already first.', 'rooster-lms' ),
			/* translators: %s: row title. */
			'last'              => __( '“%s” is already last.', 'rooster-lms' ),
		);
	}

	private static function fill( string $template, array $values ): string {
		$next = 0;
		return (string) preg_replace_callback(
			'/%(?:(\d+)\$)?[sd]/',
			static function ( array $m ) use ( $values, &$next ): string {
				$value = isset( $m[1] ) && '' !== $m[1] ? ( $values[ (int) $m[1] - 1 ] ?? null ) : ( $values[ $next++ ] ?? null );
				return null === $value ? $m[0] : (string) $value;
			},
			$template
		);
	}

	private static function columns( array $columns ): array {
		$out = array();
		foreach ( $columns as $column ) {
			if ( ! is_array( $column ) || ! isset( $column['key'] ) ) {
				continue;
			}
			$hideable = array() !== $out && ! empty( $column['hideable'] ) && '' !== (string) ( $column['label'] ?? '' );
			$sort     = in_array( $column['sort'] ?? '', array( 'text', 'number', 'date' ), true ) ? (string) $column['sort'] : '';
			$class    = isset( $column['class'] ) ? sanitize_html_class( (string) $column['class'] ) : '';
			if ( 'number' === $sort && 'is-number' !== $class ) {
				$class = trim( $class . ' is-number' );
			}
			$out[] = array(
				'key'      => sanitize_key( (string) $column['key'] ),
				'label'    => (string) ( $column['label'] ?? '' ),
				'sticky'   => ! empty( $column['sticky'] ),
				'edit'     => ! empty( $column['edit'] ),
				'search'   => array() === $out || ! empty( $column['search'] ),
				'class'    => $class,
				'hideable' => $hideable,
				'visible'  => ! $hideable || ! isset( $column['visible'] ) || (bool) $column['visible'],
				'sort'     => $sort,
			);
		}
		if ( array() === $out ) {
			$out[] = array(
				'key'      => 'title',
				'label'    => '',
				'sticky'   => false,
				'edit'     => false,
				'search'   => true,
				'class'    => '',
				'hideable' => false,
				'visible'  => true,
				'sort'     => '',
			);
		}
		return $out;
	}

	private static function sort_args( $sort ): ?array {
		if ( ! is_array( $sort ) ) {
			return null;
		}
		return array(
			'mode'    => 'server' === ( $sort['mode'] ?? '' ) ? 'server' : 'client',
			'kinds'   => array_values( array_map( 'sanitize_key', array_filter( (array) ( $sort['kinds'] ?? array() ), 'is_string' ) ) ),
			'key'     => sanitize_key( (string) ( $sort['key'] ?? '' ) ),
			'dir'     => 'desc' === ( $sort['dir'] ?? '' ) ? 'desc' : 'asc',
			'url'     => (string) ( $sort['url'] ?? '' ),
			'address' => 'server' !== ( $sort['mode'] ?? '' ) && ! empty( $sort['address'] ),
			'none'    => ! empty( $sort['none'] ),
		);
	}

	private static function normalise( array $rows, array $columns, bool $root = true ): array {
		$edit = array();
		foreach ( $columns as $column ) {
			if ( $column['edit'] ) {
				$edit[] = $column['key'];
			}
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['id'] ) || '' === (string) $row['id'] ) {
				continue;
			}
			$fields = isset( $row['edit'] ) ? ( false === $row['edit'] ? array() : array_values( array_intersect( array_map( 'strval', (array) $row['edit'] ), array_column( $columns, 'key' ) ) ) ) : $edit;
			$data   = array();
			foreach ( (array) ( $row['data'] ?? array() ) as $key => $value ) {
				$key = sanitize_key( (string) $key );
				if ( '' !== $key && is_scalar( $value ) ) {
					$data[ $key ] = (string) $value;
				}
			}
			$actions = array();
			foreach ( (array) ( $row['actions'] ?? array() ) as $action ) {
				if ( is_array( $action ) && isset( $action['id'], $action['label'] ) ) {
					$actions[] = self::action( $action );
				}
			}
			$out[] = array(
				'id'         => (string) $row['id'],
				'parent'     => isset( $row['parent'] ) && '' !== (string) $row['parent'] && '0' !== (string) $row['parent'] ? (string) $row['parent'] : ( $root ? '' : null ),
				'kind'       => sanitize_key( (string) ( $row['kind'] ?? 'row' ) ),
				'title'      => (string) ( $row['title'] ?? '' ),
				'href'       => (string) ( $row['href'] ?? '' ),
				'cells'      => (array) ( $row['cells'] ?? array() ),
				'movable'    => ! empty( $row['movable'] ),
				'lazy'       => ! empty( $row['lazy'] ),
				'count'      => max( 0, (int) ( $row['count'] ?? 0 ) ),
				'open'       => ! empty( $row['open'] ),
				'edit'       => $fields,
				'actions'    => $actions,
				'selectable' => ! isset( $row['selectable'] ) || (bool) $row['selectable'],
				'search'     => (string) ( $row['search'] ?? '' ),
				'class'      => isset( $row['class'] ) ? implode( ' ', array_map( 'sanitize_html_class', (array) preg_split( '/\s+/', (string) $row['class'], -1, PREG_SPLIT_NO_EMPTY ) ) ) : '',
				'data'       => $data,
				'facets'     => is_array( $row['facets'] ?? null ) ? array_map( static fn( $v ): array => array_values( array_map( 'strval', (array) $v ) ), $row['facets'] ) : array(),
				'sort'       => is_array( $row['sort'] ?? null ) ? array_filter( $row['sort'], 'is_scalar' ) : array(),
				'lang'       => is_array( $row['lang'] ?? null ) && '' !== (string) ( $row['lang']['code'] ?? '' )
					? array(
						'code' => (string) $row['lang']['code'],
						'tip'  => (string) ( $row['lang']['tip'] ?? '' ),
					)
					: null,
				'icon'       => is_string( $row['icon'] ?? null ) && '' !== $row['icon'] ? KindIcon::kind( sanitize_key( $row['icon'] ) ) : '',
			);
		}
		return $out;
	}

	private static function action( array $action ): array {
		$out = array(
			'id'    => sanitize_key( (string) $action['id'] ),
			'label' => (string) $action['label'],
		);
		if ( ! empty( $action['href'] ) ) {
			$out['href'] = esc_url_raw( (string) $action['href'] );
			if ( 'view' === $out['id'] || ! empty( $action['blank'] ) ) {
				$out['blank'] = true;
			}
		}
		if ( ! empty( $action['danger'] ) ) {
			$out['danger'] = true;
		}
		return $out;
	}

	private static function actions_config( array $actions ): array {
		$out = array();
		foreach ( $actions as $kind => $list ) {
			foreach ( (array) $list as $action ) {
				if ( is_array( $action ) && isset( $action['id'], $action['label'] ) ) {
					$out[ sanitize_key( (string) $kind ) ][] = self::action( $action );
				}
			}
		}
		return $out;
	}

	private static function rules( array $rules ): array {
		$out = array();
		foreach ( $rules as $kind => $rule ) {
			$rule                                  = (array) $rule;
			$out[ sanitize_key( (string) $kind ) ] = array(
				'parents' => array_values( array_map( static fn( $k ): string => sanitize_key( (string) $k ), (array) ( $rule['parents'] ?? array() ) ) ),
				'across'  => ! empty( $rule['across'] ),
			);
		}
		return $out;
	}

	private static function kinds( array $kinds ): array {
		$out = array();
		foreach ( $kinds as $kind => $def ) {
			$def = (array) $def;
			if ( isset( $def['count'][0], $def['count'][1] ) ) {
				$out[ sanitize_key( (string) $kind ) ] = array( 'count' => array( (string) $def['count'][0], (string) $def['count'][1] ) );
			}
		}
		return $out;
	}

	private static function counted( array $rows, array $kinds ): int {
		if ( array() === $kinds ) {
			return count( $rows );
		}
		return count( array_filter( $rows, static fn( array $r ): bool => in_array( $r['kind'], $kinds, true ) ) );
	}

	private static function tree( array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			$ids[ $row['id'] ] = $row['parent'];
		}
		$out = array( '' => array() );
		foreach ( $rows as $row ) {
			$parent = $row['parent'];
			if ( '' !== $parent && ( ! isset( $ids[ $parent ] ) || self::loops( $row['id'], $ids ) ) ) {
				$parent        = '';
				$row['parent'] = '';
			}
			$out[ $parent ][] = $row;
		}
		return $out;
	}

	private static function loops( string $id, array $ids ): bool {
		$seen = array( $id => true );
		$at   = $ids[ $id ] ?? '';
		while ( '' !== $at && isset( $ids[ $at ] ) ) {
			if ( isset( $seen[ $at ] ) ) {
				return true;
			}
			$seen[ $at ] = true;
			$at          = $ids[ $at ];
		}
		return false;
	}

	private static function walk( array $tree, string $parent_id, int $level, bool $shown, callable $visit, array &$seen = array() ): void {
		$list = $tree[ $parent_id ] ?? array();
		$size = count( $list );
		foreach ( $list as $i => $row ) {
			if ( isset( $seen[ $row['id'] ] ) ) {
				continue;
			}
			$seen[ $row['id'] ] = true;
			$kids               = count( $tree[ $row['id'] ] ?? array() );
			$visit( $row, $level, $i + 1, $size, $shown, $kids > 0 || ! $row['lazy'], $kids );
			if ( $kids > 0 ) {
				self::walk( $tree, $row['id'], $level + 1, $shown && $row['open'], $visit, $seen );
			}
		}
	}

	private static function head( array $columns, bool $select, bool $menu, array $l10n, ?array $sort = null ): string {
		$sticky = self::sticky_classes( $columns, $select );
		$kit    = Ui::kit_markup();
		$th     = $kit ? ' rooster-admin-table__th' : '';
		$html   = '<thead><tr>';
		if ( $select ) {
			$html .= '<th scope="col" class="' . esc_attr( trim( self::BLOCK . '__select ' . $sticky['select'] . ( $kit ? $th . ' is-check' : '' ) ) ) . '"><input type="checkbox" class="' . self::BLOCK . '__check" data-rl-tree-check-all aria-label="' . esc_attr( $l10n['selectAll'] ) . '"></th>';
		}
		foreach ( $columns as $i => $column ) {
			$label = esc_html( $column['label'] );
			$aria  = '';
			if ( null !== $sort && '' !== $column['sort'] && '' !== $column['label'] ) {
				$current = ( 'server' === $sort['mode'] || $sort['address'] ) && $sort['key'] === $column['key'];
				$aria    = ' aria-sort="' . ( $current ? ( 'desc' === $sort['dir'] ? 'descending' : 'ascending' ) : 'none' ) . '"';
				$icon    = $kit ? DataTable::sort_chevron() : '<span class="' . self::BLOCK . '__sort-icon" aria-hidden="true"></span>';
				$link    = $kit ? 'rooster-admin-table__sort' : self::BLOCK . '__sort';
				if ( 'server' === $sort['mode'] ) {
					$href  = add_query_arg(
						array(
							'orderby' => $column['key'],
							'order'   => $current && 'asc' === $sort['dir'] ? 'desc' : 'asc',
						),
						'' !== $sort['url'] ? $sort['url'] : remove_query_arg( array( 'orderby', 'order', 'paged' ) )
					);
					$label = '<a class="' . $link . '" href="' . esc_url( $href ) . '">' . $label . $icon . '</a>';
				} else {
					$label = '<button type="button" class="' . $link . '" data-rl-tree-sort="' . esc_attr( $column['key'] ) . '">' . $label . $icon . '</button>';
				}
			}
			$html .= '<th scope="col" class="' . esc_attr( self::classes( self::BLOCK . '__' . ( 0 === $i ? 'title' : 'col' ), $column['class'], $sticky[ $i ] . $th ) ) . '" data-col="' . esc_attr( $column['key'] ) . '"' . $aria . '>' . $label . '</th>';
		}
		if ( $menu ) {
			$html .= '<th scope="col" class="' . self::BLOCK . '__actions' . ( $kit ? $th . ' is-actions' : '' ) . '"><span class="screen-reader-text">' . esc_html( $l10n['actions'] ) . '</span></th>';
		}
		return $html . '</tr></thead>';
	}

	private static function sticky_classes( array $columns, bool $select ): array {
		$out   = array( 'select' => '' );
		$n     = 0;
		$last  = null;
		$still = true;
		foreach ( $columns as $i => $column ) {
			$out[ $i ] = '';
			if ( ! $still || ! $column['sticky'] ) {
				$still = false;
				continue;
			}
			if ( 0 === $i && $select ) {
				$out['select'] = 'is-sticky is-sticky-' . ( ++$n );
				$last          = 'select';
			}
			$out[ $i ] = 'is-sticky is-sticky-' . ( ++$n );
			$last      = $i;
		}
		if ( null !== $last ) {
			$out[ $last ] .= ' is-sticky-last';
		}
		return $out;
	}

	private static function row( array $row, array $at, array $columns, array $kinds, bool $select, bool $menu, array $l10n ): string {
		$b          = self::BLOCK;
		$sticky     = self::sticky_classes( $columns, $select );
		$children   = $at['loaded'] ? $at['kids'] : $row['count'];
		$expandable = $children > 0;
		$open       = $expandable && $row['open'] && $at['loaded'];
		$title      = $row['title'];
		$attr       = ' data-rl-tree-row data-id="' . esc_attr( $row['id'] ) . '" data-parent="' . esc_attr( (string) $row['parent'] ) . '" data-kind="' . esc_attr( $row['kind'] ) . '"';
		if ( $row['movable'] ) {
			$attr .= ' data-movable="1"';
		}
		if ( ! $at['loaded'] ) {
			$attr .= ' data-lazy="1"';
		}
		if ( $row['count'] > 0 ) {
			$attr .= ' data-count="' . (int) $row['count'] . '"';
		}
		if ( array() !== $row['edit'] ) {
			$attr .= ' data-edit="' . esc_attr( implode( ',', $row['edit'] ) ) . '"';
		}
		if ( array() !== $row['actions'] ) {
			$attr .= ' data-actions="' . esc_attr( (string) wp_json_encode( $row['actions'] ) ) . '"';
		}
		if ( '' !== $row['search'] ) {
			$attr .= ' data-search="' . esc_attr( $row['search'] ) . '"';
		}
		foreach ( $row['data'] as $key => $value ) {
			$attr .= ' data-x-' . esc_attr( $key ) . '="' . esc_attr( $value ) . '"';
		}
		if ( array() !== ( $row['facets'] ?? array() ) ) {
			$attr .= ' data-ra-f="' . esc_attr( (string) wp_json_encode( (object) $row['facets'], JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG ) ) . '"';
		}
		if ( array() !== ( $row['sort'] ?? array() ) ) {
			$attr .= ' data-ra-s="' . esc_attr( (string) wp_json_encode( (object) $row['sort'], JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG ) ) . '"';
		}
		$level = max( 1, $at['level'] );
		$html  = '<tr class="' . esc_attr( trim( $b . '__row is-' . $row['kind'] . ' ' . $row['class'] ) ) . '"' . $attr
			. ' aria-level="' . $level . '" aria-setsize="' . (int) $at['size'] . '" aria-posinset="' . (int) $at['pos'] . '"'
			. ( $expandable ? ' aria-expanded="' . ( $open ? 'true' : 'false' ) . '"' : '' )
			. ( $select && $row['selectable'] ? ' aria-selected="false"' : '' )
			. ' tabindex="' . ( $at['focus'] ? '0' : '-1' ) . '"' . ( $at['shown'] ? '' : ' hidden' ) . '>';
		if ( $select ) {
			$html .= '<td class="' . esc_attr( trim( $b . '__select ' . $sticky['select'] ) ) . '">'
				. ( $row['selectable'] ? '<input type="checkbox" class="' . $b . '__check" data-rl-tree-check tabindex="-1" aria-label="' . esc_attr( self::fill( $l10n['select'], array( $title ) ) ) . '">' : '' )
				. '</td>';
		}
		foreach ( $columns as $i => $column ) {
			$classes = self::classes( $b . '__' . ( 0 === $i ? 'title' : 'cell' ), $column['class'], $sticky[ $i ] );
			$fixed   = ! empty( $at['grid'] ) && ! in_array( $column['key'], $row['edit'], true ) ? ' aria-readonly="true"' : '';
			if ( 0 === $i ) {
				$html .= '<th scope="row" class="' . esc_attr( $classes ) . '" data-col="' . esc_attr( $column['key'] ) . '"' . $fixed . '><span class="' . $b . '__in is-level-' . min( self::MAX_LEVEL, $level ) . '">';
				$html .= $row['movable']
					? '<button type="button" class="' . $b . '__grip" data-rl-tree-grip tabindex="-1" aria-label="' . esc_attr( self::fill( $l10n['grip'], array( $title ) ) ) . '">' . self::grip() . '</button>'
					: '<span class="' . $b . '__grip-space" aria-hidden="true"></span>';
				$html .= $expandable
					? '<button type="button" class="' . $b . '__toggle" data-rl-tree-toggle tabindex="-1" aria-label="' . esc_attr( self::fill( $l10n['rowsUnder'], array( $title ) ) ) . '">' . self::chevron( $b . '__chevron' ) . '</button>'
					: '<span class="' . $b . '__toggle-space" aria-hidden="true"></span>';
				$label = '' !== $row['href'] ? '<a href="' . esc_url( $row['href'] ) . '" tabindex="-1">' . esc_html( $title ) . '</a>' : esc_html( $title );
				$lang  = $row['lang'];
				if ( '' !== $row['icon'] ) {
					$html .= KindIcon::html( $row['icon'] );
				}
				$html .= '<span class="' . $b . '__label" data-rl-tree-label data-field="' . esc_attr( $column['key'] ) . '"' . ( null !== $lang ? ' lang="' . esc_attr( $lang['code'] ) . '"' : '' ) . '>' . $label . '</span>';
				$badge = Ui::kit_markup() ? 'rooster-admin-badge is-mono is-sm ' : 'rooster-lms-badge rooster-lms-badge--sm ';
				if ( null !== $lang ) {
					$code  = esc_html( strtoupper( Language::primary( $lang['code'] ) ) );
					$html .= Ui::kit_markup()
						? '<span class="' . $badge . $b . '__badge" data-ra-tip="' . esc_attr( $lang['tip'] ) . '"><span aria-hidden="true">' . $code . '</span><span class="screen-reader-text">' . esc_html( $lang['tip'] ) . '</span></span>'
						: '<span class="' . $badge . $b . '__badge" title="' . esc_attr( $lang['tip'] ) . '">' . $code . '</span>';
				}
				$noun = $kinds[ $row['kind'] ]['count'] ?? null;
				if ( $expandable && is_array( $noun ) && isset( $noun[0], $noun[1] ) ) {
					$html .= '<span class="' . $badge . $b . '__badge" data-rl-tree-badge>' . esc_html( self::fill( 1 === $children ? (string) $noun[0] : (string) $noun[1], array( Format::number( $children ) ) ) ) . '</span>';
				}
				$html .= '</span></th>';
				continue;
			}
			$cell  = $row['cells'][ $column['key'] ] ?? '';
			$by    = is_array( $cell ) && isset( $cell['sort'] ) && is_scalar( $cell['sort'] ) ? ' data-sort="' . esc_attr( (string) $cell['sort'] ) . '"' : '';
			$html .= '<td class="' . esc_attr( $classes ) . '" data-col="' . esc_attr( $column['key'] ) . '"' . $fixed . $by . '>';
			if ( is_array( $cell ) && ! isset( $cell['html'] ) ) {
				$html .= esc_html( (string) ( $cell['text'] ?? '' ) );
			} elseif ( is_array( $cell ) ) {
				$html .= wp_kses( (string) ( $cell['html'] ?? '' ), is_admin() ? Kses::admin() : Kses::front() );
			} elseif ( in_array( $column['key'], $row['edit'], true ) ) {
				$html .= '<span class="' . $b . '__text" data-rl-tree-text data-field="' . esc_attr( $column['key'] ) . '">' . esc_html( (string) $cell ) . '</span>';
			} else {
				$html .= esc_html( (string) $cell );
			}
			$html .= '</td>';
		}
		if ( $menu ) {
			$html .= '<td class="' . $b . '__actions"><button type="button" class="' . $b . '__menu-button" data-rl-tree-menu tabindex="-1" aria-haspopup="menu" aria-expanded="false" aria-label="' . esc_attr( self::fill( $l10n['actionsFor'], array( $title ) ) ) . '">'
				. self::dots() . '</button></td>';
		}
		return $html . '</tr>';
	}

	private static function classes( string ...$names ): string {
		return implode( ' ', array_filter( array_map( 'trim', $names ), static fn( string $n ): bool => '' !== $n ) );
	}

	public static function grip(): string {
		return '<svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true" focusable="false"><circle cx="6" cy="4" r="1.2" fill="currentColor"/><circle cx="10" cy="4" r="1.2" fill="currentColor"/><circle cx="6" cy="8" r="1.2" fill="currentColor"/><circle cx="10" cy="8" r="1.2" fill="currentColor"/><circle cx="6" cy="12" r="1.2" fill="currentColor"/><circle cx="10" cy="12" r="1.2" fill="currentColor"/></svg>';
	}

	public static function dots(): string {
		return '<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><circle cx="3.5" cy="8" r="1.3" fill="currentColor"/><circle cx="8" cy="8" r="1.3" fill="currentColor"/><circle cx="12.5" cy="8" r="1.3" fill="currentColor"/></svg>';
	}

	private static function page_rows( array $tree, array $rows, ?array $allowed, array $kinds, int $size, int $paged ): array {
		$parent  = array();
		$kind_of = array();
		foreach ( $rows as $r ) {
			$parent[ $r['id'] ]  = (string) ( $r['parent'] ?? '' );
			$kind_of[ $r['id'] ] = (string) ( $r['kind'] ?? '' );
		}
		$order = array();
		self::walk(
			$tree,
			'',
			1,
			true,
			static function ( array $row ) use ( &$order ): void {
				$order[] = (string) $row['id'];
			}
		);
		$items = array_values( array_filter( $order, static fn( string $id ): bool => in_array( $kind_of[ $id ] ?? '', $kinds, true ) && ( null === $allowed || isset( $allowed[ $id ] ) ) ) );
		$last  = max( 1, (int) ceil( count( $items ) / max( 1, $size ) ) );
		$paged = max( 1, min( $paged, $last ) );
		$keep  = array_fill_keys( array_slice( $items, ( $paged - 1 ) * $size, $size ), true );
		$out   = array();
		foreach ( $order as $id ) {
			if ( null !== $allowed && ! isset( $allowed[ $id ] ) ) {
				continue;
			}
			for ( $a = $id; '' !== $a; $a = $parent[ $a ] ?? '' ) {
				if ( isset( $keep[ $a ] ) ) {
					$out[ $id ] = true;
					break;
				}
			}
		}
		foreach ( array_keys( $keep ) as $id ) {
			for ( $a = $parent[ $id ] ?? ''; '' !== $a; $a = $parent[ $a ] ?? '' ) {
				$out[ $a ] = true;
			}
		}
		return array(
			'allowed' => $out,
			'matched' => count( $items ),
			'on_page' => count( $keep ),
			'paged'   => $paged,
		);
	}

	private static function facet_rows( array $rows, array $facets ): array {
		$parent   = array();
		$children = array();
		foreach ( $rows as $r ) {
			$p                  = (string) ( $r['parent'] ?? '' );
			$parent[ $r['id'] ] = $p;
			$children[ $p ][]   = $r['id'];
		}
		$allowed = array();
		$opened  = array();
		foreach ( $rows as $r ) {
			$values = $r['facets'] ?? array();
			if ( array() === $values ) {
				continue;
			}
			$ok = true;
			foreach ( $facets as $key => $want ) {
				$asked = array_map( 'strval', (array) $want );
				if ( array() === array_intersect( $asked, array_map( 'strval', (array) ( $values[ $key ] ?? array() ) ) ) ) {
					$ok = false;
					break;
				}
			}
			if ( ! $ok ) {
				continue;
			}
			$allowed[ $r['id'] ] = true;
			for ( $a = $parent[ $r['id'] ] ?? ''; '' !== $a && ! isset( $opened[ $a ] ); $a = $parent[ $a ] ?? '' ) {
				$allowed[ $a ] = true;
				$opened[ $a ]  = true;
			}
			$stack = $children[ $r['id'] ] ?? array();
			while ( array() !== $stack ) {
				$c             = array_pop( $stack );
				$allowed[ $c ] = true;
				array_push( $stack, ...( $children[ $c ] ?? array() ) );
			}
		}
		return array( $allowed, $opened );
	}
}
