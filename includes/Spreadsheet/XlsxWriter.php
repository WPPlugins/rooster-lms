<?php

// phpcs:disable WordPress.WP.AlternativeFunctions -- streams to php://temp and the given output, not the WordPress filesystem.

namespace RoosterLMS\Spreadsheet;

defined( 'ABSPATH' ) || exit;

final class XlsxWriter {

	private const HEADER_STYLE = 1;

	private const REQUIRED_STYLE = 2;

	private array $sheets = array();

	private int $header_row = 1;

	private string $freeze = 'A2';

	private int $filter_row = 1;

	private bool $styled = false;

	private int $extent = 0;

	private array $names = array();

	private array $validations = array();

	public function __construct( string $title, array $headers, array $options = array() ) {
		$this->header_row = 2 === (int) ( $options['header_row'] ?? 1 ) ? 2 : 1;
		$this->freeze     = 'A3' === ( $options['freeze'] ?? 'A2' ) ? 'A3' : 'A2';
		$this->filter_row = max( 1, (int) ( $options['autofilter_row'] ?? $this->header_row ) );
		$this->sheets[]   = array(
			'title'   => self::sheet_title( $title ),
			'hidden'  => false,
			'body'    => fopen( 'php://temp/maxmemory:2097152', 'w+b' ),
			'rows'    => 0,
			'widths'  => array(),
			'columns' => max( 1, count( $headers ) ),
		);
		$this->extent     = $this->sheets[0]['columns'];
		if ( 2 === $this->header_row ) {
			$first = array_values( (array) ( $options['hidden_first_row'] ?? array() ) );
			$this->write_row( 0, $first, array(), true );
			$this->extent = max( $this->extent, count( $first ) );
		}
		$required = array_values( (array) ( $options['required'] ?? array() ) );
		$styles   = array();
		foreach ( array_keys( array_values( $headers ) ) as $i ) {
			$styles[ $i ] = ! empty( $required[ $i ] ) ? self::REQUIRED_STYLE : self::HEADER_STYLE;
			$this->styled = $this->styled || self::REQUIRED_STYLE === $styles[ $i ];
		}
		$this->write_row( 0, $headers, $styles, false, self::HEADER_STYLE );
	}

	public function add_row( array $cells ): void {
		$this->write_row( 0, $cells );
	}

	public function add_sheet( string $title, bool $hidden = false ): int {
		$name  = self::sheet_title( $title );
		$taken = array_map( static fn( array $s ): string => mb_strtolower( $s['title'], 'UTF-8' ), $this->sheets );
		$n     = 1;
		while ( in_array( mb_strtolower( $name, 'UTF-8' ), $taken, true ) ) {
			$name = mb_substr( self::sheet_title( $title ), 0, 27, 'UTF-8' ) . ' ' . ( ++$n );
		}
		$this->sheets[] = array(
			'title'   => $name,
			'hidden'  => $hidden,
			'body'    => fopen( 'php://temp/maxmemory:2097152', 'w+b' ),
			'rows'    => 0,
			'widths'  => array(),
			'columns' => 1,
		);
		return count( $this->sheets ) - 1;
	}

	public function add_row_to( int $sheet, array $cells ): void {
		if ( ! isset( $this->sheets[ $sheet ] ) ) {
			return;
		}
		$this->sheets[ $sheet ]['columns'] = max( $this->sheets[ $sheet ]['columns'], count( $cells ) );
		$this->write_row( $sheet, $cells );
	}

	public function add_header_to( int $sheet, array $headers ): void {
		if ( $sheet < 1 || ! isset( $this->sheets[ $sheet ] ) ) {
			return;
		}
		$this->sheets[ $sheet ]['columns'] = max( $this->sheets[ $sheet ]['columns'], count( $headers ) );
		$this->write_row( $sheet, $headers, array(), false, self::HEADER_STYLE );
	}

	public function define_name( string $name, int $sheet, string $range ): void {
		if ( isset( $this->sheets[ $sheet ] ) && 1 === preg_match( '/^[A-Za-z_][A-Za-z0-9_.]{0,254}$/', $name ) && 1 === preg_match( '/^\$?[A-Z]{1,3}\$?\d+(:\$?[A-Z]{1,3}\$?\d+)?$/', $range ) ) {
			$this->names[ $name ] = array( $sheet, $range );
		}
	}

	public function add_validation( string $sqref, string $formula, string $type = 'list', string $error_style = 'warning' ): void {
		$this->validations[] = '<dataValidation type="' . self::attr( $type ) . '" errorStyle="' . self::attr( self::error_style( $error_style ) ) . '" allowBlank="1" showErrorMessage="1" sqref="' . self::attr( $sqref ) . '"><formula1>' . self::attr( $formula ) . '</formula1></dataValidation>';
	}

	public function add_date_validation( string $sqref, string $min, string $max, string $error_style = 'warning' ): void {
		$this->validations[] = '<dataValidation type="date" operator="between" errorStyle="' . self::attr( self::error_style( $error_style ) ) . '" allowBlank="1" showErrorMessage="1" sqref="' . self::attr( $sqref ) . '"><formula1>' . self::serial( $min ) . '</formula1><formula2>' . self::serial( $max ) . '</formula2></dataValidation>';
	}

	public function write_to( $out ): void {
		$main  = $this->sheets[0];
		$last  = self::column_letter( $main['columns'] - 1 ) . max( $this->filter_row, $main['rows'] );
		$dim   = 'A1:' . self::column_letter( $this->extent - 1 ) . max( 1, $main['rows'] );
		$range = 'A' . $this->filter_row . ':' . $last;
		$split = 'A3' === $this->freeze ? 2 : 1;
		$parts = array();
		foreach ( $this->sheets as $index => $sheet ) {
			$stream = fopen( 'php://temp/maxmemory:2097152', 'w+b' );
			if ( 0 === $index ) {
				fwrite(
					$stream,
					'<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
					. '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
					. '<dimension ref="' . $dim . '"/>'
					. '<sheetViews><sheetView tabSelected="1" workbookViewId="0"><pane ySplit="' . $split . '" topLeftCell="' . $this->freeze . '" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft" activeCell="' . $this->freeze . '" sqref="' . $this->freeze . '"/></sheetView></sheetViews>'
					. '<sheetFormatPr defaultRowHeight="15"/><cols>' . self::cols( $sheet ) . '</cols><sheetData>'
				);
			} else {
				fwrite(
					$stream,
					'<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
					. '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
					. '<dimension ref="A1:' . self::column_letter( $sheet['columns'] - 1 ) . max( 1, $sheet['rows'] ) . '"/>'
					. '<sheetViews><sheetView workbookViewId="0"/></sheetViews>'
					. '<sheetFormatPr defaultRowHeight="15"/><cols>' . self::cols( $sheet ) . '</cols><sheetData>'
				);
			}
			rewind( $sheet['body'] );
			stream_copy_to_stream( $sheet['body'], $stream );
			fclose( $sheet['body'] );
			if ( 0 === $index ) {
				$checks = array() === $this->validations ? '' : '<dataValidations count="' . count( $this->validations ) . '">' . implode( '', $this->validations ) . '</dataValidations>';
				fwrite( $stream, '</sheetData><autoFilter ref="' . $range . '"/>' . $checks . '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/></worksheet>' );
			} else {
				fwrite( $stream, '</sheetData><pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/></worksheet>' );
			}
			rewind( $stream );
			$parts[] = $stream;
		}
		$count = count( $this->sheets );
		$zip   = new ZipWriter( $out );
		$zip->add_string( '[Content_Types].xml', self::content_types( $count ) );
		$zip->add_string( '_rels/.rels', self::root_rels() );
		$zip->add_string( 'xl/workbook.xml', $this->workbook( $range ) );
		$zip->add_string( 'xl/_rels/workbook.xml.rels', self::workbook_rels( $count ) );
		$zip->add_string( 'xl/styles.xml', self::styles( $this->styled ) );
		foreach ( $parts as $index => $stream ) {
			$zip->add_stream( 'xl/worksheets/sheet' . ( $index + 1 ) . '.xml', $stream );
		}
		$zip->finish();
		foreach ( $parts as $stream ) {
			fclose( $stream );
		}
	}

	public function rows(): int {
		return $this->sheets[0]['rows'];
	}

	private function write_row( int $sheet, array $cells, array $styles = array(), bool $hidden = false, int $style = 0 ): void {
		$r   = ++$this->sheets[ $sheet ]['rows'];
		$xml = '<row r="' . $r . '"' . ( $hidden ? ' hidden="1"' : '' ) . '>';
		foreach ( array_values( $cells ) as $i => $value ) {
			$ref  = self::column_letter( $i ) . $r;
			$code = $styles[ $i ] ?? $style;
			$s    = $code > 0 ? ' s="' . $code . '"' : '';
			if ( is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ) ) {
				$text = (string) $value;
				$xml .= '<c r="' . $ref . '"' . $s . '><v>' . $text . '</v></c>';
			} else {
				$text = self::clean( (string) $value );
				if ( '' === $text ) {
					continue;
				}
				$xml .= '<c r="' . $ref . '"' . $s . ' t="inlineStr"><is><t xml:space="preserve">' . htmlspecialchars( $text, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '</t></is></c>';
			}
			if ( ! $hidden ) {
				$this->sheets[ $sheet ]['widths'][ $i ] = max( $this->sheets[ $sheet ]['widths'][ $i ] ?? 0, mb_strlen( $text, 'UTF-8' ) );
			}
		}
		fwrite( $this->sheets[ $sheet ]['body'], $xml . '</row>' );
	}

	private static function cols( array $sheet ): string {
		$cols = '';
		for ( $i = 0; $i < $sheet['columns']; $i++ ) {
			$width = min( 80, max( 8, (int) ceil( ( $sheet['widths'][ $i ] ?? 0 ) * 1.1 ) + 2 ) );
			$cols .= '<col min="' . ( $i + 1 ) . '" max="' . ( $i + 1 ) . '" width="' . $width . '" customWidth="1"/>';
		}
		return $cols;
	}

	public static function column_letter( int $index ): string {
		$letters = '';
		for ( $n = $index + 1; $n > 0; $n = intdiv( $n - 1, 26 ) ) {
			$letters = chr( 65 + ( $n - 1 ) % 26 ) . $letters;
		}
		return $letters;
	}

	private static function serial( string $ymd ): int {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return 0;
		}
		$days = intdiv( gmmktime( 0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1] ) - gmmktime( 0, 0, 0, 12, 30, 1899 ), DAY_IN_SECONDS );
		return $ymd < '1900-03-01' ? $days - 1 : $days;
	}

	private static function error_style( string $style ): string {
		return in_array( $style, array( 'stop', 'warning', 'information' ), true ) ? $style : 'warning';
	}

	private static function attr( string $text ): string {
		return htmlspecialchars( self::clean( $text ), ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	private static function clean( string $s ): string {
		$clean = preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s );
		return null === $clean ? '' : $clean;
	}

	private static function sheet_title( string $title ): string {
		$title = trim( str_replace( array( ':', '\\', '/', '?', '*', '[', ']', "'" ), ' ', $title ) );
		$title = mb_substr( $title, 0, 31, 'UTF-8' );
		return '' === $title ? 'Sheet1' : $title;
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

	private function workbook( string $range ): string {
		$sheets = '';
		foreach ( $this->sheets as $index => $sheet ) {
			$sheets .= '<sheet name="' . htmlspecialchars( $sheet['title'], ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '" sheetId="' . ( $index + 1 ) . '"' . ( $sheet['hidden'] ? ' state="hidden"' : '' ) . ' r:id="rId' . ( $index + 1 ) . '"/>';
		}
		$names = '<definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">' . self::reference( $this->sheets[0]['title'], self::absolute( $range ) ) . '</definedName>';
		foreach ( $this->names as $name => $target ) {
			$names .= '<definedName name="' . htmlspecialchars( $name, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '">' . self::reference( $this->sheets[ $target[0] ]['title'], $target[1] ) . '</definedName>';
		}
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
			. '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
			. '<bookViews><workbookView/></bookViews>'
			. '<sheets>' . $sheets . '</sheets>'
			. '<definedNames>' . $names . '</definedNames>'
			. '</workbook>';
	}

	private static function reference( string $title, string $range ): string {
		return "'" . htmlspecialchars( $title, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . "'!" . $range;
	}

	private static function absolute( string $range ): string {
		return (string) preg_replace( '/([A-Z]+)(\d+)/', '\$$1\$$2', $range );
	}

	private static function styles( bool $required = false ): string {
		$fills = $required
			? '<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEDEDED"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFFCE4C4"/><bgColor indexed="64"/></patternFill></fill></fills>'
			: '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEDEDED"/><bgColor indexed="64"/></patternFill></fill></fills>';
		$xfs   = $required
			? '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="0" fontId="1" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs>'
			: '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs>';
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
			. '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			. '<fonts count="2"><font><sz val="11"/><name val="Calibri"/><family val="2"/></font><font><b/><sz val="11"/><name val="Calibri"/><family val="2"/></font></fonts>'
			. $fills
			. '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
			. '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
			. $xfs
			. '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
			. '</styleSheet>';
	}
}
