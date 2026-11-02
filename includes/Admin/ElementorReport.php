<?php

namespace RoosterLMS\Admin;

use RoosterLMS\I18n\Format;
use RoosterLMS\Import\MasterStudy\ElementorStep;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;

defined( 'ABSPATH' ) || exit;

final class ElementorReport {

	private const LINKS = 12;

	public static function html( ?array $report = null ): string {
		$report = $report ?? ElementorStep::report();
		if ( empty( $report['posts'] ) || ! is_array( $report['types'] ?? null ) ) {
			return '';
		}
		$dropped = is_array( $report['dropped'] ?? null ) ? $report['dropped'] : array();
		$unknown = is_array( $report['unknown'] ?? null ) ? $report['unknown'] : array();
		$html    = '<p class="rooster-lms-elementor-summary" data-posts="' . esc_attr( (string) (int) $report['posts'] ) . '" data-widgets="' . esc_attr( (string) (int) ( $report['widgets'] ?? 0 ) ) . '">' . esc_html(
			sprintf(
				/* translators: 1: number of documents, 2: number of widgets. */
				__( '%1$s Elementor documents hold %2$s MasterStudy widgets.', 'rooster-lms' ),
				Format::number( (int) $report['posts'] ),
				Format::number( (int) ( $report['widgets'] ?? 0 ) )
			)
		) . '</p>';
		$body = '';
		foreach ( $report['types'] as $type => $entry ) {
			$type   = (string) $type;
			$status = isset( $unknown[ $type ] ) ? __( 'Unknown: removed', 'rooster-lms' ) : ( isset( $dropped[ $type ] ) ? __( 'Removed (a note stays)', 'rooster-lms' ) : __( 'Converted', 'rooster-lms' ) );
			$links  = array();
			foreach ( array_slice( (array) ( $entry['posts'] ?? array() ), 0, self::LINKS ) as $post_id ) {
				$post_id = (int) $post_id;
				$url     = current_user_can( 'edit_post', $post_id ) ? (string) get_edit_post_link( $post_id ) : '';
				$links[] = '' === $url ? '#' . $post_id : '<a href="' . esc_url( $url ) . '">#' . $post_id . '</a>';
			}
			if ( count( (array) ( $entry['posts'] ?? array() ) ) > self::LINKS ) {
				$links[] = '…';
			}
			$body .= sprintf(
				'<tr data-type="%1$s"><td><code>%1$s</code></td><td>%2$s</td><td><code>%3$s</code></td><td>%4$s</td><td>%5$s</td></tr>',
				esc_html( $type ),
				esc_html( Format::number( (int) ( $entry['count'] ?? 0 ) ) ),
				esc_html( (string) ( $entry['target'] ?? '' ) ),
				esc_html( $status ),
				implode( ', ', $links )
			);
		}
		$html .= DataTable::bare(
			array(
				__( 'MasterStudy widget', 'rooster-lms' ),
				new Column( 'count', __( 'Widgets', 'rooster-lms' ), false, 'end' ),
				__( 'Becomes', 'rooster-lms' ),
				__( 'Outcome', 'rooster-lms' ),
				__( 'Posts', 'rooster-lms' ),
			),
			$body,
			'rooster-lms-elementor-report',
			__( 'MasterStudy widgets in Elementor documents', 'rooster-lms' )
		);
		$types = '';
		foreach ( (array) ( $report['post_types'] ?? array() ) as $post_type => $n ) {
			$types .= '<tr><th scope="row"><code>' . esc_html( (string) $post_type ) . '</code></th><td>' . esc_html( Format::number( (int) $n ) ) . '</td></tr>';
		}
		if ( '' !== $types ) {
			$html .= DataTable::bare( array( __( 'Post type', 'rooster-lms' ), new Column( 'documents', __( 'Documents', 'rooster-lms' ), false, 'end' ) ), $types, 'rooster-lms-elementor-post-types' );
		}
		return $html;
	}
}
