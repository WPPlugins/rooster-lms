<?php

namespace RoosterLMS\Admin\Tables;

use RoosterLMS\I18n\Format;
use RoosterLMS\Admin\Bulk;
use RoosterLMS\Admin\EditLanguage;
use RoosterLMS\Admin\NameFields;
use RoosterLMS\Admin\Persons\Lookup;
use RoosterLMS\Admin\Persons\PersonsPage;
use RoosterLMS\Admin\RowActions;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Persons\LinkState;
use RoosterLMS\Persons\Person;
use RoosterLMS\Persons\PersonCaps;
use RoosterLMS\Persons\PersonState;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\Persons\Vocabulary;
use RoosterLMS\UI\BulkAction;
use RoosterLMS\UI\Column;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Filter;
use RoosterLMS\UI\TablePage;
use RoosterLMS\UI\TableQuery;

defined( 'ABSPATH' ) || exit;

final class PersonsTable extends AdminTable {

	public const ID = 'admin.persons';

	public const MEMBERSHIPS_SHOWN = 2;

	private array $page = array();

	private ?array $filters = null;

	public function id(): string {
		return self::ID;
	}

	protected function slug(): string {
		return PersonsPage::SLUG;
	}

	protected function page_args(): array {
		$view = $this->view();
		return 'published' === $view ? array() : array( PersonsPage::VIEW_ARG => $view );
	}

	public function view(): string {
		if ( $this->ctx( 'noconsent' ) > 0 ) {
			return 'noconsent';
		}
		return match ( $this->ctx( 'state' ) ) {
			PersonState::DRAFT->value => 'draft',
			PersonState::ARCHIVED->value => 'archived',
			default => 'published',
		};
	}

	public static function context_of( string $view ): array {
		return match ( $view ) {
			'draft' => array( 'state' => PersonState::DRAFT->value ),
			'archived' => array( 'state' => PersonState::ARCHIVED->value ),
			'noconsent' => array( 'noconsent' => 1 ),
			default => array(),
		};
	}

	public function language(): string {
		return NameFields::multilingual() ? NameFields::language() : '';
	}

	public function columns(): array {
		return EditLanguage::with_column(
			array(
				new Column( 'photo', __( 'Photo', 'rooster-lms' ), false, 'start', true, true, false, true ),
				new Column( 'name', __( 'Name', 'rooster-lms' ), true, 'start', false ),
				new Column( 'headline', __( 'Headline', 'rooster-lms' ) ),
				new Column( 'memberships', __( 'Memberships', 'rooster-lms' ) ),
				new Column( 'specialities', __( 'Specialities', 'rooster-lms' ) ),
				new Column( 'account', __( 'Account', 'rooster-lms' ) ),
				new Column( 'state', __( 'Status', 'rooster-lms' ), width: 'sm' ),
				new Column( 'updated', __( 'Last changed', 'rooster-lms' ), true, 'start', true, false ),
			)
		);
	}

	public function default_order(): array {
		return array( 'name', 'asc' );
	}

	public function search_label(): string {
		return __( 'Search persons', 'rooster-lms' );
	}

	public function filters(): array {
		if ( null !== $this->filters ) {
			return $this->filters;
		}
		$lang       = $this->lang();
		$committees = array( '' => _x( 'Any committee', 'persons', 'rooster-lms' ) );
		foreach ( Lookup::committee_options( $lang ) as $owner => $groups ) {
			foreach ( $groups as $id => $name ) {
				$committees[ (string) $id ] = '' !== $owner ? $name . ' (' . $owner . ')' : $name;
			}
		}
		$orgs = array( '' => __( 'Any organisation', 'rooster-lms' ) );
		foreach ( Lookup::org_options( $lang ) as $id => $name ) {
			$orgs[ (string) $id ] = $name;
		}
		$tags = array( '' => __( 'Any speciality', 'rooster-lms' ) );
		foreach ( Lookup::vocab_options( Vocabulary::TAG, $lang ) as $id => $name ) {
			$tags[ (string) $id ] = $name;
		}
		$filters = array(
			new Filter( 'committee', _x( 'Committee', 'persons', 'rooster-lms' ), $committees ),
			new Filter( 'org', __( 'Organisation', 'rooster-lms' ), $orgs ),
		);
		$courses = Users::can( get_current_user_id(), PersonCaps::SITE_CAP ) ? $this->linked_courses( $lang ) : array();
		if ( array() !== $courses ) {
			$filters[] = new Filter( 'course', __( 'Course', 'rooster-lms' ), array( '' => __( 'Any course', 'rooster-lms' ) ) + $courses );
		}
		$filters[]     = new Filter( 'speciality', __( 'Speciality', 'rooster-lms' ), $tags );
		$filters[]     = new Filter(
			'account',
			__( 'Account', 'rooster-lms' ),
			array(
				''    => __( 'With or without an account', 'rooster-lms' ),
				'yes' => __( 'Linked to an account', 'rooster-lms' ),
				'no'  => __( 'No account', 'rooster-lms' ),
			)
		);
		$this->filters = $filters;
		return $filters;
	}

	public function local_filters(): array {
		return array( 'account' => array() );
	}

	public function filter_values( mixed $row ): array {
		return $row instanceof Person ? array( 'account' => array( null !== $row->user_id ? 'yes' : 'no' ) ) : array();
	}

	public function local_sorts(): array {
		$sorts = array(
			'name'    => array(
				'type' => 'text',
				'tie'  => 'dir',
			),
			'updated' => array(
				'type' => 'date',
				'tie'  => 'dir',
			),
		);
		if ( '' !== self::name_sql( $this->lang() )['family'] ) {
			unset( $sorts['name'] );
		}
		return $sorts;
	}

	public function sort_values( mixed $row ): array {
		if ( ! $row instanceof Person ) {
			return array();
		}
		return array(
			'_id'     => $row->id,
			'name'    => $row->name_key,
			'updated' => $row->updated_at,
		);
	}

	private function linked_courses( string $lang ): array {
		$ids = array_map( 'intval', Db::col( 'SELECT DISTINCT target_id FROM %i WHERE target_type = %d AND state = %d ORDER BY target_id DESC LIMIT %d', Db::table( 'person_links' ), PersonTarget::COURSE->value, LinkState::ACTIVE->value, Lookup::OPTIONS_MAX ) );
		$out = array();
		foreach ( Lookup::target_names( PersonTarget::COURSE, $ids, $lang ) as $id => $name ) {
			$out[ (string) $id ] = $name;
		}
		return $out;
	}

	public function bulk(): array {
		$view = $this->view();
		if ( 'archived' === $view ) {
			return Bulk::standard( 'archived' );
		}
		$out = array();
		if ( 'published' !== $view ) {
			$out[] = new BulkAction( PersonsPage::BULK_PUBLISH, __( 'Publish', 'rooster-lms' ) );
		}
		if ( 'draft' !== $view ) {
			$out[] = new BulkAction( PersonsPage::BULK_DRAFT, __( 'Make draft', 'rooster-lms' ) );
		}
		$out[] = new BulkAction( PersonsPage::BULK_COMMITTEE, _x( 'Add to committee…', 'persons', 'rooster-lms' ) );
		$out[] = new BulkAction( PersonsPage::BULK_TAG, __( 'Add speciality…', 'rooster-lms' ) );
		return array_merge( $out, Bulk::standard( 'active' ) );
	}

	public function bulk_fields(): array {
		return Bulk::fields( PersonsPage::BULK );
	}

	public function caption(): string {
		return _x( 'Persons', 'post type general name', 'rooster-lms' );
	}

	public function empty_text( bool $filtered ): string {
		if ( $filtered ) {
			return __( 'No persons match these filters.', 'rooster-lms' );
		}
		return match ( $this->view() ) {
			'draft' => __( 'No draft persons.', 'rooster-lms' ),
			'archived' => __( 'No archived persons.', 'rooster-lms' ),
			'noconsent' => __( 'Every person has a consent date.', 'rooster-lms' ),
			default => __( 'Add the persons your learners should know: committee members, lecturers, staff.', 'rooster-lms' ),
		};
	}

	public function table_class(): string {
		return 'rooster-lms-persons-table';
	}

	public function can_view( int $user_id, array $context ): bool {
		return self::user_can( $user_id, 'rooster_lms_pick_persons' );
	}

	private function lang(): string {
		return '' !== $this->language() ? $this->language() : Names::display_language();
	}

	public static function scope_sql(): string {
		if ( current_user_can( PersonCaps::SITE_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			return '';
		}
		$user  = get_current_user_id();
		$scope = PersonCaps::pick_scope( $user );
		if ( $scope['all'] ) {
			return '';
		}
		if ( array() === $scope['orgs'] ) {
			return ' AND 1 = 0';
		}
		$manager = OrgScope::for_user( $user );
		$edit    = array_values( array_filter( $scope['orgs'], static fn( int $id ): bool => $manager->can_manage( $id ) ) );
		$in      = static fn( array $ids ): string => implode( ',', array_map( 'intval', $ids ) );
		$sql     = ' AND ( ( p.state = ' . (int) PersonState::PUBLISHED->value . ' AND ( p.org_id IS NULL OR p.org_id IN (' . $in( $scope['orgs'] ) . ') ) )';
		if ( array() !== $edit ) {
			$sql .= ' OR p.org_id IN (' . $in( $edit ) . ')';
		}
		return $sql . ' )';
	}

	private function where( TableQuery $q, string $translated ): \RoosterLMS\Data\SqlPart {
		global $wpdb;
		$links = Db::table( 'person_links' );
		if ( 'noconsent' === $this->view() ) {
			$where = \RoosterLMS\Data\SqlPart::of( 'p.consent_at IS NULL AND p.state <> %d', PersonState::ARCHIVED->value );
		} else {
			$state = PersonState::tryFrom( $this->ctx( 'state' ) ) ?? PersonState::PUBLISHED;
			$where = \RoosterLMS\Data\SqlPart::of( 'p.state = %d', $state->value );
		}
		$committee = (int) $q->filter( 'committee' );
		if ( $committee > 0 ) {
			$where = $where->add( \RoosterLMS\Data\SqlPart::of( ' AND EXISTS ( SELECT 1 FROM %i l WHERE l.person_id = p.id AND l.target_type = %d AND l.target_id = %d AND l.state = %d )', $links, PersonTarget::COMMITTEE->value, $committee, LinkState::ACTIVE->value ) );
		}
		$org = (int) $q->filter( 'org' );
		if ( $org > 0 ) {
			$where = $where->add( \RoosterLMS\Data\SqlPart::of(
				' AND ( p.org_id = %d OR EXISTS ( SELECT 1 FROM %i l WHERE l.person_id = p.id AND l.state = %d AND ( ( l.target_type = %d AND l.target_id = %d ) OR ( l.target_type = %d AND l.target_id IN ( SELECT u.id FROM %i u WHERE u.org_id = %d ) ) OR ( l.target_type = %d AND l.target_id IN ( SELECT g.id FROM %i g WHERE g.owner_type = %d AND g.owner_id = %d ) ) ) ) )',
				$org,
				$links,
				LinkState::ACTIVE->value,
				PersonTarget::ORG->value,
				$org,
				PersonTarget::ORG_UNIT->value,
				Db::table( 'org_units' ),
				$org,
				PersonTarget::COMMITTEE->value,
				Db::table( 'person_groups' ),
				PersonTarget::ORG->value,
				$org
			) );
		}
		$course = (int) $q->filter( 'course' );
		if ( $course > 0 ) {
			$where = $where->add( \RoosterLMS\Data\SqlPart::of( ' AND EXISTS ( SELECT 1 FROM %i l WHERE l.person_id = p.id AND l.target_type = %d AND l.target_id = %d AND l.state = %d )', $links, PersonTarget::COURSE->value, $course, LinkState::ACTIVE->value ) );
		}
		$tag = (int) $q->filter( 'speciality' );
		if ( $tag > 0 ) {
			$where = $where->add( \RoosterLMS\Data\SqlPart::of( ' AND EXISTS ( SELECT 1 FROM %i m WHERE m.person_id = p.id AND m.tag_id = %d )', Db::table( 'person_tag_map' ), $tag ) );
		}
		$account = (string) $q->filter( 'account' );
		if ( 'yes' === $account ) {
			$where = $where->add( ' AND p.user_id IS NOT NULL' );
		} elseif ( 'no' === $account ) {
			$where = $where->add( ' AND p.user_id IS NULL' );
		}
		if ( '' !== $q->search ) {
			$folded = '%' . $wpdb->esc_like( Fold::fold( $q->search ) ) . '%';
			$like   = '%' . $wpdb->esc_like( $q->search ) . '%';
			$where = $where->add( '' !== $translated
				? \RoosterLMS\Data\SqlPart::of( ' AND ( p.name_key LIKE %s OR p.headline LIKE %s OR p.slug LIKE %s OR ', $folded, $like, $like )->add( $translated )->add( \RoosterLMS\Data\SqlPart::of( ' LIKE %s )', $like ) )
				: \RoosterLMS\Data\SqlPart::of( ' AND ( p.name_key LIKE %s OR p.headline LIKE %s OR p.slug LIKE %s )', $folded, $like, $like ) );
		}
		return $where->add( self::scope_sql() );
	}

	private static function name_sql( string $lang ): array {
		return \RoosterLMS\Persons\Sql::translated_names( $lang );
	}

	public function page( TableQuery $q ): TablePage {
		global $wpdb;
		$lang  = $this->lang();
		$names = self::name_sql( $lang );
		$from  = \RoosterLMS\Data\SqlPart::of( '%i p', Db::table( 'persons' ) )->add( $names['join'] );
		$where = $this->where( $q, $names['family'] );
		$dir   = 'desc' === $q->order ? 'DESC' : 'ASC';
		if ( 'updated' === $q->orderby ) {
			$order = 'p.updated_at ' . $dir . ', p.id ' . $dir;
		} elseif ( '' !== $names['family'] ) {
			$order = 'COALESCE(' . $names['family'] . ', p.family_name) ' . $dir . ', ' . ( '' !== $names['given'] ? 'COALESCE(' . $names['given'] . ', p.given_name)' : 'p.given_name' ) . ' ' . $dir . ', p.id ' . $dir;
		} else {
			$order = "p.name_key = '', p.name_key " . $dir . ', p.id ' . $dir;
		}
		$rows    = Db::rows( \RoosterLMS\Data\SqlPart::of( 'SELECT p.* FROM ' )->add( $from )->add( ' WHERE ' )->add( $where )->add( ' ORDER BY ' . $order )->add( \RoosterLMS\Data\SqlPart::of( ' LIMIT %d OFFSET %d', $q->per_page, $q->offset() ) ) );
		$persons = array();
		foreach ( $rows as $row ) {
			$person                 = Person::from_row( $row );
			$persons[ $person->id ] = $person;
		}
		$total = $this->counted( $q, count( $persons ), static fn(): int => (int) Db::value( \RoosterLMS\Data\SqlPart::of( 'SELECT COUNT(*) FROM ' )->add( $from )->add( ' WHERE ' )->add( $where ) ) );
		$this->read_page( $persons, $lang );
		return new TablePage( array_values( $persons ), $total );
	}

	private function read_page( array $persons, string $lang ): void {
		global $wpdb;
		$this->page = array(
			'lang'        => $lang,
			'parts'       => array(),
			'memberships' => array(),
			'tags'        => array(),
			'state'       => array(),
		);
		if ( array() === $persons ) {
			return;
		}
		$ids = array_keys( $persons );
		PersonCaps::prime( $ids );
		$this->page['parts'] = Lookup::person_parts( $persons, $lang );

		$scoped = Users::can( get_current_user_id(), PersonCaps::SITE_CAP ) ? \RoosterLMS\Data\SqlPart::of( '' ) : \RoosterLMS\Persons\Sql::managed_groups_where( get_current_user_id() );
		$rows   = Db::rows(
			\RoosterLMS\Data\SqlPart::of(
				'SELECT l.person_id, l.role_id, l.label, l.ends_on, g.id AS group_id, g.name AS group_name, r.name AS role_name FROM %i l JOIN %i g ON g.id = l.target_id LEFT JOIN %i r ON r.id = l.role_id WHERE l.target_type = %d AND l.state = %d AND g.state IN (1, 2)',
				Db::table( 'person_links' ),
				Db::table( 'person_groups' ),
				Db::table( 'person_roles' ),
				PersonTarget::COMMITTEE->value,
				LinkState::ACTIVE->value
			)->add( \RoosterLMS\Data\SqlPart::and_in( 'l.person_id', $ids ) )->add( $scoped )->add( ' ORDER BY l.person_id, g.owner_type, g.owner_id, g.position, l.position' )
		);
		$groups = array();
		$roles  = array();
		foreach ( $rows as $row ) {
			$groups[ (int) $row['group_id'] ] = (string) $row['group_name'];
			if ( (int) $row['role_id'] > 0 ) {
				$roles[ (int) $row['role_id'] ] = (string) $row['role_name'];
			}
		}
		if ( ! Strings::writes_stored( $lang ) ) {
			$groups = array() === $groups ? array() : Services::strings()->translate_many( TextObject::PERSON_GROUP, $groups, $lang );
			$roles  = array() === $roles ? array() : Services::strings()->translate_many( TextObject::PERSON_ROLE, $roles, $lang );
		}
		$today = wp_date( 'Y-m-d' );
		foreach ( $rows as $row ) {
			if ( null !== $row['ends_on'] && (string) $row['ends_on'] < $today ) {
				continue;
			}
			$role  = '' !== (string) $row['label'] ? (string) $row['label'] : (string) ( $roles[ (int) $row['role_id'] ] ?? '' );
			$group = (string) ( $groups[ (int) $row['group_id'] ] ?? $row['group_name'] );
			$this->page['memberships'][ (int) $row['person_id'] ][] = '' !== $role ? $role . ' · ' . $group : $group;
		}

		$tags  = Db::rows( \RoosterLMS\Data\SqlPart::of( 'SELECT m.person_id, t.id, t.name FROM %i m JOIN %i t ON t.id = m.tag_id WHERE 1 = 1', Db::table( 'person_tag_map' ), Db::table( 'person_tags' ) )->add( \RoosterLMS\Data\SqlPart::and_in( 'm.person_id', $ids ) )->add( ' ORDER BY m.person_id, m.position, t.position' ) );
		$names = array();
		foreach ( $tags as $row ) {
			$names[ (int) $row['id'] ] = (string) $row['name'];
		}
		if ( array() !== $names && ! Strings::writes_stored( $lang ) ) {
			$names = Services::strings()->translate_many( TextObject::PERSON_TAG, $names, $lang );
		}
		foreach ( $tags as $row ) {
			$this->page['tags'][ (int) $row['person_id'] ][] = (string) ( $names[ (int) $row['id'] ] ?? $row['name'] );
		}

		$photos = array_values( array_filter( array_map( static fn( Person $p ): int => (int) $p->photo_id, $persons ) ) );
		if ( array() !== $photos ) {
			_prime_post_caches( $photos, false, true );
		}

		$stored = array();
		foreach ( $persons as $id => $person ) {
			$stored[ $id ] = $person->family_name;
		}
		$this->page['state'] = EditLanguage::state( TextObject::PERSON, $stored );
	}

	public function search_text( mixed $row ): string {
		unset( $row );
		return '';
	}

	public function row( mixed $row ): string {
		if ( ! $row instanceof Person ) {
			return '';
		}
		$parts  = $this->page['parts'][ $row->id ] ?? array(
			'given_name'  => $row->given_name,
			'family_name' => $row->family_name,
			'honorific'   => $row->honorific,
			'headline'    => $row->headline,
		);
		$name   = Person::full_name( $parts['given_name'], $parts['family_name'], $parts['honorific'] );
		$edit   = PersonsPage::edit_url( $row->id );
		$can    = current_user_can( 'rooster_lms_edit_person', $row->id ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- PE meta capability (Persons\PersonCaps).
		$title  = $can
			? '<strong><a class="row-title" href="' . esc_url( EditLanguage::link( $edit ) ) . '">' . esc_html( $name ) . '</a></strong>'
			: '<strong>' . esc_html( $name ) . '</strong>';
		$title .= '<br /><span class="rooster-lms-muted rooster-lms-persons__slug" dir="ltr">' . esc_html( $row->slug ) . '</span>';

		$memberships = $this->page['memberships'][ $row->id ] ?? array();
		$shown       = array_slice( $memberships, 0, self::MEMBERSHIPS_SHOWN );
		$more        = count( $memberships ) - count( $shown );
		$member_html = array() === $shown ? '<span class="rooster-lms-muted">—</span>' : implode( '<br />', array_map( 'esc_html', $shown ) );
		if ( $more > 0 ) {
			$member_html .= ' ' . ( \RoosterLMS\UI\Ui::kit_badge( '+' . number_format_i18n( $more ), 'secondary' ) ?? '<span class="rooster-lms-badge rooster-lms-badge--secondary">' . esc_html( '+' . number_format_i18n( $more ) ) . '</span>' );
		}
		$tags     = $this->page['tags'][ $row->id ] ?? array();
		$tag_html = array() === $tags ? '<span class="rooster-lms-muted">—</span>' : implode( ' ', array_map( static fn( string $t ): string => \RoosterLMS\UI\Ui::kit_badge( $t, 'secondary' ) ?? '<span class="rooster-lms-badge rooster-lms-badge--outline">' . esc_html( $t ) . '</span>', $tags ) );

		$account = '<span class="rooster-lms-muted">—</span>';
		if ( null !== $row->user_id ) {
			$label   = sprintf( /* translators: %d: user ID. */ __( 'Account #%d', 'rooster-lms' ), $row->user_id );
			$icon    = \RoosterLMS\UI\Ui::kit_markup() && class_exists( '\Rooster\Admin\Icons' ) ? \Rooster\Admin\Icons::svg( 'user', 16 ) : '';
			$icon    = '' !== $icon ? $icon : '<span class="dashicons dashicons-admin-users" aria-hidden="true"></span>';
			$account = current_user_can( 'edit_user', $row->user_id )
				? '<a href="' . esc_url( get_edit_user_link( $row->user_id ) ) . '">' . $icon . ' ' . esc_html( $label ) . '</a>'
				: $icon . ' ' . esc_html( $label );
		}
		$state = esc_html( Lookup::state_label( $row->state ) );
		if ( null === $row->consent_at ) {
			$state .= '<br /><span class="rooster-lms-muted">' . esc_html__( 'No consent date', 'rooster-lms' ) . '</span>';
		}
		if ( ! $row->has_page() ) {
			$state .= '<br /><span class="rooster-lms-muted">' . esc_html__( 'No page', 'rooster-lms' ) . '</span>';
		} elseif ( $row->noindex() ) {
			$state .= '<br /><span class="rooster-lms-muted">' . esc_html__( 'Hidden from search engines', 'rooster-lms' ) . '</span>';
		}
		$headline = '' !== $parts['headline'] ? esc_html( $parts['headline'] ) : '<span class="rooster-lms-muted">—</span>';
		return sprintf(
			'<tr data-person="%1$d" data-state="%2$s" data-rl-text="%14$s">%3$s<td class="rooster-lms-persons__photo-cell">%4$s</td><td>%5$s%6$s</td>%7$s<td>%8$s</td><td>%9$s</td><td>%10$s</td><td>%11$s</td><td>%12$s</td><td>%13$s</td></tr>',
			(int) $row->id,
			esc_attr( $row->state->slug() ),
			/* translators: %s: a person's name. */
			DataTable::check_cell( $row->id, sprintf( __( 'Select %s', 'rooster-lms' ), $name ) ),
			self::photo_html( $row, $parts ),
			$title,
			RowActions::html( $can ? PersonsPage::row_actions( $row, $name ) : array() ),
			EditLanguage::cell( $this->page['state'], $row->id, $edit ),
			$headline,
			$member_html,
			$tag_html,
			$account,
			$state,
			esc_html( '' !== $row->updated_at ? Format::date( $row->updated_at ) : '' ),
			esc_attr( $this->search_text( $row ) )
		);
	}

	public static function photo_html( Person $person, array $parts ): string {
		if ( null !== $person->photo_id ) {
			$img = wp_get_attachment_image(
				$person->photo_id,
				array( 40, 40 ),
				false,
				array(
					'alt'     => '',
					'class'   => 'rooster-lms-persons__thumb',
					'loading' => 'lazy',
				)
			);
			if ( '' !== $img ) {
				return $img;
			}
		}
		if ( null !== $person->user_id ) {
			$local = \RoosterLMS\UI\Avatar::local_url( (int) $person->user_id, 40 );
			if ( '' !== $local ) {
				return '<img alt="" src="' . esc_url( $local ) . '" class="rooster-lms-persons__thumb" width="40" height="40" loading="lazy" />';
			}
		}
		$initials = mb_strtoupper( mb_substr( (string) ( $parts['given_name'] ?? '' ), 0, 1 ) . mb_substr( (string) ( $parts['family_name'] ?? '' ), 0, 1 ) );
		return '<span class="rooster-lms-persons__initials" aria-hidden="true">' . esc_html( $initials ) . '</span>';
	}

	public static function view_counts(): array {
		global $wpdb;
		$scope = self::scope_sql();
		$out   = array();
		foreach ( Db::rows( \RoosterLMS\Data\SqlPart::of( 'SELECT p.state, COUNT(*) AS n FROM %i p WHERE 1 = 1', Db::table( 'persons' ) )->add( $scope . ' GROUP BY p.state' ) ) as $row ) {
			$out[ (int) $row['state'] ] = (int) $row['n'];
		}
		$out['noconsent'] = (int) Db::value( \RoosterLMS\Data\SqlPart::of( 'SELECT COUNT(*) FROM %i p WHERE p.consent_at IS NULL AND p.state <> %d', Db::table( 'persons' ), PersonState::ARCHIVED->value )->add( $scope ) );
		return $out;
	}
}
