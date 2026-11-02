<?php

defined( 'ABSPATH' ) || exit;

return array(
	'tabs'  => array(
		'qa'        => array(
			'title'    => __( 'Questions and answers', 'rooster-lms' ),
			'desc'     => __( 'Moderate the questions and replies learners write under lessons, those awaiting approval first', 'rooster-lms' ),
			'keywords' => 'q&a questions replies moderation approve hide pin answer ερωτήσεις απαντήσεις έγκριση',
		),
		'reviews'   => array(
			'title'    => __( 'Reviews', 'rooster-lms' ),
			'desc'     => __( 'Approve, reject or answer the reviews learners write about courses, and see each course\'s average', 'rooster-lms' ),
			'keywords' => 'reviews ratings stars approve reject reply average κριτικές αστέρια',
		),
		'waitlists' => array(
			'title'    => __( 'Waitlists', 'rooster-lms' ),
			'desc'     => __( 'See who waits for each coming-soon course, remove entries and export the list', 'rooster-lms' ),
			'keywords' => 'waitlist coming soon launch notify export csv λίστα αναμονής σύντομα',
		),
		'feedback'  => array(
			'title'    => __( 'Feedback forms', 'rooster-lms' ),
			'desc'     => __( 'Attach the survey quizzes learners answer after a chapter or a course, and see every attached form with its responses', 'rooster-lms' ),
			'cap'      => array( \RoosterLMS\Admin\FeedbackFormsPage::CAP ),
			'keywords' => 'feedback forms survey questionnaire attach chapter course end responses φόρμες ανατροφοδότησης ερωτηματολόγιο αξιολόγηση',
		),
	),
	'cards' => array(
		'qa'              => array(
			'tab'      => 'qa',
			'title'    => __( 'Questions and replies', 'rooster-lms' ),
			'desc'     => __( 'Filter by course, lesson, status and author, then approve, hide, trash, pin or mark the answer', 'rooster-lms' ),
			'keywords' => 'questions replies pending visible hidden trash filter course lesson author bulk εκκρεμείς κρυφές',
		),
		'reviews'         => array(
			'tab'      => 'reviews',
			'title'    => __( 'Course reviews', 'rooster-lms' ),
			'desc'     => __( 'Filter by course, stars and status, then approve, reject, reply to or trash reviews', 'rooster-lms' ),
			'keywords' => 'reviews pending approved rejected stars reply bulk κριτικές εγκεκριμένες απορριφθείσες',
		),
		'review_summary'  => array(
			'tab'      => 'reviews',
			'title'    => __( 'Reviews per course', 'rooster-lms' ),
			'desc'     => __( 'Each course\'s average stars with its approved, waiting and rejected reviews', 'rooster-lms' ),
			'keywords' => 'average rating summary per course μέσος όρος βαθμολογίας',
		),
		'waitlists'       => array(
			'tab'      => 'waitlists',
			'title'    => __( 'Courses with a waitlist', 'rooster-lms' ),
			'desc'     => __( 'Confirmed, unconfirmed and told entries per course, with the course\'s launch date', 'rooster-lms' ),
			'keywords' => 'waitlists courses confirmed unconfirmed notified launch λίστες αναμονής',
		),
		'waitlist'        => array(
			'tab'      => 'waitlists',
			'title'    => __( 'Waitlist entries', 'rooster-lms' ),
			'desc'     => __( 'The people on one course\'s waitlist, to remove or to export as CSV', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'feedback_attach' => array(
			'tab'      => 'feedback',
			'title'    => __( 'Attach a form', 'rooster-lms' ),
			'desc'     => __( 'Ask a survey quiz at chapter ends or course ends; answering is optional and never holds up progress', 'rooster-lms' ),
			'keywords' => 'attach feedback form questionnaire survey chapter course end satisfaction ερωτηματολόγιο αξιολόγηση ικανοποίηση',
			'listed'   => false,
		),
		'feedback_edit'   => array(
			'tab'      => 'feedback',
			'args'     => array( 'form' => '0' ),
			'title'    => __( 'Edit the form', 'rooster-lms' ),
			'desc'     => __( 'Change where the questionnaire is asked, for whom, its privacy, its order and its status', 'rooster-lms' ),
			'optional' => true,
			'pin'      => false,
		),
		'feedback_list'   => array(
			'tab'      => 'feedback',
			'title'    => __( 'Attached forms', 'rooster-lms' ),
			'desc'     => __( 'Every attached questionnaire with where it is asked, its privacy and its responses, ready to edit', 'rooster-lms' ),
			'keywords' => 'attached forms responses privacy confidential attributed archive φόρμες απαντήσεις',
			'listed'   => false,
		),
	),
);
