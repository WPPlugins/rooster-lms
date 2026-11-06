<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Icons {

	public const UI = array(
		'book'     => 'book-marked',
		'help'     => 'circle-question-mark',
		'bulb'     => 'lightbulb',
		'external' => 'external-link',
		'caret'    => 'chevron-down',
		'search'   => 'search',
		'sparkle'  => 'sparkles',
		'pin'      => 'pin',
		'close'    => 'x',
		'panel'    => 'panel-right-open',
		'dock-start' => 'panel-left',
		'dock-end'   => 'panel-right',
		'float'      => 'picture-in-picture-2',
		'collapse'   => 'chevron-up',
		'text-size'  => 'a-large-small',
		'grip'     => 'grip-vertical',
		'reset'    => 'rotate-ccw',
		'grid'     => 'layout-grid',
		'chat'     => 'message-square',
		'survey'   => 'clipboard-check',
		'welcome'  => 'rocket',
		'star'     => 'star',
		'theme-light' => 'sun',
		'theme-dark'  => 'moon',
		'theme-auto'  => 'sun-moon',
		'info'      => 'info',
		'success'   => 'circle-check',
		'warning'   => 'triangle-alert',
		'error'     => 'circle-alert',
		'inbox'     => 'inbox',
		'up'        => 'trending-up',
		'down'      => 'trending-down',
		'trash'     => 'trash-2',
		'edit'      => 'pencil',
		'filter'    => 'list-filter',
		'columns'   => 'columns-3',
		'more'      => 'ellipsis',
		'row-menu'  => 'ellipsis-vertical',
		'calendar'  => 'calendar',
		'user'      => 'user',
		'upload'    => 'upload',
		'play'      => 'play',
		'file'      => 'file-text',
		'award'     => 'award',
		'activity'  => 'activity',
		'ban'       => 'ban',
		'zap'       => 'zap',
		'shield'    => 'shield-check',
		'cart'      => 'shopping-cart',
		'package'   => 'package',
		'coins'     => 'coins',
		'percent'   => 'percent',
		'undo'      => 'undo-2',
		'table'     => 'table',
		'chart'     => 'chart-column',
		'graduate'  => 'graduation-cap',
		'rows'      => 'rows-3',
		'minus'     => 'minus',
		'arrowup'   => 'arrow-up',
		'arrowdown' => 'arrow-down',
		'chevron'  => 'chevron-right',
		'check'    => 'check',
		'plus'     => 'plus',
		'home'     => 'house',
		'settings' => 'settings',
		'rooster'  => 'layout-dashboard',
	);

	public const RULES = array(
		array( 'circle-question-mark', 'what is it for, faq, faqs, help, why, how to, how it works, explained, about' ),
		array( 'book-open-check', 'documentation, docs, manual, handbook, knowledge base, coverage, readme, user guide' ),
		array( 'qr-code', 'qr, qr code, qr codes' ),
		array( 'barcode', 'barcode, barcodes, ean, gtin, upc, isbn' ),
		array( 'scan-barcode', 'scanner, scan, scanning' ),
		array( 'hash', 'sku, skus, identifier, identifiers, serial, reference number, id lookup, ids, parent id' ),
		array( 'webcam', 'zoom, webcam, meeting app, teams, google meet, webex' ),
		array( 'repeat', 'repeat, repeats, recurrence, recurring, series, weekly, monthly, daily, every week, every day' ),
		array( 'moon', 'quiet hours, night, dark mode, after hours, do not disturb' ),
		array( 'calendar-clock', 'date and time, dates and times, time zone, time zones, timezone, starts at, start time, end time' ),
		array( 'calendar-days', 'calendar, calendars, agenda' ),
		array( 'calendar-plus', 'new session, add session, booking, bookings, book a' ),
		array( 'video', 'video, videos, live lesson, live lessons, stream, streaming, recording, recordings, webinar, webinars, meeting, meetings' ),
		array( 'mic', 'audio, microphone, podcast, voice, sound' ),
		array( 'film', 'film, films, movie, movies, clip, clips' ),
		array( 'image', 'image, images, photo, photos, picture, pictures, thumbnail, thumbnails, gallery, galleries, media, logo, logos, icon, icons, aspect ratio' ),
		array( 'presentation', 'slide, slides, presentation, presentations, material, materials, handout, handouts' ),
		array( 'clock', 'time, times, hour, hours, duration, minute, minutes, clock, deadline, deadlines, due, late, early' ),
		array( 'bell-off', 'mute, muted, silence, silenced, unsubscribe, unsubscribed, snooze' ),
		array( 'alarm-clock', 'reminder, reminders, remind, nudge, nudges' ),
		array( 'bell', 'notification, notifications, alert, alerts, notify, notifies, push' ),
		array( 'mails', 'all invitations, invitations, newsletter, newsletters, mailing, mailing list, bulk email, bulk emails, digest' ),
		array( 'send', 'invitation, invite, invites, invited, send, sending, dispatch, dispatched, outgoing' ),
		array( 'mail-check', 'confirmation, confirmations, confirm email, double opt in, verified email' ),
		array( 'mail', 'email, emails, e mail, e mails, message template, message templates, opt in, contact form, contact forms, letter, letters, sender' ),
		array( 'inbox', 'admission, admissions, application, applications, request, requests, inbox, incoming, pending' ),
		array( 'message-square', 'chat, chats, comment, comments, discussion, discussions, conversation, conversations, reply, replies, messages, answer, answers' ),
		array( 'link', 'join and host, join link, meeting link, link, links, url, urls, permalink, permalinks, slug, slugs, connected, connection, connections' ),
		array( 'map-pin', 'venue, venues, location, locations, address, addresses, in person, on site, pickup, pickups, map, maps, store pages, store page, branch, branches' ),
		array( 'globe', 'domain, domains, portal, website, websites, public site, front end, frontend, storefront, online, web' ),
		array( 'circle-check', 'completion, completions, complete, completed, pass mark, passed, done, finished, approve, approved, approval, accept, accepted' ),
		array( 'user-round-check', 'attendance, attend, attended, roster, rosters, present, check in, checked in' ),
		array( 'user-plus', 'enrol, enrolment, enrolments, enroll, enrollment, registration, registrations, register, sign up, add people, add users, bulk add, admit, admitted, onboard' ),
		array( 'user-x', 'unenrol, unenroll, withdraw, withdrawal, withdrawals, remove people, ban, banned, block, blocked, suspend, suspended' ),
		array( 'user-round-cog', 'unit role, unit roles, user role, user roles, member role, member roles, staff role, staff roles, permissions of' ),
		array( 'users', 'cohort, cohorts, member, members, participant, participants, people, attendee, attendees, learner, learners, student, students, customer, customers, user, users, audience, audiences, contact, contacts, persona, personas, team, teams, staff, who' ),
		array( 'id-card', 'person, persons, profile, profiles, identity, account, accounts, my account, me' ),
		array( 'building', 'organisation, organisations, organization, organizations, company, companies, supplier, suppliers, vendor, vendors, school, schools, institution, institutions, academy, client, clients, partner, partners, department, departments' ),
		array( 'briefcase', 'job role, job roles, position, positions, employer, employers, employee, employees, career, careers, hr, occupation, occupations' ),
		array( 'graduation-cap', 'course, courses, curriculum, curricula, programme, programmes, program, programs' ),
		array( 'book-open', 'lesson, lessons, chapter, chapters, reading, readings, syllabus, textbook, textbooks, content, module, modules, topic, topics' ),
		array( 'list-checks', 'quiz, quizzes, checklist, checklists, wizard, wizards, getting set up, onboarding, to do, todo, steps, fundamentals' ),
		array( 'file-question-mark', 'question, questions, question bank, question banks' ),
		array( 'pencil-line', 'grading, grade, grades, graded, mark, marks, marking, edit, edits, editing, editor, rename, renames, rewrite, write, writing, compose' ),
		array( 'text-cursor-input', 'title and placement, title, titles, name, names, naming, label, labels, wording, heading, headings, caption, captions, placeholder, placeholders, text field, text fields' ),
		array( 'award', 'certificate, certificates, award, awards, diploma, diplomas, badge, badges, reward, rewards, loyalty, loyalty points, medal, medals, achievement, achievements, competition, competitions' ),
		array( 'star', 'rating, ratings, review, reviews, favourite, favourites, favorite, favorites, wishlist, wishlists, star, stars, featured, top rated, best' ),
		array( 'clipboard-list', 'attempt, attempts, survey, surveys, questionnaire, questionnaires, poll, polls, form, forms, feedback, results, responses, submission, submissions' ),
		array( 'scroll-text', 'template, templates, certificate template, terms, policy, policies, agreement, agreements, contract, contracts, transcript, transcripts' ),
		array( 'boxes', 'stock, stocks, inventory, warehouse, warehouses, reservation, reservations, reorder, reorders, supply, supplies, quantity, quantities, out of stock, stockout, stockouts' ),
		array( 'truck', 'shipping, courier, couriers, delivery, deliveries, shipment, shipments, parcel, parcels, fulfilment, fulfillment, carrier, carriers, postal, shipping rates, free shipping' ),
		array( 'table', 'table, tables, per page, list table, list tables, wpdatatables, datatables, row, rows, column, columns, grid, grids, spreadsheet, spreadsheets, csv' ),
		array( 'chart-line', 'history, histories, over time, timeline, timelines, trajectory, progression, price history' ),
		array( 'trending-up', 'trend, trends, growth, progress, demand, need, needs, forecast, forecasts, popular, popularity, best seller, best sellers, momentum' ),
		array( 'chart-column', 'report, reports, lookup, lookups, analytics, statistic, statistics, insight, insights, metric, metrics, kpi, kpis, summary, summaries, rate, rates, ratio, ratios, pattern, patterns, dashboard, dashboards, count, counts, total, totals, average, averages, vitals, signal, signals, funnel, funnels, breakdown, breakdowns' ),
		array( 'target', 'goal, goals, target, targets, objective, objectives, conversion, conversions, attribution' ),
		array( 'package', 'product, products, catalog, catalogue, item, items, bundle, bundles, package, packages, brand, brands, variation, variations, listing, listings' ),
		array( 'shield', 'guard, guards, security, 2fa, two factor, login, logins, log in, password, passwords, captcha, protect, protection, protected, privacy, gdpr, consent, consents, spam, firewall, safe, safety, verification, verify, verified, fraud, tighten, tightening' ),
		array( 'credit-card', 'payment, payments, checkout, card, cards, fee, fees, plan, plans, subscription, subscriptions, billing, gateway, gateways, paypal, stripe, cod, cash on delivery, instalment, instalments' ),
		array( 'receipt', 'invoice, invoices, receipt, receipts, vat, tax, taxes, ledger, ledgers, accounting, credit note, credit notes, statement of account' ),
		array( 'banknote', 'revenue, revenues, cost, costs, margin, margins, profit, profits, roi, price, prices, pricing, money, income, turnover, spend, spending, budget, budgets, earning, earnings, sales, omnibus, landed cost' ),
		array( 'tags', 'discount, discounts, offer, offers, coupon, coupons, promo, promos, promotion, promotions, voucher, vouchers, deal, deals, tag, tags, gift, gifts, sale, sales promotions' ),
		array( 'shopping-cart', 'order, orders, cart, carts, basket, baskets, abandoned, abandonment, purchase, purchases, checkout timing' ),
		array( 'wallet', 'credit, credits, balance, balances, wallet, wallets, seat, seats, allowance, allowances, top up, top ups, licence, licences, license, licenses, pro plan' ),
		array( 'import', 'import, imports, imported, upload, uploads, uploaded, ingest' ),
		array( 'download', 'export, exports, exported, download, downloads, feed, feeds, backup, backups' ),
		array( 'database', 'database, databases, db, sql, lrs, statement, statements, storage, record, records, data table, data tables' ),
		array( 'plug', 'integration, integrations, api, apis, webhook, webhooks, connector, connectors, erp, lti, plugin, plugins, add on, add ons, addon, addons, extension, extensions, third party, service, services, external, sync, syncs, synchronisation, synchronization' ),
		array( 'key', 'key, keys, credential, credentials, secret, secrets, token, tokens, oauth, api key, api keys, app id' ),
		array( 'search', 'seo, search, searches, sitemap, sitemaps, redirect, redirects, redirection, meta, schema, keyword, keywords, index, indexing, lookup table, query, queries, navigator, backlink, backlinks, opportunity, opportunities' ),
		array( 'panel-left', 'admin menu, side menu, sidebar, side bar, menu, menus, navigation, nav' ),
		array( 'palette', 'appearance, colour, colours, color, colors, theme, themes, branding, swatch, swatches, style, styles, styling, look, design, designs, css, font, fonts, typography' ),
		array( 'layout-template', 'layout, layouts, display, header, headers, footer, footers, widget, widgets, popup, popups, banner, banners, placement, placements, slot, slots, position of, sticky, announcement, announcements, button, buttons, controls, tab names' ),
		array( 'languages', 'language, languages, translation, translations, translate, translated, wpml, i18n, locale, locales, multilingual, greek, english' ),
		array( 'file-pen-line', 'document, documents, pdf, pdfs, print, printing, printable, page, pages, note, notes, text, texts, description, descriptions' ),
		array( 'timer', 'timing, timings, schedule, schedules, scheduled, scheduler, cron, job, jobs, queue, queues, batch, batches, timer, timers, countdown, interval, intervals, action scheduler, pipeline, pipelines' ),
		array( 'gauge', 'performance, speed, cache, caches, caching, optimisation, optimization, optimise, optimize, optimiser, optimizer, usage, quota, quotas, load, benchmark, benchmarks, throughput' ),
		array( 'activity', 'status, statuses, health, diagnostic, diagnostics, diagnose, monitor, monitoring, log, logs, logging, overlap, overlaps, engagement, activity, activities, audit, audits, trace, traces, debug, debugging, tracker, trackers, compatibility, heartbeat' ),
		array( 'refresh-cw', 'regrade, regrades, re evaluate, reevaluate, recalculate, recalculation, refresh, rebuild, rebuilds, migrate, migration, migrations, repair, repairs, backfill, reindex, regenerate, update, updates, dedupe, duplicates, merge, merges, cleanup, clean up, maintenance, prune' ),
		array( 'trash', 'delete, deletes, deleted, deletion, trash, trashed, remove, removal, purge, purges, erase, wipe, cancel, cancelled, canceled, cancellation' ),
		array( 'lock', 'lock, locks, locked, restrict, restricted, restriction, restrictions, permission, permissions, access, role, roles, capability, capabilities, private, visibility, who can, gated, gate' ),
		array( 'lock-open', 'release, released, unlock, unlocked, open access, public access' ),
		array( 'eye', 'preview, previews, view, views, visible, show, shows, hide, hidden, watch, reveal' ),
		array( 'funnel', 'filter, filters, filtering, sort, sorting, narrow, refine' ),
		array( 'copy', 'duplicate, duplicated, clone, cloned, copy, copies' ),
		array( 'rocket', 'launch, launches, campaign, campaigns, promote, promoted, promoting, marketing, publish, published, publishing, ad, ads, advertising, boost, go live, utm, landing page, landing pages, social' ),
		array( 'sparkles', 'ai, artificial intelligence, assistant, assistants, recommend, recommended, recommendation, recommendations, automate, automated, automation, smart, suggest, suggestion, suggestions, magic, generate, generated, complementary, related, upsell, upsells, cross sell' ),
		array( 'bot', 'bot, bots, agent, agents, chatbot, chatbots' ),
		array( 'workflow', 'flow, flows, workflow, workflows, process, processes, stage, stages, admission flow' ),
		array( 'zap', 'instant, quick, fast, trigger, triggers, action, actions, shortcut, shortcuts' ),
		array( 'layers', 'level, levels, tier, tiers, variant, variants, layer, layers, structure, structures, hierarchy, nested, axis, axes' ),
		array( 'folder', 'category, categories, folder, folders, taxonomy, taxonomies, collection, collections, group, groups, grouping, section, sections' ),
		array( 'puzzle', 'component, components, block, blocks, feature, features, part, parts' ),
		array( 'contact', 'phone, phones, viber, whatsapp, call, calls, sms, telephone' ),
		array( 'megaphone', 'announce, announced, broadcast, broadcasts, shout, campaign message' ),
		array( 'calendar-x', 'cancel or delete, not found, missing, expired, expiry, expiration' ),
		array( 'sliders-horizontal', 'default, defaults, limit, limits, cap, caps, threshold, thresholds, tuning, parameter, parameters, preference, preferences' ),
		array( 'wrench', 'tool, tools, utility, utilities, fix, fixes, troubleshoot, troubleshooting' ),
		array( 'settings', 'setting, settings, option, options, configuration, configure, config, general, advanced, misc, miscellaneous, setup, set up, installation, install' ),
		array( 'list', 'all, list, lists, browse, overview, every, index of, everything, session, sessions' ),
	);

	private static ?array $rules = null;

	public static function guess( string $title, string $description = '', string $avoid = '' ): string {
		if ( null === self::$rules ) {
			$terms   = array();
			$starts  = array();
			$stems   = array();
			$lengths = array();
			foreach ( self::RULES as $index => $rule ) {
				foreach ( explode( ',', $rule[1] ) as $term ) {
					$term = trim( $term );
					if ( '' === $term ) {
						continue;
					}
					if ( str_ends_with( $term, '*' ) ) {
						$stem = substr( $term, 0, -1 );
						if ( ! isset( $stems[ $stem ] ) ) {
							$stems[ $stem ]             = $index;
							$lengths[ strlen( $stem ) ] = true;
						}
						continue;
					}
					if ( isset( $terms[ $term ] ) ) {
						continue;
					}
					$terms[ $term ] = $index;
					$words          = substr_count( $term, ' ' ) + 1;
					if ( $words > 1 ) {
						$first            = strtok( $term, ' ' );
						$starts[ $first ] = max( $starts[ $first ] ?? 0, $words );
					}
				}
			}
			$lengths = array_keys( $lengths );
			sort( $lengths );
			self::$rules = array( $terms, $starts, $stems, $lengths );
		}
		list( $terms, $starts, $stems, $lengths ) = self::$rules;
		foreach ( array( $title, $description ) as $text ) {
			if ( '' === $text ) {
				continue;
			}
			$text = strtolower( str_contains( $text, '&' ) ? wp_specialchars_decode( $text, ENT_QUOTES ) : $text );
			$text = str_replace( array( '_', '-', '’', "'" ), array( ' ', ' ', '', '' ), $text );
			$words = preg_split( '/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY );
			if ( ! is_array( $words ) || array() === $words ) {
				continue;
			}
			$count  = count( $words );
			$phrase = PHP_INT_MAX;
			$word   = PHP_INT_MAX;
			for ( $i = 0; $i < $count; $i++ ) {
				$w = $words[ $i ];
				if ( isset( $starts[ $w ] ) ) {
					for ( $n = min( $starts[ $w ], $count - $i ); $n >= 2; $n-- ) {
						$gram = implode( ' ', array_slice( $words, $i, $n ) );
						if ( isset( $terms[ $gram ] ) && $terms[ $gram ] < $phrase && $avoid !== self::RULES[ $terms[ $gram ] ][0] ) {
							$phrase = $terms[ $gram ];
						}
					}
				}
				if ( isset( $terms[ $w ] ) && $terms[ $w ] < $word && $avoid !== self::RULES[ $terms[ $w ] ][0] ) {
					$word = $terms[ $w ];
				}
			}
			if ( PHP_INT_MAX !== $phrase ) {
				return self::RULES[ $phrase ][0];
			}
			if ( PHP_INT_MAX !== $word ) {
				return self::RULES[ $word ][0];
			}
			$form = PHP_INT_MAX;
			foreach ( $words as $w ) {
				foreach ( self::forms( $w ) as $f ) {
					if ( isset( $terms[ $f ] ) && $terms[ $f ] < $form && $avoid !== self::RULES[ $terms[ $f ] ][0] ) {
						$form = $terms[ $f ];
					}
				}
				if ( array() !== $lengths && strlen( $w ) >= 6 ) {
					foreach ( $lengths as $length ) {
						if ( $length <= strlen( $w ) ) {
							$stem = substr( $w, 0, $length );
							if ( isset( $stems[ $stem ] ) && $stems[ $stem ] < $form && $avoid !== self::RULES[ $stems[ $stem ] ][0] ) {
								$form = $stems[ $stem ];
							}
						}
					}
				}
			}
			if ( PHP_INT_MAX !== $form ) {
				return self::RULES[ $form ][0];
			}
		}
		return '';
	}

	public const CACHE = 'rooster_admin_icons';

	public static function cache_key( array $entries ): string {
		$ctx = hash_init( 'md5' );
		hash_update( $ctx, Library::VERSION . '|' . get_locale() );
		foreach ( $entries as $id => $entry ) {
			hash_update( $ctx, "\n" . $id . "\t" . (string) $entry['title'] . "\t" . (string) $entry['description'] . "\t" . (string) $entry['icon'] . "\t" . (string) $entry['parent'] );
		}
		return hash_final( $ctx );
	}

	public static function cached( string $key ): ?array {
		$row = get_transient( self::CACHE );
		return is_array( $row ) && $key === (string) ( $row['key'] ?? '' ) && is_array( $row['icons'] ?? null ) ? $row['icons'] : null;
	}

	public static function remember( string $key, array $icons ): void {
		set_transient( self::CACHE, array( 'key' => $key, 'icons' => $icons ), WEEK_IN_SECONDS );
	}

	public static function forget_cache(): void {
		delete_transient( self::CACHE );
	}

	private static function forms( string $word ): array {
		$forms = array();
		$len   = strlen( $word );
		if ( $len > 4 && str_ends_with( $word, 'ies' ) ) {
			$forms[] = substr( $word, 0, -3 ) . 'y';
		}
		if ( $len > 3 && str_ends_with( $word, 'es' ) ) {
			$forms[] = substr( $word, 0, -2 );
		}
		if ( $len > 2 && str_ends_with( $word, 's' ) ) {
			$forms[] = substr( $word, 0, -1 );
		}
		if ( $len > 5 && str_ends_with( $word, 'ing' ) ) {
			$forms[] = substr( $word, 0, -3 );
			$forms[] = substr( $word, 0, -3 ) . 'e';
		}
		if ( $len > 4 && str_ends_with( $word, 'ed' ) ) {
			$forms[] = substr( $word, 0, -2 );
			$forms[] = substr( $word, 0, -1 );
		}
		return $forms;
	}

	private static ?array $data = null;

	public static function data(): array {
		if ( null !== self::$data ) {
			return self::$data;
		}
		$data = require Library::dir() . '/data/icons.php';
		$data = is_array( $data ) ? $data : array();
		$extra = apply_filters( 'rooster/admin/icons', array() );
		foreach ( is_array( $extra ) ? $extra : array() as $name => $shapes ) {
			if ( is_string( $name ) && 1 === preg_match( '/^[a-z0-9-]{1,60}$/', $name ) && is_array( $shapes ) && ! isset( $data[ $name ] ) ) {
				$data[ $name ] = $shapes;
			}
		}
		self::$data = $data;
		return $data;
	}

	public static function exists( string $name ): bool {
		return isset( self::data()[ $name ] );
	}

	public static function of_entity( string $key, string $fallback = '' ): string {
		$registry = Library::registry();
		$name     = null !== $registry ? $registry->entity_icon( $key ) : '';
		if ( '' === $name ) {
			$map  = apply_filters( 'rooster/admin/entity_icons', array() );
			$slug = str_replace( '_', '-', strtolower( $key ) );
			$name = is_array( $map ) && is_string( $map[ $slug ] ?? null ) ? $map[ $slug ] : '';
		}
		return '' !== $name && self::exists( $name ) ? $name : $fallback;
	}

	public static function of_entry( array $entry, array $product ): string {
		$name = (string) ( $entry['icon'] ?? '' );
		if ( '' !== $name && self::exists( $name ) ) {
			return $name;
		}
		$section = (string) ( $product['sections'][ $entry['section'] ]['icon'] ?? '' );
		return self::exists( $section ) ? $section : 'layout-grid';
	}

	public static function entry( array $entry, array $product, int $size = 16 ): string {
		return self::svg( self::of_entry( $entry, $product ), $size );
	}

	public static function ui( string $name, int $size = 18 ): string {
		return self::svg( self::UI[ $name ] ?? $name, $size, 'rooster-admin-icon rooster-admin-icon--' . sanitize_html_class( $name ) );
	}

	private static array $used = array();

	public static function svg( string $name, int $size = 16, string $classes = '' ): string {
		$size = max( 8, min( 64, $size ) );
		if ( self::storefront() && function_exists( 'rooster_has_icon' ) && function_exists( 'rooster_icon' ) && rooster_has_icon( $name ) ) {
			$mask = (string) rooster_icon(
				$name,
				array(
					'width'        => $size,
					'height'       => $size,
					'class'        => 'rooster-admin-ico' . ( '' !== $classes ? ' ' . $classes : '' ),
					'data-ra-icon' => $name,
				)
			);
			if ( '' !== $mask ) {
				return $mask;
			}
		}
		if ( ! isset( self::data()[ $name ] ) ) {
			return '';
		}
		self::$used[ $name ] = true;
		return '<svg class="rooster-admin-ico' . ( '' !== $classes ? ' ' . esc_attr( $classes ) : '' ) . '" data-ra-icon="' . esc_attr( $name ) . '" width="' . $size . '" height="' . $size . '" aria-hidden="true" focusable="false"><use href="#' . esc_attr( self::symbol_id( $name ) ) . '" /></svg>';
	}

	public static function storefront(): bool {
		return ! is_admin() && ! wp_doing_ajax() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST );
	}

	public static function symbol_id( string $name ): string {
		return 'rooster-admin-i-' . $name;
	}

	public static function shapes( string $name ): string {
		$inner = '';
		foreach ( self::data()[ $name ] ?? array() as $shape ) {
			if ( ! is_array( $shape ) || array() === $shape ) {
				continue;
			}
			$inner .= '<' . tag_escape( (string) $shape[0] );
			for ( $i = 1, $n = count( $shape ) - 1; $i < $n; $i += 2 ) {
				$inner .= ' ' . tag_escape( (string) $shape[ $i ] ) . '="' . esc_attr( (string) $shape[ $i + 1 ] ) . '"';
			}
			$inner .= ' />';
		}
		return $inner;
	}

	public static function sprite(): string {
		if ( array() === self::$used ) {
			return '';
		}
		$html = '<svg class="rooster-admin-sprite" hidden aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg">';
		foreach ( array_keys( self::$used ) as $name ) {
			$html .= '<symbol id="' . esc_attr( self::symbol_id( $name ) ) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . self::shapes( $name ) . '</symbol>';
		}
		return $html . '</svg>';
	}

	public static function used(): array {
		return array_keys( self::$used );
	}

	public static function symbols( array $names ): string {
		$html = '';
		foreach ( array_unique( $names ) as $name ) {
			if ( isset( self::data()[ $name ] ) ) {
				$html .= '<symbol id="' . esc_attr( self::symbol_id( $name ) ) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . self::shapes( $name ) . '</symbol>';
			}
		}
		return $html;
	}

	public static function need( array $names ): void {
		foreach ( $names as $name ) {
			if ( isset( self::data()[ (string) $name ] ) ) {
				self::$used[ (string) $name ] = true;
			}
		}
	}

	public static function print_sprite(): void {
		if ( array() !== self::$used ) {
			self::$used['pin'] = true;
			self::$used['sun'] = true;
			self::$used['moon']     = true;
			self::$used['sun-moon'] = true;
			self::$used['check']    = true;
			foreach ( array( 'info', 'circle-check', 'triangle-alert', 'circle-alert', 'message-square', 'x', 'inbox' ) as $drawn ) {
				self::$used[ $drawn ] = true;
			}
		}
		$sprite = self::sprite();
		if ( '' !== $sprite ) {
			Markup::out( $sprite );
		}
	}

	public static function print_front_sprite(): void {
		$sprite = self::sprite();
		if ( '' !== $sprite ) {
			Markup::out( $sprite );
		}
	}

	public static function reset_used(): void {
		self::$used = array();
	}

	public static function forget(): void {
		self::$data  = null;
		self::$rules = null;
	}
}
