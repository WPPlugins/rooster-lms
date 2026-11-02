<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class OrgRepository {

	private array $orgs = array();

	public function get( int $org_id ): ?Org {
		return $this->get_many( array( $org_id ) )[ $org_id ] ?? null;
	}

	public function get_many( array $org_ids ): array {
		$org_ids = CourseRepository::ids( $org_ids );
		$miss    = array_values( array_diff( $org_ids, array_keys( $this->orgs ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->orgs[ $id ] = null;
			}
			$rows = Db::rows(

					'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ') AND status <> %d',
					array_merge( array( Db::table( 'orgs' ) ), $miss, array( OrgStatus::DELETED->value ) )

			);
			foreach ( $rows as $row ) {
				$org                    = Org::from_row( $row );
				$this->orgs[ $org->id ] = $org;
			}
		}
		$out = array();
		foreach ( $org_ids as $id ) {
			if ( null !== $this->orgs[ $id ] ) {
				$out[ $id ] = $this->orgs[ $id ];
			}
		}
		return $out;
	}

	public function find_by_slug( string $slug ): ?Org {
		$row = Db::row( 'SELECT * FROM %i WHERE slug = %s AND status <> %d', Db::table( 'orgs' ), $slug, OrgStatus::DELETED->value );
		if ( null === $row ) {
			return null;
		}
		$org                    = Org::from_row( $row );
		$this->orgs[ $org->id ] = $org;
		return $org;
	}

	public function find_by_external_id( string $external_id ): ?Org {
		if ( '' === $external_id ) {
			return null;
		}
		$row = Db::row( 'SELECT * FROM %i WHERE external_id = %s AND status <> %d', Db::table( 'orgs' ), $external_id, OrgStatus::DELETED->value );
		if ( null === $row ) {
			return null;
		}
		$org                    = Org::from_row( $row );
		$this->orgs[ $org->id ] = $org;
		return $org;
	}

	public function page( OrgScope $scope, OrgListQuery $q ): array {
		global $wpdb;
		$per_page = max( 1, min( 100, $q->per_page ) );
		$page     = max( 1, $q->page );
		$where = SqlPart::of( 'o.status <> %d', OrgStatus::DELETED->value );
		if ( ! $scope->is_site_wide() && ! $scope->can_view_all_reports() ) {
			$ids = $scope->org_ids( 15 );
			if ( array() === $ids ) {
				return array(
					'rows'  => array(),
					'total' => 0,
				);
			}
			$where = $where->add( SqlPart::of( ' AND o.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) );
		}
		$where = $where->add( ApparentRoot::branch_where( 'o.id' ) );
		if ( null !== $q->status ) {
			$where = $where->add( SqlPart::of( ' AND o.status = %d', $q->status->value ) );
		} else {
			$where = $where->add( SqlPart::of( ' AND o.status <> %d', OrgStatus::PENDING->value ) );
		}
		if ( '' !== $q->external_id ) {
			$where = $where->add( SqlPart::of( ' AND o.external_id = %s', $q->external_id ) );
		}
		$names  = self::name_sql( $q->lang );
		$search = trim( $q->search );
		if ( '' !== $search ) {
			$where = $where->add( self::search_sql( $search, $names['translated'] ) );
		}
		$from = SqlPart::of( '%i o', Db::table( 'orgs' ) )->add( $names['join'] );
		$rows  = Db::rows( SqlPart::of( 'SELECT o.*, ' . $names['label'] . ' AS rl_label FROM ' )->add( $from )->add( ' WHERE ' )->add( $where )->add( ' ORDER BY ' . $names['label'] . ', o.id' )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $per_page, ( $page - 1 ) * $per_page ) ) );
		$out   = $this->remember( $rows );
		$total = ( 1 === $page && count( $out ) < $per_page ) ? count( $out ) : (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM ' )->add( $from )->add( ' WHERE ' )->add( $where ) );
		return array(
			'rows'  => $out,
			'total' => $total,
		);
	}

	public function names_page( int $after_id = 0, int $limit = 200, string $lang = '' ): array {
		global $wpdb;
		$rows = Db::rows( SqlPart::of( 'SELECT id, name FROM %i WHERE id > %d AND status NOT IN (%d, %d)', Db::table( 'orgs' ), max( 0, $after_id ), OrgStatus::PENDING->value, OrgStatus::DELETED->value )->add( ApparentRoot::branch_where( 'id' ) )->add( SqlPart::of( ' ORDER BY id LIMIT %d', max( 1, min( 500, $limit ) ) ) ) );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = (string) $row['name'];
		}
		$out = '' === $lang ? $out : \RoosterLMS\Domain\Services::strings()->translate_many( \RoosterLMS\I18n\TextObject::ORG, $out, $lang );
		return ApparentRoot::labels( $out, $lang );
	}

	public function deleted_name( int $org_id ): string {
		if ( $org_id <= 0 ) {
			return '';
		}
		return (string) Db::value( 'SELECT name FROM %i WHERE id = %d AND status = %d', Db::table( 'orgs' ), $org_id, OrgStatus::DELETED->value );
	}

	public function names( array $ids, string $lang = '' ): array {
		$out = array();
		foreach ( $this->get_many( $ids ) as $id => $org ) {
			$out[ $id ] = $org->name;
		}
		$out = '' === $lang ? $out : \RoosterLMS\Domain\Services::strings()->translate_many( \RoosterLMS\I18n\TextObject::ORG, $out, $lang );
		return ApparentRoot::labels( $out, $lang );
	}

	public static function name_sql( string $lang ): array {
		$lang = \RoosterLMS\I18n\Language::normalize( $lang );
		$none = array(
			'join'       => SqlPart::of( '' ),
			'label'      => 'o.name',
			'translated' => '',
		);
		if ( '' === $lang || \RoosterLMS\I18n\Names::default_language() === $lang ) {
			return $none;
		}
		$type = \RoosterLMS\I18n\TextObject::ORG;
		$sql  = \RoosterLMS\I18n\Providers::current()->string_sql( \RoosterLMS\I18n\Strings::group( $type ), \RoosterLMS\I18n\Strings::string_name_sql( $type, 'o.id' ), $lang, 'rl' );
		if ( $sql['join']->is_empty() ) {
			return $none;
		}
		return array(
			'join'       => $sql['join'],
			'label'      => 'COALESCE(' . $sql['value'] . ', o.name)',
			'translated' => $sql['value'],
		);
	}

	public static function search_sql( string $search, string $translated, array $kinds = array() ): SqlPart {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $search ) . '%';
		$sql = '' !== $translated
			? SqlPart::of( ' AND ( o.name LIKE %s OR o.slug LIKE %s OR o.external_id LIKE %s OR ', $like, $like, $like )->add( $translated )->add( SqlPart::of( ' LIKE %s', $like ) )
			: SqlPart::of( ' AND ( o.name LIKE %s OR o.slug LIKE %s OR o.external_id LIKE %s', $like, $like, $like );
		foreach ( $kinds as $kind ) {
			$sql = $sql->add( SqlPart::of( ' OR ' . $kind )->add( SqlPart::of( ' LIKE %s', $like ) ) );
		}
		return $sql->add( ' )' );
	}

	public static function kind_sql( string $lang ): array {
		$stored = "NULLIF(CASE WHEN JSON_VALID(o.settings) THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(o.settings, '$.kind')) AS CHAR) END, '')";
		$lang   = \RoosterLMS\I18n\Language::normalize( $lang );
		$none   = array(
			'join'   => SqlPart::of( '' ),
			'label'  => $stored,
			'search' => array( $stored ),
		);
		if ( '' === $lang || \RoosterLMS\I18n\Names::default_language() === $lang ) {
			return $none;
		}
		$type = \RoosterLMS\I18n\TextObject::ORG;
		$sql  = \RoosterLMS\I18n\Providers::current()->string_sql( \RoosterLMS\I18n\Strings::group( $type ), \RoosterLMS\I18n\Strings::string_name_sql( $type, 'o.id', OrgKind::FIELD ), $lang, 'rlk' );
		return $sql['join']->is_empty() ? $none : array(
			'join'   => $sql['join'],
			'label'  => 'COALESCE(' . $sql['value'] . ', ' . $stored . ')',
			'search' => array( $stored, $sql['value'] ),
		);
	}

	public function remember( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$org                    = Org::from_row( $row );
			$this->orgs[ $org->id ] = $org;
			$out[]                  = $org;
		}
		return $out;
	}

	public function forget( int $org_id ): void {
		unset( $this->orgs[ $org_id ] );
	}
}
