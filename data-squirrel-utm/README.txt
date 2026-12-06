=== DataSquirrel – UTM Tracking for Gravity Forms ===
Tags: utm, attribution, gravity forms, google sheets, tracking
Requires at least: 5.8
Requires PHP: 7.4
Stable tag: 1.8.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Capture. Stash. Connect. Never lose a lead's trail.

== Description ==
DataSquirrel captures first-touch campaign attribution and maps it to native Gravity Forms hidden fields. Developed by Stehan van Zyl | Functions Incorporated.

Supports standard and additional UTMs, configurable custom utm_* keys, advertising click IDs, landing page, referrer and capture timestamp. Automatic matching and manual mapping are supported. Squirrel Sync (optional) writes Gravity Forms entries to Google Sheets: each form to its own spreadsheet and tab, with the fields you choose, on a schedule or on demand. Capture itself makes no external requests; Google is only contacted when you connect Squirrel Sync.

== Installation ==
1. Deactivate the original UTM plugin or Steno, if installed.
2. Upload the DataSquirrel ZIP via Plugins > Add New > Upload Plugin and activate.
3. Open DataSquirrel > Squirrel Capture and open a form. Tick the data to store (or use Common UTMs) and click Save tracking. DataSquirrel adds a Hidden field for each ticked item that has no field yet.
4. Already have hidden fields? Choose them under Stored in. Fields labelled with the key (for example utm_campaign) are matched automatically. Manual choices take precedence.
5. Clear page caches after changing settings.

== Features ==
DataSquirrel > Features switches each part on or off for this site: UTM tracking (capture and hidden-field filling, Squirrel Capture tab), Reporting (Squirrel Insights and Squirrel Reports tabs) and Google Sheets sync (Squirrel Sync tab and its schedule). A feature that is off does nothing and its tab is hidden; its settings, fields and entries are kept.
To fix the features per environment, add to wp-config.php, listing the ones that are on:
define( 'DATASQUIRREL_FEATURES', 'utm,reports' );
The switches on the Features tab are then locked. Updating from an older version keeps UTM tracking and Reporting on, and Google Sheets sync on only where it was already set up.

== Squirrel Sync (Google Sheets) ==
1. Open DataSquirrel > Squirrel Sync and follow the one-time setup: create a Google Cloud project, turn on the Google Sheets API, set up the consent screen (Internal for Google Workspace; otherwise External and Publish app, because Testing mode signs you out after 7 days), and create a Web application client with the redirect URI shown on the screen.
2. Paste the Client ID and Client secret, save, and click Sign in with Google.
3. Choose the sync schedule (manual, every 15 minutes, hourly, twice a day or daily). WordPress runs it when the site gets visits; use a real server cron for exact timing.
4. For each form: turn on sync, paste a spreadsheet link (or leave it empty to create one), set the tab name, choose all existing entries or only new ones, pick the fields, and click Save & sync now.
Rows are only added: each entry is written once. Edits, trash and spam in Gravity Forms do not change the sheet. Values are written as plain text, so a submitted formula is never run. Row 1 holds the column names.

== Frequently Asked Questions ==
= How long is data retained? =
First tagged visit in the current browser tab, up to 24 hours. Later tagged visits do not overwrite the existing record during that window. If sessionStorage is blocked, same-page capture can still work.
= Does it use cookies? =
No cookies or localStorage. It uses sessionStorage. Session storage and advertising click IDs may require consent; no consent manager integration is included. Configure your consent solution to gate the capture script where required.
= Does it send data to third parties? =
No background network requests. Data is submitted with the form and saved in mapped native entry fields. Landing page and referrer omit query strings and fragments.
= How can I test it? =
Visit a form page with ?utm_source=facebook&utm_medium=paid_social&utm_campaign=datasquirrel_test, navigate within the same tab, submit, and inspect Forms > Entries. Test AJAX and multi-page forms separately.
= Will existing mappings survive? =
DataSquirrel 1.0.0 settings retain the same option key. Steno and older original plugin mappings are not migrated. Historical entries are not modified.

== Updates ==
Updates arrive in Plugins > Updates from the plugin's GitHub releases (github.com/StenoChey/DataSquirrel-updates). No account or key is needed.

== Changelog ==
= 1.8.0 =
Features tab: switch UTM tracking, Reporting and Google Sheets sync on or off per site, or lock them per environment with DATASQUIRREL_FEATURES in wp-config.php. Turned-off features stop running (no front-end script, no field filling, no sync schedule) and their tabs are hidden; settings are kept.
= 1.7.0 =
Squirrel Sync: write Gravity Forms entries to Google Sheets with your own Google sign-in. Per form: spreadsheet (existing or created), tab, fields, and a start from all or only new entries. Schedule via WP-Cron (manual, 15 minutes, hourly, twice daily, daily), Sync now buttons, and connection and last-sync status on the screen.
= 1.6.2 =
Fix: administrators got "Not permitted" when creating tracking fields; Gravity Forms permissions are now checked the way Gravity Forms does. Redesigned Squirrel Capture screen: one card per form with a status badge, data grouped into Campaign, Ad click IDs and Visit details with plain-language names, quick select (Common UTMs / All / None), a live status per row, and one Save that both adds missing hidden fields and stores field choices.
= 1.6.1 =
GPL-2.0-or-later licence (LICENSE.txt), updated readme and changelog.
= 1.2.0 – 1.6.0 =
Updates from GitHub releases in Plugins > Updates. Add fields: create selected hidden UTM fields on a form from the DataSquirrel screen. Monthly lead source report with print. Additional UTM keys and advertising click IDs.
= 1.1.0 =
Branded admin dashboard, mascot menu icon, collapsible form mappings, mapped-field counts, tagline and improved documentation. Removed legacy Steno payload fallback.
= 1.0.0 =
Initial standalone DataSquirrel release.

== Release notes ==
WordPress and Gravity Forms are required. PHP and JavaScript syntax checks are not a substitute for live integration testing. WordPress compatibility, directory listing eligibility and licensing have not been formally verified.

1.4.0: Added Insights reporting with per-form/date filters, source percentages of active entries and mapping warnings. No extra database. Reports use current mappings; historical missing data stays unattributed. Limit 50,000 entries per report.

1.4.0 — Squirrel Capture, Insights and Reports
Calendar-month reporting and previous-month comparisons, per-form source shares, top campaigns, print/save-as-PDF manually via browser. No scheduled emails. Current month compared with full previous month and labeled incomplete. The former rolling period filters are replaced by calendar-month selection. Each month's scan is capped at 50,000 entries; no partial report is shown. Existing capture settings are retained. Reports use current mappings and active entries only.

Version 1.4.0: Squirrel Capture includes a per-form Add missing tracking fields button. Save pending settings first. Native hidden fields are appended and automatically matched via their admin labels. Includes configured custom UTM keys. Back up forms and test on staging before use.


= 1.5.0 =
Per-form opt-in tracking selection. Apply creates only selected missing hidden fields. Deselecting stops future DataSquirrel population without deleting Gravity Forms fields or historical data. Existing mappings are initially selected on upgrade; new forms start with none unless matching fields already exist. Reports retain historical mappings.

= 1.6.0 =
GitHub stable-release update channel. Public releases only; no credential embedded. WordPress 5.8+ required for update discovery. Front-end attribution still makes no external network requests; WordPress update checks contact GitHub.

== License ==
DataSquirrel is free software: you can redistribute it and/or modify it under the terms of the GNU General Public License, version 2 or (at your option) any later version. See LICENSE.txt.
Copyright Stehan van Zyl | Functions Incorporated.
