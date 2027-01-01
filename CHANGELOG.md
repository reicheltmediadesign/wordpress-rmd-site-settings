# Changelog

All notable changes to this plugin are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

## [0.12.0] – 2027-01-01

### Added

- Status report: the dashboard can ask the site to send its report now, for sites whose WP-Cron rarely runs or to see a change at once. The request is signed with the key of the site, carries no data and starts only the usual report; requests without a valid, fresh signature are ignored.

## [0.11.0] – 2027-01-01

### Added

- Status report: how the security recommendations of the overview tab are met (XML-RPC, application passwords, file editor, inactive plugins, generator tag, comments), so the dashboard can show them per site. A report is also sent a minute after the settings of this plugin are saved.

## [0.10.1] – 2027-01-01

### Fixed

- Comments tab: *Delete comments* discarded comment settings that were changed but not saved yet. The delete tool is now part of the settings form and saves them as well, so comments can be disabled and the existing ones deleted in one step. It is shown as a separate box below *Save Changes*.

## [0.10.0] – 2026-12-30

### Added

- Status report: from when until when the site's certificate is valid and who issued it, so the dashboard can warn before it expires and tell whether it is renewed automatically. The site reads the certificate with a TLS handshake to its own address; hosts that block this report no dates.

## [0.9.0] – 2026-12-28

### Added

- Status report: the main switches of WP Fastest Cache (cache, preload, logged-in users, mobile, Gzip, browser caching, emojis, minify, combine) and what it clears for a new and an updated post, so the dashboard can compare them with the recommended configuration. A report is also sent a minute after those settings were saved.

## [0.8.0] – 2026-12-27

### Added

- Overview tab, shown first: security recommendations (pending updates, XML-RPC, application passwords, file editor, `WP_DEBUG`, HTTPS, PHP version, inactive plugins, generator tag, comments, status report) with the current state and a link to the setting, and the settings of all tabs at a glance.

## [0.7.2] – 2026-12-27

### Added

- Status report: the backup profiles of RMD Backup WordPress with their schedule (interval, time, time zone, next planned run, parts, remote copy) and the status, duration and size of each profile's last run. A report is also sent a minute after the profiles were saved.

## [0.7.1] – 2026-12-27

### Added

- Status report: besides the Site Health counters the report now names the tests that did not pass (test, headline, critical or recommended). WordPress' scheduled Site Health check runs in an own daily event ten minutes before the report and on *Send report now*; the findings are stored in `rmd_ss_health_issues`.

## [0.7.0] – 2026-12-27

### Added

- Status report: sends a signed, technical report (versions of WordPress, PHP and the database, installed plugins and themes with versions and pending updates, Site Health counters, date of the last backup) to a monitoring endpoint once a day, a minute after updates and on demand. Active only if `wp-config.php` defines `RMD_SS_REPORT_URL` and `RMD_SS_REPORT_KEY`; without them nothing is sent. The Security tab shows the recipient, the result of the last report and a *Send report now* button.

## [0.6.1] – 2026-11-27

### Changed

- Updates: the "Last updated" column shows the days since the latest release in front of the date, coloured by age (up to 30 days green, 90 light green, 180 yellow, 365 orange, older red). This replaces the "more than two years ago" marker.

## [0.6.0] – 2026-11-27

### Added

- Security tab with the sections "Application passwords" and "Updates".
- Updates: overview of all installed plugins and themes with version, pending update, automatic updates and the date of the latest release in the WordPress.org directory (fetched on demand, stored in `rmd_ss_release_dates`). Releases older than two years and plugins closed in the directory are marked.
- XML-RPC and application passwords: when a must-use plugin or another plugin already switches them off, the checkboxes are shown ticked and greyed out with a note instead of suggesting a choice; the stored setting is kept.
- Application passwords: switch off application passwords per role (`wp_is_application_passwords_available_for_user`). Existing passwords of a switched-off role stop working without being deleted; users with several roles keep them as long as one role may use them. A table lists all existing application passwords with user, role, name, creation date, last use and status; selected ones or all of them can be deleted there.

## [0.5.0] – 2026-11-14

### Added

- Admin access tab: give roles access to post types and to admin pages of plugins and the theme (e.g. editors to a theme options page that needs `manage_options`). A post type comes with all its capabilities. An admin page gets the capabilities it needs only while the admin menu is built, on its own screens and when its Settings API form is saved via `options.php`; menu items that would become visible otherwise are removed. Capabilities for users, roles, plugins, themes, updates and the network are never granted, and the WordPress settings groups and this plugin's settings cannot be saved that way.

## [0.4.0] – 2026-11-04

### Added

- Menus tab: a badge next to each role shows how many users have it; hovering or focusing it lists their display and login names.

## [0.3.0] – 2026-11-04

### Added

- Menus: give roles without the `edit_theme_options` capability (e.g. editors) access to the navigation menus – *Edit* or *View only*, per role. They get an own "Menus" item in the admin menu. *Edit* opens the WordPress menu screen; the capability is granted only for that screen and its AJAX actions, so widgets, the Customizer and theme settings stay closed. *View only* lists menu locations and menus with their items.

## [0.2.2] – 2026-11-01

### Fixed

- Support widget: buttons without icons ("Write an email", "Call"); the icons were misaligned on some sites.

## [0.2.1] – 2026-11-01

### Changed

- Support widget: calmer design without the coloured bar, full logo with an info button that links to the website, email and phone as buttons side by side (email first). The postal address is no longer shown.

## [0.2.0] – 2026-11-01

### Added

- Admin area: dashboard widget "Need help or support?" with the contact details of reichelt media.design. On by default for all users, can be switched off in the settings or hidden per user under Screen Options. Logo and contact details ship with the plugin.

## [0.1.0] – 2026-10-31

### Added

- Comments: disable everywhere or for selected post types, optionally keep showing existing comments. Covers comment forms, trackbacks and pingbacks, the Comments menu and screens, discussion settings, comment feeds, the `X-Pingback` header, the comments REST endpoint, the comment XML-RPC methods, the Recent Comments widget, comment blocks and the dashboard. Notes (`note` comment type) keep working.
- Delete tool for existing comments: all, by post type or spam only; comment counts are recalculated per post.
- XML-RPC: switch off completely.
- Page head: remove emoji script, generator tag, shortlink, oEmbed discovery links, REST API link and RSD link.
- Admin area: hide the welcome panel and the "Events and News" and "Quick Draft" widgets, own admin footer text.
- Updates from GitHub releases.
