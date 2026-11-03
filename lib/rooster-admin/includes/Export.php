<?php

// phpcs:disable WordPress.WP.AlternativeFunctions -- the file is written to php://output and spooled to php://temp, not the WordPress filesystem.

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Export {

	public const FORMATS = array( 'csv', 'xlsx' );

	public const KEYS = array(
		'ids'     => 'ids',
		'all'     => 'all',
		'columns' => 'columns',
		'sheets'  => 'sheets',
		'view'    => 'view',
	);

	public const SHEET_NAME_MAX = 31;

	public const CELL_MAX = 32767;

	public const DIGITS_MAX = 15;

	public const DATES = array(
		'date'     => 'yyyy-mm-dd',
		'datetime' => 'yyyy-mm-dd hh:mm',
	);

	private const ID_MAX = 191;

	private const SPOOL = 'php://temp/maxmemory:2097152';

	public static function request( array $columns, array $views = array(), array $opts = array() ): array {
		$src    = is_array( $opts['source'] ?? null ) ? $opts['source'] : ( '' !== (string) ( $opts['nonce'] ?? '' ) ? self::source( (string) $opts['nonce'] ) : array() );
		$keys   = self::keys( (string) ( $opts['prefix'] ?? '' ), is_array( $opts['keys'] ?? null ) ? $opts['keys'] : array() );
		$format = strtolower( isset( $opts['format'] ) ? (string) $opts['format'] : self::scalar( $src, 'format' ) );
		$format = 'xlsx' === $format ? 'xlsx' : 'csv';
		$ids    = array();
		foreach ( self::listed( $src[ $keys['ids'] ] ?? null ) as $id ) {
			$id = sanitize_text_field( $id );
			if ( '' !== $id && strlen( $id ) <= self::ID_MAX && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		$all      = array() === $ids && in_array( strtolower( self::scalar( $src, $keys['all'] ) ), array( '1', 'true' ), true );
		$declared = self::declared( $columns );
		$picked   = array();
		foreach ( self::listed( $src[ $keys['columns'] ] ?? null ) as $key ) {
			if ( isset( $declared[ $key ] ) && ! isset( $picked[ $key ] ) ) {
				$picked[ $key ] = $declared[ $key ];
			}
		}
		$named   = self::views( $views );
		$current = isset( $opts['view'] ) ? (string) $opts['view'] : self::scalar( $src, $keys['view'] );
		$current = isset( $named[ $current ] ) ? $current : (string) array_key_first( $named );
		$sheets  = 'xlsx' === $format && array() === $ids && count( $named ) > 0 && false !== ( $opts['sheets'] ?? true ) && in_array( strtolower( self::scalar( $src, $keys['sheets'] ) ), array( '1', 'true' ), true );
		return array(
			'format'  => $format,
			'ids'     => $ids,
			'all'     => $all,
			'columns' => array() !== $picked ? $picked : $declared,
			'views'   => $sheets ? array_map( 'strval', array_keys( $named ) ) : ( '' !== $current ? array( $current ) : array() ),
			'view'    => $current,
			'sheets'  => $sheets,
		);
	}

	public static function keys( string $prefix = '', array $keys = array() ): array {
		$prefix = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $prefix );
		$out    = array();
		foreach ( self::KEYS as $key => $word ) {
			$given       = is_string( $keys[ $key ] ?? null ) ? (string) preg_replace( '/[^A-Za-z0-9_\[\]-]/', '', $keys[ $key ] ) : '';
			$out[ $key ] = '' !== $given ? $given : $prefix . $word;
		}
		return $out;
	}

	private static function source( string $action ): array {
		if ( ! isset( $_REQUEST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_REQUEST['_wpnonce'] ) ), $action ) ) {
			return array();
		}
		$values = wp_unslash( $_REQUEST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value request() reads is validated there: against the declared columns and views, sanitize_text_field() for an id.
		return is_array( $values ) ? $values : array();
	}

	private static function scalar( array $src, string $name ): string {
		return isset( $src[ $name ] ) && is_scalar( $src[ $name ] ) ? trim( (string) $src[ $name ] ) : '';
	}

	private static function listed( $value ): array {
		$items = is_array( $value ) ? array_filter( $value, 'is_scalar' ) : ( is_scalar( $value ) ? explode( ',', (string) $value ) : array() );
		return array_values( array_filter( array_map( static fn( $item ): string => trim( (string) $item ), $items ), static fn( string $item ): bool => '' !== $item ) );
	}

	private static function declared( array $columns ): array {
		$out = array();
		foreach ( self::spec( $columns ) as $col ) {
			$out[ $col['key'] ] = $col['label'];
		}
		return $out;
	}

	private static function views( array $views ): array {
		$out = array();
		foreach ( $views as $key => $label ) {
			if ( is_int( $key ) && is_string( $label ) ) {
				$key = $label;
			} elseif ( is_array( $label ) ) {
				$label = (string) ( $label['label'] ?? $key );
			}
			$key = (string) $key;
			if ( '' !== $key ) {
				$out[ $key ] = (string) $label;
			}
		}
		return $out;
	}

	public static function xlsx( string $filename, array $sheets ): void {
		self::send( self::filename( $filename, 'xlsx' ), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
		$out = fopen( 'php://output', 'wb' );
		if ( false === $out ) {
			return;
		}
		self::write_xlsx( $out, $sheets );
		fclose( $out );
	}

	public static function csv( string $filename, array $columns, iterable $rows, array $opts = array() ): void {
		self::send( self::filename( $filename, 'csv' ), 'text/csv; charset=utf-8' );
		$out = fopen( 'php://output', 'wb' );
		if ( false === $out ) {
			return;
		}
		self::write_csv( $out, $columns, $rows, $opts );
		fclose( $out );
	}

	public static function write_xlsx( $out, array $sheets ): void {
		$parts = array();
		$names = array();
		$codes = array();
		foreach ( array_values( $sheets ) as $i => $sheet ) {
			$sheet   = is_array( $sheet ) ? $sheet : array();
			$spec    = self::spec( is_array( $sheet['columns'] ?? null ) ? $sheet['columns'] : array() );
			$name    = self::sheet_name( (string) ( $sheet['name'] ?? '' ), $names, $i + 1 );
			$names[] = $name;
			$rows    = is_iterable( $sheet['rows'] ?? null ) ? $sheet['rows'] : array();
			$parts[] = self::spool( $name, $spec, $rows, $codes );
		}
		if ( array() === $parts ) {
			$parts[] = self::spool( self::sheet_name( '', array(), 1 ), array(), array(), $codes );
		}
		$zip   = array(
			'out'     => $out,
			'offset'  => 0,
			'central' => array(),
			'stamp'   => self::dos_time(),
		);
		$count = count( $parts );
		self::zip_entry( $zip, '[Content_Types].xml', array( self::content_types( $count ) ) );
		self::zip_entry( $zip, '_rels/.rels', array( self::root_rels() ) );
		self::zip_entry( $zip, 'xl/workbook.xml', array( self::workbook( $parts ) ) );
		self::zip_entry( $zip, 'xl/_rels/workbook.xml.rels', array( self::workbook_rels( $count ) ) );
		self::zip_entry( $zip, 'xl/styles.xml', array( self::styles( $codes ) ) );
		foreach ( $parts as $index => $part ) {
			self::zip_entry( $zip, 'xl/worksheets/sheet' . ( $index + 1 ) . '.xml', array( self::sheet_head( $part, 0 === $index ), $part['body'], self::sheet_tail( $part ) ) );
			fclose( $part['body'] );
		}
		self::zip_finish( $zip );
	}

	public static function write_csv( $out, array $columns, iterable $rows, array $opts = array() ): void {
		$spec = self::spec( $columns );
		if ( false !== ( $opts['bom'] ?? true ) ) {
			fwrite( $out, "\xEF\xBB\xBF" );
		}
		fputcsv( $out, array_map( static fn( array $col ): string => self::protect( $col['label'] ), $spec ), ',', '"', '', "\r\n" );
		foreach ( $rows as $row ) {
			$line = array();
			foreach ( $spec as $col ) {
				[ $kind, $text ] = self::cell( self::value_of( $row, $col['key'] ), $col['type'], false );
				$line[]          = 's' === $kind ? self::protect( $text ) : $text;
			}
			fputcsv( $out, $line, ',', '"', '', "\r\n" );
		}
	}

	public static function protect( string $text ): string {
		return '' !== $text && in_array( $text[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) && ! is_numeric( $text ) ? "'" . $text : $text;
	}

	public static function sheet_name( string $name, array $taken = array(), int $n = 1 ): string {
		$name  = (string) preg_replace( '/\s+/u', ' ', str_replace( array( '[', ']', ':', '*', '?', '/', '\\' ), ' ', self::utf8( $name ) ) );
		$name  = trim( self::fit( trim( $name, " '" ), self::SHEET_NAME_MAX ), " '" );
		$name  = '' !== $name ? $name : 'Sheet ' . $n;
		$lower = array_map( array( self::class, 'lower' ), array_merge( $taken, array( 'History' ) ) );
		$base  = $name;
		$i     = 1;
		while ( in_array( self::lower( $name ), $lower, true ) ) {
			$tail = ' (' . ( ++$i ) . ')';
			$name = rtrim( self::fit( $base, self::SHEET_NAME_MAX - strlen( $tail ) ), " '" ) . $tail;
		}
		return $name;
	}

	private static function spec( array $columns ): array {
		$out  = array();
		$seen = array();
		foreach ( $columns as $key => $col ) {
			$listed = is_int( $key ) && is_array( $col ) && isset( $col['key'] );
			$key    = $listed ? (string) $col['key'] : (string) $key;
			$type   = is_array( $col ) ? (string) ( $col['type'] ?? '' ) : '';
			if ( '' === $key || isset( $seen[ $key ] ) || 'actions' === $type || ( is_array( $col ) && false === ( $col['export'] ?? true ) ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$type         = in_array( $type, array( 'number', 'num' ), true ) ? 'number' : ( 'code' === $type || ( ! $listed && 'text' === $type ) ? 'text' : ( 'date' === $type ? 'date' : '' ) );
			$shown        = in_array( $type, array( 'text', 'date' ), true ) || ! is_array( $col ) ? null : self::number_code( $col['format'] ?? null );
			$out[]        = array(
				'key'      => $key,
				'label'    => is_array( $col ) ? (string) ( $col['label'] ?? $key ) : (string) $col,
				'type'     => null !== $shown ? 'number' : $type,
				'code'     => $shown['code'] ?? '',
				'pad'      => $shown['pad'] ?? 0,
				'decimals' => $shown['decimals'] ?? 0,
			);
		}
		return $out;
	}

	private static function number_code( $format ): ?array {
		if ( 'money' === $format ) {
			$symbol   = function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( (string) get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) : '';
			$pos      = (string) get_option( 'woocommerce_currency_pos', 'left' );
			$space    = in_array( $pos, array( 'left_space', 'right_space' ), true ) && '' !== $symbol ? ' ' : '';
			$prefix   = in_array( $pos, array( 'right', 'right_space' ), true ) ? '' : $symbol . $space;
			$suffix   = in_array( $pos, array( 'right', 'right_space' ), true ) ? $space . $symbol : '';
			$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
			$red      = true;
		} elseif ( is_array( $format ) ) {
			$prefix   = (string) ( $format['prefix'] ?? '' );
			$suffix   = (string) ( $format['suffix'] ?? '' );
			$decimals = isset( $format['decimals'] ) ? (int) $format['decimals'] : 2;
			$red      = false;
		} else {
			return null;
		}
		$decimals = max( 0, min( 10, $decimals ) );
		$body     = self::literal( $prefix ) . '#,##0' . ( $decimals > 0 ? '.' . str_repeat( '0', $decimals ) : '' ) . self::literal( $suffix );
		return array(
			'code'     => $red ? $body . ';[Red]-' . $body : $body,
			'pad'      => self::width( $prefix . $suffix ) + 1,
			'decimals' => $decimals,
		);
	}

	private static function literal( string $text ): string {
		$text = str_replace( array( '"', '\\' ), '', self::utf8( $text ) );
		return '' === $text ? '' : '"' . $text . '"';
	}

	private static function style( array &$codes, string $code ): int {
		$at = array_search( $code, $codes, true );
		if ( false === $at ) {
			$codes[] = $code;
			$at      = count( $codes ) - 1;
		}
		return 2 + (int) $at;
	}

	private static function serial( string $text ): ?array {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/', trim( $text ), $m ) ) {
			return null;
		}
		list( $year, $month, $day ) = array( (int) $m[1], (int) $m[2], (int) $m[3] );
		$time                       = isset( $m[4] ) ? array( (int) $m[4], (int) $m[5], (int) ( $m[6] ?? 0 ) ) : null;
		if ( ! checkdate( $month, $day, $year ) || $year * 10000 + $month * 100 + $day < 19000301 || ( null !== $time && ( $time[0] > 23 || $time[1] > 59 || $time[2] > 59 ) ) ) {
			return null;
		}
		$days = intdiv( gmmktime( 0, 0, 0, $month, $day, $year ), 86400 ) + 25569;
		if ( null === $time ) {
			return array( (string) $days, 'date' );
		}
		$serial = rtrim( rtrim( sprintf( '%.10F', $days + ( $time[0] * 3600 + $time[1] * 60 + $time[2] ) / 86400 ), '0' ), '.' );
		return array( $serial, 'datetime' );
	}

	private static function value_of( $row, string $key ) {
		if ( is_array( $row ) || $row instanceof \ArrayAccess ) {
			return $row[ $key ] ?? null;
		}
		return is_object( $row ) && isset( $row->$key ) ? $row->$key : null;
	}

	private static function cell( $value, string $type, bool $xml ): array {
		if ( $value instanceof \DateTimeInterface ) {
			$value = $value->format( 'Y-m-d H:i:s' );
		} elseif ( is_array( $value ) ) {
			$value = implode( ', ', array_map( static fn( $item ): string => is_scalar( $item ) ? (string) $item : '', $value ) );
		} elseif ( is_object( $value ) ) {
			$value = method_exists( $value, '__toString' ) ? (string) $value : '';
		} elseif ( is_bool( $value ) ) {
			$value = $value ? 1 : 0;
		}
		if ( 'number' === $type && is_string( $value ) && is_numeric( trim( $value ) ) ) {
			$value = 0 + trim( $value );
		}
		if ( is_int( $value ) ) {
			return array( 'text' !== $type && strlen( (string) abs( $value ) ) <= self::DIGITS_MAX ? 'n' : 's', (string) $value, '' );
		}
		if ( is_float( $value ) ) {
			return is_finite( $value ) ? array( 'text' === $type ? 's' : 'n', sprintf( '%.15H', $value ), '' ) : array( '', '', '' );
		}
		$text = self::utf8( is_scalar( $value ) ? (string) $value : '' );
		if ( $xml && 'date' === $type ) {
			$serial = self::serial( $text );
			if ( null !== $serial ) {
				return array( 'n', $serial[0], $serial[1] );
			}
		}
		if ( $xml ) {
			$text = self::fit( (string) preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text ), self::CELL_MAX );
		}
		return '' === $text ? array( '', '', '' ) : array( 's', $text, '' );
	}

	private static function utf8( string $text ): string {
		if ( '' === $text || 1 === preg_match( '//u', $text ) ) {
			return $text;
		}
		return function_exists( 'mb_scrub' ) ? mb_scrub( $text, 'UTF-8' ) : wp_check_invalid_utf8( $text, true );
	}

	private static function fit( string $text, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max, 'UTF-8' ) : substr( $text, 0, $max );
	}

	private static function lower( string $text ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	private static function width( string $text ): int {
		$longest = 0;
		foreach ( explode( "\n", $text ) as $line ) {
			$longest = max( $longest, function_exists( 'mb_strlen' ) ? mb_strlen( $line, 'UTF-8' ) : strlen( $line ) );
		}
		return $longest;
	}

	private static function spool( string $name, array $spec, iterable $rows, array &$codes ): array {
		$body   = fopen( self::SPOOL, 'w+b' );
		$widths = array();
		$labels = array();
		$styles = array();
		foreach ( $spec as $c => $col ) {
			$labels[ $c ] = self::cell( $col['label'], 'text', true );
			if ( '' !== $col['code'] ) {
				$styles[ $c ] = self::style( $codes, $col['code'] );
			} elseif ( 'date' === $col['type'] ) {
				foreach ( self::DATES as $which => $code ) {
					$styles[ $c ][ $which ] = self::style( $codes, $code );
				}
			}
		}
		$r = 0;
		if ( array() !== $spec ) {
			fwrite( $body, self::row( ++$r, $labels, $widths, 1 ) );
		}
		foreach ( $rows as $row ) {
			$cells = array();
			foreach ( $spec as $c => $col ) {
				$cell = self::cell( self::value_of( $row, $col['key'] ), $col['type'], true );
				if ( 'n' === $cell[0] && '' !== $cell[2] ) {
					$cell = array( 'n', $cell[1], $styles[ $c ][ $cell[2] ], 'date' === $cell[2] ? 10 : 16 );
				} elseif ( 'n' === $cell[0] && isset( $styles[ $c ] ) && is_int( $styles[ $c ] ) ) {
					$cell = array( 'n', $cell[1], $styles[ $c ], strlen( number_format( abs( (float) $cell[1] ), $col['decimals'] ) ) + $col['pad'] );
				}
				$cells[ $c ] = $cell;
			}
			fwrite( $body, self::row( ++$r, $cells, $widths ) );
		}
		return array(
			'name'    => $name,
			'body'    => $body,
			'rows'    => $r,
			'columns' => count( $spec ),
			'widths'  => $widths,
		);
	}

	private static function row( int $r, array $cells, array &$widths, int $style = 0 ): string {
		$xml = '<row r="' . $r . '">';
		foreach ( $cells as $c => $cell ) {
			list( $kind, $text ) = array( (string) $cell[0], (string) $cell[1] );
			if ( '' === $kind ) {
				continue;
			}
			$own          = is_int( $cell[2] ?? null ) ? $cell[2] : $style;
			$s            = $own > 0 ? ' s="' . $own . '"' : '';
			$ref          = self::column( $c ) . $r;
			$xml         .= 'n' === $kind
				? '<c r="' . $ref . '"' . $s . '><v>' . $text . '</v></c>'
				: '<c r="' . $ref . '"' . $s . ' t="inlineStr"><is><t xml:space="preserve">' . htmlspecialchars( $text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '</t></is></c>';
			$widths[ $c ] = max( $widths[ $c ] ?? 0, is_int( $cell[3] ?? null ) ? $cell[3] : self::width( $text ) );
		}
		return $xml . '</row>';
	}

	public static function column( int $index ): string {
		$letters = '';
		for ( $n = $index + 1; $n > 0; $n = intdiv( $n - 1, 26 ) ) {
			$letters = chr( 65 + ( $n - 1 ) % 26 ) . $letters;
		}
		return $letters;
	}

	private static function range( array $part ): string {
		return 'A1:' . self::column( max( 1, $part['columns'] ) - 1 ) . max( 1, $part['rows'] );
	}

	private static function sheet_head( array $part, bool $first ): string {
		$cols = '';
		for ( $c = 0; $c < $part['columns']; $c++ ) {
			$width = min( 80, max( 8, (int) ceil( ( $part['widths'][ $c ] ?? 0 ) * 1.1 ) + 2 ) );
			$cols .= '<col min="' . ( $c + 1 ) . '" max="' . ( $c + 1 ) . '" width="' . $width . '" customWidth="1"/>';
		}
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
			. '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
			. '<dimension ref="' . self::range( $part ) . '"/>'
			. '<sheetViews><sheetView' . ( $first ? ' tabSelected="1"' : '' ) . ' workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft" activeCell="A2" sqref="A2"/></sheetView></sheetViews>'
			. '<sheetFormatPr defaultRowHeight="15"/>' . ( '' !== $cols ? '<cols>' . $cols . '</cols>' : '' ) . '<sheetData>';
	}

	private static function sheet_tail( array $part ): string {
		return '</sheetData>' . ( $part['columns'] > 0 ? '<autoFilter ref="' . self::range( $part ) . '"/>' : '' ) . '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/></worksheet>';
	}

	private static function content_types( int $sheets ): string {
		$overrides = '';
		for ( $i = 1; $i <= $sheets; $i++ ) {
			$overrides .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
		}
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
			. '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
			. '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
			. '<Default Extension="xml" ContentType="application/xml"/>'
			. '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
			. $overrides
			. '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
			. '</Types>';
	}

	private static function root_rels(): string {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
			. '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
			. '</Relationships>';
	}

	private static function workbook_rels( int $sheets ): string {
		$rels = '';
		for ( $i = 1; $i <= $sheets; $i++ ) {
			$rels .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
		}
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
			. '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. $rels
			. '<Relationship Id="rId' . ( $sheets + 1 ) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
			. '</Relationships>';
	}

	private static function workbook( array $parts ): string {
		$sheets = '';
		$names  = '';
		foreach ( $parts as $index => $part ) {
			$sheets .= '<sheet name="' . htmlspecialchars( $part['name'], ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '" sheetId="' . ( $index + 1 ) . '" r:id="rId' . ( $index + 1 ) . '"/>';
			if ( $part['columns'] > 0 ) {
				$names .= '<definedName name="_xlnm._FilterDatabase" localSheetId="' . $index . '" hidden="1">' . htmlspecialchars( "'" . str_replace( "'", "''", $part['name'] ) . "'!" . preg_replace( '/([A-Z]+)(\d+)/', '\$$1\$$2', self::range( $part ) ), ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '</definedName>';
			}
		}
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
			. '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
			. '<bookViews><workbookView activeTab="0"/></bookViews>'
			. '<sheets>' . $sheets . '</sheets>'
			. ( '' !== $names ? '<definedNames>' . $names . '</definedNames>' : '' )
			. '</workbook>';
	}

	private static function styles( array $codes = array() ): string {
		$formats = '';
		$xfs     = '';
		foreach ( array_values( $codes ) as $n => $code ) {
			$formats .= '<numFmt numFmtId="' . ( 164 + $n ) . '" formatCode="' . htmlspecialchars( $code, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '"/>';
			$xfs     .= '<xf numFmtId="' . ( 164 + $n ) . '" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>';
		}
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
			. '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			. ( '' !== $formats ? '<numFmts count="' . count( $codes ) . '">' . $formats . '</numFmts>' : '' )
			. '<fonts count="2"><font><sz val="11"/><name val="Calibri"/><family val="2"/></font><font><b/><sz val="11"/><name val="Calibri"/><family val="2"/></font></fonts>'
			. '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEDEDED"/><bgColor indexed="64"/></patternFill></fill></fills>'
			. '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
			. '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
			. '<cellXfs count="' . ( 2 + count( $codes ) ) . '"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>' . $xfs . '</cellXfs>'
			. '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
			. '</styleSheet>';
	}

	private static function dos_time(): array {
		$now = new \DateTimeImmutable( 'now', wp_timezone() );
		return array(
			( (int) $now->format( 'G' ) << 11 ) | ( (int) $now->format( 'i' ) << 5 ) | intdiv( (int) $now->format( 's' ), 2 ),
			( ( max( 1980, (int) $now->format( 'Y' ) ) - 1980 ) << 9 ) | ( (int) $now->format( 'n' ) << 5 ) | (int) $now->format( 'j' ),
		);
	}

	private static function zip_entry( array &$zip, string $name, array $parts ): void {
		$crc     = hash_init( 'crc32b' );
		$deflate = function_exists( 'deflate_init' ) ? deflate_init( ZLIB_ENCODING_RAW, array( 'level' => 6 ) ) : false;
		$buffer  = fopen( self::SPOOL, 'w+b' );
		$size    = 0;
		foreach ( $parts as $part ) {
			if ( is_resource( $part ) ) {
				rewind( $part );
			}
			while ( true ) {
				$chunk = is_resource( $part ) ? fread( $part, 65536 ) : (string) $part;
				if ( false === $chunk || '' === $chunk ) {
					break;
				}
				$size += strlen( $chunk );
				hash_update( $crc, $chunk );
				fwrite( $buffer, false !== $deflate ? (string) deflate_add( $deflate, $chunk, ZLIB_NO_FLUSH ) : $chunk );
				if ( ! is_resource( $part ) ) {
					break;
				}
			}
		}
		if ( false !== $deflate ) {
			fwrite( $buffer, (string) deflate_add( $deflate, '', ZLIB_FINISH ) );
		}
		$compressed = (int) ftell( $buffer );
		rewind( $buffer );
		$crc32            = (int) hexdec( hash_final( $crc ) );
		$method           = false !== $deflate ? 8 : 0;
		[ $time, $date ]  = $zip['stamp'];
		$zip['central'][] = pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, $method, $time, $date, $crc32, $compressed, $size, strlen( $name ), 0, 0, 0, 0, 0, $zip['offset'] ) . $name;
		self::zip_write( $zip, pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0x0800, $method, $time, $date, $crc32, $compressed, $size, strlen( $name ), 0 ) . $name );
		while ( ! feof( $buffer ) ) {
			$chunk = fread( $buffer, 65536 );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			self::zip_write( $zip, $chunk );
		}
		fclose( $buffer );
	}

	private static function zip_finish( array &$zip ): void {
		$start = $zip['offset'];
		$dir   = implode( '', $zip['central'] );
		self::zip_write( $zip, $dir );
		self::zip_write( $zip, pack( 'VvvvvVVv', 0x06054b50, 0, 0, count( $zip['central'] ), count( $zip['central'] ), strlen( $dir ), $start, 0 ) );
		fflush( $zip['out'] );
	}

	private static function zip_write( array &$zip, string $bytes ): void {
		fwrite( $zip['out'], $bytes );
		$zip['offset'] += strlen( $bytes );
	}

	public static function filename( string $name, string $ext ): string {
		$name = sanitize_file_name( $name );
		$name = '' !== $name ? $name : 'export';
		return str_ends_with( strtolower( $name ), '.' . $ext ) ? $name : $name . '.' . $ext;
	}

	private static function send( string $name, string $type ): void {
		if ( headers_sent() || 'cli' === PHP_SAPI ) {
			return;
		}
		while ( ob_get_level() > 0 ) {
			$status = ob_get_status();
			if ( ! ( (int) ( $status['flags'] ?? 0 ) & PHP_OUTPUT_HANDLER_REMOVABLE ) || ! ob_end_clean() ) {
				break;
			}
		}
		nocache_headers();
		header( 'Content-Type: ' . $type );
		header( 'Content-Disposition: attachment; filename="' . preg_replace( '/[^\x20-\x7E]|["\\\\]/', '_', $name ) . '"; filename*=UTF-8\'\'' . rawurlencode( $name ) );
		header( 'X-Content-Type-Options: nosniff' );
	}
}
