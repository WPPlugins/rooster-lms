<?php

namespace RoosterLMS\Demo;

defined( 'ABSPATH' ) || exit;

final class DemoInteractive {

	public static function games(): array {
		return array(
			'title'   => __( 'Games that teach', 'rooster-lms' ),
			'lessons' => array_merge(
				array(
					array(
						'kind'    => 'text',
						'title'   => __( 'About games', 'rooster-lms' ),
						'content' => DemoContent::paragraph( __( 'Practice that feels like play: each game is scored, can be timed and repeated, and its result counts in the course like any lesson.', 'rooster-lms' ) ),
					),
				),
				self::lessons(
					array(
						'memory'          => __( 'Memory Game', 'rooster-lms' ),
						'crossword'       => __( 'Crossword', 'rooster-lms' ),
						'findwords'       => __( 'Find the Words', 'rooster-lms' ),
						'flashcards'      => __( 'Flashcards', 'rooster-lms' ),
						'dialogcards'     => __( 'Dialog Cards', 'rooster-lms' ),
						'imagepair'       => __( 'Image Pairing', 'rooster-lms' ),
						'imagesequencing' => __( 'Image Sequencing', 'rooster-lms' ),
						'arithmetic'      => __( 'Arithmetic Quiz', 'rooster-lms' ),
						'personality'     => __( 'Personality Quiz', 'rooster-lms' ),
					)
				)
			),
		);
	}

	public static function interactive_lessons(): array {
		return array(
			'title'   => __( 'Interactive lessons', 'rooster-lms' ),
			'lessons' => array_merge(
				array(
					array(
						'kind'    => 'text',
						'title'   => __( 'About interactive lessons', 'rooster-lms' ),
						'content' => DemoContent::paragraph( __( 'Whole lessons that learners explore, choose their way through and click into: a story with choices, a video that asks questions, slides, a book, a 360 tour, a timeline, a picture with hotspots and an accordion.', 'rooster-lms' ) ),
					),
				),
				self::lessons(
					array(
						'branching'    => __( 'Branching Scenario', 'rooster-lms' ),
						'video'        => __( 'Interactive Video', 'rooster-lms' ),
						'presentation' => __( 'Course Presentation', 'rooster-lms' ),
						'book'         => __( 'Interactive Book', 'rooster-lms' ),
						'tour'         => __( 'Virtual Tour (360)', 'rooster-lms' ),
						'timeline'     => __( 'Timeline', 'rooster-lms' ),
						'hotspots'     => __( 'Image Hotspots', 'rooster-lms' ),
						'accordion'    => __( 'Accordion', 'rooster-lms' ),
					)
				)
			),
		);
	}

	public static function questions(): array {
		return array(
			'dragdrop'          => __( 'H5P Drag and Drop.', 'rooster-lms' ),
			'findhotspot'       => __( 'H5P Find the Hotspot.', 'rooster-lms' ),
			'findhotspots'      => __( 'H5P Find Multiple Hotspots.', 'rooster-lms' ),
			'imagechoice'       => __( 'H5P Image Choice.', 'rooster-lms' ),
			'q_imagesequencing' => __( 'H5P Image Sequencing.', 'rooster-lms' ),
			'q_imagepair'       => __( 'H5P Image Pairing.', 'rooster-lms' ),
			'summary'           => __( 'H5P Summary.', 'rooster-lms' ),
			'dictation'         => __( 'H5P Dictation.', 'rooster-lms' ),
			'essay'             => __( 'H5P Essay.', 'rooster-lms' ),
			'q_arithmetic'      => __( 'H5P Arithmetic Quiz.', 'rooster-lms' ),
		);
	}

	public static function media( string $file ): array {
		return array( 'demo_media' => $file );
	}

	public static function contents(): array {
		return array_merge( self::game_contents(), self::lesson_contents(), self::question_contents() );
	}

	private static function lessons( array $titles ): array {
		$out = array();
		foreach ( $titles as $key => $title ) {
			$out[] = array(
				'kind'  => 'h5p',
				'title' => $title,
				'h5p'   => $key,
			);
		}
		return $out;
	}

	private static function text( string $html, string $library = 'H5P.AdvancedText' ): array {
		return array(
			'library' => $library,
			'params'  => array( 'text' => $html ),
		);
	}

	private static function image( string $file, string $alt ): array {
		return array(
			'library' => 'H5P.Image',
			'params'  => array(
				'file' => self::media( $file ),
				'alt'  => $alt,
			),
		);
	}

	private static function multichoice( string $question, array $answers ): array {
		$rows = array();
		foreach ( $answers as $answer ) {
			$rows[] = array(
				'text'    => '<div>' . esc_html( $answer[0] ) . '</div>',
				'correct' => $answer[1],
			);
		}
		return array(
			'library' => 'H5P.MultiChoice',
			'params'  => array(
				'question' => '<p>' . esc_html( $question ) . '</p>',
				'answers'  => $rows,
			),
		);
	}

	private static function truefalse( string $question, bool $right ): array {
		return array(
			'library' => 'H5P.TrueFalse',
			'params'  => array(
				'question' => '<p>' . esc_html( $question ) . '</p>',
				'correct'  => $right ? 'true' : 'false',
			),
		);
	}

	private static function pairs(): array {
		return array(
			array( 'card-bed.png', __( 'A bed', 'rooster-lms' ), 'card-pillow.png', __( 'A pillow', 'rooster-lms' ) ),
			array( 'card-cup.png', __( 'A cup of coffee', 'rooster-lms' ), 'card-kettle.png', __( 'A kettle', 'rooster-lms' ) ),
			array( 'card-key.png', __( 'A key', 'rooster-lms' ), 'card-door.png', __( 'A door', 'rooster-lms' ) ),
			array( 'card-towel.png', __( 'Towels', 'rooster-lms' ), 'card-shower.png', __( 'A shower', 'rooster-lms' ) ),
		);
	}

	private static function imagepair_params(): array {
		$cards = array();
		foreach ( self::pairs() as $pair ) {
			$cards[] = array(
				'image'    => self::media( $pair[0] ),
				'imageAlt' => $pair[1],
				'match'    => self::media( $pair[2] ),
				'matchAlt' => $pair[3],
			);
		}
		return array(
			'taskDescription' => __( 'Drag each picture to the one it goes with.', 'rooster-lms' ),
			'cards'           => $cards,
		);
	}

	private static function imagesequencing_params(): array {
		$steps  = array(
			__( 'The bare mattress', 'rooster-lms' ),
			__( 'The fitted sheet on', 'rooster-lms' ),
			__( 'The duvet spread', 'rooster-lms' ),
			__( 'The pillows in place', 'rooster-lms' ),
		);
		$images = array();
		foreach ( $steps as $i => $description ) {
			$images[] = array(
				'image'            => self::media( 'bed-step-' . ( $i + 1 ) . '.png' ),
				'imageDescription' => $description,
			);
		}
		return array(
			'taskDescription'    => __( 'Put the pictures of making a bed in order.', 'rooster-lms' ),
			'altTaskDescription' => __( 'Put the steps of making a bed in order.', 'rooster-lms' ),
			'sequenceImages'     => $images,
		);
	}

	private static function arithmetic_params(): array {
		return array(
			'intro'          => __( 'How fast can you add? Ten sums against the clock.', 'rooster-lms' ),
			'quizType'       => 'arithmetic',
			'arithmeticType' => 'addition',
			'maxQuestions'   => 10,
		);
	}

	private static function game_contents(): array {
		$memory = array();
		foreach ( self::pairs() as $pair ) {
			$memory[] = array(
				'image'    => self::media( $pair[0] ),
				'imageAlt' => $pair[1],
				'match'    => self::media( $pair[2] ),
				'matchAlt' => $pair[3],
			);
		}
		$front   = _x( 'Front desk', 'a hotel role', 'rooster-lms' );
		$house   = _x( 'Housekeeping', 'a hotel role', 'rooster-lms' );
		$kitchen = _x( 'Kitchen', 'a hotel role', 'rooster-lms' );
		$answers = static fn( string $a, string $b, string $c ): array => array(
			array(
				'text'        => $a,
				'personality' => $front,
			),
			array(
				'text'        => $b,
				'personality' => $house,
			),
			array(
				'text'        => $c,
				'personality' => $kitchen,
			),
		);
		return array(
			'memory'          => array(
				'library' => 'H5P.MemoryGame',
				'title'   => __( 'Pairs that belong together', 'rooster-lms' ),
				'params'  => array( 'cards' => $memory ),
			),
			'crossword'       => array(
				'library' => 'H5P.Crossword',
				'title'   => __( 'Hotel words', 'rooster-lms' ),
				'params'  => array(
					'taskDescription' => '<p>' . esc_html__( 'Fill in the crossword with words from a hotel room.', 'rooster-lms' ) . '</p>',
					'words'           => array(
						array(
							'clue'   => __( 'You sleep under it', 'rooster-lms' ),
							/* translators: a crossword answer: one word, letters only (Greek: capitals without accents). */
							'answer' => __( 'BLANKET', 'rooster-lms' ),
						),
						array(
							'clue'   => __( 'It boils water for tea', 'rooster-lms' ),
							/* translators: a crossword answer: one word, letters only (Greek: capitals without accents). */
							'answer' => __( 'KETTLE', 'rooster-lms' ),
						),
						array(
							'clue'   => __( 'You dry yourself with it', 'rooster-lms' ),
							/* translators: a crossword answer: one word, letters only (Greek: capitals without accents). */
							'answer' => __( 'TOWEL', 'rooster-lms' ),
						),
						array(
							'clue'   => __( 'Your head rests on it', 'rooster-lms' ),
							/* translators: a crossword answer: one word, letters only (Greek: capitals without accents). */
							'answer' => __( 'PILLOW', 'rooster-lms' ),
						),
						array(
							'clue'   => __( 'It lights the desk', 'rooster-lms' ),
							/* translators: a crossword answer: one word, letters only (Greek: capitals without accents). */
							'answer' => __( 'LAMP', 'rooster-lms' ),
						),
						array(
							'clue'   => __( 'Guests wait in it', 'rooster-lms' ),
							/* translators: a crossword answer: one word, letters only (Greek: capitals without accents). */
							'answer' => __( 'LOBBY', 'rooster-lms' ),
						),
					),
				),
			),
			'findwords'       => array(
				'library' => 'H5P.FindTheWords',
				'title'   => __( 'Things in the room', 'rooster-lms' ),
				'params'  => array(
					'taskDescription' => __( 'Find the things you see in a hotel room.', 'rooster-lms' ),
					/* translators: words separated by commas, no spaces (Greek: capitals without accents). */
					'wordList'        => __( 'BED,LAMP,TOWEL,PILLOW,KEY,DESK', 'rooster-lms' ),
				),
			),
			'flashcards'      => array(
				'library' => 'H5P.Flashcards',
				'title'   => __( 'What is it?', 'rooster-lms' ),
				'params'  => array(
					'description' => __( 'Type the word for each picture.', 'rooster-lms' ),
					'cards'       => array(
						array(
							'text'         => __( 'What is this?', 'rooster-lms' ),
							'answer'       => __( 'key', 'rooster-lms' ),
							'image'        => self::media( 'card-key.png' ),
							'imageAltText' => __( 'The picture to name', 'rooster-lms' ),
						),
						array(
							'text'         => __( 'What is this?', 'rooster-lms' ),
							'answer'       => __( 'kettle', 'rooster-lms' ),
							'image'        => self::media( 'card-kettle.png' ),
							'imageAltText' => __( 'The picture to name', 'rooster-lms' ),
						),
						array(
							'text'         => __( 'What is this?', 'rooster-lms' ),
							'answer'       => __( 'door', 'rooster-lms' ),
							'image'        => self::media( 'card-door.png' ),
							'imageAltText' => __( 'The picture to name', 'rooster-lms' ),
						),
					),
				),
			),
			'dialogcards'     => array(
				'library' => 'H5P.Dialogcards',
				'title'   => __( 'Guest requests', 'rooster-lms' ),
				'params'  => array(
					'title'       => '<p>' . esc_html__( 'Guest requests', 'rooster-lms' ) . '</p>',
					'description' => '<p>' . esc_html__( 'Read the request, think of your answer, then turn the card.', 'rooster-lms' ) . '</p>',
					'dialogs'     => array(
						array(
							'text'   => '<p>' . esc_html__( 'May I have a late check-out?', 'rooster-lms' ) . '</p>',
							'answer' => '<p>' . esc_html__( 'Let me check with the front desk and call you back.', 'rooster-lms' ) . '</p>',
						),
						array(
							'text'   => '<p>' . esc_html__( 'The air conditioning is too loud.', 'rooster-lms' ) . '</p>',
							'answer' => '<p>' . esc_html__( 'I am sorry. I will send maintenance right away.', 'rooster-lms' ) . '</p>',
						),
						array(
							'text'   => '<p>' . esc_html__( 'Where can I have breakfast?', 'rooster-lms' ) . '</p>',
							'answer' => '<p>' . esc_html__( 'In the restaurant on the ground floor, from seven to ten.', 'rooster-lms' ) . '</p>',
						),
					),
				),
			),
			'imagepair'       => array(
				'library' => 'H5P.ImagePair',
				'title'   => __( 'What goes together', 'rooster-lms' ),
				'params'  => self::imagepair_params(),
			),
			'imagesequencing' => array(
				'library' => 'H5P.ImageSequencing',
				'title'   => __( 'Making the bed in pictures', 'rooster-lms' ),
				'params'  => self::imagesequencing_params(),
			),
			'arithmetic'      => array(
				'library' => 'H5P.ArithmeticQuiz',
				'title'   => __( 'Quick sums', 'rooster-lms' ),
				'params'  => self::arithmetic_params(),
			),
			'personality'     => array(
				'library' => 'H5P.PersonalityQuiz',
				'title'   => __( 'Which hotel role suits you?', 'rooster-lms' ),
				'params'  => array(
					'titleScreen'   => array( 'title' => array( 'text' => __( 'Which hotel role suits you?', 'rooster-lms' ) ) ),
					'personalities' => array(
						array(
							'name'        => $front,
							'description' => __( 'You like people and you stay calm when it is busy.', 'rooster-lms' ),
						),
						array(
							'name'        => $house,
							'description' => __( 'You see every detail and you like a job done well.', 'rooster-lms' ),
						),
						array(
							'name'        => $kitchen,
							'description' => __( 'You like to create and you work well under pressure.', 'rooster-lms' ),
						),
					),
					'questions'     => array(
						array(
							'text'    => __( 'A guest asks you for help. You…', 'rooster-lms' ),
							'answers' => $answers( __( 'answer with a smile', 'rooster-lms' ), __( 'make sure the room is perfect', 'rooster-lms' ), __( 'offer something to eat', 'rooster-lms' ) ),
						),
						array(
							'text'    => __( 'Your favourite part of the day is…', 'rooster-lms' ),
							'answers' => $answers( __( 'the morning check-outs', 'rooster-lms' ), __( 'the quiet hours after them', 'rooster-lms' ), __( 'the dinner service', 'rooster-lms' ) ),
						),
						array(
							'text'    => __( 'Your colleagues say you are…', 'rooster-lms' ),
							'answers' => $answers( __( 'friendly', 'rooster-lms' ), __( 'careful', 'rooster-lms' ), __( 'creative', 'rooster-lms' ) ),
						),
					),
				),
			),
		);
	}

	private static function lesson_contents(): array {
		$text = static fn( string $plain ): string => '<p>' . esc_html( $plain ) . '</p>';
		return array(
			'branching'    => array(
				'library' => 'H5P.BranchingScenario',
				'title'   => __( 'A guest complains', 'rooster-lms' ),
				'params'  => array(
					'branchingScenario' => array(
						'title'       => __( 'A guest complains', 'rooster-lms' ),
						'startScreen' => array(
							'startScreenTitle'    => $text( __( 'A guest complains', 'rooster-lms' ) ),
							'startScreenSubtitle' => $text( __( 'Choose what you do. Each choice leads somewhere else.', 'rooster-lms' ) ),
						),
						'endScreens'  => array(
							array(
								'endScreenTitle'    => $text( __( 'The end', 'rooster-lms' ) ),
								'endScreenSubtitle' => $text( __( 'Try the other way too.', 'rooster-lms' ) ),
								'contentId'         => -1,
							),
						),
						'content'     => array(
							array(
								'type'             => self::text( $text( __( 'It is eleven at night. A guest calls the front desk: the room next door is very noisy.', 'rooster-lms' ) ) ),
								'showContentTitle' => false,
								'nextContentId'    => 1,
							),
							array(
								'type'             => array(
									'library' => 'H5P.BranchingQuestion',
									'params'  => array(
										'branchingQuestion' => array(
											'question'     => $text( __( 'What do you do?', 'rooster-lms' ) ),
											'alternatives' => array(
												array(
													'text' => __( 'Call the noisy room politely', 'rooster-lms' ),
													'nextContentId' => 2,
												),
												array(
													'text' => __( 'Tell the guest to wait until the morning', 'rooster-lms' ),
													'nextContentId' => 3,
												),
											),
										),
									),
								),
								'showContentTitle' => false,
							),
							array(
								'type'             => self::text( $text( __( 'The neighbours turn the music down, and the guest thanks you in the morning.', 'rooster-lms' ) ) ),
								'showContentTitle' => false,
								'nextContentId'    => -1,
								'feedback'         => array(
									'title'          => $text( __( 'Well handled', 'rooster-lms' ) ),
									'endScreenScore' => 1,
								),
							),
							array(
								'type'             => self::text( $text( __( 'The guest checks out early and writes a bad review.', 'rooster-lms' ) ) ),
								'showContentTitle' => false,
								'nextContentId'    => -1,
								'feedback'         => array(
									'title'          => $text( __( 'Not this time', 'rooster-lms' ) ),
									'endScreenScore' => 0,
								),
							),
						),
					),
				),
			),
			'video'        => array(
				'library' => 'H5P.InteractiveVideo',
				'title'   => __( 'Making the bed', 'rooster-lms' ),
				'params'  => array(
					'interactiveVideo' => array(
						'video'   => array(
							'files'              => array( self::media( 'making-the-bed.mp4' ) ),
							'startScreenOptions' => array(
								'title'  => __( 'Making the bed', 'rooster-lms' ),
								'poster' => self::media( 'making-the-bed-poster.jpg' ),
							),
						),
						'assets'  => array(
							'interactions' => array(
								array(
									'duration'     => array(
										'from' => 2,
										'to'   => 5,
									),
									'pause'        => false,
									'x'            => 2,
									'y'            => 4,
									'width'        => 14,
									'height'       => 5,
									'libraryTitle' => 'Text',
									'displayType'  => 'poster',
									'action'       => self::text( $text( __( 'First the fitted sheet: smooth, no wrinkles.', 'rooster-lms' ) ), 'H5P.Text' ),
								),
								array(
									'duration'     => array(
										'from' => 8,
										'to'   => 8,
									),
									'pause'        => true,
									'x'            => 20,
									'y'            => 10,
									'width'        => 24,
									'height'       => 14,
									'libraryTitle' => 'Multiple Choice',
									'displayType'  => 'poster',
									'action'       => self::multichoice(
										__( 'What comes after the duvet?', 'rooster-lms' ),
										array(
											array( __( 'The pillows', 'rooster-lms' ), true ),
											array( __( 'The mattress protector', 'rooster-lms' ), false ),
										)
									),
								),
								array(
									'duration'     => array(
										'from' => 14,
										'to'   => 14,
									),
									'pause'        => true,
									'x'            => 20,
									'y'            => 10,
									'width'        => 24,
									'height'       => 12,
									'libraryTitle' => 'True/False Question',
									'displayType'  => 'poster',
									'action'       => self::truefalse( __( 'Fresh towels are part of a made-up room.', 'rooster-lms' ), true ),
								),
							),
							'bookmarks'    => array(
								array(
									'time'  => 2,
									'label' => __( 'The sheet', 'rooster-lms' ),
								),
								array(
									'time'  => 5.5,
									'label' => __( 'The duvet', 'rooster-lms' ),
								),
								array(
									'time'  => 9,
									'label' => __( 'The pillows', 'rooster-lms' ),
								),
							),
						),
						'summary' => array(
							'task'      => array(
								'library' => 'H5P.Summary',
								'params'  => array(
									'intro'     => $text( __( 'Choose the right statement.', 'rooster-lms' ) ),
									'summaries' => array(
										array(
											'summary' => array(
												$text( __( 'A bed is made from the mattress up.', 'rooster-lms' ) ),
												$text( __( 'A bed is made from the pillows down.', 'rooster-lms' ) ),
											),
										),
									),
								),
							),
							'displayAt' => 3,
						),
					),
				),
			),
			'presentation' => array(
				'library' => 'H5P.CoursePresentation',
				'title'   => __( 'The perfect room', 'rooster-lms' ),
				'params'  => array(
					'presentation' => array(
						'slides' => array(
							array(
								'elements' => array(
									array(
										'x'      => 4,
										'y'      => 4,
										'width'  => 92,
										'height' => 16,
										'action' => self::text( '<h2>' . esc_html__( 'The perfect room', 'rooster-lms' ) . '</h2>' ),
									),
									array(
										'x'      => 4,
										'y'      => 26,
										'width'  => 46,
										'height' => 64,
										'action' => self::image( 'room-ready.png', __( 'A room ready for the guest', 'rooster-lms' ) ),
									),
									array(
										'x'      => 54,
										'y'      => 26,
										'width'  => 42,
										'height' => 64,
										'action' => self::text( $text( __( 'The bed made, fresh towels, a clean window and nothing left behind.', 'rooster-lms' ) ) ),
									),
								),
							),
							array(
								'elements' => array(
									array(
										'x'      => 4,
										'y'      => 4,
										'width'  => 92,
										'height' => 88,
										'action' => self::multichoice(
											__( 'What does a made-up room need?', 'rooster-lms' ),
											array(
												array( __( 'Fresh towels', 'rooster-lms' ), true ),
												array( __( 'A made bed', 'rooster-lms' ), true ),
												array( __( "The last guest's newspaper", 'rooster-lms' ), false ),
											)
										),
									),
								),
							),
							array(
								'elements' => array(
									array(
										'x'      => 4,
										'y'      => 4,
										'width'  => 92,
										'height' => 88,
										'action' => array(
											'library' => 'H5P.DragText',
											'params'  => array(
												'taskDescription' => $text( __( 'Drag the words into the right places.', 'rooster-lms' ) ),
												/* translators: the words between asterisks are the answers: keep the asterisks around the translated words. */
												'textField'       => __( 'The towels go in the *bathroom*. The kettle goes on the *desk*.', 'rooster-lms' ),
											),
										),
									),
								),
							),
						),
					),
				),
			),
			'book'         => array(
				'library' => 'H5P.InteractiveBook',
				'title'   => __( 'A housekeeping handbook', 'rooster-lms' ),
				'params'  => array(
					'chapters' => array(
						self::chapter(
							__( 'Before you start', 'rooster-lms' ),
							array(
								self::text( '<h2>' . esc_html__( 'Before you start', 'rooster-lms' ) . '</h2>' . $text( __( 'Knock, say "Housekeeping", wait, and knock again before you open the door.', 'rooster-lms' ) ) ),
								self::image( 'room-unmade.png', __( 'A room before cleaning', 'rooster-lms' ) ),
							)
						),
						self::chapter(
							__( 'The bed', 'rooster-lms' ),
							array(
								self::text( '<h2>' . esc_html__( 'The bed', 'rooster-lms' ) . '</h2>' . $text( __( 'Strip the bed, then make it from the mattress up: protector, fitted sheet, duvet, pillows.', 'rooster-lms' ) ) ),
								self::multichoice(
									__( 'What goes on first?', 'rooster-lms' ),
									array(
										array( __( 'The mattress protector', 'rooster-lms' ), true ),
										array( __( 'The pillows', 'rooster-lms' ), false ),
									)
								),
							)
						),
						self::chapter(
							__( 'The bathroom', 'rooster-lms' ),
							array(
								self::text( '<h2>' . esc_html__( 'The bathroom', 'rooster-lms' ) . '</h2>' . $text( __( 'Clean from the top down and from the cleanest place to the least clean one.', 'rooster-lms' ) ) ),
								self::truefalse( __( 'The toilet is cleaned before the sink.', 'rooster-lms' ), false ),
							)
						),
					),
				),
			),
			'tour'         => array(
				'library' => 'H5P.ThreeImage',
				'title'   => __( 'The room and its bathroom', 'rooster-lms' ),
				'params'  => array(
					'threeImage' => array(
						'scenes'       => array(
							array(
								'sceneType'           => '360',
								'sceneId'             => 0,
								'scenename'           => __( 'The room', 'rooster-lms' ),
								'scenesrc'            => self::media( 'room-360.jpg' ),
								'cameraStartPosition' => '-2.29,-0.1',
								'interactions'        => array(
									array(
										'labelText'      => __( 'The bed', 'rooster-lms' ),
										'action'         => self::text( $text( __( 'Pillows at the head, the duvet smooth, the corners tucked in.', 'rooster-lms' ) ) ),
										'interactionpos' => '-2.29,-0.21',
									),
									array(
										'labelText'      => __( 'The desk', 'rooster-lms' ),
										'action'         => self::text( $text( __( 'Dust the desk and the lamp; leave the guest information folder open.', 'rooster-lms' ) ) ),
										'interactionpos' => '-0.8,-0.06',
									),
									array(
										'labelText'      => __( 'To the bathroom', 'rooster-lms' ),
										'action'         => array(
											'library' => 'H5P.GoToScene',
											'params'  => array( 'nextSceneId' => 1 ),
										),
										'interactionpos' => '0.75,0.05',
									),
								),
							),
							array(
								'sceneType'           => '360',
								'sceneId'             => 1,
								'scenename'           => __( 'The bathroom', 'rooster-lms' ),
								'scenesrc'            => self::media( 'bathroom-360.jpg' ),
								'cameraStartPosition' => '0.7,0',
								'interactions'        => array(
									array(
										'labelText'      => __( 'The towels', 'rooster-lms' ),
										'action'         => self::text( $text( __( 'Fresh towels on the rail: large, medium and small.', 'rooster-lms' ) ) ),
										'interactionpos' => '0.91,0.07',
									),
									array(
										'labelText'      => __( 'Back to the room', 'rooster-lms' ),
										'action'         => array(
											'library' => 'H5P.GoToScene',
											'params'  => array( 'nextSceneId' => 0 ),
										),
										'interactionpos' => '0.52,0',
									),
								),
							),
						),
						'startSceneId' => 0,
					),
				),
			),
			'timeline'     => array(
				'library' => 'H5P.Timeline',
				'title'   => __( 'The story of a hotel', 'rooster-lms' ),
				'params'  => array(
					'timeline' => array(
						'headline' => __( 'The story of a hotel', 'rooster-lms' ),
						'text'     => $text( __( 'A hundred years in four steps.', 'rooster-lms' ) ),
						'date'     => array(
							array(
								'startDate' => '1926',
								'headline'  => __( 'The hotel opens', 'rooster-lms' ),
								'text'      => $text( __( 'Twelve rooms and a restaurant by the sea.', 'rooster-lms' ) ),
							),
							array(
								'startDate' => '1965',
								'headline'  => __( 'A new wing', 'rooster-lms' ),
								'text'      => $text( __( 'Sixty more rooms and the first swimming pool.', 'rooster-lms' ) ),
							),
							array(
								'startDate' => '2001',
								'headline'  => __( 'The spa', 'rooster-lms' ),
								'text'      => $text( __( 'A spa and a new kitchen.', 'rooster-lms' ) ),
							),
							array(
								'startDate' => '2026',
								'headline'  => __( 'Online training', 'rooster-lms' ),
								'text'      => $text( __( 'Every member of staff learns online, at their own pace.', 'rooster-lms' ) ),
							),
						),
					),
				),
			),
			'hotspots'     => array(
				'library' => 'H5P.ImageHotspots',
				'title'   => __( 'The room plan', 'rooster-lms' ),
				'params'  => array(
					'image'                  => self::media( 'hotel-room.png' ),
					'backgroundImageAltText' => __( 'The plan of a hotel room', 'rooster-lms' ),
					'hotspots'               => array(
						self::hotspot( 23, 35, __( 'The bed', 'rooster-lms' ), __( 'Change the bed linen after each guest, and every third day of a long stay.', 'rooster-lms' ) ),
						self::hotspot( 69, 14, __( 'The desk', 'rooster-lms' ), __( 'Dust it, check the lamp, and leave the guest information folder.', 'rooster-lms' ) ),
						self::hotspot( 78, 70, __( 'The bathroom', 'rooster-lms' ), __( 'Clean it from the top down; fresh towels on the rail.', 'rooster-lms' ) ),
						self::hotspot( 18, 82, __( 'The wardrobe', 'rooster-lms' ), __( 'Check for things guests leave behind, and count the hangers.', 'rooster-lms' ) ),
					),
				),
			),
			'accordion'    => array(
				'library' => 'H5P.Accordion',
				'title'   => __( 'Questions guests ask', 'rooster-lms' ),
				'params'  => array(
					'panels' => array(
						array(
							'title'   => __( 'When is breakfast?', 'rooster-lms' ),
							'content' => self::text( $text( __( 'From seven to ten in the restaurant on the ground floor.', 'rooster-lms' ) ) ),
						),
						array(
							'title'   => __( 'Can I leave my luggage after check-out?', 'rooster-lms' ),
							'content' => self::text( $text( __( 'Yes: the front desk keeps it in the luggage room.', 'rooster-lms' ) ) ),
						),
						array(
							'title'   => __( 'How do I connect to the Wi-Fi?', 'rooster-lms' ),
							'content' => self::text( $text( __( 'The network and its password are on the card in the guest information folder.', 'rooster-lms' ) ) ),
						),
					),
				),
			),
		);
	}

	private static function question_contents(): array {
		$text = static fn( string $plain ): string => '<p>' . esc_html( $plain ) . '</p>';
		$zone    = static fn( string $label, float $x, float $y, float $w, float $h, int $correct ): array => array(
			'label'           => '<div>' . esc_html( $label ) . '</div>',
			'showLabel'       => true,
			'x'               => $x,
			'y'               => $y,
			'width'           => $w,
			'height'          => $h,
			'correctElements' => array( (string) $correct ),
			'autoAlign'       => true,
		);
		$element = static fn( string $label, float $y ): array => array(
			'type'      => self::text( '<p>' . esc_html( $label ) . '</p>' ),
			'x'         => 33,
			'y'         => $y,
			'width'     => 6,
			'height'    => 1.6,
			'dropZones' => array( '0', '1', '2' ),
		);
		$area    = static fn( bool $correct, string $feedback, float $x, float $y, float $w, float $h ): array => array(
			'userSettings'     => array(
				'correct'      => $correct,
				'feedbackText' => $feedback,
			),
			'computedSettings' => array(
				'x'      => $x,
				'y'      => $y,
				'width'  => $w,
				'height' => $h,
				'figure' => 'rectangle',
			),
		);
		$room    = static fn( string $file, string $alt, bool $correct ): array => array(
			'media'   => self::image( $file, $alt ),
			'correct' => $correct,
		);
		return array(
			'dragdrop'          => array(
				'library' => 'H5P.DragQuestion',
				'title'   => __( 'Where things go', 'rooster-lms' ),
				'params'  => array(
					'question' => array(
						'settings' => array(
							'background' => self::media( 'hotel-room.png' ),
							'size'       => array(
								'width'  => 620,
								'height' => 388,
							),
						),
						'task'     => array(
							'elements'  => array(
								$element( __( 'Pillow', 'rooster-lms' ), 64 ),
								$element( __( 'Bath towel', 'rooster-lms' ), 73 ),
								$element( __( 'Lamp', 'rooster-lms' ), 82 ),
							),
							'dropZones' => array(
								$zone( __( 'Bed', 'rooster-lms' ), 6.25, 10.3, 12.9, 11.9, 0 ),
								$zone( __( 'Bathroom', 'rooster-lms' ), 62.2, 46.3, 13, 11.5, 1 ),
								$zone( __( 'Desk', 'rooster-lms' ), 55.9, 6, 10.1, 3.9, 2 ),
							),
						),
					),
				),
			),
			'findhotspot'       => array(
				'library' => 'H5P.ImageHotspotQuestion',
				'title'   => __( 'Where is the bathtub?', 'rooster-lms' ),
				'params'  => array(
					'imageHotspotQuestion' => array(
						'backgroundImageSettings' => self::media( 'hotel-room.png' ),
						'hotspotSettings'         => array(
							'taskDescription'      => __( 'Click where the guest takes a bath.', 'rooster-lms' ),
							'hotspot'              => array(
								$area( true, __( 'Yes, the bathtub.', 'rooster-lms' ), 64.1, 50, 29.9, 16 ),
								$area( false, __( 'That is the bed.', 'rooster-lms' ), 6.2, 10.3, 33.4, 49.4 ),
								$area( false, __( 'That is the wardrobe.', 'rooster-lms' ), 5.9, 72, 24.2, 20 ),
							),
							'noneSelectedFeedback' => __( 'Look in the bathroom.', 'rooster-lms' ),
						),
					),
				),
			),
			'findhotspots'      => array(
				'library' => 'H5P.ImageMultipleHotspotQuestion',
				'title'   => __( 'Places to sit', 'rooster-lms' ),
				'params'  => array(
					'imageMultipleHotspotQuestion' => array(
						'backgroundImageSettings' => array( 'backgroundImage' => self::media( 'hotel-room.png' ) ),
						'hotspotSettings'         => array(
							'taskDescription'         => __( 'Find the two places where a guest can sit.', 'rooster-lms' ),
							'hotspotName'             => __( 'places to sit', 'rooster-lms' ),
							'numberHotspots'          => 2,
							'hotspot'                 => array(
								$area( true, __( 'The armchair.', 'rooster-lms' ), 40.1, 30, 15.9, 30 ),
								$area( true, __( 'The desk chair.', 'rooster-lms' ), 62.9, 24, 8.1, 10 ),
								$area( false, __( 'That is the wardrobe.', 'rooster-lms' ), 5.9, 72, 24.2, 20 ),
							),
							'noneSelectedFeedback'    => __( 'Look near the desk.', 'rooster-lms' ),
							'alreadySelectedFeedback' => __( 'You found that one already.', 'rooster-lms' ),
						),
					),
				),
			),
			'imagechoice'       => array(
				'library' => 'H5P.MultiMediaChoice',
				'title'   => __( 'Which room is ready?', 'rooster-lms' ),
				'params'  => array(
					'question' => $text( __( 'Which room is ready for the next guest?', 'rooster-lms' ) ),
					'options'  => array(
						$room( 'room-ready.png', __( 'A room with the bed made and the towels on the bed', 'rooster-lms' ), true ),
						$room( 'room-unmade.png', __( 'A room with an unmade bed', 'rooster-lms' ), false ),
						$room( 'room-towels.png', __( 'A room with towels on the floor', 'rooster-lms' ), false ),
					),
				),
			),
			'q_imagesequencing' => array(
				'library' => 'H5P.ImageSequencing',
				'title'   => __( 'Making the bed in pictures', 'rooster-lms' ),
				'params'  => self::imagesequencing_params(),
			),
			'q_imagepair'       => array(
				'library' => 'H5P.ImagePair',
				'title'   => __( 'What goes together', 'rooster-lms' ),
				'params'  => self::imagepair_params(),
			),
			'summary'           => array(
				'library' => 'H5P.Summary',
				'title'   => __( 'The right statements', 'rooster-lms' ),
				'params'  => array(
					'intro'     => $text( __( 'Choose the right statement each time.', 'rooster-lms' ) ),
					'summaries' => array(
						array(
							'summary' => array(
								$text( __( 'Towels are changed when the guest asks for it.', 'rooster-lms' ) ),
								$text( __( 'Towels are never changed during a stay.', 'rooster-lms' ) ),
							),
						),
						array(
							'summary' => array(
								$text( __( 'Lost property is kept and recorded.', 'rooster-lms' ) ),
								$text( __( 'Lost property is thrown away.', 'rooster-lms' ) ),
								$text( __( 'Lost property is given to the next guest.', 'rooster-lms' ) ),
							),
						),
					),
				),
			),
			'dictation'         => array(
				'library' => 'H5P.Dictation',
				'title'   => __( 'Listen and write', 'rooster-lms' ),
				'params'  => array(
					'taskDescription' => $text( __( 'Listen to each sentence and write it down. The recordings are in English.', 'rooster-lms' ) ),
					'sentences'       => array(
						array(
							'sample' => array( self::media( 'dictation-1.mp3' ) ),
							'text'   => 'Please make up room twelve.',
						),
						array(
							'sample' => array( self::media( 'dictation-2.mp3' ) ),
							'text'   => 'The guest needs two more towels.',
						),
					),
				),
			),
			'essay'             => array(
				'library' => 'H5P.Essay',
				'title'   => __( 'Welcome a guest', 'rooster-lms' ),
				'params'  => array(
					'taskDescription' => $text( __( 'Write two or three sentences to welcome a guest at the front desk.', 'rooster-lms' ) ),
					'placeholderText' => __( 'Good evening…', 'rooster-lms' ),
					'solution'        => array(
						'sample' => $text( __( 'Good evening and welcome. Your room is on the second floor, and breakfast is served from seven.', 'rooster-lms' ) ),
					),
					'keywords'        => array(
						self::keyword( __( 'welcome', 'rooster-lms' ), __( 'You welcomed the guest.', 'rooster-lms' ), __( 'Say "welcome".', 'rooster-lms' ) ),
						self::keyword( __( 'room', 'rooster-lms' ), __( 'You told the guest about the room.', 'rooster-lms' ), __( 'Tell the guest about the room.', 'rooster-lms' ) ),
						self::keyword( __( 'breakfast', 'rooster-lms' ), __( 'You mentioned breakfast.', 'rooster-lms' ), __( 'Mention breakfast.', 'rooster-lms' ) ),
					),
					'behaviour'       => array( 'minimumLength' => 20 ),
				),
			),
			'q_arithmetic'      => array(
				'library' => 'H5P.ArithmeticQuiz',
				'title'   => __( 'Quick sums', 'rooster-lms' ),
				'params'  => self::arithmetic_params(),
			),
		);
	}

	private static function chapter( string $title, array $contents ): array {
		$rows = array();
		foreach ( $contents as $content ) {
			$rows[] = array( 'content' => $content );
		}
		return array(
			'library'  => 'H5P.Column',
			'params'   => array( 'content' => $rows ),
			'metadata' => array( 'title' => $title ),
		);
	}

	private static function hotspot( float $x, float $y, string $header, string $body ): array {
		return array(
			'position' => array(
				'x'                 => $x,
				'y'                 => $y,
				'legacyPositioning' => false,
			),
			'header'   => $header,
			'content'  => array( self::text( '<p>' . esc_html( $body ) . '</p>', 'H5P.Text' ) ),
		);
	}

	private static function keyword( string $keyword, string $included, string $missed ): array {
		return array(
			'keyword' => $keyword,
			'options' => array(
				'points'           => 1,
				'occurrences'      => 1,
				'caseSensitive'    => false,
				'forgiveMistakes'  => true,
				'feedbackIncluded' => $included,
				'feedbackMissed'   => $missed,
			),
		);
	}
}
