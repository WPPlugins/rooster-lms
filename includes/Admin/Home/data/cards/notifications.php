<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'centre'  => array(
			'title'    => __( 'Notification centre', 'rooster-lms' ),
			'desc'     => __( 'Switch each e-mail to learners and staff on or off, edit its texts and timing, send a test', 'rooster-lms' ),
			'keywords' => 'notifications e-mails switches texts templates timing reminders test placeholders ειδοποιήσεις μηνύματα υπενθυμίσεις',
			'listed'   => false,
			'cap'      => array( \RoosterLMS\Admin\AdminModule::SETTINGS_CAP, \RoosterLMS\Messages\TemplateService::CAP ),
		),
		'counts'  => array(
			'title'    => __( 'Queue', 'rooster-lms' ),
			'desc'     => __( 'How many e-mails of each kind are waiting, sent, skipped or failed, and send the due ones now', 'rooster-lms' ),
			'keywords' => 'queue counts due send now waiting sent failed ουρά αποστολή',
		),
		'queue'   => array(
			'title'    => __( 'Queued e-mails', 'rooster-lms' ),
			'desc'     => __( 'Every queued e-mail, newest first, with its kind, learner ID, status, times and tries', 'rooster-lms' ),
			'keywords' => 'queue e-mails status waiting sent skipped failed tries ουρά μηνυμάτων',
		),
		'preview' => array(
			'title'    => __( 'Preview an e-mail', 'rooster-lms' ),
			'desc'     => __( 'Show the e-mail a member would get, in their language or one you choose, without sending it', 'rooster-lms' ),
			'keywords' => 'preview e-mail member language test προεπισκόπηση',
			'anchor'   => 'rooster-lms-preview',
			'cap'      => array( \RoosterLMS\Admin\AdminModule::SETTINGS_CAP, \RoosterLMS\Admin\AdminModule::ORGS_CAP ),
		),
	),
);
