<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Orgs\Wizard\WizardRequest;

defined( 'ABSPATH' ) || exit;

interface OrgWizardSource {

	public function contexts(): array;

	public function existing( Actor $actor ): array;

	public function categories( Actor $actor ): array;

	public function preview( WizardRequest $req, Actor $actor ): array;

	public function start( WizardRequest $req, Actor $actor ): Run;

	public function result( int $run_id, Actor $actor ): array;

	public function undo( int $run_id, Actor $actor ): Run;
}
