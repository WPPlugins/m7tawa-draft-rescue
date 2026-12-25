=== M7tawa Draft Rescue ===
Contributors: aymanabdullahdev
Tags: drafts, editorial workflow, content management, content audit, publishing
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find forgotten drafts, assess completeness, organize recovery, and track how many rescued drafts reach publication.

== Description ==

Your next great article might already be in your drafts.

M7tawa Draft Rescue helps site managers and writers find unfinished work and decide what deserves a second look. It does not replace the WordPress editor or publish content automatically.

= Find and prioritize drafts =
* Configurable inactivity thresholds, based on the last saved modification date.
* Dashboard totals for all drafts, active forgotten drafts, high-scoring forgotten drafts, and the longest-neglected drafts.
* Structural completeness score using the title, word count, featured image, subheadings, category and excerpt. The word criterion awards partial points; unavailable criteria are excluded. Scores are not editorial or factual approval.
* Search, content type, author ID, category, age, queue status, score, image and word-count filters, with sorting and pagination.
* Refresh the index in batches of 1 to 100 drafts (25 by default). Scan one batch at a time, or use the continuous scan with a stop button. Score, word and image filters depend on the current index. Saved drafts are reindexed on supported changes.
* Local keyword and text overlap suggestions for individual drafts, checking up to 80 candidate drafts and showing the closest matches. These are suggestions, not an exhaustive duplicate or semantic analysis.

= Recover content safely =
* Resume a draft in its normal editor, or use WordPress preview.
* Mark priorities, defer until a date, exclude from forgotten-draft reminders, and save an internal editorial note.
* Site managers can explicitly reassign drafts to eligible users.
* Move a draft to the WordPress Trash only after explicit confirmation, when Trash is enabled and the user has deletion permission. WordPress' usual Trash retention policy still applies.
* No automatic publication, content rewriting or permanent deletion of posts.
* Site managers have a shared view within their WordPress permissions. Other users access only their own editable drafts.

= Track recovery =
* Record recovery when the Resume draft action is used, or an active forgotten draft moves to review, scheduling or publication.
* Report recovery start, previous inactivity, first publication after recovery, and current status.
* See how many tracked drafts reached publication at least once. Results exclude trashed or deleted posts; the report is limited to tracked content after activation.
* Filter recovery cohorts by start date.
* Optional dashboard widget, daily email reminders and Monday weekly email summary. Emails are off by default, contain only aggregate counts, and go to the site's configured administrator email via WordPress mail. Timing around 9 AM uses the site's timezone and depends on WP-Cron.

= Lightweight and local =
* Standard posts are enabled by default; public editable pages and custom types can be enabled.
* No custom database tables, external APIs, AI provider, account, telemetry or tracking.
* No frontend assets. Only the plugin's admin screen loads its stylesheet and script.
* English source strings and an included Arabic translation, with RTL/LTR support.

Developed by Ayman Abdullah — M7tawa.

== Installation ==

1. Upload the ZIP through Plugins > Add New > Upload Plugin, or install from the plugin directory once available.
2. Activate M7tawa Draft Rescue.
3. Go to Tools > Draft Rescue in the WordPress admin.
4. Set the scan batch size in Settings. Use Scan one batch to control each batch, or Scan all accessible drafts to continue automatically.
5. Open Settings as a site manager to configure the word target, inactivity limits, supported content types and optional reminders.
6. Use Resume draft to record recovery and continue editing.

== Frequently Asked Questions ==

= Does the plugin delete or publish drafts automatically? =

No. It never publishes or permanently deletes posts. A permitted user can explicitly confirm moving a draft to WordPress Trash only if Trash is enabled. The site's standard Trash retention policy applies.

= Does the completeness score guarantee that an article is ready to publish? =

No. It is a structural estimate. Review the draft, verify its facts, and apply your editorial requirements before publishing.

= Why do score filters show fewer drafts than my total? =

Score, word and featured-image filters use the current index. Run a scan after activation, changing the word target or when the index needs refreshing. The visible card itself calculates the current score.

= Does scanning change the draft's modification date? =

No. Scanning stores only plugin metadata. Saving editorial notes, priority, deferral or exclusion does not update the post itself. Explicitly reassigning a draft uses WordPress's standard post update behavior.

= Is the similarity scan a plagiarism checker? =

No. It compares local terms in draft titles and a bounded portion of draft text. It searches a limited set of candidates and cannot guarantee that every similar draft is found.

= Will reminders be sent automatically when I activate the plugin? =

No. Daily and weekly email are disabled by default. The site manager may enable them in Settings. WordPress mail delivery and scheduled events depend on the site's configuration.

= Can authors see other authors' drafts? =

Non-manager users see only their own editable drafts in this plugin. The manager view still respects the relevant WordPress capabilities. The plugin does not change WordPress user roles or access to other admin screens.

= What happens when I deactivate or uninstall? =

Deactivation clears the plugin's scheduled event and preserves settings and metadata. Uninstall removes only the plugin's own option and metadata, leaving drafts and other WordPress content intact.

== Privacy ==

The plugin processes draft content and metadata locally and stores private recovery metadata in the WordPress database. It does not send draft bodies, titles or user information to external services. Optional reminder and summary email sends aggregate counts and an admin link to the site's configured administrator address using WordPress mail. If the site uses an external mail provider, that site's mail configuration applies.

== Changelog ==

= 1.0.2 =
* Moved Draft Rescue to Tools and updated its admin links without changing access permissions.
* Removed bundled translations in favor of WordPress.org language packs.

= 1.0.1 =
* Added a configurable scan limit and manual or continuous scanning with ID-based progression.
* Reduced duplicate metadata joins in filtered lists and cached scoped dashboard totals briefly.
* Updated the Arabic translation loading and translated the new scan settings.

= 1.0.0 =
* Initial release with the draft dashboard, structural scoring, indexed filters, bounded similarity suggestions, safe draft management, recovery tracking, and optional reminders.
