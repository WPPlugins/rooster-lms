<?php

// phpcs:disable WordPress.WP.AlternativeFunctions -- streams to php://output and php://temp, not the WordPress filesystem.

namespace RoosterLMS\Reports\Export;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\ApparentRoot;
use RoosterLMS\Orgs\Branch;
use RoosterLMS\Orgs\MemberRepository;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\Membership;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgUnitRepository;
use RoosterLMS\Orgs\Registration\FieldDef;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\FieldValues;
use RoosterLMS\Orgs\Registration\SheetLayout;
use RoosterLMS\Orgs\StaffImport;
use RoosterLMS\Orgs\StaffStatus;
use RoosterLMS\Spreadsheet\CsvWriter;
use RoosterLMS\Spreadsheet\XlsxWriter;
use RoosterLMS\Spreadsheet\ZipWriter;

defined( 'ABSPATH' ) || exit;

final class MembersExport {

	private const CHUNK = 1000;

	public const FILE_ROWS = StaffImport::MAX_ROWS;

	private int $in_scope = PHP_INT_MAX;

	public function __construct( private readonly int $file_rows = self::FILE_ROWS ) {}

	public static function filename( Org $org, string $ext ): string {
		$slug = null !== ApparentRoot::org_label( $org->id ) ? ApparentRoot::slug() : $org->slug;
		return sanitize_file_name( 'members-' . $slug . '-' . gmdate( 'Y-m-d' ) . '.' . $ext );
	}

	public function stream( OrgScope $scope, int $org_id, string $lang, ExportFormat $f, $out = null ): int {
		$scope->require_members( $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			\RoosterLMS\Domain\DomainError::raise( \RoosterLMS\Domain\ErrorCode::NOT_FOUND );
		}
		$lang = Language::normalize( $lang );
		$work = fn(): int => $this->write( $scope, $org, '' === $lang ? Switcher::current() : $lang, $f, $out );
		if ( '' === $lang || Names::match( $lang ) === Names::match( Switcher::current() ) ) {
			return $work();
		}
		return (int) Switcher::with( $lang, $work );
	}

	private function write( OrgScope $scope, Org $org, string $lang, ExportFormat $f, $out ): int {
		$layout = SheetLayout::for( $org, $lang, FieldSet::hidden_root( $org->id ), true );
		$branch = Branch::where( $scope, $org->id, 'm', OrgScope::MANAGE_MASK );
		$roots  = $scope->unit_scope( $org->id, OrgScope::MANAGE_MASK );
		$plan   = $this->plan( $org, $branch, $lang );
		$zip    = count( $plan ) > 1;
		$own    = null === $out;
		if ( $own ) {
			$out = fopen( 'php://output', 'wb' );
			if ( ! headers_sent() ) {
				nocache_headers();
				header( 'Content-Type: ' . ( $zip ? 'application/zip' : $f->content_type() ) );
				header( 'Content-Disposition: attachment; filename="' . self::filename( $org, $zip ? 'zip' : $f->value ) . '"' );
				header( 'X-Content-Type-Options: nosniff' );
			}
		}
		$count  = 0;
		$cursor = null;
		$writer = $zip ? new ZipWriter( $out ) : null;
		foreach ( $plan as $i => $file ) {
			if ( empty( $file['continue'] ) ) {
				$cursor = null;
			}
			$target = $zip ? fopen( 'php://temp/maxmemory:2097152', 'w+b' ) : $out;
			$count += $this->write_file( $target, $f, $layout, $org, $lang, $branch, $roots, $file, $cursor );
			if ( null !== $writer ) {
				rewind( $target );
				$writer->add_stream( sprintf( '%02d-%s.%s', $i + 1, sanitize_file_name( '' !== $file['label'] ? sanitize_title( $file['label'] ) : 'members' ), $f->value ), $target );
				fclose( $target );
			}
		}
		if ( null !== $writer ) {
			$writer->finish();
		}
		if ( $own ) {
			fclose( $out );
		}
		return $count;
	}

	private function plan( Org $org, SqlPart $branch, string $lang ): array {
		global $wpdb;
		$counts = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT COALESCE( m.location_id, 0 ) AS unit, COUNT(*) AS n FROM %i m WHERE m.org_id = %d AND m.left_at IS NULL', Db::table( 'org_members' ), $org->id )->add( $branch )->add( ' GROUP BY unit' ) ) as $row ) {
			$counts[ (int) $row['unit'] ] = (int) $row['n'];
		}
		$this->in_scope = array_sum( $counts );
		$whole = array(
			'units'    => null,
			'none'     => true,
			'limit'    => PHP_INT_MAX,
			'continue' => false,
			'label'    => '',
		);
		$max = max( 1, $this->file_rows );
		if ( array_sum( $counts ) <= $max ) {
			return array( $whole );
		}
		$order = array( 0 );
		$root  = 0;
		foreach ( Services::org_unit_repo()->for_org( $org->id, true ) as $unit ) {
			if ( 0 === $unit->depth ) {
				$root = $unit->id;
				continue;
			}
			$order[] = $unit->id;
		}
		if ( $root > 0 && isset( $counts[ $root ] ) ) {
			$counts[0] = ( $counts[0] ?? 0 ) + $counts[ $root ];
			unset( $counts[ $root ] );
		}
		foreach ( array_keys( $counts ) as $unit ) {
			if ( ! in_array( $unit, $order, true ) ) {
				$order[] = $unit;
			}
		}
		$files = array();
		$group = array();
		$size  = 0;
		$flush = static function () use ( &$files, &$group, &$size, $max ): void {
			if ( array() !== $group ) {
				$files[] = array(
					'units'    => array_values( array_filter( $group, static fn( int $u ): bool => $u > 0 ) ),
					'none'     => in_array( 0, $group, true ),
					'limit'    => $max,
					'continue' => false,
					'label'    => '',
					'first'    => $group[0],
				);
			}
			$group = array();
			$size  = 0;
		};
		foreach ( $order as $unit ) {
			$n = $counts[ $unit ] ?? 0;
			if ( $n <= 0 ) {
				continue;
			}
			if ( $n > $max ) {
				$flush();
				$parts = (int) ceil( $n / $max );
				for ( $k = 0; $k < $parts; $k++ ) {
					$files[] = array(
						'units'    => 0 === $unit ? array() : array( $unit ),
						'none'     => 0 === $unit,
						'limit'    => $max,
						'continue' => $k > 0,
						'label'    => '',
						'first'    => $unit,
						'part'     => $k + 1,
					);
				}
				continue;
			}
			if ( $size + $n > $max ) {
				$flush();
			}
			$group[] = $unit;
			$size   += $n;
		}
		$flush();
		if ( $root > 0 ) {
			foreach ( $files as $i => $file ) {
				if ( $file['none'] ) {
					$files[ $i ]['units'][] = $root;
				}
			}
		}
		$firsts = array_values( array_filter( array_map( static fn( array $file ): int => (int) $file['first'], $files ) ) );
		$paths  = array() === $firsts ? array() : Services::org_unit_repo()->path_labels( $firsts, $lang, ' - ' );
		$out    = array();
		foreach ( $files as $file ) {
			$label = (int) $file['first'] > 0 ? (string) ( $paths[ (int) $file['first'] ] ?? '' ) : __( 'Organisation', 'rooster-lms' );
			if ( isset( $file['part'] ) ) {
				$label .= ' ' . $file['part'];
			}
			$out[] = array(
				'units'    => $file['units'],
				'none'     => $file['none'],
				'limit'    => $file['limit'],
				'continue' => $file['continue'],
				'label'    => $label,
			);
		}
		return $out;
	}

	private function write_file( $out, ExportFormat $f, SheetLayout $layout, Org $org, string $lang, SqlPart $branch, ?array $roots, array $file, ?array &$cursor ): int {
		$xlsx = null;
		$csv  = null;
		if ( ExportFormat::XLSX === $f ) {
			$xlsx = new XlsxWriter(
				__( 'Staff', 'rooster-lms' ),
				$layout->headers(),
				array(
					'header_row'       => 2,
					'freeze'           => 'A3',
					'autofilter_row'   => 2,
					'required'         => $layout->required(),
					'hidden_first_row' => $layout->keys_row(),
				)
			);
		} else {
			$csv = new CsvWriter( $out, $layout->keys_row() );
			$csv->add_row( $layout->headers() );
		}
		$count = 0;
		while ( $count < $file['limit'] ) {
			$rows = $this->chunk( $org, $branch, $file, $cursor, (int) min( self::CHUNK, $file['limit'] - $count ) );
			if ( array() === $rows ) {
				break;
			}
			foreach ( $this->cells( $org, $layout, $lang, $rows, $roots ) as $cells ) {
				if ( null !== $xlsx ) {
					$xlsx->add_row( $cells );
				} else {
					$csv->add_row( $cells );
				}
				++$count;
			}
			$last   = end( $rows );
			$cursor = array( (string) $last['name_key'], (int) $last['user_id'] );
			Services::member_repo()->forget_all();
			if ( count( $rows ) < self::CHUNK ) {
				break;
			}
		}
		if ( null !== $xlsx ) {
			$xlsx->write_to( $out );
		}
		return $count;
	}

	private function chunk( Org $org, SqlPart $branch, array $file, ?array $cursor, int $limit ): array {
		global $wpdb;
		$ride  = FieldSet::for_settings( $org->settings )->has_fields() && FieldValues::ready() ? SqlPart::of( ', ' )->add( FieldValues::ride_current_sql( 'm' ) ) : SqlPart::of( '' );
		$where = SqlPart::of( ' WHERE m.org_id = %d AND m.left_at IS NULL', $org->id )->add( $branch );
		$hint  = $branch->is_empty() || $this->in_scope >= MemberRepository::NAME_INDEX_MIN ? MemberRepository::NAME_INDEX : '';
		if ( null !== $file['units'] ) {
			$any  = array();
			$hint = '';
			if ( array() !== $file['units'] ) {
				$any[] = 'm.location_id IN (' . implode( ',', array_map( 'intval', $file['units'] ) ) . ')';
			}
			if ( $file['none'] ) {
				$any[] = 'm.location_id IS NULL';
			}
			$where = $where->add( array() === $any ? ' AND 1 = 0' : ' AND ( ' . implode( ' OR ', $any ) . ' )' );
		}
		if ( null !== $cursor ) {
			$where = $where->add( SqlPart::of( ' AND ( m.name_key > %s OR ( m.name_key = %s AND m.user_id > %d ) )', $cursor[0], $cursor[0], $cursor[1] ) );
		}
		return Db::rows( SqlPart::of( 'SELECT m.*' )->add( $ride )->add( ' ' )->add( SqlPart::of( 'FROM %i m', Db::table( 'org_members' ) ) )->add( $hint )->add( $where )->add( ' ORDER BY m.name_key ASC, m.user_id ASC' )->add( SqlPart::of( ' LIMIT %d', max( 1, $limit ) ) ) );
	}

	private function cells( Org $org, SheetLayout $layout, string $lang, array $rows, ?array $roots = null ): array {
		global $wpdb;
		$ids     = array_map( static fn( array $r ): int => (int) $r['user_id'], $rows );
		$users   = MemberRepository::users( $ids );
		$values  = FieldSet::for_settings( $org->settings )->has_fields() ? FieldValues::from_current_rows( $org->id, $rows ) : array();
		$typed   = $org->settings->type_mode();
		$tree    = Services::org_unit_repo();
		$multi   = $org->settings->multi_unit && -1 !== $layout->index( 'also_at' );
		$placed  = $multi ? Services::placement_repo()->for_members( $org->id, $ids, $roots ) : array();
		$members = array();
		$roles   = array();
		$units   = array();
		update_meta_cache( 'user', $ids );
		foreach ( $rows as $row ) {
			$m         = Membership::from_row( $row );
			$members[] = $m;
			$roles[]   = $m->job_role_id;
			if ( $m->location_id > 0 ) {
				$units[ $m->location_id ] = true;
			}
			foreach ( $placed[ $m->user_id ]['units'] ?? array() as $unit ) {
				$units[ (int) $unit['unit'] ] = true;
			}
		}
		$assigned = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT user_id, unit_id, roles FROM %i WHERE org_id = %d AND open_slot = 1 AND user_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'role_assignments' ), $org->id ), $ids ) )->add( OrgUnitRepository::subtree_where( 'unit_id', $roots ) )->add( ' ORDER BY user_id, unit_id' ) ) as $row ) {
			$assigned[ (int) $row['user_id'] ][ (int) $row['unit_id'] ] = (int) $row['roles'];
			$units[ (int) $row['unit_id'] ]                             = true;
		}
		$tree->for_org( $org->id, true );
		$chains = array();
		$need   = array();
		$hidden = array();
		foreach ( $members as $m ) {
			$chains[ $m->user_id ] = $m->location_id > 0 ? $tree->ancestor_ids( $m->location_id ) : array();
			if ( null !== $roots && array() !== $chains[ $m->user_id ] && array() === array_intersect( $chains[ $m->user_id ], $roots ) ) {
				$hidden[ $m->user_id ] = true;
				unset( $units[ $m->location_id ] );
				$chains[ $m->user_id ] = array();
			}
			foreach ( $chains[ $m->user_id ] as $id ) {
				$need[ $id ] = true;
			}
		}
		$names = array() === $need ? array() : $tree->names( array_keys( $need ), $lang );
		$paths = array() === $units ? array() : $tree->path_labels( array_keys( $units ), $lang );
		$jobs  = Services::job_role_repo()->names( $roles, $lang );
		$yes   = __( 'Yes', 'rooster-lms' );
		$no    = __( 'No', 'rooster-lms' );
		$own   = array() === $values ? array() : self::field_columns( $layout );
		$out   = array();
		foreach ( $members as $m ) {
			$user  = $users[ $m->user_id ] ?? array(
				'display_name' => '',
				'user_email'   => '',
			);
			$level = array();
			foreach ( $chains[ $m->user_id ] as $id ) {
				$unit = $tree->get( $id );
				if ( null !== $unit && $unit->depth > 0 ) {
					$level[ $typed ? $unit->type_id : $unit->depth ] = (string) ( $names[ $id ] ?? '' );
				}
			}
			$manages = array();
			$teaches = array();
			foreach ( $assigned[ $m->user_id ] ?? array() as $unit => $bits ) {
				if ( 0 !== ( $bits & MemberRole::MANAGER->value ) ) {
					$manages[] = (string) ( $paths[ $unit ] ?? '' );
				}
				if ( 0 !== ( $bits & MemberRole::INSTRUCTOR->value ) ) {
					$teaches[] = (string) ( $paths[ $unit ] ?? '' );
				}
			}
			$also = array();
			foreach ( $placed[ $m->user_id ]['units'] ?? array() as $unit ) {
				if ( empty( $unit['primary'] ) ) {
					$also[] = (string) ( $paths[ (int) $unit['unit'] ] ?? '' );
				}
			}
			$cells = array();
			$held  = $values[ $m->user_id ] ?? array();
			foreach ( $layout->columns as $c => $column ) {
				if ( isset( $own[ $c ] ) ) {
					$value   = $held[ $own[ $c ]['id'] ] ?? null;
					$cells[] = null === $value ? '' : match ( $own[ $c ]['kind'] ) {
						'select' => (string) ( $own[ $c ]['map'][ (int) $value ] ?? '' ),
						'yesno' => '' === $value ? '' : ( '1' === $value ? $yes : $no ),
						default => $value,
					};
					continue;
				}
				$def     = $column['def'];
				$cells[] = match ( $column['key'] ) {
					'first_name' => (string) get_user_meta( $m->user_id, 'first_name', true ),
					'last_name' => (string) get_user_meta( $m->user_id, 'last_name', true ),
					'email' => (string) $user['user_email'],
					'job_role' => $m->job_role_id > 0 ? (string) ( $jobs[ $m->job_role_id ] ?? '' ) : '',
					'also_at' => implode( ' | ', array_filter( $also, 'strlen' ) ),
					'path' => $m->location_id > 0 && ! isset( $hidden[ $m->user_id ] ) ? (string) ( $paths[ $m->location_id ] ?? '' ) : '',
					'manager' => 0 !== ( $m->roles & MemberRole::MANAGER->value ) ? $yes : $no,
					'instructor' => 0 !== ( $m->roles & MemberRole::INSTRUCTOR->value ) ? $yes : $no,
					'manages' => implode( ' | ', array_filter( $manages, 'strlen' ) ),
					'teaches' => implode( ' | ', array_filter( $teaches, 'strlen' ) ),
					'status' => StaffStatus::label( $m->status->slug() ),
					'active_until' => null === $m->active_until ? '' : StaffStatus::to_dmy( $m->active_until ),
					default => self::entry_cell( $def, $level, $held ),
				};
			}
			$out[] = $cells;
		}
		return $out;
	}

	private static function field_columns( SheetLayout $layout ): array {
		$out = array();
		foreach ( $layout->columns as $c => $column ) {
			$def = $column['def'];
			if ( ! $def instanceof FieldDef || FieldDef::FIELD !== $def->entry ) {
				continue;
			}
			$map = array();
			if ( 'select' === $def->kind ) {
				foreach ( $def->opts as $opt ) {
					$map[ (int) $opt['id'] ] ??= (string) ( $opt['shown'] ?? $opt['label'] ?? '' );
				}
			}
			$out[ $c ] = array(
				'id'   => $def->id,
				'kind' => $def->kind,
				'map'  => $map,
			);
		}
		return $out;
	}

	private static function entry_cell( ?FieldDef $def, array $level, array $values ): string {
		if ( null === $def ) {
			return '';
		}
		if ( FieldDef::LEVEL === $def->entry ) {
			return (string) ( $level[ $def->type_id ] ?? '' );
		}
		if ( FieldDef::FIELD === $def->entry ) {
			return isset( $values[ $def->id ] ) ? FieldValues::cell( $def, (string) $values[ $def->id ] ) : '';
		}
		return '';
	}
}
