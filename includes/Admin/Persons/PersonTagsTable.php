<?php

namespace RoosterLMS\Admin\Persons;

use RoosterLMS\Persons\Vocabulary;

defined( 'ABSPATH' ) || exit;

final class PersonTagsTable extends VocabularyTable {

	public const ID = 'admin.person_tags';

	public function id(): string {
		return self::ID;
	}

	public function vocabulary(): Vocabulary {
		return Vocabulary::TAG;
	}
}
