<?php

namespace RoosterLMS\Orgs\Registration;

use RoosterLMS\Orgs\StaffStatus;

defined( 'ABSPATH' ) || exit;

final class ReservedKeys {

	public const WORDS = array( 'email', 'first_name', 'last_name', 'job_role', 'also_at', 'manager', 'instructor', 'manages', 'teaches', 'status', 'active_until', 'location', 'path', 'meta' );

	public const ALIASES = array(
		'email',
		'emailaddress',
		'mail',
		'ηλεκτρονικοταχυδρομειο',
		'firstname',
		'first',
		'name',
		'givenname',
		'forename',
		'ονομα',
		'lastname',
		'last',
		'surname',
		'familyname',
		'επωνυμο',
		'jobrole',
		'role',
		'specialty',
		'speciality',
		'ειδικοτητα',
		'manager',
		'ismanager',
		'υπευθυνοσ',
		'instructor',
		'isinstructor',
		'εκπαιδευτησ',
		'manages',
		'managerof',
		'διαχειριζεται',
		'teaches',
		'instructorof',
		'διδασκει',
		'status',
		'staffstatus',
		'κατασταση',
		'activeuntil',
		'activetill',
		'activeto',
		'until',
		'enddate',
		'expires',
		'expiry',
		'expirydate',
		'ενεργοσεωσ',
		'ενεργοσμεχρι',
		'ενεργηεωσ',
		'ενεργημεχρι',
		'εωσ',
		'μεχρι',
		'ληξη',
		'ημερομηνιαληξησ',
		'alsoat',
		'otherunits',
		'memberof',
		'επισησσε',
		'location',
		'τοποθεσια',
		'unitpath',
		'διαδρομημοναδασ',
		'path',
	);

	public static function normal( string $text ): string {
		return StaffStatus::normalize( $text );
	}

	public static function reserved( string $text ): bool {
		$normal = self::normal( $text );
		if ( '' === $normal ) {
			return false;
		}
		foreach ( self::WORDS as $word ) {
			if ( self::normal( $word ) === $normal ) {
				return true;
			}
		}
		return in_array( $normal, self::ALIASES, true );
	}
}
