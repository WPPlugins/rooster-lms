<?php

namespace RoosterLMS\Blocks\Tables;

use RoosterLMS\Admin\RowActions;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\Offering;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\Rest\CohortsController;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\TableSource;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class PortalOfferingsTable extends PortalTable implements TableSource {

	public const ID = 'portal.offerings';

	public const VIEWS = array(
		'open'     => Offering::OPEN,
		'closed'   => Offering::CLOSED,
		'archived' => Offering::ARCHIVED,
	);

	private ?array $states = null;

	private array $titles = array();

	private ?\DateTimeZone $zone = null;

	public function id(): string {
		return self::ID;
	}

	public function view(): int {
		$view = (int) ( $this->context['view'] ?? 0 );
		return in_array( $view, self::VIEWS, true ) ? $view : Offering::OPEN;
	}

	public function unit_scope(): ?array {
		return $this->scope()->unit_scope( $this->org_id(), OrgScope::REPORT_MASK );
	}

	public function manages(): bool {
		return $this->scope()->can_manage( $this->org_id() );
	}

	public function states(): array {
		if ( null === $this->states ) {
			$this->states = Services::offering_repo()->state_counts( $this->org_id(), $this->unit_scope() );
		}
		return $this->states;
	}

	public function views(): array {
		$states = $this->states();
		$out    = array();
		foreach ( self::VIEWS as $key => $state ) {
			$out[ $key ] = array(
				'label' => Offering::label( $state ),
				'count' => (int) ( $states[ $state ] ?? 0 ),
			);
		}
		return $out;
	}

	public function columns(): array {
		return array(
			new Column( 'name', __( 'Offering', 'rooster-lms' ), false, 'start', false ),
			new Column( 'course', __( 'Course', 'rooster-lms' ) ),
			new Column( 'unit', UnitLabels::unit_word( $this->org_id() ) ),
			new Column( 'starts', __( 'Starts', 'rooster-lms' ), true ),
			new Column( 'ends', __( 'Ends', 'rooster-lms' ), true ),
			new Column( 'learners', __( 'Learners', 'rooster-lms' ), true, 'end' ),
			new Column( 'state', __( 'State', 'rooster-lms' ) ),
			new Column( 'actions', __( 'Actions', 'rooster-lms' ), false, 'end', false, true, false, true ),
		);
	}

	public function caption(): string {
		return __( 'Offerings', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		unset( $filtered );
		return match ( $this->view() ) {
			Offering::CLOSED => __( 'No closed offerings.', 'rooster-lms' ),
			Offering::ARCHIVED => __( 'No archived offerings.', 'rooster-lms' ),
			default => __( 'No open offerings.', 'rooster-lms' ),
		};
	}

	public function table_class(): string {
		return 'rooster-lms-report__table rooster-lms-org-offerings__table';
	}

	public function source(): TableSource {
		return $this;
	}

	public function can_view( int $user_id, array $context ): bool {
		$org = (int) ( $context['org'] ?? 0 );
		return $user_id > 0 && $org > 0 && OrgScope::for_user( $user_id )->can_manage_members( $org );
	}

	public function page( TableQuery $q ): TablePage {
		$state = $this->view();
		$total = (int) ( $this->states()[ $state ] ?? 0 );
		if ( 0 === $total ) {
			return new TablePage( array(), 0 );
		}
		$rows    = Services::offering_repo()->page_counted( $this->org_id(), $this->unit_scope(), array( 'state' => $state ), $q->orderby, 'desc' === $q->order, $q->offset(), $q->per_page );
		$courses = array_values( array_unique( array_map( static fn( array $r ): int => $r['offering']->course_id, $rows ) ) );
		if ( array() !== $courses ) {
			foreach ( Services::posts()->titles( ObjectType::COURSE, $courses, Switcher::current() ) as $id => $title ) {
				$this->titles[ (int) $id ] = (string) ( $title['title'] ?? '' );
			}
		}
		return new TablePage( $rows, $total );
	}

	private function local( ?string $utc ): string {
		if ( null === $utc || '' === $utc ) {
			return '';
		}
		$this->zone ??= CohortsController::zone( $this->org_id() );
		try {
			return ( new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( $this->zone )->format( 'Y-m-d H:i' );
		} catch ( \Exception $e ) {
			unset( $e );
			return '';
		}
	}

	public function row( mixed $row ): string {
		if ( ! is_array( $row ) || ! ( $row['offering'] ?? null ) instanceof Offering ) {
			return '';
		}
		$o      = $row['offering'];
		$course = (string) ( $this->titles[ $o->course_id ] ?? '' );
		$course = '' !== $course ? $course : '#' . $o->course_id;
		$name   = '' !== $o->name ? $o->name : $course;
		$unit   = $o->unit_id > 0 ? (string) ( UnitLabels::paths( $this->org_id(), array( $o->unit_id ), Switcher::current() )[ $o->unit_id ] ?? '' ) : '';
		$tone   = match ( $o->state ) {
			Offering::CLOSED => 'warning',
			Offering::ARCHIVED => 'secondary',
			default => 'success',
		};
		$state = (string) array_search( $o->state, self::VIEWS, true );
		return '<tr data-offering="' . esc_attr( (string) $o->id ) . '" data-state="' . esc_attr( $state ) . '"' . \RoosterLMS\UI\States::state_beside( $state ) . '>'
			. '<th scope="row">' . esc_html( $name ) . '</th>'
			. '<td>' . esc_html( $course ) . '</td>'
			. '<td>' . esc_html( '' !== $unit ? $unit : '—' ) . '</td>'
			. '<td>' . esc_html( $this->local( $o->starts_at ) ) . '</td>'
			. '<td>' . esc_html( $this->local( $o->ends_at ) ) . '</td>'
			. '<td>' . esc_html( Format::number( (int) $row['active'] ) ) . '</td>'
			. '<td>' . Ui::badge( Offering::label( $o->state ), $tone ) . '</td>'
			. '<td class="rooster-lms-org-offerings__actions">' . ( $this->manages() ? self::actions( $o, $name, (int) $row['active'] + (int) $row['withdrawn'] ) : '' ) . '</td>'
			. '</tr>';
	}

	private static function actions( Offering $o, string $name, int $enrolled ): string {
		$data    = ' data-kind="offering" data-id="' . esc_attr( (string) $o->id ) . '" data-wp-on--click="actions.lifecycle" data-wp-bind--disabled="context.busy"';
		$button  = static fn( string $op, string $label, string $confirm = '', bool $destructive = false ): string => '<button type="button" class="rooster-lms-button rooster-lms-button--sm ' . ( $destructive ? 'rooster-lms-button--dim rooster-lms-button--destructive' : 'rooster-lms-button--outline' ) . '" data-op="' . esc_attr( $op ) . '"' . $data
			. ( '' !== $confirm ? ' data-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>' . esc_html( $label ) . '</button>';
		$archive = __( 'Archive this offering? It leaves the list; its learners keep it read only.', 'rooster-lms' );
		$items   = match ( $o->state ) {
			Offering::OPEN => array(
				$button( 'close', __( 'Close', 'rooster-lms' ), __( 'Close this offering? Its learners keep it read only: nothing more can be completed in it.', 'rooster-lms' ) ),
				$button( 'archive', __( 'Archive', 'rooster-lms' ), $archive, true ),
			),
			Offering::CLOSED => array(
				$button( 'reopen', __( 'Open again', 'rooster-lms' ) ),
				$button( 'archive', __( 'Archive', 'rooster-lms' ), $archive, true ),
			),
			default => array( $button( 'restore', __( 'Restore', 'rooster-lms' ) ) ),
		};
		if ( 0 === $enrolled ) {
			$items[] = $button( 'delete', __( 'Delete', 'rooster-lms' ), RowActions::delete_question( $name ), true );
		}
		return implode( ' ', $items );
	}
}
