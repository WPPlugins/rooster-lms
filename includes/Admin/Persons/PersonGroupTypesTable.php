<?php

namespace RoosterLMS\Admin\Persons;

use RoosterLMS\Persons\Vocabulary;

defined( 'ABSPATH' ) || exit;

final class PersonGroupTypesTable extends VocabularyTable {

	public const ID = 'admin.person_group_types';

	public function id(): string {
		return self::ID;
	}

	public function vocabulary(): Vocabulary {
		return Vocabulary::GROUP_TYPE;
	}
}
