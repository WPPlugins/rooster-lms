<?php

defined( 'ABSPATH' ) || exit;

return array(
	'tabs'  => array(
		'banks'      => array(
			'title'    => __( 'Banks', 'rooster-lms' ),
			'desc'     => __( 'The question banks with their questions per category and the quizzes drawing from them', 'rooster-lms' ),
			'keywords' => 'question banks pools draws τράπεζες ερωτήσεων',
		),
		'categories' => array(
			'title'    => __( 'Categories', 'rooster-lms' ),
			'desc'     => __( 'The question categories quizzes draw from, with the number of questions in each', 'rooster-lms' ),
			'keywords' => 'question categories κατηγορίες ερωτήσεων',
		),
		'questions'  => array(
			'title'    => __( 'Questions', 'rooster-lms' ),
			'desc'     => __( 'A quiz\'s or bank\'s questions as a list, each opened in place, or as a table grouped by category with the editor beside it: reorder, duplicate, copy to other quizzes', 'rooster-lms' ),
			'keywords' => 'questions list table designer editor reorder duplicate copy ερωτήσεις λίστα πίνακας σχεδιαστής επεξεργασία',
		),
		'all'        => array(
			'title'    => __( 'All questions', 'rooster-lms' ),
			'desc'     => __( 'Every question of every quiz and bank with its answers and the right ones: filter, search, export to Excel or print a test paper or an answer key', 'rooster-lms' ),
			'keywords' => 'all questions answers correct export excel xlsx csv print paper test answer key όλες οι ερωτήσεις απαντήσεις σωστές εξαγωγή εκτύπωση',
		),
	),
	'cards' => array(
		'questions'  => array(
			'tab'      => 'questions',
			'title'    => __( 'Questions', 'rooster-lms' ),
			'desc'     => __( 'Every question in a list (text, type and answers edited in place, a "+" between questions, bank draws at the end) or a table (type, points, answers, time and version; drag to reorder or recategorise; bulk category, points, copy and delete)', 'rooster-lms' ),
			'keywords' => 'questions list table type points answers image answers bank draws drag category bulk ερωτήσεις λίστα πίνακας τύπος βαθμοί απαντήσεις κληρώσεις',
		),
		'editor'     => array(
			'tab'      => 'questions',
			'title'    => __( 'Question editor', 'rooster-lms' ),
			'desc'     => __( 'The open question: type, text, answer key, scoring, images and hint, explanation and versions, each saved as you go with Undo', 'rooster-lms' ),
			'keywords' => 'question editor type text answer key scoring images hint explanation versions επεξεργαστής ερώτησης κλειδί απαντήσεων βαθμοί',
			'listed'   => false,
			'optional' => true,
		),
		'quizzes'    => array(
			'tab'      => 'questions',
			'title'    => __( 'Quizzes — drop a question here to copy it', 'rooster-lms' ),
			'desc'     => __( 'Drag a question onto a quiz or bank to copy it there; its menu copies or moves it too', 'rooster-lms' ),
			'keywords' => 'quizzes banks drag drop copy move question κουίζ τράπεζες σύρετε αντιγραφή μεταφορά',
			'listed'   => false,
			'optional' => true,
		),
		'banks'      => array(
			'tab'      => 'banks',
			'title'    => __( 'Question banks', 'rooster-lms' ),
			'desc'     => __( 'Open a bank to edit its questions, and see which quizzes draw from it', 'rooster-lms' ),
			'keywords' => 'banks questions quizzes edit τράπεζες',
			'listed'   => false,
		),
		'all_questions' => array(
			'tab'      => 'all',
			'title'    => __( 'All questions', 'rooster-lms' ),
			'desc'     => __( 'One row per question: its quiz or bank, type, text, answers with the right ones ticked and the right answer in words', 'rooster-lms' ),
			'keywords' => 'questions answers correct type category quiz bank ερωτήσεις απαντήσεις σωστή',
		),
		'all_options'   => array(
			'tab'      => 'all',
			'title'    => __( 'Answer options', 'rooster-lms' ),
			'desc'     => __( 'One row per answer option of the questions shown: whether it is right, its question and its quiz or bank', 'rooster-lms' ),
			'keywords' => 'answer options choices correct επιλογές απαντήσεων σωστή',
		),
		'all_import'    => array(
			'tab'      => 'all',
			'title'    => __( 'Import from Excel', 'rooster-lms' ),
			'desc'     => __( 'Upload the workbook of a sheet per quiz after changing it offline: preview the changed, new and refused questions, apply, undo', 'rooster-lms' ),
			'keywords' => 'import excel xlsx upload questions answers offline changes preview undo εισαγωγή excel ερωτήσεις αλλαγές αναίρεση',
		),
		'categories' => array(
			'tab'      => 'categories',
			'title'    => __( 'Question categories', 'rooster-lms' ),
			'desc'     => __( 'Rename categories in place, add, archive, restore or delete them', 'rooster-lms' ),
			'keywords' => 'categories rename add archive delete κατηγορίες',
		),
	),
);
