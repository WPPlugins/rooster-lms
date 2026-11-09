<?php

namespace RoosterLMS\Admin\MA;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\MA\Tables\GradeScalesTable;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Grades\GradeScale;
use RoosterLMS\Grades\GradeScales;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\LibraryTable;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class GradeScalesPage {

	public const SLUG = 'rooster-lms-grade-scales';

	public const PAGE = 'grade_scales';

	public const CAP = AdminModule::SETTINGS_CAP;

	public const SAVE    = 'rooster_lms_w2_scale_save';
	public const MAKE_DEFAULT = 'rooster_lms_w2_scale_default';
	public const ARCHIVE = 'rooster_lms_w2_scale_archive';
	public const RESTORE = 'rooster_lms_w2_scale_restore';
	public const DELETE  = 'rooster_lms_w2_scale_delete';
	public const BULK    = 'rooster_lms_w2_scales_bulk';

	public const ACTIONS = array(
		self::SAVE    => 'save',
		self::MAKE_DEFAULT => 'make_default',
		self::ARCHIVE => 'archive',
		self::RESTORE => 'restore',
		self::DELETE  => 'delete',
		self::BULK    => 'bulk',
	);

	private const STARTER = array(
		array( 90, 'A' ),
		array( 80, 'B' ),
		array( 70, 'C' ),
		array( 60, 'D' ),
		array( 0, 'F' ),
	);

	private const REASONS = array();

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- a Rooster site capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to manage grade scales.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		$action = Request::action();
		if ( 'new' === $action || 'edit' === $action ) {
			$this->render_form( 'edit' === $action ? Services::grade_scales()->get( Request::int( 'scale' ) ) : null );
			return;
		}
		$archived = 'archived' === Request::key( 'scale_status' );
		Page::open(
			self::PAGE,
			array(
				'class'   => 'rooster-lms-ma-scales-page',
				'actions' => Ui::button(
					__( 'Add grade scale', 'rooster-lms' ),
					'primary',
					array(
						'href' => self::url( array( 'action' => 'new' ) ),
						'size' => 'sm',
					)
				),
			)
		);
		$active = 0;
		$gone   = 0;
		foreach ( Services::grade_scales()->all( true ) as $scale ) {
			1 === $scale->state ? ++$active : ++$gone;
		}
		$views = StateViews::table(
			self::url(),
			'scale_status',
			array(
				'active'   => array(
					'label' => __( 'Active', 'rooster-lms' ),
					'count' => $active,
				),
				'archived' => array(
					'label' => __( 'Archived', 'rooster-lms' ),
					'count' => $gone,
				),
			),
			$archived ? 'archived' : 'active'
		);
		Card::open( self::PAGE, 'scales', array( 'flush' => true ) );
		DataTable::display( ( new GradeScalesTable() )->with_context( $archived ? array( 'archived' => 1 ) : array() )->with_views( $views ) );
		Card::footer();
		Card::note( __( 'A quiz uses its own scale, else its course\'s, else the default scale; without any, results show the percentage only.', 'rooster-lms' ) );
		Card::close();
		Page::close();
	}

	private function render_form( ?GradeScale $scale ): void {
		$open = array(
			'class'   => 'rooster-lms-ma-scales-page',
			'pin'     => false,
			'actions' => Ui::button(
				__( 'Back to the grade scales', 'rooster-lms' ),
				'outline',
				array(
					'href' => self::url(),
					'size' => 'sm',
				)
			),
		);
		if ( null === $scale ) {
			$open['entry'] = self::PAGE;
		} else {
			$open['record'] = $scale->name;
			$open['meta']   = $scale->is_default ? Ui::badge( __( 'Default', 'rooster-lms' ), 'primary' ) : '';
		}
		Page::open( self::PAGE, $open );
		echo wp_kses( AdminPost::form( self::SAVE, null === $scale ? 0 : $scale->id ), Kses::admin() );
		Card::open( self::PAGE, 'editor', array( 'pin' => false ) );
		Card::rows(
			array(
				Field::row(
					__( 'Name', 'rooster-lms' ),
					'<input type="text" class="' . esc_attr( Ui::input_class( 'regular-text', array( 'medium' => true ) ) ) . '" id="rooster-lms-scale-name" name="name" required maxlength="' . esc_attr( (string) GradeScales::NAME_MAX ) . '" value="' . esc_attr( null === $scale ? '' : $scale->name ) . '" dir="auto" />',
					'',
					array(
						'for'      => 'rooster-lms-scale-name',
						'required' => true,
					)
				),
				Field::row(
					__( 'Default', 'rooster-lms' ),
					\RoosterLMS\UI\Ui::kit_toggle( 'is_default', null !== $scale && $scale->is_default, array( 'id' => 'rooster-lms-scale-default', 'label' => __( 'The site\'s default scale (for courses and quizzes without one of their own)', 'rooster-lms' ) ) )
						?? '<input type="hidden" name="is_default" value="0" /><label class="rooster-lms-toggle"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" id="rooster-lms-scale-default" name="is_default" value="1"' . checked( null !== $scale && $scale->is_default, true, false ) . ' /> <span class="rooster-lms-toggle__label">' . esc_html__( 'The site\'s default scale (for courses and quizzes without one of their own)', 'rooster-lms' ) . '</span></label>',
					'',
					array( 'layout' => 'check' )
				),
			)
		);
		$bands = null === $scale ? array_map(
			static fn( array $b ): array => array(
				'min_percent' => $b[0],
				'label'       => $b[1],
				'points'      => null,
			),
			self::STARTER
		) : array_reverse( $scale->bands );
		$rows  = '';
		foreach ( array_values( $bands ) as $i => $band ) {
			$rows .= self::band_row( (string) $i, (string) ( $band['min_percent'] + 0 ), (string) $band['label'], null === $band['points'] ? '' : (string) ( $band['points'] + 0 ) );
		}
		echo '<h3>' . esc_html__( 'Bands', 'rooster-lms' ) . '</h3>';
		echo wp_kses(
			'<div id="rooster-lms-ma-bands">' . LibraryTable::editable(
				array(
					new Column( 'min_percent', __( 'From (percent)', 'rooster-lms' ) ),
					new Column( 'label', __( 'Label', 'rooster-lms' ) ),
					new Column( 'points', __( 'Points (optional)', 'rooster-lms' ) ),
					new Column( 'actions', __( 'Actions', 'rooster-lms' ), sr_only: true, width: 'min' ),
				),
				$rows,
				self::band_row( '__i__', '', '', '' ),
				__( 'Bands', 'rooster-lms' ),
				'rooster-lms-ma-bands',
				array( 'cards' => true )
			) . '</div>'
			. '<p>' . Ui::button(
				__( 'Add band', 'rooster-lms' ),
				'secondary',
				array(
					'type'                => 'button',
					'data-rl-ma-add-band' => 'rooster-lms-ma-bands',
				)
			) . '</p>'
			. '<p class="rooster-lms-ma-preview"><label for="rooster-lms-ma-preview">' . esc_html__( 'Try a score', 'rooster-lms' ) . '</label> <input type="number" id="rooster-lms-ma-preview" class="' . esc_attr( Ui::input_class( 'small-text', array( 'short' => true ) ) ) . '" min="0" max="100" step="0.01" value="75" data-rl-ma-preview="1" aria-controls="rooster-lms-ma-preview-out" /> <span aria-hidden="true">% →</span> <span class="rooster-lms-ma-preview__out" id="rooster-lms-ma-preview-out" role="status" aria-live="polite">' . esc_html( null === $scale ? 'C' : (string) ( $scale->band_of( 75.0 )['label'] ?? '' ) ) . '</span></p>',
			Kses::admin()
		);
		Card::footer();
		Card::note( __( 'A band applies from its percent up to the next band. Give the lowest band 0 so every score gets a label.', 'rooster-lms' ) );
		echo wp_kses( Ui::button( null === $scale ? __( 'Add grade scale', 'rooster-lms' ) : __( 'Save grade scale', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ), Kses::admin() );
		Card::close();
		echo '</form>';
		Page::close();
	}

	private static function band_row( string $i, string $min, string $label, string $points ): string {
		return '<tr data-rl-ma-band="1">'
			. '<td><input type="number" min="0" max="100" step="0.01" name="bands[' . esc_attr( $i ) . '][min_percent]" value="' . esc_attr( $min ) . '" data-rl-ma-min="1" aria-label="' . esc_attr__( 'From (percent)', 'rooster-lms' ) . '" /></td>'
			. '<td><input type="text" maxlength="' . esc_attr( (string) GradeScales::LABEL_MAX ) . '" name="bands[' . esc_attr( $i ) . '][label]" value="' . esc_attr( $label ) . '" data-rl-ma-label="1" aria-label="' . esc_attr__( 'Label', 'rooster-lms' ) . '" dir="auto" /></td>'
			. '<td><input type="number" min="0" max="9999" step="0.01" name="bands[' . esc_attr( $i ) . '][points]" value="' . esc_attr( $points ) . '" aria-label="' . esc_attr__( 'Points (optional)', 'rooster-lms' ) . '" /></td>'
			. '<td><button type="button" class="' . esc_attr( ( Ui::kit_markup() ? 'rooster-admin-table__action' : 'button-link' ) . ' is-destructive' ) . '" data-rl-ma-remove-band="1">' . esc_html__( 'Remove', 'rooster-lms' ) . '</button></td></tr>';
	}

	private static function posted_bands(): array {
		$out = array();
		foreach ( Request::posted_rows( 'bands' ) as $row ) {
			$min   = trim( (string) ( $row['min_percent'] ?? '' ) );
			$label = trim( (string) ( $row['label'] ?? '' ) );
			if ( '' === $min && '' === $label ) {
				continue;
			}
			$out[] = array(
				'min_percent' => $min,
				'label'       => $label,
				'points'      => trim( (string) ( $row['points'] ?? '' ) ),
			);
		}
		return $out;
	}

	public function save(): void {
		$id      = AdminPost::verify( self::SAVE, self::CAP );
		$name    = Request::posted_text( 'name', GradeScales::NAME_MAX + 1 );
		$default = Request::posted_flag( 'is_default' );
		$bands   = self::posted_bands();
		$new     = 0;
		$key     = AdminPost::attempt(
			static function () use ( $id, $name, $default, $bands, &$new ): string {
				$scales = Services::grade_scales();
				$new    = $id > 0 ? $scales->update( $id, $name, $bands, $default, null, AdminPost::actor() )->id : $scales->create( $name, $bands, $default, AdminPost::actor() )->id;
				return 'w2_saved';
			},
			self::REASONS
		)[0];
		$back    = 'w2_saved' === $key ? self::url() : self::url( $id > 0 ? array( 'action' => 'edit', 'scale' => $id ) : array( 'action' => 'new' ) );
		AdminPost::redirect( $back, $key );
	}

	public function make_default(): void {
		$id  = AdminPost::verify( self::MAKE_DEFAULT, self::CAP );
		$key = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::grade_scales()->update( $id, null, null, true, null, AdminPost::actor() );
				return 'w2_saved';
			}
		)[0];
		AdminPost::redirect( AdminPost::back( self::url() ), $key );
	}

	public function archive(): void {
		$id = AdminPost::verify( self::ARCHIVE, self::CAP );
		$this->set_archived( $id, true );
	}

	public function restore(): void {
		$id = AdminPost::verify( self::RESTORE, self::CAP );
		$this->set_archived( $id, false );
	}

	private function set_archived( int $id, bool $archived ): void {
		$key = AdminPost::attempt(
			static function () use ( $id, $archived ): string {
				Services::grade_scales()->update( $id, null, null, null, $archived, AdminPost::actor() );
				return $archived ? 'object_archived' : 'object_restored';
			}
		)[0];
		AdminPost::redirect( AdminPost::back( self::url() ), $key );
	}

	public function delete(): void {
		$id   = AdminPost::verify( self::DELETE, self::CAP );
		$back = AdminPost::back( self::url() );
		try {
			Services::grade_scales()->delete( $id, AdminPost::actor() );
			$key = 'object_deleted';
		} catch ( DomainError $e ) {
			$key = AdminPost::in_use( $e, RowActions::url( self::ARCHIVE, $id ) );
		} catch ( \RoosterLMS\Data\DbError $e ) {
			unset( $e );
			$key = ErrorCode::DB->value;
		}
		AdminPost::redirect( $back, $key );
	}

	public function bulk(): void {
		$request = Bulk::read( self::BULK, self::CAP );
		$scales  = Services::grade_scales();
		$actor   = AdminPost::actor();
		$call    = match ( $request['op'] ) {
			Bulk::ARCHIVE => static fn( int $id ) => $scales->update( $id, null, null, null, true, $actor ),
			Bulk::RESTORE => static fn( int $id ) => $scales->update( $id, null, null, null, false, $actor ),
			Bulk::DELETE => static fn( int $id ) => $scales->delete( $id, $actor ),
			default => null,
		};
		$back    = AdminPost::back( self::url() );
		if ( null === $call || array() === $request['ids'] ) {
			AdminPost::redirect( $back, 'nothing_changed' );
		}
		Screen::bulk_run( $request['ids'], $call, $back );
	}
}
