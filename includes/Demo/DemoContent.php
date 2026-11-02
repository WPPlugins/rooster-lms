<?php

namespace RoosterLMS\Demo;

defined( 'ABSPATH' ) || exit;

final class DemoContent {

	private const BED      = array( 0.06, 0.10, 0.34, 0.50 );
	private const DESK     = array( 0.56, 0.06, 0.26, 0.16 );
	private const BATHROOM = array( 0.62, 0.46, 0.34, 0.48 );
	private const WARDROBE = array( 0.06, 0.72, 0.24, 0.20 );
	private const ARMCHAIR = array( 0.47, 0.42, 0.07, 0.11 );

	public static function course(): array {
		return array(
			'title'    => __( 'Rooster LMS showcase: every question type', 'rooster-lms' ),
			'excerpt'  => __( 'Try every kind of question Rooster LMS offers, each one as plain form fields and as an interactive H5P version, in a short hotel course.', 'rooster-lms' ),
			'content'  => self::welcome(),
			'sections' => array(
				array(
					'title'   => __( 'Start here', 'rooster-lms' ),
					'lessons' => array(
						array(
							'kind'    => 'text',
							'title'   => __( 'Welcome to the showcase', 'rooster-lms' ),
							'content' => self::welcome(),
						),
					),
				),
				array(
					'title'   => __( 'Choose the answer', 'rooster-lms' ),
					'lessons' => array(
						array(
							'kind'    => 'text',
							'title'   => __( 'About choice questions', 'rooster-lms' ),
							'content' => self::paragraph( __( 'A choice question offers answers to pick from: one right answer, several, or true and false. Each kind appears twice in the quiz: as plain form fields, and as an interactive H5P version you click.', 'rooster-lms' ) ),
						),
						array(
							'kind'      => 'quiz',
							'title'     => __( 'Choice questions', 'rooster-lms' ),
							'questions' => self::choice(),
						),
					),
				),
				array(
					'title'   => __( 'Words and numbers', 'rooster-lms' ),
					'lessons' => array(
						array(
							'kind'    => 'text',
							'title'   => __( 'About gaps, numbers and essays', 'rooster-lms' ),
							'content' => self::paragraph( __( 'A gap can be filled by typing, by choosing from a list, or by dragging a word into it. A short answer accepts several spellings, a number accepts a margin and can be set with a slider, and an essay is graded by your instructor.', 'rooster-lms' ) ),
						),
						array(
							'kind'      => 'quiz',
							'title'     => __( 'Fill in, type and count', 'rooster-lms' ),
							'questions' => self::words(),
						),
					),
				),
				array(
					'title'   => __( 'Order and match', 'rooster-lms' ),
					'lessons' => array(
						array(
							'kind'    => 'text',
							'title'   => __( 'About ordering and matching', 'rooster-lms' ),
							'content' => self::paragraph( __( 'Put steps in order, match each item with its partner, or sort items into groups. With the interactive versions you drag the items with the mouse, a finger or the keyboard.', 'rooster-lms' ) ),
						),
						array(
							'kind'      => 'quiz',
							'title'     => __( 'Put in order, match and sort', 'rooster-lms' ),
							'questions' => self::order(),
						),
					),
				),
				array(
					'title'   => __( 'Pictures and text', 'rooster-lms' ),
					'lessons' => array(
						array(
							'kind'    => 'text',
							'title'   => __( 'About picture and text questions', 'rooster-lms' ),
							'content' => self::paragraph( __( 'Click the right area of a picture, choose a label for each numbered area, or mark the right words in a text. The picture questions also offer a list of the areas for keyboard and screen reader users.', 'rooster-lms' ) ),
						),
						array(
							'kind'      => 'quiz',
							'title'     => __( 'Click, label and mark', 'rooster-lms' ),
							'questions' => self::pictures(),
						),
					),
				),
				array(
					'title'   => __( 'Interactive questions (H5P)', 'rooster-lms' ),
					'lessons' => array(
						array(
							'kind'    => 'text',
							'title'   => __( 'About interactive content', 'rooster-lms' ),
							'content' => self::paragraph( __( 'H5P content runs inside Rooster LMS: as a lesson of its own, and as a quiz question that counts towards the grade. The server checks the answers again, so a score cannot be faked in the browser.', 'rooster-lms' ) ),
						),
						array(
							'kind'  => 'h5p',
							'title' => __( 'Practise: drag the words', 'rooster-lms' ),
							'h5p'   => 'lesson',
						),
						array(
							'kind'      => 'quiz',
							'title'     => __( 'H5P content as quiz questions', 'rooster-lms' ),
							'questions' => self::h5p_questions(),
						),
					),
				),
				DemoInteractive::games(),
				DemoInteractive::interactive_lessons(),
				array(
					'title'   => __( 'One question at a time', 'rooster-lms' ),
					'lessons' => array(
						array(
							'kind'    => 'text',
							'title'   => __( 'About one question at a time', 'rooster-lms' ),
							'content' => self::paragraph( __( 'A quiz can show one question at a time, with or without a time limit per question. This one tells a short story and lets you go back one step.', 'rooster-lms' ) ),
						),
						array(
							'kind'       => 'quiz',
							'key'        => 'case',
							'title'      => __( 'A night at the front desk', 'rooster-lms' ),
							'sequential' => true,
							'stimulus'   => __( 'It is midnight. The guest in room 214 calls the front desk: the air conditioning has stopped working, the room is hot, and the guest has a flight at six in the morning.', 'rooster-lms' ),
							'questions'  => self::sequence(),
						),
					),
				),
				array(
					'title'   => __( 'Your opinion', 'rooster-lms' ),
					'lessons' => array(
						array(
							'kind'    => 'text',
							'title'   => __( 'About surveys', 'rooster-lms' ),
							'content' => self::paragraph( __( 'A survey records answers without grading them. The course team sees the results: the recommend score, the ratings and the average place of each ranked item.', 'rooster-lms' ) ),
						),
						array(
							'kind'      => 'quiz',
							'key'       => 'survey',
							'title'     => __( 'Tell us what you think', 'rooster-lms' ),
							'survey'    => true,
							'questions' => self::survey(),
						),
					),
				),
				array(
					'title'   => __( 'Options you can set', 'rooster-lms' ),
					'lessons' => array(
						array(
							'kind'    => 'text',
							'title'   => __( 'About question options', 'rooster-lms' ),
							'content' => self::paragraph( __( 'Every question can carry an explanation shown in the review, give partial credit or none, accept answers with or without accents, take a number with a margin, or be required. A quiz can shuffle the answers of its questions.', 'rooster-lms' ) ),
						),
						array(
							'kind'            => 'quiz',
							'title'           => __( 'Explanations, credit and tolerance', 'rooster-lms' ),
							'shuffle_options' => true,
							'questions'       => self::options(),
						),
					),
				),
				array(
					'title'   => __( 'Everything in one quiz', 'rooster-lms' ),
					'lessons' => array(
						array(
							'kind'    => 'text',
							'title'   => __( 'About the big quiz', 'rooster-lms' ),
							'content' => self::paragraph( __( 'The last quiz puts every question type of this course on one page: the plain and the interactive versions, the pictures and the H5P contents.', 'rooster-lms' ) ),
						),
						array(
							'kind'      => 'quiz',
							'key'       => 'all',
							'title'     => __( 'All question types in one quiz', 'rooster-lms' ),
							'questions' => self::all_in_one(),
						),
					),
				),
			),
		);
	}

	private static function welcome(): string {
		$items = array(
			__( 'Choose the answer: single and multiple choice, true or false.', 'rooster-lms' ),
			__( 'Words and numbers: fill in the gaps by typing, from a list or by dragging words; short answers, numbers with a slider and an essay.', 'rooster-lms' ),
			__( 'Order and match: put steps in order, match pairs and sort items into groups.', 'rooster-lms' ),
			__( 'Pictures and text: click the right area of a picture, label a picture and mark words in a text.', 'rooster-lms' ),
			__( 'Interactive questions: seventeen H5P question types inside graded quizzes.', 'rooster-lms' ),
			__( 'Games that teach: a memory game, a crossword, find the words, flashcards, dialog cards, image pairing and sequencing, quick sums and a personality quiz.', 'rooster-lms' ),
			__( 'Interactive lessons: a branching scenario, an interactive video, a course presentation, an interactive book, a 360 tour, a timeline, image hotspots and an accordion.', 'rooster-lms' ),
			__( 'One question at a time: a case, with a step back allowed.', 'rooster-lms' ),
			__( 'Your opinion: a survey with a recommend score, a rating grid and a ranking.', 'rooster-lms' ),
		);
		$list  = '';
		foreach ( $items as $item ) {
			$list .= '<li>' . esc_html( $item ) . '</li>';
		}
		return '<!-- wp:paragraph --><p>' . esc_html__( 'This short course shows every kind of question Rooster LMS offers. Most question types appear twice: once as plain form fields and once as an interactive (H5P) version, so you can compare them.', 'rooster-lms' ) . '</p><!-- /wp:paragraph -->'
			. '<!-- wp:list --><ul>' . $list . '</ul><!-- /wp:list -->'
			. '<!-- wp:paragraph --><p>' . esc_html__( 'You can take every quiz as often as you like. After each quiz, the review shows the right answers.', 'rooster-lms' ) . '</p><!-- /wp:paragraph -->';
	}

	public static function paragraph( string $text ): string {
		return '<!-- wp:paragraph --><p>' . esc_html( $text ) . '</p><!-- /wp:paragraph -->';
	}

	private static function choice(): array {
		return array(
			array(
				'qtype'       => 'single',
				'interactive' => 'off',
				'points'      => 1,
				'image'       => true,
				'hint'        => __( 'Think of what protects the mattress.', 'rooster-lms' ),
				'text'        => __( 'Plain fields. Which goes on the bed first?', 'rooster-lms' ),
				'options'     => array(
					array( __( 'The mattress protector', 'rooster-lms' ), true, __( 'Right: it goes under everything else.', 'rooster-lms' ) ),
					array( __( 'The pillows', 'rooster-lms' ), false, __( 'The pillows come last.', 'rooster-lms' ) ),
					array( __( 'The bedspread', 'rooster-lms' ), false, __( 'The bedspread goes on top.', 'rooster-lms' ) ),
				),
			),
			array(
				'qtype'       => 'single',
				'interactive' => 'on',
				'points'      => 1,
				'text'        => __( 'Interactive. A guest reports a dripping tap. Whom do you call?', 'rooster-lms' ),
				'options'     => array(
					array( __( 'Maintenance', 'rooster-lms' ), true ),
					array( __( 'Housekeeping', 'rooster-lms' ), false ),
					array( __( 'The restaurant', 'rooster-lms' ), false ),
				),
			),
			array(
				'qtype'       => 'multiple',
				'interactive' => 'off',
				'points'      => 2,
				'text'        => __( 'Plain fields. Which items belong to a standard bathroom set?', 'rooster-lms' ),
				'options'     => array(
					array( __( 'Hand towel', 'rooster-lms' ), true ),
					array( __( 'Bath towel', 'rooster-lms' ), true ),
					array( __( 'Bath mat', 'rooster-lms' ), true ),
					array( __( 'Pillowcase', 'rooster-lms' ), false ),
				),
			),
			array(
				'qtype'       => 'multiple',
				'interactive' => 'on',
				'points'      => 2,
				'text'        => __( 'Interactive. Which show that a room is ready for the next guest?', 'rooster-lms' ),
				'options'     => array(
					array( __( 'The bed is made', 'rooster-lms' ), true ),
					array( __( 'The bin is empty', 'rooster-lms' ), true ),
					array( __( 'The minibar is restocked', 'rooster-lms' ), true ),
					array( __( 'The window was left open all night', 'rooster-lms' ), false ),
				),
			),
			array(
				'qtype'       => 'truefalse',
				'interactive' => 'off',
				'points'      => 1,
				'text'        => __( 'Plain fields. Clean towels are folded before they go on the rail.', 'rooster-lms' ),
				'options'     => self::true_false( true ),
			),
			array(
				'qtype'       => 'truefalse',
				'interactive' => 'on',
				'points'      => 1,
				'text'        => __( 'Interactive. You may enter a room with a "Do not disturb" sign to restock the minibar.', 'rooster-lms' ),
				'options'     => self::true_false( false ),
			),
		);
	}

	private static function words(): array {
		return array(
			array(
				'qtype'       => 'gaps',
				'interactive' => 'off',
				'gapSelect'   => false,
				'points'      => 2,
				/* translators: the numbers in double square brackets mark the gaps: keep each one where its word goes. */
				'text'        => __( 'Plain fields, typed. Sheets are changed every [[1]] days, and towels when the guest leaves them on the [[2]].', 'rooster-lms' ),
				'gaps'        => array(
					array( 'answers' => array( __( 'three', 'rooster-lms' ), '3' ) ),
					array( 'answers' => array( __( 'floor', 'rooster-lms' ) ) ),
				),
			),
			array(
				'qtype'       => 'gaps',
				'interactive' => 'on',
				'gapSelect'   => false,
				'points'      => 1,
				/* translators: [[1]] is a gap: keep it. */
				'text'        => __( 'Interactive, typed. The housekeeping trolley is restocked at the end of each [[1]].', 'rooster-lms' ),
				'gaps'        => array(
					array( 'answers' => array( __( 'shift', 'rooster-lms' ) ) ),
				),
			),
			array(
				'qtype'       => 'gaps',
				'interactive' => 'off',
				'points'      => 2,
				/* translators: the numbers in double square brackets mark the gaps: keep each one where its word goes. */
				'text'        => __( 'Plain fields, from a list. Check-in starts at [[1]] and check-out ends at [[2]].', 'rooster-lms' ),
				'gaps'        => array(
					array( 'answers' => array( '14:00' ) ),
					array( 'answers' => array( '12:00' ) ),
				),
				'gapExtra'    => array( '10:00', '18:00' ),
			),
			array(
				'qtype'       => 'gaps',
				'interactive' => 'on',
				'points'      => 3,
				/* translators: the numbers in double square brackets mark the gaps: keep each one where its word goes. */
				'text'        => __( 'Interactive, drag the words. The [[1]] goes on the bed, the [[2]] in the bathroom and the [[3]] on the desk.', 'rooster-lms' ),
				'gaps'        => array(
					array( 'answers' => array( __( 'pillow', 'rooster-lms' ) ) ),
					array( 'answers' => array( __( 'towel', 'rooster-lms' ) ) ),
					array( 'answers' => array( __( 'lamp', 'rooster-lms' ) ) ),
				),
				'gapExtra'    => array( __( 'kettle', 'rooster-lms' ) ),
			),
			array(
				'qtype'   => 'short',
				'points'  => 1,
				'text'    => __( 'Short answer. What do we call the person who cleans the guest rooms?', 'rooster-lms' ),
				'answers' => array( __( 'room attendant', 'rooster-lms' ), __( 'housekeeper', 'rooster-lms' ), __( 'chambermaid', 'rooster-lms' ) ),
			),
			array(
				'qtype'     => 'short',
				'points'    => 1,
				'text'      => __( 'A number with a slider. At what temperature are sheets washed?', 'rooster-lms' ),
				'answers'   => array(),
				'number'    => array(
					'value'     => 60,
					'tolerance' => 5,
				),
				'unitLabel' => '°C',
				'slider'    => array(
					'min'  => 30,
					'max'  => 95,
					'step' => 5,
				),
			),
			array(
				'qtype'  => 'essay',
				'points' => 3,
				'text'   => __( 'Essay (graded by your instructor). How would you welcome a guest who arrives tired after a long journey?', 'rooster-lms' ),
			),
		);
	}

	private static function order(): array {
		return array(
			array(
				'qtype'       => 'order',
				'interactive' => 'off',
				'points'      => 2,
				'text'        => __( 'Plain fields. Put the steps of cleaning a room in order.', 'rooster-lms' ),
				'options'     => array(
					array( __( 'Open the window', 'rooster-lms' ) ),
					array( __( 'Strip the bed', 'rooster-lms' ) ),
					array( __( 'Dust the furniture', 'rooster-lms' ) ),
					array( __( 'Vacuum the floor', 'rooster-lms' ) ),
				),
			),
			array(
				'qtype'       => 'order',
				'interactive' => 'on',
				'points'      => 2,
				'text'        => __( 'Interactive. Put the steps of a check-in in order.', 'rooster-lms' ),
				'options'     => array(
					array( __( 'Greet the guest', 'rooster-lms' ) ),
					array( __( 'Ask for an identity document', 'rooster-lms' ) ),
					array( __( 'Hand over the key card', 'rooster-lms' ) ),
					array( __( 'Explain the breakfast times', 'rooster-lms' ) ),
				),
			),
			array(
				'qtype'       => 'match',
				'interactive' => 'off',
				'points'      => 2,
				'text'        => __( 'Plain fields. Match each item with its place.', 'rooster-lms' ),
				'pairs'       => array(
					array( __( 'Bathrobe', 'rooster-lms' ), __( 'Bathroom', 'rooster-lms' ) ),
					array( __( 'Duvet', 'rooster-lms' ), __( 'Bed', 'rooster-lms' ) ),
					array( __( 'Kettle', 'rooster-lms' ), __( 'Desk', 'rooster-lms' ) ),
				),
			),
			array(
				'qtype'       => 'match',
				'interactive' => 'on',
				'points'      => 2,
				'text'        => __( 'Interactive. Drag each item to the place it belongs.', 'rooster-lms' ),
				'pairs'       => array(
					array( __( 'Shampoo', 'rooster-lms' ), __( 'Bathroom', 'rooster-lms' ) ),
					array( __( 'Pillow', 'rooster-lms' ), __( 'Bed', 'rooster-lms' ) ),
					array( __( 'Notepad', 'rooster-lms' ), __( 'Desk', 'rooster-lms' ) ),
				),
			),
			array(
				'qtype'       => 'match',
				'many'        => true,
				'interactive' => 'off',
				'points'      => 2,
				'text'        => __( 'Plain fields. Sort each item into its group.', 'rooster-lms' ),
				'pairs'       => self::groups(),
			),
			array(
				'qtype'       => 'match',
				'many'        => true,
				'interactive' => 'on',
				'points'      => 2,
				'text'        => __( 'Interactive. Drag each item into its group.', 'rooster-lms' ),
				'pairs'       => self::groups(),
			),
		);
	}

	private static function pictures(): array {
		return array(
			array(
				'qtype'  => 'hotspot',
				'points' => 1,
				'image'  => true,
				'text'   => __( 'Click the right area. Where is the bathroom?', 'rooster-lms' ),
				'zones'  => array(
					self::zone( __( 'Bathroom', 'rooster-lms' ), 'rect', self::BATHROOM, true ),
					self::zone( __( 'Bed', 'rooster-lms' ), 'rect', self::BED ),
					self::zone( __( 'Desk', 'rooster-lms' ), 'rect', self::DESK ),
					self::zone( __( 'Wardrobe', 'rooster-lms' ), 'rect', self::WARDROBE ),
				),
			),
			array(
				'qtype'  => 'hotspot',
				'points' => 2,
				'image'  => true,
				'text'   => __( 'Click every right area. Where can a guest sit or lie down?', 'rooster-lms' ),
				'zones'  => array(
					self::zone( __( 'Bed', 'rooster-lms' ), 'rect', self::BED, true ),
					self::zone( __( 'Armchair', 'rooster-lms' ), 'circle', self::ARMCHAIR, true ),
					self::zone( __( 'Desk', 'rooster-lms' ), 'rect', self::DESK ),
					self::zone( __( 'Bathroom', 'rooster-lms' ), 'rect', self::BATHROOM ),
				),
			),
			array(
				'qtype'  => 'label',
				'points' => 4,
				'image'  => true,
				'text'   => __( 'Label the picture. Choose the name of each numbered area.', 'rooster-lms' ),
				'zones'  => array(
					self::zone( '', 'rect', self::BED, false, __( 'Bed', 'rooster-lms' ) ),
					self::zone( '', 'rect', self::DESK, false, __( 'Desk', 'rooster-lms' ) ),
					self::zone( '', 'rect', self::BATHROOM, false, __( 'Bathroom', 'rooster-lms' ) ),
					self::zone( '', 'rect', self::WARDROBE, false, __( 'Wardrobe', 'rooster-lms' ) ),
				),
			),
			array(
				'qtype'   => 'mark',
				'points'  => 3,
				'text'    => __( 'Mark the words. Which of these do you find in a bathroom?', 'rooster-lms' ),
				/* translators: the words between asterisks are the right answers: keep the asterisks around the translated words. */
				'passage' => __( 'On the trolley there is a *towel*, a pillow, a bar of *soap*, a lamp and a bottle of *shampoo*.', 'rooster-lms' ),
			),
		);
	}

	private static function h5p_questions(): array {
		$out = array();
		foreach ( array(
			'multichoice' => __( 'H5P Multiple Choice.', 'rooster-lms' ),
			'truefalse'   => __( 'H5P True / False.', 'rooster-lms' ),
			'blanks'      => __( 'H5P Fill in the Blanks.', 'rooster-lms' ),
			'dragtext'    => __( 'H5P Drag the Words.', 'rooster-lms' ),
			'markwords'   => __( 'H5P Mark the Words.', 'rooster-lms' ),
			'choiceset'   => __( 'H5P Single Choice Set.', 'rooster-lms' ),
			'paragraphs'  => __( 'H5P Sort the Paragraphs.', 'rooster-lms' ),
		) + DemoInteractive::questions() as $key => $text ) {
			$out[] = array(
				'qtype'  => 'h5p',
				'points' => 2,
				'text'   => $text,
				'h5p'    => $key,
			);
		}
		return $out;
	}

	private static function sequence(): array {
		return array(
			array(
				'qtype'     => 'single',
				'points'    => 1,
				'timeLimit' => 60,
				'required'  => true,
				'text'      => __( 'One minute, required. What do you do first?', 'rooster-lms' ),
				'options'   => array(
					array( __( 'Offer the guest another room or a fan straight away', 'rooster-lms' ), true ),
					array( __( 'Promise that maintenance will come in the morning', 'rooster-lms' ), false ),
					array( __( 'Ask the guest to open the window', 'rooster-lms' ), false ),
				),
			),
			array(
				'qtype'   => 'truefalse',
				'points'  => 1,
				'text'    => __( 'You write the fault in the maintenance log before your shift ends.', 'rooster-lms' ),
				'options' => self::true_false( true ),
			),
			array(
				'qtype'   => 'order',
				'points'  => 2,
				'text'    => __( 'Put your next steps in order.', 'rooster-lms' ),
				'options' => array(
					array( __( 'Apologise to the guest', 'rooster-lms' ) ),
					array( __( 'Move the guest to a free room', 'rooster-lms' ) ),
					array( __( 'Book a wake-up call for five', 'rooster-lms' ) ),
				),
			),
		);
	}

	private static function survey(): array {
		$rating = static fn( string $text ): array => array(
			'qtype'     => 'rating',
			'text'      => $text,
			'scale'     => array(
				'min' => 1,
				'max' => 5,
			),
			'lowLabel'  => __( 'Not at all', 'rooster-lms' ),
			'highLabel' => __( 'Completely', 'rooster-lms' ),
		);
		return array(
			array(
				'qtype'     => 'rating',
				'nps'       => true,
				'text'      => __( 'How likely are you to recommend this course to a colleague?', 'rooster-lms' ),
				'scale'     => array(
					'min' => 0,
					'max' => 10,
				),
				'lowLabel'  => __( 'Not at all likely', 'rooster-lms' ),
				'highLabel' => __( 'Extremely likely', 'rooster-lms' ),
			),
			array(
				'qtype'     => 'rating',
				'self'      => true,
				'text'      => __( 'A self-assessment. How confident do you feel about building your own quizzes now?', 'rooster-lms' ),
				'scale'     => array(
					'min' => 1,
					'max' => 5,
				),
				'lowLabel'  => __( 'Not at all', 'rooster-lms' ),
				'highLabel' => __( 'Completely', 'rooster-lms' ),
			),
			$rating( __( 'The questions were clear.', 'rooster-lms' ) ),
			$rating( __( 'The interactive questions were easy to use.', 'rooster-lms' ) ),
			array(
				'qtype'   => 'order',
				'text'    => __( 'Which question types did you like most?', 'rooster-lms' ),
				'options' => array(
					array( __( 'Drag and drop', 'rooster-lms' ) ),
					array( __( 'Click on a picture', 'rooster-lms' ) ),
					array( __( 'Fill in the gaps', 'rooster-lms' ) ),
					array( __( 'Multiple choice', 'rooster-lms' ) ),
				),
			),
			array(
				'qtype' => 'essay',
				'text'  => __( 'An open answer. What would you add to this course?', 'rooster-lms' ),
			),
		);
	}

	private static function options(): array {
		$bathroom = array(
			array( __( 'Hand towel', 'rooster-lms' ), true ),
			array( __( 'Bath mat', 'rooster-lms' ), true ),
			array( __( 'Pillowcase', 'rooster-lms' ), false ),
		);
		return array(
			array(
				'qtype'       => 'single',
				'points'      => 1,
				'text'        => __( 'With an explanation. When is the minibar checked?', 'rooster-lms' ),
				'explanation' => __( 'The minibar is checked at every departure, so the bill is right before the guest leaves.', 'rooster-lms' ),
				'options'     => array(
					array( __( 'At every departure', 'rooster-lms' ), true ),
					array( __( 'Once a week', 'rooster-lms' ), false ),
				),
			),
			array(
				'qtype'       => 'multiple',
				'points'      => 2,
				'partial'     => false,
				'text'        => __( 'All or nothing. Which belong to a bathroom set? Points only when every choice is right.', 'rooster-lms' ),
				'explanation' => __( 'Without partial credit, one wrong or missing choice gives no points.', 'rooster-lms' ),
				'options'     => $bathroom,
			),
			array(
				'qtype'       => 'multiple',
				'points'      => 2,
				'partial'     => true,
				'text'        => __( 'Partial credit. Which belong to a bathroom set? Each right choice counts.', 'rooster-lms' ),
				'explanation' => __( 'With partial credit, each right choice earns its share of the points.', 'rooster-lms' ),
				'options'     => $bathroom,
			),
			array(
				'qtype'       => 'short',
				'points'      => 1,
				'fold'        => array(
					'accents'    => 'always',
					'homoglyphs' => true,
				),
				'text'        => __( 'Accents optional. What do we call the hotel\'s coffee bar?', 'rooster-lms' ),
				'answers'     => array( __( 'café', 'rooster-lms' ) ),
				'explanation' => __( 'The answer is accepted with or without its accent.', 'rooster-lms' ),
			),
			array(
				'qtype'       => 'gaps',
				'gapSelect'   => false,
				'interactive' => 'off',
				'points'      => 1,
				/* translators: the number in double square brackets marks the gap: keep it where the number goes. */
				'text'        => __( 'A number in a gap. A standard room has [[1]] bath towels.', 'rooster-lms' ),
				'gaps'        => array(
					array(
						'answers' => array(),
						'number'  => array(
							'value'     => 2,
							'tolerance' => 0,
						),
					),
				),
			),
			array(
				'qtype'    => 'truefalse',
				'points'   => 1,
				'required' => true,
				'text'     => __( 'Required: the quiz cannot be submitted without this answer. A lost key card is blocked at once.', 'rooster-lms' ),
				'options'  => self::true_false( true ),
			),
		);
	}

	private static function all_in_one(): array {
		return array_merge( self::choice(), self::words(), self::order(), self::pictures(), self::h5p_questions() );
	}

	public static function feedback(): array {
		return array(
			'kind'      => 'quiz',
			'title'     => __( 'Course feedback', 'rooster-lms' ),
			'survey'    => true,
			'questions' => array(
				array(
					'qtype'     => 'rating',
					'nps'       => true,
					'text'      => __( 'How likely are you to recommend this course to a colleague?', 'rooster-lms' ),
					'scale'     => array(
						'min' => 0,
						'max' => 10,
					),
					'lowLabel'  => __( 'Not at all likely', 'rooster-lms' ),
					'highLabel' => __( 'Extremely likely', 'rooster-lms' ),
				),
				array(
					'qtype'     => 'rating',
					'text'      => __( 'The questions were clear.', 'rooster-lms' ),
					'scale'     => array(
						'min' => 1,
						'max' => 5,
					),
					'lowLabel'  => __( 'Not at all', 'rooster-lms' ),
					'highLabel' => __( 'Completely', 'rooster-lms' ),
				),
				array(
					'qtype' => 'essay',
					'text'  => __( 'An open answer. What would you add to this course?', 'rooster-lms' ),
				),
			),
		);
	}

	public static function page(): array {
		return array(
			'title'    => __( 'Rooster LMS demo: every question type', 'rooster-lms' ),
			'intro'    => __( 'Try Rooster LMS here: every question type in one quiz, a case with one question at a time, and a survey. The whole demo course is linked below.', 'rooster-lms' ),
			'all'      => __( 'Every question type', 'rooster-lms' ),
			'all_text' => __( 'Every question type, plain and interactive, in one quiz on a page of its own.', 'rooster-lms' ),
			'all_open' => __( 'Open the quiz with every question type', 'rooster-lms' ),
			'case'     => __( 'One question at a time', 'rooster-lms' ),
			'survey'   => __( 'A survey', 'rooster-lms' ),
			'links'    => __( 'The demo course', 'rooster-lms' ),
		);
	}

	public static function contents(): array {
		$answer = static fn( string $text, bool $correct ): array => array(
			'text'    => '<div>' . esc_html( $text ) . '</div>',
			'correct' => $correct,
		);
		$base   = array(
			'lesson'      => array(
				'library' => 'H5P.DragText',
				'title'   => __( 'Practise: drag the words', 'rooster-lms' ),
				'params'  => array(
					'taskDescription' => '<p>' . esc_html__( 'Drag each word to the place where it belongs.', 'rooster-lms' ) . '</p>',
					/* translators: the words between asterisks are the answers: keep the asterisks around the translated words. */
					'textField'       => __( 'The guest sleeps on the *bed*. The towels hang in the *bathroom*. The kettle stands on the *desk*.', 'rooster-lms' ),
				),
			),
			'multichoice' => array(
				'library' => 'H5P.MultiChoice',
				'title'   => __( 'Room service tray', 'rooster-lms' ),
				'params'  => array(
					'question' => '<p>' . esc_html__( 'What goes on a room service tray?', 'rooster-lms' ) . '</p>',
					'answers'  => array(
						$answer( __( 'Napkin', 'rooster-lms' ), true ),
						$answer( __( 'Cutlery', 'rooster-lms' ), true ),
						$answer( __( 'Bath towel', 'rooster-lms' ), false ),
					),
				),
			),
			'truefalse'   => array(
				'library' => 'H5P.TrueFalse',
				'title'   => __( 'Late check-out', 'rooster-lms' ),
				'params'  => array(
					'question' => '<p>' . esc_html__( 'A late check-out must be agreed with the front desk.', 'rooster-lms' ) . '</p>',
					'correct'  => 'true',
				),
			),
			'blanks'      => array(
				'library' => 'H5P.Blanks',
				'title'   => __( 'Laundry', 'rooster-lms' ),
				'params'  => array(
					'text'      => '<p>' . esc_html__( 'Fill in the missing words.', 'rooster-lms' ) . '</p>',
					/* translators: the words between asterisks are the answers: keep the asterisks around the translated words. */
					'questions' => array( '<p>' . esc_html__( 'Towels are washed at *60* degrees and dried for *40* minutes.', 'rooster-lms' ) . '</p>' ),
				),
			),
			'dragtext'    => array(
				'library' => 'H5P.DragText',
				'title'   => __( 'Where things go', 'rooster-lms' ),
				'params'  => array(
					'taskDescription' => '<p>' . esc_html__( 'Drag the words into the right places.', 'rooster-lms' ) . '</p>',
					/* translators: the words between asterisks are the answers: keep the asterisks around the translated words. */
					'textField'       => __( 'The pillow goes on the *bed*. The robe hangs in the *wardrobe*.', 'rooster-lms' ),
				),
			),
			'markwords'   => array(
				'library' => 'H5P.MarkTheWords',
				'title'   => __( 'The minibar', 'rooster-lms' ),
				'params'  => array(
					'taskDescription' => '<p>' . esc_html__( 'Mark what you find in a minibar.', 'rooster-lms' ) . '</p>',
					/* translators: the words between asterisks are the answers: keep the asterisks around the translated words. */
					'textField'       => '<p>' . esc_html__( 'Water, *juice*, a pillow, *chocolate* and a lamp.', 'rooster-lms' ) . '</p>',
				),
			),
			'choiceset'   => array(
				'library' => 'H5P.SingleChoiceSet',
				'title'   => __( 'Quick questions', 'rooster-lms' ),
				'params'  => array(
					'choices' => array(
						array(
							'question' => '<p>' . esc_html__( 'Check-out time is usually', 'rooster-lms' ) . '</p>',
							'answers'  => array( '<p>' . esc_html__( 'Noon', 'rooster-lms' ) . '</p>', '<p>' . esc_html__( 'Midnight', 'rooster-lms' ) . '</p>' ),
						),
						array(
							'question' => '<p>' . esc_html__( 'A "Do not disturb" sign means', 'rooster-lms' ) . '</p>',
							'answers'  => array( '<p>' . esc_html__( 'Do not enter', 'rooster-lms' ) . '</p>', '<p>' . esc_html__( 'Clean the room now', 'rooster-lms' ) . '</p>' ),
						),
					),
				),
			),
			'paragraphs'  => array(
				'library' => 'H5P.SortParagraphs',
				'title'   => __( 'Making the bed', 'rooster-lms' ),
				'params'  => array(
					'taskDescription' => '<p>' . esc_html__( 'Put the steps of making a bed in order.', 'rooster-lms' ) . '</p>',
					'paragraphs'      => array(
						'<p>' . esc_html__( 'Put on the mattress protector', 'rooster-lms' ) . '</p>',
						'<p>' . esc_html__( 'Put on the fitted sheet', 'rooster-lms' ) . '</p>',
						'<p>' . esc_html__( 'Spread the duvet', 'rooster-lms' ) . '</p>',
						'<p>' . esc_html__( 'Place the pillows', 'rooster-lms' ) . '</p>',
					),
				),
			),
		);
		return array_merge( $base, DemoInteractive::contents() );
	}

	private static function true_false( bool $right ): array {
		return array(
			array( __( 'True', 'rooster-lms' ), $right ),
			array( __( 'False', 'rooster-lms' ), ! $right ),
		);
	}

	private static function groups(): array {
		return array(
			array( __( 'Sheets', 'rooster-lms' ), __( 'Linen', 'rooster-lms' ) ),
			array( __( 'Towels', 'rooster-lms' ), __( 'Linen', 'rooster-lms' ) ),
			array( __( 'Soap', 'rooster-lms' ), __( 'Supplies', 'rooster-lms' ) ),
			array( __( 'Shampoo', 'rooster-lms' ), __( 'Supplies', 'rooster-lms' ) ),
		);
	}

	private static function zone( string $label, string $shape, array $coords, bool $correct = false, string $name = '' ): array {
		return array(
			'label'   => $label,
			'shape'   => $shape,
			'coords'  => $coords,
			'correct' => $correct,
			'match'   => $name,
		);
	}
}
