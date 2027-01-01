=== RMD Site Settings ===
Contributors: reicheltmediadesign
Tags: disable comments, xmlrpc, wp_head, dashboard, settings
Requires at least: 6.8
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.12.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Basic site settings in one place: disable comments, switch off XML-RPC, clean up wp_head and tidy the dashboard.

== Description ==

RMD Site Settings collects basic switches that most business sites need, on one settings page for administrators. Every part is off until you switch it on, except the support widget.

* Disable comments everywhere or for selected post types: comment forms, trackbacks and pingbacks, the Comments menu, discussion settings, comment feeds, the comments REST endpoint, the Recent Comments widget and the comment blocks.
* Optionally keep showing existing comments while no new ones can be written.
* Delete existing comments: all, by post type or spam only. Notes in the block editor are kept.
* Disable XML-RPC completely.
* Remove the emoji script, generator tag, shortlink, oEmbed discovery links, REST API link and RSD link from the page head.
* Dashboard widget "Need help or support?" with the contact details of reichelt media.design (on by default, no external requests).
* Hide the welcome panel, the "WordPress Events and News" and "Quick Draft" widgets and set an own admin footer text.
* Let other roles, for example editors, edit or view the navigation menus via an own "Menus" item in the admin menu.
* Give roles access to post types and to admin pages of plugins and the theme they cannot open otherwise.
* Disable application passwords per role, list the existing ones with user and role and delete selected ones or all.
* Overview of installed plugins and themes with pending updates and the date of their latest release.

== Installation ==

1. Upload the plugin zip under Plugins → Add New → Upload.
2. Activate the plugin.
3. Go to Settings → Site settings.

== Frequently Asked Questions ==

= Are notes in the block editor affected? =

No. Notes (WordPress 6.9+) are stored as comments of the type "note"; they keep working and are never deleted.

= What happens when I deactivate the plugin? =

Everything returns to the WordPress defaults. Comments deleted with the delete tool stay deleted.

== Changelog ==

= 0.12.0 =
* Status report: the dashboard can ask the site to send its report now. The request is signed with the key of the site, carries no data and starts only the usual report.

= 0.11.0 =
* Status report: includes how the security recommendations of the overview tab are met (XML-RPC, application passwords, file editor, inactive plugins, generator tag, comments), so the dashboard can show them per site.

= 0.10.1 =
* Fix: "Delete comments" on the Comments tab no longer discards comment settings that were changed but not saved yet; it saves them as well.

= 0.10.0 =
* Status report: includes from when until when the site's certificate is valid and who issued it, so the dashboard can warn before it expires.

= 0.9.0 =
* Status report: includes the main switches of WP Fastest Cache, so the dashboard can compare them with the recommended configuration.

= 0.8.0 =
* New: Overview tab with security recommendations for the site and the settings of all tabs at a glance.

= 0.7.2 =
* Status report: includes the backup schedule of RMD Backup WordPress and the result of each profile's last run.

= 0.7.1 =
* Status report: names the Site Health tests that did not pass instead of sending the counters only.

= 0.7.0 =
* New: optional status report. Sends a signed, technical report (versions, plugins and themes with pending updates) to a monitoring endpoint of the site's maintainer once a day, after updates and on demand. Off unless set up in wp-config.php.

= 0.6.1 =
* Security tab: the update overview shows the days since the latest release of each plugin and theme, coloured from green to red.

= 0.6.0 =
* New: Security tab with two sections.
* New: disable application passwords per role, list the existing ones with user and role and delete selected ones or all.
* New: overview of installed plugins and themes with pending updates, automatic updates and the date of their latest release on WordPress.org.
* XML-RPC and application passwords that are already switched off elsewhere (for example by a must-use plugin) are shown as such.

= 0.5.0 =
* New: Admin access tab – give roles access to post types and to admin pages of plugins and the theme they cannot open otherwise.

= 0.4.0 =
* New: the Menus tab shows how many users each role has; hover to list them.

= 0.3.0 =
* New: let other roles, for example editors, edit or view the navigation menus via an own "Menus" item in the admin menu.

= 0.2.2 =
* Support widget: buttons without icons.

= 0.2.1 =
* Support widget: calmer design with the logo, an info button and email and phone as buttons.

= 0.2.0 =
* New: dashboard widget "Need help or support?" with the contact details of reichelt media.design, on by default.

= 0.1.0 =
* Initial release.
