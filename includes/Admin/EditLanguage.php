<?php

namespace RoosterLMS\Admin;

use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\UI\Column;

defined( 'ABSPATH' ) || exit;

final class EditLanguage {

	public const COLUMN = 'languages';

	public static function column(): ?Column {
		$langs = NameFields::column_languages();
		if ( array() === $langs ) {
			return null;
		}
		return new Column( self::COLUMN, implode( ' · ', array_map( array( Names::class, 'native_name' ), $langs ) ), false, 'start', true, true, false, false, NameFields::column_header() );
	}

	public static function with_column( array $columns, string $after = 'name' ): array {
		$column = self::column();
		if ( null === $column ) {
			return $columns;
		}
		$out = array();
		foreach ( $columns as $c ) {
			$out[] = $c;
			if ( $c->key === $after ) {
				$out[] = $column;
			}
		}
		return $out;
	}

	public static function cell( array $state, int $id, string $edit_url ): string {
		if ( array() === NameFields::column_languages() ) {
			return '';
		}
		return '<td class="rooster-lms-lang-cell">' . NameFields::column_cell( $state, $id, $edit_url ) . '</td>';
	}

	public static function state( TextObject $type, array $defaults ): array {
		return array() === NameFields::column_languages() || array() === $defaults ? array() : NameFields::column_state( $type, $defaults );
	}

	public static function posted(): string {
		$lang = NameFields::posted_language();
		return '' !== $lang ? $lang : Names::default_language();
	}

	public static function back( string $url ): string {
		if ( ! NameFields::multilingual() || '' === Request::posted_text( NameFields::LANG_FIELD, 35 ) ) {
			return $url;
		}
		return add_query_arg( NameFields::LANG_ARG, self::posted(), $url );
	}

	public static function link( string $url ): string {
		if ( ! NameFields::multilingual() ) {
			return $url;
		}
		return add_query_arg( NameFields::LANG_ARG, NameFields::language(), $url );
	}

	public static function keep( string $url ): string {
		if ( ! NameFields::multilingual() ) {
			return $url;
		}
		$asked = Request::text( NameFields::LANG_ARG, 35 );
		return '' !== $asked && '' !== Names::match( $asked ) ? add_query_arg( NameFields::LANG_ARG, NameFields::language(), $url ) : $url;
	}
}
