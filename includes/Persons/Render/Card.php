<?php

namespace RoosterLMS\Persons\Render;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Core\Settings;
use RoosterLMS\Persons\Person;
use RoosterLMS\Persons\PersonLink;
use RoosterLMS\Persons\SocialKind;
use RoosterLMS\Persons\Urls;

defined( 'ABSPATH' ) || exit;

final class Card {

	public static function html( array $entry, Query $q, array $a, int $nearest, string $base = 'rooster-lms-persons' ): string {
		$person = $entry['person'];
		$name   = $q->names( array( $person->id ) )[ $person->id ] ?? array(
			'given_name'  => $person->given_name,
			'family_name' => $person->family_name,
			'honorific'   => $person->honorific,
			'headline'    => $person->headline,
			'lang'        => '',
			'hl_lang'     => '',
		);
		$full   = Person::full_name( $name['given_name'], $name['family_name'] );
		$url    = ! empty( $a['linkToPage'] ) && $person->has_page() ? Urls::profile( $person->slug, $q->lang ) : '';
		$lang   = '' !== $name['lang'] ? Markup::lang_attr( $name['lang'], $q->lang ) : '';
		$photo  = isset( $a['showPhoto'] ) && empty( $a['showPhoto'] ) ? '' : Presentation::photo( $person, $a, Presentation::initials( $name['given_name'], $name['family_name'] ), $base );
		if ( '' !== $photo && '' !== $url && ! empty( $a['linkPhoto'] ) ) {
			$photo = '<a class="' . esc_attr( $base . '__photo-link' ) . '" href="' . esc_url( $url ) . '" aria-hidden="true" tabindex="-1">' . $photo . '</a>';
		}
		$honorific = ! empty( $a['showHonorific'] ) && '' !== $name['honorific'] ? '<span class="' . esc_attr( $base . '__honorific' ) . '">' . esc_html( $name['honorific'] ) . '</span> ' : '';
		$label     = $honorific . esc_html( $full );
		$roles_only = 'board' === ( $a['layout'] ?? '' );
		$name_tag   = (string) ( $a['nameTag'] ?? 'auto' );
		$tag        = $roles_only && 'auto' === $name_tag ? 'p' : Presentation::name_tag( $name_tag, $nearest );
		$name_html  = '' !== $url
			? '<a class="' . esc_attr( $base . '__name' ) . '" href="' . esc_url( $url ) . '"' . $lang . '>' . $label . '</a>'
			: '<span class="' . esc_attr( $base . '__name' ) . '"' . $lang . '>' . $label . '</span>';
		$body       = '<' . $tag . ' class="' . esc_attr( $base . '__heading' ) . '">' . $name_html . '</' . $tag . '>';
		if ( $roles_only && ! empty( $a['showRole'] ) ) {
			$roles = $q->badges( $entry['links'] );
			if ( array() !== $roles ) {
				$body = '<p class="' . esc_attr( $base . '__role-line' ) . '">' . esc_html( implode( ' · ', $roles ) ) . '</p>' . $body;
			}
		} elseif ( ! empty( $a['showRole'] ) ) {
			$badges = $q->badges( $entry['links'] );
			if ( array() !== $badges ) {
				$items = '';
				foreach ( $badges as $badge ) {
					$items .= '<li class="rooster-lms-badge ' . esc_attr( $base . '__role' ) . '">' . esc_html( $badge ) . '</li>';
				}
				$body .= '<ul class="' . esc_attr( $base . '__roles' ) . '" role="list" aria-label="' . esc_attr_x( 'Roles', 'person roles', 'rooster-lms' ) . '">' . $items . '</ul>';
			}
		}
		$hover    = ! empty( $a['detailsOnHover'] );
		$pop      = array();
		$headline = ! empty( $a['showHeadline'] ) ? trim( $name['headline'] ) : '';
		if ( '' !== $headline && $hover ) {
			$pop[] = $headline;
		} elseif ( '' !== $headline ) {
			$hl_lang = '' !== ( $name['hl_lang'] ?? '' ) ? Markup::lang_attr( $name['hl_lang'], $q->lang ) : '';
			$body   .= '<p class="' . esc_attr( $base . '__headline' ) . '"' . $hl_lang . '>' . esc_html( $headline ) . '</p>';
		}
		if ( $entry['former'] ) {
			$body .= '<p class="' . esc_attr( $base . '__former' ) . '">' . self::former_line( $entry['links'] ) . '</p>';
		}
		if ( ! empty( $a['showSummary'] ) ) {
			$text    = $q->text( $person->id );
			$summary = null === $text ? '' : trim( $text['summary'] );
			if ( '' !== $summary && self::same_text( $summary, $headline ) ) {
				$summary = '';
			}
			if ( '' !== $summary ) {
				$words   = (int) ( $a['summaryWords'] ?? 0 );
				$summary = $words > 0 ? wp_trim_words( $summary, $words, '…' ) : $summary;
				if ( $hover ) {
					$pop[] = $summary;
				} else {
					$body .= '<p class="' . esc_attr( $base . '__summary' ) . '"' . Markup::lang_attr( (string) ( $text['summary_lang'] ?? $text['lang'] ), $q->lang ) . '>' . esc_html( $summary ) . '</p>';
				}
			}
		}
		if ( ! empty( $a['showOrganisation'] ) ) {
			$org = $q->organisation( $person->id );
			if ( '' !== $org ) {
				$body .= '<p class="' . esc_attr( $base . '__org' ) . '">' . esc_html( $org ) . '</p>';
			}
		}
		if ( ! empty( $a['showCommittees'] ) ) {
			$found      = array_map( static fn( $l ): int => \RoosterLMS\Persons\PersonTarget::COMMITTEE === $l->target_type ? (int) $l->target_id : 0, $entry['links'] );
			$committees = $q->committee_names( $person->id, $found );
			$max        = (int) ( $a['committeesShown'] ?? 0 );
			$committees = $max > 0 ? array_slice( $committees, 0, $max ) : $committees;
			if ( array() !== $committees && 'photo' === ( $a['committeesPlace'] ?? 'text' ) && '' !== $photo ) {
				$badges = '';
				foreach ( $committees as $committee ) {
					$badges .= '<span class="' . esc_attr( $base . '__photo-badge' ) . '">' . esc_html( $committee ) . '</span>';
				}
				$photo = '<div class="' . esc_attr( $base . '__photo-frame' ) . '">' . $photo . '<span class="' . esc_attr( $base . '__photo-badges' ) . '">' . $badges . '</span></div>';
			} elseif ( array() !== $committees ) {
				$body .= '<p class="' . esc_attr( $base . '__committees' ) . '">' . esc_html( implode( ' · ', $committees ) ) . '</p>';
			}
		}
		if ( ! empty( $a['showSpecialities'] ) ) {
			$body .= self::specialities( $q->specialities( $person->id ), $base );
		}
		if ( ! empty( $a['showLinks'] ) ) {
			$body .= self::links( $person->links, $full, false, false, $base );
		}
		$courses = ! empty( $a['showCourses'] ) ? $q->course_count( $person->id ) : 0;
		if ( $courses > 0 ) {
			/* translators: %s: how many courses a teacher teaches. */
			$count = sprintf( _n( '%s course', '%s courses', $courses, 'rooster-lms' ), \RoosterLMS\I18n\Format::number( $courses ) );
			$body .= '<p class="' . esc_attr( $base . '__courses' ) . '">' . ( '' !== $url
				? '<a href="' . esc_url( $url ) . '" aria-hidden="true" tabindex="-1">' . esc_html( $count ) . '</a><span class="screen-reader-text">' . esc_html( $count ) . '</span>'
				: esc_html( $count ) ) . '</p>';
		}
		$more = (string) ( $a['readMoreText'] ?? '' );
		if ( '' !== $more && '' !== $url ) {
			$body .= '<p class="' . esc_attr( $base . '__more' ) . '"><a href="' . esc_url( $url ) . '" aria-hidden="true" tabindex="-1">' . esc_html( $more ) . '</a></p>';
		}
		$class = $base . '__card' . ( ! empty( $a['@lead'] ) ? ' ' . $base . '__card--lead' : '' ) . ( $entry['former'] ? ' ' . $base . '__card--former' : '' ) . ( '' === $photo ? ' ' . $base . '__card--no-photo' : '' );
		$tip   = '';
		if ( array() !== $pop ) {
			$text   = implode( "\n", $pop );
			$body  .= '<span class="screen-reader-text">' . esc_html( implode( '. ', $pop ) ) . '</span>';
			$class .= ' ' . $base . '__card--pop';
			$tip    = ' data-rl-tip-title="' . esc_attr( ( '' !== $honorific ? $name['honorific'] . ' ' : '' ) . $full ) . '" data-rl-tip="' . esc_attr( $text ) . '"' . ( '' === $url ? ' tabindex="0"' : '' );
		}
		return '<li class="' . esc_attr( $class ) . '"' . $tip . '>' . $photo . '<div class="' . esc_attr( $base . '__body' ) . '">' . $body . '</div></li>';
	}

	public static function same_text( string $a, string $b ): bool {
		return \RoosterLMS\Persons\TextPosts::repeats( $a, $b );
	}

	public static function former_line( array $links ): string {
		$start = null;
		$end   = null;
		foreach ( $links as $link ) {
			if ( null !== $link->starts_on && ( null === $start || $link->starts_on < $start ) ) {
				$start = $link->starts_on;
			}
			if ( null !== $link->ends_on && ( null === $end || $link->ends_on > $end ) ) {
				$end = $link->ends_on;
			}
		}
		$time = static fn( string $ymd ): string => '<time datetime="' . esc_attr( $ymd ) . '">' . esc_html( substr( $ymd, 0, 4 ) ) . '</time>';
		if ( null === $end ) {
			return esc_html__( 'Former member', 'rooster-lms' );
		}
		if ( null === $start ) {
			/* translators: %s: the year the term ended (a <time> element). */
			return sprintf( esc_html__( 'Former member, until %s', 'rooster-lms' ), $time( $end ) );
		}
		/* translators: 1: the year the term started, 2: the year it ended (<time> elements). */
		return sprintf( esc_html__( 'Former member, %1$s–%2$s', 'rooster-lms' ), $time( $start ), $time( $end ) );
	}

	public static function specialities( array $names, string $base ): string {
		if ( array() === $names ) {
			return '';
		}
		$items = '';
		foreach ( $names as $name ) {
			$items .= '<li class="rooster-lms-badge rooster-lms-badge--mono">' . esc_html( $name ) . '</li>';
		}
		return '<ul class="' . esc_attr( $base . '__tags' ) . '" role="list" aria-label="' . esc_attr__( 'Specialities', 'rooster-lms' ) . '">' . $items . '</ul>';
	}

	public static function links( array $links, string $name, bool $own_page, bool $with_names, string $base ): string {
		if ( array() === $links ) {
			return '';
		}
		$new_tab = (bool) Settings::get( 'person_links_new_tab' );
		$rel     = 'noopener' . ( $own_page ? ' me' : '' ) . ( $new_tab ? ' noreferrer' : '' );
		$items   = '';
		foreach ( $links as $link ) {
			$kind = SocialKind::tryFrom( $link['kind'] );
			if ( null === $kind ) {
				continue;
			}
			/* translators: 1: a link's kind (LinkedIn, ORCID, Website…), 2: the person's name. */
			$label  = sprintf( __( '%1$s: %2$s', 'rooster-lms' ), $kind->label(), $name );
			$text   = $with_names
				? '<span class="' . esc_attr( $base . '__link-name' ) . '" aria-hidden="true">' . esc_html( $kind->label() ) . '</span><span class="screen-reader-text">' . esc_html( $label ) . '</span>'
				: '<span class="screen-reader-text">' . esc_html( $label ) . '</span>';
			$items .= '<li><a class="' . esc_attr( $base . '__link ' . $base . '__link--' . $kind->value ) . '" href="' . esc_url( $link['url'] ) . '" rel="' . esc_attr( $rel ) . '"' . ( $new_tab ? ' target="_blank"' : '' ) . '>' . self::icon( $kind->value ) . $text . '</a></li>';
		}
		if ( '' === $items ) {
			return '';
		}
		/* translators: %s: the person's name. */
		return '<ul class="' . esc_attr( $base . '__links' ) . '" role="list" aria-label="' . esc_attr( sprintf( __( 'Links of %s', 'rooster-lms' ), $name ) ) . '">' . $items . '</ul>';
	}

	public static function icon( string $kind ): string {
		$open = '<svg class="rooster-lms-persons__icon" viewBox="0 0 24 24" width="20" height="20" focusable="false" aria-hidden="true"';
		if ( isset( BrandIcons::FILLED[ $kind ] ) ) {
			return $open . ' fill="currentColor"><path d="' . esc_attr( BrandIcons::FILLED[ $kind ] ) . '"/></svg>';
		}
		if ( isset( BrandIcons::EVENODD[ $kind ] ) ) {
			return $open . ' fill="currentColor"><path fill-rule="evenodd" d="' . esc_attr( BrandIcons::EVENODD[ $kind ] ) . '"/></svg>';
		}
		$paths = '';
		foreach ( BrandIcons::OUTLINE[ $kind ] ?? BrandIcons::OUTLINE['other'] as $d ) {
			$paths .= '<path d="' . esc_attr( $d ) . '"/>';
		}
		return $open . ' fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $paths . '</svg>';
	}
}
