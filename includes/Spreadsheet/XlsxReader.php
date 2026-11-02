<?php

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader's property names.

namespace RoosterLMS\Spreadsheet;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class XlsxReader {

	public const MAX_ENTRY = 20971520;

	private const MAX_STRINGS = 200000;

	public const MAX_COLUMNS = 64;

	public static function open( string $path, int $max_rows = 2000 ): Sheet {
		$zip = ZipReader::open( $path );
		if ( ! $zip->has( 'xl/workbook.xml' ) ) {
			self::reject( 'type' );
		}
		$workbook = $zip->read( 'xl/workbook.xml', self::MAX_ENTRY );
		$info     = self::workbook( $workbook );
		$target   = 'xl/worksheets/sheet1.xml';
		if ( '' !== $info['rid'] && $zip->has( 'xl/_rels/workbook.xml.rels' ) ) {
			$found = self::relation( $zip->read( 'xl/_rels/workbook.xml.rels', self::MAX_ENTRY ), $info['rid'] );
			if ( '' !== $found ) {
				$target = str_starts_with( $found, '/' ) ? ltrim( $found, '/' ) : 'xl/' . $found;
			}
		}
		if ( ! $zip->has( $target ) ) {
			self::reject( 'type' );
		}
		$strings = $zip->has( 'xl/sharedStrings.xml' ) ? self::shared_strings( $zip->read( 'xl/sharedStrings.xml', self::MAX_ENTRY ) ) : array();
		$rows    = self::rows( $zip->read( $target, self::MAX_ENTRY ), $strings, $max_rows );
		return new Sheet( $info['date1904'], static fn() => $rows );
	}

	public static function sheets( string $path, int $max_rows = 2000, int $max_sheets = 300 ): array {
		$zip = ZipReader::open( $path );
		if ( ! $zip->has( 'xl/workbook.xml' ) ) {
			self::reject( 'type' );
		}
		$info = self::workbook( $zip->read( 'xl/workbook.xml', self::MAX_ENTRY ) );
		if ( count( $info['sheets'] ) > $max_sheets ) {
			self::reject( 'size' );
		}
		$rels    = $zip->has( 'xl/_rels/workbook.xml.rels' ) ? $zip->read( 'xl/_rels/workbook.xml.rels', self::MAX_ENTRY ) : '';
		$strings = $zip->has( 'xl/sharedStrings.xml' ) ? self::shared_strings( $zip->read( 'xl/sharedStrings.xml', self::MAX_ENTRY ) ) : array();
		$out     = array();
		foreach ( $info['sheets'] as $i => $sheet ) {
			$target = 'xl/worksheets/sheet' . ( $i + 1 ) . '.xml';
			if ( '' !== $sheet['rid'] && '' !== $rels ) {
				$found = self::relation( $rels, $sheet['rid'] );
				if ( '' !== $found ) {
					$target = str_starts_with( $found, '/' ) ? ltrim( $found, '/' ) : 'xl/' . $found;
				}
			}
			if ( ! $zip->has( $target ) ) {
				continue;
			}
			$rows  = self::rows( $zip->read( $target, self::MAX_ENTRY ), $strings, $max_rows );
			$out[] = array(
				'name'  => $sheet['name'],
				'sheet' => new Sheet( $info['date1904'], static fn() => $rows ),
			);
		}
		return $out;
	}

	private static function workbook( string $xml ): array {
		$out    = array(
			'date1904' => false,
			'rid'      => '',
			'sheets'   => array(),
		);
		$reader = self::reader( $xml );
		while ( self::next( $reader ) ) {
			if ( \XMLReader::ELEMENT !== $reader->nodeType ) {
				continue;
			}
			if ( 'workbookPr' === $reader->localName ) {
				$flag            = strtolower( (string) $reader->getAttribute( 'date1904' ) );
				$out['date1904'] = in_array( $flag, array( '1', 'true' ), true );
			} elseif ( 'sheet' === $reader->localName ) {
				$rid             = (string) $reader->getAttributeNs( 'id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships' );
				$out['rid']      = '' === $out['rid'] ? $rid : $out['rid'];
				$out['sheets'][] = array(
					'name' => (string) $reader->getAttribute( 'name' ),
					'rid'  => $rid,
				);
			}
		}
		$reader->close();
		return $out;
	}

	private static function relation( string $xml, string $rid ): string {
		$reader = self::reader( $xml );
		$target = '';
		while ( self::next( $reader ) ) {
			if ( \XMLReader::ELEMENT === $reader->nodeType && 'Relationship' === $reader->localName && $reader->getAttribute( 'Id' ) === $rid ) {
				$target = (string) $reader->getAttribute( 'Target' );
				break;
			}
		}
		$reader->close();
		return $target;
	}

	private static function shared_strings( string $xml ): array {
		$reader  = self::reader( $xml );
		$strings = array();
		$current = null;
		$skip    = 0;
		while ( self::next( $reader ) ) {
			$type = $reader->nodeType;
			$name = $reader->localName;
			if ( \XMLReader::ELEMENT === $type && 'si' === $name ) {
				$current = '';
				if ( $reader->isEmptyElement ) {
					$strings[] = '';
					$current   = null;
				}
			} elseif ( \XMLReader::END_ELEMENT === $type && 'si' === $name ) {
				$strings[] = (string) $current;
				$current   = null;
				if ( count( $strings ) > self::MAX_STRINGS ) {
					self::reject( 'size' );
				}
			} elseif ( \XMLReader::ELEMENT === $type && 'rPh' === $name && ! $reader->isEmptyElement ) {
				++$skip;
			} elseif ( \XMLReader::END_ELEMENT === $type && 'rPh' === $name ) {
				$skip = max( 0, $skip - 1 );
			} elseif ( null !== $current && 0 === $skip && \XMLReader::ELEMENT === $type && 't' === $name && ! $reader->isEmptyElement ) {
				$current .= $reader->readString();
			}
		}
		$reader->close();
		return $strings;
	}

	private static function rows( string $xml, array $strings, int $max_rows ): array {
		$reader = self::reader( $xml );
		$rows   = array();
		$row    = null;
		$cells  = array();
		$cell   = null;
		$next   = 1;
		while ( self::next( $reader ) ) {
			$type = $reader->nodeType;
			$name = $reader->localName;
			if ( \XMLReader::ELEMENT === $type && 'row' === $name ) {
				$row   = (int) $reader->getAttribute( 'r' );
				$row   = $row > 0 ? $row : $next;
				$next  = $row + 1;
				$cells = array();
				if ( $reader->isEmptyElement ) {
					$row = null;
				}
				continue;
			}
			if ( \XMLReader::END_ELEMENT === $type && 'row' === $name && null !== $row ) {
				if ( array() !== array_filter( $cells, static fn( $v ): bool => null !== $v && '' !== $v ) ) {
					if ( count( $rows ) >= $max_rows + 1 ) {
						self::reject( 'rows' );
					}
					ksort( $cells );
					$line = array();
					$last = (int) max( array_keys( $cells ) );
					for ( $i = 0; $i <= $last; $i++ ) {
						$line[] = $cells[ $i ] ?? null;
					}
					$rows[ $row ] = $line;
				}
				$row = null;
				continue;
			}
			if ( null === $row ) {
				continue;
			}
			if ( \XMLReader::ELEMENT === $type && 'c' === $name ) {
				$cell = array(
					'col'  => self::column( (string) $reader->getAttribute( 'r' ), count( $cells ) ),
					'type' => (string) $reader->getAttribute( 't' ),
					'v'    => null,
					'is'   => '',
				);
				if ( $reader->isEmptyElement ) {
					$cell = null;
				}
				continue;
			}
			if ( null === $cell ) {
				continue;
			}
			if ( \XMLReader::ELEMENT === $type && 'v' === $name && ! $reader->isEmptyElement ) {
				$cell['v'] = $reader->readString();
			} elseif ( \XMLReader::ELEMENT === $type && 't' === $name && ! $reader->isEmptyElement ) {
				$cell['is'] .= $reader->readString();
			} elseif ( \XMLReader::END_ELEMENT === $type && 'c' === $name ) {
				$value = self::value( $cell, $strings );
				if ( $cell['col'] >= self::MAX_COLUMNS ) {
					if ( null !== $value && '' !== $value ) {
						self::reject( 'size' );
					}
				} else {
					$cells[ $cell['col'] ] = $value;
				}
				$cell = null;
			}
		}
		$reader->close();
		return $rows;
	}

	private static function value( array $cell, array $strings ) {
		$v = $cell['v'];
		switch ( $cell['type'] ) {
			case 's':
				return null === $v ? null : ( $strings[ (int) $v ] ?? '' );
			case 'inlineStr':
				return $cell['is'];
			case 'b':
				return null === $v ? null : ( '1' === trim( $v ) ? '1' : '0' );
			case 'e':
				return null;
			case 'str':
			case 'd':
				return null === $v ? null : (string) $v;
			default:
				if ( null === $v || '' === trim( $v ) ) {
					return null;
				}
				if ( ! is_numeric( $v ) ) {
					return (string) $v;
				}
				return 1 === preg_match( '/^-?\d+$/', trim( $v ) ) && abs( (float) $v ) < PHP_INT_MAX ? (int) $v : (float) $v;
		}
	}

	private static function column( string $ref, int $fallback ): int {
		if ( 1 !== preg_match( '/^([A-Z]{1,3})\d*$/', strtoupper( $ref ), $m ) ) {
			return $fallback;
		}
		$n = 0;
		foreach ( str_split( $m[1] ) as $letter ) {
			$n = $n * 26 + ( ord( $letter ) - 64 );
		}
		return $n - 1;
	}

	private static function reader( string $xml ): \XMLReader {
		if ( false !== stripos( $xml, '<!DOCTYPE' ) || false !== stripos( $xml, '<!ENTITY' ) ) {
			self::reject( 'xml' );
		}
		$reader = new \XMLReader();
		if ( ! $reader->XML( $xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT ) ) {
			self::reject( 'xml' );
		}
		$reader->setParserProperty( \XMLReader::SUBST_ENTITIES, false );
		return $reader;
	}

	private static function next( \XMLReader $reader ): bool {
		$previous = libxml_use_internal_errors( true );
		try {
			$ok = @$reader->read(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- XMLReader warns on broken XML; the error becomes FILE_REJECTED.
			if ( ! $ok && array() !== libxml_get_errors() ) {
				libxml_clear_errors();
				self::reject( 'xml' );
			}
			return $ok;
		} finally {
			libxml_use_internal_errors( $previous );
		}
	}

	private static function reject( string $reason ): never {
		DomainError::raise( ErrorCode::FILE_REJECTED, array( 'reason' => $reason ) );
	}
}
