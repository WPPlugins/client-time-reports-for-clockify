<?php
/**
 * Plugin Name: Client Time Reports for Clockify
 * Plugin URI: https://viralmesh.co.uk/
 * Description: Create secure client-facing time reports from Clockify with multi-client reporting, billing-period options, manual sync, scheduled report email, secure report URLs and noindex protection.
 * Version: 2.0.16
 * Author: VialMESH
 * Author URI: https://viralmesh.co.uk
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: client-time-reports-for-clockify
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) { exit; }

define('CTRFC_VERSION', '2.0.15');
define('CTRFC_FILE', __FILE__);
define('CTRFC_DIR', plugin_dir_path(__FILE__));
define('CTRFC_URL', plugin_dir_url(__FILE__));

final class CTRFC_Plugin {
    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('admin_menu', array($this, 'admin_menu'));
        add_action('admin_enqueue_scripts', array($this, 'admin_assets'));
        add_action('wp_enqueue_scripts', array($this, 'frontend_assets'));
        add_action('admin_post_ctrfc_save_settings', array($this, 'save_settings'));
        add_action('admin_post_ctrfc_test_clockify', array($this, 'test_clockify'));
        add_action('admin_post_ctrfc_fetch_clockify', array($this, 'fetch_clockify'));
        add_action('admin_post_ctrfc_save_client', array($this, 'save_client'));
        add_action('admin_post_ctrfc_delete_client', array($this, 'delete_client'));
        add_action('admin_post_ctrfc_sync_client', array($this, 'sync_client_action'));
        add_action('admin_post_ctrfc_email_report', array($this, 'email_report_action'));
        add_action('admin_post_ctrfc_run_cron_now', array($this, 'run_cron_now_action'));
        add_action('rest_api_init', array($this, 'register_rest_routes'));
        add_action('init', array($this, 'rewrite_rules'));
        add_filter('query_vars', array($this, 'query_vars'));
        add_action('template_redirect', array($this, 'maybe_render_report'));
        add_filter('robots_txt', array($this, 'robots_txt'), 10, 2);
        add_action('admin_init', array($this, 'maybe_update_schema'));
    }

    public static function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $clients = self::table('clients');
        $reports = self::table('reports');
        $entries = self::table('entries');
        dbDelta("CREATE TABLE {$clients} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            active tinyint(1) unsigned NOT NULL DEFAULT 1,
            client_name varchar(190) NOT NULL DEFAULT '',
            contact_name varchar(190) NOT NULL DEFAULT '',
            email varchar(190) NOT NULL DEFAULT '',
            clockify_client_id varchar(190) NOT NULL DEFAULT '',
            clockify_project_ids longtext NULL,
            clockify_shared_url text NULL,
            hourly_rate decimal(12,2) NOT NULL DEFAULT 0.00,
            billing_frequency varchar(20) NOT NULL DEFAULT 'monthly',
            billing_cycle_type varchar(30) NOT NULL DEFAULT 'calendar',
            custom_start_day tinyint(2) unsigned NOT NULL DEFAULT 1,
            week_start_day varchar(20) NOT NULL DEFAULT 'monday',
            next_invoice_date date NULL,
            invoice_time varchar(5) NOT NULL DEFAULT '18:30',
            allocated_hours decimal(12,2) NOT NULL DEFAULT 0.00,
            unlimited_hours tinyint(1) unsigned NOT NULL DEFAULT 0,
            show_costs tinyint(1) unsigned NOT NULL DEFAULT 1,
            access_token varchar(128) NOT NULL,
            last_sync_at datetime NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY access_token (access_token)
        ) {$charset};");
        dbDelta("CREATE TABLE {$reports} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            client_id bigint(20) unsigned NOT NULL,
            period_start datetime NOT NULL,
            period_end datetime NOT NULL,
            invoice_created_at datetime NULL,
            generated_at datetime NOT NULL,
            total_seconds bigint(20) unsigned NOT NULL DEFAULT 0,
            billable_seconds bigint(20) unsigned NOT NULL DEFAULT 0,
            estimated_value decimal(12,2) NOT NULL DEFAULT 0.00,
            retainer_seconds bigint(20) unsigned NOT NULL DEFAULT 0,
            extra_seconds bigint(20) unsigned NOT NULL DEFAULT 0,
            extra_value decimal(12,2) NOT NULL DEFAULT 0.00,
            PRIMARY KEY (id),
            KEY client_id (client_id),
            KEY generated_at (generated_at)
        ) {$charset};");
        dbDelta("CREATE TABLE {$entries} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            report_id bigint(20) unsigned NOT NULL,
            client_id bigint(20) unsigned NOT NULL,
            entry_date datetime NULL,
            description text NULL,
            project_name varchar(190) NOT NULL DEFAULT '',
            task_name varchar(190) NOT NULL DEFAULT '',
            duration_seconds bigint(20) unsigned NOT NULL DEFAULT 0,
            billable tinyint(1) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY report_id (report_id),
            KEY client_id (client_id),
            KEY entry_date (entry_date)
        ) {$charset};");
        $defaults = array(
            'api_key' => '',
            'workspace_id' => '',
            'report_slug' => 'client-reports',
            'company_name' => get_bloginfo('name'),
            'default_hourly_rate' => '29.00',
            'clockify_clients_cache' => array(),
            'clockify_projects_cache' => array(),
            'cron_key' => wp_generate_password(32, false, false),
            'auto_email_enabled' => 0,
            'auto_email_days' => array('monday', 'wednesday', 'friday'),
            'auto_email_time' => '17:00',
            'last_cron_run_at' => '',
            'last_cron_message' => '',
        );
        update_option('ctrfc_settings', wp_parse_args(get_option('ctrfc_settings', array()), $defaults), false);
        update_option('ctrfc_version', CTRFC_VERSION, false);
        self::instance()->rewrite_rules();
        flush_rewrite_rules();
    }

    public static function deactivate() { flush_rewrite_rules(); }

    public function maybe_update_schema() {
        $stored_version = get_option('ctrfc_version', '');
        if (CTRFC_VERSION !== $stored_version) {
            self::activate();
            $this->ensure_schema();
            update_option('ctrfc_version', CTRFC_VERSION, false);
        } else {
            $this->ensure_schema();
        }
    }

    private function ensure_schema() {
        global $wpdb;
        $clients = self::table('clients');
        $reports = self::table('reports');

        $client_columns = $wpdb->get_col("SHOW COLUMNS FROM {$clients}", 0); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table schema check using controlled table name.
        if (is_array($client_columns)) {
            if (!in_array('next_invoice_date', $client_columns, true)) {
                $wpdb->query("ALTER TABLE {$clients} ADD next_invoice_date date NULL AFTER week_start_day"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table migration using controlled table name.
            }
            if (!in_array('invoice_time', $client_columns, true)) {
                $wpdb->query("ALTER TABLE {$clients} ADD invoice_time varchar(5) NOT NULL DEFAULT '18:30' AFTER next_invoice_date"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table migration using controlled table name.
            }
        }

        $report_columns = $wpdb->get_col("SHOW COLUMNS FROM {$reports}", 0); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table schema check using controlled table name.
        if (is_array($report_columns) && !in_array('invoice_created_at', $report_columns, true)) {
            $wpdb->query("ALTER TABLE {$reports} ADD invoice_created_at datetime NULL AFTER period_end"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table migration using controlled table name.
        }
    }


    public static function table($name) {
        global $wpdb;
        return $wpdb->prefix . 'ctrfc_' . sanitize_key($name);
    }

    private function settings() {
        $defaults = array(
            'api_key' => '', 'workspace_id' => '', 'report_slug' => 'client-reports',
            'company_name' => get_bloginfo('name'), 'default_hourly_rate' => '29.00',
            'clockify_clients_cache' => array(), 'clockify_projects_cache' => array(),
            'cron_key' => '', 'auto_email_enabled' => 0, 'auto_email_days' => array('monday', 'wednesday', 'friday'), 'auto_email_time' => '17:00',
            'last_cron_run_at' => '', 'last_cron_message' => '',
        );
        return wp_parse_args(get_option('ctrfc_settings', array()), $defaults);
    }

    public function admin_menu() {
        add_menu_page(__('Client Time Reports', 'client-time-reports-for-clockify'), __('Client Time Reports', 'client-time-reports-for-clockify'), 'manage_options', 'ctrfc-dashboard', array($this, 'page_dashboard'), 'dashicons-clock', 56);
        add_submenu_page('ctrfc-dashboard', __('Dashboard', 'client-time-reports-for-clockify'), __('Dashboard', 'client-time-reports-for-clockify'), 'manage_options', 'ctrfc-dashboard', array($this, 'page_dashboard'));
        add_submenu_page('ctrfc-dashboard', __('Setup', 'client-time-reports-for-clockify'), __('Setup', 'client-time-reports-for-clockify'), 'manage_options', 'ctrfc-setup', array($this, 'page_setup'));
        add_submenu_page('ctrfc-dashboard', __('Clients', 'client-time-reports-for-clockify'), __('Clients', 'client-time-reports-for-clockify'), 'manage_options', 'ctrfc-clients', array($this, 'page_clients'));
        add_submenu_page('ctrfc-dashboard', __('Clockify Import', 'client-time-reports-for-clockify'), __('Clockify Import', 'client-time-reports-for-clockify'), 'manage_options', 'ctrfc-import', array($this, 'page_import'));
        add_submenu_page('ctrfc-dashboard', __('Settings', 'client-time-reports-for-clockify'), __('Settings', 'client-time-reports-for-clockify'), 'manage_options', 'ctrfc-settings', array($this, 'page_settings'));
        add_submenu_page('ctrfc-dashboard', __('Features & Help', 'client-time-reports-for-clockify'), __('Features & Help', 'client-time-reports-for-clockify'), 'manage_options', 'ctrfc-help', array($this, 'page_help'));
    }

    public function admin_assets($hook) {
        if (false !== strpos((string) $hook, 'ctrfc')) {
            wp_enqueue_style('ctrfc-admin', CTRFC_URL . 'assets/admin.css', array(), CTRFC_VERSION);
        }
    }

    public function frontend_assets() {
        wp_enqueue_style('ctrfc-frontend', CTRFC_URL . 'assets/frontend.css', array(), CTRFC_VERSION);
    }

    private function header($title, $desc = '') {
        echo '<div class="wrap ctrfc-wrap"><div class="ctrfc-admin-header"><h1>' . esc_html($title) . '</h1>';
        if ($desc) { echo '<p>' . esc_html($desc) . '</p>'; }
        echo '</div>';
        $notice = filter_input(INPUT_GET, 'ctrfc_notice', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $notice = is_string($notice) ? sanitize_text_field($notice) : '';
        if ($notice) { echo '<div class="ctrfc-notice">' . esc_html($notice) . '</div>'; }
    }
    private function footer() { echo '</div>'; }

    public function page_dashboard() {
        global $wpdb;
        $clients_table = self::table('clients');
        $reports_table = self::table('reports');
        $clients = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$clients_table}"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table count using controlled table name.
        $reports = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$reports_table}"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table count using controlled table name.
        $this->header(__('Client Time Reports for Clockify', 'client-time-reports-for-clockify'), __('Create secure client-facing time reports from Clockify with billing-period controls, manual sync, scheduled email and noindex report pages.', 'client-time-reports-for-clockify'));
        $settings = $this->settings();
        if (empty($settings['api_key']) || empty($settings['workspace_id']) || empty($settings['clockify_clients_cache']) || empty($settings['clockify_projects_cache'])) {
            echo '<div class="ctrfc-card ctrfc-setup-banner"><h2>' . esc_html__('Finish Clockify setup', 'client-time-reports-for-clockify') . '</h2><p>' . esc_html__('Add your API key, paste your Workspace ID, then import your Clockify clients and projects before creating your first report.', 'client-time-reports-for-clockify') . '</p><a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=ctrfc-setup')) . '">' . esc_html__('Open setup wizard', 'client-time-reports-for-clockify') . '</a></div>';
        }
        echo '<div class="ctrfc-grid"><div class="ctrfc-card"><span>' . esc_html__('Clients', 'client-time-reports-for-clockify') . '</span><strong>' . esc_html((string) $clients) . '</strong></div>';
        echo '<div class="ctrfc-card"><span>' . esc_html__('Reports', 'client-time-reports-for-clockify') . '</span><strong>' . esc_html((string) $reports) . '</strong></div></div>';
        echo '<div class="ctrfc-card"><h2>' . esc_html__('Getting started', 'client-time-reports-for-clockify') . '</h2><ol><li>' . esc_html__('Add your Clockify API key and Workspace ID in Settings.', 'client-time-reports-for-clockify') . '</li><li>' . esc_html__('Fetch Clockify clients/projects.', 'client-time-reports-for-clockify') . '</li><li>' . esc_html__('Add clients, run a manual sync, then optionally enable scheduled email reports.', 'client-time-reports-for-clockify') . '</li><li>' . esc_html__('Share or email the secure report URL with each client.', 'client-time-reports-for-clockify') . '</li></ol></div>';
        echo '<div class="ctrfc-card ctrfc-pro-info"><span class="ctrfc-kicker">' . esc_html__('Optional agency add-on', 'client-time-reports-for-clockify') . '</span><h2>' . esc_html__('Need more advanced agency reporting?', 'client-time-reports-for-clockify') . '</h2><p>' . esc_html__('This free plugin is fully functional for creating client time reports from Clockify. A separate Pro add-on is available from ViralMESH for agencies that need branded report layouts, PDF exports, report snapshots, advanced billing insights and extended automation.', 'client-time-reports-for-clockify') . '</p><p><a class="button" href="' . esc_url('https://viralmesh.co.uk/client-time-reports-for-clockify-pro/') . '" target="_blank" rel="noopener noreferrer">' . esc_html__('View Pro features', 'client-time-reports-for-clockify') . '</a> <a class="button button-secondary" href="' . esc_url(admin_url('admin.php?page=ctrfc-help')) . '">' . esc_html__('Open features and help', 'client-time-reports-for-clockify') . '</a></p></div>';
        $this->footer();
    }

    public function page_help() {
        $this->header(__('Features & Help', 'client-time-reports-for-clockify'), __('Quick setup guidance, free plugin capabilities and details about the optional Pro add-on.', 'client-time-reports-for-clockify'));
        echo '<div class="ctrfc-card"><span class="ctrfc-kicker">' . esc_html__('Free plugin', 'client-time-reports-for-clockify') . '</span><h2>' . esc_html__('Included features', 'client-time-reports-for-clockify') . '</h2><p>' . esc_html__('The WordPress.org version is a fully working Clockify client reporting plugin. Its included features can be used without a ViralMESH account or payment.', 'client-time-reports-for-clockify') . '</p><ul class="ctrfc-feature-list"><li>' . esc_html__('Connect to the Clockify API with your own Clockify API key and Workspace ID.', 'client-time-reports-for-clockify') . '</li><li>' . esc_html__('Import Clockify clients and projects for easier client setup.', 'client-time-reports-for-clockify') . '</li><li>' . esc_html__('Create multiple client records and map them to Clockify clients or selected projects.', 'client-time-reports-for-clockify') . '</li><li>' . esc_html__('Generate secure noindex client report pages with tracked time, billable time and optional cost estimates.', 'client-time-reports-for-clockify') . '</li><li>' . esc_html__('Run manual syncs, cron-based refreshes and scheduled report emails for active clients.', 'client-time-reports-for-clockify') . '</li><li>' . esc_html__('Use weekly, monthly or quarterly billing-period options.', 'client-time-reports-for-clockify') . '</li></ul></div>';
        echo '<div class="ctrfc-card"><span class="ctrfc-kicker">' . esc_html__('Optional Pro add-on', 'client-time-reports-for-clockify') . '</span><h2>' . esc_html__('Advanced agency reporting', 'client-time-reports-for-clockify') . '</h2><p>' . esc_html__('Client Time Reports Pro is a separate plugin available from ViralMESH. It is intended for agencies and freelancers that need a more advanced reporting workflow on top of the free Clockify reporting foundation.', 'client-time-reports-for-clockify') . '</p><ul class="ctrfc-feature-list"><li>' . esc_html__('Branded report layouts for a more polished client presentation.', 'client-time-reports-for-clockify') . '</li><li>' . esc_html__('PDF report exports for sharing, archiving and invoicing workflows.', 'client-time-reports-for-clockify') . '</li><li>' . esc_html__('Report snapshots and history tools for reviewing previous periods.', 'client-time-reports-for-clockify') . '</li><li>' . esc_html__('Advanced billing dashboards, usage insights and agency overview screens.', 'client-time-reports-for-clockify') . '</li><li>' . esc_html__('Extended email automation and client communication options.', 'client-time-reports-for-clockify') . '</li><li>' . esc_html__('White-label and presentation settings for agencies.', 'client-time-reports-for-clockify') . '</li></ul><p><a class="button button-primary" href="' . esc_url('https://viralmesh.co.uk/client-time-reports-for-clockify-pro/') . '" target="_blank" rel="noopener noreferrer">' . esc_html__('View Pro features on ViralMESH', 'client-time-reports-for-clockify') . '</a></p></div>';
        echo '<div class="ctrfc-card"><span class="ctrfc-kicker">' . esc_html__('Support', 'client-time-reports-for-clockify') . '</span><h2>' . esc_html__('Useful links', 'client-time-reports-for-clockify') . '</h2><ul class="ctrfc-feature-list"><li><a href="' . esc_url('https://docs.clockify.me/') . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Clockify API documentation', 'client-time-reports-for-clockify') . '</a></li><li><a href="' . esc_url('https://viralmesh.co.uk/') . '" target="_blank" rel="noopener noreferrer">' . esc_html__('ViralMESH website', 'client-time-reports-for-clockify') . '</a></li></ul></div>';
        $this->footer();
    }


    private function client_name_from_cache($client_id) {
        $s = $this->settings();
        $clients = is_array($s['clockify_clients_cache']) ? $s['clockify_clients_cache'] : array();
        foreach ($clients as $client) {
            if (!empty($client['id']) && $client['id'] === $client_id) {
                return isset($client['name']) ? $client['name'] : '';
            }
        }
        return '';
    }

    private function render_clockify_mapping_fields($c, $s) {
        $cached_clients = is_array($s['clockify_clients_cache']) ? $s['clockify_clients_cache'] : array();
        $cached_projects = is_array($s['clockify_projects_cache']) ? $s['clockify_projects_cache'] : array();
        $selected_projects = array_filter(array_map('trim', explode(',', (string) $c['clockify_project_ids'])));

        echo '<div class="ctrfc-section"><h3>' . esc_html__('Clockify mapping', 'client-time-reports-for-clockify') . '</h3>';
        echo '<p class="description">' . esc_html__('Fetch Clockify clients and projects first, then choose the matching client/project below. The raw ID fields remain available for advanced/manual setup.', 'client-time-reports-for-clockify') . '</p>';

        if ($cached_clients) {
            echo '<label><span>' . esc_html__('Select Clockify client', 'client-time-reports-for-clockify') . '</span><select name="clockify_client_id_select" class="ctrfc-select"><option value="">' . esc_html__('Choose a Clockify client', 'client-time-reports-for-clockify') . '</option>';
            foreach ($cached_clients as $client) {
                $id = isset($client['id']) ? (string) $client['id'] : '';
                $name = isset($client['name']) ? (string) $client['name'] : $id;
                echo '<option value="' . esc_attr($id) . '" ' . selected((string) $c['clockify_client_id'], $id, false) . '>' . esc_html($name) . '</option>';
            }
            echo '</select></label>';
        } else {
            echo '<div class="ctrfc-helper-box"><strong>' . esc_html__('No cached Clockify clients yet.', 'client-time-reports-for-clockify') . '</strong><p>' . esc_html__('Go to Clockify Import and fetch clients/projects to enable dropdown selection.', 'client-time-reports-for-clockify') . '</p><a class="button" href="' . esc_url(admin_url('admin.php?page=ctrfc-import')) . '">' . esc_html__('Open Clockify Import', 'client-time-reports-for-clockify') . '</a></div>';
        }

        if ($cached_projects) {
            echo '<label><span>' . esc_html__('Select Clockify projects', 'client-time-reports-for-clockify') . '</span><select name="clockify_project_ids_select[]" class="ctrfc-select ctrfc-project-select" multiple size="8">';
            $grouped = array();
            foreach ($cached_projects as $project) {
                $client_id = isset($project['clientId']) ? (string) $project['clientId'] : '';
                if (!isset($grouped[$client_id])) { $grouped[$client_id] = array(); }
                $grouped[$client_id][] = $project;
            }
            foreach ($grouped as $client_id => $projects) {
                $label = $client_id ? $this->client_name_from_cache($client_id) : __('Unassigned projects', 'client-time-reports-for-clockify');
                if (!$label) { $label = $client_id; }
                echo '<optgroup label="' . esc_attr($label) . '">';
                foreach ($projects as $project) {
                    $id = isset($project['id']) ? (string) $project['id'] : '';
                    $name = isset($project['name']) ? (string) $project['name'] : $id;
                    echo '<option value="' . esc_attr($id) . '" ' . selected(in_array($id, $selected_projects, true), true, false) . '>' . esc_html($name) . '</option>';
                }
                echo '</optgroup>';
            }
            echo '</select><em>' . esc_html__('Hold Ctrl/Cmd to select multiple projects. Leave blank to use all projects for the selected Clockify client.', 'client-time-reports-for-clockify') . '</em></label>';
        }

        echo '<details class="ctrfc-advanced-fields"><summary>' . esc_html__('Manual ID fields', 'client-time-reports-for-clockify') . '</summary>';
        echo '<label><span>' . esc_html__('Clockify client ID', 'client-time-reports-for-clockify') . '</span><input type="text" name="clockify_client_id" value="' . esc_attr($c['clockify_client_id']) . '"></label>';
        echo '<label><span>' . esc_html__('Clockify project IDs', 'client-time-reports-for-clockify') . '</span><input type="text" name="clockify_project_ids" value="' . esc_attr($c['clockify_project_ids']) . '"><em>' . esc_html__('Comma-separated project IDs. Optional if using a Clockify client ID.', 'client-time-reports-for-clockify') . '</em></label>';
        echo '</details></div>';
    }

    public function page_setup() {
        $s = $this->settings();
        if (empty($s['cron_key'])) { $s['cron_key'] = wp_generate_password(32, false, false); }
        $clients = is_array($s['clockify_clients_cache']) ? $s['clockify_clients_cache'] : array();
        $projects = is_array($s['clockify_projects_cache']) ? $s['clockify_projects_cache'] : array();
        $cron_url = rest_url('client-time-reports-for-clockify/v1/cron?key=' . rawurlencode($s['cron_key']));
        $cron_command = "wget -q -O - '" . esc_url_raw($cron_url) . "' >/dev/null 2>&1";
        $this->header(__('Setup checklist', 'client-time-reports-for-clockify'), __('Connect Clockify, import your data, create your first report and enable automatic updates.', 'client-time-reports-for-clockify'));
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="ctrfc-setup-form">';
        wp_nonce_field('ctrfc_save_settings');
        echo '<input type="hidden" name="action" value="ctrfc_save_settings"><input type="hidden" name="ctrfc_return_to" value="setup">';
        echo '<div class="ctrfc-setup-checklist">';

        echo '<section class="ctrfc-card ctrfc-setup-step ctrfc-setup-wide"><span class="ctrfc-step-number">1</span><h2>' . esc_html__('Connect Clockify', 'client-time-reports-for-clockify') . '</h2>';
        echo '<p>' . esc_html__('Start by adding your Clockify API key, then paste your Workspace settings URL. The plugin will save the Workspace ID automatically from the URL.', 'client-time-reports-for-clockify') . '</p>';
        echo '<div class="ctrfc-two-col">';
        echo '<label><span>' . esc_html__('Clockify API key', 'client-time-reports-for-clockify') . '</span><input type="password" name="api_key" value="' . esc_attr($s['api_key']) . '" autocomplete="off"><em>' . esc_html__('In Clockify, open Profile settings, then API, and copy your API key.', 'client-time-reports-for-clockify') . '</em></label>';
        echo '<label><span>' . esc_html__('Workspace settings URL', 'client-time-reports-for-clockify') . '</span><input type="text" name="workspace_id" value="' . esc_attr($s['workspace_id']) . '" placeholder="Paste your Clockify Workspace settings URL here"><em>' . esc_html__('Open Clockify in your browser, go to Workspace settings, then paste the URL here.', 'client-time-reports-for-clockify') . '</em></label>';
        echo '</div>';
        echo '<div class="ctrfc-placeholder-example"><span>' . esc_html__('Example URL format', 'client-time-reports-for-clockify') . '</span><code>https://app.clockify.me/workspaces/YOUR-WORKSPACE-ID/settings#settings</code></div>';
        echo '<p class="ctrfc-setup-actions"><button class="button" name="ctrfc_test_after_save" value="1">' . esc_html__('Save and test connection', 'client-time-reports-for-clockify') . '</button> <button class="button button-primary ctrfc-fetch-after-save" name="ctrfc_fetch_after_save" value="1">' . esc_html__('Save and fetch clients/projects', 'client-time-reports-for-clockify') . '</button></p>';
        echo '</section>';

        echo '<section class="ctrfc-card ctrfc-setup-step"><span class="ctrfc-step-number">2</span><h2>' . esc_html__('Import clients and projects', 'client-time-reports-for-clockify') . '</h2>';
        echo '<p>' . esc_html__('After saving and fetching, your Clockify clients and projects appear in the client setup dropdowns.', 'client-time-reports-for-clockify') . '</p>';
        /* translators: %d: number of imported Clockify clients. */
        $clients_imported_text = sprintf(__('%d clients imported', 'client-time-reports-for-clockify'), count($clients));
        /* translators: %d: number of imported Clockify projects. */
        $projects_imported_text = sprintf(__('%d projects imported', 'client-time-reports-for-clockify'), count($projects));
        echo '<div class="ctrfc-import-summary"><strong>' . esc_html($clients_imported_text) . '</strong><strong>' . esc_html($projects_imported_text) . '</strong></div>';
        if ($clients || $projects) { echo '<p><a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=ctrfc-clients')) . '">' . esc_html__('Add your first client', 'client-time-reports-for-clockify') . '</a></p>'; }
        echo '</section>';

        echo '<section class="ctrfc-card ctrfc-setup-step"><span class="ctrfc-step-number">3</span><h2>' . esc_html__('Automatic report updates', 'client-time-reports-for-clockify') . '</h2>';
        echo '<p>' . esc_html__('Add this command to your hosting control panel cron jobs so reports stay updated automatically.', 'client-time-reports-for-clockify') . '</p>';
        echo '<div class="ctrfc-cron-setup"><div><span>' . esc_html__('cPanel timing', 'client-time-reports-for-clockify') . '</span><code>*/10 * * * *</code></div><div><span>' . esc_html__('Command', 'client-time-reports-for-clockify') . '</span><textarea readonly rows="3">' . esc_textarea($cron_command) . '</textarea></div></div>';
        echo '<label><span>' . esc_html__('Cron secret key', 'client-time-reports-for-clockify') . '</span><input type="text" name="cron_key" value="' . esc_attr($s['cron_key']) . '"><em>' . esc_html__('Keep this key unchanged if you have already added the cron job.', 'client-time-reports-for-clockify') . '</em></label>';
        echo '<p><a class="button" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=ctrfc_run_cron_now'), 'ctrfc_run_cron_now')) . '">' . esc_html__('Run cron check now', 'client-time-reports-for-clockify') . '</a></p>';
        echo '</section>';

        echo '<section class="ctrfc-card ctrfc-setup-step ctrfc-setup-wide"><span class="ctrfc-step-number">4</span><h2>' . esc_html__('Report email settings', 'client-time-reports-for-clockify') . '</h2>';
        echo '<p>' . esc_html__('Enable scheduled report emails so active clients can receive their latest report automatically.', 'client-time-reports-for-clockify') . '</p>';
        echo '<label class="ctrfc-inline-check"><input type="checkbox" name="auto_email_enabled" value="1" ' . checked((int) $s['auto_email_enabled'], 1, false) . '> ' . esc_html__('Enable scheduled report emails', 'client-time-reports-for-clockify') . '</label>';
        $days = is_array($s['auto_email_days']) ? $s['auto_email_days'] : array();
        echo '<div class="ctrfc-checkbox-row ctrfc-setup-days"><strong>' . esc_html__('Send days', 'client-time-reports-for-clockify') . '</strong>';
        foreach (array('monday'=>__('Monday','client-time-reports-for-clockify'),'tuesday'=>__('Tuesday','client-time-reports-for-clockify'),'wednesday'=>__('Wednesday','client-time-reports-for-clockify'),'thursday'=>__('Thursday','client-time-reports-for-clockify'),'friday'=>__('Friday','client-time-reports-for-clockify'),'saturday'=>__('Saturday','client-time-reports-for-clockify'),'sunday'=>__('Sunday','client-time-reports-for-clockify')) as $day_key => $day_label) { echo '<label><input type="checkbox" name="auto_email_days[]" value="' . esc_attr($day_key) . '" ' . checked(in_array($day_key, $days, true), true, false) . '> ' . esc_html($day_label) . '</label>'; }
        echo '</div>';
        echo '<label><span>' . esc_html__('Send time', 'client-time-reports-for-clockify') . '</span><input type="time" name="auto_email_time" value="' . esc_attr($s['auto_email_time']) . '"><em>' . esc_html__('Uses your WordPress site timezone.', 'client-time-reports-for-clockify') . '</em></label>';
        echo '</section>';

        echo '<section class="ctrfc-card ctrfc-setup-step ctrfc-setup-wide"><span class="ctrfc-step-number">5</span><h2>' . esc_html__('Report display settings', 'client-time-reports-for-clockify') . '</h2>';
        echo '<p>' . esc_html__('Set the basic details shown on public client reports. You can edit these later in Settings.', 'client-time-reports-for-clockify') . '</p>';
        echo '<div class="ctrfc-three-col"><label><span>' . esc_html__('Company name', 'client-time-reports-for-clockify') . '</span><input type="text" name="company_name" value="' . esc_attr($s['company_name']) . '"></label><label><span>' . esc_html__('Report slug', 'client-time-reports-for-clockify') . '</span><input type="text" name="report_slug" value="' . esc_attr($s['report_slug']) . '"><em>' . esc_html__('Example: client-reports', 'client-time-reports-for-clockify') . '</em></label><label><span>' . esc_html__('Default hourly rate', 'client-time-reports-for-clockify') . '</span><input type="number" step="0.01" name="default_hourly_rate" value="' . esc_attr($s['default_hourly_rate']) . '"></label></div>';
        echo '<p class="ctrfc-setup-actions"><button class="button button-primary">' . esc_html__('Save setup settings', 'client-time-reports-for-clockify') . '</button></p>';
        echo '</section>';

        echo '</div></form>';
        $this->footer();
    }

    public function page_settings() {
        $s = $this->settings();
        $this->header(__('Settings', 'client-time-reports-for-clockify'), __('Connect Clockify and choose the report URL slug.', 'client-time-reports-for-clockify'));
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="ctrfc-card ctrfc-form">';
        wp_nonce_field('ctrfc_save_settings');
        echo '<input type="hidden" name="action" value="ctrfc_save_settings">';
        echo '<h2>' . esc_html__('Clockify connection', 'client-time-reports-for-clockify') . '</h2>';
        echo '<p class="description">' . esc_html__('Clockify API key: open Clockify, go to Profile settings, then API, and generate/copy your API key.', 'client-time-reports-for-clockify') . '</p>';
        echo '<label><span>' . esc_html__('Clockify API key', 'client-time-reports-for-clockify') . '</span><input type="password" name="api_key" value="' . esc_attr($s['api_key']) . '" autocomplete="off"></label>';
        echo '<p class="description">' . esc_html__('Workspace ID: open Clockify, go to Workspace settings, and paste the full Workspace settings URL or just the Workspace ID.', 'client-time-reports-for-clockify') . '</p>';
        echo '<label><span>' . esc_html__('Workspace ID', 'client-time-reports-for-clockify') . '</span><input type="text" name="workspace_id" value="' . esc_attr($s['workspace_id']) . '"></label>';
        echo '<h2>' . esc_html__('Report settings', 'client-time-reports-for-clockify') . '</h2>';
        echo '<label><span>' . esc_html__('Company name', 'client-time-reports-for-clockify') . '</span><input type="text" name="company_name" value="' . esc_attr($s['company_name']) . '"></label>';
        echo '<label><span>' . esc_html__('Report slug', 'client-time-reports-for-clockify') . '</span><input type="text" name="report_slug" value="' . esc_attr($s['report_slug']) . '"><em>' . esc_html__('Example: client-reports', 'client-time-reports-for-clockify') . '</em></label>';
        echo '<label><span>' . esc_html__('Default hourly rate', 'client-time-reports-for-clockify') . '</span><input type="number" step="0.01" name="default_hourly_rate" value="' . esc_attr($s['default_hourly_rate']) . '"></label>';
        echo '<h2>' . esc_html__('Scheduled email', 'client-time-reports-for-clockify') . '</h2>';
        echo '<p class="description">' . esc_html__('Enable scheduled report emails for active clients. Each client is protected against duplicate sends for the same day and send time.', 'client-time-reports-for-clockify') . '</p>';
        echo '<label class="ctrfc-inline-check"><input type="checkbox" name="auto_email_enabled" value="1" ' . checked((int) $s['auto_email_enabled'], 1, false) . '> ' . esc_html__('Enable scheduled report emails', 'client-time-reports-for-clockify') . '</label>';
        $days = is_array($s['auto_email_days']) ? $s['auto_email_days'] : array();
        echo '<div class="ctrfc-checkbox-row"><strong>' . esc_html__('Send days', 'client-time-reports-for-clockify') . '</strong>';
        foreach (array('monday'=>__('Monday','client-time-reports-for-clockify'),'tuesday'=>__('Tuesday','client-time-reports-for-clockify'),'wednesday'=>__('Wednesday','client-time-reports-for-clockify'),'thursday'=>__('Thursday','client-time-reports-for-clockify'),'friday'=>__('Friday','client-time-reports-for-clockify'),'saturday'=>__('Saturday','client-time-reports-for-clockify'),'sunday'=>__('Sunday','client-time-reports-for-clockify')) as $day_key => $day_label) { echo '<label><input type="checkbox" name="auto_email_days[]" value="' . esc_attr($day_key) . '" ' . checked(in_array($day_key, $days, true), true, false) . '> ' . esc_html($day_label) . '</label>'; }
        echo '</div>';
        echo '<label><span>' . esc_html__('Send time', 'client-time-reports-for-clockify') . '</span><input type="time" name="auto_email_time" value="' . esc_attr($s['auto_email_time']) . '"><em>' . esc_html__('Uses your WordPress site timezone.', 'client-time-reports-for-clockify') . '</em></label>';
        if (empty($s['cron_key'])) { $s['cron_key'] = wp_generate_password(32, false, false); }
        $cron_url = rest_url('client-time-reports-for-clockify/v1/cron?key=' . rawurlencode($s['cron_key']));
        echo '<h2>' . esc_html__('Automatic report updates', 'client-time-reports-for-clockify') . '</h2>';
        echo '<div class="ctrfc-helper-box ctrfc-cron-explain"><strong>' . esc_html__('How the 10-minute cron works', 'client-time-reports-for-clockify') . '</strong><p>' . esc_html__('When this cron is added in cPanel, WordPress will check every 10 minutes. The plugin will refresh the latest Clockify time data for active clients, update saved reports, and send scheduled report emails when the selected day and time are due.', 'client-time-reports-for-clockify') . '</p><p>' . esc_html__('Duplicate-send protection is included, so the same scheduled report is not emailed more than once for the same day and send time.', 'client-time-reports-for-clockify') . '</p></div>';
        echo '<label><span>' . esc_html__('Cron secret key', 'client-time-reports-for-clockify') . '</span><input type="text" name="cron_key" value="' . esc_attr($s['cron_key']) . '"></label>';
        echo '<div class="ctrfc-helper-box"><strong>' . esc_html__('Suggested cPanel cron command', 'client-time-reports-for-clockify') . '</strong><p>' . esc_html__('Set the cPanel timing fields to run every 10 minutes, then paste this full command into the Command field:', 'client-time-reports-for-clockify') . '</p><code>wget -q -O - ' . esc_html("'" . $cron_url . "'") . ' >/dev/null 2>&1</code></div>';
        echo '<p><strong>' . esc_html__('Last cron run:', 'client-time-reports-for-clockify') . '</strong> ' . esc_html($s['last_cron_run_at'] ?: __('Never', 'client-time-reports-for-clockify')) . '<br><strong>' . esc_html__('Last cron result:', 'client-time-reports-for-clockify') . '</strong> ' . esc_html($s['last_cron_message'] ?: __('No cron activity recorded yet.', 'client-time-reports-for-clockify')) . '</p>';
        echo '<p><a class="button" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=ctrfc_run_cron_now'), 'ctrfc_run_cron_now')) . '">' . esc_html__('Run cron check now', 'client-time-reports-for-clockify') . '</a></p>';
        echo '<p><button class="button button-primary">' . esc_html__('Save settings', 'client-time-reports-for-clockify') . '</button> <button class="button" name="ctrfc_test_after_save" value="1">' . esc_html__('Save and test Clockify connection', 'client-time-reports-for-clockify') . '</button></p>';
        echo '</form>';
        $this->footer();
    }

    public function save_settings() {
        // phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce is verified before processing settings.
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Permission denied.', 'client-time-reports-for-clockify')); }
        check_admin_referer('ctrfc_save_settings');
        $s = $this->settings();
        $s['api_key'] = isset($_POST['api_key']) ? sanitize_text_field(wp_unslash($_POST['api_key'])) : '';
        $s['workspace_id'] = isset($_POST['workspace_id']) ? $this->normalise_workspace_id(sanitize_text_field(wp_unslash($_POST['workspace_id']))) : '';
        $s['company_name'] = isset($_POST['company_name']) ? sanitize_text_field(wp_unslash($_POST['company_name'])) : get_bloginfo('name');
        $slug = isset($_POST['report_slug']) ? sanitize_title(wp_unslash($_POST['report_slug'])) : 'client-reports';
        $s['report_slug'] = $slug ? $slug : 'client-reports';
        $s['default_hourly_rate'] = isset($_POST['default_hourly_rate']) ? (string) floatval(wp_unslash($_POST['default_hourly_rate'])) : '0';
        $s['auto_email_enabled'] = isset($_POST['auto_email_enabled']) ? 1 : 0;
        $allowed_days = array('monday','tuesday','wednesday','thursday','friday','saturday','sunday');
        $posted_days = isset($_POST['auto_email_days']) && is_array($_POST['auto_email_days']) ? array_map('sanitize_key', wp_unslash($_POST['auto_email_days'])) : array();
        $s['auto_email_days'] = array_values(array_intersect($allowed_days, $posted_days));
        if (!$s['auto_email_days']) { $s['auto_email_days'] = array('monday', 'wednesday', 'friday'); }
        $posted_time = isset($_POST['auto_email_time']) ? sanitize_text_field(wp_unslash($_POST['auto_email_time'])) : '17:00';
        $s['auto_email_time'] = preg_match('/^\d{2}:\d{2}$/', $posted_time) ? $posted_time : '17:00';
        $posted_key = isset($_POST['cron_key']) ? sanitize_text_field(wp_unslash($_POST['cron_key'])) : '';
        $s['cron_key'] = $posted_key ? $posted_key : wp_generate_password(32, false, false);
        update_option('ctrfc_settings', $s, false);
        $this->rewrite_rules(); flush_rewrite_rules(false);
        if (isset($_POST['ctrfc_fetch_after_save'])) { $this->fetch_clockify(false); return; }
        if (isset($_POST['ctrfc_test_after_save'])) { $this->test_clockify(); return; }
        $return_page = isset($_POST['ctrfc_return_to']) && 'setup' === sanitize_key(wp_unslash($_POST['ctrfc_return_to'])) ? 'ctrfc-setup' : 'ctrfc-settings';
        wp_safe_redirect(add_query_arg('ctrfc_notice', rawurlencode(__('Settings saved.', 'client-time-reports-for-clockify')), admin_url('admin.php?page=' . $return_page))); exit;
        // phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    }

    public function test_clockify() {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Called through a nonce-protected settings save or a nonce-protected admin action.
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Permission denied.', 'client-time-reports-for-clockify')); }
        $result = $this->clockify_get('/workspaces');
        $notice = is_wp_error($result) ? $result->get_error_message() : __('Clockify connection successful.', 'client-time-reports-for-clockify');
        $return_page = isset($_POST['ctrfc_return_to']) && 'setup' === sanitize_key(wp_unslash($_POST['ctrfc_return_to'])) ? 'ctrfc-setup' : 'ctrfc-settings';
        wp_safe_redirect(add_query_arg('ctrfc_notice', rawurlencode($notice), admin_url('admin.php?page=' . $return_page))); exit;
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }

    public function page_import() {
        $s = $this->settings();
        $clients = is_array($s['clockify_clients_cache']) ? $s['clockify_clients_cache'] : array();
        $projects = is_array($s['clockify_projects_cache']) ? $s['clockify_projects_cache'] : array();
        $this->header(__('Clockify Import', 'client-time-reports-for-clockify'), __('Fetch your Clockify clients and projects so setup is easier.', 'client-time-reports-for-clockify'));
        echo '<div class="ctrfc-card"><a class="button button-primary" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=ctrfc_fetch_clockify'), 'ctrfc_fetch_clockify')) . '">' . esc_html__('Fetch Clockify clients/projects', 'client-time-reports-for-clockify') . '</a></div>';
        echo '<div class="ctrfc-card"><h2>' . esc_html__('Cached Clockify clients', 'client-time-reports-for-clockify') . '</h2><table class="widefat"><thead><tr><th>' . esc_html__('Client', 'client-time-reports-for-clockify') . '</th><th>' . esc_html__('Client ID', 'client-time-reports-for-clockify') . '</th></tr></thead><tbody>';
        if (!$clients) { echo '<tr><td colspan="2">' . esc_html__('No cached clients yet.', 'client-time-reports-for-clockify') . '</td></tr>'; }
        foreach ($clients as $client) { echo '<tr><td>' . esc_html($client['name']) . '</td><td><code>' . esc_html($client['id']) . '</code></td></tr>'; }
        echo '</tbody></table></div>';
        echo '<div class="ctrfc-card"><h2>' . esc_html__('Cached Clockify projects', 'client-time-reports-for-clockify') . '</h2><table class="widefat"><thead><tr><th>' . esc_html__('Project', 'client-time-reports-for-clockify') . '</th><th>' . esc_html__('Project ID', 'client-time-reports-for-clockify') . '</th><th>' . esc_html__('Client ID', 'client-time-reports-for-clockify') . '</th></tr></thead><tbody>';
        if (!$projects) { echo '<tr><td colspan="3">' . esc_html__('No cached projects yet.', 'client-time-reports-for-clockify') . '</td></tr>'; }
        foreach ($projects as $project) { echo '<tr><td>' . esc_html($project['name']) . '</td><td><code>' . esc_html($project['id']) . '</code></td><td><code>' . esc_html($project['clientId']) . '</code></td></tr>'; }
        echo '</tbody></table></div>';
        $this->footer();
    }

    public function fetch_clockify($verify_nonce = true) {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Permission denied.', 'client-time-reports-for-clockify')); }
        if ($verify_nonce) { check_admin_referer('ctrfc_fetch_clockify'); }
        $settings = $this->settings();
        $workspace_id = $this->normalise_workspace_id($settings['workspace_id']);
        if (!$workspace_id) {
            $workspaces = $this->clockify_get('/workspaces');
            if (is_wp_error($workspaces)) { $this->redirect_import($workspaces->get_error_message()); }
            if (is_array($workspaces) && count($workspaces) === 1 && !empty($workspaces[0]['id'])) {
                $workspace_id = sanitize_text_field($workspaces[0]['id']);
                $settings['workspace_id'] = $workspace_id;
                update_option('ctrfc_settings', $settings, false);
            } else {
                $this->redirect_import(__('Workspace ID is missing. Paste the ID from the Clockify URL after /workspaces/, or use an API key connected to a single workspace so the plugin can detect it automatically.', 'client-time-reports-for-clockify'));
            }
        }
        $clients = $this->clockify_get('/workspaces/' . rawurlencode($workspace_id) . '/clients?page=1&page-size=1000');
        if (is_wp_error($clients)) { $this->redirect_import($clients->get_error_message()); }
        $projects = $this->clockify_get('/workspaces/' . rawurlencode($workspace_id) . '/projects?page=1&page-size=1000');
        if (is_wp_error($projects)) { $this->redirect_import($projects->get_error_message()); }
        $s = $this->settings();
        $s['clockify_clients_cache'] = array_map(array($this, 'normalise_clockify_client'), is_array($clients) ? $clients : array());
        $s['clockify_projects_cache'] = array_map(array($this, 'normalise_clockify_project'), is_array($projects) ? $projects : array());
        update_option('ctrfc_settings', $s, false);
        $this->redirect_import(__('Clockify clients and projects fetched.', 'client-time-reports-for-clockify'));
    }
    private function redirect_import($msg) {
        $get_return = filter_input(INPUT_GET, 'return_to', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $post_return = filter_input(INPUT_POST, 'ctrfc_return_to', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $return_page = ('setup' === sanitize_key((string) $get_return) || 'setup' === sanitize_key((string) $post_return)) ? 'ctrfc-setup' : 'ctrfc-import';
        wp_safe_redirect(add_query_arg('ctrfc_notice', rawurlencode($msg), admin_url('admin.php?page=' . $return_page)));
        exit;
    }
    private function normalise_clockify_client($item) { return array('id' => isset($item['id']) ? sanitize_text_field($item['id']) : '', 'name' => isset($item['name']) ? sanitize_text_field($item['name']) : ''); }
    private function normalise_clockify_project($item) { return array('id' => isset($item['id']) ? sanitize_text_field($item['id']) : '', 'name' => isset($item['name']) ? sanitize_text_field($item['name']) : '', 'clientId' => isset($item['clientId']) ? sanitize_text_field($item['clientId']) : ''); }

    public function page_clients() {
        global $wpdb;
        $s = $this->settings();
        $clients_table = self::table('clients');
        $clients = $wpdb->get_results("SELECT * FROM {$clients_table} ORDER BY id DESC", ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table query using controlled table name.
        $edit_id = absint(filter_input(INPUT_GET, 'edit', FILTER_SANITIZE_NUMBER_INT));
        $client = $edit_id ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$clients_table} WHERE id=%d", $edit_id), ARRAY_A) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table query using controlled table name.
        $this->header(__('Clients', 'client-time-reports-for-clockify'), __('Add clients, map them to Clockify clients or projects, then create secure report URLs.', 'client-time-reports-for-clockify'));
            $c = wp_parse_args($client ? $client : array(), array(
                'id'=>0,'active'=>1,'client_name'=>'','contact_name'=>'','email'=>'','clockify_client_id'=>'','clockify_project_ids'=>'','clockify_shared_url'=>'','hourly_rate'=>$s['default_hourly_rate'],
                'billing_frequency'=>'monthly','billing_cycle_type'=>'calendar','custom_start_day'=>1,'week_start_day'=>'monday','next_invoice_date'=>'','invoice_time'=>'18:30','allocated_hours'=>'0','unlimited_hours'=>0,'show_costs'=>1
            ));
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="ctrfc-card ctrfc-form">';
            wp_nonce_field('ctrfc_save_client'); echo '<input type="hidden" name="action" value="ctrfc_save_client"><input type="hidden" name="client_id" value="' . esc_attr((string) $c['id']) . '">';
            echo '<h2>' . esc_html($c['id'] ? __('Edit client', 'client-time-reports-for-clockify') : __('Add client', 'client-time-reports-for-clockify')) . '</h2>';
            echo '<div class="ctrfc-section"><h3>' . esc_html__('Client details', 'client-time-reports-for-clockify') . '</h3>';
            echo '<label><span>' . esc_html__('Client name', 'client-time-reports-for-clockify') . '</span><input required type="text" name="client_name" value="' . esc_attr($c['client_name']) . '"></label>';
            echo '<label><span>' . esc_html__('Contact name', 'client-time-reports-for-clockify') . '</span><input type="text" name="contact_name" value="' . esc_attr($c['contact_name']) . '"></label>';
            echo '<label><span>' . esc_html__('Email', 'client-time-reports-for-clockify') . '</span><input type="email" name="email" value="' . esc_attr($c['email']) . '"></label></div>';
            $this->render_clockify_mapping_fields($c, $s);
            echo '<div class="ctrfc-section"><h3>' . esc_html__('Billing and report settings', 'client-time-reports-for-clockify') . '</h3>';
            echo '<label><span>' . esc_html__('Clockify shared report URL', 'client-time-reports-for-clockify') . '</span><input type="url" name="clockify_shared_url" value="' . esc_attr($c['clockify_shared_url']) . '"><em>' . esc_html__('Optional fallback button shown on the client report.', 'client-time-reports-for-clockify') . '</em></label>';
            echo '<label><span>' . esc_html__('Hourly rate', 'client-time-reports-for-clockify') . '</span><input type="number" step="0.01" name="hourly_rate" value="' . esc_attr((string) $c['hourly_rate']) . '"></label>';
            echo '<label><span>' . esc_html__('Billing frequency', 'client-time-reports-for-clockify') . '</span><select name="billing_frequency"><option value="weekly" ' . selected($c['billing_frequency'], 'weekly', false) . '>' . esc_html__('Weekly', 'client-time-reports-for-clockify') . '</option><option value="monthly" ' . selected($c['billing_frequency'], 'monthly', false) . '>' . esc_html__('Monthly', 'client-time-reports-for-clockify') . '</option><option value="quarterly" ' . selected($c['billing_frequency'], 'quarterly', false) . '>' . esc_html__('Quarterly', 'client-time-reports-for-clockify') . '</option></select></label>';
            echo '<label><span>' . esc_html__('Week starts on', 'client-time-reports-for-clockify') . '</span><select name="week_start_day"><option value="monday" ' . selected($c['week_start_day'], 'monday', false) . '>' . esc_html__('Monday', 'client-time-reports-for-clockify') . '</option><option value="saturday" ' . selected($c['week_start_day'], 'saturday', false) . '>' . esc_html__('Saturday', 'client-time-reports-for-clockify') . '</option><option value="sunday" ' . selected($c['week_start_day'], 'sunday', false) . '>' . esc_html__('Sunday', 'client-time-reports-for-clockify') . '</option></select><em>' . esc_html__('Used for weekly client reports.', 'client-time-reports-for-clockify') . '</em></label>';
            echo '<label><span>' . esc_html__('Billing cycle', 'client-time-reports-for-clockify') . '</span><select name="billing_cycle_type"><option value="calendar" ' . selected($c['billing_cycle_type'], 'calendar', false) . '>' . esc_html__('Calendar based', 'client-time-reports-for-clockify') . '</option><option value="custom_monthly" ' . selected($c['billing_cycle_type'], 'custom_monthly', false) . '>' . esc_html__('Custom monthly start day', 'client-time-reports-for-clockify') . '</option></select></label>';
            echo '<label><span>' . esc_html__('Custom monthly start day', 'client-time-reports-for-clockify') . '</span><input type="number" min="1" max="31" name="custom_start_day" value="' . esc_attr((string) $c['custom_start_day']) . '"><em>' . esc_html__('Example: 15 creates a 15th-to-14th monthly cycle.', 'client-time-reports-for-clockify') . '</em></label>';
            echo '<label><span>' . esc_html__('Next invoice created date', 'client-time-reports-for-clockify') . '</span><input type="date" name="next_invoice_date" value="' . esc_attr((string) $c['next_invoice_date']) . '"><em>' . esc_html__('Optional. Monthly and quarterly periods can be anchored to this date.', 'client-time-reports-for-clockify') . '</em></label>';
            echo '<label><span>' . esc_html__('Invoice time', 'client-time-reports-for-clockify') . '</span><input type="time" name="invoice_time" value="' . esc_attr((string) ($c['invoice_time'] ?: '18:30')) . '"></label>';
            echo '<label><span>' . esc_html__('Allocated hours', 'client-time-reports-for-clockify') . '</span><input type="number" min="0" step="0.25" name="allocated_hours" value="' . esc_attr((string) $c['allocated_hours']) . '"><em>' . esc_html__('Leave as 0 if there is no fixed allocation.', 'client-time-reports-for-clockify') . '</em></label>';
            echo '<label class="ctrfc-toggle"><input type="checkbox" name="unlimited_hours" value="1" ' . checked((int) $c['unlimited_hours'], 1, false) . '> <span>' . esc_html__('Unlimited / bill all time spent', 'client-time-reports-for-clockify') . '</span></label>';
            echo '<label class="ctrfc-toggle"><input type="checkbox" name="show_costs" value="1" ' . checked((int) $c['show_costs'], 1, false) . '> <span>' . esc_html__('Show cost estimates on this report', 'client-time-reports-for-clockify') . '</span></label>';
            echo '</div>';
            echo '<label class="ctrfc-toggle ctrfc-toggle-compact"><input type="checkbox" name="active" value="1" ' . checked((int) $c['active'], 1, false) . '> <span>' . esc_html__('Active client', 'client-time-reports-for-clockify') . '</span></label>';
            echo '<p><button class="button button-primary ctrfc-button-strong">' . esc_html__('Save client', 'client-time-reports-for-clockify') . '</button></p></form>';
        echo '<div class="ctrfc-card"><h2>' . esc_html__('Saved clients', 'client-time-reports-for-clockify') . '</h2><table class="widefat"><thead><tr><th>' . esc_html__('Client', 'client-time-reports-for-clockify') . '</th><th>' . esc_html__('Email', 'client-time-reports-for-clockify') . '</th><th>' . esc_html__('Report URL', 'client-time-reports-for-clockify') . '</th><th>' . esc_html__('Last sync', 'client-time-reports-for-clockify') . '</th><th>' . esc_html__('Actions', 'client-time-reports-for-clockify') . '</th></tr></thead><tbody>';
        if (!$clients) { echo '<tr><td colspan="5">' . esc_html__('No clients yet.', 'client-time-reports-for-clockify') . '</td></tr>'; }
        foreach ($clients as $row) {
            $url = $this->report_url($row['access_token']);
            echo '<tr><td><strong>' . esc_html($row['client_name']) . '</strong></td><td>' . esc_html($row['email'] ?: '—') . '</td><td><a class="ctrfc-url-chip" target="_blank" href="' . esc_url($url) . '">' . esc_html__('Open report', 'client-time-reports-for-clockify') . '</a><code class="ctrfc-url-code">' . esc_html($url) . '</code></td><td>' . esc_html($row['last_sync_at'] ?: '—') . '</td><td><div class="ctrfc-actions"><a class="button ctrfc-action ctrfc-action-secondary" href="' . esc_url(admin_url('admin.php?page=ctrfc-clients&edit=' . absint($row['id']))) . '">' . esc_html__('Edit', 'client-time-reports-for-clockify') . '</a> <a class="button ctrfc-action ctrfc-action-primary" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=ctrfc_sync_client&client_id=' . absint($row['id'])), 'ctrfc_sync_client')) . '">' . esc_html__('Sync', 'client-time-reports-for-clockify') . '</a> ';
            if (!empty($row['email'])) {
                echo '<a class="button ctrfc-action ctrfc-action-email" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=ctrfc_email_report&client_id=' . absint($row['id'])), 'ctrfc_email_report')) . '">' . esc_html__('Email report', 'client-time-reports-for-clockify') . '</a> ';
            }
            echo '<a class="button ctrfc-action ctrfc-action-danger" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=ctrfc_delete_client&client_id=' . absint($row['id'])), 'ctrfc_delete_client')) . '">' . esc_html__('Delete', 'client-time-reports-for-clockify') . '</a></div></td></tr>';
        }
        echo '</tbody></table></div>';
        $this->footer();
    }

    public function save_client() {
        // phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce is verified before saving the client.
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Permission denied.', 'client-time-reports-for-clockify')); }
        check_admin_referer('ctrfc_save_client');
        global $wpdb;
        $id = isset($_POST['client_id']) ? absint($_POST['client_id']) : 0;
        $clients_table = self::table('clients');
        $data = array(
            'active' => isset($_POST['active']) ? 1 : 0,
            'client_name' => isset($_POST['client_name']) ? sanitize_text_field(wp_unslash($_POST['client_name'])) : '',
            'contact_name' => isset($_POST['contact_name']) ? sanitize_text_field(wp_unslash($_POST['contact_name'])) : '',
            'email' => isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '',
            'clockify_client_id' => isset($_POST['clockify_client_id_select']) && '' !== sanitize_text_field(wp_unslash($_POST['clockify_client_id_select'])) ? sanitize_text_field(wp_unslash($_POST['clockify_client_id_select'])) : (isset($_POST['clockify_client_id']) ? sanitize_text_field(wp_unslash($_POST['clockify_client_id'])) : ''),
            'clockify_project_ids' => $this->normalise_posted_project_ids(),
            'clockify_shared_url' => isset($_POST['clockify_shared_url']) ? esc_url_raw(wp_unslash($_POST['clockify_shared_url'])) : '',
            'hourly_rate' => isset($_POST['hourly_rate']) ? (string) floatval(wp_unslash($_POST['hourly_rate'])) : '0',
            'billing_frequency' => isset($_POST['billing_frequency']) && in_array(sanitize_key(wp_unslash($_POST['billing_frequency'])), array('weekly','monthly','quarterly'), true) ? sanitize_key(wp_unslash($_POST['billing_frequency'])) : 'monthly',
            'billing_cycle_type' => isset($_POST['billing_cycle_type']) && in_array(sanitize_key(wp_unslash($_POST['billing_cycle_type'])), array('calendar','custom_monthly'), true) ? sanitize_key(wp_unslash($_POST['billing_cycle_type'])) : 'calendar',
            'custom_start_day' => isset($_POST['custom_start_day']) ? max(1, min(31, absint(wp_unslash($_POST['custom_start_day'])))) : 1,
            'week_start_day' => isset($_POST['week_start_day']) && in_array(sanitize_key(wp_unslash($_POST['week_start_day'])), array('monday','saturday','sunday'), true) ? sanitize_key(wp_unslash($_POST['week_start_day'])) : 'monday',
            'next_invoice_date' => isset($_POST['next_invoice_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', sanitize_text_field(wp_unslash($_POST['next_invoice_date']))) ? sanitize_text_field(wp_unslash($_POST['next_invoice_date'])) : null,
            'invoice_time' => isset($_POST['invoice_time']) && preg_match('/^\d{2}:\d{2}$/', sanitize_text_field(wp_unslash($_POST['invoice_time']))) ? sanitize_text_field(wp_unslash($_POST['invoice_time'])) : '18:30',
            'allocated_hours' => isset($_POST['allocated_hours']) ? (string) max(0, (float) sanitize_text_field(wp_unslash($_POST['allocated_hours']))) : '0',
            'unlimited_hours' => isset($_POST['unlimited_hours']) ? 1 : 0,
            'show_costs' => isset($_POST['show_costs']) ? 1 : 0,
            'updated_at' => current_time('mysql'),
        );
        if ($id) {
            $wpdb->update(self::table('clients'), $data, array('id' => $id)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table update.
        } else {
            $data['access_token'] = wp_generate_password(48, false, false);
            $data['created_at'] = current_time('mysql');
            $wpdb->insert(self::table('clients'), $data); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table insert.
        }
        wp_safe_redirect(add_query_arg('ctrfc_notice', rawurlencode(__('Client saved. Run Sync to refresh the public report with any billing date changes.', 'client-time-reports-for-clockify')), admin_url('admin.php?page=ctrfc-clients'))); exit;
        // phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    }

    private function normalise_posted_project_ids() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by save_client() before this helper is called.
        if (isset($_POST['clockify_project_ids_select']) && is_array($_POST['clockify_project_ids_select'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by save_client() before this helper is called.
            $ids = array_map('sanitize_text_field', wp_unslash($_POST['clockify_project_ids_select']));
            $ids = array_filter(array_map('trim', $ids));
            return implode(',', array_unique($ids));
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by save_client() before this helper is called.
        return isset($_POST['clockify_project_ids']) ? sanitize_text_field(wp_unslash($_POST['clockify_project_ids'])) : '';
    }

    private function invoice_created_from_period_end($period_end, $client) {
        $time = !empty($client['invoice_time']) && preg_match('/^\d{2}:\d{2}$/', (string) $client['invoice_time']) ? (string) $client['invoice_time'] : '18:30';
        list($hour, $minute) = array_map('intval', explode(':', $time));
        try {
            $end = new DateTimeImmutable((string) $period_end, wp_timezone());
            return $end->setTime($hour, $minute, 0)->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            return null;
        }
    }


    public function register_rest_routes() {
        register_rest_route('client-time-reports-for-clockify/v1', '/cron', array(
            'methods' => 'GET',
            'callback' => array($this, 'rest_cron'),
            'permission_callback' => array($this, 'cron_permission'),
        ));
    }

    public function cron_permission($request) {
        $s = $this->settings();
        $key = isset($request['key']) ? sanitize_text_field((string) $request['key']) : '';
        return !empty($s['cron_key']) && hash_equals((string) $s['cron_key'], $key);
    }

    public function rest_cron($request) {
        $s = $this->settings();
        $key = isset($request['key']) ? sanitize_text_field((string) $request['key']) : '';
        if (empty($s['cron_key']) || !hash_equals((string) $s['cron_key'], $key)) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Invalid cron key.', 'client-time-reports-for-clockify')), 403);
        }
        $result = $this->run_cron_tasks();
        return new WP_REST_Response($result, 200);
    }

    private function run_cron_tasks() {
        global $wpdb;
        $s = $this->settings();
        $synced = 0;
        $emailed = 0;
        $skipped = 0;
        $messages = array();
        $clients_table = self::table('clients');
        $clients = $wpdb->get_results("SELECT * FROM {$clients_table} WHERE active=1 ORDER BY id ASC", ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table query for cron using controlled table name.
        if (!$clients) {
            $messages[] = __('No active clients found.', 'client-time-reports-for-clockify');
        } else {
            foreach ($clients as $client) {
                $client_label = !empty($client['client_name']) ? (string) $client['client_name'] : sprintf(
                    /* translators: %d: client database ID used as a fallback label when no client name is available. */
                    __('Client #%d', 'client-time-reports-for-clockify'),
                    (int) $client['id']
                );
                $should_sync = true;
                if (!empty($client['last_sync_at']) && strtotime($client['last_sync_at']) > strtotime('-9 minutes')) {
                    $should_sync = false;
                    $skipped++;
                    /* translators: %s: client name. */
                    $messages[] = sprintf(__('Sync skipped for %s because it was updated in the last 10 minutes.', 'client-time-reports-for-clockify'), $client_label);
                }
                if ($should_sync) {
                    $sync = $this->sync_client((int) $client['id']);
                    if (is_wp_error($sync)) {
                        /* translators: 1: client name, 2: error message. */
                        $messages[] = sprintf(__('Sync failed for %1$s: %2$s', 'client-time-reports-for-clockify'), $client_label, $sync->get_error_message());
                    } else {
                        $synced++;
                        /* translators: %s: client name. */
                        $messages[] = sprintf(__('Synced %s.', 'client-time-reports-for-clockify'), $client_label);
                    }
                }
                if (!empty($s['auto_email_enabled'])) {
                    $email_result = $this->maybe_send_scheduled_email($client);
                    if (is_wp_error($email_result)) {
                        /* translators: 1: client name, 2: error message. */
                        $messages[] = sprintf(__('Scheduled email failed for %1$s: %2$s', 'client-time-reports-for-clockify'), $client_label, $email_result->get_error_message());
                    } elseif ('sent' === $email_result) {
                        $emailed++;
                        /* translators: %s: client name. */
                        $messages[] = sprintf(__('Scheduled report email sent to %s.', 'client-time-reports-for-clockify'), $client_label);
                    } else {
                        $skipped++;
                        /* translators: %s: client name. */
                        $messages[] = sprintf(__('Scheduled email skipped for %s because it is not due or was already sent.', 'client-time-reports-for-clockify'), $client_label);
                    }
                }
            }
            if (empty($s['auto_email_enabled'])) {
                $messages[] = __('Scheduled email is disabled.', 'client-time-reports-for-clockify');
            }
        }
        $s['last_cron_run_at'] = current_time('mysql');
        $s['last_cron_message'] = implode(' ', array_filter($messages));
        update_option('ctrfc_settings', $s, false);
        return array('success' => true, 'synced' => $synced, 'emailed' => $emailed, 'skipped' => $skipped, 'message' => $s['last_cron_message']);
    }

    private function maybe_send_scheduled_email($client) {
        $s = $this->settings();
        $days = is_array($s['auto_email_days']) ? $s['auto_email_days'] : array();
        $timezone = wp_timezone();
        $now = new DateTimeImmutable('now', $timezone);
        $today = strtolower($now->format('l'));
        if (!in_array($today, $days, true)) { return 'skipped'; }
        $send_time = !empty($s['auto_email_time']) && preg_match('/^\d{2}:\d{2}$/', (string) $s['auto_email_time']) ? (string) $s['auto_email_time'] : '17:00';
        list($hour, $minute) = array_map('intval', explode(':', $send_time));
        $due_at = $now->setTime($hour, $minute, 0);
        if ($now < $due_at) { return 'skipped'; }
        $key = 'ctrfc_auto_email_sent_' . absint($client['id']) . '_' . $now->format('Ymd') . '_' . str_replace(':', '', $send_time);
        if (get_option($key, '')) { return 'skipped'; }
        $sent = $this->send_manual_report_email((int) $client['id']);
        if (is_wp_error($sent)) { return $sent; }
        update_option($key, current_time('mysql'), false);
        return 'sent';
    }

    public function delete_client() {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Permission denied.', 'client-time-reports-for-clockify')); }
        check_admin_referer('ctrfc_delete_client');
        global $wpdb;
        $id = absint(filter_input(INPUT_GET, 'client_id', FILTER_SANITIZE_NUMBER_INT));
        if ($id) { $wpdb->delete(self::table('clients'), array('id' => $id)); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table delete.
        wp_safe_redirect(admin_url('admin.php?page=ctrfc-clients')); exit;
    }

    public function sync_client_action() {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Permission denied.', 'client-time-reports-for-clockify')); }
        check_admin_referer('ctrfc_sync_client');
        $id = absint(filter_input(INPUT_GET, 'client_id', FILTER_SANITIZE_NUMBER_INT));
        $result = $this->sync_client($id);
        $msg = is_wp_error($result) ? $result->get_error_message() : __('Client report synced.', 'client-time-reports-for-clockify');
        wp_safe_redirect(add_query_arg('ctrfc_notice', rawurlencode($msg), admin_url('admin.php?page=ctrfc-clients'))); exit;
    }

    public function email_report_action() {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Permission denied.', 'client-time-reports-for-clockify')); }
        check_admin_referer('ctrfc_email_report');
        $id = absint(filter_input(INPUT_GET, 'client_id', FILTER_SANITIZE_NUMBER_INT));
        $result = $this->send_manual_report_email($id);
        $msg = is_wp_error($result) ? $result->get_error_message() : __('Report email sent.', 'client-time-reports-for-clockify');
        wp_safe_redirect(add_query_arg('ctrfc_notice', rawurlencode($msg), admin_url('admin.php?page=ctrfc-clients'))); exit;
    }

    public function run_cron_now_action() {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Permission denied.', 'client-time-reports-for-clockify')); }
        check_admin_referer('ctrfc_run_cron_now');
        $result = $this->run_cron_tasks();
        /* translators: 1: number of clients synced, 2: number of emails sent, 3: number of skipped actions. */
        $msg = sprintf(__('Cron check completed. Synced: %1$d. Emailed: %2$d. Skipped: %3$d. See the last cron result below for details.', 'client-time-reports-for-clockify'), (int) $result['synced'], (int) $result['emailed'], (int) $result['skipped']);
        wp_safe_redirect(add_query_arg('ctrfc_notice', rawurlencode($msg), admin_url('admin.php?page=ctrfc-settings'))); exit;
    }

    private function send_manual_report_email($id) {
        global $wpdb;
        $clients_table = self::table('clients');
        $client = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$clients_table} WHERE id=%d", $id), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table query using controlled table name.
        if (!$client) { return new WP_Error('missing_client', __('Client not found.', 'client-time-reports-for-clockify')); }
        if (empty($client['email']) || !is_email($client['email'])) { return new WP_Error('missing_email', __('Client email address is missing or invalid.', 'client-time-reports-for-clockify')); }
        $reports_table = self::table('reports');
        $report = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$reports_table} WHERE client_id=%d ORDER BY generated_at DESC, id DESC LIMIT 1", $client['id']), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table query using controlled table name.
        if (!$report) { return new WP_Error('missing_report', __('No report has been generated for this client yet. Run Sync first, then email the report.', 'client-time-reports-for-clockify')); }

        $settings = $this->settings();
        $report_url = $this->report_url($client['access_token']);
        $period = date_i18n(get_option('date_format'), strtotime($report['period_start'])) . ' – ' . date_i18n(get_option('date_format'), strtotime($report['period_end']));
        /* translators: %s: client name. */
        $subject = sprintf(__('%s time report is ready', 'client-time-reports-for-clockify'), $client['client_name']);
        $contact = $client['contact_name'] ? $client['contact_name'] : $client['client_name'];
        $message = '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.6;color:#111;background:#f5f5f5;padding:24px;">';
        $message .= '<div style="max-width:640px;margin:0 auto;background:#fff;border:1px solid #ddd;border-radius:14px;overflow:hidden;">';
        $message .= '<div style="background:#050505;color:#fff;padding:22px 24px;"><h1 style="margin:0;font-size:22px;">' . esc_html($settings['company_name']) . '</h1><p style="margin:6px 0 0 0;color:#f1f1f1;">' . esc_html__('Client time report', 'client-time-reports-for-clockify') . '</p></div>';
        $message .= '<div style="padding:24px;">';
        $message .= '<p>' . sprintf(
            /* translators: %s: client contact name. */
            esc_html__('Hi %s,', 'client-time-reports-for-clockify'),
            esc_html($contact)
        ) . '</p>';
        $message .= '<p>' . esc_html__('Your latest project time report is ready to view.', 'client-time-reports-for-clockify') . '</p>';
        $message .= '<div style="background:#fafafa;border:1px solid #e5e5e5;border-radius:12px;padding:16px;margin:18px 0;">';
        $message .= '<p style="margin:0 0 8px 0;"><strong>' . esc_html__('Client:', 'client-time-reports-for-clockify') . '</strong> ' . esc_html($client['client_name']) . '</p>';
        $message .= '<p style="margin:0 0 8px 0;"><strong>' . esc_html__('Billing period:', 'client-time-reports-for-clockify') . '</strong> ' . esc_html($period) . '</p>';
        $message .= '<p style="margin:0 0 8px 0;"><strong>' . esc_html__('Tracked time:', 'client-time-reports-for-clockify') . '</strong> ' . esc_html($this->seconds_to_time($report['total_seconds'])) . '</p>';
        $message .= '<p style="margin:0;"><strong>' . esc_html__('Billable time:', 'client-time-reports-for-clockify') . '</strong> ' . esc_html($this->seconds_to_time($report['billable_seconds'])) . '</p>';
        $message .= '</div>';
        $message .= '<p><a href="' . esc_url($report_url) . '" style="display:inline-block;background:#050505;color:#fff;text-decoration:none;padding:12px 18px;border-radius:8px;font-weight:bold;">' . esc_html__('View Project Report', 'client-time-reports-for-clockify') . '</a></p>';
        $message .= '<p style="color:#555;font-size:13px;margin-top:22px;">' . esc_html__('This report is generated automatically from tracked Clockify time.', 'client-time-reports-for-clockify') . '</p>';
        $message .= '<p style="color:#555;font-size:13px;margin-top:8px;">' . esc_html__('If anything looks incorrect, please reply to this email so it can be checked.', 'client-time-reports-for-clockify') . '</p>';
        $message .= '</div></div></div>';

        $headers = array('Content-Type: text/html; charset=UTF-8');
        $sent = wp_mail($client['email'], $subject, $message, $headers);
        if (!$sent) { return new WP_Error('mail_failed', __('WordPress could not send the report email. Check your site email/SMTP settings.', 'client-time-reports-for-clockify')); }
        return true;
    }

    private function sync_client($id) {
        global $wpdb;
        $clients_table = self::table('clients');
        $client = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$clients_table} WHERE id=%d", $id), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table query using controlled table name.
        if (!$client) { return new WP_Error('missing_client', __('Client not found.', 'client-time-reports-for-clockify')); }
        list($period_start, $period_end) = $this->current_period($client);
        $start = $period_start->format('Y-m-d H:i:s');
        $end = $period_end->format('Y-m-d H:i:s');
        $data = $this->clockify_detailed_report($client, $start, $end);
        if (is_wp_error($data)) { return $data; }
        $entries = $this->normalise_report_entries($data);
        $total = 0; $billable = 0;
        foreach ($entries as $e) { $total += $e['duration_seconds']; if ($e['billable']) { $billable += $e['duration_seconds']; } }
        $estimated = round(($billable / 3600) * (float) $client['hourly_rate'], 2);
        $retainer_seconds = empty($client['unlimited_hours']) ? (int) round(((float) ($client['allocated_hours'] ?? 0)) * 3600) : 0;
        $extra_seconds = $retainer_seconds > 0 ? max(0, $billable - $retainer_seconds) : 0;
        $extra_value = round(($extra_seconds / 3600) * (float) $client['hourly_rate'], 2);
        $wpdb->insert(self::table('reports'), array('client_id'=>$id,'period_start'=>$start,'period_end'=>$end,'invoice_created_at'=>$this->invoice_created_from_period_end($end, $client),'generated_at'=>current_time('mysql'),'total_seconds'=>$total,'billable_seconds'=>$billable,'estimated_value'=>$estimated,'retainer_seconds'=>$retainer_seconds,'extra_seconds'=>$extra_seconds,'extra_value'=>$extra_value)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table insert.
        $report_id = (int) $wpdb->insert_id;
        foreach ($entries as $e) {
            $e['report_id'] = $report_id; $e['client_id'] = $id;
            $wpdb->insert(self::table('entries'), $e); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table insert.
        }
        $wpdb->update(self::table('clients'), array('last_sync_at'=>current_time('mysql')), array('id'=>$id)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin custom table update.
        return $report_id;
    }

    private function clockify_headers() { return array('X-Api-Key' => $this->settings()['api_key'], 'Content-Type' => 'application/json'); }
    private function normalise_workspace_id($value) {
        $value = trim(sanitize_text_field((string) $value));
        if ($value === '') { return ''; }
        if (preg_match('#/workspaces/([^/?#]+)#', $value, $matches)) {
            return sanitize_text_field($matches[1]);
        }
        $value = preg_replace('#[?#].*$#', '', $value);
        $value = trim($value, " /\t\n\r\0\x0B");
        return sanitize_text_field($value);
    }

    private function clockify_get($path) {
        $s = $this->settings();
        if (!$s['api_key']) { return new WP_Error('missing_api_key', __('Clockify API key is missing.', 'client-time-reports-for-clockify')); }
        $url = 'https://api.clockify.me/api/v1' . $path;
        $response = wp_remote_get($url, array('timeout'=>30, 'headers'=>$this->clockify_headers()));
        return $this->remote_json($response);
    }
    private function clockify_detailed_report($client, $start, $end) {
        $s = $this->settings();
        if (!$s['api_key'] || !$s['workspace_id']) { return new WP_Error('missing_clockify', __('Clockify API key or Workspace ID is missing.', 'client-time-reports-for-clockify')); }
        $payload = array('dateRangeStart'=>gmdate('Y-m-d\TH:i:s\Z', strtotime($start)), 'dateRangeEnd'=>gmdate('Y-m-d\TH:i:s\Z', strtotime($end)), 'dateRangeType'=>'ABSOLUTE', 'detailedFilter'=>array('page'=>1,'pageSize'=>100,'sortColumn'=>'DATE','options'=>array('totals'=>'CALCULATE')), 'exportType'=>'JSON', 'invoicingState'=>'ALL', 'sortOrder'=>'DESCENDING', 'timeZone'=>wp_timezone_string());
        if (!empty($client['clockify_client_id'])) { $payload['clients'] = array('contains'=>'CONTAINS','ids'=>array($client['clockify_client_id']),'status'=>'ALL'); }
        $project_ids = array_filter(array_map('trim', explode(',', (string) $client['clockify_project_ids'])));
        if ($project_ids) { $payload['projects'] = array('contains'=>'CONTAINS','ids'=>array_values($project_ids),'status'=>'ALL'); }
        $url = 'https://reports.api.clockify.me/v1/workspaces/' . rawurlencode($s['workspace_id']) . '/reports/detailed';
        $response = wp_remote_post($url, array('timeout'=>45, 'headers'=>$this->clockify_headers(), 'body'=>wp_json_encode($payload)));
        return $this->remote_json($response);
    }
    private function remote_json($response) {
        if (is_wp_error($response)) { return $response; }
        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300) {
            /* translators: %d: HTTP status code returned by Clockify. */
            $message = sprintf(__('Clockify returned HTTP %d.', 'client-time-reports-for-clockify'), $code);
            $raw_body = wp_remote_retrieve_body($response);
            $decoded_error = json_decode($raw_body, true);
            if (is_array($decoded_error) && !empty($decoded_error['message'])) { $message .= ' ' . sanitize_text_field($decoded_error['message']); }
            return new WP_Error('clockify_http', $message);
        }
        return is_array($body) ? $body : array();
    }
    private function normalise_report_entries($data) {
        $rows = array();
        $items = isset($data['timeentries']) && is_array($data['timeentries']) ? $data['timeentries'] : (isset($data['entries']) && is_array($data['entries']) ? $data['entries'] : array());
        foreach ($items as $item) {
            $seconds = 0;
            if (isset($item['timeInterval']['duration'])) { $seconds = $this->duration_to_seconds($item['timeInterval']['duration']); }
            foreach (array('duration', 'durationSeconds', 'duration_seconds', 'time', 'timeSpent') as $duration_key) {
                if (!$seconds && isset($item[$duration_key])) { $seconds = $this->duration_to_seconds($item[$duration_key]); }
            }
            if (!$seconds && isset($item['amount'])) { $seconds = $this->duration_to_seconds($item['amount']); }
            $date = '';
            if (isset($item['timeInterval']['start'])) { $date = gmdate('Y-m-d H:i:s', strtotime($item['timeInterval']['start'])); }
            elseif (isset($item['date'])) { $date = gmdate('Y-m-d H:i:s', strtotime($item['date'])); }
            $rows[] = array('entry_date'=>$date, 'description'=>isset($item['description']) ? sanitize_text_field($item['description']) : '', 'project_name'=>isset($item['projectName']) ? sanitize_text_field($item['projectName']) : (isset($item['project']['name']) ? sanitize_text_field($item['project']['name']) : ''), 'task_name'=>isset($item['taskName']) ? sanitize_text_field($item['taskName']) : '', 'duration_seconds'=>$seconds, 'billable'=>!empty($item['billable']) ? 1 : 0);
        }
        return $rows;
    }
    private function duration_to_seconds($duration) {
        if (is_array($duration)) {
            foreach (array('seconds', 'totalSeconds', 'total_seconds', 'durationSeconds', 'duration_seconds') as $key) {
                if (isset($duration[$key]) && is_numeric($duration[$key])) { return max(0, (int) round((float) $duration[$key])); }
            }
            foreach (array('duration', 'time', 'text') as $key) {
                if (!empty($duration[$key])) { return $this->duration_to_seconds($duration[$key]); }
            }
            return 0;
        }
        if (is_numeric($duration)) {
            $number = (float) $duration;
            if ($number > 100000) { return max(0, (int) round($number / 1000)); }
            return max(0, (int) round($number));
        }
        $duration = trim((string) $duration);
        if ($duration === '') { return 0; }
        if (preg_match('/^P(?:\d+D)?T(?:(\d+(?:\.\d+)?)H)?(?:(\d+(?:\.\d+)?)M)?(?:(\d+(?:\.\d+)?)S)?$/i', $duration, $m)) {
            return (int) round(((float)($m[1] ?? 0) * 3600) + ((float)($m[2] ?? 0) * 60) + (float)($m[3] ?? 0));
        }
        if (preg_match('/^(\d{1,3}):(\d{2})(?::(\d{2}))?$/', $duration, $m)) {
            $hours = isset($m[3]) ? (int) $m[1] : 0;
            $minutes = isset($m[3]) ? (int) $m[2] : (int) $m[1];
            $seconds = isset($m[3]) ? (int) $m[3] : (int) $m[2];
            return max(0, ($hours * 3600) + ($minutes * 60) + $seconds);
        }
        if (preg_match('/(?:(\d+(?:\.\d+)?)\s*h(?:ours?)?)?\s*(?:(\d+(?:\.\d+)?)\s*m(?:in(?:ute)?s?)?)?\s*(?:(\d+(?:\.\d+)?)\s*s(?:ec(?:ond)?s?)?)?/i', $duration, $m) && trim($m[0]) !== '') {
            return (int) round(((float)($m[1] ?? 0) * 3600) + ((float)($m[2] ?? 0) * 60) + (float)($m[3] ?? 0));
        }
        return 0;
    }


    private function current_period($client) {
        $timezone = wp_timezone();
        $now = new DateTimeImmutable('now', $timezone);
        $frequency = isset($client['billing_frequency']) ? sanitize_key($client['billing_frequency']) : 'monthly';
        $cycle_type = isset($client['billing_cycle_type']) ? sanitize_key($client['billing_cycle_type']) : 'calendar';

        if ('weekly' === $frequency) {
            return $this->weekly_period($now, isset($client['week_start_day']) ? $client['week_start_day'] : 'monday');
        }

        if (in_array($frequency, array('monthly', 'quarterly'), true) && !empty($client['next_invoice_date'])) {
            $anchored = $this->period_from_next_invoice_date($client, $now, $frequency);
            if ($anchored) { return $anchored; }
        }

        if ('custom_monthly' === $cycle_type && in_array($frequency, array('monthly', 'quarterly'), true)) {
            $months = 'quarterly' === $frequency ? 3 : 1;
            return $this->custom_monthly_period($now, isset($client['custom_start_day']) ? absint($client['custom_start_day']) : 1, $months);
        }

        if ('quarterly' === $frequency) {
            $month = (int) $now->format('n');
            $start_month = ((int) floor(($month - 1) / 3) * 3) + 1;
            $start = $now->setDate((int) $now->format('Y'), $start_month, 1)->setTime(0, 0, 0);
            return array($start, $start->modify('+3 months')->modify('-1 second'));
        }

        $start = $now->modify('first day of this month')->setTime(0, 0, 0);
        return array($start, $start->modify('+1 month')->modify('-1 second'));
    }

    private function weekly_period(DateTimeImmutable $now, $week_start) {
        $allowed = array('monday' => 1, 'saturday' => 6, 'sunday' => 7);
        $start_day = isset($allowed[$week_start]) ? $allowed[$week_start] : 1;
        $today = (int) $now->format('N');
        $days_since = ($today - $start_day + 7) % 7;
        $start = $now->modify('-' . $days_since . ' days')->setTime(0, 0, 0);
        return array($start, $start->modify('+7 days')->modify('-1 second'));
    }

    private function custom_monthly_period(DateTimeImmutable $now, $start_day, $months) {
        $start_day = max(1, min(31, absint($start_day)));
        $candidate = $this->safe_date($now, (int) $now->format('Y'), (int) $now->format('m'), $start_day)->setTime(0, 0, 0);
        if ($now < $candidate) { $candidate = $this->safe_date($now, (int) $now->modify('-1 month')->format('Y'), (int) $now->modify('-1 month')->format('m'), $start_day)->setTime(0, 0, 0); }
        return array($candidate, $candidate->modify('+' . absint($months) . ' months')->modify('-1 second'));
    }

    private function period_from_next_invoice_date($client, DateTimeImmutable $now, $frequency) {
        $invoice_date = $this->next_invoice_date($client, $now, $frequency);
        if (!$invoice_date) { return false; }
        $months = 'quarterly' === $frequency ? 3 : 1;
        return array($invoice_date->modify('-' . $months . ' months')->setTime(0, 0, 0), $invoice_date->modify('-1 second'));
    }

    private function next_invoice_date($client, ?DateTimeImmutable $now = null, $frequency = null) {
        $now = $now ?: new DateTimeImmutable('now', wp_timezone());
        $frequency = $frequency ?: (isset($client['billing_frequency']) ? sanitize_key($client['billing_frequency']) : 'monthly');
        $time = !empty($client['invoice_time']) && preg_match('/^\d{2}:\d{2}$/', $client['invoice_time']) ? $client['invoice_time'] : '18:30';
        list($hour, $minute) = array_map('intval', explode(':', $time));

        if ('weekly' === $frequency) {
            list($start, $end) = $this->weekly_period($now, isset($client['week_start_day']) ? $client['week_start_day'] : 'monday');
            return $end->setTime($hour, $minute, 0);
        }

        if (empty($client['next_invoice_date']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $client['next_invoice_date'])) { return null; }
        $date = new DateTimeImmutable($client['next_invoice_date'] . ' ' . $time, wp_timezone());
        $step = 'quarterly' === $frequency ? '+3 months' : '+1 month';
        while ($date < $now) { $date = $date->modify($step); }
        return $date;
    }

    private function safe_date(DateTimeImmutable $base, $year, $month, $day) {
        $last = (int) $base->setDate($year, $month, 1)->format('t');
        return $base->setDate($year, $month, min($day, $last));
    }

    private function report_status_label($report, $client) {
        if (!$report) { return array('key'=>'empty','label'=>__('No report yet', 'client-time-reports-for-clockify'),'message'=>__('Run a manual sync to generate this client report.', 'client-time-reports-for-clockify')); }
        if (!empty($client['unlimited_hours'])) { return array('key'=>'good','label'=>__('Hourly billing', 'client-time-reports-for-clockify'),'message'=>__('This client is billed for all tracked billable time.', 'client-time-reports-for-clockify')); }
        $retainer = isset($report['retainer_seconds']) ? (int) $report['retainer_seconds'] : 0;
        if ($retainer <= 0) { return array('key'=>'good','label'=>__('Time tracked', 'client-time-reports-for-clockify'),'message'=>__('No fixed hour allocation is set for this client.', 'client-time-reports-for-clockify')); }
        $percent = (int) round(((int) $report['billable_seconds'] / max(1, $retainer)) * 100);
        if ($percent >= 100) { return array('key'=>'danger','label'=>__('Allocated hours exceeded', 'client-time-reports-for-clockify'),'message'=>__('This client has exceeded the allocated hours for this period.', 'client-time-reports-for-clockify')); }
        if ($percent >= 80) { return array('key'=>'warning','label'=>__('Close to allocation', 'client-time-reports-for-clockify'),'message'=>__('This client is close to using the allocated hours for this period.', 'client-time-reports-for-clockify')); }
        return array('key'=>'good','label'=>__('Within allocated hours', 'client-time-reports-for-clockify'),'message'=>__('This client is currently within the allocated hours for this period.', 'client-time-reports-for-clockify'));
    }

    private function money($amount) { return '£' . number_format((float) $amount, 2); }

    public function rewrite_rules() {
        $slug = sanitize_title($this->settings()['report_slug'] ?: 'client-reports');
        add_rewrite_rule('^' . preg_quote($slug, '/') . '/([^/]+)/?$', 'index.php?ctrfc_report_token=$matches[1]', 'top');
    }
    public function query_vars($vars) { $vars[] = 'ctrfc_report_token'; return $vars; }
    private function report_url($token) {
        if (!get_option('permalink_structure')) {
            return add_query_arg('ctrfc_report_token', rawurlencode($token), home_url('/'));
        }
        return home_url('/' . trim($this->settings()['report_slug'], '/') . '/' . rawurlencode($token) . '/');
    }
    public function maybe_render_report() {
        $token = get_query_var('ctrfc_report_token');
        if (!$token) { return; }
        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet', true);
        global $wpdb;
        $clients_table = self::table('clients');
        $reports_table = self::table('reports');
        $entries_table = self::table('entries');
        $client = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$clients_table} WHERE access_token=%s AND active=1", sanitize_text_field($token)), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table query using controlled table name.
        if (!$client) { status_header(404); nocache_headers(); include get_404_template(); exit; }
        $reports_table = self::table('reports');
        $report = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$reports_table} WHERE client_id=%d ORDER BY generated_at DESC, id DESC LIMIT 1", $client['id']), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table query using controlled table name.
        $entries = $report ? $wpdb->get_results($wpdb->prepare("SELECT * FROM {$entries_table} WHERE report_id=%d ORDER BY entry_date DESC", $report['id']), ARRAY_A) : array(); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin custom table query using controlled table name.
        $settings = $this->settings();
        $company = !empty($settings['company_name']) ? $settings['company_name'] : get_bloginfo('name');
        $period_text = $report ? date_i18n('j M Y', strtotime($report['period_start'])) . ' – ' . date_i18n('j M Y', strtotime($report['period_end'])) : __('No report generated yet', 'client-time-reports-for-clockify');
        $status = $this->report_status_label($report, $client);
        $invoice = '—';
        if ($report) {
            $invoice_source = !empty($report['invoice_created_at']) ? $report['invoice_created_at'] : $this->invoice_created_from_period_end($report['period_end'], $client);
            $invoice = $invoice_source ? date_i18n('j M Y H:i', strtotime($invoice_source)) : '—';
        }
        $show_costs = !empty($client['show_costs']);
        $unlimited = !empty($client['unlimited_hours']);
        $retainer_seconds = $report && isset($report['retainer_seconds']) ? (int) $report['retainer_seconds'] : 0;
        $percent = ($report && !$unlimited && $retainer_seconds > 0) ? (int) round(((int) $report['billable_seconds'] / max(1, $retainer_seconds)) * 100) : 0;
        $safe_percent = min(100, $percent);
        $day_totals = array();
        foreach ($entries as $e) {
            if (empty($e['entry_date'])) { continue; }
            $key = date_i18n('D j M', strtotime($e['entry_date']));
            if (!isset($day_totals[$key])) { $day_totals[$key] = 0; }
            $day_totals[$key] += (int) $e['duration_seconds'];
        }
        $max_day = $day_totals ? max($day_totals) : 0;
        $language_attributes = get_language_attributes();
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_language_attributes() is generated by WordPress core for the html tag.
        echo '<!doctype html><html ' . $language_attributes . '><head><meta charset="' . esc_attr(get_bloginfo('charset')) . '"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive,nosnippet"><title>' . esc_html($client['client_name']) . ' - ' . esc_html__('Client Time Report', 'client-time-reports-for-clockify') . '</title>';
        wp_head(); echo '</head><body class="ctrfc-report-body"><main class="ctrfc-report-shell">';
        echo '<section class="ctrfc-report-hero"><div class="ctrfc-brand-row"><div><p class="ctrfc-eyebrow">' . esc_html($company) . '</p><h1>' . esc_html__('Client Time Report', 'client-time-reports-for-clockify') . '</h1></div></div><div class="ctrfc-report-meta"><strong>' . esc_html($client['client_name']) . '</strong><span>' . esc_html($period_text) . '</span>';
        if ($report) { /* translators: %s: report generated date and time. */ echo '<span>' . esc_html(sprintf(__('Updated %s', 'client-time-reports-for-clockify'), date_i18n('j M Y, H:i', strtotime($report['generated_at'])))) . '</span>'; }
        echo '</div></section>';
        echo '<section class="ctrfc-status-strip ctrfc-status-' . esc_attr($status['key']) . '"><span>' . esc_html($status['label']) . '</span><small>' . esc_html($status['message']) . '</small></section>';
        if (!$report) {
            echo '<section class="ctrfc-empty"><h2>' . esc_html__('Report not generated yet', 'client-time-reports-for-clockify') . '</h2><p>' . esc_html__('This client has been set up, but no Clockify report snapshot has been generated yet.', 'client-time-reports-for-clockify') . '</p></section>';
        } else {
            echo '<section class="ctrfc-card-grid"><article class="ctrfc-stat-card"><span>' . esc_html__('Tracked time', 'client-time-reports-for-clockify') . '</span><strong>' . esc_html($this->seconds_to_time($report['total_seconds'])) . '</strong></article><article class="ctrfc-stat-card"><span>' . esc_html__('Billable time', 'client-time-reports-for-clockify') . '</span><strong>' . esc_html($this->seconds_to_time($report['billable_seconds'])) . '</strong></article><article class="ctrfc-stat-card ctrfc-stat-card-wide"><span>' . esc_html__('Next invoice created', 'client-time-reports-for-clockify') . '</span><strong>' . esc_html($invoice) . '</strong></article>';
            if ($unlimited) { echo '<article class="ctrfc-stat-card"><span>' . esc_html__('Billing type', 'client-time-reports-for-clockify') . '</span><strong>' . esc_html__('Unlimited hours', 'client-time-reports-for-clockify') . '</strong></article>'; }
            elseif ($retainer_seconds > 0) { echo '<article class="ctrfc-stat-card"><span>' . esc_html__('Allocated hours used', 'client-time-reports-for-clockify') . '</span><strong>' . esc_html((string) $percent) . '%</strong></article>'; }
            if ($show_costs) {
                if ($unlimited) { echo '<article class="ctrfc-stat-card ctrfc-stat-card-cost"><span>' . esc_html__('Current estimate', 'client-time-reports-for-clockify') . '</span><strong>' . esc_html($this->money($report['estimated_value'])) . '</strong></article>'; }
                elseif ($retainer_seconds > 0 && (int) $report['extra_seconds'] > 0) { echo '<article class="ctrfc-stat-card ctrfc-stat-alert ctrfc-stat-card-cost"><span>' . esc_html__('Additional time estimate', 'client-time-reports-for-clockify') . '</span><strong>' . esc_html($this->money($report['extra_value'])) . '</strong></article>'; }
                elseif ($retainer_seconds > 0) { echo '<article class="ctrfc-stat-card ctrfc-stat-good"><span>' . esc_html__('Billing status', 'client-time-reports-for-clockify') . '</span><strong>' . esc_html__('Within allocated hours', 'client-time-reports-for-clockify') . '</strong></article>'; }
            }
            echo '</section>';
            echo '<section class="ctrfc-dashboard-grid"><article class="ctrfc-panel ctrfc-chart-panel"><h2>' . esc_html($unlimited ? __('Hourly billing', 'client-time-reports-for-clockify') : __('Time summary', 'client-time-reports-for-clockify')) . '</h2>';
            if (!$unlimited && $retainer_seconds > 0) { echo '<div class="ctrfc-ring" style="--ctrfc-percent:' . esc_attr((string) $safe_percent) . '"><span>' . esc_html((string) $safe_percent) . '%</span></div>'; }
            else { echo '<div class="ctrfc-open-billing-badge">' . esc_html($unlimited ? __('No set hour limit', 'client-time-reports-for-clockify') : __('No fixed allocation', 'client-time-reports-for-clockify')) . '</div>'; }
            echo '<div class="ctrfc-mini-table"><div><span>' . esc_html__('Report period', 'client-time-reports-for-clockify') . '</span><strong>' . esc_html($period_text) . '</strong></div><div><span>' . esc_html__('Tracked time', 'client-time-reports-for-clockify') . '</span><strong>' . esc_html($this->seconds_to_time($report['total_seconds'])) . '</strong></div><div><span>' . esc_html__('Billable time', 'client-time-reports-for-clockify') . '</span><strong>' . esc_html($this->seconds_to_time($report['billable_seconds'])) . '</strong></div></div></article>';
            echo '<article class="ctrfc-panel"><div class="ctrfc-section-heading"><div><h2>' . esc_html__('Time by day', 'client-time-reports-for-clockify') . '</h2><p>' . esc_html__('Tracked time across this report period.', 'client-time-reports-for-clockify') . '</p></div></div>';
            if (!$day_totals) { echo '<div class="ctrfc-empty-inline"><strong>' . esc_html__('No daily breakdown yet', 'client-time-reports-for-clockify') . '</strong><span>' . esc_html__('Sync Clockify entries to populate this chart.', 'client-time-reports-for-clockify') . '</span></div>'; }
            else { echo '<div class="ctrfc-bar-chart">'; foreach ($day_totals as $label => $seconds) { $width = $max_day ? round(($seconds / $max_day) * 100) : 0; echo '<div class="ctrfc-bar-row"><span class="ctrfc-bar-label">' . esc_html($label) . '</span><span class="ctrfc-bar-track"><span class="ctrfc-bar-fill" style="--ctrfc-bar-width:' . esc_attr((string) $width) . '%"></span></span><strong>' . esc_html($this->seconds_to_time($seconds)) . '</strong></div>'; } echo '</div>'; }
            echo '</article></section>';
            echo '<section class="ctrfc-panel"><div class="ctrfc-section-heading"><div><h2>' . esc_html__('Recent tracked work', 'client-time-reports-for-clockify') . '</h2><p>' . esc_html__('Detailed entries pulled from Clockify.', 'client-time-reports-for-clockify') . '</p></div>';
            if (!empty($client['clockify_shared_url'])) { echo '<a class="ctrfc-button" href="' . esc_url($client['clockify_shared_url']) . '" target="_blank" rel="noopener nofollow">' . esc_html__('View full Clockify report', 'client-time-reports-for-clockify') . '</a>'; }
            echo '</div>';
            if (!$entries) { echo '<div class="ctrfc-empty-inline"><strong>' . esc_html__('No detailed entries saved', 'client-time-reports-for-clockify') . '</strong><span>' . esc_html__('The summary totals were created, but no detailed Clockify rows were returned.', 'client-time-reports-for-clockify') . '</span></div>'; }
            else { echo '<div class="ctrfc-table-wrap"><table class="ctrfc-table"><thead><tr><th>' . esc_html__('Date', 'client-time-reports-for-clockify') . '</th><th>' . esc_html__('Work', 'client-time-reports-for-clockify') . '</th><th>' . esc_html__('Project', 'client-time-reports-for-clockify') . '</th><th>' . esc_html__('Time', 'client-time-reports-for-clockify') . '</th></tr></thead><tbody>'; foreach ($entries as $e) { echo '<tr><td data-label="Date">' . esc_html($e['entry_date'] ? date_i18n('j M Y', strtotime($e['entry_date'])) : '—') . '</td><td data-label="Work">' . esc_html($e['description'] ?: __('Tracked work', 'client-time-reports-for-clockify')) . '</td><td data-label="Project">' . esc_html($e['project_name'] ?: '—') . '</td><td data-label="Time">' . esc_html($this->seconds_to_time($e['duration_seconds'])) . '</td></tr>'; } echo '</tbody></table></div>'; }
            echo '</section>';
        }
        echo '<footer class="ctrfc-report-footer"><span>' . esc_html__('Secure report generated from Clockify data.', 'client-time-reports-for-clockify') . '</span></footer></main>'; wp_footer(); echo '</body></html>'; exit;
    }
    public function robots_txt($output, $public) { $slug = trim($this->settings()['report_slug'], '/'); return $output . "\nDisallow: /" . $slug . "/\n"; }
    private function seconds_to_time($seconds) { $seconds = absint($seconds); $h = floor($seconds / 3600); $m = floor(($seconds % 3600) / 60); return sprintf('%dh %02dm', $h, $m); }

}

register_activation_hook(__FILE__, array('CTRFC_Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('CTRFC_Plugin', 'deactivate'));
CTRFC_Plugin::instance();
