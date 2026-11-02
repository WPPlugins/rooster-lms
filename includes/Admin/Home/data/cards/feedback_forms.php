<?php

defined( 'ABSPATH' ) || exit;

return array(
	'cards' => array(
		'attach'     => array(
			'title'    => __( 'Attach a form', 'rooster-lms' ),
			'desc'     => __( 'Ask a survey quiz at chapter ends or course ends; answering is optional and never holds up progress', 'rooster-lms' ),
			'keywords' => 'attach feedback form questionnaire survey chapter course end satisfaction ερωτηματολόγιο αξιολόγηση ικανοποίηση',
		),
		'edit'       => array(
			'args'     => array( 'form' => '0' ),
			'title'    => __( 'Edit the form', 'rooster-lms' ),
			'desc'     => __( 'Change where the questionnaire is asked, for whom, its privacy, its order and its status', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'list'       => array(
			'title'    => __( 'Attached forms', 'rooster-lms' ),
			'desc'     => __( 'Every attached questionnaire with where it is asked, its privacy and its responses, ready to edit', 'rooster-lms' ),
			'keywords' => 'attached forms responses privacy confidential attributed archive φόρμες απαντήσεις',
		),
		'new_survey' => array(
			'args'     => array( 'action' => \RoosterLMS\Admin\FeedbackFormsPage::ACTION_NEW_SURVEY ),
			'title'    => __( 'New questionnaire', 'rooster-lms' ),
			'desc'     => __( 'Create a draft quiz in survey mode, add its rating, choice and comment questions, then attach it', 'rooster-lms' ),
			'keywords' => 'new questionnaire survey quiz rating questions νέο ερωτηματολόγιο',
			'pin'      => false,
		),
		'wizard'     => array(
			'args'     => array( 'action' => \RoosterLMS\Admin\SurveyWizard::ACTION ),
			'title'    => __( 'Surveys wizard', 'rooster-lms' ),
			'desc'     => __( 'Choose a programme and the questionnaire asked after each chapter, course, module and the whole programme', 'rooster-lms' ),
			'keywords' => 'wizard satisfaction surveys programme module course chapter starter questionnaire οδηγός έρευνα ικανοποίησης πρόγραμμα ενότητα',
			'pin'      => false,
		),
	),
);
