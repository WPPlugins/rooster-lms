<?php

namespace RoosterLMS\Persons\Render;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\StaffRole;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Persons\ApparentRoot;
use RoosterLMS\Persons\GroupState;
use RoosterLMS\Persons\JsonLd;
use RoosterLMS\Persons\LinkState;
use RoosterLMS\Persons\Person;
use RoosterLMS\Persons\PersonGroup;
use RoosterLMS\Persons\PersonFile;
use RoosterLMS\Persons\PersonLink;
use RoosterLMS\Persons\PersonTarget;
use RoosterLMS\Persons\TextPosts;
use RoosterLMS\Persons\Urls;

defined( 'ABSPATH' ) || exit;

final class Profile {

	public static function html( Person $person, Query $q, array $a, bool $own_page ): string {
		$base  = 'rooster-lms-person-profile';
		$files = ! empty( $a['showFiles'] ) ? ( Services::person_repo()->files_of( array( $person->id ) )[ $person->id ] ?? array() ) : array();
		self::prime( $person, $files, $a );
		$links = self::links( $person->id, $q );
		self::prime_texts( $person, $q, $a, $files, $links );
		$q->load_person(
			$person,
			array(
				'photoShape'       => 'none',
				'showSpecialities' => ! empty( $a['showSpecialities'] ),
			)
		);
		$name  = $q->names( array( $person->id ) )[ $person->id ];
		$full  = Person::full_name( $name['given_name'], $name['family_name'] );
		$level = max( 1, min( 6, (int) $a['headingLevel'] ) );
		$sub   = min( 6, $level + 1 );
		$text  = ( ! empty( $a['showSummary'] ) || ! empty( $a['showCv'] ) ) ? $q->load_text( $person->id ) : null;
		$facts = self::facts( $person, $q, $a, $files, $links );
		$photo = ! empty( $a['showPhoto'] ) ? Presentation::photo( $person, $a, Presentation::initials( $name['given_name'], $name['family_name'] ), 'rooster-lms-persons' ) : '';
		$lang  = '' !== $name['lang'] ? Markup::lang_attr( $name['lang'], $q->lang ) : '';
		$honor = ! empty( $a['showHonorific'] ) && '' !== $name['honorific'] ? '<span class="rooster-lms-persons__honorific">' . esc_html( $name['honorific'] ) . '</span> ' : '';
		$head  = '<h' . $level . ' class="' . esc_attr( $base . '__name' ) . '"' . $lang . '>' . $honor . esc_html( $full ) . '</h' . $level . '>';
		if ( ! empty( $a['showHeadline'] ) && '' !== trim( $name['headline'] ) ) {
			$hl_lang = '' !== ( $name['hl_lang'] ?? '' ) ? Markup::lang_attr( $name['hl_lang'], $q->lang ) : '';
			$head   .= '<p class="' . esc_attr( $base . '__headline' ) . '"' . $hl_lang . '>' . esc_html( $name['headline'] ) . '</p>';
		}
		$summary = null !== $text && ! empty( $a['showSummary'] ) ? trim( $text['summary'] ) : '';
		if ( '' !== $summary && ! Card::same_text( $summary, $name['headline'] ) ) {
			$words = (int) $a['summaryWords'];
			$head .= '<p class="' . esc_attr( $base . '__summary' ) . '"' . Markup::lang_attr( (string) ( $text['summary_lang'] ?? $text['lang'] ), $q->lang ) . '>' . esc_html( $words > 0 ? wp_trim_words( $summary, $words, '…' ) : $summary ) . '</p>';
		}
		if ( ! empty( $a['showSpecialities'] ) ) {
			$head .= Card::specialities( $q->specialities( $person->id ), 'rooster-lms-persons' );
		}
		if ( ! empty( $a['showLinks'] ) ) {
			$head .= Card::links( $person->links, $full, $own_page, true, 'rooster-lms-persons' );
		}
		$html = '<header class="' . esc_attr( $base . '__header' ) . '">' . $photo . '<div class="' . esc_attr( $base . '__intro' ) . '">' . $head . '</div></header>';
		if ( ! empty( $a['showMemberships'] ) ) {
			$html .= self::memberships( $facts, $sub, ! empty( $a['showFormer'] ), $base );
		}
		if ( ! empty( $a['showContributions'] ) && array() !== $facts['contributions'] ) {
			$items = '';
			foreach ( $facts['contributions'] as $c ) {
				$items .= '<li><a href="' . esc_url( $c['url'] ) . '"' . Markup::lang_attr( $c['lang'], $q->lang ) . '>' . esc_html( $c['title'] ) . '</a>' . ( array() !== $c['roles'] ? ' <span class="' . esc_attr( $base . '__role' ) . '">— ' . esc_html( implode( ', ', $c['roles'] ) ) . '</span>' : '' ) . '</li>';
			}
			$html .= self::section( 'contributions', __( 'Teaches and contributes', 'rooster-lms' ), $sub, '<ul class="' . esc_attr( $base . '__contributions' ) . '" role="list">' . $items . '</ul>', $base );
		}
		if ( ! empty( $a['showCv'] ) && null !== $text && '' !== trim( $text['cv'] ) ) {
			$cv    = '<div class="' . esc_attr( $base . '__cv' ) . '"' . Markup::lang_attr( (string) ( $text['cv_lang'] ?? $text['lang'] ), $q->lang ) . '>' . wp_kses( $text['cv'], TextPosts::allowed_html(), array( 'http', 'https', 'mailto' ) ) . '</div>';
			$html .= self::section( 'cv', __( 'Biography', 'rooster-lms' ), $sub, $cv, $base );
		}
		if ( ! empty( $a['showFiles'] ) && array() !== $facts['files'] ) {
			$items = '';
			foreach ( $facts['files'] as $file ) {
				$meta   = implode( ', ', array_filter( array( $file['type'], $file['size'] ) ) );
				$items .= '<li><a href="' . esc_url( $file['url'] ) . '">' . esc_html( $file['title'] ) . '</a>' . ( '' !== $meta ? ' <span class="' . esc_attr( $base . '__file-meta' ) . '">(' . esc_html( $meta ) . ')</span>' : '' ) . '</li>';
			}
			$html .= self::section( 'files', __( 'Files', 'rooster-lms' ), $sub, '<ul class="' . esc_attr( $base . '__files' ) . '" role="list">' . $items . '</ul>', $base );
		}
		if ( $own_page ) {
			JsonLd::queue( $person, $q, $facts, $text );
		}
		return '<article class="' . esc_attr( $base ) . '">' . $html . '</article>';
	}

	private static function section( string $key, string $title, int $level, string $body, string $base ): string {
		$id = Sections::ID_TOKEN . '-' . $key;
		return '<section class="' . esc_attr( $base . '__section ' . $base . '__section--' . $key ) . '" aria-labelledby="' . esc_attr( $id ) . '">' . Sections::heading( $level, $title, $base . '__title', $id ) . $body . '</section>';
	}

	private static function memberships( array $facts, int $level, bool $show_former, string $base ): string {
		$list = static function ( array $buckets ) use ( $base ): string {
			$html = '';
			foreach ( $buckets as $bucket ) {
				$lines = '';
				foreach ( $bucket['lines'] as $line ) {
					$lines .= '<li>' . $line . '</li>';
				}
				$html .= '' === $bucket['title']
					? $lines
					: '<li><span class="' . esc_attr( $base . '__org' ) . '">' . $bucket['title'] . '</span><ul role="list">' . $lines . '</ul></li>';
			}
			return '' === $html ? '' : '<ul class="' . esc_attr( $base . '__memberships' ) . '" role="list">' . $html . '</ul>';
		};
		$body = $list( $facts['memberships']['current'] );
		if ( $show_former && array() !== $facts['memberships']['former'] ) {
			\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::UI_ACCORDION );
			$body .= '<details class="' . esc_attr( $base . '__former' ) . ' rooster-lms-acc"><summary>' . esc_html__( 'Former memberships', 'rooster-lms' ) . '</summary>' . $list( $facts['memberships']['former'] ) . '</details>';
		}
		return '' === $body ? '' : self::section( 'memberships', __( 'Member of', 'rooster-lms' ), $level, $body, $base );
	}

	private static function prime( Person $person, array $files, array $a ): void {
		$ids = array();
		if ( ! empty( $a['showPhoto'] ) && 'none' !== $a['photoShape'] && null !== $person->photo_id ) {
			$ids[] = $person->photo_id;
		}
		foreach ( $files as $file ) {
			if ( null !== $file->attachment_id ) {
				$ids[] = $file->attachment_id;
			}
		}
		if ( array() !== $ids ) {
			_prime_post_caches( array_values( array_unique( $ids ) ), false, true );
		}
		if ( ! empty( $a['showPhoto'] ) && null === $person->photo_id && null !== $person->user_id ) {
			cache_users( array( $person->user_id ) );
		}
	}

	private static function prime_texts( Person $person, Query $q, array $a, array $files, array $links ): void {
		if ( $q->is_default ) {
			return;
		}
		$q->add_person( $person );
		$visible = ApparentRoot::visible( $links );
		$sets    = array( array( TextObject::PERSON, $q->name_defaults( array( $person->id ) ) ) );
		if ( ! empty( $a['showSpecialities'] ) ) {
			$sets[] = array( \RoosterLMS\Persons\Vocabulary::TAG->text_object(), Query::single_field( $q->tags_of( array( $person->id ) )[ $person->id ] ?? array() ) );
		}
		$sets   = array_merge( $sets, $q->link_text_sets( $visible ) );
		$groups = array();
		$units  = array();
		$orgs   = array();
		foreach ( $visible as $link ) {
			$group = PersonTarget::COMMITTEE === $link->target_type ? $q->group( $link->target_id ) : null;
			if ( null !== $group ) {
				$groups[ $group->id ] = array( 'name' => $group->name );
			}
			$type = null !== $group ? $group->owner() : $link->target_type;
			$id   = null !== $group ? $group->owner_id : $link->target_id;
			if ( PersonTarget::ORG_UNIT === $type ) {
				$units[] = $id;
			} elseif ( PersonTarget::ORG === $type ) {
				$orgs[] = $id;
			}
		}
		$unit_names = array();
		foreach ( array() === $units ? array() : Services::org_unit_repo()->get_many( $units ) as $unit ) {
			$orgs[] = (int) $unit->org_id;
			if ( $unit->is_active() && ! $unit->is_root() ) {
				$unit_names[ $unit->id ] = $unit->name;
			}
		}
		$org_names = array();
		foreach ( array() === $orgs ? array() : Services::org_repo()->get_many( $orgs ) as $org ) {
			$org_names[ $org->id ] = $org->name;
		}
		$titles = array();
		foreach ( $files as $file ) {
			if ( '' !== $file->title ) {
				$titles[ $file->id ] = $file->title;
			}
		}
		$sets[] = array( TextObject::PERSON_GROUP, $groups );
		$sets[] = array( TextObject::ORG, Query::single_field( $org_names ) );
		$sets[] = array( TextObject::LOCATION, Query::single_field( $unit_names ) );
		$sets[] = array( TextObject::PERSON_FILE, Query::single_field( $titles ) );
		$q->prime_texts( $sets );
	}

	public static function facts( Person $person, Query $q, array $a, array $files = array(), ?array $links = null ): array {
		$links       = ApparentRoot::visible( $links ?? self::links( $person->id, $q ) );
		$out         = array(
			'memberships'   => array(
				'current' => array(),
				'former'  => array(),
				'roles'   => array(),
			),
			'contributions' => array(),
			'files'         => array(),
		);
		$memberships = array();
		$contributes = array();
		foreach ( $links as $link ) {
			$current = $link->is_current( $q->today );
			$former  = $link->is_former( $q->today ) && ( null === $link->starts_on || $link->starts_on <= $q->today );
			if ( ! $current && ! $former ) {
				continue;
			}
			if ( in_array( $link->target_type, array( PersonTarget::COURSE, PersonTarget::LESSON ), true ) ) {
				if ( $current ) {
					$contributes[] = $link;
				}
				continue;
			}
			if ( PersonTarget::COMMITTEE === $link->target_type && GroupState::ACTIVE !== ( $q->group( $link->target_id )?->state ) ) {
				continue;
			}
			$memberships[] = $link;
		}
		if ( ! empty( $a['showMemberships'] ) || is_singular() ) {
			$out['memberships'] = self::membership_buckets( $memberships, $q );
		}
		if ( ! empty( $a['showContributions'] ) ) {
			$out['contributions'] = self::contributions( $person, $contributes, $q );
		}
		if ( ! empty( $a['showFiles'] ) ) {
			$out['files'] = self::files( $files, $q );
		}
		return $out;
	}

	private static function links( int $person_id, Query $q ): array {
		$rows  = PagePerson::link_rows( $person_id );
		$roles = array();
		$out   = array();
		foreach ( $rows as $row ) {
			$link = PersonLink::from_row( $row );
			if ( null === $link ) {
				continue;
			}
			if ( $link->role_id > 0 && null !== $row['rl_role_name'] ) {
				$roles[ $link->role_id ] = array(
					'name' => (string) $row['rl_role_name'],
					'rank' => (int) $row['rl_role_rank'],
				);
			}
			if ( null !== $row['g_id'] ) {
				$q->add_group(
					PersonGroup::from_row(
						array(
							'id'         => $row['g_id'],
							'slug'       => $row['g_slug'],
							'type_id'    => $row['g_type_id'],
							'owner_type' => $row['g_owner_type'],
							'owner_id'   => $row['g_owner_id'],
							'page_id'    => $row['g_page_id'],
							'name'       => $row['g_name'],
							'html'       => $row['g_html'],
							'position'   => $row['g_position'],
							'state'      => $row['g_state'],
						)
					)
				);
			} elseif ( PersonTarget::COMMITTEE === $link->target_type ) {
				continue;
			}
			$out[] = $link;
		}
		$q->add_roles( $roles );
		return $out;
	}

	private static function membership_buckets( array $links, Query $q ): array {
		$unit_ids = array();
		$org_ids  = array();
		$other    = array();
		foreach ( $links as $link ) {
			$owner = PersonTarget::COMMITTEE === $link->target_type ? $q->group( $link->target_id ) : null;
			$type  = null !== $owner ? $owner->owner() : $link->target_type;
			$id    = null !== $owner ? $owner->owner_id : $link->target_id;
			if ( PersonTarget::ORG_UNIT === $type ) {
				$unit_ids[] = $id;
			} elseif ( PersonTarget::ORG === $type ) {
				$org_ids[] = $id;
			} elseif ( null !== $type && PersonTarget::COMMITTEE !== $type ) {
				$other[] = array( $type, $id );
			}
		}
		$units = array() === $unit_ids ? array() : Services::org_unit_repo()->get_many( $unit_ids );
		foreach ( $units as $unit ) {
			$org_ids[] = (int) $unit->org_id;
		}
		$orgs       = array() === $org_ids ? array() : Services::org_repo()->get_many( $org_ids );
		$names      = $q->target_names(
			array_merge(
				array_map( static fn( int $id ): array => array( PersonTarget::ORG, $id ), array_keys( array_filter( $orgs, static fn( $o ): bool => $o->is_active() ) ) ),
				array_map( static fn( $u ): array => array( PersonTarget::ORG_UNIT, (int) $u->id ), array_values( array_filter( $units, static fn( $u ): bool => $u->is_active() && ! $u->is_root() ) ) ),
				$other
			)
		);
		$committees = array();
		foreach ( $links as $link ) {
			if ( PersonTarget::COMMITTEE === $link->target_type ) {
				$committees[] = $link->target_id;
			}
		}
		$group_names = $q->group_names( $committees );
		$q->link_names( $links );
		$hidden_orgs = null !== ApparentRoot::node() ? array_flip( \RoosterLMS\Orgs\ApparentRoot::orgs_above() ) : array();
		$buckets     = array(
			'current' => array(),
			'former'  => array(),
		);
		$roles       = array();
		foreach ( $links as $link ) {
			$group  = PersonTarget::COMMITTEE === $link->target_type ? $q->group( $link->target_id ) : null;
			$type   = null !== $group ? $group->owner() : $link->target_type;
			$id     = null !== $group ? $group->owner_id : $link->target_id;
			$org_id = 0;
			$path   = array();
			if ( PersonTarget::ORG === $type ) {
				$org_id = $id;
			} elseif ( PersonTarget::ORG_UNIT === $type && isset( $units[ $id ] ) ) {
				$org_id = (int) $units[ $id ]->org_id;
				if ( ! $units[ $id ]->is_active() ) {
					continue;
				}
				if ( isset( $names[ PersonTarget::ORG_UNIT->value . ':' . $id ] ) ) {
					$path[] = esc_html( $names[ PersonTarget::ORG_UNIT->value . ':' . $id ] );
				}
			} elseif ( null !== $type && PersonTarget::COMMITTEE !== $type && isset( $names[ $type->value . ':' . $id ] ) && null === $group ) {
				$path[] = esc_html( $names[ $type->value . ':' . $id ] );
			}
			if ( $org_id > 0 && ! ( $orgs[ $org_id ] ?? null )?->is_active() ) {
				continue;
			}
			$org_name = $org_id > 0 ? (string) ( $names[ PersonTarget::ORG->value . ':' . $org_id ] ?? '' ) : '';
			if ( $org_id > 0 && isset( $hidden_orgs[ $org_id ] ) ) {
				$org_name = '';
			}
			if ( null !== $group ) {
				$name   = (string) ( $group_names[ $group->id ] ?? $group->name );
				$url    = Urls::committee( $group, $q->lang );
				$glang  = Markup::lang_attr( $q->group_lang( $group->id ), $q->lang );
				$path[] = '' !== $url ? '<a href="' . esc_url( $url ) . '"' . $glang . '>' . esc_html( $name ) . '</a>' : ( '' !== $glang ? '<span' . $glang . '>' . esc_html( $name ) . '</span>' : esc_html( $name ) );
				if ( null !== $type && PersonTarget::ORG !== $type && PersonTarget::ORG_UNIT !== $type && isset( $names[ $type->value . ':' . $id ] ) ) {
					array_unshift( $path, esc_html( $names[ $type->value . ':' . $id ] ) );
				}
			}
			$badges = $q->badges( array( $link ) );
			$line   = implode( ' › ', $path );
			$role   = array() !== $badges ? $badges[0] : '';
			$text   = ( '' !== $line ? $line : '' ) . ( '' !== $role ? ( '' !== $line ? ' — ' : '' ) . '<span class="rooster-lms-person-profile__role">' . esc_html( $role ) . '</span>' : '' );
			$when   = $link->is_current( $q->today ) ? 'current' : 'former';
			if ( 'former' === $when ) {
				$text .= ' <span class="rooster-lms-person-profile__term">(' . self::years( $link ) . ')</span>';
			}
			$key = $org_id > 0 ? 'org:' . $org_id : 'none';
			if ( ! isset( $buckets[ $when ][ $key ] ) ) {
				$buckets[ $when ][ $key ] = array(
					'title' => esc_html( $org_name ),
					'lines' => array(),
				);
			}
			if ( '' !== $text ) {
				$buckets[ $when ][ $key ]['lines'][] = $text;
			} elseif ( '' === $org_name ) {
				continue;
			}
			$roles[] = array(
				'current'   => 'current' === $when,
				'org'       => $org_name,
				'org_url'   => '',
				'committee' => null !== $group ? (string) ( $group_names[ $group->id ] ?? $group->name ) : '',
				'url'       => null !== $group ? Urls::committee( $group, $q->lang ) : '',
				'role'      => $role,
				'start'     => $link->starts_on,
				'end'       => $link->ends_on,
			);
		}
		foreach ( array( 'current', 'former' ) as $when ) {
			uksort( $buckets[ $when ], static fn( string $x, string $y ): int => ( 'none' === $x ? 0 : 1 ) <=> ( 'none' === $y ? 0 : 1 ) );
			$buckets[ $when ] = array_values(
				array_filter(
					$buckets[ $when ],
					static fn( array $b ): bool => array() !== $b['lines'] || '' !== $b['title']
				)
			);
		}
		$buckets['roles'] = $roles;
		return $buckets;
	}

	private static function years( PersonLink $link ): string {
		$time = static fn( string $ymd ): string => '<time datetime="' . esc_attr( $ymd ) . '">' . esc_html( substr( $ymd, 0, 4 ) ) . '</time>';
		if ( null === $link->ends_on ) {
			return '';
		}
		if ( null === $link->starts_on ) {
			/* translators: %s: the year a term ended. */
			return sprintf( esc_html__( 'until %s', 'rooster-lms' ), $time( $link->ends_on ) );
		}
		return $time( $link->starts_on ) . '–' . $time( $link->ends_on );
	}

	private static function contributions( Person $person, array $links, Query $q ): array {
		$courses = array();
		$lessons = array();
		foreach ( $links as $link ) {
			$badges = $q->badges( array( $link ) );
			if ( PersonTarget::COURSE === $link->target_type ) {
				$courses[ $link->target_id ] = array_merge( $courses[ $link->target_id ] ?? array(), $badges );
			} else {
				$lessons[ $link->target_id ] = array_merge( $lessons[ $link->target_id ] ?? array(), $badges );
			}
		}
		if ( null !== $person->user_id ) {
			$staff = Services::course_staff();
			foreach ( $staff->course_ids_of( $person->user_id ) as $course_id ) {
				$role                    = $staff->role_of( $person->user_id, (int) $course_id );
				$courses[ $course_id ][] = null === $role ? StaffRole::INSTRUCTOR->label() : $role->label();
			}
		}
		$viewer = Services::visibility()->viewer( get_current_user_id() );
		$out    = array();
		$placed = array() === $lessons ? array() : Services::curriculum_repo()->placements_for_units( array_keys( $lessons ) );
		$need   = array_keys( $courses );
		foreach ( $placed as $items ) {
			foreach ( $items as $item ) {
				$need[] = $item->course_id;
			}
		}
		$known    = self::course_posts( array_values( array_unique( $need ) ), $q->lang );
		$listable = array();
		foreach ( Services::course_repo()->get_many( array_keys( $known ) ) as $id => $course ) {
			$listable[ $id ] = Services::visibility()->can_list_course( $viewer, $course ) && ! ApparentRoot::above( PersonTarget::COURSE, $id );
		}
		foreach ( $courses as $course_id => $roles ) {
			if ( empty( $listable[ $course_id ] ) || ! isset( $known[ $course_id ] ) ) {
				continue;
			}
			$out[] = array(
				'title' => $known[ $course_id ]['title'],
				'url'   => $known[ $course_id ]['url'],
				'lang'  => $known[ $course_id ]['lang'],
				'roles' => array_values( array_unique( $roles ) ),
			);
		}
		if ( array() !== $lessons ) {
			$posts = self::object_posts( ObjectType::UNIT, array_keys( $lessons ), $q->lang );
			foreach ( $lessons as $unit_id => $roles ) {
				$ok = false;
				foreach ( $placed[ $unit_id ] ?? array() as $item ) {
					$ok = $ok || ! empty( $listable[ $item->course_id ] );
				}
				if ( ! $ok || ! isset( $posts[ $unit_id ] ) ) {
					continue;
				}
				$out[] = array(
					'title' => $posts[ $unit_id ]['title'],
					'url'   => $posts[ $unit_id ]['url'],
					'lang'  => $posts[ $unit_id ]['lang'],
					'roles' => array_values( array_unique( $roles ) ),
				);
			}
		}
		return $out;
	}

	private static function course_posts( array $ids, string $lang ): array {
		return self::object_posts( ObjectType::COURSE, $ids, $lang );
	}

	private static function object_posts( ObjectType $type, array $ids, string $lang ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$table   = ObjectType::COURSE === $type ? Db::table( 'courses' ) : Db::table( 'units' );
		$rows    = Db::rows(
			SqlPart::of(
				'SELECT o.*, op.object_id AS rl_object, op.post_id AS rl_post, op.lang AS rl_lang FROM %i op JOIN %i o ON o.id = op.object_id JOIN %i p ON p.ID = op.post_id AND p.post_status = %s WHERE op.object_type = %d',
				Db::table( 'object_posts' ),
				$table,
				$wpdb->posts,
				'publish',
				$type->value
			)->add( SqlPart::and_in( 'op.object_id', $ids ) )->add( SqlPart::of( ' AND o.state = %d', \RoosterLMS\Content\ObjectState::ACTIVE->value ) )
		);
		$by      = array();
		$objects = array();
		foreach ( $rows as $row ) {
			$object                                    = (int) $row['rl_object'];
			$by[ $object ][ (string) $row['rl_lang'] ] = (int) $row['rl_post'];
			if ( (int) $row['home_post_id'] === (int) $row['rl_post'] ) {
				$by[ $object ]['@home'] = (int) $row['rl_post'];
			}
			unset( $row['rl_object'], $row['rl_post'], $row['rl_lang'] );
			$objects[ $object ] = $row;
		}
		if ( ObjectType::COURSE === $type && array() !== $objects ) {
			Services::course_repo()->prime( $objects );
		}
		$default = \RoosterLMS\I18n\Names::default_language();
		$chosen  = array();
		foreach ( $by as $object => $posts ) {
			$post = $posts[ $lang ] ?? $posts[ $default ] ?? $posts['@home'] ?? (int) reset( $posts );
			if ( $post > 0 ) {
				$chosen[ $object ] = array(
					'post' => $post,
					'lang' => (string) array_search( $post, $posts, true ),
				);
			}
		}
		if ( array() === $chosen ) {
			return array();
		}
		_prime_post_caches( array_values( array_map( static fn( array $c ): int => $c['post'], $chosen ) ), false, false );
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( $chosen[ $id ] ) ) {
				$lang_of    = '@home' === $chosen[ $id ]['lang'] ? '' : $chosen[ $id ]['lang'];
				$out[ $id ] = array(
					'title' => wp_strip_all_tags( Services::posts()->title( $chosen[ $id ]['post'] ) ),
					'url'   => Services::posts()->permalink( $chosen[ $id ]['post'] ),
					'lang'  => $lang_of,
				);
			}
		}
		return $out;
	}

	private static function files( array $files, Query $q ): array {
		if ( array() === $files ) {
			return array();
		}
		$titles = array();
		foreach ( $files as $file ) {
			if ( '' !== $file->title ) {
				$titles[ $file->id ] = $file->title;
			}
		}
		$names = $q->is_default || array() === $titles ? $titles : Services::strings()->translate_many( TextObject::PERSON_FILE, $titles, $q->lang );
		$out   = array();
		foreach ( $files as $file ) {
			$url  = $file->url;
			$type = '';
			$size = '';
			if ( null !== $file->attachment_id ) {
				$attached = wp_get_attachment_url( $file->attachment_id );
				if ( ! is_string( $attached ) || '' === $attached ) {
					continue;
				}
				$url  = $attached;
				$meta = wp_get_attachment_metadata( $file->attachment_id );
				$size = is_array( $meta ) && isset( $meta['filesize'] ) ? (string) size_format( (int) $meta['filesize'] ) : '';
			}
			if ( '' === $url ) {
				continue;
			}
			$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
			$ext   = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			$type  = '' !== $ext && strlen( $ext ) <= 5 ? strtoupper( $ext ) : '';
			$out[] = array(
				'title' => (string) ( $names[ $file->id ] ?? ( '' !== $file->title ? $file->title : wp_basename( $path ) ) ),
				'url'   => $url,
				'type'  => $type,
				'size'  => $size,
			);
		}
		return $out;
	}
}
