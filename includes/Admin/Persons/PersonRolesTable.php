<?php

namespace RoosterLMS\Admin\Persons;

use RoosterLMS\Persons\Vocabulary;

defined( 'ABSPATH' ) || exit;

final class PersonRolesTable extends VocabularyTable {

	public const ID = 'admin.person_roles';

	public function id(): string {
		return self::ID;
	}

	public function vocabulary(): Vocabulary {
		return Vocabulary::ROLE;
	}
}
