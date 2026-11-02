<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Orgs\Wizard\WizardRequest;

defined( 'ABSPATH' ) || exit;

final class OrgWizardHandlers {

	public const ACTIONS = array(
		'rooster_lms_org_wizard_names' => 'names',
		'rooster_lms_org_wizard_start' => 'start',
		'rooster_lms_org_wizard_undo'  => 'undo',
	);

	public const SWITCHES = array( 'subtree', 'members', 'logos' );

	private OrgWizardSource $source;

	public function __construct( ?OrgWizardSource $source = null ) {
		$this->source = $source ?? new OrgWizardService();
	}

	public function names(): void {
		AdminPost::verify( 'rooster_lms_org_wizard_names', AdminModule::ORGS_CAP );
		$template = Request::posted_key( 'template' );
		$kind  = array(
			'kind'      => Request::posted_text( 'kind' ),
			'kind_none' => '1' === Request::posted_key( 'kind_none' ) ? '1' : '',
		);
		$names = WizardRequest::from_array( array( 'names' => Request::posted_textarea( 'names', 50000 ) ) )->names;
		if ( array() === $names ) {
			AdminPost::redirect(
				OrgWizardLinks::url(
					array(
						'step'     => 2,
						'template' => $template,
						'path'     => WizardRequest::PATH_NAMES,
						'ow_error' => 'names',
					) + $kind
				),
				''
			);
			return;
		}
		AdminPost::redirect(
			OrgWizardLinks::url(
				array(
					'step'     => 3,
					'template' => $template,
					'path'     => WizardRequest::PATH_NAMES,
					'names'    => OrgWizardLinks::hold_names( $names ),
				) + $kind
			),
			''
		);
	}

	public function start(): void {
		AdminPost::verify( 'rooster_lms_org_wizard_start', AdminModule::ORGS_CAP );
		$names_key = Request::posted_key( 'names' );
		$in        = array(
			'template'     => Request::posted_key( 'template' ),
			'path'         => Request::posted_key( 'path' ),
			'org_ids'      => Request::posted_ints( 'orgs' ),
			'category_ids' => Request::posted_ints( 'cats' ),
			'names'        => OrgWizardLinks::held_names( $names_key ),
			'manager_ids'  => Request::posted_ints( 'managers' ),
			'kind'         => Request::posted_text( 'kind' ),
		);
		foreach ( self::SWITCHES as $switch ) {
			$in[ $switch ] = ! Request::posted_has( $switch ) || '0' !== Request::posted_key( $switch );
		}
		$back = array(
			'step'     => 3,
			'template' => $in['template'],
			'path'     => $in['path'],
			'orgs'     => $in['org_ids'],
			'cats'     => $in['category_ids'],
			'names'    => $names_key,
			'managers' => $in['manager_ids'],
			'kind'     => $in['kind'],
		);
		if ( '' === $in['kind'] ) {
			$back['kind_none'] = '1';
		}
		foreach ( self::SWITCHES as $switch ) {
			$back[ $switch ] = $in[ $switch ] ? '1' : '0';
		}
		if ( WizardRequest::PATH_NAMES === $in['path'] && array() === $in['names'] ) {
			$back['step']     = 2;
			$back['names']    = '';
			$back['ow_error'] = 'names_expired';
			AdminPost::redirect( OrgWizardLinks::url( $back ), '' );
			return;
		}
		try {
			$run = $this->source->start( WizardRequest::from_array( $in ), AdminPost::actor() );
		} catch ( DomainError $e ) {
			$back['ow_error'] = OrgWizardTexts::error_key( $e );
			AdminPost::redirect( OrgWizardLinks::url( $back ), '' );
			return;
		}
		OrgWizardLinks::forget_names( $names_key );
		AdminPost::redirect( OrgWizardLinks::url( array( 'run' => $run->id ) ), '' );
	}

	public function undo(): void {
		$run_id = AdminPost::verify( 'rooster_lms_org_wizard_undo', AdminModule::ORGS_CAP );
		try {
			$undo = $this->source->undo( $run_id, AdminPost::actor() );
		} catch ( DomainError $e ) {
			AdminPost::redirect(
				OrgWizardLinks::url(
					array(
						'run'      => $run_id,
						'ow_error' => OrgWizardTexts::error_key( $e ),
					)
				),
				''
			);
			return;
		}
		AdminPost::redirect( OrgWizardLinks::url( array( 'run' => $undo->id ) ), '' );
	}
}
