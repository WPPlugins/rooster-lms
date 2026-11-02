<?php

namespace RoosterLMS\Orgs\Registration;

use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\Org;

defined( 'ABSPATH' ) || exit;

final class SheetLayout {

	public function __construct(
		public readonly array $columns,
		public readonly string $meta,
		public readonly string $lang
	) {}

	public static function for( Org $org, string $lang, int $root_unit = 0, bool $with_path = false ): self {
		$lang = Language::normalize( $lang );
		$work = static fn(): self => self::build( $org, $lang, $root_unit, $with_path );
		if ( '' === $lang || Names::match( $lang ) === Names::match( Switcher::current() ) ) {
			return $work();
		}
		return Switcher::with( $lang, $work );
	}

	private static function build( Org $org, string $lang, int $root_unit, bool $with_path ): self {
		$set     = FieldSet::of( $org, $lang )->visible( FieldSet::visible_types( $org, $root_unit ) );
		$asked   = $set->asked();
		$last    = -1;
		$columns = array();
		foreach ( $asked as $i => $def ) {
			if ( FieldDef::LEVEL === $def->entry ) {
				$last = $i;
			}
		}
		if ( $with_path && -1 === $last ) {
			foreach ( $asked as $i => $def ) {
				if ( FieldDef::CORE === $def->entry && 'also_at' !== $def->core ) {
					$last = $i;
				}
			}
		}
		foreach ( $asked as $i => $def ) {
			$columns[] = array(
				'key'      => $def->sheet_key(),
				'cell'     => SheetKeys::cell( $def, $org ),
				'header'   => $def->shown(),
				'required' => $def->required(),
				'entry'    => $def->entry,
				'def'      => $def,
				'list'     => self::list_of( $def ),
			);
			if ( $with_path && $i === $last ) {
				$columns[] = self::fixed( SheetKeys::PATH, __( 'Unit path', 'rooster-lms' ), 'path', '' );
			}
		}
		foreach ( array(
			'manager'      => array( __( 'Manager', 'rooster-lms' ), 'yesno' ),
			'instructor'   => array( __( 'Instructor', 'rooster-lms' ), 'yesno' ),
			'manages'      => array( __( 'Manages', 'rooster-lms' ), '' ),
			'teaches'      => array( __( 'Teaches', 'rooster-lms' ), '' ),
			'status'       => array( __( 'Status', 'rooster-lms' ), 'status' ),
			'active_until' => array( __( 'Active until', 'rooster-lms' ), '' ),
		) as $key => $pair ) {
			$columns[] = self::fixed( $key, $pair[0], 'staff', $pair[1] );
		}
		return new self( $columns, SheetKeys::meta( $org, $set, $lang ), $lang );
	}

	private static function fixed( string $key, string $header, string $entry, string $list ): array {
		return array(
			'key'      => $key,
			'cell'     => SheetKeys::staff( $key ),
			'header'   => $header,
			'required' => false,
			'entry'    => $entry,
			'def'      => null,
			'list'     => $list,
		);
	}

	private static function list_of( FieldDef $def ): string {
		if ( FieldDef::CORE === $def->entry ) {
			return 'job_role' === $def->core ? 'job_role' : '';
		}
		if ( FieldDef::LEVEL === $def->entry ) {
			return $def->sheet_key();
		}
		return match ( $def->kind ) {
			'select' => $def->sheet_key(),
			'yesno' => 'yesno',
			default => '',
		};
	}

	public function keys_row(): array {
		return array_merge( array_column( $this->columns, 'cell' ), array( $this->meta ) );
	}

	public function headers(): array {
		return array_column( $this->columns, 'header' );
	}

	public function required(): array {
		return array_column( $this->columns, 'required' );
	}

	public function index( string $key ): int {
		foreach ( $this->columns as $i => $column ) {
			if ( $column['key'] === $key ) {
				return $i;
			}
		}
		return -1;
	}
}
