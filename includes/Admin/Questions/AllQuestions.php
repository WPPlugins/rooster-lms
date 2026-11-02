<?php

namespace RoosterLMS\Admin\Questions;

use Rooster\Admin\Export;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\MA\BanksPage;
use RoosterLMS\Admin\PrintPage;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Admin\StateViews;
use RoosterLMS\Admin\View;
use RoosterLMS\Admin\Tables\ScreenTable;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\Reports\QuestionCatalogue;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\ExportLink;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\TableRequest;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class AllQuestions {

	public const TAB = 'all';

	public const VIEW_ARG = 'view';

	public const TABLE = 'admin.all-questions';

	public const EXPORT = 'rooster_lms_questions_export';
	public const PRINT  = 'rooster_lms_questions_print';
	public const READ   = 'rooster_lms_questions_h5p_read';
	public const SAVE   = 'rooster_lms_questions_h5p_save';

	public const PER_QUIZ = 'quiz';

	public const ACTIONS = array(
		self::EXPORT => 'export',
		self::PRINT  => 'print',
		self::READ   => 'read',
		self::SAVE   => 'save_texts',
	);

	private const READER_TAGS = array(
		'div'    => array(
			'class'            => true,
			'data-rl-read'     => true,
			'data-rooster-h5p' => true,
			'data-mode'        => true,
			'data-rooster-ui'  => true,
			'data-content-id'  => true,
		),
		'iframe' => array(
			'id'              => true,
			'class'           => true,
			'data-content-id' => true,
			'style'           => true,
			'frameborder'     => true,
			'scrolling'       => true,
			'title'           => true,
		),
	);

	public const READ_MAX = 40;

	private const PRINT_CSS = 'body{font:12pt/1.45 Georgia,Times New Roman,serif;color:#111;margin:2cm auto;max-width:17cm}h1{font-size:18pt;margin:0 0 .3em}h2{font-size:14pt;margin:1.4em 0 .5em;break-after:avoid}.meta{color:#555;font-size:10pt}.name{margin:1em 0 1.5em;font-size:11pt}.name span{display:inline-block;min-width:7cm;border-bottom:1px solid #999;margin-inline-start:.5em}.question{margin:0 0 1.1em;break-inside:avoid}.text{margin:0 0 .4em}.options{list-style:none;margin:0;padding:0}.options li{margin:.2em 0}.box{display:inline-block;width:.9em;height:.9em;border:1px solid #333;vertical-align:-.1em;text-align:center;line-height:.9em;font-size:.9em}.box svg{width:.8em;height:.8em;vertical-align:top}.box.on{background:#111;color:#fff}.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}.line{border-bottom:1px solid #999;height:1.6em}.right{margin:.4em 0 0}.why{margin:.2em 0 0;color:#444;font-style:italic}.bar{margin:0 0 1em}@media print{.bar{display:none}body{margin:0}}';

	private const PRINT_CHECK = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>';

	public const WHERE = array( 'quiz', 'bank', 'unused' );

	public function render(): void {
		$rows    = self::rows();
		$view    = 'options' === Request::key( self::VIEW_ARG ) ? 'options' : 'questions';
		$options = array_sum( array_map( static fn( array $row ): int => count( $row['answers'] ), $rows ) );
		$views  = StateViews::table(
			BanksPage::url( self::screen_args() + array( 'tab' => self::TAB ) ),
			self::VIEW_ARG,
			array(
				'questions' => array(
					'label' => __( 'Questions', 'rooster-lms' ),
					'count' => count( $rows ),
				),
				'options'   => array(
					'label' => __( 'Answer options', 'rooster-lms' ),
					'count' => $options,
				),
			),
			$view,
			__( 'Show', 'rooster-lms' )
		);
		$prints = Ui::button(
			__( 'Print a test paper', 'rooster-lms' ),
			'secondary',
			array(
				'href'   => self::print_url( 'test' ),
				'size'   => 'sm',
				'target' => '_blank',
			)
		) . ' ' . Ui::button(
			__( 'Print the answer key', 'rooster-lms' ),
			'secondary',
			array(
				'href'   => self::print_url( 'key' ),
				'size'   => 'sm',
				'target' => '_blank',
			)
		) . ' ' . Ui::button(
			__( 'Excel: a sheet per quiz', 'rooster-lms' ),
			'secondary',
			array(
				'href' => View::url(
					RowActions::url(
						self::EXPORT,
						0,
						self::screen_args() + array(
							'format' => 'xlsx',
							'per'    => self::PER_QUIZ,
						)
					)
				),
				'size' => 'sm',
			)
		);
		$import = ImportScreen::preview();
		if ( null !== $import ) {
			ImportScreen::card( $import );
		}
		Card::open(
			BanksPage::PAGE,
			'options' === $view ? 'all_options' : 'all_questions',
			array(
				'flush'   => true,
				'actions' => $prints,
			)
		);
		DataTable::display( self::table( $rows, $view, true )->with_views( $views ) );
		self::reader( $rows );
		Card::footer();
		Card::note( __( 'Excel gets both views as sheets, with the questions your filters and search keep; "Excel: a sheet per quiz" gives every quiz and bank its own sheet. The print pages show the same questions: a test paper with room for the answers, or the answer key.', 'rooster-lms' ) );
		Card::close();
		if ( null === $import ) {
			ImportScreen::card( null );
		}
	}

	private static function rows(): array {
		return QuestionCatalogue::rows( array_keys( QuestionCatalogue::units() ) );
	}

	public static function table( array $rows, string $view, bool $screen ): ScreenTable {
		$units = array();
		$types = array();
		$cats  = array();
		foreach ( $rows as $row ) {
			$units[ (string) $row['unit_id'] ] = (string) $row['unit'];
			$types[ (string) $row['type'] ]    = (string) $row['type_label'];
			if ( '' !== $row['category'] ) {
				$cats[ (string) $row['category'] ] = (string) $row['category'];
			}
		}
		asort( $types );
		ksort( $cats );
		$filters = array(
			new Filter( 'unit', __( 'Quiz or bank', 'rooster-lms' ), array( '' => __( 'Every quiz and bank', 'rooster-lms' ) ) + $units ),
			new Filter(
				'where',
				__( 'Where', 'rooster-lms' ),
				array(
					''       => __( 'Anywhere', 'rooster-lms' ),
					'quiz'   => __( 'In a quiz', 'rooster-lms' ),
					'bank'   => __( 'In a question bank', 'rooster-lms' ),
					'unused' => __( 'In a bank no quiz draws from', 'rooster-lms' ),
				)
			),
			new Filter(
				'used',
				__( 'In a course', 'rooster-lms' ),
				array(
					''    => __( 'Used or not', 'rooster-lms' ),
					'yes' => __( 'Used in a course', 'rooster-lms' ),
					'no'  => __( 'Not used in any course', 'rooster-lms' ),
				)
			),
			new Filter( 'type', __( 'Type', 'rooster-lms' ), array( '' => __( 'Any type', 'rooster-lms' ) ) + $types ),
			new Filter( 'category', __( 'Category', 'rooster-lms' ), array( '' => __( 'Any category', 'rooster-lms' ) ) + $cats ),
		);
		$cells = 'options' === $view ? self::option_rows( $rows ) : self::question_rows( $rows );
		return new ScreenTable(
			self::TABLE,
			'options' === $view ? self::option_columns() : self::question_columns(),
			$cells,
			array(
				'class'   => 'rooster-lms-all-questions',
				'caption' => 'options' === $view ? __( 'Answer options', 'rooster-lms' ) : __( 'All questions', 'rooster-lms' ),
				'empty'   => __( 'No questions yet: add them to a quiz or a question bank.', 'rooster-lms' ),
				'cap'     => BanksPage::CAP,
				'search'  => __( 'Search questions and answers', 'rooster-lms' ),
				'filters' => $filters,
				'exports' => $screen ? self::exports( $view ) : array(),
				'paged'   => $screen,
			)
		);
	}

	public static function kept( string $view, array $rows ): array {
		$table = self::table( $rows, $view, false );
		$page  = $table->page( TableQuery::from_args( $table, TableRequest::args( $table ) ) );
		return array_values( array_map( static fn( array $row ): array => $row['data'], $page->rows ) );
	}

	public function export(): void {
		AdminPost::verify( self::EXPORT, BanksPage::CAP );
		$view    = 'options' === Request::key( self::VIEW_ARG ) ? 'options' : 'questions';
		$columns = self::export_columns();
		$request = Export::request(
			$columns[ $view ],
			array(
				'questions' => __( 'Questions', 'rooster-lms' ),
				'options'   => __( 'Answer options', 'rooster-lms' ),
			),
			array(
				'nonce' => AdminPost::nonce_action( self::EXPORT ),
				'view'  => $view,
			)
		);
		$rows    = self::rows();
		$name    = 'questions-' . gmdate( 'Y-m-d' );
		if ( 'xlsx' === $request['format'] && self::PER_QUIZ === Request::key( 'per' ) ) {
			Export::xlsx( 'questions-by-quiz-' . gmdate( 'Y-m-d' ), self::quiz_sheets( self::kept( 'questions', $rows ) ) );
			exit;
		}
		if ( 'xlsx' === $request['format'] ) {
			$sheets = array();
			foreach ( $request['views'] as $one ) {
				$sheets[] = array(
					'name'    => 'options' === $one ? __( 'Answer options', 'rooster-lms' ) : __( 'Questions', 'rooster-lms' ),
					'columns' => $one === $request['view'] ? $request['columns'] : $columns[ $one ],
					'rows'    => self::export_rows( $one, self::kept( $one, $rows ) ),
				);
			}
			Export::xlsx( $name, $sheets );
		} else {
			Export::csv( $name, $request['columns'], self::export_rows( $request['view'], self::kept( $request['view'], $rows ) ) );
		}
		exit;
	}

	public static function quiz_sheets( array $rows ): array {
		$by = array();
		foreach ( $rows as $row ) {
			$by[ (int) $row['unit_id'] ][] = $row;
		}
		$sheets = array();
		foreach ( $by as $unit => $list ) {
			$most = max( 1, ...array_map( static fn( array $r ): int => count( $r['answers'] ), $list ) );
			$cols = self::sheet_columns( $most );
			$out  = array();
			foreach ( $list as $row ) {
				$line  = array(
					'quiz_id'     => (int) $unit,
					'id'          => (int) $row['id'] > 0 ? (int) $row['id'] : '',
					'position'    => (int) $row['position'],
					'type'        => (string) $row['type'],
					'category'    => (string) $row['category'],
					'question'    => (string) $row['question'],
					'points'      => (float) $row['points'],
					'explanation' => (string) $row['explanation'],
					'in_course'   => $row['in_course'] ? __( 'Yes', 'rooster-lms' ) : __( 'No', 'rooster-lms' ),
					'courses'     => implode( "\n", $row['courses'] ),
					'used_by'     => implode( "\n", $row['used_by'] ),
				);
				$right = array();
				foreach ( array_values( $row['answers'] ) as $k => $answer ) {
					$line[ 'answer_' . ( $k + 1 ) ] = (string) $answer['text'];
					if ( ! empty( $answer['correct'] ) ) {
						$right[] = $k + 1;
					}
				}
				$line['right'] = implode( ', ', $right );
				$out[]         = array_merge( array_fill_keys( array_keys( $cols ), '' ), array_intersect_key( $line, $cols ) );
			}
			$sheets[] = array(
				'name'    => (string) $list[0]['unit'],
				'columns' => $cols,
				'rows'    => $out,
			);
		}
		return array() !== $sheets ? $sheets : array(
			array(
				'name'    => __( 'Questions', 'rooster-lms' ),
				'columns' => self::sheet_columns( 1 ),
				'rows'    => array(),
			),
		);
	}

	public static function sheet_columns( int $answers ): array {
		$cols = array(
			'quiz_id'  => __( 'Quiz ID', 'rooster-lms' ),
			'id'       => __( 'Question ID', 'rooster-lms' ),
			'position' => '#',
			'type'     => __( 'Type', 'rooster-lms' ),
			'category' => __( 'Category', 'rooster-lms' ),
			'question' => __( 'Question', 'rooster-lms' ),
		);
		$most = max( 1, $answers );
		for ( $k = 1; $k <= $most; $k++ ) {
			/* translators: %d: the answer's number. */
			$cols[ 'answer_' . $k ] = sprintf( __( 'Answer %d', 'rooster-lms' ), $k );
		}
		return $cols + array(
			'right'       => __( 'Right answers', 'rooster-lms' ),
			'points'      => __( 'Points', 'rooster-lms' ),
			'explanation' => __( 'Explanation', 'rooster-lms' ),
			'in_course'   => __( 'In a course', 'rooster-lms' ),
			'courses'     => __( 'Courses', 'rooster-lms' ),
			'used_by'     => __( 'Quizzes drawing from it', 'rooster-lms' ),
		);
	}

	public static function export_columns(): array {
		return array(
			'questions' => array(
				'unit'        => __( 'Quiz or bank', 'rooster-lms' ),
				'mode'        => __( 'Kind', 'rooster-lms' ),
				'courses'     => __( 'Courses', 'rooster-lms' ),
				'used_by'     => __( 'Quizzes drawing from it', 'rooster-lms' ),
				'in_course'   => __( 'In a course', 'rooster-lms' ),
				'position'    => '#',
				'id'          => __( 'Question ID', 'rooster-lms' ),
				'type'        => __( 'Type', 'rooster-lms' ),
				'category'    => __( 'Category', 'rooster-lms' ),
				'question'    => __( 'Question', 'rooster-lms' ),
				'answers'     => __( 'Answers', 'rooster-lms' ),
				'correct'     => __( 'Right answer', 'rooster-lms' ),
				'points'      => __( 'Points', 'rooster-lms' ),
				'explanation' => __( 'Explanation', 'rooster-lms' ),
			),
			'options'   => array(
				'unit'     => __( 'Quiz or bank', 'rooster-lms' ),
				'position' => '#',
				'id'       => __( 'Question ID', 'rooster-lms' ),
				'question' => __( 'Question', 'rooster-lms' ),
				'answer'   => __( 'Answer', 'rooster-lms' ),
				'right'    => __( 'Right', 'rooster-lms' ),
			),
		);
	}

	public static function export_rows( string $view, array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = 'options' === $view
				? array(
					'unit'     => (string) $row['unit'],
					'position' => (int) $row['position'],
					'id'       => (int) $row['id'],
					'question' => (string) $row['question'],
					'answer'   => (string) $row['answer'],
					'right'    => $row['correct'] ? __( 'Yes', 'rooster-lms' ) : __( 'No', 'rooster-lms' ),
				)
				: array(
					'unit'        => (string) $row['unit'],
					'mode'        => (string) $row['mode'],
					'courses'     => implode( "\n", $row['courses'] ),
					'used_by'     => implode( "\n", $row['used_by'] ),
					'in_course'   => $row['in_course'] ? __( 'Yes', 'rooster-lms' ) : __( 'No', 'rooster-lms' ),
					'position'    => (int) $row['position'],
					'id'          => (int) $row['id'],
					'type'        => (string) $row['type_label'],
					'category'    => (string) $row['category'],
					'question'    => (string) $row['question'],
					'answers'     => (string) $row['answers_cell'],
					'correct'     => (string) $row['correct'],
					'points'      => (float) $row['points'],
					'explanation' => (string) $row['explanation'],
				);
		}
		return $out;
	}

	public function print(): void {
		AdminPost::verify( self::PRINT, BanksPage::CAP );
		$key = 'key' === Request::key( 'mode' );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		PrintPage::out( $key ? __( 'Answer key', 'rooster-lms' ) : __( 'Test paper', 'rooster-lms' ), self::PRINT_CSS, self::print_html( self::kept( 'questions', self::rows() ), $key ) );
		exit;
	}

	public static function print_html( array $rows, bool $key ): string {
		$title = $key ? __( 'Answer key', 'rooster-lms' ) : __( 'Test paper', 'rooster-lms' );
		$body  = '';
		$unit  = null;
		$n     = 0;
		foreach ( $rows as $row ) {
			if ( $row['unit_id'] !== $unit ) {
				$body .= ( null === $unit ? '' : '</ol>' ) . '<h2>' . esc_html( (string) $row['unit'] ) . '</h2><ol class="questions">';
				$unit  = $row['unit_id'];
				$n     = 0;
			}
			++$n;
			$body .= '<li class="question"><p class="text">' . nl2br( esc_html( (string) $row['question'] ) ) . '</p>';
			$typed = in_array( $row['type'], array( QuestionType::SHORT->slug(), QuestionType::ESSAY->slug(), QuestionType::GAPS->slug() ), true );
			if ( array() !== $row['answers'] && ! ( $typed && ! $key ) ) {
				$body .= '<ul class="options">';
				foreach ( $row['answers'] as $answer ) {
					$on    = $key && $answer['correct'];
					$body .= '<li><span class="box' . ( $on ? ' on' : '' ) . '" aria-hidden="true">' . ( $on ? self::PRINT_CHECK : '' ) . '</span> ' . ( $on ? '<span class="sr">' . esc_html__( 'Correct:', 'rooster-lms' ) . '</span> ' : '' ) . esc_html( (string) $answer['text'] ) . '</li>';
				}
				$body .= '</ul>';
			}
			if ( ! $key && ( $typed || array() === $row['answers'] ) ) {
				$lines = QuestionType::ESSAY->slug() === $row['type'] ? 8 : 2;
				$body .= str_repeat( '<div class="line"></div>', $lines );
			}
			if ( $key && '' !== $row['correct'] ) {
				$body .= '<p class="right"><strong>' . esc_html__( 'Right answer:', 'rooster-lms' ) . '</strong> ' . nl2br( esc_html( (string) $row['correct'] ) ) . '</p>';
			}
			if ( $key && '' !== $row['explanation'] ) {
				$body .= '<p class="why">' . nl2br( esc_html( (string) $row['explanation'] ) ) . '</p>';
			}
			$body .= '</li>';
		}
		$body .= null === $unit ? '<p>' . esc_html__( 'No questions match.', 'rooster-lms' ) . '</p>' : '</ol>';
		return '<h1>' . esc_html( $title ) . '</h1><p class="meta">' . esc_html( get_bloginfo( 'name' ) ) . '</p>'
			. ( $key ? '' : '<p class="name">' . esc_html__( 'Name', 'rooster-lms' ) . '<span></span></p>' )
			. $body;
	}

	private static function reader( array $rows ): void {
		$ids = array();
		foreach ( $rows as $row ) {
			if ( $row['h5p_pending'] && $row['id'] > 0 ) {
				$ids[ (int) $row['id'] ] = true;
			}
		}
		if ( array() === $ids || ! \RoosterLMS\H5P\Engine::available() ) {
			return;
		}
		$ids   = array_slice( array_keys( $ids ), 0, self::READ_MAX );
		$count = count( $ids );
		$url   = View::url( RowActions::url( self::READ, 0, array( 'questions' => implode( ',', $ids ) ) ) );
		$text  = sprintf(
			/* translators: %s: number of interactive (H5P) questions. */
			_n( 'Reading the text of %s interactive (H5P) question…', 'Reading the text of %s interactive (H5P) questions…', $count, 'rooster-lms' ),
			number_format_i18n( $count )
		);
		echo '<p class="rooster-lms-all-questions__reading" id="rooster-lms-h5p-reading" role="status">' . esc_html( $text ) . '</p>';
		echo '<iframe class="rooster-lms-all-questions__reader" src="' . esc_url( $url ) . '" title="' . esc_attr__( 'Interactive questions being read', 'rooster-lms' ) . '" tabindex="-1" aria-hidden="true" style="position:absolute;left:-20000px;top:0;width:1024px;height:768px;border:0"></iframe>';
		$done = __( 'The interactive questions were read.', 'rooster-lms' );
		$fail = __( 'The interactive questions could not be read; their rows name their content type.', 'rooster-lms' );
		wp_print_inline_script_tag(
			'(function(){var l=document.getElementById("rooster-lms-h5p-reading");window.addEventListener("message",function(e){if(e.origin!==window.location.origin||!e.data||"rooster-lms-h5p-read"!==e.data.type||!l){return;}l.textContent=e.data.saved?' . wp_json_encode( $done ) . ':' . wp_json_encode( $fail ) . ';if(e.data.saved){var a=document.createElement("a");a.href=window.location.href;a.className="button button-small";a.textContent=' . wp_json_encode( __( 'Reload', 'rooster-lms' ) ) . ';l.appendChild(document.createTextNode(" "));l.appendChild(a);}});})();'
		);
	}

	public function read(): void {
		AdminPost::verify( self::READ, BanksPage::CAP );
		$found = self::h5p_questions( array_slice( Request::ints( 'questions' ), 0, self::READ_MAX ) );
		$html  = '';
		$keys  = array();
		$ids   = array();
		foreach ( $found as $id => $h5p ) {
			if ( isset( $keys[ $h5p['content_id'] ] ) ) {
				continue;
			}
			$markup = \RoosterLMS\H5P\Player::markup(
				$h5p['content_id'],
				array(
					'pinned' => array(
						'params'  => $h5p['params'],
						'library' => $h5p['library'],
					),
				)
			);
			if ( '' !== $markup ) {
				$keys[ $h5p['content_id'] ] = $h5p['key'];
				$ids[]                      = $id;
				$html                      .= '<div data-rl-read="' . esc_attr( (string) $h5p['content_id'] ) . '">' . $markup . '</div>';
			}
		}
		\RoosterLMS\H5P\Engine::enqueue_contents( array_keys( $keys ) );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html><head><meta charset="utf-8"><title>' . esc_html__( 'Interactive questions being read', 'rooster-lms' ) . '</title>';
		wp_print_styles();
		echo '</head><body>';
		echo wp_kses( $html, self::READER_TAGS );
		\RoosterLMS\H5P\Player::print_integration();
		wp_print_scripts();
		$config = array(
			'keys'      => $keys,
			'questions' => implode( ',', $ids ),
			'action'    => self::SAVE,
			'nonce'     => wp_create_nonce( AdminPost::nonce_action( self::SAVE ) ),
			'url'       => admin_url( 'admin-post.php' ),
		);
		wp_print_inline_script_tag( 'window.roosterLmsRead=' . wp_json_encode( $config ) . ';' . self::READ_JS );
		echo '</body></html>';
		exit;
	}

	public function save_texts(): void {
		AdminPost::verify( self::SAVE, BanksPage::CAP );
		$asked = array();
		foreach ( self::h5p_questions( array_slice( Request::posted_id_list( 'questions' ), 0, self::READ_MAX ) ) as $h5p ) {
			$asked[] = $h5p['key'];
		}
		$raw  = Request::posted_kept( 'read' );
		$read = is_string( $raw ) ? json_decode( $raw, true ) : null;
		wp_send_json( array( 'saved' => is_array( $read ) ? \RoosterLMS\H5P\QuestionTexts::save( $read, $asked ) : 0 ) );
	}

	private static function h5p_questions( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( \RoosterLMS\Data\Db::rows( 'SELECT q.id, v.answer_key FROM %i q JOIN %i v ON v.id = q.version_id WHERE q.qtype = %d AND q.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( \RoosterLMS\Data\Db::table( 'questions' ), \RoosterLMS\Data\Db::table( 'question_versions' ), QuestionType::H5P->value ), $ids ) ) as $row ) {
			$h5p = \RoosterLMS\Assessment\QuestionKey::from_json( (string) $row['answer_key'] )->h5p;
			if ( null !== $h5p ) {
				$out[ (int) $row['id'] ] = $h5p + array( 'key' => \RoosterLMS\H5P\QuestionTexts::key( (int) $h5p['content_id'], (string) $h5p['hash'] ) );
			}
		}
		return $out;
	}

	private const READ_JS = '(function(){var c=window.roosterLmsRead||{};function plain(v){if(v&&"object"===typeof v){var k=Object.keys(v);v=k.length?v[k[0]]:"";}var d=document.createElement("div");d.innerHTML=String(v||"").replace(/<\/(p|div|li|h[1-6]|td)>|<br\s*\/?>/gi,"$& ");return(d.textContent||"").replace(/\s+/g," ").trim();}function list(a){return(Array.isArray(a)?a:[]).map(function(x){return{id:String(x&&x.id!==undefined?x.id:""),text:plain(x?x.description:"")};});}function flat(n,out){if(!n){return;}var s=n.statement||{},d=(s.object&&s.object.definition)||{},cat=((s.context&&s.context.contextActivities&&s.context.contextActivities.category)||[]).map(function(x){return String(x.id||"").split("/").pop();});out.push({question:plain(d.description),type:String(d.interactionType||""),library:cat[0]||"",choices:list(d.choices||d.source||d.steps),targets:list(d.target),pattern:Array.isArray(d.correctResponsesPattern)?d.correctResponsesPattern.map(String):[]});(n.children||[]).forEach(function(ch){flat(ch,out);});}function done(saved){if(window.parent!==window){window.parent.postMessage({type:"rooster-lms-h5p-read",saved:saved},window.location.origin);}}function run(){var read={},H=window.H5P;(H&&H.instances?H.instances:[]).forEach(function(i){var key=c.keys?c.keys[String(i.contentId)]:"";if(!key||read[key]){return;}var items=[];try{if("function"===typeof i.getXAPIData){flat(i.getXAPIData(),items);}}catch(e){}read[key]={library:i.libraryInfo?i.libraryInfo.versionedNameNoSpaces||"":"",items:items};});Object.keys(c.keys||{}).forEach(function(id){var key=c.keys[id];if(!read[key]){read[key]={library:"",items:[]};}});var b=new FormData();b.append("action",c.action);b.append("_wpnonce",c.nonce);b.append("questions",c.questions);b.append("read",JSON.stringify(read));fetch(c.url,{method:"POST",credentials:"same-origin",body:b}).then(function(r){return r.json();}).then(function(j){done(j&&j.saved?j.saved:0);},function(){done(0);});}window.addEventListener("load",function(){setTimeout(run,1500);});})();';

	private static function exports( string $view ): array {
		$args = self::screen_args() + ( 'options' === $view ? array( self::VIEW_ARG => 'options' ) : array() );
		return array(
			new ExportLink(
				'xlsx',
				__( 'Export to Excel', 'rooster-lms' ),
				ExportLink::URL,
				View::url(
					RowActions::url(
						self::EXPORT,
						0,
						$args + array(
							'format' => 'xlsx',
							'sheets' => 1,
						)
					)
				),
				shown: true,
				sheets: true
			),
			new ExportLink( 'csv', __( 'Export to CSV', 'rooster-lms' ), ExportLink::URL, View::url( RowActions::url( self::EXPORT, 0, $args + array( 'format' => 'csv' ) ) ), shown: true ),
		);
	}

	private static function print_url( string $mode ): string {
		return View::url( RowActions::url( self::PRINT, 0, self::screen_args() + array( 'mode' => $mode ) ) );
	}

	private static function screen_args(): array {
		$out = array();
		foreach ( TableRequest::args( self::table( array(), 'questions', false ) ) as $key => $value ) {
			if ( is_scalar( $value ) && '' !== (string) $value && ! str_ends_with( (string) $key, 'paged' ) ) {
				$out[ (string) $key ] = (string) $value;
			}
		}
		return $out;
	}

	private static function question_columns(): array {
		return array(
			new Column( 'question', __( 'Question', 'rooster-lms' ), true, 'start', false ),
			new Column( 'answers', __( 'Answers', 'rooster-lms' ) ),
			new Column( 'correct', __( 'Right answer', 'rooster-lms' ) ),
			new Column( 'type', __( 'Type', 'rooster-lms' ), true ),
			new Column( 'unit', __( 'Quiz or bank', 'rooster-lms' ), true ),
			new Column( 'courses', __( 'Courses', 'rooster-lms' ), false, 'start', true, false ),
			new Column( 'category', __( 'Category', 'rooster-lms' ), true ),
			new Column( 'points', __( 'Points', 'rooster-lms' ), true, 'end', true, false ),
			new Column( 'id', __( 'ID', 'rooster-lms' ), true, 'end', true, false ),
		);
	}

	private static function option_columns(): array {
		return array(
			new Column( 'answer', __( 'Answer', 'rooster-lms' ), true, 'start', false ),
			new Column( 'right', __( 'Right', 'rooster-lms' ), true ),
			new Column( 'question', __( 'Question', 'rooster-lms' ), true ),
			new Column( 'unit', __( 'Quiz or bank', 'rooster-lms' ), true ),
		);
	}

	private static function question_rows( array $rows ): array {
		$out   = array();
		$links = array();
		$tick  = self::tick();
		foreach ( $rows as $row ) {
			$links[ $row['unit_id'] ] ??= BanksPage::url(
				array(
					'tab'  => QuestionsPage::TAB,
					'quiz' => $row['unit_id'],
				)
			);
			$link                       = $links[ $row['unit_id'] ];
			$html  = static function () use ( $row, $link, $tick ): string {
				$answers = '';
				foreach ( $row['answers'] as $answer ) {
					$answers .= '<li' . ( $answer['correct'] ? ' class="is-right"' : '' ) . '>' . ( $answer['correct'] ? $tick . ' <span class="screen-reader-text">' . esc_html__( 'Correct:', 'rooster-lms' ) . '</span> ' : '' ) . esc_html( (string) $answer['text'] ) . '</li>';
				}
				$html = '<tr data-question="' . esc_attr( (string) $row['id'] ) . '">'
					. '<td><a href="' . esc_url( $link ) . '">' . nl2br( esc_html( (string) $row['question'] ) ) . '</a></td>'
					. '<td>' . ( '' !== $answers ? '<ul class="rooster-lms-all-questions__answers">' . $answers . '</ul>' : '—' ) . '</td>'
					. '<td>' . nl2br( esc_html( '' !== $row['correct'] ? (string) $row['correct'] : '—' ) ) . '</td>'
					. '<td>' . esc_html( (string) $row['type_label'] ) . '</td>'
					. '<td>' . esc_html( (string) $row['unit'] ) . '<br /><span class="description">' . esc_html( (string) $row['mode'] ) . '</span></td>'
					. '<td>' . esc_html( implode( ', ', $row['courses'] ) ) . '</td>'
					. '<td>' . esc_html( '' !== $row['category'] ? (string) $row['category'] : '—' ) . '</td>'
					. '<td>' . esc_html( number_format_i18n( (float) $row['points'], floor( (float) $row['points'] ) === (float) $row['points'] ? 0 : 2 ) ) . '</td>'
					. '<td>' . esc_html( (string) $row['id'] ) . '</td></tr>';
				return $html;
			};
			$out[] = ScreenTable::row_of(
				$html,
				array(
					'question' => (string) $row['question'],
					'type'     => (string) $row['type_label'],
					'unit'     => (string) $row['unit'] . ' ' . str_pad( (string) $row['position'], 5, '0', STR_PAD_LEFT ) . '.' . str_pad( (string) $row['part'], 3, '0', STR_PAD_LEFT ),
					'category' => (string) $row['category'],
					'points'   => (float) $row['points'],
					'id'       => (int) $row['id'],
				),
				$row['question'] . ' ' . $row['answers_cell'] . ' ' . $row['correct'] . ' ' . $row['unit'] . ' ' . $row['category'],
				self::filter_values( $row )
			) + array( 'data' => $row );
		}
		return $out;
	}

	private static function option_rows( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			foreach ( $row['answers'] as $i => $answer ) {
				$data  = array(
					'answer'  => (string) $answer['text'],
					'correct' => (bool) $answer['correct'],
				) + $row;
				$out[] = ScreenTable::row_of(
					static fn(): string => '<tr data-question="' . esc_attr( (string) $row['id'] ) . '"><td>' . esc_html( (string) $answer['text'] ) . '</td><td>' . ( $answer['correct'] ? esc_html__( 'Yes', 'rooster-lms' ) : esc_html__( 'No', 'rooster-lms' ) ) . '</td><td>' . esc_html( wp_html_excerpt( (string) $row['question'], 140, '…' ) ) . '</td><td>' . esc_html( (string) $row['unit'] ) . '</td></tr>',
					array(
						'answer'   => (string) $answer['text'],
						'right'    => $answer['correct'] ? 1 : 0,
						'question' => (string) $row['question'] . ' ' . str_pad( (string) $i, 3, '0', STR_PAD_LEFT ),
						'unit'     => (string) $row['unit'] . ' ' . str_pad( (string) $row['position'], 5, '0', STR_PAD_LEFT ) . '.' . str_pad( (string) $row['part'], 3, '0', STR_PAD_LEFT ),
					),
					$answer['text'] . ' ' . $row['question'] . ' ' . $row['unit'] . ' ' . $row['category'],
					self::filter_values( $row )
				) + array( 'data' => $data );
			}
		}
		return $out;
	}

	private static function tick(): string {
		$icon = class_exists( '\Rooster\Admin\Icons' ) ? \Rooster\Admin\Icons::svg( 'check', 14, 'rooster-lms-all-questions__tick' ) : '';
		return '' !== $icon ? $icon : \RoosterLMS\Admin\Home\Icons::svg( 'check', 14, 'rooster-lms-all-questions__tick' );
	}

	private static function filter_values( array $row ): array {
		$bank = QuizMode::BANK->label() === $row['mode'];
		return array(
			'unit'     => (string) $row['unit_id'],
			'where'    => $bank ? ( array() === $row['used_by'] ? 'unused' : 'bank' ) : 'quiz',
			'used'     => $row['in_course'] ? 'yes' : 'no',
			'type'     => (string) $row['type'],
			'category' => (string) $row['category'],
		);
	}
}
