<?php

namespace RoosterLMS\Import\Posts;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Request;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Import\ImportPreview;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Persons\Person;
use RoosterLMS\Persons\Render\PersonGroups;
use RoosterLMS\Persons\Vocabulary;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Field;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Kses;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class PersonsPage {

	public const SLUG = 'rooster-lms-persons-import';

	public const PAGE = 'persons_import';

	private const OWNERS_SHOWN = 200;

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_rooster_lms_persons_import_save', array( $this, 'save' ) );
		add_action( 'admin_post_rooster_lms_persons_import_start', array( $this, 'start' ) );
		add_action( 'admin_post_rooster_lms_persons_import_link', array( $this, 'link' ) );
		add_action( 'admin_post_rooster_lms_persons_import_replace', array( $this, 'replace' ) );
		add_action( \RoosterLMS\Admin\ImportPage::NOTICES_HOOK, array( $this, 'notice' ) );
	}

	public function menu(): void {
		$hook = add_submenu_page( '', __( 'Persons from posts', 'rooster-lms' ), __( 'Persons from posts', 'rooster-lms' ), AdminModule::IMPORT_CAP, self::SLUG, \RoosterLMS\UI\Admin\Page::screen( array( $this, 'render' ) ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster's import capability.
		if ( is_string( $hook ) ) {
			add_action(
				'load-' . $hook,
				static function (): void {
					global $title;
					$title = __( 'Persons from posts', 'rooster-lms' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- core reads it for the <title>.
				}
			);
		}
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	public function notice(): void {
		if ( AdminModule::IMPORT_SLUG !== Request::page() || ! current_user_can( AdminModule::IMPORT_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster's import capability.
			return;
		}
		$detect = ( new PersonsSource() )->detect();
		$text   = $detect->found
			? __( 'Posts that look like profiles (committee members, lecturers, staff) were found.', 'rooster-lms' )
			: __( 'Do you keep committee members, lecturers or staff as blog posts?', 'rooster-lms' );
		echo '<div class="notice notice-info inline"><p>' . esc_html( $text ) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open "Persons from posts" (what each category becomes, preview, account suggestions)', 'rooster-lms' ) . '</a></p></div>';
	}

	public function render(): void {
		AdminPost::require_cap( AdminModule::IMPORT_CAP );
		$choices = Options::saved();
		Page::open(
			self::PAGE,
			array(
				'pin'   => false,
				'class' => 'rooster-lms-import rooster-lms-persons-import',
			)
		);
		$this->cards();
		Page::close();
	}

	public function cards(): void {
		AdminPost::require_cap( AdminModule::IMPORT_CAP );
		$choices = Options::saved();
		$notices = '';
		if ( Request::flag( 'saved' ) ) {
			$notices .= Ui::notice( __( 'The choices were saved. The preview below follows them.', 'rooster-lms' ), 'success' );
		}
		if ( Request::has( 'replaced' ) ) {
			$n = Request::int( 'replaced' );
			/* translators: %s: number of pages. */
			$notices .= Ui::notice( sprintf( _n( '%s page now lists its committees with Rooster\'s block. The import\'s Undo puts the old listing back.', '%s pages now list their committees with Rooster\'s block. The import\'s Undo puts the old listings back.', $n, 'rooster-lms' ), Format::number( $n ) ), 'success' );
		}
		if ( Request::has( 'linked' ) ) {
			$n = Request::int( 'linked' );
			/* translators: %s: number of persons. */
			$notices .= Ui::notice( sprintf( _n( '%s person was linked to its account.', '%s persons were linked to their accounts.', $n, 'rooster-lms' ), Format::number( $n ) ), 'success' );
		}
		$preview  = $this->preview( $choices );
		$notices .= $this->refused;
		$this->render_choices( $choices, $notices );
		$this->render_preview( $preview );
		$this->render_listings( $preview );
		$this->render_suggestions();
	}

	private function preview( array $choices ): ?ImportPreview {
		try {
			return Services::imports()->preview( PersonsSource::ID, array( 'persons' => $choices ), AdminPost::actor() );
		} catch ( DomainError $e ) {
			$this->refused = Ui::notice( $e->error->value, 'destructive' );
			return null;
		}
	}

	private string $refused = '';

	private const CHOICES_FORM = 'rooster-lms-persons-import-form';

	private static function in_form( string $html ): string {
		return (string) preg_replace( '/<(input|select|textarea)\b(?![^>]*\bform=)/', '<$1 form="' . self::CHOICES_FORM . '"', $html );
	}

	private static function intro_note(): void {
		Card::note( __( 'Posts filed under the categories you choose become persons: the title becomes the name (family name last), the featured image the photo, the excerpt the summary and the content the CV. A category becomes a committee whose members are its posts, or an owner of committees (an organisation the import creates, an existing organisation, a course category or the site). Nothing is changed in the posts, categories or pages; the old posts stay published until you unpublish them, and their addresses then lead to the new person pages. Back up the database, check the preview, then start; the import can be undone on the Import screen.', 'rooster-lms' ) );
	}

	private function render_choices( array $choices, string $notices = '' ): void {
		$stats = Options::stats( (string) $choices['headline_key'] );
		if ( array() === $stats ) {
			Card::open( self::PAGE, 'categories' );
			echo wp_kses( $notices, Kses::admin() );
			Card::empty_state( __( 'This site has no post categories.', 'rooster-lms' ) );
			Card::footer();
			self::intro_note();
			Card::close();
			return;
		}
		$owners = self::owner_options();
		$types  = Services::person_vocabularies()->all( Vocabulary::GROUP_TYPE );
		Card::open( self::PAGE, 'categories' );
		echo wp_kses( $notices . str_replace( '<form ', '<form id="' . self::CHOICES_FORM . '" ', AdminPost::form( 'rooster_lms_persons_import_save' ) ) . '</form>', Kses::admin() );
		$body = '';
		foreach ( self::tree( $stats ) as $row ) {
			$term   = (int) $row['term_id'];
			$choice = (array) ( $choices['categories'][ $term ] ?? array() );
			$as     = (string) ( $choice['as'] ?? 'ignore' );
			$field  = 'categories[' . $term . ']';
			$label  = 'rl-persons-cat-' . $term;
			$body  .= '<tr><th scope="row"><label for="' . esc_attr( $label ) . '">' . esc_html( str_repeat( '— ', (int) $row['depth'] ) . html_entity_decode( (string) $row['name'], ENT_QUOTES, 'UTF-8' ) ) . '</label> <span class="description">#' . esc_html( (string) $term ) . '</span></th>';
			/* translators: 1: posts in the category, 2: posts with the headline field. */
			$body .= '<td>' . esc_html( sprintf( __( '%1$s (%2$s with a headline)', 'rooster-lms' ), Format::number( (int) $row['posts'] ), Format::number( (int) $row['with_key'] ) ) ) . '</td>';
			$body .= '<td><select id="' . esc_attr( $label ) . '" name="' . esc_attr( $field . '[as]' ) . '">'
				. self::option( 'ignore', __( 'Nothing (ignored)', 'rooster-lms' ), $as )
				. self::option( 'committee', __( 'A committee', 'rooster-lms' ), $as )
				. self::option( 'owner', __( 'An owner of committees', 'rooster-lms' ), $as )
				. '</select></td>';
			$owner = (string) ( $choice['owner'] ?? ( 'owner' === $as ? 'new' : 'parent' ) );
			$body .= '<td><select name="' . esc_attr( $field . '[owner]' ) . '" aria-label="' . esc_attr__( 'Owner', 'rooster-lms' ) . '">';
			foreach ( $owners as $value => $text ) {
				$body .= str_starts_with( (string) $value, 'org:' ) ? self::option( (string) $value, $text, $owner ) : '';
			}
			$body .= self::option( 'parent', __( 'For a committee: the owner of its parent category', 'rooster-lms' ), $owner )
				. self::option( 'new', __( 'For an owner: a new organisation', 'rooster-lms' ), $owner )
				. self::option( 'site', __( 'The site', 'rooster-lms' ), $owner );
			foreach ( $owners as $value => $text ) {
				$body .= str_starts_with( (string) $value, 'org:' ) ? '' : self::option( (string) $value, $text, $owner );
			}
			$body .= '</select></td>';
			$body .= '<td><input type="text" class="' . esc_attr( Ui::input_class( 'regular-text', array( 'medium' => true ) ) ) . '" name="' . esc_attr( $field . '[name]' ) . '" value="' . esc_attr( (string) ( $choice['name'] ?? '' ) ) . '" aria-label="' . esc_attr__( 'Organisation name', 'rooster-lms' ) . '" placeholder="' . esc_attr( html_entity_decode( (string) $row['name'], ENT_QUOTES, 'UTF-8' ) ) . '" /></td>';
			$type  = (string) ( $choice['type'] ?? 'auto' );
			$body .= '<td><select name="' . esc_attr( $field . '[type]' ) . '" aria-label="' . esc_attr__( 'Committee type', 'rooster-lms' ) . '">'
				. self::option( 'auto', __( 'The type of the same name (else a new type)', 'rooster-lms' ), $type )
				. self::option( 'none', __( 'No type', 'rooster-lms' ), $type );
			foreach ( $types as $item ) {
				$body .= self::option( (string) $item->id, $item->name, $type );
			}
			$body .= '</select></td></tr>';
		}
		echo wp_kses(
			self::in_form(
				DataTable::bare(
					array(
						__( 'Category', 'rooster-lms' ),
						new Column( 'posts', __( 'Posts', 'rooster-lms' ), width: 'sm' ),
						__( 'Becomes', 'rooster-lms' ),
						__( 'Owner', 'rooster-lms' ),
						__( 'Organisation name (a new organisation)', 'rooster-lms' ),
						__( 'Committee type', 'rooster-lms' ),
					),
					$body,
					'rooster-lms-persons-import__categories'
				)
			),
			Kses::admin()
		);
		Card::footer();
		self::intro_note();
		Card::close();

		$keys = Options::meta_keys( array_column( $stats, 'term_id' ) );
		Card::open( self::PAGE, 'fields' );
		$list = '<datalist id="rl-persons-keys">';
		foreach ( $keys as $key ) {
			$list .= '<option value="' . esc_attr( $key ) . '"></option>';
		}
		$list .= '</datalist>';
		echo wp_kses(
			self::in_form(
				Card::rows_html(
					array(
					Field::row(
						__( 'Field (post meta key) holding the headline (position, affiliation)', 'rooster-lms' ),
						'<input type="text" class="' . esc_attr( Ui::input_class( 'regular-text', array( 'medium' => true ) ) ) . '" id="rooster-lms-persons-import-headline" name="headline_key" list="rl-persons-keys" value="' . esc_attr( (string) $choices['headline_key'] ) . '" />',
						__( 'Each person\'s headline comes from this field of their post (person_title by default); the list suggests the keys the posts already use.', 'rooster-lms' ),
						array( 'for' => 'rooster-lms-persons-import-headline' )
					),
					Field::row(
						__( 'Field holding a contact e-mail address (private; for privacy requests and account suggestions)', 'rooster-lms' ),
						'<input type="text" class="' . esc_attr( Ui::input_class( 'regular-text', array( 'medium' => true ) ) ) . '" id="rooster-lms-persons-import-email" name="email_key" list="rl-persons-keys" value="' . esc_attr( (string) $choices['email_key'] ) . '" />' . $list,
						__( 'Leave it empty when the posts hold no e-mail address.', 'rooster-lms' ),
						array( 'for' => 'rooster-lms-persons-import-email' )
					),
					Field::row(
						__( 'Excerpts', 'rooster-lms' ),
						Ui::check( '<input type="checkbox" name="drop_excerpt" value="1"' . checked( (bool) $choices['drop_excerpt'], true, false ) . ' />', esc_html__( 'An excerpt equal to the headline is not a summary: leave it out', 'rooster-lms' ) ),
						'',
						array(
							'id'     => 'rooster-lms-persons-import-excerpt-row',
							'layout' => 'check',
						)
					),
					Field::row(
						__( 'Accounts', 'rooster-lms' ),
						Ui::check( '<input type="checkbox" name="match_accounts" value="1"' . checked( (bool) $choices['match_accounts'], true, false ) . ' />', esc_html__( 'Suggest the user account with the same display name or e-mail address (you confirm each link below; nothing is linked automatically)', 'rooster-lms' ) ),
						'',
						array(
							'id'     => 'rooster-lms-persons-import-accounts-row',
							'layout' => 'check',
						)
					),
					Field::row(
						__( 'The persons are', 'rooster-lms' ),
						'<select id="rooster-lms-persons-import-state" name="state" class="' . esc_attr( Ui::select_class() ) . '">'
							. self::option( 'source', __( 'published when their post is published, else drafts', 'rooster-lms' ), (string) $choices['state'] )
							. self::option( 'draft', __( 'drafts, for review', 'rooster-lms' ), (string) $choices['state'] )
							. '</select>',
						__( 'A draft person stays off the site until someone publishes it.', 'rooster-lms' ),
						array( 'for' => 'rooster-lms-persons-import-state' )
					),
					)
				)
			),
			Kses::admin()
		);
		Card::footer();
		echo wp_kses(
			Ui::button(
				__( 'Save the choices', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'form' => self::CHOICES_FORM,
				)
			),
			Kses::admin()
		);
		Card::close();
	}

	private static function tree( array $stats ): array {
		$children = array();
		$ids      = array();
		foreach ( $stats as $row ) {
			$ids[ (int) $row['term_id'] ] = true;
		}
		foreach ( $stats as $row ) {
			$parent_id                = isset( $ids[ (int) $row['parent'] ] ) ? (int) $row['parent'] : 0;
			$children[ $parent_id ][] = $row;
		}
		$out  = array();
		$walk = static function ( int $parent_id, int $depth ) use ( &$walk, &$out, $children ): void {
			foreach ( $children[ $parent_id ] ?? array() as $row ) {
				$row['depth'] = $depth;
				$out[]        = $row;
				if ( $depth < 10 ) {
					$walk( (int) $row['term_id'], $depth + 1 );
				}
			}
		};
		$walk( 0, 0 );
		return $out;
	}

	private static function owner_options(): array {
		global $wpdb;
		$out = array();
		foreach ( Db::rows( 'SELECT id, name FROM %i WHERE status <> %d ORDER BY name, id LIMIT %d', Db::table( 'orgs' ), OrgStatus::DELETED->value, self::OWNERS_SHOWN ) as $row ) {
			/* translators: %s: organisation name. */
			$out[ 'org:' . (int) $row['id'] ] = sprintf( __( 'Organisation: %s', 'rooster-lms' ), (string) $row['name'] );
		}
		foreach ( Db::rows( 'SELECT c.id, MIN(t.name) AS name FROM %i c JOIN %i ct ON ct.category_id = c.id JOIN %i t ON t.term_id = ct.term_id WHERE c.taxonomy = %d GROUP BY c.id ORDER BY name, c.id LIMIT %d', Db::table( 'categories' ), Db::table( 'category_terms' ), $wpdb->terms, \RoosterLMS\Categories\CategoryTaxonomy::COURSE->value, self::OWNERS_SHOWN ) as $row ) {
			/* translators: %s: course category name. */
			$out[ 'category:' . (int) $row['id'] ] = sprintf( __( 'Course category: %s', 'rooster-lms' ), html_entity_decode( (string) $row['name'], ENT_QUOTES, 'UTF-8' ) );
		}
		return $out;
	}

	private static function option( string $value, string $text, string $current ): string {
		return '<option value="' . esc_attr( $value ) . '"' . selected( $current, $value, false ) . '>' . esc_html( $text ) . '</option>';
	}

	private function render_preview( ?ImportPreview $preview ): void {
		$start = null !== $preview && array() === $preview->blocking;
		Card::open( self::PAGE, 'preview' );
		if ( $start ) {
			echo wp_kses( str_replace( '<form ', '<form id="rooster-lms-persons-import-start" ', AdminPost::form( 'rooster_lms_persons_import_start' ) ) . '</form>', Kses::admin() );
		}
		if ( null === $preview ) {
			Card::empty_state( __( 'The preview could not be made: see the message above.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		$lines = self::summary( $preview );
		echo '<ul class="rooster-lms-persons-import__summary">';
		foreach ( $lines as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul>';
		if ( ! $start ) {
			$checks = array_column( $preview->blocking, 'check' );
			echo wp_kses( Ui::notice( in_array( 'persons_no_category', $checks, true ) ? __( 'Choose at least one category that becomes a committee or an owner, and save the choices.', 'rooster-lms' ) : __( 'The import cannot start yet:', 'rooster-lms' ) . ' ' . implode( ', ', $checks ), 'destructive' ), Kses::admin() );
			Card::close();
			return;
		}
		Card::footer();
		echo wp_kses(
			Ui::button(
				__( 'Start the import', 'rooster-lms' ),
				'primary',
				array(
					'type' => 'submit',
					'form' => 'rooster-lms-persons-import-start',
				)
			),
			Kses::admin()
		);
		Card::close();
	}

	public static function summary( ImportPreview $preview ): array {
		$c   = $preview->steps[ CommitteesStep::KEY ]->breakdown ?? array();
		$p   = $preview->steps[ PersonsStep::KEY ]->breakdown ?? array();
		$n   = static fn( array $a, string $k ): int => (int) ( $a[ $k ] ?? 0 );
		$f   = static fn( int $v ): string => Format::number( $v );
		$out = array(
			/* translators: 1: persons to create, 2: to update, 3: unchanged, 4: kept because edited in Rooster. */
			sprintf( __( 'Persons: %1$s new, %2$s updated, %3$s unchanged, %4$s kept (edited in Rooster since)', 'rooster-lms' ), $f( $n( $p, 'create' ) ), $f( $n( $p, 'update' ) ), $f( $n( $p, 'unchanged' ) ), $f( $n( $p, 'kept' ) ) ),
			/* translators: 1: committees to create, 2: to update, 3: unchanged. */
			sprintf( __( 'Committees: %1$s new, %2$s updated, %3$s unchanged', 'rooster-lms' ), $f( $n( $c, 'create' ) ), $f( $n( $c, 'update' ) ), $f( $n( $c, 'unchanged' ) ) ),
			/* translators: 1: organisations to create, 2: organisations of the same name used. */
			sprintf( __( 'Organisations: %1$s new, %2$s found by name', 'rooster-lms' ), $f( $n( $c, 'orgs_create' ) ), $f( $n( $c, 'orgs_matched' ) ) ),
			/* translators: 1: committee types to create, 2: committee types found by name. */
			sprintf( __( 'Committee types: %1$s new, %2$s found by name', 'rooster-lms' ), $f( $n( $c, 'types_create' ) ), $f( $n( $c, 'types_matched' ) ) ),
			/* translators: 1: memberships, 2: photos. */
			sprintf( __( 'Memberships to add: %1$s (without a role); photos: %2$s', 'rooster-lms' ), $f( $n( $p, 'links' ) ), $f( $n( $p, 'photos' ) ) ),
			/* translators: 1: account suggestions, 2: names matching several accounts. */
			sprintf( __( 'Account suggestions: %1$s (to confirm below after the import); %2$s match several accounts', 'rooster-lms' ), $f( $n( $p, 'suggestions' ) ), $f( $n( $p, 'ambiguous' ) ) ),
			/* translators: %s: number of names. */
			sprintf( __( 'Names to check (not exactly two words, or a title such as Dr first): %s', 'rooster-lms' ), $f( $n( $p, 'names_to_check' ) ) ),
			/* translators: 1: headlines with a role word, 2: summaries with a role word. */
			sprintf( __( '%1$s headlines and %2$s summaries contain a role word (chair, secretary, coordinator, member): set the role by hand', 'rooster-lms' ), $f( $n( $p, 'role_words_headline' ) ), $f( $n( $p, 'role_words_summary' ) ) ),
			/* translators: %s: number of excerpts. */
			sprintf( __( 'Excerpts equal to the headline, left out: %s', 'rooster-lms' ), $f( $n( $p, 'summaries_dropped' ) ) ),
			/* translators: %s: number of persons. */
			sprintf( __( 'Summaries that say something else than the headline, kept: %s (after the import, the report lists them with the reason: check which text is right)', 'rooster-lms' ), $f( $n( $p, 'summaries_differ' ) ) ),
		);
		if ( $n( $c, 'orgs_archived' ) > 0 ) {
			/* translators: %s: number of archived organisations. */
			$out[] = sprintf( __( 'Archived organisations owning committees: %s (their committees stay hidden until the organisation is restored)', 'rooster-lms' ), $f( $n( $c, 'orgs_archived' ) ) );
		}
		if ( $n( $p, 'tombstoned' ) > 0 ) {
			/* translators: %s: number of posts. */
			$out[] = sprintf( __( 'Posts whose person was deleted in Rooster, not imported again: %s', 'rooster-lms' ), $f( $n( $p, 'tombstoned' ) ) );
		}
		if ( $n( $c, 'skipped' ) > 0 ) {
			/* translators: %s: number of committees. */
			$out[] = sprintf( __( 'Committees left out (their owner is missing or was deleted): %s', 'rooster-lms' ), $f( $n( $c, 'skipped' ) ) );
		}
		return $out;
	}

	private function render_listings( ?ImportPreview $preview ): void {
		$rows = array_values( array_filter( null === $preview ? array() : ( $preview->steps[ CommitteesStep::KEY ]->details ?? array() ), static fn( array $r ): bool => 'listing' === ( $r['kind'] ?? '' ) ) );
		if ( array() === $rows ) {
			return;
		}
		$body = '';
		foreach ( $rows as $row ) {
			$post      = (int) $row['post'];
			$committee = (int) $row['committee'];
			$body     .= '<tr><td>#' . esc_html( (string) $post ) . ' ' . esc_html( get_the_title( $post ) ) . '</td><td><code>[' . esc_html( (string) $row['tag'] ) . ']</code> #' . esc_html( (string) (int) $row['term'] ) . '</td><td>'
				. ( $committee > 0 ? '<code>' . esc_html( self::replacement( $committee ) ) . '</code>' : esc_html__( 'After the import: the shortcode of the new committee', 'rooster-lms' ) )
				. '</td></tr>';
		}
		Card::open( self::PAGE, 'listings' );
		echo wp_kses( DataTable::bare( array( __( 'Page', 'rooster-lms' ), __( 'Shortcode', 'rooster-lms' ), __( 'Replace with', 'rooster-lms' ) ), $body, 'rooster-lms-persons-import__listings' ), Kses::admin() );
		Card::footer();
		$ready = array() !== array_filter( $rows, static fn( array $r ): bool => (int) $r['committee'] > 0 ) && null !== Services::imports()->completed( PersonsSource::ID );
		if ( $ready ) {
			echo wp_kses( AdminPost::form( 'rooster_lms_persons_import_replace' ) . Ui::button( __( 'Replace the old listings', 'rooster-lms' ), 'primary', array( 'type' => 'submit' ) ) . '</form>', Kses::admin() );
		}
		Card::note(
			$ready
				? __( 'Replaces each theme shortcode with the shortcode shown (the committee with the photo beside the text, stacked below 1024 px, 180 px photos with a border): in the page content, in blocks and in Elementor shortcode, text and HTML widgets; nothing else on the page changes. Undo the import to get the old listings back.', 'rooster-lms' )
				: __( 'Replace each with the Committees block (or the shortcode shown) once the import has run; the theme shortcode keeps listing the old posts until then.', 'rooster-lms' )
		);
		Card::close();
	}

	public const ACADEMY_PRESET = 'card_layout="side" stack_below="1024" columns_tablet="1" center_last_row="1" photo_size="180" photo_border_width="3" photo_border_color="#e5e7eb"';

	public static function replacement( int $committee ): string {
		return Listings::shortcode( array( $committee ) );
	}

	private function render_suggestions(): void {
		$rows = PersonsSource::suggestions( 200 );
		if ( array() === $rows ) {
			Card::open( self::PAGE, 'suggestions' );
			Card::empty_state( __( 'No suggestion is open.', 'rooster-lms' ) );
			Card::close();
			return;
		}
		$persons   = Services::person_repo()->get_many( array_column( $rows, 'person_id' ) );
		$may_list  = current_user_can( 'list_users' );
		$all_pairs = array();
		$body      = '';
		foreach ( $rows as $row ) {
			$person = $persons[ $row['person_id'] ] ?? null;
			if ( ! $person instanceof Person ) {
				continue;
			}
			$all_pairs[] = $row['person_id'] . ':' . $row['user_id'];
			$user        = $may_list ? get_userdata( $row['user_id'] ) : false;
			$account     = $user instanceof \WP_User ? $user->display_name . ' (#' . $row['user_id'] . ')' : '#' . $row['user_id'];
			$body .= '<tr><td>' . esc_html( Person::full_name( $person->given_name, $person->family_name, $person->honorific ) ) . ' <span class="description">#' . esc_html( (string) $person->id ) . '</span></td><td>' . esc_html( $account ) . '</td><td>'
				. RowActions::html( array( RowActions::link( __( 'Link', 'rooster-lms' ), RowActions::url( 'rooster_lms_persons_import_link', 0, array( 'pairs' => $row['person_id'] . ':' . $row['user_id'] ) ), false, 'link' ) ) )
				. '</td></tr>';
		}
		Card::open( self::PAGE, 'suggestions' );
		echo wp_kses(
			DataTable::bare(
				array(
					_x( 'Person', 'persons', 'rooster-lms' ),
					__( 'Account', 'rooster-lms' ),
					new Column( 'action', __( 'Action', 'rooster-lms' ), false, 'start', false, true, false, true ),
				),
				$body,
				'rooster-lms-persons-import__suggestions'
			),
			Kses::admin()
		);
		Card::footer();
		echo wp_kses(
			AdminPost::form( 'rooster_lms_persons_import_link', 0, array( 'pairs' => implode( ',', $all_pairs ) ) )
			. Ui::button( __( 'Link all the suggested accounts', 'rooster-lms' ), 'secondary', array( 'type' => 'submit' ) ) . '</form>',
			Kses::admin()
		);
		Card::note( __( 'A person linked to an account shows its photo and page on the courses the account teaches; the link grants nothing. Check each pair before linking.', 'rooster-lms' ) );
		Card::close();
	}

	public function save(): void {
		AdminPost::verify( 'rooster_lms_persons_import_save', AdminModule::IMPORT_CAP );
		Options::save(
			array(
				'categories'     => Request::posted_array( 'categories' ),
				'headline_key'   => Request::posted_text( 'headline_key' ),
				'email_key'      => Request::posted_text( 'email_key' ),
				'drop_excerpt'   => Request::posted_flag( 'drop_excerpt' ),
				'match_accounts' => Request::posted_flag( 'match_accounts' ),
				'state'          => Request::posted_key( 'state' ),
			)
		);
		Options::forget();
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( self::url( array( 'saved' => 1 ) ) ) );
		exit;
	}

	public function start(): void {
		AdminPost::verify( 'rooster_lms_persons_import_start', AdminModule::IMPORT_CAP );
		$run     = 0;
		$choices = Options::saved();
		$result  = AdminPost::attempt(
			static function () use ( $choices, &$run ): string {
				$run = Services::imports()->start( PersonsSource::ID, array( 'persons' => $choices ), AdminPost::actor() )->id;
				Services::runs()->enqueue( $run );
				return 'import_started';
			}
		);
		AdminPost::redirect( $run > 0 ? AdminModule::page_url( AdminModule::IMPORT_SLUG, array( 'run' => $run ) ) : self::url(), $result[0] );
	}

	public function replace(): void {
		AdminPost::verify( 'rooster_lms_persons_import_replace', AdminModule::IMPORT_CAP );
		$done = Listings::replace();
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( self::url( array( 'replaced' => $done['pages'] ) ) ) );
		exit;
	}

	public function link(): void {
		AdminPost::verify( 'rooster_lms_persons_import_link', AdminModule::IMPORT_CAP );
		$wanted = array();
		foreach ( explode( ',', Request::posted_text( 'pairs', 20000 ) ) as $pair ) {
			if ( preg_match( '/^(\d+):(\d+)$/', trim( $pair ), $m ) ) {
				$wanted[ $m[1] . ':' . $m[2] ] = true;
			}
		}
		$linked = self::link_pairs( array_keys( $wanted ), AdminPost::actor() );
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( self::url( array( 'linked' => $linked ) ) ) );
		exit;
	}

	public static function link_pairs( array $pairs, \RoosterLMS\Domain\Actor $actor ): int {
		$open = array();
		foreach ( PersonsSource::suggestions( 500 ) as $row ) {
			$open[ $row['person_id'] . ':' . $row['user_id'] ] = $row;
		}
		$linked = 0;
		foreach ( $pairs as $pair ) {
			$row = $open[ $pair ] ?? null;
			if ( null === $row ) {
				continue;
			}
			unset( $open[ $pair ] );
			try {
				Writer::get()->link_account( $row['person_id'], $row['user_id'], $actor );
				++$linked;
			} catch ( DomainError $e ) {
				continue;
			}
			Services::person_repo()->forget();
		}
		return $linked;
	}
}
