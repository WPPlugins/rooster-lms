<?php

namespace RoosterLMS\Invitations;

defined( 'ABSPATH' ) || exit;

final class Events {

	public static function fire( string $type, array $context ): void {
		$context += array(
			'user_id'       => 0,
			'email_hash'    => '',
			'lang'          => '',
			'course_id'     => 0,
			'unit_id'       => 0,
			'occurrence_id' => 0,
			'org_id'        => 0,
			'invitation_id' => 0,
		);
		\RoosterLMS\Messages\Events::fire( $type, $context );
	}
}
