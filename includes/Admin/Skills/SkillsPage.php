<?php

namespace RoosterLMS\Admin\Skills;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Names;
use RoosterLMS\Rest\SkillsController;
use RoosterLMS\Skills\SkillCsv;
use RoosterLMS\Skills\SkillService;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\Admin\Tabs;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\TreeTable;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class SkillsPage {

	public const SLUG = 'rooster-lms-skills';

	public const PAGE = 'skills';

	public const CAP = SkillService::CAP;

	public const HANDLE = 'rooster-lms-skills';

	public const ARCHIVE = 'rooster_lms_skill_archive';

	public const RESTORE = 'rooster_lms_skill_restore';

	public const DELETE = 'rooster_lms_skill_delete';

	public const EXPORT = 'rooster_lms_skills_export';

	public const ACTIONS = array(
		self::ARCHIVE => 'archive',
		self::RESTORE => 'restore',
		self::DELETE  => 'delete',
		self::EXPORT  => 'export',
	);

	public const DIALOG = 'rooster-lms-skill-dialog';

	public const PREREQS = 'rooster-lms-skill-prereqs';

	public const TREE = 'rooster-lms-skills-tree';

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public static function tabs(): array {
		return array(
			'skills'     => __( 'Skills', 'rooster-lms' ),
			'categories' => __( 'Question categories', 'rooster-lms' ),
			'import'     => __( 'Import and export', 'rooster-lms' ),
		);
	}

	public static function enqueue( $hook_suffix ): void {
		if ( ! is_string( $hook_suffix ) || ! AdminModule::is_page( $hook_suffix, self::SLUG ) ) {
			return;
		}
		Assets::enqueue_tree_table();
		$file  = dirname( ROOSTER_LMS_FILE ) . '/build/admin/skills.asset.php';
		$asset = is_readable( $file ) ? require $file : array();
		$asset = is_array( $asset ) ? $asset : array();
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'build/admin/skills.js', ROOSTER_LMS_FILE ),
			array_merge( (array) ( $asset['dependencies'] ?? array() ), array( Assets::TREE_TABLE ) ),
			(string) ( $asset['version'] ?? ROOSTER_LMS_VERSION ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_set_script_translations( self::HANDLE, 'rooster-lms', dirname( ROOSTER_LMS_FILE ) . '/languages' );
	}

	public function render(): void {
		AdminPost::require_cap( self::CAP );
		$tabs = self::tabs();
		$tab  = Tabs::current( $tabs, array( 'default' => 'skills' ) );
		$lang = Names::display_language();
		$add  = 'skills' === $tab
			? Ui::button(
				__( 'Add skill', 'rooster-lms' ),
				'primary',
				array(
					'type'               => 'button',
					'size'               => 'sm',
					'data-rl-skills-add' => '1',
				)
			)
			: '';
		Page::open(
			self::PAGE,
			array(
				'class'   => 'rooster-lms-skills',
				'actions' => $add,
			)
		);
		Tabs::strip( self::PAGE, $tabs, $tab );
		echo '<div class="rooster-lms-skills__config" data-rl-skills="' . esc_attr( (string) wp_json_encode( self::config() ) ) . '" hidden></div>';
		if ( 'categories' === $tab ) {
			$this->render_categories( $lang );
		} elseif ( 'import' === $tab ) {
			$this->render_import();
		} else {
			$this->render_tree( $lang );
		}
		Page::close();
	}

	public static function config(): array {
		return array(
			'tree'    => self::TREE,
			'dialog'  => self::DIALOG,
			'prereqs' => self::PREREQS,
		);
	}

	private function render_tree( string $lang ): void {
		$items = SkillsController::items( false, true, $lang );
		Card::open( self::PAGE, 'tree', array( 'flush' => array() !== $items ) );
		if ( array() === $items ) {
			Card::empty_state(
				__( 'No skills yet.', 'rooster-lms' ),
				__( 'Add the skills your questions test, import them from a CSV file, or make one skill per question category on the Question categories tab.', 'rooster-lms' ),
				Ui::button(
					__( 'Create skills from my question categories', 'rooster-lms' ),
					'secondary',
					array(
						'href' => self::url( array( 'tab' => 'categories' ) ),
						'size' => 'sm',
					)
				)
			);
		} else {
			echo wp_kses( self::tree_html( $items ), Kses::admin() );
			TreeTable::print_scripts();
		}
		Card::close();
		echo wp_kses( self::dialogs( $items ), Kses::admin() );
	}

	public static function tree_html( array $items ): string {
		$rows = array();
		foreach ( $items as $item ) {
			$id       = (int) $item['id'];
			$archived = ! empty( $item['archived'] );
			$actions  = array(
				array(
					'id'    => 'edit',
					'label' => __( 'Edit', 'rooster-lms' ),
				),
				array(
					'id'    => 'prereqs',
					'label' => __( 'Prerequisites', 'rooster-lms' ),
				),
				$archived
					? array(
						'id'    => 'restore',
						'label' => __( 'Restore', 'rooster-lms' ),
						'href'  => RowActions::url( self::RESTORE, $id ),
					)
					: array(
						'id'    => 'archive',
						'label' => __( 'Archive', 'rooster-lms' ),
						'href'  => RowActions::url( self::ARCHIVE, $id ),
					),
				array(
					'id'     => 'delete',
					'label'  => __( 'Delete', 'rooster-lms' ),
					'danger' => true,
				),
			);
			$rows[]   = array(
				'id'      => 's' . $id,
				'parent'  => (int) $item['parent_id'] > 0 ? 's' . (int) $item['parent_id'] : '',
				'kind'    => 'skill',
				'title'   => (string) $item['name'],
				'cells'   => array(
					'code'      => (string) $item['code'],
					'framework' => (string) $item['framework'],
					'level'     => (string) $item['level_label'],
					'time'      => null === $item['default_time_sec'] ? '—' : sprintf( /* translators: %s: seconds. */ __( '%s s', 'rooster-lms' ), Format::number( (int) $item['default_time_sec'] ) ),
					'theta'     => null === $item['mastery_theta'] ? '—' : number_format_i18n( (float) $item['mastery_theta'], 2 ),
					'questions' => Format::number( (int) ( $item['questions'] ?? 0 ) ),
					'state'     => array( 'html' => $archived ? Ui::badge( __( 'Archived', 'rooster-lms' ), 'secondary' ) : Ui::badge( __( 'Active', 'rooster-lms' ), 'success' ) ),
				),
				'movable' => true,
				'open'    => true,
				'actions' => $actions,
				'search'  => trim( $item['slug'] . ' ' . $item['code'] . ' ' . $item['stored_name'] ),
				'class'   => $archived ? 'is-archived' : '',
				'data'    => array(
					'skill'     => (string) $id,
					'name'      => (string) $item['stored_name'],
					'slug'      => (string) $item['slug'],
					'code'      => (string) $item['code'],
					'framework' => (string) $item['framework'],
					'level'     => (string) $item['level_label'],
					'time'      => null === $item['default_time_sec'] ? '' : (string) $item['default_time_sec'],
					'theta'     => null === $item['mastery_theta'] ? '' : (string) $item['mastery_theta'],
					'prereqs'   => implode( ',', array_map( 'intval', (array) $item['prereq_ids'] ) ),
					'delete'    => RowActions::url( self::DELETE, $id ),
				),
			);
		}
		return TreeTable::render(
			array(
				'id'         => self::TREE,
				'caption'    => __( 'The skills framework', 'rooster-lms' ),
				'columns'    => array(
					array(
						'key'    => 'name',
						'label'  => __( 'Name', 'rooster-lms' ),
						'sticky' => true,
						'edit'   => true,
					),
					array(
						'key'      => 'code',
						'label'    => __( 'Code', 'rooster-lms' ),
						'edit'     => true,
						'search'   => true,
						'hideable' => true,
					),
					array(
						'key'      => 'framework',
						'label'    => __( 'Framework', 'rooster-lms' ),
						'edit'     => true,
						'hideable' => true,
					),
					array(
						'key'      => 'level',
						'label'    => __( 'Level', 'rooster-lms' ),
						'edit'     => true,
						'hideable' => true,
					),
					array(
						'key'      => 'time',
						'label'    => __( 'Default time', 'rooster-lms' ),
						'hideable' => true,
					),
					array(
						'key'      => 'theta',
						'label'    => __( 'Mastery θ', 'rooster-lms' ),
						'hideable' => true,
					),
					array(
						'key'      => 'questions',
						'label'    => __( 'Questions', 'rooster-lms' ),
						'hideable' => true,
					),
					array(
						'key'      => 'state',
						'label'    => __( 'Status', 'rooster-lms' ),
						'hideable' => true,
					),
				),
				'rows'       => $rows,
				'kinds'      => array(
					'skill' => array(
						/* translators: %s: number of sub-skills. */
						'count' => array( _n( '%s sub-skill', '%s sub-skills', 1, 'rooster-lms' ), _n( '%s sub-skill', '%s sub-skills', 2, 'rooster-lms' ) ),
					),
				),
				'rules'      => array(
					'skill' => array(
						'parents' => array( '', 'skill' ),
						'across'  => true,
					),
				),
				'count_kind' => 'skill',
				'l10n'       => array(
					/* translators: %s: number of skills. */
					'countOne'          => __( '%s skill', 'rooster-lms' ),
					/* translators: %s: number of skills. */
					'countMany'         => __( '%s skills', 'rooster-lms' ),
					'searchPlaceholder' => __( 'Search skills', 'rooster-lms' ),
				),
			)
		);
	}

	public static function dialogs( array $items ): string {
		$input  = Ui::input_class();
		$fields = Ui::field( __( 'Name', 'rooster-lms' ), '<input class="' . esc_attr( $input ) . '" type="text" id="rooster-lms-skill-name" name="name" maxlength="190" required dir="auto" />', array( 'for' => 'rooster-lms-skill-name' ) )
			. Ui::field( __( 'Slug', 'rooster-lms' ), '<input class="' . esc_attr( Ui::input_class( 'rooster-lms-input', array( 'code' => true ) ) ) . '" type="text" id="rooster-lms-skill-slug" name="slug" maxlength="100" />', array( 'for' => 'rooster-lms-skill-slug', 'help' => __( 'Empty: made from the name, and it follows the name.', 'rooster-lms' ) ) ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- a compact map.
			. '<div data-rl-skills-new-only>' . Ui::field( __( 'Parent skill', 'rooster-lms' ), self::parent_select( $items ), array( 'for' => 'rooster-lms-skill-parent' ) ) . '</div>'
			. Ui::field( __( 'Code', 'rooster-lms' ), '<input class="' . esc_attr( $input ) . '" type="text" id="rooster-lms-skill-code" name="code" maxlength="64" />', array( 'for' => 'rooster-lms-skill-code' ) )
			. Ui::field( __( 'Framework', 'rooster-lms' ), '<input class="' . esc_attr( $input ) . '" type="text" id="rooster-lms-skill-framework" name="framework" maxlength="64" />', array( 'for' => 'rooster-lms-skill-framework' ) )
			. Ui::field( __( 'Level', 'rooster-lms' ), '<input class="' . esc_attr( $input ) . '" type="text" id="rooster-lms-skill-level" name="level_label" maxlength="64" />', array( 'for' => 'rooster-lms-skill-level' ) )
			. Ui::field( __( 'Default time (seconds)', 'rooster-lms' ), '<input class="' . esc_attr( Ui::input_class( 'rooster-lms-input', array( 'short' => true ) ) ) . '" type="number" min="1" max="' . esc_attr( (string) SkillService::TIME_MAX ) . '" step="1" id="rooster-lms-skill-time" name="default_time_sec" />', array( 'for' => 'rooster-lms-skill-time', 'help' => __( 'Empty: each question\'s time by its type and length.', 'rooster-lms' ) ) ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- a compact map.
			. Ui::field( __( 'Mastery θ (logits)', 'rooster-lms' ), '<input class="' . esc_attr( Ui::input_class( 'rooster-lms-input', array( 'short' => true ) ) ) . '" type="number" min="-9.99" max="9.99" step="0.01" id="rooster-lms-skill-theta" name="mastery_theta" />', array( 'for' => 'rooster-lms-skill-theta', 'help' => __( 'Empty: the default line.', 'rooster-lms' ) ) ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- a compact map.
			. '<p class="rooster-lms-skills__error" role="alert" data-rl-skills-error hidden></p>';
		$checks = '';
		foreach ( $items as $item ) {
			$id      = (int) $item['id'];
			$checks .= \RoosterLMS\UI\Ui::check(
				'<input type="checkbox" name="prereq_ids[]" value="' . esc_attr( (string) $id ) . '" />',
				esc_html( (string) $item['path'] ),
				array(
					'markup' => 'lms',
					'attrs'  => array( 'data-rl-skills-prereq' => (string) $id ),
				)
			);
		}
		$prereqs = '<p class="rooster-lms-skills__hint">' . esc_html__( 'The skills a learner should master first. A skill that already depends on this one cannot be chosen.', 'rooster-lms' ) . '</p>'
			. '<div class="rooster-lms-skills__checks">' . $checks . '</div><p class="rooster-lms-skills__error" role="alert" data-rl-skills-error hidden></p>';
		return Ui::dialog( self::DIALOG, __( 'Skill', 'rooster-lms' ), Ui::kit_fields( $fields ), __( 'Save', 'rooster-lms' ) )
			. Ui::dialog( self::PREREQS, __( 'Prerequisites', 'rooster-lms' ), $prereqs, __( 'Save', 'rooster-lms' ) );
	}

	private static function parent_select( array $items ): string {
		$html = '<select class="' . esc_attr( Ui::select_class() ) . '" id="rooster-lms-skill-parent" name="parent_id"><option value="0">' . esc_html__( 'None (a top-level skill)', 'rooster-lms' ) . '</option>';
		foreach ( $items as $item ) {
			if ( empty( $item['archived'] ) ) {
				$html .= '<option value="' . esc_attr( (string) (int) $item['id'] ) . '">' . esc_html( (string) $item['path'] ) . '</option>';
			}
		}
		return $html . '</select>';
	}

	private function render_categories( string $lang ): void {
		$rows   = SkillsController::category_rows();
		$skills = SkillsController::items( true, false, $lang );
		Card::open( self::PAGE, 'categories', array( 'flush' => array() !== $rows ) );
		if ( array() === $rows ) {
			Card::empty_state( __( 'No question categories yet.', 'rooster-lms' ), __( 'Question categories are kept on the Question banks page.', 'rooster-lms' ) );
		} else {
			$body = '';
			foreach ( $rows as $row ) {
				$id     = (int) $row['id'];
				$select = '<select class="' . esc_attr( Ui::select_class() ) . '" id="rooster-lms-category-skill-' . esc_attr( (string) $id ) . '" data-rl-skills-category="' . esc_attr( (string) $id ) . '" data-rl-value="' . esc_attr( (string) $row['skill_id'] ) . '" aria-label="' . esc_attr( sprintf( /* translators: %s: question category name. */ __( 'Default skill of %s', 'rooster-lms' ), $row['name'] ) ) . '">'
					. '<option value="0">' . esc_html__( 'None', 'rooster-lms' ) . '</option>';
				$known  = 0 === (int) $row['skill_id'];
				foreach ( $skills as $skill ) {
					$known   = $known || (int) $skill['id'] === (int) $row['skill_id'];
					$select .= '<option value="' . esc_attr( (string) (int) $skill['id'] ) . '"' . selected( (int) $skill['id'], (int) $row['skill_id'], false ) . '>' . esc_html( (string) $skill['path'] ) . '</option>';
				}
				if ( ! $known ) {
					$name    = Services::skill_repo()->path_label( (int) $row['skill_id'], $lang );
					$select .= '<option value="' . esc_attr( (string) (int) $row['skill_id'] ) . '" selected>' . esc_html( '' !== $name ? $name : '#' . $row['skill_id'] ) . '</option>';
				}
				$select .= '</select>';
				$body   .= '<tr><th scope="row">' . esc_html( (string) $row['name'] ) . '</th><td>' . esc_html( Format::number( (int) $row['questions'] ) ) . '</td><td>' . $select . '</td></tr>';
			}
			echo wp_kses( DataTable::bare( array( __( 'Question category', 'rooster-lms' ), __( 'Questions', 'rooster-lms' ), __( 'Default skill', 'rooster-lms' ) ), $body, 'rooster-lms-skills__categories', __( 'The default skill of each question category', 'rooster-lms' ) ), Kses::admin() );
		}
		Card::close();
		Card::open( self::PAGE, 'from_categories' );
		echo wp_kses( Ui::guidance( __( 'Makes one top-level skill for each active question category that has no default skill yet, named after it, and makes it the category\'s default skill. Undo takes back what nothing else uses since.', 'rooster-lms' ), array( 'question' => __( 'What does it create?', 'rooster-lms' ) ) ), Kses::admin() );
		echo wp_kses(
			Ui::button(
				__( 'Create skills from my question categories', 'rooster-lms' ),
				'primary',
				array(
					'type'                   => 'button',
					'size'                   => 'sm',
					'data-rl-skills-seed'    => '1',
					'data-rl-skills-confirm' => __( 'Create one skill for each question category without a skill?', 'rooster-lms' ),
				)
			),
			Kses::admin()
		);
		echo '<div class="rooster-lms-skills__result" role="status" aria-live="polite" data-rl-skills-seed-result></div>';
		Card::close();
	}

	private function render_import(): void {
		Card::open( self::PAGE, 'export' );
		echo wp_kses(
			Ui::guidance(
				sprintf(
					/* translators: %s: the CSV file's columns. */
					__( 'One row per skill, parents before their children, with the columns %s. Prerequisites are listed by uuid, separated by semicolons.', 'rooster-lms' ),
					implode( ', ', SkillCsv::COLUMNS )
				),
				array( 'question' => __( 'What is in the file?', 'rooster-lms' ) )
			),
			Kses::admin()
		);
		echo wp_kses(
			Ui::button(
				__( 'Download the skills (CSV)', 'rooster-lms' ),
				'secondary',
				array(
					'href' => RowActions::url( self::EXPORT, 0 ),
					'size' => 'sm',
				)
			),
			Kses::admin()
		);
		Card::close();
		Card::open( self::PAGE, 'import' );
		echo '<form class="rooster-lms-skills__import" id="rooster-lms-skills-import-form" data-rl-skills-import enctype="multipart/form-data">';
		echo wp_kses(
			Ui::field(
				__( 'CSV file', 'rooster-lms' ),
				'<input type="file" id="rooster-lms-skills-file" name="file" accept=".csv,text/csv" required />',
				array(
					'for'  => 'rooster-lms-skills-file',
					'help' => __( 'A row whose uuid is a skill of this site updates it; any other row adds a skill. A bad row is reported and skipped.', 'rooster-lms' ),
				)
			),
			Kses::admin()
		);
		echo '</form><div class="rooster-lms-skills__result" role="status" aria-live="polite" data-rl-skills-import-result></div>';
		Card::footer();
		echo wp_kses(
			Ui::button(
				__( 'Import', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'size' => 'sm',
					'form' => 'rooster-lms-skills-import-form',
				)
			),
			Kses::admin()
		);
		Card::close();
	}

	public function archive(): void {
		$id     = AdminPost::verify( self::ARCHIVE, self::CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::skills()->archive( $id, true, AdminPost::actor() );
				return 'object_archived';
			}
		);
		AdminPost::redirect( AdminPost::back( self::url() ), $result[0], $result[1] );
	}

	public function restore(): void {
		$id     = AdminPost::verify( self::RESTORE, self::CAP );
		$result = AdminPost::attempt(
			static function () use ( $id ): string {
				Services::skills()->archive( $id, false, AdminPost::actor() );
				return 'object_restored';
			}
		);
		AdminPost::redirect( AdminPost::back( self::url() ), $result[0], $result[1] );
	}

	public function delete(): void {
		$id   = AdminPost::verify( self::DELETE, self::CAP );
		$back = AdminPost::back( self::url() );
		try {
			Services::skills()->delete( $id, AdminPost::actor() );
			$key = 'object_deleted';
		} catch ( DomainError $e ) {
			$skill = Services::skill_repo()->get( $id );
			$key   = AdminPost::in_use( $e, null !== $skill && $skill->is_active() ? RowActions::url( self::ARCHIVE, $id ) : '' );
		} catch ( DbError $e ) {
			$key = ErrorCode::DB->value;
		}
		AdminPost::redirect( $back, $key );
	}

	public function export(): void {
		AdminPost::verify( self::EXPORT, self::CAP );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . SkillCsv::filename() . '"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the download streams to the response.
		if ( false !== $out ) {
			( new SkillCsv() )->write( $out );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the response stream.
		}
		exit;
	}
}
