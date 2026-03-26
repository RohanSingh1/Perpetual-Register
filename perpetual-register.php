<?php
/**
 * Plugin Name:       Perpetual Register
 * Plugin URI:        https://fossnovena.org
 * Description:       Import and display a Perpetual Register from CSV. Supports Replace and Append modes. Use shortcode [perpetual_register] on any page.
 * Version:           1.0.0
 * Author:            Rohan
 * Author URI:        https://fossnovena.org
 * License:           GPL-2.0+
 * Text Domain:       perpetual-register
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'PR_VERSION',    '1.0.0' );
define( 'PR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'PR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'PR_TABLE',      'perpetual_register' );


/* ==========================================================
   1. ACTIVATION — create DB table
   ========================================================== */
register_activation_hook( __FILE__, 'pr_activate' );
function pr_activate() {
    pr_create_table();
    flush_rewrite_rules();
}


/* ==========================================================
   2. DEACTIVATION
   ========================================================== */
register_deactivation_hook( __FILE__, 'pr_deactivate' );
function pr_deactivate() {
    flush_rewrite_rules();
}


/* ==========================================================
   3. UNINSTALL — drop table & clean options
   ========================================================== */
register_uninstall_hook( __FILE__, 'pr_uninstall' );
function pr_uninstall() {
    global $wpdb;
    $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}" . PR_TABLE );
    delete_option( 'pr_import_logs' );
    delete_option( 'pr_db_version' );
}


/* ==========================================================
   4. CREATE / UPGRADE DATABASE TABLE
   ========================================================== */
function pr_create_table() {
    global $wpdb;
    $table   = $wpdb->prefix . PR_TABLE;
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE IF NOT EXISTS {$table} (
        id          BIGINT(20)    NOT NULL,
        entry       VARCHAR(255)  NOT NULL,
        life_stats  VARCHAR(150)  DEFAULT '',
        sort        VARCHAR(255)  NOT NULL,
        imported_at DATETIME      DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        KEY sort_idx (sort(100))
    ) {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql );
    update_option( 'pr_db_version', PR_VERSION );
}
add_action( 'plugins_loaded', function () {
    if ( get_option( 'pr_db_version' ) !== PR_VERSION ) {
        pr_create_table();
    }
} );


/* ==========================================================
   5. ADMIN MENU
   ========================================================== */
add_action( 'admin_menu', 'pr_add_menu' );
function pr_add_menu() {
    add_menu_page(
        'Perpetual Register',
        'Perpetual Register',
        'manage_options',
        'perpetual-register',
        'pr_admin_page',
        'dashicons-list-view',
        30
    );
}


/* ==========================================================
   6. ENQUEUE ADMIN STYLES
   ========================================================== */
add_action( 'admin_enqueue_scripts', 'pr_admin_assets' );
function pr_admin_assets( $hook ) {
    if ( $hook !== 'toplevel_page_perpetual-register' ) return;
    wp_enqueue_style(
        'pr-admin',
        PR_PLUGIN_URL . 'assets/admin.css',
        [],
        PR_VERSION
    );
}


/* ==========================================================
   7. HANDLE CSV UPLOAD
   ========================================================== */
add_action( 'admin_init', 'pr_handle_upload' );
function pr_handle_upload() {
    if ( ! isset( $_POST['pr_action_nonce'] ) ) return;
    if ( ! wp_verify_nonce( $_POST['pr_action_nonce'], 'pr_csv_upload' ) ) {
        wp_die( 'Security check failed.' );
    }
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'Unauthorized.' );
    }

    // No file
    if ( empty( $_FILES['pr_csv']['tmp_name'] ) ) {
        pr_set_notice( 'error', 'No file uploaded. Please choose a CSV file.' );
        return;
    }

    $ext = strtolower( pathinfo( $_FILES['pr_csv']['name'], PATHINFO_EXTENSION ) );
    if ( $ext !== 'csv' ) {
        pr_set_notice( 'error', 'Invalid file type. Only <strong>.csv</strong> files are accepted.' );
        return;
    }

    // --- Parse CSV ---
    $handle  = fopen( $_FILES['pr_csv']['tmp_name'], 'r' );
    $raw_hdr = fgetcsv( $handle );
    if ( ! $raw_hdr ) {
        fclose( $handle );
        pr_set_notice( 'error', 'Could not read CSV headers. The file may be empty.' );
        return;
    }

    // Normalise headers: lowercase, strip spaces & underscores
    $norm = function( $h ) {
        return strtolower( str_replace( [ ' ', '_' ], '', trim( $h ) ) );
    };
    $headers = array_map( $norm, $raw_hdr );

    // Validate required columns
    $required = [ 'id', 'entry', 'lifestats', 'sort' ];
    foreach ( $required as $req ) {
        if ( ! in_array( $req, $headers, true ) ) {
            fclose( $handle );
            pr_set_notice( 'error', "Missing required column: <strong>{$req}</strong>. Expected: id, entry, lifeStats, sort." );
            return;
        }
    }

    // Map positions
    $c = [
        'id'         => array_search( 'id',         $headers ),
        'entry'      => array_search( 'entry',       $headers ),
        'life_stats' => array_search( 'lifestats',   $headers ),
        'sort'       => array_search( 'sort',         $headers ),
    ];

    $rows = [];
    while ( ( $row = fgetcsv( $handle ) ) !== false ) {
        if ( empty( trim( $row[ $c['id'] ] ?? '' ) ) ) continue;
        $rows[] = [
            'id'         => absint( $row[ $c['id'] ] ),
            'entry'      => sanitize_text_field( $row[ $c['entry'] ] ?? '' ),
            'life_stats' => sanitize_text_field( $row[ $c['life_stats'] ] ?? '' ),
            'sort'       => sanitize_text_field( $row[ $c['sort'] ] ?? '' ),
        ];
    }
    fclose( $handle );

    if ( empty( $rows ) ) {
        pr_set_notice( 'error', 'The CSV file contains no valid data rows.' );
        return;
    }

    global $wpdb;
    $table = $wpdb->prefix . PR_TABLE;
    $mode  = sanitize_text_field( $_POST['pr_mode'] ?? 'append' );
    $count = 0;

    if ( $mode === 'replace' ) {
        $wpdb->query( "TRUNCATE TABLE {$table}" );
    }

    foreach ( $rows as $r ) {
        $result = $wpdb->replace( $table, [
            'id'          => $r['id'],
            'entry'       => $r['entry'],
            'life_stats'  => $r['life_stats'],
            'sort'        => $r['sort'],
            'imported_at' => current_time( 'mysql' ),
        ] );
        if ( $result !== false ) $count++;
    }

    // Save import log
    $logs   = get_option( 'pr_import_logs', [] );
    $logs[] = [
        'date'     => current_time( 'mysql' ),
        'mode'     => $mode,
        'count'    => $count,
        'filename' => sanitize_text_field( $_FILES['pr_csv']['name'] ),
        'user'     => wp_get_current_user()->user_login,
    ];
    update_option( 'pr_import_logs', array_slice( $logs, -20 ) );

    $label = $mode === 'replace' ? 'replaced' : 'appended / updated';
    pr_set_notice( 'success', "Register {$label} successfully. <strong>{$count} records</strong> are now live." );
}


/* ==========================================================
   8. NOTICE HELPER
   ========================================================== */
function pr_set_notice( $type, $msg ) {
    set_transient( 'pr_admin_notice', [ 'type' => $type, 'msg' => $msg ], 60 );
}


/* ==========================================================
   9. ADMIN PAGE HTML
   ========================================================== */
function pr_admin_page() {
    global $wpdb;
    $table  = $wpdb->prefix . PR_TABLE;
    $total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
    $logs   = array_reverse( get_option( 'pr_import_logs', [] ) );
    $notice = get_transient( 'pr_admin_notice' );
    if ( $notice ) delete_transient( 'pr_admin_notice' );
    ?>
    <div class="wrap pr-admin">
        <h1 class="wp-heading-inline">
            <span class="dashicons dashicons-list-view" style="font-size:30px;vertical-align:middle;margin-right:8px;"></span>
            Perpetual Register
        </h1>
        <hr class="wp-header-end">

        <?php if ( $notice ) : ?>
        <div class="notice notice-<?= $notice['type'] === 'success' ? 'success' : 'error' ?> is-dismissible" style="margin-top:16px;">
            <p><?= $notice['msg'] ?></p>
        </div>
        <?php endif; ?>

        <!-- Stats bar -->
        <div class="pr-stats-bar">
            <div class="pr-stat-card">
                <span class="pr-stat-label">Total Records</span>
                <span class="pr-stat-value"><?= number_format( $total ) ?></span>
            </div>
            <div class="pr-stat-card">
                <span class="pr-stat-label">Imports Logged</span>
                <span class="pr-stat-value"><?= count( $logs ) ?></span>
            </div>
            <div class="pr-stat-card">
                <span class="pr-stat-label">Shortcode</span>
                <span class="pr-stat-value" style="font-size:15px;font-family:monospace;">[perpetual_register]</span>
            </div>
        </div>

        <div class="pr-grid">

            <!-- Upload Form -->
            <div class="pr-card">
                <h2>Import CSV</h2>
                <p class="pr-hint">Expected columns: <code>id</code>, <code>entry</code>, <code>lifeStats</code>, <code>sort</code></p>

                <form method="post" enctype="multipart/form-data" id="pr-upload-form">
                    <?php wp_nonce_field( 'pr_csv_upload', 'pr_action_nonce' ); ?>

                    <div class="pr-field">
                        <label for="pr_csv">CSV File <span class="required">*</span></label>
                        <input type="file" name="pr_csv" id="pr_csv" accept=".csv" required>
                    </div>

                    <div class="pr-field">
                        <label>Import Mode</label>
                        <div class="pr-radio-group">
                            <label class="pr-radio-label">
                                <input type="radio" name="pr_mode" value="append" checked>
                                <span>
                                    <strong>Append / Update</strong>
                                    <small>Add new records and update existing ones by ID. Existing data is preserved.</small>
                                </span>
                            </label>
                            <label class="pr-radio-label">
                                <input type="radio" name="pr_mode" value="replace">
                                <span>
                                    <strong>Replace All</strong>
                                    <small>Wipe the entire register and import fresh from this CSV.</small>
                                </span>
                            </label>
                        </div>
                    </div>

                    <!-- Confirmation for Replace mode -->
                    <div id="pr-replace-warning" style="display:none;" class="pr-warning">
                        <span class="dashicons dashicons-warning"></span>
                        <strong>Warning:</strong> Replace mode will permanently delete all existing records before importing.
                    </div>

                    <button type="submit" class="button button-primary pr-submit-btn" id="pr-submit">
                        <span class="dashicons dashicons-upload"></span> Upload &amp; Import
                    </button>
                </form>
            </div>

            <!-- Import History -->
            <div class="pr-card">
                <h2>Import History</h2>
                <?php if ( empty( $logs ) ) : ?>
                    <p class="pr-hint">No imports yet.</p>
                <?php else : ?>
                <table class="widefat pr-log-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>File</th>
                            <th>Mode</th>
                            <th>Records</th>
                            <th>User</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $logs as $log ) : ?>
                        <tr>
                            <td><?= esc_html( $log['date'] ) ?></td>
                            <td><?= esc_html( $log['filename'] ?? '—' ) ?></td>
                            <td>
                                <span class="pr-badge pr-badge-<?= $log['mode'] ?>">
                                    <?= ucfirst( esc_html( $log['mode'] ) ) ?>
                                </span>
                            </td>
                            <td><?= number_format( $log['count'] ) ?></td>
                            <td><?= esc_html( $log['user'] ) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>

        </div><!-- .pr-grid -->
    </div><!-- .wrap -->

    <script>
    (function(){
        var radios  = document.querySelectorAll('input[name="pr_mode"]');
        var warning = document.getElementById('pr-replace-warning');
        var form    = document.getElementById('pr-upload-form');

        radios.forEach(function(r){
            r.addEventListener('change', function(){
                warning.style.display = (this.value === 'replace') ? 'flex' : 'none';
            });
        });

        form.addEventListener('submit', function(e){
            var mode = document.querySelector('input[name="pr_mode"]:checked').value;
            if (mode === 'replace') {
                if (!confirm('Are you sure you want to REPLACE the entire register? This cannot be undone.')) {
                    e.preventDefault();
                }
            }
        });
    })();
    </script>
    <?php
}


/* ==========================================================
   10. ENQUEUE FRONTEND ASSETS
   ========================================================== */
add_action( 'wp_enqueue_scripts', 'pr_frontend_assets' );
function pr_frontend_assets() {
    wp_enqueue_style(
        'pr-frontend',
        PR_PLUGIN_URL . 'assets/frontend.css',
        [],
        PR_VERSION
    );
}


/* ==========================================================
   11. SHORTCODE [perpetual_register]
   ========================================================== */
add_shortcode( 'perpetual_register', 'pr_render_shortcode' );
function pr_render_shortcode( $atts ) {
    global $wpdb;
    $table   = $wpdb->prefix . PR_TABLE;
    $records = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY sort ASC" );

    if ( empty( $records ) ) {
        return '<p class="pr-empty">The Perpetual Register is currently empty.</p>';
    }

    // Group records by first TWO letters of sort field
    $groups = [];
    foreach ( $records as $r ) {
        $key = strtoupper( substr( trim( $r->sort ), 0, 2 ) );
        $groups[ $key ][] = $r;
    }
    ksort( $groups );

    // Unique first letters for A-Z nav
    $letters = [];
    foreach ( array_keys( $groups ) as $key ) {
        $l = substr( $key, 0, 1 );
        if ( ! in_array( $l, $letters, true ) ) $letters[] = $l;
    }

    ob_start();
    ?>
    <div class="pr-wrap" id="pr-wrap">

        <!-- A–Z Grid Navigation -->
        <nav class="pr-az-nav" id="pr-az-nav" aria-label="Alphabetical index">
            <?php foreach ( range( 'A', 'Z' ) as $l ) : ?>
            <a class="pr-az-link"
               href="#"
               id="pr-nav-<?= $l ?>">
                <?= $l ?>
            </a>
            <?php endforeach; ?>
        </nav>

        <!-- Register grouped list -->
        <div class="pr-list-wrap" id="pr-list">
        <?php foreach ( $groups as $group_key => $group_records ) :
            $first_letter = substr( $group_key, 0, 1 );
        ?>
            <div class="pr-group" id="pr-letter-<?= esc_attr( $first_letter ) ?>" data-letter="<?= esc_attr( $first_letter ) ?>">
                <div class="pr-group-header"><?= esc_html( $group_key ) ?></div>
                <div class="pr-group-entries">
                    <?php foreach ( $group_records as $r ) :
                        $has_stats = ! empty( trim( $r->life_stats ) );
                    ?>
                    <div class="pr-entry" data-name="<?= esc_attr( strtolower( $r->sort ) ) ?>">
                        <p class="pr-name"><?= esc_html( $r->entry ) ?></p>
                        <?php if ( $has_stats ) : ?>
                        <p class="pr-stats"><?= esc_html( $r->life_stats ) ?></p>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
        </div>

        <p class="pr-no-results" id="pr-no-data" style="display:none;">
            No records found for this letter.
        </p>

    </div><!-- .pr-wrap -->

    <script>
    function prSetActive(el) {
        document.querySelectorAll('.pr-az-link').forEach(function(a){ a.classList.remove('active'); });
        el.classList.add('active');
    }

    // Show only active letter's groups, hide the rest
    function prShowLetter(letter) {
        document.querySelectorAll('.pr-group').forEach(function(g) {
            g.style.display = g.getAttribute('data-letter') === letter ? '' : 'none';
        });
    }

    // Show letter content or "no data" message
    function prShowLetter(letter) {
        document.querySelectorAll('.pr-group').forEach(function(g) {
            g.style.display = g.getAttribute('data-letter') === letter ? '' : 'none';
        });
        var noData = document.getElementById('pr-no-data');
        var hasGroup = document.querySelector('.pr-group[data-letter="' + letter + '"]');
        noData.style.display = hasGroup ? 'none' : '';
    }

    // Default: show first letter (A)
    prShowLetter('A');
    var firstNav = document.getElementById('pr-nav-A');
    if (firstNav) firstNav.classList.add('active');

    document.querySelectorAll('.pr-az-link').forEach(function(a) {
        a.addEventListener('click', function(e) {
            e.preventDefault();
            var letter = this.textContent.trim();
            prSetActive(this);
            prShowLetter(letter);
        });
    });
    </script>
    <?php
    return ob_get_clean();
}