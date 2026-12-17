=== Rooster LMS ===
Contributors: oxfordmetadata
Tags: lms, elearning, courses, quiz, training
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 2.5.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

The free LMS for training many organisations from one site: games, 30+ question types, timed exams, live lessons, certificates and reports.

== Description ==

**Rooster LMS is the free WordPress LMS for training many organisations from one site.** One common pool of courses serves every organisation, and every division, hotel, school or department inside it runs its own programmes and people. Without organisations, it is a complete LMS for one school, company or course creator.

**[Website](https://rooster.systems/get-rooster-lms) · [Rooster LMS Pro](https://rooster.systems/get-rooster-lms) · [Rooster Adaptive LMS](https://rooster.systems/get-rooster-adaptive-lms/) · [Rooster LRS](https://rooster.systems/get-rooster-lrs/)**

= Free, with nothing to buy =

Rooster LMS is complete on its own: unlimited organisations, courses and learners, and no feature waits for a licence. Much of what WordPress LMS plugins usually sell as add-ons is in the free plugin:

* **Interactive content and games** from its own H5P engine, with no H5P plugin: memory games, crosswords, flashcards, branching scenarios and interactive video.
* **More than 30 question types**: ten native graded types, seventeen interactive H5P types and four survey types.
* **Exams you can trust**: one question at a time from the server, timers a reload cannot reset, extra time, withheld results, question banks and regrading.
* **The Rooster LMS Designer**: a whole course on one screen, saved as you type with Undo, beside the block editor.
* **Several instructors per course**: a principal, instructors who edit, assistants and graders, and public profiles of lecturers and committees.
* **Points and a leaderboard**, star ratings, and certificates anyone can verify.
* **Assignments, a grading queue and a gradebook** with your own grade scales.
* **Live lessons on Zoom, Google Meet, Microsoft Teams or Webex**: Zoom meetings created for you, any meeting link, a live stream or a room at a venue, with protected recordings on your server.
* **QR codes in class**: tickets that staff scan at the door, and a class QR that opens the lesson and its materials on learners' phones and marks them present.
* **New lessons announced to earlier learners**, only those who agreed, in their language, and reminders before every live lesson.
* **A public events calendar** and **invitations with one-click RSVP**, with a funnel from invited to attended.
* **Cohorts and course runs**: intakes, and programme cohorts that follow a programme over several courses and years.
* **Course packages (plans)** for an organisation's seats or one person: chosen courses or whole categories, for a term, with renewal reminders.
* **Course sales with WooCommerce**, enrolment on approval and a front-end registration form.
* **Mass registration**: one Excel sheet registers hundreds of people at their units, and bulk enrolment by role, unit or category.
* **Reports** per organisation and unit, rolled up level by level, with Excel and CSV exports.
* **One course in every language** with WPML or Polylang.
* **More than 60 blocks** for the block editor, the site editor and Elementor, and WP-CLI commands.
* **Fast at scale**: learning records in its own database tables, never in post or user meta.
* **Importers** from MasterStudy LMS (in one click), LearnDash, LearnPress, Tutor LMS, Amelia, eRoom and the H5P plugin, with a preview and Undo.
* **An AI Insights chat** (optional, with Rooster One Pro): ask about enrolments, progress, quiz results and live sessions in plain words.

= Built for many organisations =

Each organisation is a tree with as many levels as it needs, named your way: group, hotel and department, or university, faculty and class. The courses come from your common pool; managers, instructors and reporters at any level run only their part: its people, programmes, catalogue, front-end portal, branding and reports. A live structure builder shapes the tree with Undo, and people can belong to several organisations.

= Rooster LMS Pro =

[Rooster LMS Pro](https://rooster.systems/get-rooster-lms) adds to the free plugin; nothing in the free plugin needs it. It brings SCORM and cmi5 packages with a built-in xAPI learning record store, SCORM to cmi5 conversion, Google Meet and Microsoft Teams meetings created for you, automatic attendance from Zoom, Meet and Teams and recordings from Zoom and Teams, new lessons announced to earlier learners automatically, twenty-two structure templates, single lessons and instalments for sale, plans as subscriptions, admissions, engagement reports, and AI agents through Rooster LTI, included. Try it free for 14 days from the Rooster LMS Home page, then from $99 a year.

= Rooster Adaptive LMS =

[Rooster Adaptive LMS](https://rooster.systems/get-rooster-adaptive-lms/) puts every question at the right level for each learner. Rooster LMS Pro picks each next question of an adaptive quiz from the answers so far; the service measures how hard each of your questions really is from your learners' answers, estimates each learner's ability per skill, and suggests improvements for your staff to approve. No names, e-mail addresses or user IDs leave your site. From $19 a month.

= Rooster LRS =

[Rooster LRS](https://rooster.systems/get-rooster-lrs/) is a free xAPI Learning Record Store inside WordPress, in a plugin of its own: xAPI 1.0.3 and 2.0 statements from any learning tool, kept in its own database tables, with a credential per client, erasure and retention. Pro carries its own store; Rooster LRS is for any site that needs one.

== External services ==

Rooster LMS works fully without any external service. Your site contacts one only when someone chooses to, as listed below, and never sends anything about learners except the one count named under rooster.systems. Links open in the browser only when someone clicks them; nothing is sent before.

= rooster.systems: Rooster account, Pro trial and feedback (optional) =

The service of Oxford Metadata Ltd, the makers of Rooster LMS, behind Rooster accounts, the Pro trial and feedback. [Terms and conditions](https://rooster.systems/terms-and-conditions/) · [Privacy policy](https://rooster.systems/privacy-policy/)

* Rooster account: when an administrator saves an account key on the Rooster LMS Home page, and when they press "Refresh balance", the site sends the key (as a request header), its address and host name, an install fingerprint (a hash that reveals nothing about the site) and one number, the learner count of its largest organisation (counted at most once a day), to `https://rooster.systems/wp-json/om-portal/v1/cmi5/status`. The answer is the account's balance, top-up link and plan. The key is stored encrypted; "Disconnect" removes it.
* Pro trial: only when an administrator submits the trial form, the e-mail address, names and company entered, the site's address and host name, the install fingerprint and the Rooster LMS version go to `https://rooster.systems/wp-json/om-portal/v1/rooster-lms-install/signup`. Until the e-mailed link is confirmed, the site asks `https://rooster.systems/wp-json/om-portal/v1/rooster-lms-install/signup/poll` for the new key.
* Feedback (no account needed): only when a user presses Send in the "Send feedback" window, the message, its category and rating, the reply address (unless "Send anonymously" is ticked), the Rooster LMS screen, the site's address, the install fingerprint, the language and the Rooster LMS, WordPress and PHP versions go to `https://rooster.systems/wp-json/om-portal/v1/rooster-lms-install/feedback`. Before its first message the site enrols once at `https://rooster.systems/wp-json/om-portal/v1/rooster-lms-install/enrol` (and `.../enrol/complete`), and rooster.systems reads `/wp-json/rooster-lms/v1/install-echo` on the site to confirm its address.

= rooster.systems: the H5P quiz set download (optional) =

A free file of seven H5P question types that Oxford Metadata Ltd publishes on rooster.systems. Only when an administrator presses "Install the quiz set" under Rooster LMS > Settings > Integrations, or runs `wp rooster-lms h5p quiz-set`, the site downloads it from `https://rooster.systems/wp-content/uploads/rooster-demo-content/rooster-h5p-quiz-set-1.h5p` (1.3 MB). No account is needed and nothing is sent but the request itself (the site's server address and the time, as with any download). The file is checked against the SHA-256 fingerprint built into Rooster LMS before anything is installed. [Terms and conditions](https://rooster.systems/terms-and-conditions/) · [Privacy policy](https://rooster.systems/privacy-policy/)

= rooster.systems: links (on click only) =

The manual (`https://rooster.systems/category/<language>/documentation/rooster-lms/`), [help](https://rooster.systems/help-and-support/), [feedback](https://rooster.systems/help-and-support/feedback/), the product pages ([Rooster LMS](https://rooster.systems/get-rooster-lms), [SCORM to cmi5 converter](https://rooster.systems/scorm-to-cmi5-converter/), [rooster.systems](https://rooster.systems/)) and your account's downloads. Rooster LMS never downloads, installs or updates plugins itself.

= H5P Hub (optional: interactive content types) =

Operated by Joubel AS for the H5P Group. Rooster LMS ships its own H5P engine and content types; it contacts the Hub (`https://hub-api.h5p.org/`) only after an administrator turns the Hub on under Rooster LMS > Settings > Integrations, and then only when an administrator registers the site, refreshes the list of content types or installs one: a random site id, "Rooster LMS" with its version, the H5P core version and, with "Usage statistics" on, how many contents use each type. Installed types are downloaded from the same service. While the Hub screen is open, the administrator's browser reads the types' licence texts from `https://api.h5p.org/`. H5P publishes no separate terms of use; its licensing page states the terms of its software and content types: [Licensing](https://h5p.org/licensing) · [What the Hub collects](https://h5p.org/tracking-the-usage-of-h5p) · [Privacy](https://h5p.org/privacy)

= Zoom (optional: live sessions) =

Operated by Zoom Communications, Inc. Rooster LMS calls Zoom only when an administrator has entered Zoom Server-to-Server OAuth credentials under Rooster LMS > Live sessions > Settings and an editor saves, changes, cancels or deletes a Zoom live session. The account ID, client ID and client secret go to `https://zoom.us/oauth/token` for an access token (about once an hour at most); the meeting's topic, start, time zone, duration, recurrence, passcode, agenda and settings go to `https://api.zoom.us/v2/`. No learner data is sent. Learners join through the meeting's own link (`https://zoom.us/j/...`) when they click it. The client secret is stored encrypted. [Terms](https://zoom.us/terms) · [Privacy](https://zoom.us/privacy)

Google Meet, Microsoft Teams and Webex meetings are links you paste: the learner's browser opens them on click, and Rooster LMS sends those services nothing; nor do meetings imported from eRoom. Rooster LMS Pro creates Meet and Teams meetings; its readme lists what it sends.

= Video players: YouTube, Vimeo, Bunny Stream, Cloudflare Stream (optional) =

When a lesson's video or a live session's stream comes from one of these services, its page shows the service's player in a frame. The visitor's browser loads it directly from the service, which receives the video's ID, the page's address, the visitor's IP address and browser details, and may set cookies. A live stream loads only while its lesson is live, for the people who may attend. Your server sends nothing to these services. Hosts added with the `rooster_lms_live_stream_hosts` filter load under their own terms.

* YouTube (`https://www.youtube-nocookie.com/embed/`, links `https://www.youtube.com/`): [terms](https://www.youtube.com/t/terms) · [privacy](https://policies.google.com/privacy)
* Vimeo (`https://player.vimeo.com/video/`, `https://vimeo.com/event/`): [terms](https://vimeo.com/terms) · [privacy](https://vimeo.com/privacy)
* Bunny Stream (`https://iframe.mediadelivery.net/`): [terms](https://bunny.net/tos/) · [privacy](https://bunny.net/privacy/)
* Cloudflare Stream (`cloudflarestream.com`, `videodelivery.net`): [terms](https://www.cloudflare.com/terms/) · [privacy](https://www.cloudflare.com/privacypolicy/)

= "Add to calendar" and "Subscribe" links (on click only) =

Live lessons, course pages and the events showcase link to Google Calendar (`https://calendar.google.com/calendar/render`, `https://calendar.google.com/calendar/r`), Outlook.com (`https://outlook.live.com/calendar/0/deeplink/compose`, `.../action/compose`, `.../addfromweb`) and Microsoft 365 (`https://outlook.office.com/calendar/0/deeplink/compose`, `.../addfromweb`). On click the data travels in the link: the lesson's title, times, place and public page address, or for "Subscribe" the address of the course's calendar feed (a visitor's own signed address for a course that is not public), which the calendar service then reads.

* Google Calendar: [terms](https://policies.google.com/terms) · [privacy](https://policies.google.com/privacy)
* Microsoft (Outlook.com, Microsoft 365): [terms](https://www.microsoft.com/en-us/servicesagreement) · [privacy](https://www.microsoft.com/en-us/privacy/privacystatement)

= wordpress.org and Viber links (on click only) =

The Rooster LMS header links to this plugin's [page](https://wordpress.org/plugins/rooster-lms/) and [review form](https://wordpress.org/support/plugin/rooster-lms/reviews/) on wordpress.org, to the eRoom and Rooster One plugins there, and to the Rooster community's chat on Viber (`https://invite.viber.com/`). [WordPress.org privacy](https://wordpress.org/about/privacy/) · [Viber terms](https://www.viber.com/en/terms/viber-terms-use/) · [Viber privacy](https://www.viber.com/en/terms/viber-privacy-policy/)

= Gravatar (optional, off by default) =

Operated by Automattic Inc. Rooster LMS shows a person's own photo or initials and never asks Gravatar unless an administrator turns on "Show Gravatar pictures" under Rooster LMS > Settings > Appearance; then visitors' browsers load pictures from `gravatar.com`, which receives a hash of the person's e-mail address and the visitor's IP address. [Terms](https://wordpress.com/tos/) · [Privacy](https://automattic.com/privacy/)

= Plugins on your own site =

WooCommerce, the Newsletter plugin and the importers' sources (MasterStudy LMS, Amelia, eRoom) are plugins on your own site: Rooster LMS works with them locally, without any external request. With Rooster One's chats, Rooster LMS answers their questions on your site (learners pseudonymised in the Insights chat); what Rooster One sends to its AI service is in Rooster One's readme.

== Blocks and shortcodes ==

Every Rooster LMS block works in the block editor and the site editor (Gutenberg and full site editing), nearly all also as Elementor widgets when Elementor is active, and most have a shortcode for other page builders. The alphabetical list is under Installation.

== Installation ==

1. In wp-admin go to Plugins > Add New, search for "Rooster LMS", install and activate it. Or upload the `rooster-lms` folder to `/wp-content/plugins/` and activate it.
2. Open **Rooster LMS > Home**. It lists everything you can do, with a search (Ctrl+K) for every screen. To look around first, choose **Add the demo course**: a short course with every question type, removed again with one click.
3. Create a course with **Add new course**, add lessons and quizzes in its Curriculum panel, and publish it.
4. For organisations: add one under **Rooster LMS > Organisations**, invite its manager and members, and assign courses. Managers run their organisation from the front-end portal.
5. Coming from MasterStudy LMS? Back up first, then open **Rooster LMS > Import** and press **Migrate everything from MasterStudy**.

= Blocks, Elementor widgets and shortcodes =

The blocks are in the Rooster LMS category of the block inserter and, with Elementor, of Elementor's widget panel (all but Question, Stimulus and Account menu, plus a course field, a course search and account links). In shortcodes, `course`, `lesson` and `quiz` take post IDs and default to the page's own, and `org` picks among the organisations the viewer may see. Alphabetically:

* Account `[rooster_lms_account]` (`section`)
* Account menu `[rooster_lms_account_menu]`
* Assignment `[rooster_lms_assignment]`
* Catalogue masthead `[rooster_lms_catalogue_masthead]` (`heading_level`, 1 by default: the page's main heading; `show_lead`, `show_facts`, `show_image`): the course catalogue's cover, its title, lead, facts (the term's dates, enrolment, languages, places) and photograph, the site's own words edited in the block; on a course category's page that category's name, description and picture
* Category grid `[rooster_lms_categories]`
* Category list `[rooster_lms_category_list]`
* Certificate verification `[rooster_lms_certificate_verify]`
* Coming soon `[rooster_lms_coming_soon]`
* Committees `[rooster_lms_person_groups]`
* Continue learning `[rooster_lms_continue_learning]` (`course`, `progress`, `my_courses`): for a signed-in learner, the course opened last, the next lesson and a Resume button; nothing for a guest
* Certificate preview `[rooster_lms_certificate_preview]` (`course`): a course's certificate of completion as a sample, with the academy, the course's sections, lessons and length, and «Your name here»; nothing for a course that gives no certificate
* Course breadcrumbs `[rooster_lms_breadcrumbs]` (`post`, or `term` and `taxonomy`: the path to any post, product, page or term; `home_label` and `home_url`: the first step's words and address, e.g. Academy)
* Course details `[rooster_lms_course_details]`
* Course facts `[rooster_lms_course_header]`
* Course feedback `[rooster_lms_feedback]`
* Course files `[rooster_lms_course_files]`
* Course grid `[rooster_lms_courses]` (`category`, `subcategories`, `filters`, `sort`, `levels`, `show="saved"`, `orderby="code"`, `view`, `search`, `filters_layout`, `filter_groups="category,levels,format,price,language,duration"`, `density="compact"`, `pager`, `intro`, `lead`, `lesson_groups`); in the Prospectus design its grid is plates (a lead course with its lesson groups) and its list an index of courses with their codes, a key of filters and departments
* Course intro video `[rooster_lms_course_intro]`
* Course meta `[rooster_lms_course_meta]`
* Course outline `[rooster_lms_course_outline]`
* Course points `[rooster_lms_course_points]`
* Course progress `[rooster_lms_progress]`
* Course review form `[rooster_lms_review_form]`
* Course reviews `[rooster_lms_course_reviews]`
* Course tabs `[rooster_lms_course_tabs]`, with a Course tab block per tab
* Course text `[rooster_lms_course_text]`
* Course wishlist and share `[rooster_lms_course_actions]`
* Enrol button `[rooster_lms_enrol_button]`
* Enrol form `[rooster_lms_enrol_form]` (`course`, the course chosen first; 0: the page's course, else the first of the list): the course, the name for the certificate, the e-mail address and the terms; the shop's checkout for a paid course, a free enrolment for a free one
* FAQ `[rooster_lms_faq]`
* Grading queue `[rooster_lms_grading_queue]`
* Interactive content (H5P) `[rooster_lms_h5p]` (`content`, `counts_for_completion`)
* Learning path `[rooster_lms_learning_path]` (`plan`, a plan ID, 0: the first one-off plan for individuals with two or more courses; `button_label`, `heading_level`, `show_image`, `show_verify`): the plan's courses as numbered steps (code, level, lessons, length, and the price or the learner's progress), the path's text and photograph, the certificate check, and the plan's price beside the sum of its courses with its button
* Lesson media `[rooster_lms_lesson_media]`
* Lesson Q&A `[rooster_lms_lesson_qa]`
* Live lesson `[rooster_lms_live_lesson]`
* Live rosters `[rooster_lms_live_roster]` (shortcode only)
* Live session `[rooster_lms_live_session]`, and the next live lesson `[rooster_lms_live_next]`
* Mark complete `[rooster_lms_mark_complete]`
* My certificates `[rooster_lms_my_certificates]`
* My courses `[rooster_lms_my_courses]`
* My points `[rooster_lms_my_points]`
* Online test `[rooster_lms_online_test]`: a test outside a course
* Organisation access matrix `[rooster_lms_org_matrix]`
* Organisation assessments `[rooster_lms_org_assessments]`
* Organisation branding `[rooster_lms_org_branding]`
* Organisation bulk enrolment `[rooster_lms_org_enroller]`
* Organisation catalogue `[rooster_lms_org_catalogue]`
* Organisation dashboard `[rooster_lms_org_dashboard]`
* Organisation job roles `[rooster_lms_org_job_roles]`
* Organisation members `[rooster_lms_org_members]`
* Organisation offerings (block only)
* Organisation portal `[rooster_lms_org_portal]` (`tab`), whose tabs are the organisation blocks
* Organisation progress `[rooster_lms_org_progress]`
* Organisation quiz results `[rooster_lms_org_quiz_results]`
* Organisation registration fields `[rooster_lms_org_registration_fields]`
* Organisation structure `[rooster_lms_org_structure]`; "Organisation structure (previous block)" and `[rooster_lms_org_locations]` are its former name, kept for existing pages
* Person `[rooster_lms_person]`
* Persons `[rooster_lms_persons]` (`intro`, words beside the heading; `show_courses`, how many courses each person teaches, linked to their page)
* Plans grid `[rooster_lms_plans]`
* Points leaderboard `[rooster_lms_leaderboard]`
* Question: inside a quiz, or on any other page as a practice question with Check (block only)
* Quiz `[rooster_lms_quiz]`
* Registration form `[rooster_lms_register]` (`form`)
* Stimulus: a case that the quiz questions after it refer to (block only)
* Upcoming events `[rooster_lms_events]` (`view` grid, list or calendar; `apply_on_change` filters as each choice is made; `intro`, `link_text`, `link_url` and `image_id` for words, a link and a picture beside the heading; with Add to calendar and the feed `/rooster-lms/events.ics`; in the Prospectus design the list is a timetable: day, session, time, room, teacher, seats, fee and one action)
* Upcoming live sessions `[rooster_lms_live_sessions]` (`scope`; `mode=series`, the next lesson of a series)

`[lms_company_portal]`, `[om_latest_conference]` and eRoom's `[stm_*]` shortcodes are compatibility aliases, registered only after migrating from LMS Registration Manager / Student Enroller / eRoom, and never while that plugin is active.

== Frequently Asked Questions ==

= How can I see it in action? =

On Rooster LMS → Home, choose "Add the demo course". It creates a short course with every question type (each as plain form fields and as an interactive H5P version), an interactive lesson, a one-question-at-a-time quiz and a survey, in your site's language. Nothing is created until you ask, and "Remove the demo course" deletes everything it made. On the command line: `wp rooster-lms demo install` and `wp rooster-lms demo remove`.

= Can I use it for a single school or company? =

Yes. Organisations are optional: without any, Rooster LMS is a complete LMS for one school, company or course creator, with courses, quizzes, exams, certificates and reports. Add organisations whenever you start training others.

= Can an organisation have hotels, departments or classes, each with its own manager? =

Yes. Each organisation is a tree of units with levels you name (Group, Hotel, Department; School, Grade, Class; or your own), built in its Structure tab or from a template (Rooster LMS Pro: hotel group, school, university, company). A manager, instructor or reporter of a unit sees only that unit and the ones below it, in the same manager portal. Units can have seat pools, and staff sheets place people at their units and give unit roles. An organisation that never chooses its levels keeps "Organisation" and "Location", as before.

= What are offerings and cohorts? =

An offering is one run of a course for a cohort or a part of an organisation, such as this year's class. A repeated year starts a new attempt in a new offering while the earlier one, with its results and certificate, stays in the history; a closed offering stays readable for its learners ("Ended, read only"). A cohort is a course intake (one course and its class period) or a programme cohort (a class that follows a study programme over several courses and years).

= Is it multilingual? =

Yes. With WPML or Polylang, each translation of a course, lesson or quiz shares one course, one enrolment, one progress record, one certificate and one report. The names of organisations, their units and levels, job roles, audiences, live sessions and course sections, and the organisation branding, are translated in WPML String Translation or Polylang's strings. E-mails, certificates and organisation branding follow each learner's language.

= What does Rooster LMS Pro add, and what does it cost? =

SCORM 1.2, SCORM 2004 and cmi5 packages with a built-in player, SCORM to cmi5 conversion, an xAPI learning record store and engagement reports; selling course parts and single live or recorded lessons, plans as products with WooCommerce Subscriptions, organisation sign-up through admission flows, revenue reports, Zoom attendance import, and scheduled and automatic invitations. Try it free for 14 days with AI credits included, then from $99 per year for one site, $199 for up to 10 sites or $399 for unlimited sites. See [Rooster LMS Pro](https://rooster.systems/get-rooster-lms)

= Does it need another LMS? =

No. Rooster LMS is a complete LMS on its own.

= What happens to my data if I delete the plugin? =

Nothing: deleting the plugin keeps its tables and settings, so a reinstall finds everything. Data removal is opt-in: to remove every Rooster LMS table, option, post and scheduled action when the plugin is deleted, tick "Delete all Rooster LMS data when the plugin is deleted" under Rooster LMS > Settings first, or set the option with WP-CLI:

    wp option patch update rooster_lms_settings delete_data_on_uninstall 1

Courses, lessons and categories that an import adopted from another LMS are given back to that LMS (their original post types and taxonomy) before the data is removed, never deleted; users who only had the Rooster learner, organisation staff or LMS editor role get the site's default role.

= Does it send e-mails? =

Only the ones you switch on in **Rooster LMS > Notifications**, the notification centre: every e-mail to learners and to staff has its own switch, its text in each language (WPML or Polylang String Translation), its timing and a "Send a test" button. The e-mails to members are off by default; reminders and changes of booked live lessons are on, and each learner can switch them off. E-mails are queued and sent in the background, in each recipient's language. Importers never send any.

= Can I remind people before a live lesson? =

Yes. The site has two reminders (a day and an hour before); add any number of your own in the notification centre, in a course's "Reminders" box or on a live lesson's page, to learners or to trainers, before, after or at a time of day, and switch inherited ones off for one course. A moved lesson's reminders follow the new time, and nobody gets the same reminder twice.

= Can I sell courses? =

Yes, with WooCommerce (a plugin on your own site; Rooster LMS calls no outside service for selling). Set the course's enrolment to "Purchase", then in its Sell box create a product or link an existing one (a simple or variable product, or one variation), with access for a number of days or without end. WooCommerce keeps prices, taxes, payments, invoices and stock; Rooster LMS gives the course when the order is Processing or Completed, ends it on a full refund or when the order is cancelled or fails after payment, and keeps the learner's progress. A course with a capacity keeps its products' stock equal to the places left. Buyers need an account; an order placed without one is attached only to an account that proved the e-mail address. Rooster LMS > Sales lists what each order line gave. Selling sections (instalments) or single live or recorded lessons, and plans with WooCommerce Subscriptions, need Rooster LMS Pro.

= What are plans? =

A plan is what an organisation or a person gets when they get more than one course. An organisation plan sets the organisation's seats, adds a catalogue of courses and an access template, and runs for a term (account opening); an individual plan gives a person a set of courses and categories for a term. Assign them under Rooster LMS > Plans and in an organisation's Plan tab. Managers get reminders 30, 7 and 1 days before the end; after a grace period (14 days by default) the plan's courses are suspended, with progress and certificates kept, and renewing restores them. The plans grid block, shortcode and Elementor widget show the plans as price cards under the heading "Subscription plans" (editable), with a Contact or Learn more button; Apply (organisation sign-up with review) and Subscribe (checkout) need Rooster LMS Pro.

= Can I run live, in-class and hybrid courses? =

Yes. A live lesson is a lesson with a date: on Zoom, a meeting link, an embedded live stream, or in a room at a venue (Google Meet and Microsoft Teams meetings created for you: Rooster LMS Pro). Meetings an existing eRoom installation holds move into Rooster with the optional, one-way eRoom importer (Rooster LMS > Import), keeping their Zoom, Meet or Teams meetings; eRoom's shortcodes keep working through Rooster once eRoom is deactivated. A course is its series: "Add next lesson" adds the next date with the same settings. The lesson page shows the countdown before, Join or the stream during (with the materials the trainer shares live), and the recording and every material after. Recordings are protected files on your server or links. A course has a delivery mode (self-paced, live online, in person, hybrid), a venue and a capacity; the course page shows "When and where" with a map link, and the catalogue filters by format, month and city.

= How does attendance work? =

Under Rooster LMS > Live sessions > Attendance, open a lesson's roster and mark each learner present, late, absent or excused, or show a QR code that learners scan to check in (from 30 minutes before the start to 30 minutes after the end; late after 10 minutes). At in-person events, staff scan the attendees' tickets at the door on their phones (guests without an account count too), and a class QR projected in the room opens the lesson and its materials on learners' phones and marks them present. Rosters export to CSV, and organisation managers see their members' rosters in the portal's Sessions tab. With "Attendance is required to complete a live lesson" on, attending completes the lesson. Importing attendance from Zoom's participant report needs Rooster LMS Pro.

= Can I invite people to a live lesson and see who comes? =

Yes. On the live lesson's page (or the course's "Invitations and RSVP" box), make an invitation, add people from the earlier learners, an organisation, a part of it (a hotel, a department), a cohort, a list of the Newsletter plugin (on your own site) or a CSV file, check, and send. Each person gets personal "Yes, I will be there" / "No, I cannot attend" buttons; opening the link never answers by itself, so mail scanners cannot answer for anyone, and the answer page shows no name. You see the answers, export them as CSV, and a "yes" can offer an account, enrol the person or put them in a cohort (an answer set by staff never makes anyone a member of an organisation). Each invitation shows its funnel: invited, accepted, then attended, enrolled or joined, with the rates. Invitations respect consent, the weekly limit and the one-click unsubscribe.

= Can I tell earlier learners about a new lesson? Is it consent-based? =

Yes. "Tell earlier learners" (on the course and on a live lesson's page) e-mails the learners of the earlier lessons and linked courses, only those who agreed, once per person and lesson, at most a few offer e-mails a week (2 by default), each in their own language. Consent comes from an unticked checkbox at the checkout or on the registration form, or the learner's switch in Account > Notifications. Every e-mail has a one-click unsubscribe (also the List-Unsubscribe header of mail apps) that needs no login. A "soft opt-in for buyers" setting exists, off by default: turn it on only after legal advice. People who said no stay out, even after their data is erased.

= Can visitors register on the front end? =

Yes. Rooster LMS > Registration creates a registration page with the Registration form block (also a shortcode and an Elementor widget), and can send WordPress's own registration links there. Each form chooses its fields (name, e-mail, password or a link to set it, phone, organisation, job role), the privacy and terms consent and the e-mail confirmation: the account is created only when the visitor confirms. A hidden field and a rate limit stop bots, and a captcha plugin can hook in. WordPress's "Anyone can register" setting opens or closes the form. With Rooster LMS Pro, visitors choose a registration type (an admission flow) or sign up an organisation for a plan.

= Can I move from Amelia? =

Yes, for live classes sold as Amelia events. Rooster LMS does not need or use Amelia; this optional importer only reads an existing Amelia installation once. Rooster LMS > Import shows "Amelia events were found": choose how events become courses (monthly events as one series course, instalments as sections), preview, import, then replace Amelia's shortcodes in your pages with the "next lesson of the series" block. Zoom meetings are kept, approved bookings open what was booked, and new accounts get no e-mail until their first message from your site. The import can be undone. Selling a single monthly lesson or an instalment afterwards needs Rooster LMS Pro.

= Can I build automations on Rooster LMS events? =

Yes, with Rooster One (Pro). Rooster LMS's own notifications, reminders, invitations and RSVP work without it. For multi-step automations on Rooster LMS events (enrolled, lesson or course completed, quiz failed, inactive learner, certificate issued, cohort starts, RSVP yes or no):

1. Install and activate Rooster One, then start its Pro plan, which runs its workflow engine.
2. In Rooster One, open Workflows and create a workflow with a Rooster LMS trigger, such as "Course completed", "Quiz failed" or "RSVP yes".
3. Add its steps: waits, e-mails, web push, coupons, A/B tests or Rooster LMS actions such as enrol or invite.

The Rooster LMS triggers appear with Rooster One's Rooster LMS bridge, coming in a Rooster One release; Rooster LMS already sends the events and never calls Rooster One. The Home page's "What else you can add" card shows these steps. Developers can listen to the same events: see the developer notes, "S1n: notifications, reminders, events".

= How do I import from MasterStudy LMS? =

Back up the database and the uploads folder first. Deactivate MasterStudy LMS and its add-ons, activate Rooster LMS (and Rooster LMS Pro for SCORM packages), then open **Rooster LMS > Import** and press **Migrate everything from MasterStudy**. The screen shows what will come over, asks once, and migrates everything in the background with a progress bar, then links to the full report. Courses and lessons keep their IDs, addresses, images, comments and translations, and the newest migration can be undone under "History and undo".

With WP-CLI:

    wp rooster-lms import start --source=masterstudy --until-done

= Who can edit the courses? =

Administrators, and users with the "Rooster LMS editor" role: they edit every course, lesson, quiz and certificate template (descriptions included), upload media and manage the course and lesson categories and tags, without the plugin settings, organisations, people or any other site administration. Course instructors edit the courses they teach. Rooster LMS Pro lets LMS editors also rename the sections of SCORM packages.

= Who sees which courses? =

Catalogue settings (Rooster LMS > Settings):

* **Private catalogue:** visitors who are not logged in see no course titles anywhere: course grids, archives, search, feeds, sitemaps, comment lists and the REST API. Category names and links stay visible, without counts. A direct link to a public or link-only course still opens.
* **Organisation catalogues:** off by default, an organisation-only course is listed only to the learners it is assigned to; any member of the organisation can still open it. On, members see every course of their organisation's catalogue in lists.
* **Learners' course lists:** off by default. On, logged-in learners see only their own courses (the ones they are enrolled in, and with organisation catalogues their catalogue) in course grids, category counts, search and feeds; visitors who are not logged in still see every public course, and administrators, course editors and the managers and instructors of organisations see the full list. Course pages open as before. The MasterStudy importer turns it on when LMS Registration Manager's course visibility was on.

What the visibility rule cannot cover: code that lists posts with `get_posts()` (which skips WordPress's query filters by default) or with direct SQL, search plugins that answer from their own index (such as Relevanssi, SearchWP or ElasticPress), and background tasks (WP-Cron, WP-CLI, Action Scheduler), where no visitor exists. Sitemaps list public courses only. A site can exempt a query of its own, or include a background one, with the `rooster_lms_listing_guard_applies` filter.

= What personal data does Rooster LMS store? =

Rooster LMS stores learning records in its own database tables, keyed by user ID: organisation memberships, course assignments, enrolments, requests to join a course on approval (the learner's note and the staff's answer), course and lesson progress, quiz attempts (the answers given, essay texts included, the scores and verdicts, and the feedback and user ID of whoever graded an essay), interactive content results and saved states (H5P: scores, completion and the answers in progress), the regrade and re-evaluation history, certificates, course staff roles, the notification history and an event log. It never sends learning records to an external service (External services lists what is sent, and when). Certificate codes and question identifiers are generated on the site.

For organisations, the plugin also stores each member's job role, unit (location), staff status and "active until" date; the roles a member holds over units of the organisation (manager, instructor or reporter, their days, who gave them and when they ended); the offerings (runs of a course) each learner took part in, with the course's cycle and the joining and leaving dates; the programme cohorts a learner belongs or belonged to, with the dates; and, after a MasterStudy import, an archive of records that could not be attached to a course (kept so nothing is lost; the site owner deletes it when it is no longer needed). Staff spreadsheets are read from the upload and never stored; a large import keeps its rows only until its background run ends. Export download links carry a signed token that expires after ten minutes. Organisation logos are ordinary media attachments.

Timed exams: for quizzes shown one question at a time, the plugin stores when each question was shown and answered and the response time of every answer (measured on the server), and whether the question timed out. Results withheld until the end of an exam window are stored at once; the personal-data export of such an attempt leaves out its score, result and verdicts until they are released to the learner.

Extra time (accommodations): a learner's time factor (for example +50 % or no time limit) is stored with the person. It can reveal a disability (special-category data), so it is set by the organisation's managers or a site administrator without any reason, shown only to them, never sent to xAPI or any other service, and included in the export and erased with the person.

Feedback questionnaires: responses are stored with the learner's user ID, so each learner answers once and the export and erasure tools cover them. Forms are confidential by default: managers and administrators see only combined results of groups of at least five people (`feedback_min_group`) and comments without names. On an attributed form, which the learner is told about, the managers of the learner's organisation see who answered what. Cohorts store which learners belong to which intake, with the course assignment.

Selling, live lessons and e-mails: what each paid order line gave (order and offer IDs, state, access end; prices stay in WooCommerce), plan assignments, attendance marks, the notification log (which e-mail was queued or sent to which user ID, when, for which courses, opened or clicked when tracking is on; never the text or the address), each person's consent to offer e-mails with every change and its source, the phone and the time the privacy and terms boxes were ticked on the registration form, and invitations with their answers and outcomes (whether the person then attended, enrolled or joined a cohort, and when; a guest's address and name only until erased). A registration waiting for its e-mail confirmation is deleted after 48 hours. When a person who said no to offer e-mails is erased or deleted, a one-way hash of the address is kept, with its source and date, so they are never e-mailed offers again (GDPR art. 17(3)(b) and 21(3)); the suggested privacy policy text says so. The export and erasure tools cover these records; the eraser reports that hash as kept.

Anyone who has a certificate's code can verify it. The verification shows only the fields chosen under Rooster LMS > Settings (by default the learner's display name, the course title and the completion date) and whether the certificate is valid, revoked or expired, never an e-mail address. The printable certificate is shown only to its owner, site administrators and the managers of the learner's organisation.

Personal data tools: the plugin registers exporters with Tools > Export Personal Data (one group per kind of record: organisation memberships, roles in organisation units, offerings, cohort memberships, course assignments, enrolments, progress, lesson progress, quiz attempts with answers, verdicts and feedback, feedback responses, certificates, invitations with their answers and outcomes, notifications, learning events, course staff, imported records and language) and an eraser with Tools > Erase Personal Data, which ends the user's memberships, unit roles and course access and deletes every Rooster LMS record of that user ID, offerings and cohort memberships included; invitation answers and outcomes stay only as anonymous counts. The account itself is left to WordPress. Suggested privacy policy text is added under Settings > Privacy.

When a user account is deleted, its records are deleted from every Rooster LMS table: at once for up to two seconds, the rest by a background clean-up. When a user is removed from a site of a network, that site's records are deleted after a short delay, unless the user was added back in the meantime. Rooster LMS > Privacy, `wp rooster-lms users status` and `wp rooster-lms users clean` show and remove the records of accounts deleted while the plugin was inactive.

What stays: the user IDs recorded as the actor of a change (who assigned a course, who graded an essay, who saved a question version, who started an import) are kept after that account is deleted, as IDs of an account that no longer exists, without a name or e-mail address.

= Can I fix a quiz after learners have answered it? =

Yes, at any time. Fixing the wording of a question, an option, an explanation or a translation never creates a new version and never changes a result; reviews show the corrected wording. Changing the correct answers, the points, the set of options or the question's type creates a new version: earlier answers keep their grades and their reviews show the question exactly as the learner saw it. The editor says before saving which questions will get a new version and how many learners answered them; Rooster LMS > Question versions lists every version. Regrade the earlier answers when you are ready (Rooster LMS > Regrade): conversions that lose nothing (single to multiple choice, a short answer to a one-gap question, true/false to single choice with the same two options) are regraded, the others keep their grades unless you award them full points. A change of the pass mark, the quiz mode or the completion rule applies to new attempts; Rooster LMS > Re-evaluate previews and applies it to earlier ones, and only ever upgrades: nobody loses a pass or a completion, and certificates already issued stay as they are.

= Why is a course or a lesson locked? =

A locked course lists everything a learner must complete first, at any depth: its prerequisites, their prerequisites and so on, each course once and in the order to take them, with the learner's status, the rule (completed, or at least a percentage) and a "Start here" mark on the next course they can start. A locked lesson says what opens it: the previous lesson or quiz (and whether the quiz must be passed), a number of days after enrolment, or a date, shown in the site's time zone. Course pages, the course outline, a lesson opened directly, My courses and the course cards all show this. Courses the learner cannot see are never named: they read "a course you don't have access to yet". Guests are asked to log in. If prerequisites require each other (a cycle), learners see the course as unavailable and Tools > Site Health lists the cycle for administrators.

= Can learners cheat in a timed exam? =

Rooster LMS makes it hard. Timers run on the server, so reloading the page, a second tab or a changed device clock never restarts a question. With one question at a time, later questions never reach the browser before their turn. Questions and options can be shuffled per attempt, and results can be withheld until the exam window closes for the whole class, so a learner who finishes early cannot pass the answers on. Late answers are refused and recorded as timed out. What no web LMS can prevent: screenshots, a second device used to look things up, or someone sitting next to the learner.

= Does it work with Elementor? =

Yes, and Elementor stays optional. When Elementor is active, a "Rooster LMS" widget category offers a widget for every Rooster LMS block plus a course field, a course search and account links; they render the same server code as the blocks. The MasterStudy importer converts the MasterStudy widgets it finds on pages, Elementor templates and headers or footers: each becomes a Rooster LMS widget, a core Elementor widget, or an invisible note where nothing matches. The preview lists the counts per widget type first, and undo restores each page exactly.

= Why do Rooster LMS pages use the full width? =

Course, lesson, quiz, catalogue, category, My courses, certificate and portal pages span the width of the theme's header. On block themes the templates use the theme's wide size; on the MasterStudy starter theme the pages use the theme's own container; other classic themes get a container of their own, which the `rooster_lms_classic_wrapper` filter can replace. Settings > Appearance can cap the width.

= Are lesson recordings and materials protected? =

Yes. Recordings a trainer uploads to a live lesson, and files added from the live lesson page, are kept in `wp-content/uploads/rooster-lms-protected/` and served only through Rooster LMS to learners with access (with HTTP range requests, so videos seek), never by their file address. On Apache and LiteSpeed the folder's `.htaccess` denies direct access. On nginx, add this rule to the site's server block (Tools > Site Health shows it with your site's path):

`location ^~ /wp-content/uploads/rooster-lms-protected/ { deny all; return 403; }`

= How are the figures of large organisations kept fast? =

Each organisation's member and progress figures are stored per unit and updated in the same step as every change, so reports and portals stay fast with 100,000 members. After an update that adds this storage, existing organisations show the same figures, read directly, until a background task fills their stored figures, usually within minutes (Tools > Site Health lists the organisations not filled yet; `wp rooster-lms stats rebuild --all` fills them at once). A nightly check compares the stored figures with a full count and repairs any difference (after a direct change to the tables, say); `wp rooster-lms stats verify --repair` does it at once.

= Can I change the addresses of courses and categories? =

Yes, under Rooster LMS > Settings. Changing a base changes every existing link to your courses, lessons and categories; old links are not redirected yet.

= Third-party code =

Rooster LMS ships its own H5P engine: the H5P core library (GPL-3.0) and the H5P editor library (MIT) under `vendor/h5p/`, with CKEditor 4 (GPL-2.0-or-later) and a set of H5P content types under their own licences (each `library.json` names it). The PHP libraries are the official H5P plugin's, unmodified. H5P runs on the jQuery and jQuery UI bundled with WordPress, and H5P Audio's old Flash fallback (Flowplayer) is replaced by a stub. The combination is distributed under the GPL version 3 terms; the full notice with every folder, licence file and the ported code is `design/THIRD-PARTY.md` in the source repository.

The admin icons are [Lucide](https://lucide.dev) icons (copyright Lucide Icons and Contributors), used under the ISC licence, which is GPL-compatible; the licence ships in `assets/icons/LICENSE-lucide.txt`. Only the icons used are bundled, as inline SVG.

The calendars use [FullCalendar 7.1.3](https://github.com/fullcalendar/fullcalendar) with its bundled [Preact 10.29.8](https://github.com/preactjs/preact) and [temporal-polyfill 1.0.6](https://github.com/fullcalendar/temporal-polyfill), all MIT licensed (GPL-compatible); their licence texts ship in `THIRD-PARTY-LICENSES.txt`. A calendar loads only on pages that show one and makes no remote calls.

= Can developers extend it? =

Rooster LMS is built to be extended. Its records live in its own tables; every change fires an action (for example `rooster_lms_attempt_graded`, `rooster_lms_certificate_issued` or `rooster_lms_member_updated`), and filters such as `rooster_lms_report_columns`, `rooster_lms_data_tables` and `rooster_lms_portal_tabs` change what the screens show. The WP-CLI commands are under `wp rooster-lms`. The developer notes in the development repository describe every hook with its arguments, and the public data-table API.

The JavaScript and styles are built from the readable sources in `src/` (with `src/calendar/`) by `@wordpress/scripts`: `npm install && npm run build`. The JavaScript unit tests (`npm run test:js`) live in the development repository only. The same build makes the admin stylesheet `assets/dist/admin.bundle.min.css`, the minified concatenation of the readable sheets in `assets/ui/` and `assets/admin/` (its step `bin/build-assets.js` ships with the plugin).

A block theme that publishes the Rooster contracts in its style.css header (our own Rooster Zero theme) gets the plugin's colours mapped to its presets, template slots for the course pages and a content-changed action for its page cache.

== Screenshots ==

1. The Home page: every function in colour-coded sections, with Ctrl+K search, pins and the demo course.
2. The Create menu: everything you can add, from courses, live sessions and venues to organisations, cohorts and plans. PRO and LTI mark what the paid add-ons bring.
3. The Courses menu: courses, the Designer, categories, live sessions, the calendar, invitations, venues and attendance.
4. The Organisations menu: units, levels, managers, audiences, course runs, cohorts, seat pools, bulk enrolment, plans and persons.
5. Courses by category with their curriculum underneath: reorder by dragging, add in place and act in bulk.
6. The Rooster LMS Designer: a course's curriculum, sequencing, settings, FAQ and reviews on one screen.
7. A course's Settings tab: who sees it, how learners get it, when it counts as completed, and coming soon with a launch countdown.
8. Quizzes and question banks, with each quiz's question types at a glance.
9. Interactive content from the built-in H5P engine: games, interactive questions and lessons.
10. Live sessions on Zoom or any meeting link (Google Meet, Microsoft Teams, Webex), a stream or in person, with their schedule and calendar links.
11. The units of every organisation, each with its own managers, members and seats.
12. Registration fields per organisation: each field off, optional or required.
13. Points for every step that matters, set per event, with a ledger and a leaderboard.

== Changelog ==

= 2.5.4 =
* Fixed: the Elementor widget of the block library that Rooster LMS shares with Rooster One is declared in a way PHP's code cache (OPcache) cannot declare twice, so it cannot stop a site with «Cannot redeclare class» (block library 1.0.3).

= 2.5.3 =
* Improved: under Rooster Zero, the breadcrumb of the course, lesson, quiz and category pages sits where the theme puts its own, at the same height under the menu. The pages that the theme's own templates serve need Rooster Zero 2.9.3 or later for it.
* Improved: the admin library that Rooster LMS shares with the other Rooster plugins is 0.104.1. Under WordPress 7.2 it keeps what follows a noscript tag, whichever plugin's copy of the library a site runs.

= 2.5.2 =
* Fixed: under WordPress 7.2 the admin screens show their tables again. WordPress 7.2's new HTML sanitiser drops everything after a noscript tag, which took the Courses tree, the reports' and the lists' rows after their filter bar; Rooster LMS now escapes the markup around each noscript tag on its own, so nothing is lost, whichever sanitiser runs.

= 2.5.1 =
* Fixed: under WPML, a course's or a lesson's «+ EL» copy, a person's text in another language and the language copies a course or lesson duplication makes are marked as edited in the native editor, so a save of the original no longer rewrites their hand-written body.
* Fixed: H5P's library sheets load once, not twice (the late copy no longer beats a design's question frame), and a crossword or any H5P content that sizes itself keeps its width when the page is cut to the styles it uses.
* Improved: an H5P content keeps the height it will take until it has drawn, so the page no longer moves as it loads (learned from visitors per page and device; staff never report); H5P's sheets load whole while the rest of the page is still cut, so a quiz or an H5P page paints in about half the time on a phone.
* Improved: on Rooster Zero, H5P's styles take their place in the theme's vendor layer, no !important stays inside Rooster LMS's layer, so the site's own CSS has the last word, the hand-back rules are gone, and the dock follows the theme's «Block settings in the editor».

= 2.5.0 =
* New: the events block can show its classes as an accordion, one open at a time, each with its date, times, price and its seat button.
* New: the blocks tell a design's script what happened (an event opened, a registration or an enrolment sent or refused, a quiz question answered, a quiz finished), as browser events.
* Improved: every part of the blocks carries its own class and no style is written inline, so a design can restyle it; the events block keeps its own layout whatever container a design puts it in.
* Improved: on Rooster Zero the blocks' styles take their place in the theme's layers, after the theme's and Rooster One's, so a look restyles them without !important; the course grid's cards no longer shift the page as it loads.
* New for developers: each state a block shows is also said in a data attribute (data-state, data-view, data-status), so a design's script and styles can read it.
* Changed for developers: the quiz's event `rooster-lms:question-shown` is now `rooster-lms:question:shown`, after the one naming rule.

= 2.4.0 =
* New: the events block can show its courses as rows, with a switch for each extra (price, places, picture, button text); a course sold only within an admission programme shows the programme's Apply link.
* New: the booking block can show its days as tiles and its services as tiles, as an option; without it the block looks as before.
* Improved: the events and booking blocks hold their layout in narrow containers and on phones; a translated page finds its offers' products and prices.
* Improved: colours follow the section a block stands in.

= 2.3.0 =
* New: the course grid's sentence filters, plain card and row frame; the events block's row; the persons block's lead and board layouts; the blocks Enrol form and Certificate preview; the course outline's lesson rows.
* Improved: every sign-in and lost-password link leads to the Rooster LMS account page; the account menu counts new Inbox items; buttons and notices follow your site's look.
* Improved: the Greek translation is complete. The shared admin library is updated to 0.102.0.

= 2.2.2 =
* New: the blocks Catalogue masthead, Learning path and Continue learning, each with its shortcode and Elementor widget.
* New: a course code and length; the course grid sorts by code, searches codes and filters by language and duration.
* Improved: the events and persons blocks take an introduction, a link and a picture; the breadcrumbs take your own home link.
* Improved: the Greek translation is complete. The shared admin library is updated to 0.101.0.

= 2.2.1 =
* Improved: a direct link to a Rooster LMS admin screen opens its menu and marks the screen in it.
* Improved: the admin filters that pick several values offer "Select all shown" and "Clear" under their search box, each chosen value has its own remove button, and long lists are searched on the server as you type.
* Improved: a table that scrolls sideways is named as such for screen readers.
* Improved: the admin screens load one script fewer. The shared admin library is updated to 0.100.0.

= 2.2.0 =
* Improved: calendar menus (Add to calendar, More calendars, Subscribe to this course's calendar) show each choice on one line, in smaller text, the menu as wide as its longest choice.
* Improved: a card's explanations share one comment button beside its title, and a description under a subtitle of its own has its button beside that subtitle.
* New for developers: live sessions placed as an appointment, seen by their own people only (used by Rooster LMS Pro's appointments), and the filter `rooster_lms_live_session_reminder` to hold back one session's 24-hour or one-hour reminder for one person.

= 2.1.0 =
* Improved: the course's buy box: a full-width Buy now, with "Already bought it? Log in" as a button under it.
* Improved: the events showcase card shows the date on its picture, how and where it takes place, and the places left.
* Improved: calendar menus draw a line between their choices.
* Fixed: on Rooster Zero, the events block's filters no longer show a plain list under each drop-down.

= 2.0.0 =
* New: the certificate designer. A certificate template's Page design panel shows the certificate as it will print and starts from four designs on their own artwork, or from your own background, printed as uploaded. Images follow size rules so the print stays sharp, and a new image starts below the text, clear of the others.
* New: each organisation's own logo and signatures on one template. Schools set their certificate signatures on the portal's Branding tab; on a dark design the logo and signatures sit on a light plate, and a seal keeps its own look.
* New: the admin's filters take several values, as the portal's: Course learners, Grading, Gradebook, Problem reports, Quiz attempts, Organisation progress and an organisation's Members. Excel and CSV take the same choices, "Former learners" and "Not assigned" included.
* New: enrolment on approval. Learners ask to join a course, with an optional note; staff and the learner's organisation managers approve or reject, with a note and in bulk too, and are warned before approving over a course's capacity. Approval enrols the learner, and both sides are told by e-mail.
* New: courses and lessons can be archived, from the row menu, the bulk actions or the editor's Archive box. An archived course leaves the catalogue, search, the sitemap and the shop and takes no new learners or invitations; its learners keep it, read only, with their progress, certificates, grades and live sessions, and an order placed before the archive still grants it. An archived lesson leaves its courses and no longer counts. Unarchive restores either as it was.
* New: certificates earn points, in scored and unscored courses alike: "Course certificate received" (25 by default on new sites) and the new "Certificate of attendance received" (10), and a course can set its own values. Sites that already run keep what they award until an administrator sets the values in Points, Points distribution.
* New: Settings, E-mails, "Postal address for e-mails". A message that is not an organisation's names the site, its postal address and its web address in its footer; without the setting, WooCommerce's store address is used.
* Improved: every screen of Rooster LMS, LMS Pro and Rooster LTI takes your own layout with Edit layout.
* Improved: the button beside a title that shows its explanation stays there and folds it again, in the colour of the menu section; the toolbar's "Rooster" item appears only when more than one Rooster product is installed.
* Improved: one admin throughout: every settings screen explains its fields, every card says what it is for, longer explanations fold away in Compact, and buttons, notices, tables and folds look and behave the same on every screen. Actions that remove or revoke something ask first, in the plugin's own dialog.
* Improved: certificates' Revoke and Restore are row actions that ask first.
* Improved: one way to create a plan, Plans, Add new; a plan's translation stays on WordPress's own screen, and plan and venue links that are not web addresses are refused, never saved empty.
* Improved: an enrolment whose access period runs out (a purchase's access days, a plan that lapses after its grace period, an imported subscription or end of access) now ends "Expired" instead of "Ended" in My courses, the course's former learners and the reports. A new purchase, a renewal or a new enrolment makes it active again, and the update marks the enrolments that already ended this way.
* Improved: a background run (a migration, the organisations wizard) that could not do some items ends "Finished with errors", says how many failed and points to its findings; migrating again retries them.
* Improved: the quiz editor names the real reason a question block cannot be saved (a rating outside a survey, a wrong rating scale, an interactive question without content), and checks a new quiz before its first save.
* Improved: e-mails. Every message greets the same way, names its sender in its footer, comes from the site's name instead of "WordPress" and keeps its colours in a mail app's dark mode. The QR code's sign-in link and the waiting list's and events' confirmations are framed like every other message, and personal links are never click-tracked.
* Improved: e-mails' wording: a plan's status in words, in the recipient's language; an invitation reminder's "We have not had your answer yet" after the greeting; trainers' Q&A and review notices link to the lesson or course; manager titles in lower case mid-sentence; in Greek, the polite greeting with the first name.
* Improved: privacy. Erasing a person's data, or deleting or removing their account, cancels the messages still waiting to be sent to them or about them, and the trainers' pending digests stop naming them.
* Improved: invitations. A person whose data was erased is never sent an invitation again, by a later send or a new version; an invitation not sent to them shows "Not sent (data erased)", counted on its own, and their answers still count. The update repairs the rows erased before, in small batches.
* Improved: privacy. An audit confirms that Rooster LMS contacts another server only for a feature an administrator switched on, and tests now guard it. No setting changes.
* Fixed: a draft's Created date on All courses, All lessons and the quiz lists (it showed 30/11/-0001).
* Fixed: the search inside pickers that look up the server, on every admin screen.
* Fixed: six actions opened from admin lists lost their arguments.
* Fixed: "Add attendance template" makes an attendance template again.
* Fixed: a plan's call-to-action link keeps its encoded characters on every save.
* Fixed: a PHP notice on the question banks' screen.
* Fixed: an invitation that asks for no answer no longer asks the recipient to let us know whether they will attend.
* Fixed: with WPML String Translation, a count shows the right Greek form for one and for many.
* Improved: the Greek translation is complete again.

= 1.3.0 =
* New: a learner's progress, managed from their page in Courses, Learners. A site administrator's menu on each lesson marks it completed or not completed, and the learner's menu marks the whole course completed or restarts it.
* New: every Rooster LMS admin screen can take your own layout. Edit layout chooses each row's columns from eleven layouts, each drawn as a picture, adds your own rows and moves any card into any row; Reset layout brings back the screen's own. Nothing changes for anyone who does not personalise.
* New: Rooster LMS's roles say what they are on Rooster One's Roles screen.
* Fixed: in Firefox on a classic theme, a lesson's interactive blocks (Mark as complete among them) did nothing.
* Fixed: the account page's login form signs in on its own page, so it also works where a site hides wp-login.php.
* Fixed: an Excel or CSV link takes the filters, the search and the sort in force when it is clicked.
* Fixed: the help tips' styles load on a site that serves the minified files.
* Improved: the Greek translation is complete again, with the question review's terms: a question «για επανέλεγχο», a «γρήγορη απάντηση», an «ερώτηση-πυλώνας».
* Improved: admin tables and buttons: a first column keeps the width it declares, a pressed primary button keeps its colour, a finished action shows its check.

= 1.2.0 =
* New: saving a quiz re-grades its past attempts when a question's right answers, points or answers change. Scores, results and the learners' quiz points follow; the editor says so before and after the save, and the Regrade screen shows what the last save did. An answer that cannot be mapped to the new version keeps its grade.
* Improved: an answer staff corrected by hand keeps its correction when its question changes; the rest of the attempt follows the new answer key.
* Improved: the coming-soon notice lines its countdown up with the waitlist form, shows the message beside the countdown on wide screens, and gives the opening date once.

= 1.1.0 =
* New: lesson buttons. A Previous, Mark as complete and Next bar on every lesson; Next can complete the lesson. Three site settings, each with a per-organisation override.
* New: Question banks, All questions. Every question with its answers, with filters (the questions no course uses among them), Excel and CSV, and a printable test paper and answer key. H5P questions are read as text.
* New: Quiz answers. What every learner answered, by answer or by learner, per organisation and cohort, with Excel and print. Managers see their own organisations' answers in the portal's Assessments tab.
* New: Import from Excel. Export a quiz's questions as a workbook, change them offline and import them back, with a preview, apply and undo. A wording fix is made in place.
* New: when an import changes the right answers, the points or the number of answers, past attempts are regraded at once, and scores, results and the learners' quiz points follow. Removing an answer learners chose asks first.
* New: Excel and CSV of the Quizzes, Lessons and Assignments lists, with a "Not in any course" view.
* New: a question or stimulus block outside a quiz is a practice item. Learners answer and check it; nothing is stored.
* New: the Breadcrumbs block can show the path to a chosen post, page or term.
* New: the Upcoming live lessons block filters without reloading when every event fits on one page, and can apply each choice at once.
* Improved: the lesson Q&A opens from a tab in the middle of the page's edge on desktop; the corner stays a choice.
* Improved: the Feedback block shows a labelled preview to who may edit the course.
* Improved: the FAQ, the course outline, My courses and the catalogue filters share one accordion look.
* Improved: review stars, rating bars and every state of the question widgets are readable in light and dark schemes.
* Fixed: sorting Quizzes and Lessons by course keeps the "(Not in any course)" rows together.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 2.5.4 =
Update Rooster LMS, Rooster LMS Pro and Rooster LTI together.

= 2.5.3 =
Update Rooster LMS, Rooster LMS Pro and Rooster LTI together.

= 2.5.2 =
Required for WordPress 7.2: the Courses tree and the admin tables after a filter bar show again. Update Rooster LMS, Rooster LMS Pro and Rooster LTI together.

= 2.5.1 =
Hand-written WPML translations are no longer overwritten by a save of the original, and H5P content holds still and paints sooner. On Rooster Zero, update the theme to 2.8.0 first. Update Rooster LMS, Rooster LMS Pro and Rooster LTI together.

= 2.5.0 =
An accordion for the events block, a booking confirmation in a dialog (Pro), and blocks that tell a design's script what happened. Update Rooster LMS, Rooster LMS Pro and Rooster LTI together.

= 2.4.0 =
New options for the events and booking blocks. Update Rooster LMS, Rooster LMS Pro and Rooster LTI together.

= 2.3.0 =
New course grid filters and layouts, an enrol form and the complete Greek translation. Update Rooster LMS, Rooster LMS Pro and Rooster LTI together.

= 2.2.2 =
New catalogue blocks and a course code and length. Update Rooster LMS, Rooster LMS Pro and Rooster LTI together.

= 2.2.1 =
Admin improvements: menus that follow direct links, filters with "Select all shown" and "Clear". Update Rooster LMS and Rooster LMS Pro together.

= 2.2.0 =
Tidier calendar menus and explanation buttons, and what Rooster LMS Pro's appointments need. Update Rooster LMS and Rooster LMS Pro together.

= 2.1.0 =
A cleaner buy box on the course page, the events showcase's new card and a fix to the events filters.

= 2.0.0 =
The certificate designer with starter designs and each organisation's own logo and signatures, enrolment on approval, course archiving, certificate points, filters that take several values, and one consistent admin across Rooster LMS, LMS Pro and Rooster LTI.

= 1.3.0 =
Manage a learner's lessons and course from their page, give every admin screen your own layout, and fixes for Firefox and for sites that hide wp-login.php.

= 1.2.0 =
Saving a quiz now re-grades its past attempts when a question's answers change; answers staff corrected by hand keep their corrections.
