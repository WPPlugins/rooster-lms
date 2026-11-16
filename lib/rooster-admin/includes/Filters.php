<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Filters {

	public const KINDS = array( 'values', 'range', 'text', 'boolean' );

	public const CONTROLS = array(
		'select'    => 'select',
		'combo'     => 'combo',
		'segmented' => 'segmented',
		'checks'    => 'checks',
		'chips'     => 'chips',
		'dates'     => 'dates',
		'inputs'    => 'inputs',
		'text'      => 'text',
		'calendar'  => 'calendar',
		'presets'   => 'presets',
		'slider'    => 'slider',
		'buckets'   => 'buckets',
	);

	public const RANGES = array( 'dates', 'inputs', 'calendar', 'presets', 'slider', 'buckets' );

	public const PRESETS = array( 'today', 'yesterday', '7d', '30d', '90d', 'this_month', 'last_month', 'this_year' );

	public const RECENCY = array( '7d', '30d', '90d' );

	public const BUCKETS = array( '0', '1-10', '11-50', '50+' );

	public const HANDLE = 'rooster-admin-filters';

	public static function clean( array $filters ): array {
		$out = array();
		foreach ( $filters as $filter ) {
			$key = is_array( $filter ) ? (string) ( $filter['key'] ?? '' ) : '';
			if ( 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_-]*$/', $key ) ) {
				continue;
			}
			$kind    = in_array( $filter['kind'] ?? '', self::KINDS, true ) ? (string) $filter['kind'] : 'values';
			$control = self::CONTROLS[ (string) ( $filter['control'] ?? '' ) ] ?? '';
			if ( '' === $control || ( 'range' === $kind ) !== in_array( $control, self::RANGES, true ) ) {
				$control = array(
					'values'  => 'select',
					'range'   => 'inputs',
					'text'    => 'text',
					'boolean' => 'segmented',
				)[ $kind ];
			}
			if ( 'text' === $kind ) {
				$control = 'text';
			}
			$out[] = array(
				'key'     => $key,
				'kind'    => $kind,
				'control' => $control,
				'asked'   => (string) ( $filter['control'] ?? '' ),
			) + $filter;
		}
		return $out;
	}

	public static function values( array $filters, string $prefix = '', ?array $source = null ): array {
		$asked = null === $source;
		if ( $asked ) {
			$names = array();
			foreach ( self::clean( $filters ) as $filter ) {
				$names[] = $prefix . $filter['key'];
			}
			$source = Request::values( $names );
		}
		$clean = $asked ? static fn( $v ): string => sanitize_text_field( (string) $v ) : static fn( $v ): string => sanitize_text_field( wp_unslash( (string) $v ) );
		$out    = array();
		foreach ( self::clean( $filters ) as $filter ) {
			$raw = $source[ $prefix . $filter['key'] ] ?? null;
			if ( 'range' === $filter['kind'] ) {
				$out[ $filter['key'] ] = self::range_value( $filter, $raw, $clean );
				continue;
			}
			if ( null === $raw ) {
				$raw = $filter['value'] ?? '';
			}
			if ( self::is_list( $filter ) ) {
				$list                    = is_array( $raw ) ? $raw : ( '' === (string) $raw ? array() : explode( ',', (string) $raw ) );
				$out[ $filter['key'] ] = array_values( array_filter( array_map( $clean, array_filter( $list, 'is_scalar' ) ), 'strlen' ) );
				continue;
			}
			$out[ $filter['key'] ] = is_scalar( $raw ) ? $clean( $raw ) : '';
		}
		return $out;
	}

	public static function bar( string $table, array $filters, array $values, array $opts = array() ): string {
		$prefix = (string) ( $opts['prefix'] ?? '' );
		$apart  = ! empty( $opts['detached'] );
		$own    = array();
		$html   = '';
		$search = $opts['search'] ?? false;
		if ( false !== $search && null !== $search ) {
			$name   = $apart ? '' : (string) ( $opts['keys']['s'] ?? ( $prefix . 's' ) );
			$own[]  = $name;
			$label  = is_array( $search ) && '' !== (string) ( $search['label'] ?? '' ) ? (string) $search['label'] : __( 'Search', 'rooster-lms' );
			$id     = $table . '-search';
			$html  .= Ui::filter(
				$label,
				Ui::input(
					$name,
					(string) ( $opts['typed'] ?? '' ),
					array(
						'id'          => $id,
						'type'        => 'search',
						'icon'        => 'search',
						'placeholder' => is_array( $search ) ? (string) ( $search['placeholder'] ?? '' ) : '',
						'attrs'       => array( 'data-ra-search' => '' ),
					)
				),
				$id
			);
		}
		$main = array();
		$rest = array();
		$set  = 0;
		foreach ( self::clean( $filters ) as $filter ) {
			$own[] = $prefix . $filter['key'];
			$value = $values[ $filter['key'] ] ?? '';
			$item  = array( (string) ( $filter['group'] ?? '' ), self::field( $table, $filter, $value, $prefix, $apart ) );
			if ( empty( $filter['more'] ) ) {
				$main[] = $item;
				continue;
			}
			$rest[] = $item;
			$set   += self::is_set( $value ) ? 1 : 0;
		}
		$html .= self::grouped( $table, $main );
		$more  = self::grouped( $table, $rest );
		if ( '' !== $more ) {
			$html .= '<details class="rooster-admin-filters__more"><summary class="rooster-admin-filters__more-toggle">' . Icons::svg( 'sliders-horizontal', 15 ) . esc_html__( 'More filters', 'rooster-lms' )
				/* translators: %s: how many of the filters under "More filters" are set. */
				. ( $set > 0 ? ' <span class="rooster-admin-filters__more-count" aria-hidden="true">' . esc_html( number_format_i18n( $set ) ) . '</span><span class="screen-reader-text">, ' . esc_html( sprintf( _n( '%s filter set', '%s filters set', $set, 'rooster-lms' ), number_format_i18n( $set ) ) ) . '</span>' : '' )
				. '</summary><div class="rooster-admin-filters__more-body">' . $more . '</div></details>';
		}
		if ( $apart ) {
			/* translators: %s: the table's caption. */
			$label = '' !== (string) ( $opts['caption'] ?? '' ) ? sprintf( __( 'Filters of %s', 'rooster-lms' ), (string) $opts['caption'] ) : __( 'Filters', 'rooster-lms' );
			return '<div class="rooster-admin-filters" role="search" aria-label="' . esc_attr( $label ) . '" data-ra-filters="' . esc_attr( $table ) . '">' . $html . '</div>';
		}
		$keep = '';
		foreach ( Request::address() as $name => $value ) {
			if ( ! in_array( $name, $own, true ) && ! str_starts_with( $name, '' !== $prefix ? $prefix : "\0" ) ) {
				$keep .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
			}
		}
		$clear = remove_query_arg( array_merge( $own, array( $prefix . 'paged' ) ), self::here() );
		/* translators: %s: the table's caption. */
		$name = '' !== (string) ( $opts['caption'] ?? '' ) ? sprintf( __( 'Filters of %s', 'rooster-lms' ), (string) $opts['caption'] ) : __( 'Filters', 'rooster-lms' );
		$apply = '<div class="rooster-admin-filters__actions">' . Ui::button(
			__( 'Apply', 'rooster-lms' ),
			array(
				'type'  => 'submit',
				'attrs' => array( 'data-ra-apply' => '' ),
			)
		) . '</div>';
		if ( ! empty( $opts['live'] ) ) {
			$apply = '<noscript>' . $apply . '</noscript>';
		}
		return '<form class="rooster-admin-filters" method="get" role="search" aria-label="' . esc_attr( $name ) . '" data-ra-filters="' . esc_attr( $table ) . '">' . $keep . Request::view_field() . $html
			. $apply . '</form>';
	}

	private static function grouped( string $table, array $items ): string {
		$out = '';
		$n   = count( $items );
		for ( $i = 0; $i < $n; $i++ ) {
			list( $group, $field ) = $items[ $i ];
			if ( '' === $group ) {
				$out .= $field;
				continue;
			}
			$id     = $table . '-group-' . $i;
			$fields = $field;
			while ( $i + 1 < $n && $items[ $i + 1 ][0] === $group ) {
				$fields .= $items[ ++$i ][1];
			}
			$out .= '<div class="rooster-admin-filters__group" role="group" aria-labelledby="' . esc_attr( $id ) . '"><span class="rooster-admin-filters__label" id="' . esc_attr( $id ) . '">' . esc_html( $group ) . '</span><div class="rooster-admin-filters__group-fields">' . $fields . '</div></div>';
		}
		return $out;
	}

	private static function is_set( $value ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $part ) {
				if ( is_scalar( $part ) && '' !== (string) $part ) {
					return true;
				}
			}
			return false;
		}
		return is_scalar( $value ) && '' !== (string) $value;
	}

	private static function field( string $table, array $filter, $value, string $prefix, bool $apart = false ): string {
		$key   = (string) $filter['key'];
		$name  = $apart ? '' : $prefix . $key;
		if ( $apart && 'segmented' === $filter['control'] ) {
			$filter['control'] = 'select';
			if ( 'boolean' === $filter['kind'] && ! is_array( $filter['options'] ?? null ) ) {
				$filter['options'] = array(
					'1' => __( 'Yes', 'rooster-lms' ),
					'0' => __( 'No', 'rooster-lms' ),
				);
			}
		}
		if ( $apart && in_array( $filter['control'], array( 'calendar', 'presets', 'slider', 'buckets' ), true ) ) {
			$filter['control'] = in_array( $filter['control'], array( 'calendar', 'presets' ), true ) ? 'dates' : 'inputs';
		}
		$id     = $table . '-f-' . $key;
		$label  = (string) ( $filter['label'] ?? $key );
		$hook   = array( 'data-ra-filter' => $key );
		$counts = self::counts( $filter );
		$tally  = null !== $counts ? array( 'counts' => $counts ) : array();
		if ( null !== $counts ) {
			$hook['data-ra-counted'] = '';
			wp_enqueue_script( 'rooster-admin-table-counts' );
		}
		$mark = null !== $counts ? ' data-ra-counted=""' : '';
		$any   = array( '' => (string) ( $filter['any'] ?? __( 'Any', 'rooster-lms' ) ) );
		$opts  = is_array( $filter['options'] ?? null ) ? array_map( 'strval', $filter['options'] ) : array();
		switch ( $filter['control'] ) {
			case 'combo':
				return Ui::filter( $label, Ui::combo( $name, $any + $opts, (string) $value, array( 'id' => $id, 'attrs' => $hook ) + $tally ), $id );
			case 'chips':
				return Ui::filter( $label, Ui::combo( $name, $opts, (array) $value, array( 'id' => $id, 'multiple' => true, 'summary' => true, 'placeholder' => (string) ( $filter['any'] ?? __( 'Any', 'rooster-lms' ) ), 'attrs' => $hook ) + $tally ), $id );
			case 'segmented':
				if ( 'boolean' === $filter['kind'] && array() === $opts ) {
					$opts = array(
						'1' => __( 'Yes', 'rooster-lms' ),
						'0' => __( 'No', 'rooster-lms' ),
					);
				}
				return Ui::filter( $label, '<span data-ra-filter="' . esc_attr( $key ) . '"' . $mark . '>' . Fields::segmented( $name, $any + $opts, (string) $value, array( 'label' => $label ) + $tally ) . '</span>' );
			case 'checks':
				return Ui::filter( $label, '<span data-ra-filter="' . esc_attr( $key ) . '"' . $mark . ' role="group" aria-label="' . esc_attr( $label ) . '">' . Ui::checks( $name, $opts, array_map( 'strval', (array) $value ), array( 'inline' => true ) + $tally ) . '</span>' );
			case 'text':
				return Ui::filter( $label, Ui::input( $name, (string) $value, array( 'id' => $id, 'placeholder' => (string) ( $filter['placeholder'] ?? '' ), 'attrs' => $hook ) ), $id );
			case 'dates':
			case 'inputs':
				return Ui::filter( $label, self::ends( $id, $name, $filter, $value, 'dates' === $filter['control'] ) );
			case 'calendar':
				return Ui::filter( $label, self::calendar( $id, $name, $filter, $value ) );
			case 'presets':
				return Ui::filter( $label, self::recency( $id, $name, $filter, $value ) );
			case 'slider':
				return Ui::filter( $label, self::slider( $id, $name, $filter, $value ) );
			case 'buckets':
				return self::buckets( $id, $name, $filter, $value );
			default:
				return Ui::filter( $label, Ui::select( $name, $any + $opts, (string) $value, array( 'id' => $id, 'attrs' => $hook ) + $tally ), $id );
		}
	}

	private static function counts( array $filter ): ?array {
		$counts = $filter['counts'] ?? null;
		if ( ( true !== $counts && ! is_array( $counts ) ) || in_array( $filter['kind'], array( 'range', 'text' ), true ) ) {
			return null;
		}
		$out = array();
		foreach ( is_array( $counts ) ? $counts : array() as $value => $n ) {
			$out[ (string) $value ] = max( 0, (int) $n );
		}
		return $out;
	}

	private static function ends( string $id, string $name, array $filter, $value, bool $date, array $opts = array() ): string {
		$key   = (string) $filter['key'];
		$label = (string) ( $filter['label'] ?? $key );
		$range = is_array( $value ) ? $value : array();
		$xs    = ! $date && 'xs' === ( $opts['width'] ?? '' );
		$part  = static function ( string $end, string $sub ) use ( $name, $id, $key, $range, $date, $filter, $xs ): array {
			return array(
				'label'   => $sub,
				'id'      => $id . '-' . $end,
				'control' => Ui::input(
					'' !== $name ? $name . '[' . $end . ']' : '',
					(string) ( $range[ $end ] ?? '' ),
					array(
						'id'    => $id . '-' . $end,
						'type'  => $date ? 'date' : 'number',
						'xs'    => $xs,
						'short' => ! $date,
						'unit'  => $date ? '' : (string) ( $filter['unit'] ?? '' ),
						'attrs' => array_filter(
							array(
								'data-ra-filter' => $key,
								'data-ra-range'  => $end,
								'min'            => $date ? null : ( $filter['min'] ?? null ),
								'max'            => $date ? null : ( $filter['max'] ?? null ),
								'step'           => $date ? null : ( $filter['step'] ?? null ),
							),
							static fn( $v ): bool => null !== $v
						),
					)
				),
			);
		};
		$between = (string) ( $opts['between'] ?? '' );
		return Fields::compound(
			'' !== $between
				? array( $part( 'from', __( 'From', 'rooster-lms' ) ), array( 'control' => $between ), $part( 'to', __( 'To', 'rooster-lms' ) ) )
				: array( $part( 'from', __( 'From', 'rooster-lms' ) ), $part( 'to', __( 'To', 'rooster-lms' ) ) ),
			array(
				'label'  => $label,
				'joiner' => '' !== $between ? '' : '–',
			)
		);
	}

	private static function calendar( string $id, string $name, array $filter, $value ): string {
		$label = (string) ( $filter['label'] ?? $filter['key'] );
		$any   = (string) ( $filter['any'] ?? __( 'Any', 'rooster-lms' ) );
		$list  = self::preset_words( $filter, false );
		$conf  = array(
			'today'   => self::today()->format( 'Y-m-d' ),
			'week'    => max( 0, min( 6, (int) get_option( 'start_of_week', 1 ) ) ),
			'presets' => array_keys( $list ),
			'words'   => array( 'any' => $any ) + self::calendar_words(),
		);
		$side  = '';
		foreach ( $list + array( 'custom' => __( 'Custom', 'rooster-lms' ) ) as $preset => $words ) {
			$side .= '<button type="button" class="rooster-admin-fc__preset" data-ra-fc-preset="' . esc_attr( (string) $preset ) . '" aria-pressed="false">' . esc_html( $words ) . '</button>';
		}
		$nav = static fn( string $words, string $dir ): string => Ui::button(
			$words,
			array(
				'variant'   => 'ghost',
				'size'      => 'sm',
				'icon'      => 'chevron-right',
				'icon_only' => true,
				'class'     => 'rooster-admin-fc__nav is-' . ( '-1' === $dir ? 'prev' : 'next' ),
				'attrs'     => array( 'data-ra-fc-nav' => $dir ),
			)
		);
		wp_enqueue_script( self::HANDLE );
		wp_enqueue_style( self::HANDLE );
		return '<div class="rooster-admin-fc is-calendar" data-ra-fc="calendar" data-ra-fc-conf="' . esc_attr( (string) wp_json_encode( $conf ) ) . '">'
			. '<button type="button" class="rooster-admin-fc__button" id="' . esc_attr( $id ) . '-button" aria-haspopup="dialog" aria-expanded="false" aria-controls="' . esc_attr( $id ) . '-pop" hidden>'
			. Icons::svg( 'calendar-range', 16, 'rooster-admin-fc__icon' ) . '<span class="screen-reader-text">' . esc_html( $label ) . ': </span><span class="rooster-admin-fc__text" data-ra-fc-text="">' . esc_html( $any ) . '</span></button>'
			. '<div class="rooster-admin-fc__pop" id="' . esc_attr( $id ) . '-pop" role="group" aria-label="' . esc_attr( $label ) . '" data-ra-fc-pop="">'
			. '<div class="rooster-admin-fc__side" role="group" aria-label="' . esc_attr__( 'Presets', 'rooster-lms' ) . '" data-ra-fc-presets="" hidden>' . $side . '</div>'
			. '<div class="rooster-admin-fc__months" data-ra-fc-months="" hidden><div class="rooster-admin-fc__head">' . $nav( __( 'Previous month', 'rooster-lms' ), '-1' ) . $nav( __( 'Next month', 'rooster-lms' ), '1' ) . '</div></div>'
			. '<div class="rooster-admin-fc__foot">' . self::ends( $id, $name, $filter, $value, true )
			. Ui::button(
				__( 'Clear', 'rooster-lms' ),
				array(
					'variant' => 'ghost',
					'size'    => 'sm',
					'attrs'   => array(
						'data-ra-fc-clear' => '',
						'hidden'           => true,
					),
				)
			) . '</div></div><span class="screen-reader-text" data-ra-fc-said="" aria-live="polite"></span></div>';
	}

	public static function calendar_words(): array {
		require_once dirname( __DIR__ ) . '/table-engine.php';
		$words = (array) ( rooster_table_filters_conf()['words'] ?? array() );
		unset( $words['any'] );
		return array_map( 'strval', $words );
	}

	public static function today_ymd(): string {
		return self::today()->format( 'Y-m-d' );
	}

	private static function recency( string $id, string $name, array $filter, $value ): string {
		$label  = (string) ( $filter['label'] ?? $filter['key'] );
		$list   = self::preset_words( $filter, true );
		$range  = is_array( $value ) ? $value : array();
		$chosen = '' === (string) ( $range['from'] ?? '' ) && '' === (string) ( $range['to'] ?? '' ) ? '' : '-';
		foreach ( array_keys( $list ) as $preset ) {
			if ( self::preset_range( (string) $preset, true ) === array(
				'from' => (string) ( $range['from'] ?? '' ),
				'to'   => (string) ( $range['to'] ?? '' ),
			) ) {
				$chosen = (string) $preset;
			}
		}
		$conf = array(
			'today'   => self::today()->format( 'Y-m-d' ),
			'presets' => array_keys( $list ),
		);
		wp_enqueue_script( self::HANDLE );
		wp_enqueue_style( self::HANDLE );
		return '<span class="rooster-admin-fc is-presets" data-ra-fc="presets" data-ra-fc-conf="' . esc_attr( (string) wp_json_encode( $conf ) ) . '">'
			. '<span class="rooster-admin-fc__choice" data-ra-fc-choice="" hidden>' . Fields::segmented( $name . '[preset]', array( '' => (string) ( $filter['any'] ?? __( 'Any', 'rooster-lms' ) ) ) + $list, $chosen, array( 'label' => $label ) ) . '</span>'
			. '<span class="rooster-admin-fc__fallback" data-ra-fc-fallback="">' . self::ends( $id, $name, $filter, $value, true ) . '</span></span>';
	}

	private static function slider( string $id, string $name, array $filter, $value ): string {
		$min = $filter['min'] ?? null;
		$max = $filter['max'] ?? null;
		if ( ! is_numeric( $min ) || ! is_numeric( $max ) || (float) $max <= (float) $min ) {
			return self::ends( $id, $name, $filter, $value, false );
		}
		$min    = (float) $min;
		$max    = (float) $max;
		$step   = is_numeric( $filter['step'] ?? null ) && (float) $filter['step'] > 0 ? (float) $filter['step'] : 1.0;
		$places = (int) strlen( (string) substr( strrchr( (string) $step, '.' ) ?: '', 1 ) );
		$unit   = (string) ( $filter['unit'] ?? '' );
		$label  = (string) ( $filter['label'] ?? $filter['key'] );
		$range  = is_array( $value ) ? $value : array();
		$at     = static fn( string $end, float $open ): float => is_numeric( $range[ $end ] ?? null ) ? max( $min, min( $max, (float) $range[ $end ] ) ) : $open;
		$from   = $at( 'from', $min );
		$to     = max( $from, $at( 'to', $max ) );
		$thumb  = static function ( string $end, string $sub, float $now, float $low, float $high ) use ( $label, $unit, $places ): string {
			return '<span' . Ui::attrs(
				array(
					'class'            => 'rooster-admin-slider__thumb',
					'role'             => 'slider',
					'tabindex'         => '0',
					'aria-label'       => $label . ', ' . $sub,
					'aria-valuemin'    => (string) $low,
					'aria-valuemax'    => (string) $high,
					'aria-valuenow'    => (string) $now,
					'aria-valuetext'   => trim( number_format_i18n( $now, floor( $now ) === $now ? 0 : $places ) . ' ' . $unit ),
					'data-ra-fc-thumb' => $end,
				)
			) . '></span>';
		};
		$track = '<span class="rooster-admin-slider" data-ra-fc-track="" hidden><span class="rooster-admin-slider__rail"></span><span class="rooster-admin-slider__fill" data-ra-fc-fill=""></span>'
			. $thumb( 'from', __( 'From', 'rooster-lms' ), $from, $min, $to ) . $thumb( 'to', __( 'To', 'rooster-lms' ), $to, $from, $max ) . '</span>';
		$conf  = array(
			'min'  => $min,
			'max'  => $max,
			'step' => $step,
			'unit' => $unit,
		);
		wp_enqueue_script( self::HANDLE );
		wp_enqueue_style( self::HANDLE );
		return '<span class="rooster-admin-fc is-slider" data-ra-fc="slider" data-ra-fc-conf="' . esc_attr( (string) wp_json_encode( $conf ) ) . '">'
			. self::ends(
				$id,
				$name,
				$filter,
				$value,
				false,
				array(
					'between' => $track,
					'width'   => strlen( (string) (int) max( abs( $min ), abs( $max ) ) ) + $places <= 4 ? 'xs' : 'short',
				)
			) . '</span>';
	}

	private static function buckets( string $id, string $name, array $filter, $value ): string {
		$key    = (string) $filter['key'];
		$label  = (string) ( $filter['label'] ?? $key );
		$any    = (string) ( $filter['any'] ?? __( 'Any', 'rooster-lms' ) );
		$list   = self::bucket_words( $filter );
		$range  = array(
			'from' => is_array( $value ) ? (string) ( $value['from'] ?? '' ) : '',
			'to'   => is_array( $value ) ? (string) ( $value['to'] ?? '' ) : '',
		);
		$ends   = array();
		$chosen = '' === $range['from'] && '' === $range['to'] ? '' : '-';
		foreach ( array_keys( $list ) as $bucket ) {
			$ends[ (string) $bucket ] = array_values( (array) self::bucket_range( (string) $bucket ) );
			if ( self::bucket_range( (string) $bucket ) === $range ) {
				$chosen = (string) $bucket;
			}
		}
		$select = count( $list ) > 4;
		$choice = $select
			? Ui::select( $name . '[bucket]', array( '' => $any ) + $list + ( '-' === $chosen ? array( '-' => self::range_words( $range['from'], $range['to'], (string) ( $filter['unit'] ?? '' ) ) ) : array() ), $chosen, array( 'id' => $id ) )
			: Fields::segmented( $name . '[bucket]', array( '' => $any ) + $list, $chosen, array( 'label' => $label ) );
		$hooks  = '';
		foreach ( array( 'from', 'to' ) as $end ) {
			$hooks .= '<input' . Ui::attrs(
				array(
					'type'           => 'hidden',
					'value'          => $range[ $end ],
					'data-ra-filter' => $key,
					'data-ra-range'  => $end,
				)
			) . ' />';
		}
		wp_enqueue_script( self::HANDLE );
		wp_enqueue_style( self::HANDLE );
		return Ui::filter(
			$label,
			'<span class="rooster-admin-fc is-buckets" data-ra-fc="buckets" data-ra-fc-conf="' . esc_attr( (string) wp_json_encode( array( 'buckets' => (object) $ends ) ) ) . '">' . $choice . $hooks . '</span>',
			$select ? $id : ''
		);
	}

	private static function range_value( array $filter, $raw, callable $clean ): array {
		$ends = static fn( array $range ): array => array(
			'from' => is_scalar( $range['from'] ?? null ) ? $clean( $range['from'] ) : '',
			'to'   => is_scalar( $range['to'] ?? null ) ? $clean( $range['to'] ) : '',
		);
		if ( is_array( $raw ) ) {
			$range = $ends( $raw );
			if ( '' === $range['from'] && '' === $range['to'] && 'buckets' === $filter['control'] && is_scalar( $raw['bucket'] ?? null ) ) {
				return self::bucket_range( $clean( $raw['bucket'] ) ) ?? $range;
			}
			return $range;
		}
		$given = $filter['value'] ?? null;
		if ( is_array( $given ) ) {
			return $ends( $given );
		}
		$range = null;
		if ( is_string( $given ) && '' !== $given ) {
			$range = 'buckets' === $filter['control'] ? self::bucket_range( $given ) : self::preset_range( $given, 'presets' === $filter['control'] );
		}
		return $range ?? array(
			'from' => '',
			'to'   => '',
		);
	}

	public static function preset_range( string $preset, bool $recency = false, ?\DateTimeImmutable $today = null ): ?array {
		$today = null !== $today ? $today->setTime( 12, 0 ) : self::today();
		$day   = static fn( \DateTimeImmutable $d ): string => $d->format( 'Y-m-d' );
		$pair  = static fn( string $from, string $to ): array => array(
			'from' => $from,
			'to'   => $to,
		);
		if ( 1 === preg_match( '/^([1-9]\d{0,3})d$/', $preset, $m ) ) {
			return $recency ? $pair( $day( $today->modify( '-' . $m[1] . ' days' ) ), '' ) : $pair( $day( $today->modify( '-' . ( (int) $m[1] - 1 ) . ' days' ) ), $day( $today ) );
		}
		if ( $recency ) {
			return null;
		}
		if ( 1 === preg_match( '/^next_([1-9]\d{0,3})d$/', $preset, $m ) ) {
			return $pair( $day( $today ), $day( $today->modify( '+' . ( (int) $m[1] - 1 ) . ' days' ) ) );
		}
		switch ( $preset ) {
			case 'today':
				return $pair( $day( $today ), $day( $today ) );
			case 'tomorrow':
				return $pair( $day( $today->modify( '+1 day' ) ), $day( $today->modify( '+1 day' ) ) );
			case 'next_month':
				return $pair( $day( $today->modify( 'first day of next month' ) ), $day( $today->modify( 'last day of next month' ) ) );
			case 'yesterday':
				return $pair( $day( $today->modify( '-1 day' ) ), $day( $today->modify( '-1 day' ) ) );
			case 'this_month':
				return $pair( $day( $today->modify( 'first day of this month' ) ), $day( $today->modify( 'last day of this month' ) ) );
			case 'last_month':
				return $pair( $day( $today->modify( 'first day of last month' ) ), $day( $today->modify( 'last day of last month' ) ) );
			case 'this_year':
				return $pair( $today->format( 'Y' ) . '-01-01', $today->format( 'Y' ) . '-12-31' );
		}
		return null;
	}

	public static function preset_day( string $preset, ?\DateTimeImmutable $today = null ): ?string {
		$today = null !== $today ? $today->setTime( 12, 0 ) : self::today();
		if ( 1 === preg_match( '/^in_([1-9]\d{0,3})d$/', $preset, $m ) ) {
			return $today->modify( '+' . $m[1] . ' days' )->format( 'Y-m-d' );
		}
		$moves = array(
			'today'      => 'today',
			'tomorrow'   => '+1 day',
			'yesterday'  => '-1 day',
			'next_month' => 'first day of next month',
		);
		return isset( $moves[ $preset ] ) ? $today->modify( $moves[ $preset ] )->setTime( 12, 0 )->format( 'Y-m-d' ) : null;
	}

	public static function bucket_range( string $bucket ): ?array {
		$num = '(\d+(?:\.\d+)?)';
		$key = trim( str_replace( '–', '-', $bucket ) );
		if ( 1 === preg_match( '/^' . $num . '$/', $key, $m ) ) {
			return array(
				'from' => $m[1],
				'to'   => $m[1],
			);
		}
		if ( 1 === preg_match( '/^' . $num . '\s*-\s*' . $num . '$/', $key, $m ) && (float) $m[1] <= (float) $m[2] ) {
			return array(
				'from' => $m[1],
				'to'   => $m[2],
			);
		}
		if ( 1 === preg_match( '/^' . $num . '\s*\+$/', $key, $m ) ) {
			return array(
				'from' => $m[1],
				'to'   => '',
			);
		}
		return null;
	}

	private static function bucket_words( array $filter ): array {
		$given = is_array( $filter['options'] ?? null ) && array() !== $filter['options'] ? $filter['options'] : self::BUCKETS;
		$keys  = array_is_list( $given ) && array() === array_filter( $given, static fn( $v ): bool => ! is_scalar( $v ) || null === self::bucket_range( (string) $v ) );
		$out   = array();
		foreach ( $given as $bucket => $words ) {
			$bucket = $keys ? (string) $words : (string) $bucket;
			if ( null !== self::bucket_range( $bucket ) ) {
				$out[ $bucket ] = $keys ? str_replace( '-', '–', $bucket ) : (string) $words;
			}
		}
		return $out;
	}

	private static function preset_words( array $filter, bool $recency ): array {
		$asked = is_array( $filter['presets'] ?? null ) && array() !== $filter['presets'] ? array_map( 'strval', array_filter( $filter['presets'], 'is_scalar' ) ) : ( $recency ? self::RECENCY : self::PRESETS );
		return self::presets_of( $asked, $recency ? 'recency' : 'range' );
	}

	public static function presets_of( array $asked, string $kind = 'range' ): array {
		$recency = 'recency' === $kind;
		$single  = 'single' === $kind;
		$named   = $single ? array(
			'today'      => __( 'Today', 'rooster-lms' ),
			'tomorrow'   => __( 'Tomorrow', 'rooster-lms' ),
			'yesterday'  => __( 'Yesterday', 'rooster-lms' ),
			'next_month' => __( 'Start of next month', 'rooster-lms' ),
		) : array(
			'today'      => __( 'Today', 'rooster-lms' ),
			'tomorrow'   => __( 'Tomorrow', 'rooster-lms' ),
			'yesterday'  => __( 'Yesterday', 'rooster-lms' ),
			'this_month' => __( 'This month', 'rooster-lms' ),
			'next_month' => __( 'Next month', 'rooster-lms' ),
			'last_month' => __( 'Last month', 'rooster-lms' ),
			'this_year'  => __( 'This year', 'rooster-lms' ),
		);
		$out     = array();
		foreach ( array_map( 'strval', array_filter( $asked, 'is_scalar' ) ) as $preset ) {
			if ( $single ) {
				if ( 1 === preg_match( '/^in_([1-9]\d{0,3})d$/', $preset, $m ) ) {
					$n              = (int) $m[1];
					/* translators: %s: a number of days ("In 7 days": a week from today). */
					$out[ $preset ] = sprintf( _n( 'In %s day', 'In %s days', $n, 'rooster-lms' ), number_format_i18n( $n ) );
				} elseif ( isset( $named[ $preset ] ) ) {
					$out[ $preset ] = $named[ $preset ];
				}
				continue;
			}
			if ( ! $recency && 1 === preg_match( '/^next_([1-9]\d{0,3})d$/', $preset, $m ) ) {
				$n              = (int) $m[1];
				/* translators: %s: a number of days ("Next 7 days": today and the six after it). */
				$out[ $preset ] = sprintf( _n( 'Next %s day', 'Next %s days', $n, 'rooster-lms' ), number_format_i18n( $n ) );
			} elseif ( 1 === preg_match( '/^([1-9]\d{0,3})d$/', $preset, $m ) ) {
				$n             = (int) $m[1];
				$out[ $preset ] = $recency
					/* translators: %s: a number of days ("7 days": seen in the last 7 days). */
					? sprintf( _n( '%s day', '%s days', $n, 'rooster-lms' ), number_format_i18n( $n ) )
					/* translators: %s: a number of days. */
					: sprintf( _n( 'Last %s day', 'Last %s days', $n, 'rooster-lms' ), number_format_i18n( $n ) );
			} elseif ( ! $recency && isset( $named[ $preset ] ) ) {
				$out[ $preset ] = $named[ $preset ];
			}
		}
		return $out;
	}

	private static function today(): \DateTimeImmutable {
		return current_datetime()->setTime( 12, 0 );
	}

	public static function chips( array $filters, array $values, string $prefix = '' ): string {
		$html = '';
		$own  = array( $prefix . 'paged' );
		foreach ( self::clean( $filters ) as $filter ) {
			$key   = (string) $filter['key'];
			$own[] = $prefix . $key;
			foreach ( self::chips_of( $filter, $values[ $key ] ?? '' ) as $chip ) {
				$url = remove_query_arg( $prefix . 'paged', self::here() );
				if ( null === $chip['value'] ) {
					$url = remove_query_arg( $prefix . $key, $url );
				} else {
					$rest = array_values( array_diff( (array) $values[ $key ], array( $chip['value'] ) ) );
					$url  = array() === $rest ? remove_query_arg( $prefix . $key, $url ) : add_query_arg( $prefix . $key, implode( ',', $rest ), $url );
				}
				/* translators: %s: an active filter, "Status: Low". */
				$remove = sprintf( __( 'Remove %s', 'rooster-lms' ), $chip['text'] );
				$html  .= Ui::badge(
					$chip['text'],
					'mono',
					array(
						'chip'  => true,
						'after' => '<a class="rooster-admin-chip__remove" href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $remove ) . '" data-ra-chip="' . esc_attr( $key ) . '"' . ( null !== $chip['value'] ? ' data-ra-chip-value="' . esc_attr( (string) $chip['value'] ) . '"' : '' ) . '>' . Icons::ui( 'close', 12 ) . '</a>',
					)
				);
			}
		}
		if ( '' === $html ) {
			return '';
		}
		return $html . '<a class="rooster-admin-table__clear" href="' . esc_url( remove_query_arg( $own, self::here() ) ) . '" data-ra-clear="">' . esc_html__( 'Clear filters', 'rooster-lms' ) . '</a>';
	}

	private static function chips_of( array $filter, $value ): array {
		$label = (string) ( $filter['label'] ?? $filter['key'] );
		$words = self::words( $filter );
		$named = static fn( string $v ): string => $words[ $v ] ?? $v;
		/* translators: 1: a filter, 2: its value ("Status: Low"). */
		$chip = static fn( string $v ): string => sprintf( __( '%1$s: %2$s', 'rooster-lms' ), $label, $v );
		if ( 'range' === $filter['kind'] ) {
			$from = (string) ( $value['from'] ?? '' );
			$to   = (string) ( $value['to'] ?? '' );
			if ( '' === $from && '' === $to ) {
				return array();
			}
			return array(
				array(
					'text'  => $chip( self::range_words( self::is_date( $filter ) ? self::date_words( $from ) : $from, self::is_date( $filter ) ? self::date_words( $to ) : $to, (string) ( $filter['unit'] ?? '' ) ) ),
					'value' => null,
				),
			);
		}
		if ( is_array( $value ) ) {
			return array_map(
				static fn( string $v ): array => array(
					'text'  => $chip( $named( $v ) ),
					'value' => $v,
				),
				array_map( 'strval', $value )
			);
		}
		if ( '' === (string) $value ) {
			return array();
		}
		return array(
			array(
				'text'  => $chip( 'text' === $filter['kind'] ? '“' . $value . '”' : $named( (string) $value ) ),
				'value' => null,
			),
		);
	}

	private static function range_words( string $from, string $to, string $unit ): string {
		$u = '' !== $unit ? ' ' . $unit : '';
		if ( '' !== $from && '' !== $to ) {
			return $from . ' – ' . $to . $u;
		}
		/* translators: %s: a range's start. */
		return '' !== $from ? sprintf( __( 'from %s', 'rooster-lms' ), $from . $u ) : sprintf( /* translators: %s: a range's end. */ __( 'to %s', 'rooster-lms' ), $to . $u );
	}

	private static function words( array $filter ): array {
		$words = is_array( $filter['options'] ?? null ) ? array_map( 'strval', $filter['options'] ) : array();
		if ( 'boolean' === $filter['kind'] && array() === $words ) {
			$words = array(
				'1' => __( 'Yes', 'rooster-lms' ),
				'0' => __( 'No', 'rooster-lms' ),
			);
		}
		return array_combine( array_map( 'strval', array_keys( $words ) ), array_values( $words ) ) ?: array();
	}

	public static function specs( array $filters ): array {
		$out = array();
		foreach ( self::clean( $filters ) as $filter ) {
			$out[ $filter['key'] ] = array_filter(
				array(
					'kind'   => $filter['kind'],
					'field'  => (string) ( $filter['field'] ?? '' ),
					'fields' => is_array( $filter['fields'] ?? null ) && 2 === count( $filter['fields'] ) ? array_values( array_map( 'strval', $filter['fields'] ) ) : null,
					'match'  => in_array( $filter['match'] ?? '', array( 'overlaps', 'within' ), true ) ? (string) $filter['match'] : '',
					'label'  => (string) ( $filter['label'] ?? $filter['key'] ),
					'words'  => (object) self::words( $filter ),
					'unit'   => (string) ( $filter['unit'] ?? '' ),
					'list'   => self::is_list( $filter ),
					'date'   => self::is_date( $filter ),
				),
				static fn( $v ): bool => null !== $v && '' !== $v && false !== $v
			);
		}
		return $out;
	}

	private static function here(): string {
		return Request::view_url( Request::uri() );
	}

	private static function is_date( array $filter ): bool {
		return 'range' === $filter['kind'] && in_array( $filter['control'], array( 'dates', 'calendar', 'presets' ), true );
	}

	public static function date_words( string $ymd ): string {
		$day = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ymd ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, wp_timezone() ) : false;
		return false !== $day ? (string) wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $day->getTimestamp(), wp_timezone() ) : $ymd;
	}

	public static function date_conf( array $filters ): ?array {
		if ( array() === array_filter( self::clean( $filters ), array( self::class, 'is_date' ) ) ) {
			return null;
		}
		global $wp_locale;
		$months = array_values( (array) $wp_locale->month );
		$days   = array_values( (array) $wp_locale->weekday );
		return array(
			'format' => (string) get_option( 'date_format', 'Y-m-d' ),
			'F'      => $months,
			'M'      => array_map( static fn( string $m ): string => (string) $wp_locale->get_month_abbrev( $m ), $months ),
			'l'      => $days,
			'D'      => array_map( static fn( string $d ): string => (string) $wp_locale->get_weekday_abbrev( $d ), $days ),
		);
	}

	private static function is_list( array $filter ): bool {
		return 'values' === $filter['kind'] && in_array( $filter['control'], array( 'checks', 'chips' ), true );
	}
}
