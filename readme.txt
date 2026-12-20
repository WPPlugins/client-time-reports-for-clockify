=== Client Time Reports for Clockify ===
Contributors: viralmesh
Tags: clockify, time tracking, client reports, reports, freelance
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.0.16
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create secure client-facing time reports from Clockify.

== Description ==

Client Time Reports for Clockify connects a WordPress site to Clockify and creates secure, noindex client report pages from tracked Clockify time.

The plugin includes:

* Clockify API connection.
* Workspace ID setup.
* Clockify client and project import helper.
* Client records mapped to Clockify clients or selected projects.
* Manual report sync from the WordPress admin area.
* Manual client report email from the WordPress admin area.
* Cron-based report refresh.
* Scheduled report emails for active clients.
* Secure client report URLs.
* Noindex/noarchive report protection.
* Current-period reports with tracked and billable time.
* Billing-period options for weekly, monthly and quarterly reporting.
* Optional allocated-hours and cost-estimate display.

The plugin only connects to Clockify after a site administrator enters a Clockify API key and Workspace ID.

== Commercial add-on ==

Client Time Reports for Clockify is fully functional as a free plugin. Its included features can be used without a ViralMESH account or payment.

A separate paid Pro add-on is available from ViralMESH for agencies and freelancers that need advanced reporting, branded report layouts, PDF exports, report snapshots, billing insights, extended email automation and white-label presentation options.

The Pro add-on is not required to use this plugin.

More information: https://viralmesh.co.uk/client-time-reports-for-clockify-pro/

== External services ==

This plugin connects to Clockify, a third-party time tracking service provided by CAKE.com, to import clients/projects and generate time report data.

Service used: Clockify API and Clockify Reports API.

What the service is used for:

* To test the saved Clockify API connection.
* To fetch available Clockify workspaces when automatic workspace detection is needed.
* To fetch Clockify clients and projects so they can be selected in WordPress.
* To request detailed time report data for the selected report period, Clockify client ID and/or selected Clockify project IDs.

What data is sent and when:

* The saved Clockify API key is sent in the request headers when the administrator tests the connection, imports clients/projects, manually syncs a client report, or runs the cron sync.
* The saved Clockify Workspace ID is included in Clockify API URLs when importing clients/projects and requesting report data.
* When syncing a report, the plugin sends the report date range, timezone, selected Clockify client ID if configured, and selected Clockify project IDs if configured.
* The plugin receives Clockify client names, project names, report totals, time-entry dates, descriptions, project names, task names, durations and billable status, then stores the report snapshot in the WordPress database.

Clockify API documentation: https://docs.clockify.me/
Clockify API overview: https://clockify.me/help/getting-started/clockify-api-overview
CAKE.com Terms of Use: https://cake.com/terms
CAKE.com Privacy Policy: https://cake.com/privacy

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` or install the ZIP through WordPress.
2. Activate the plugin.
3. Go to Client Time Reports > Settings.
4. Enter your Clockify API key and Workspace ID.
5. Fetch Clockify clients/projects.
6. Add clients and run a manual sync.
7. Optional: add the generated cPanel cron command so the plugin checks every 10 minutes for report updates and scheduled emails.

== Frequently Asked Questions ==

= Where do I find my Workspace ID? =

Open Clockify in your browser, go to Workspace settings, and paste the full Workspace settings URL, for example `https://app.clockify.me/workspaces/YOUR-WORKSPACE-ID/settings#settings`, or paste just the Workspace ID.

= Does the plugin send data anywhere other than Clockify? =

No. The plugin sends Clockify API requests to Clockify only. It does not send report data to ViralMESH or any separate reporting service.

= Are public report pages indexable by search engines? =

No. Report pages include noindex/noarchive protection, and the plugin also adds a disallow rule for the configured report slug in robots.txt.

= Is this plugin fully functional without the Pro add-on? =

Yes. The WordPress.org plugin is fully functional for connecting to Clockify, creating client records, syncing reports and sending scheduled report emails. The Pro add-on is a separate plugin for additional agency reporting, branding, export and automation features.

== Changelog ==

= 2.0.16 =
* Declare the optional invoice date explicitly nullable for newer PHP versions.
* Verified activation on WordPress 7.2.

= 2.0.15 =
* Added a translator comment for the fallback client ID label used in cron output.

= 2.0.14 =
* Added a modest Features & Help admin page with setup guidance, free-plugin capabilities and a link to the separate Pro add-on.
* Added a Commercial add-on section to the readme explaining that the free plugin is fully functional and that Pro is a separate optional product.
* Added an FAQ clarification that the WordPress.org plugin works fully on its own.

= 2.0.13 =
* Updated client handling so multiple client records can be created and reported.
* Removed comparative product screens and wording from the WordPress.org package.
* Updated cron so it can sync active clients and send scheduled report emails for active clients.
* Added an External services disclosure for Clockify, including API usage, data sent, Terms of Use and Privacy Policy links.

= 2.0.12 =
* Removed the manual load_plugin_textdomain() call because WordPress.org automatically loads translations for hosted plugins.

= 2.0.11 =
* Added the languages folder and translation template so the declared plugin Domain Path exists in the WordPress.org package.

= 2.0.10 =
* Final pre-submission cleanup for the WordPress.org package.
* Matched the internal plugin version constant to the public plugin header.
* Removed the separate changelog HTML file from the plugin ZIP package.

= 2.0.9 =
* Final Plugin Check CSV cleanup for remaining nonce-helper and custom table update caching warnings.

= 2.0.8 =
* Fixed Plugin Check CSV findings around custom database table queries, admin input handling, translator comments and report output escaping.
* Re-checked PHP syntax and ZIP integrity after the CSV cleanup pass.

= 2.0.7 =
* Final pre-submission housekeeping pass.
* Updated changelog entries so the Setup page and report duration fixes are included in the package metadata.
* Re-checked package integrity and PHP syntax.

= 2.0.6 =
* Improved Clockify duration parsing so tracked time does not save as zero when Clockify returns alternative duration formats.
* Polished the public client report styling.

= 2.0.5 =
* Expanded the Setup page into a guided checklist.
* Added cron guidance to Setup.
* Added scheduled email settings to Setup.
* Added report display settings to Setup.

= 2.0.4 =
* Simplified the Setup page Workspace URL instructions.
* Removed the standalone save-only button from Setup.
* Kept only Save and test connection plus Save and fetch clients/projects.
* Improved the example URL display so it looks like guidance rather than pre-filled content.

= 2.0.3 =
* Added Save and fetch clients/projects so setup values are saved before import.
* Added one-workspace auto-detection from the Clockify API key when Workspace ID is blank.
* Clarified that Clockify uses API-key authentication rather than a normal login/OAuth connection.

= 2.0.2 =
* Improved the Clockify setup page styling.
* Clarified that the Workspace ID field accepts the full Clockify workspace settings URL or just the ID.

= 2.0.1 =
* Added a guided setup page for Clockify API key, Workspace ID and client/project import.
* Improved Workspace ID handling so users can paste either the full Clockify workspace URL or just the ID.
* Improved Clockify import error messages.

= 2.0.0 =
* Improved setup guidance and report workflow wording.

= 1.0.9 =
* Added clearer Settings-page wording explaining that the cPanel cron checks every 10 minutes.
* Changed the cron sync guard so reports can refresh on the 10-minute schedule.
* Added a Run cron check now button so admins can verify the cron workflow from Settings.

= 1.0.8 =
* Improved admin guidance around the reporting workflow.

= 1.0.7 =
* Tidied the admin styling for checkboxes, toggles, action buttons and saved-client controls.
* Improved the Saved clients table report link and action button layout.

= 1.0.6 =
* Added scheduled email and cron support.

= 1.0.5 =
* Fixed invoice-created date persistence/display on synced reports.
* Added schema migration checks for invoice date fields.
* Added clearer admin notice reminding users to sync after changing billing date settings.

= 1.0.4 =
* Restored polished client-facing report styling.
* Added billing-period options for weekly, monthly and quarterly clients.
* Added client options for week start day, custom monthly cycles, invoice time, allocated hours, hourly billing and cost visibility.

= 1.0.3 =
* Added a manual Email report action for saved clients.
* Added a simple HTML report email using the latest generated report snapshot.
* Added safeguards when a client email or report snapshot is missing.

= 1.0.2 =
* Added saved client email addresses to the Clients table.
* Added update-time rewrite-rule refresh so generated report URLs work after plugin updates.
* Added a plain-permalink fallback for secure report URLs.

= 1.0.1 =
* Improved the client admin screen with Clockify client and project dropdown selectors.

= 1.0.0 =
* First WordPress.org-compliant release.
