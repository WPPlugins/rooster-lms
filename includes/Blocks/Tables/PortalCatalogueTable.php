<?php

namespace RoosterLMS\Blocks\Tables;

use RoosterLMS\Blocks\CatalogueTree;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\TableSource;

defined( 'ABSPATH' ) || exit;

final class PortalCatalogueTable extends PortalTable implements TableSource {

	public const ID = 'portal.catalogue';

	private ?CatalogueTree $tree = null;

	public function id(): string {
		return self::ID;
	}

	public function with_tree( CatalogueTree $tree ): self {
		$copy       = clone $this;
		$copy->tree = $tree;
		return $copy;
	}

	public function columns(): array {
		return array(
			new Column( 'top', __( 'Top category', 'rooster-lms' ), true ),
			new Column( 'sub', __( 'Sub-category', 'rooster-lms' ), true ),
			new Column( 'course', __( 'Course', 'rooster-lms' ), true, 'start', false ),
		);
	}

	public function mode(): string {
		return 'local';
	}

	public function paging(): string {
		return 'none';
	}

	public function search_transport(): string {
		return 'get';
	}

	public function per_page_options(): array {
		return array( CatalogueTree::MAX_COURSES );
	}

	public function caption(): string {
		return __( 'Assigned courses', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		unset( $filtered );
		return __( 'No course is assigned to your organisation yet. Please contact your LMS administrator.', 'rooster-lms' );
	}

	public function table_class(): string {
		return 'rooster-lms-org-catalogue__table';
	}

	public function source(): TableSource {
		return $this;
	}

	public function can_view( int $user_id, array $context ): bool {
		$org = (int) ( $context['org'] ?? 0 );
		return $user_id > 0 && $org > 0 && \RoosterLMS\Orgs\OrgScope::for_user( $user_id )->can_view_reports( $org );
	}

	public function page( TableQuery $q ): TablePage {
		unset( $q );
		if ( null === $this->tree ) {
			return new TablePage( array(), 0 );
		}
		$rows = array();
		foreach ( $this->tree->courses as $id => $course ) {
			list( $top, $sub ) = $this->tree->path( (int) $id );
			$rows[]            = array(
				'id'    => (int) $id,
				'top'   => $top,
				'sub'   => $sub,
				'title' => $course['title'],
				'url'   => $course['url'],
			);
		}
		usort(
			$rows,
			static fn( array $a, array $b ): int => array( '' === $a['top'] ? 1 : 0, mb_strtolower( $a['top'] ), mb_strtolower( $a['sub'] ), mb_strtolower( $a['title'] ), $a['id'] )
				<=> array( '' === $b['top'] ? 1 : 0, mb_strtolower( $b['top'] ), mb_strtolower( $b['sub'] ), mb_strtolower( $b['title'] ), $b['id'] )
		);
		$last = array( null, null );
		foreach ( $rows as $i => $row ) {
			$rows[ $i ]['same_top'] = $row['top'] === $last[0];
			$rows[ $i ]['same_sub'] = $rows[ $i ]['same_top'] && $row['sub'] === $last[1];
			$last                   = array( $row['top'], $row['sub'] );
		}
		return new TablePage( $rows, count( $rows ) );
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$title = '' !== $row['url'] ? '<a href="' . esc_url( $row['url'] ) . '">' . esc_html( $row['title'] ) . '</a>' : esc_html( $row['title'] );
		return '<tr data-course="' . (int) $row['id'] . '">'
			. '<td' . ( $row['same_top'] ? ' class="is-repeat"' : '' ) . ' data-sort-value="' . esc_attr( $row['top'] ) . '">' . esc_html( $row['top'] ) . '</td>'
			. '<td' . ( $row['same_sub'] ? ' class="is-repeat"' : '' ) . ' data-sort-value="' . esc_attr( $row['sub'] ) . '">' . esc_html( $row['sub'] ) . '</td>'
			. '<th scope="row">' . $title . '</th>'
			. '</tr>';
	}
}
