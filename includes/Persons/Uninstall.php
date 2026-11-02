<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class Uninstall {

	private const OBJECTS = array(
		'persons'            => TextObject::PERSON,
		'person_groups'      => TextObject::PERSON_GROUP,
		'person_roles'       => TextObject::PERSON_ROLE,
		'person_tags'        => TextObject::PERSON_TAG,
		'person_files'       => TextObject::PERSON_FILE,
		'person_links'       => TextObject::PERSON_LINK,
		'person_group_types' => TextObject::PERSON_GROUP_TYPE,
	);

	public static function forget_strings(): int {
		if ( ! \RoosterLMS\I18n\Providers::current()->supports_strings() ) {
			return 0;
		}
		$done = 0;
		foreach ( self::OBJECTS as $table => $type ) {
			$after = 0;
			do {
				try {
					$ids = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE id > %d ORDER BY id LIMIT 500', Db::table( $table ), $after ) );
				} catch ( \RoosterLMS\Data\DbError $e ) {
					unset( $e );
					break;
				}
				if ( array() === $ids ) {
					break;
				}
				Services::strings()->unregister( $type, $ids );
				$count = count( $ids );
				$done += $count;
				$after = (int) end( $ids );
			} while ( $count >= 500 );
		}
		return $done;
	}
}
