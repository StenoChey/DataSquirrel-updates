=== DataSquirrel – UTM Tracking for Gravity Forms ===
Tags: utm, attribution, gravity forms, marketing, tracking
Requires at least: 5.8
Requires PHP: 7.4
Stable tag: 1.6.2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Capture. Stash. Connect. Never lose a lead's trail.

== Description ==
DataSquirrel captures first-touch campaign attribution and maps it to native Gravity Forms hidden fields. Developed by Stehan van Zyl | Functions Incorporated.

Supports standard and additional UTMs, configurable custom utm_* keys, advertising click IDs, landing page, referrer and capture timestamp. Automatic matching and manual mapping are supported. No external API, RED-i, webhook or separate attribution database.

== Installation ==
1. Deactivate the original UTM plugin or Steno, if installed.
2. Upload the DataSquirrel ZIP via Plugins > Add New > Upload Plugin and activate.
3. Open DataSquirrel > Squirrel Capture and open a form. Tick the data to store (or use Common UTMs) and click Save tracking. DataSquirrel adds a Hidden field for each ticked item that has no field yet.
4. Already have hidden fields? Choose them under Stored in. Fields labelled with the key (for example utm_campaign) are matched automatically. Manual choices take precedence.
5. Clear page caches after changing settings.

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
