<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Orgs\Wizard\OrgWizard;
use RoosterLMS\Orgs\Wizard\WizardRequest;

defined( 'ABSPATH' ) || exit;

final class OrgWizardService implements OrgWizardSource {

	private OrgWizard $wizard;

	public function __construct( ?OrgWizard $wizard = null ) {
		$this->wizard = $wizard ?? new OrgWizard();
	}

	public function contexts(): array {
		return OrgWizard::contexts();
	}

	public function existing( Actor $actor ): array {
		return $this->wizard->existing( $actor );
	}

	public function categories( Actor $actor ): array {
		return $this->wizard->categories( $actor );
	}

	public function preview( WizardRequest $req, Actor $actor ): array {
		return $this->wizard->preview( $req, $actor );
	}

	public function start( WizardRequest $req, Actor $actor ): Run {
		return $this->wizard->start( $req, $actor );
	}

	public function result( int $run_id, Actor $actor ): array {
		return $this->wizard->result( $run_id, $actor );
	}

	public function undo( int $run_id, Actor $actor ): Run {
		return $this->wizard->undo( $run_id, $actor );
	}
}
