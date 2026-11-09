<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Admin\Tables\StaticTable;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\Orgs\OrgKind;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Orgs\Wizard\OrgWizard;
use RoosterLMS\Orgs\Wizard\WizardRequest;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class OrgWizardPage {

	public const PAGE = 'orgs';

	public const ENTRY = 'new_orgs_wizard';

	private const PICK_FORM = 'rooster-lms-ow-pick';

	private OrgWizardSource $source;

	public function __construct( ?OrgWizardSource $source = null ) {
		$this->source = $source ?? new OrgWizardService();
	}

	public function render(): void {
		AdminPost::require_cap( AdminModule::ORGS_CAP );
		$run_id = Request::int( 'run' );
		Page::open(
			self::PAGE,
			array(
				'entry'   => self::ENTRY,
				'pin'     => false,
				'actions' => Ui::button(
					__( 'Back to organisations', 'rooster-lms' ),
					'outline',
					array(
						'href' => OrgsPage::list_url(),
						'size' => 'sm',
					)
				),
			)
		);
		if ( $run_id > 0 ) {
			$this->lead = $this->error_html();
			$this->render_run( $run_id );
			Page::close();
			return;
		}
		$contexts = $this->source->contexts();
		$state    = $this->state( $contexts );
		$step     = $state['step'];
		$this->lead = $this->steps_html( $step, $state ) . $this->error_html( $state['error'] );
		if ( 1 === $step ) {
			$this->step_context( $contexts, $state );
		} elseif ( 2 === $step ) {
			$this->step_source( $state );
		} else {
			$this->step_options( $state );
		}
		Page::close();
	}

	private function state( array $contexts ): array {
		$keys     = array_map( static fn( array $c ): string => (string) $c['key'], $contexts );
		$default  = '';
		foreach ( $contexts as $context ) {
			if ( ! empty( $context['default'] ) ) {
				$default = (string) $context['key'];
			}
		}
		$asked    = Request::key( 'template' );
		$template = in_array( $asked, $keys, true ) ? $asked : '';
		$path     = Request::key( 'path' );
		$path     = in_array( $path, WizardRequest::PATHS, true ) ? $path : '';
		$names    = Request::key( 'names' );
		$switches = array();
		foreach ( OrgWizardHandlers::SWITCHES as $switch ) {
			$switches[ $switch ] = '0' !== Request::key( $switch );
		}
		$state = array(
			'step'      => max( 1, min( 3, Request::int( 'step' ) ) ),
			'error'     => Request::key( 'ow_error' ),
			'template'  => $template,
			'path'      => $path,
			'orgs'      => array_slice( Request::ints( 'orgs' ), 0, WizardRequest::MAX_ITEMS ),
			'cats'      => array_slice( Request::ints( 'cats' ), 0, WizardRequest::MAX_ITEMS ),
			'names_key' => $names,
			'names'     => '' !== $names ? OrgWizardLinks::held_names( $names ) : array(),
			'switches'  => $switches,
			'managers'  => array_slice( Request::ints( 'managers' ), 0, WizardRequest::MAX_ITEMS ),
		);
		$state['kind_given'] = Request::has( 'kind' ) || Request::flag( 'kind_none' );
		$state['kind']       = Request::has( 'kind' ) ? OrgKind::clean( Request::text( 'kind' ) ) : '';
		if ( $state['step'] >= 2 && '' === $template ) {
			$state['error']    = '' !== $asked ? 'template' : $state['error'];
			$state['step']     = 1;
			$state['template'] = $default;
			return $state;
		}
		if ( Request::has( 'kind_auto' ) && OrgKind::clean( Request::text( 'kind_auto' ) ) === $state['kind'] ) {
			$state['kind'] = self::type_of( $contexts, $template );
		}
		if ( 3 === $state['step'] ) {
			$items = match ( $path ) {
				WizardRequest::PATH_INHERIT    => $state['orgs'],
				WizardRequest::PATH_CATEGORIES => $state['cats'],
				WizardRequest::PATH_NAMES      => $state['names'],
				default                        => array(),
			};
			if ( array() === $items ) {
				$state['step']  = 2;
				$state['error'] = '' === $path ? 'path' : ( WizardRequest::PATH_NAMES === $path ? ( '' !== $names ? 'names_expired' : 'names' ) : 'empty' );
			}
		}
		if ( 1 === $state['step'] && '' === $state['template'] ) {
			$state['template'] = $default;
		}
		return $state;
	}

	private static function args( array $state, array $over = array() ): array {
		$args = array(
			'template' => $state['template'],
			'path'     => $state['path'],
			'orgs'     => $state['orgs'],
			'cats'     => $state['cats'],
			'names'     => $state['names_key'],
			'managers'  => $state['managers'],
			'kind'      => $state['kind'] ?? '',
			'kind_none' => '' === ( $state['kind'] ?? '' ) && ! empty( $state['kind_given'] ) ? '1' : '',
		);
		foreach ( (array) $state['switches'] as $switch => $on ) {
			$args[ $switch ] = $on ? '' : '0';
		}
		return array_merge( $args, $over );
	}

	private static function hidden_get( array $args ): string {
		return AdminPost::hidden_get( AdminModule::ORGS_SLUG, array( 'action' => OrgWizardLinks::ACTION ) ) . self::hidden( $args );
	}

	private static function hidden( array $args ): string {
		$html = '';
		foreach ( $args as $name => $value ) {
			foreach ( is_array( $value ) ? $value : array( $value ) as $one ) {
				if ( null === $one || '' === $one ) {
					continue;
				}
				$html .= '<input type="hidden" name="' . esc_attr( (string) $name . ( is_array( $value ) ? '[]' : '' ) ) . '" value="' . esc_attr( (string) $one ) . '" />';
			}
		}
		return $html;
	}

	private function steps_html( int $step, array $state ): string {
		$labels = array(
			1 => __( 'Context', 'rooster-lms' ),
			2 => __( 'Source', 'rooster-lms' ),
			3 => __( 'Options and run', 'rooster-lms' ),
		);
		$html   = '<nav class="rooster-lms-ow-steps" aria-label="' . esc_attr__( 'Steps of the wizard', 'rooster-lms' ) . '"><ol>';
		foreach ( $labels as $n => $label ) {
			$inner = '<span class="rooster-lms-ow-steps__n" aria-hidden="true">' . esc_html( (string) $n ) . '</span><span class="rooster-lms-ow-steps__label">' . esc_html( $label ) . '</span>';
			if ( $n < $step ) {
				$html .= '<li class="is-done"><a href="' . esc_url( OrgWizardLinks::url( self::args( $state, array( 'step' => $n ) ) ) ) . '">' . $inner . '</a></li>';
			} elseif ( $n === $step ) {
				$html .= '<li class="is-current" aria-current="step">' . $inner . '</li>';
			} else {
				$html .= '<li>' . $inner . '</li>';
			}
		}
		return $html . '</ol></nav>';
	}

	private function error_html( string $key = '' ): string {
		$key = '' !== $key ? $key : Request::key( 'ow_error' );
		return '' !== $key ? Ui::notice( OrgWizardTexts::error( $key ), 'destructive' ) : '';
	}

	private string $lead = '';

	private function lead(): void {
		echo wp_kses( $this->lead, Kses::admin() );
		$this->lead = '';
	}

	private function step_context( array $contexts, array $state ): void {
		Card::open( self::PAGE, 'wizard_context', array( 'pin' => false ) );
		$this->lead();
		if ( array() === $contexts ) {
			Card::empty_state( __( 'There is no structure template to choose.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		$html = '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '" class="rooster-lms-ow-form">'
			. self::hidden_get(
				self::args(
					$state,
					array(
						'template'  => '',
						'step'      => 2,
						'kind'      => '',
						'kind_none' => '',
					)
				)
			)
			. '<fieldset class="rooster-lms-ow-choices rooster-lms-ow-choices--grid"><legend class="screen-reader-text">' . esc_html__( 'What kind of organisations are these?', 'rooster-lms' ) . '</legend>';
		foreach ( $contexts as $context ) {
			$key    = (string) $context['key'];
			$levels = array_values( array_filter( array_map( 'strval', (array) ( $context['levels'] ?? array() ) ), static fn( string $l ): bool => '' !== $l ) );
			$pills  = Ui::badge( ! empty( $context['builtin'] ) ? __( 'Built-in', 'rooster-lms' ) : __( 'Library', 'rooster-lms' ), 'secondary sm' );
			if ( ! empty( $context['default'] ) ) {
				$pills .= ' ' . Ui::badge( __( 'Default', 'rooster-lms' ), 'primary sm' );
			}
			$id    = 'rooster-lms-ow-template-' . sanitize_html_class( $key );
			$html .= '<label class="rooster-lms-ow-choice" for="' . esc_attr( $id ) . '">'
				. '<input type="radio" class="rooster-lms-ow-choice__input" id="' . esc_attr( $id ) . '" data-rl-kind="' . esc_attr( (string) ( $context['type'] ?? '' ) ) . '" name="template" value="' . esc_attr( $key ) . '" required' . checked( $state['template'], $key, false ) . ' />'
				. '<span class="rooster-lms-ow-choice__body"><span class="rooster-lms-ow-choice__title">' . esc_html( (string) $context['label'] ) . '</span>'
				. '<span class="rooster-lms-ow-choice__pills">' . $pills . '</span>'
				. ( array() !== $levels ? '<span class="rooster-lms-ow-choice__text">' . esc_html( implode( ' → ', $levels ) ) . '</span>' : '' )
				. '</span></label>';
		}
		$html .= '</fieldset>' . self::kind_row( $contexts, $state ) . '<p class="submit">' . Ui::button( __( 'Next', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ) . '</p></form>';
		OrgsPage::footer_form( $html, 'rooster-lms-ow-context-form' );
		Card::close();
	}

	private static function type_of( array $contexts, string $key ): string {
		foreach ( $contexts as $context ) {
			if ( (string) ( $context['key'] ?? '' ) === $key ) {
				return OrgKind::clean( $context['type'] ?? '' );
			}
		}
		return '';
	}

	private static function kind_row( array $contexts, array $state ): string {
		$type    = self::type_of( $contexts, (string) $state['template'] );
		$value   = ! empty( $state['kind_given'] ) ? (string) $state['kind'] : $type;
		$auto    = $value === $type;
		$options = '';
		$seen    = array();
		foreach ( $contexts as $context ) {
			$label = OrgKind::clean( $context['type'] ?? '' );
			if ( '' !== $label && ! isset( $seen[ $label ] ) ) {
				$seen[ $label ] = true;
				$options       .= '<option value="' . esc_attr( $label ) . '"></option>';
			}
		}
		$field = '<input type="text" id="rooster-lms-ow-kind" name="kind" class="regular-text" maxlength="' . esc_attr( (string) OrgKind::MAX ) . '" list="rooster-lms-ow-kinds" autocomplete="off" value="' . esc_attr( $value ) . '"'
			. ( $auto ? ' data-rl-auto="' . esc_attr( $type ) . '"' : '' ) . ' aria-describedby="rooster-lms-ow-kind-help" />'
			. '<datalist id="rooster-lms-ow-kinds">' . $options . '</datalist>'
			. ( $auto ? '<input type="hidden" name="kind_auto" value="' . esc_attr( $type ) . '" />' : '' );
		return Card::rows_html(
			array(
				Field::row(
					__( 'Type of these organisations', 'rooster-lms' ),
					$field,
					__( 'Shown with each organisation, for example NGO, Patient association or Academy. It follows the template you choose until you type your own, and it may stay empty.', 'rooster-lms' ),
					array(
						'for'    => 'rooster-lms-ow-kind',
						'layout' => 'wide',
					)
				),
			)
		);
	}

	private function step_source( array $state ): void {
		$choices = array(
			WizardRequest::PATH_INHERIT    => array( __( 'Inherit the existing organisations', 'rooster-lms' ), __( 'Apply the context to organisations already on the site, keeping their units and members.', 'rooster-lms' ) ),
			WizardRequest::PATH_CATEGORIES => array( __( 'From the top course categories', 'rooster-lms' ), __( 'Each chosen category becomes an organisation with its courses, learners and image.', 'rooster-lms' ) ),
			WizardRequest::PATH_NAMES      => array( __( 'Type their names', 'rooster-lms' ), __( 'Each name you type, one per line, becomes an organisation.', 'rooster-lms' ) ),
		);
		Card::open( self::PAGE, 'wizard_source', array( 'pin' => false ) );
		$this->lead();
		$letters = array(
			WizardRequest::PATH_INHERIT    => _x( 'A', 'the first source of the organisations wizard', 'rooster-lms' ),
			WizardRequest::PATH_CATEGORIES => _x( 'B', 'the second source of the organisations wizard', 'rooster-lms' ),
			WizardRequest::PATH_NAMES      => _x( 'C', 'the third source of the organisations wizard', 'rooster-lms' ),
		);
		$html    = '<ul class="rooster-lms-ow-choices rooster-lms-ow-choices--three">';
		foreach ( $choices as $path => $choice ) {
			$letter  = $letters[ $path ];
			$current = $path === $state['path'];
			$html   .= '<li><a class="rooster-lms-ow-choice' . ( $current ? ' is-selected' : '' ) . '" href="' . esc_url( OrgWizardLinks::url( self::args( $state, array( 'step' => 2, 'path' => $path ) ) ) ) . '"' . ( $current ? ' aria-current="true"' : '' ) . '>'
				. '<span class="rooster-lms-ow-choice__body"><span class="rooster-lms-ow-choice__title"><span class="rooster-lms-ow-choice__letter" aria-hidden="true">' . esc_html( $letter ) . '</span> ' . esc_html( $choice[0] ) . '</span>'
				. '<span class="rooster-lms-ow-choice__text">' . esc_html( $choice[1] ) . '</span></span></a></li>';
		}
		$html .= '</ul>';
		echo wp_kses( $html, Kses::admin() );
		Card::close();
		if ( WizardRequest::PATH_INHERIT === $state['path'] ) {
			$this->panel_existing( $state );
		} elseif ( WizardRequest::PATH_CATEGORIES === $state['path'] ) {
			$this->panel_categories( $state );
		} elseif ( WizardRequest::PATH_NAMES === $state['path'] ) {
			$this->panel_names( $state );
		}
	}

	private static function pick_form( array $state, string $list ): string {
		return '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '" id="' . esc_attr( self::PICK_FORM ) . '" class="rooster-lms-ow-form">'
			. self::hidden_get( self::args( $state, array( 'step' => 3, $list => array() ) ) ) . '</form>';
	}

	private static function buttons( array $state, int $back, string $form = '' ): string {
		$next = array( 'type' => 'submit' );
		if ( '' !== $form ) {
			$next['form'] = $form;
		}
		return '<div class="rooster-lms-ow-buttons">' . Ui::button( __( 'Next', 'rooster-lms' ), 'primary', $next ) . ' '
			. Ui::button( __( 'Back', 'rooster-lms' ), 'outline', array( 'href' => OrgWizardLinks::url( self::args( $state, array( 'step' => $back ) ) ) ) ) . '</div>';
	}

	private function panel_existing( array $state ): void {
		$rows = $this->source->existing( AdminPost::actor() );
		Card::open( self::PAGE, 'wizard_existing', array( 'pin' => false ) );
		if ( array() === $rows ) {
			Card::empty_state( __( 'There are no organisations yet.', 'rooster-lms' ), __( 'Choose B or C to create them.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		$chosen = array_flip( (array) $state['orgs'] );
		$out    = array();
		foreach ( $rows as $row ) {
			$id     = (int) $row['id'];
			$name   = (string) $row['name'];
			$status = OrgStatus::from_slug( (string) ( $row['status'] ?? '' ) );
			$html   = '<tr><td class="rooster-lms-table__check"><input type="checkbox" form="' . esc_attr( self::PICK_FORM ) . '" name="orgs[]" value="' . esc_attr( (string) $id ) . '"' . checked( isset( $chosen[ $id ] ), true, false )
				/* translators: %s: an organisation's name. */
				. ' aria-label="' . esc_attr( sprintf( __( 'Choose %s', 'rooster-lms' ), $name ) ) . '" /></td>'
				. '<td>' . esc_html( $name ) . '</td>'
				. '<td>' . ( null !== $status ? OrgsPage::status_badge( $status ) : '' ) . '</td>'
				. '<td>' . esc_html( (string) ( $row['template_label'] ?? '' ) ) . '</td>'
				. '<td>' . esc_html( Format::number( (int) ( $row['units'] ?? 0 ) ) ) . '</td>'
				. '<td>' . esc_html( Format::number( (int) ( $row['members'] ?? 0 ) ) ) . '</td></tr>';
			$out[]  = StaticTable::row_of(
				$html,
				array(
					'name'     => $name,
					'template' => (string) ( $row['template_label'] ?? '' ),
					'units'    => (int) ( $row['units'] ?? 0 ),
					'members'  => (int) ( $row['members'] ?? 0 ),
				)
			);
		}
		echo wp_kses( self::pick_form( $state, 'orgs' ), Kses::admin() );
		DataTable::display(
			new StaticTable(
				'admin.org-wizard-existing',
				array(
					new Column( 'choose', __( 'Choose', 'rooster-lms' ), false, 'start', false, true, false, true ),
					new Column( 'name', __( 'Organisation', 'rooster-lms' ), true, 'start', false ),
					new Column( 'status', __( 'Status', 'rooster-lms' ) ),
					new Column( 'template', __( 'Structure template', 'rooster-lms' ), true ),
					new Column( 'units', __( 'Units', 'rooster-lms' ), true, 'end' ),
					new Column( 'members', __( 'Members', 'rooster-lms' ), true, 'end' ),
				),
				$out,
				array(
					'caption' => __( 'Organisations to apply the context to', 'rooster-lms' ),
					'cap'     => AdminModule::ORGS_CAP,
					'base'    => OrgWizardLinks::url( self::args( $state, array( 'step' => 2 ) ) ),
				)
			)
		);
		Card::footer();
		echo wp_kses( self::buttons( $state, 1, self::PICK_FORM ), Kses::admin() );
		Card::close();
	}

	private function panel_categories( array $state ): void {
		$rows = $this->source->categories( AdminPost::actor() );
		Card::open( self::PAGE, 'wizard_categories', array( 'pin' => false ) );
		if ( array() === $rows ) {
			Card::empty_state( __( 'There are no top-level course categories with published courses.', 'rooster-lms' ), __( 'Add course categories first, or choose C and type the names.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		$images = array_values( array_filter( array_map( static fn( array $r ): int => (int) ( $r['image_id'] ?? 0 ), $rows ) ) );
		if ( array() !== $images ) {
			_prime_post_caches( $images, false, true );
		}
		$chosen = array_flip( (array) $state['cats'] );
		$out    = array();
		foreach ( $rows as $row ) {
			$id     = (int) $row['id'];
			$name   = (string) $row['name'];
			$image  = (int) ( $row['image_id'] ?? 0 );
			$url    = $image > 0 ? wp_get_attachment_image_url( $image, 'thumbnail' ) : false;
			$thumb  = is_string( $url ) && '' !== $url ? '<img class="rooster-lms-ow-thumb" src="' . esc_url( $url ) . '" alt="" width="40" height="40" loading="lazy" />' : '<span class="rooster-lms-ow-thumb is-empty" aria-hidden="true"></span>';
			$linked = (int) ( $row['linked_org_id'] ?? 0 );
			/* translators: %s: an organisation's name. */
			$pill   = $linked > 0 ? ' ' . Ui::badge( sprintf( __( 'Already: %s', 'rooster-lms' ), (string) ( $row['linked_org_name'] ?? '' ) ), 'info sm' ) : '';
			$html   = '<tr><td class="rooster-lms-table__check"><input type="checkbox" form="' . esc_attr( self::PICK_FORM ) . '" name="cats[]" value="' . esc_attr( (string) $id ) . '"' . checked( isset( $chosen[ $id ] ), true, false )
				/* translators: %s: a course category's name. */
				. ' aria-label="' . esc_attr( sprintf( __( 'Choose %s', 'rooster-lms' ), $name ) ) . '" /></td>'
				. '<td>' . $thumb . '</td>'
				. '<td>' . esc_html( $name ) . $pill . '</td>'
				. '<td>' . esc_html( Format::number( (int) ( $row['subcategories'] ?? 0 ) ) ) . '</td>'
				. '<td>' . esc_html( Format::number( (int) ( $row['courses'] ?? 0 ) ) ) . '</td>'
				. '<td>' . esc_html( Format::number( (int) ( $row['learners'] ?? 0 ) ) ) . '</td></tr>';
			$out[]  = StaticTable::row_of(
				$html,
				array(
					'name'          => $name,
					'subcategories' => (int) ( $row['subcategories'] ?? 0 ),
					'courses'       => (int) ( $row['courses'] ?? 0 ),
					'learners'      => (int) ( $row['learners'] ?? 0 ),
				)
			);
		}
		echo wp_kses( self::pick_form( $state, 'cats' ), Kses::admin() );
		DataTable::display(
			new StaticTable(
				'admin.org-wizard-categories',
				array(
					new Column( 'choose', __( 'Choose', 'rooster-lms' ), false, 'start', false, true, false, true ),
					new Column( 'image', __( 'Image', 'rooster-lms' ), false, 'start', true, true, false, true ),
					new Column( 'name', __( 'Course category', 'rooster-lms' ), true, 'start', false ),
					new Column( 'subcategories', __( 'Subcategories', 'rooster-lms' ), true, 'end' ),
					new Column( 'courses', __( 'Courses', 'rooster-lms' ), true, 'end' ),
					new Column( 'learners', __( 'Learners', 'rooster-lms' ), true, 'end' ),
				),
				$out,
				array(
					'caption' => __( 'Top-level course categories', 'rooster-lms' ),
					'cap'     => AdminModule::ORGS_CAP,
					'base'    => OrgWizardLinks::url( self::args( $state, array( 'step' => 2 ) ) ),
				)
			)
		);
		Card::footer();
		echo wp_kses( self::buttons( $state, 1, self::PICK_FORM ), Kses::admin() );
		Card::close();
	}

	private function panel_names( array $state ): void {
		Card::open( self::PAGE, 'wizard_names', array( 'pin' => false ) );
		$html  = AdminPost::form(
			'rooster_lms_org_wizard_names',
			0,
			array(
				'template'  => (string) $state['template'],
				'kind'      => (string) $state['kind'],
				'kind_none' => '' === $state['kind'] && $state['kind_given'] ? '1' : '',
			),
			'rooster-lms-ow-form'
		);
		$html .= Card::rows_html(
			array(
				Field::row(
					__( 'Names', 'rooster-lms' ),
					'<textarea id="rooster-lms-ow-names" name="names" rows="8" class="large-text" required aria-describedby="rooster-lms-ow-names-help">' . esc_textarea( implode( "\n", (array) $state['names'] ) ) . '</textarea>',
					__( 'One name per line. Type two or more to create several organisations at once.', 'rooster-lms' ),
					array(
						'for'    => 'rooster-lms-ow-names',
						'layout' => 'wide',
					)
				),
			)
		);
		echo wp_kses( str_replace( '<form ', '<form id="rooster-lms-ow-names-form" ', $html ) . '</form>', Kses::admin() );
		Card::footer();
		echo wp_kses( self::buttons( $state, 1, 'rooster-lms-ow-names-form' ), Kses::admin() );
		Card::close();
	}

	private function step_options( array $state ): void {
		$req = WizardRequest::from_array(
			array(
				'template'     => $state['template'],
				'path'         => $state['path'],
				'org_ids'      => $state['orgs'],
				'category_ids' => $state['cats'],
				'names'        => $state['names'],
				'manager_ids'  => $state['managers'],
				'kind'         => $state['kind'],
			) + $state['switches']
		);
		$this->options_card( $state );
		$this->summary_card( $req, $state );
	}

	private function options_card( array $state ): void {
		Card::open( self::PAGE, 'wizard_options', array( 'pin' => false ) );
		$this->lead();
		$switches = array();
		foreach ( OrgWizardHandlers::SWITCHES as $switch ) {
			$switches[ $switch ] = '';
		}
		$html = '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '" class="rooster-lms-ow-form">'
			. self::hidden_get( self::args( $state, array_merge( $switches, array( 'step' => 3, 'managers' => array() ) ) ) );
		$rows = array();
		if ( WizardRequest::PATH_CATEGORIES === $state['path'] ) {
			$labels = array(
				'subtree' => array( __( 'Include subcategories', 'rooster-lms' ), __( 'The courses of the subcategories join the catalogue too, also those filed there later.', 'rooster-lms' ) ),
				'members' => array( __( 'Learners become members', 'rooster-lms' ), __( 'The learners enrolled in the category\'s courses join the organisation as learners, without e-mails.', 'rooster-lms' ) ),
				'logos'   => array( __( 'Category images as logos', 'rooster-lms' ), __( 'An organisation without a logo gets its category\'s image.', 'rooster-lms' ) ),
			);
			foreach ( $labels as $switch => $label ) {
				$id     = 'rooster-lms-ow-' . $switch;
				$rows[] = Field::row(
					$label[0],
					self::switch_html( $switch, $id, (bool) $state['switches'][ $switch ], $label[1] ),
					'',
					array(
						'id'     => $id . '-row',
						'layout' => 'check',
					)
				);
			}
		}
		$rows[] = Field::row(
			__( 'Managers', 'rooster-lms' ),
			self::managers_html( (array) $state['managers'] ),
			__( 'Optional: these people become managers of every organisation of the run. You can add managers later.', 'rooster-lms' ),
			array(
				'for'    => 'rooster-lms-ow-managers',
				'layout' => 'wide',
			)
		);
		$html .= Card::rows_html( $rows );
		$html .= '<p class="submit">' . Ui::button( __( 'Show the summary', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) . '</p></form>';
		OrgsPage::footer_form( $html, 'rooster-lms-ow-options-form' );
		Card::close();
	}

	private static function switch_html( string $name, string $id, bool $on, string $sentence ): string {
		return '<input type="hidden" name="' . esc_attr( $name ) . '" value="0" />'
			. Ui::check( '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( $on, true, false ) . ' />', esc_html( $sentence ), array( 'attrs' => array( 'for' => $id ) ) );
	}

	private static function managers_html( array $user_ids ): string {
		$url  = add_query_arg(
			array(
				'search'   => '{q}',
				'per_page' => 20,
				'context'  => 'edit',
				'_fields'  => 'id,name,email',
			),
			rest_url( 'wp/v2/users' )
		);
		$html = '<select id="rooster-lms-ow-managers" name="managers[]" multiple class="rooster-lms-multiselect" aria-describedby="rooster-lms-ow-managers-help"'
			. ' data-placeholder="' . esc_attr__( 'Search users…', 'rooster-lms' ) . '"'
			. \RoosterLMS\UI\Ui::search_attr( $url, array( 'meta' => 'email' ) ) . '>';
		if ( array() !== $user_ids ) {
			$users = get_users(
				array(
					'include' => $user_ids,
					'fields'  => array( 'ID', 'display_name', 'user_email' ),
					'number'  => WizardRequest::MAX_ITEMS,
				)
			);
			foreach ( $users as $user ) {
				$html .= '<option value="' . esc_attr( (string) $user->ID ) . '" data-meta="' . esc_attr( (string) $user->user_email ) . '" selected>' . esc_html( (string) $user->display_name ) . '</option>';
			}
		}
		return $html . '</select>';
	}

	private function summary_card( WizardRequest $req, array $state ): void {
		Card::open( self::PAGE, 'wizard_summary', array( 'pin' => false ) );
		try {
			$preview = $this->source->preview( $req, AdminPost::actor() );
		} catch ( DomainError $e ) {
			echo wp_kses( Ui::notice( OrgWizardTexts::error( OrgWizardTexts::error_key( $e ) ), 'destructive' ), Kses::admin() );
			echo wp_kses( '<p class="submit">' . Ui::button( __( 'Back', 'rooster-lms' ), 'outline', array( 'href' => OrgWizardLinks::url( self::args( $state, array( 'step' => 2 ) ) ) ) ) . '</p>', Kses::admin() );
			Card::close();
			return;
		}
		$totals = (array) ( $preview['totals'] ?? array() );
		$orgs   = array_values( array_filter( (array) ( $preview['orgs'] ?? array() ), 'is_array' ) );
		echo wp_kses( self::stats_html( $totals ), Kses::admin() );
		if ( '' !== $req->kind ) {
			/* translators: %s: the type the organisations get, e.g. "Patient association". */
			echo '<p class="rooster-lms-ow-kind">' . esc_html( sprintf( __( 'Type of these organisations: %s', 'rooster-lms' ), $req->kind ) ) . '</p>';
		}
		if ( array() === $orgs ) {
			Card::empty_state( __( 'Nothing would be created or changed.', 'rooster-lms' ), __( 'Go back and choose other organisations, categories or names.', 'rooster-lms' ) );
		} else {
			$names = array();
			foreach ( $orgs as $org ) {
				if ( (int) ( $org['org_id'] ?? 0 ) > 0 ) {
					$names[ (int) $org['org_id'] ] = (string) ( $org['name'] ?? '' );
				}
			}
			$this->orgs_table( 'admin.org-wizard-preview', $orgs, __( 'What the run will do', 'rooster-lms' ), false, OrgWizardLinks::url( self::args( $state, array( 'step' => 3 ) ) ) );
			echo wp_kses( self::findings_html( (array) ( $preview['findings'] ?? array() ), $names ), Kses::admin() );
		}
		Card::footer();
		$html = '';
		if ( array() !== $orgs ) {
			$fields = array(
				'template' => $req->template,
				'path'     => $req->path,
				'names'    => (string) $state['names_key'],
				'kind'     => $req->kind,
			);
			foreach ( OrgWizardHandlers::SWITCHES as $switch ) {
				$fields[ $switch ] = $req->$switch ? '1' : '0';
			}
			$html .= AdminPost::form( 'rooster_lms_org_wizard_start', 0, $fields, 'rooster-lms-ow-start' )
				. self::hidden(
					array(
						'orgs'     => WizardRequest::PATH_INHERIT === $req->path ? $req->org_ids : array(),
						'cats'     => WizardRequest::PATH_CATEGORIES === $req->path ? $req->category_ids : array(),
						'managers' => $req->manager_ids,
					)
				)
				. Ui::button( __( 'Create organisations', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ) . ' ';
		}
		$html .= Ui::button( __( 'Back', 'rooster-lms' ), 'outline', array( 'href' => OrgWizardLinks::url( self::args( $state, array( 'step' => 2 ) ) ) ) );
		$html .= array() !== $orgs ? '</form>' : '';
		echo wp_kses( '<div class="rooster-lms-ow-buttons">' . $html . '</div>', Kses::admin() );
		Card::note( __( 'The run works in the background and sends no e-mails. Organisations nobody changed afterwards can be undone.', 'rooster-lms' ) );
		Card::close();
	}

	private static function stats_html( array $totals ): string {
		$labels = array(
			'orgs_new'      => __( 'New organisations', 'rooster-lms' ),
			'orgs_existing' => __( 'Existing organisations', 'rooster-lms' ),
			'members'       => __( 'People', 'rooster-lms' ),
			'memberships'   => __( 'Memberships', 'rooster-lms' ),
			'courses'       => __( 'Courses', 'rooster-lms' ),
			'multi_org'     => __( 'Organisations allowing several organisations per person', 'rooster-lms' ),
		);
		$html   = '';
		foreach ( $labels as $key => $label ) {
			$n = (int) ( $totals[ $key ] ?? 0 );
			if ( 'multi_org' === $key && $n <= 0 ) {
				continue;
			}
			$html .= Ui::stat( Format::number( $n ), $label, $key );
		}
		return '<div class="rooster-lms-stats rooster-lms-ow-stats">' . $html . '</div>';
	}

	private static function findings_html( array $findings, array $names ): string {
		$html = '';
		foreach ( $findings as $finding ) {
			if ( ! is_array( $finding ) || ! is_string( $finding['code'] ?? null ) ) {
				continue;
			}
			$text = OrgWizardTexts::finding( $finding['code'], (int) ( $finding['count'] ?? 1 ) );
			$org  = (int) ( $finding['org_id'] ?? 0 );
			if ( $org > 0 && '' !== ( $names[ $org ] ?? '' ) ) {
				/* translators: 1: a finding's sentence, 2: an organisation's name. */
				$text = sprintf( __( '%1$s (%2$s)', 'rooster-lms' ), $text, $names[ $org ] );
			}
			$html .= Ui::notice( $text, OrgWizardTexts::tone( $finding['code'] ) );
		}
		return '' === $html ? '' : '<div class="rooster-lms-ow-findings">' . $html . '</div>';
	}

	private function orgs_table( string $table_id, array $orgs, string $caption, bool $links, string $base ): void {
		$rows = array();
		foreach ( $orgs as $org ) {
			$id   = (int) ( $org['org_id'] ?? 0 );
			$name = (string) ( $org['name'] ?? '' );
			$cell = $links && $id > 0 ? '<a href="' . esc_url( OrgsPage::tab_url( $id, 'details' ) ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name );
			$html = '<tr><td>' . $cell . '</td><td>' . OrgWizardTexts::action_badge( (string) ( $org['action'] ?? '' ) ) . '</td>';
			if ( ! $links ) {
				$html .= '<td>' . esc_html( Format::number( (int) ( $org['members'] ?? 0 ) ) ) . '</td><td>' . esc_html( Format::number( (int) ( $org['courses'] ?? 0 ) ) ) . '</td>';
			}
			$rows[] = StaticTable::row_of(
				$html . '</tr>',
				array(
					'name'    => $name,
					'members' => (int) ( $org['members'] ?? 0 ),
					'courses' => (int) ( $org['courses'] ?? 0 ),
				)
			);
		}
		$cols = array(
			new Column( 'name', __( 'Organisation', 'rooster-lms' ), true, 'start', false ),
			new Column( 'action', __( 'Action', 'rooster-lms' ) ),
		);
		if ( ! $links ) {
			$cols[] = new Column( 'members', __( 'Members', 'rooster-lms' ), true, 'end' );
			$cols[] = new Column( 'courses', __( 'Courses', 'rooster-lms' ), true, 'end' );
		}
		DataTable::display(
			new StaticTable(
				$table_id,
				$cols,
				$rows,
				array(
					'caption'      => $caption,
					'show_caption' => false,
					'cap'          => AdminModule::ORGS_CAP,
					'base'         => $base,
				)
			)
		);
	}

	private function render_run( int $run_id ): void {
		$run = Services::runs()->get( $run_id );
		if ( null === $run || ! in_array( $run->kind, array( OrgWizard::RUN, OrgWizard::UNDO ), true ) ) {
			Card::open( self::PAGE, 'wizard_run', array( 'pin' => false ) );
			$this->lead();
			Card::empty_state(
				__( 'This run of the wizard was not found.', 'rooster-lms' ),
				'',
				Ui::button(
					__( 'Start the wizard', 'rooster-lms' ),
					'secondary',
					array(
						'href' => OrgWizardLinks::url(),
						'size' => 'sm',
					)
				)
			);
			Card::close();
			return;
		}
		$undo = OrgWizard::UNDO === $run->kind;
		if ( ! $run->status->is_final() ) {
			Card::open(
				self::PAGE,
				'wizard_run',
				array(
					'pin'   => false,
					'title' => $undo ? __( 'Undoing the run', 'rooster-lms' ) : '',
				)
			);
			$this->lead();
			echo wp_kses( RunView::html( $run, AdminModule::ORGS_SLUG ), Kses::admin() );
			Card::close();
			return;
		}
		$this->render_result( $undo ? $run->parent_id : $run->id, $run );
	}

	private function render_result( int $result_id, Run $shown ): void {
		try {
			$result = $this->source->result( $result_id, AdminPost::actor() );
		} catch ( DomainError $e ) {
			Card::open( self::PAGE, 'wizard_result', array( 'pin' => false ) );
			$this->lead();
			echo wp_kses( Ui::notice( OrgWizardTexts::error( OrgWizardTexts::error_key( $e ) ), 'destructive' ), Kses::admin() );
			Card::close();
			return;
		}
		$totals = (array) ( $result['totals'] ?? array() );
		$orgs   = array_values( array_filter( (array) ( $result['orgs'] ?? array() ), 'is_array' ) );
		$names  = array();
		foreach ( $orgs as $org ) {
			$names[ (int) ( $org['org_id'] ?? 0 ) ] = (string) ( $org['name'] ?? '' );
		}
		Card::open( self::PAGE, 'wizard_result', array( 'pin' => false ) );
		$this->lead();
		$status = $shown->status;
		foreach ( RunStatus::cases() as $case ) {
			if ( $case->slug() === (string) ( $result['status'] ?? '' ) ) {
				$status = $case;
			}
		}
		$wizard = $shown->id === $result_id ? $shown : Services::runs()->get( $result_id );
		$errors = null !== $wizard && $wizard->ended_with_errors() ? $wizard->errors() : 0;
		if ( ! empty( $result['undone'] ) ) {
			echo wp_kses( Ui::notice( __( 'This run was undone.', 'rooster-lms' ), 'info' ), Kses::admin() );
		} elseif ( RunStatus::DONE === $status || $errors > 0 ) {
			$new      = (int) ( $totals['orgs_new'] ?? 0 );
			$existing = (int) ( $totals['orgs_existing'] ?? 0 );
			$text     = sprintf(
				/* translators: 1: number of organisations created, 2: number of existing organisations used, 3: number of memberships added, 4: number of courses added to catalogues. */
				__( 'Done: %1$s organisations created, %2$s existing ones used, %3$s memberships and %4$s catalogue courses added.', 'rooster-lms' ),
				Format::number( $new ),
				Format::number( $existing ),
				Format::number( (int) ( $totals['memberships'] ?? 0 ) ),
				Format::number( (int) ( $totals['courses'] ?? 0 ) )
			);
			if ( $errors > 0 ) {
				$text .= ' ' . sprintf(
					/* translators: %s: number of steps. */
					_n( '%s step could not be done: the findings below say which.', '%s steps could not be done: the findings below say which.', $errors, 'rooster-lms' ),
					Format::number( $errors )
				);
			}
			echo wp_kses( Ui::notice( $text, $errors > 0 ? 'warning' : 'success' ), Kses::admin() );
		} else {
			/* translators: %s: the run's status, e.g. "Cancelled". */
			echo wp_kses( Ui::notice( sprintf( __( 'The run ended: %s. What it did so far stays done.', 'rooster-lms' ), RunView::status_label( $status ) ), 'warning' ), Kses::admin() );
		}
		echo wp_kses( self::stats_html( $totals ), Kses::admin() );
		if ( array() === $orgs ) {
			Card::empty_state( __( 'The run created or changed nothing.', 'rooster-lms' ) );
		} else {
			$this->orgs_table( 'admin.org-wizard-result', $orgs, __( 'Organisations of the run', 'rooster-lms' ), true, OrgWizardLinks::url( array( 'run' => $shown->id ) ) );
		}
		echo wp_kses( self::findings_html( (array) ( $result['findings'] ?? array() ), $names ), Kses::admin() );
		Card::close();
		$this->undo_card( $result_id, $result, $orgs, $names );
	}

	private function undo_card( int $run_id, array $result, array $orgs, array $names ): void {
		Card::open( self::PAGE, 'wizard_undo', array( 'pin' => false ) );
		if ( ! empty( $result['undone'] ) ) {
			Card::empty_state( __( 'The run was undone; there is nothing more to undo.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		$undo     = (array) ( $result['undo'] ?? array() );
		$refusals = array_values( array_filter( (array) ( $undo['refusals'] ?? array() ), 'is_array' ) );
		$refused  = array();
		foreach ( $refusals as $refusal ) {
			$refused[ (int) ( $refusal['org_id'] ?? 0 ) ] = true;
		}
		$created = 0;
		$touched = 0;
		foreach ( $orgs as $org ) {
			if ( isset( $refused[ (int) ( $org['org_id'] ?? 0 ) ] ) ) {
				continue;
			}
			if ( 'create' === ( $org['action'] ?? '' ) ) {
				++$created;
			} else {
				++$touched;
			}
		}
		$sentence = sprintf(
			/* translators: 1: number of organisations the run created, 2: number of existing organisations it used. */
			__( 'Undo deletes for good the %1$s organisations the run created; the %2$s existing organisations it used lose the members, catalogue courses and category links it added. Structure templates it applied stay.', 'rooster-lms' ),
			Format::number( $created ),
			Format::number( $touched )
		);
		if ( ! empty( $undo['possible'] ) ) {
			Card::desc( $sentence );
			$html = AdminPost::form( 'rooster_lms_org_wizard_undo', $run_id, array(), 'rooster-lms-ow-undo' )
				. Ui::button(
					__( 'Undo', 'rooster-lms' ),
					'destructive',
					array(
						'type'                     => 'submit',
						'data-rooster-lms-confirm' => __( 'Undo this run?', 'rooster-lms' ) . ' ' . $sentence,
					)
				) . '</form>';
			echo wp_kses( '<p>' . $html . '</p>', Kses::admin() );
		} elseif ( array() === $refusals ) {
			Card::empty_state( __( 'This run cannot be undone.', 'rooster-lms' ) );
		}
		if ( array() !== $refusals ) {
			$rows = array();
			foreach ( $refusals as $refusal ) {
				$id     = (int) ( $refusal['org_id'] ?? 0 );
				$name   = (string) ( $names[ $id ] ?? '#' . $id );
				$rows[] = StaticTable::row_of(
					'<tr><td>' . esc_html( $name ) . '</td><td>' . esc_html( OrgWizardTexts::refusal( (string) ( $refusal['reason'] ?? '' ) ) ) . '</td></tr>',
					array( 'name' => $name )
				);
			}
			DataTable::display(
				new StaticTable(
					'admin.org-wizard-refusals',
					array(
						new Column( 'name', __( 'Organisation', 'rooster-lms' ), true, 'start', false ),
						new Column( 'reason', __( 'Why it stays', 'rooster-lms' ) ),
					),
					$rows,
					array(
						'caption'      => __( 'Organisations Undo leaves as they are', 'rooster-lms' ),
						'show_caption' => true,
						'cap'          => AdminModule::ORGS_CAP,
						'base'         => OrgWizardLinks::url( array( 'run' => $run_id ) ),
					)
				)
			);
		}
		Card::close();
	}
}
