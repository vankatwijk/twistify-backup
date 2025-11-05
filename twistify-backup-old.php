<?php
/**
 * Plugin Name: Twistify Backup & Restore
 * Description: Simple backup & restore to a single ZIP. Works in single site and multisite (Network Admin).
 * Version:     1.9.0
 * Author:      Twistify
 */

if (!defined('ABSPATH')) { exit; }

class Twistify_Backup {
    const SLUG = 'twistify-backup';
    const CAP  = 'manage_options'; // site admin
    const NCAP = 'manage_network_options'; // network admin
    const NONCE_ACTION = 'twb_nonce_action';
    const NONCE_NAME   = 'twb_nonce';
    const RESTORE_CONFIRM_TEXT = 'OVERWRITE MY CURRENT SITE DATA';

    /** Bootstrap */
    public static function init() {
        // Pages
        add_action('admin_menu', [__CLASS__, 'register_site_toplevel_menu']);
        if (is_multisite()) {
            add_action('network_admin_menu', [__CLASS__, 'register_network_toplevel_menu']);
        }

        // Actions
        add_action('admin_post_twb_create_backup',  [__CLASS__, 'handle_create_backup']);
        add_action('admin_post_twb_restore_backup', [__CLASS__, 'handle_restore_backup']);

        // Notices about ZipArchive
        add_action('admin_notices', [__CLASS__, 'zip_notice']);

        add_action('admin_post_twb_boost_limits', [Twistify_Backup::class, 'handle_boost_limits']);

    }

    /** Admin page (single-site) */
    public static function register_site_toplevel_menu() {
        if (!current_user_can(self::CAP)) return;

        $icon = plugin_dir_path(__FILE__) . 'assets/icon.png';
        $icon_url = file_exists($icon)
            ? plugin_dir_url(__FILE__) . 'assets/icon.png'
            : 'dashicons-superhero'; // fallback

        add_menu_page(
            'Twistify Backup & Restore', // Page Title
            'Twistify Backup',           // Menu Title (Top-level)
            self::CAP,                   // Capability
            self::SLUG,                  // Menu Slug
            [__CLASS__, 'render_page'],  // Callback
            $icon_url,                   // Icon
            60                           // Position
        );

        // Optional: hide the duplicate first submenu WP auto-creates
        remove_submenu_page(self::SLUG, self::SLUG);
    }

    /** Network admin page (multisite) */
    /** Top-level menu (Network Admin) */
    public static function register_network_toplevel_menu() {
        if (!current_user_can(self::NCAP)) return;

        $icon = plugin_dir_path(__FILE__) . 'assets/icon.png';
        $icon_url = file_exists($icon)
            ? plugin_dir_url(__FILE__) . 'assets/icon.png'
            : 'dashicons-superhero'; // fallback

        add_menu_page(
            'Twistify Backup (Network)',
            'Twistify Backup',
            self::NCAP,
            self::SLUG . '-network',         // separate slug for network context
            [__CLASS__, 'render_network_page'],
            $icon_url,
            60
        );

        // Optional: hide duplicate first submenu
        remove_submenu_page(self::SLUG . '-network', self::SLUG . '-network');
    }

    /** Show a warning if ZipArchive missing */
    public static function zip_notice() {
        if (!current_user_can(self::CAP) && !current_user_can(self::NCAP)) return;
        if (!class_exists('ZipArchive')) {
            echo '<div class="notice notice-error"><p><strong>Twistify Backup:</strong> PHP ZipArchive is not available. Ask your host to enable the zip extension.</p></div>';
        }
    }

    /** Render single-site page */
    public static function render_page() {
        if (!current_user_can(self::CAP)) { wp_die('Not allowed'); }
        self::render_common_page();
    }

    /** Render network page (lets you choose a site) */
    public static function render_network_page() {
        if (!current_user_can(self::NCAP)) { wp_die('Not allowed'); }

        $blog_id = isset($_GET['blog_id']) ? intval($_GET['blog_id']) : get_current_blog_id();

        echo '<div class="wrap"><h1>Twistify Backup (Network)</h1>';
        echo '<form method="get">';
        echo '<input type="hidden" name="page" value="'.esc_attr(self::SLUG.'-network').'">';
        echo '<label for="blog_id">Site:</label> ';
        echo '<select name="blog_id" id="blog_id">';
        foreach (get_sites(['number' => 9999]) as $site) {
            $selected = selected($blog_id, (int)$site->blog_id, false);
            $domain   = esc_html($site->domain . $site->path);
            echo "<option value='{$site->blog_id}' {$selected}>#{$site->blog_id} — {$domain}</option>";
        }
        echo '</select> <button class="button button-secondary">Switch</button>';
        echo '</form>';

        // Render the tools UI for that blog, forcing Network Admin postbacks
        self::render_common_page($blog_id, /* force_network_post */ true);

        echo '</div>';
    }

    /** Shared UI for backup/restore */
    /** Shared UI for backup/restore */
    private static function render_common_page($blog_id = null, $force_network_post = false) {

        // Existing backups (show when returning from split mode)
        $last = get_transient('twb_last_split_files_' . get_current_user_id());
        if ($last && is_array($last)) {
            echo '<div class="notice notice-success"><p><strong>Safe Mode backup complete.</strong> Download files below:</p><ul>';
            foreach ($last as $f) {
                $url = content_url(str_replace(WP_CONTENT_DIR, '', $f));
                echo '<li><a target="_blank" href="'.esc_url($url).'">'.esc_html(basename($f)).'</a></li>';
            }
            echo '</ul></div>';
            delete_transient('twb_last_split_files_' . get_current_user_id());
        }

        // Show any files in wp-content/uploads/twistify-backups
        $backupsDir = wp_upload_dir()['basedir'] . '/twistify-backups';
        if (is_dir($backupsDir)) {
            $files = array_values(array_filter(glob($backupsDir.'/*.zip') ?: [], 'is_file'));
            if ($files) {
                echo '<h2>Existing Backups</h2><ul>';
                foreach ($files as $f) {
                    $url = content_url(str_replace(WP_CONTENT_DIR, '', $f));
                    echo '<li><a target="_blank" href="'.esc_url($url).'">'.esc_html(basename($f)).'</a> <em>('.size_format(filesize($f)).')</em></li>';
                }
                echo '</ul>';
            }
        }

        // Canonical post target: network admin when forced, otherwise site admin
        $post_url = admin_url('admin-post.php');

        // Switch ONLY to read paths/placeholders for the selected blog
        $blog_id = $blog_id ?: get_current_blog_id();
        $switched = false;
        if ($blog_id && get_current_blog_id() !== $blog_id) {
            switch_to_blog($blog_id);
            $switched = true;
        }

        $nonce   = wp_create_nonce(self::NONCE_ACTION);
        $uploads = wp_get_upload_dir();

        echo '<div class="wrap">';
        echo '<h1>Twistify Backup</h1>';
        echo '<p>This tool creates a ZIP with:</p>';
        echo '<ul style="list-style: disc; margin-left: 1.5em;">';
        echo '<li>Database tables for this site (prefix-aware, multisite safe)</li>';
        echo '<li><code>wp-content/uploads</code>, <code>wp-content/plugins</code>, <code>wp-content/themes</code>, <code>wp-content/mu-plugins</code></li>';
        echo '<li>A JSON manifest for sanity checks</li>';
        echo '</ul>';

        // BACKUP
        echo '<h2>Create Backup</h2>';
        echo '<form method="post" action="'.esc_url($post_url).'">';
        echo '<input type="hidden" name="action" value="twb_create_backup">';
        echo '<input type="hidden" name="'.self::NONCE_NAME.'" value="'.$nonce.'">';
        echo '<input type="hidden" name="blog_id" value="'.intval($blog_id).'">';
        if ($force_network_post) {
            echo '<input type="hidden" name="twb_ctx" value="network">';
        }

        echo '<p><label><input type="checkbox" name="include_plugins" checked> Include plugins</label></p>';
        echo '<p><label><input type="checkbox" name="include_themes" checked> Include themes</label></p>';
        echo '<p><label><input type="checkbox" name="include_muplugins" checked> Include mu-plugins</label></p>';
        echo '<p><label><input type="checkbox" name="include_uploads" checked> Include uploads (' . esc_html($uploads['basedir']) . ')</label></p>';
        echo '<p><label><input type="checkbox" name="exclude_caches" checked> Exclude cache directories (wp-content/cache, object-cache, etc.)</label></p>';

        echo '<h3>Backup Mode</h3>';
        echo '<p><label><input type="radio" name="mode" value="single" checked> Single ZIP (faster, may time out on huge sites)</label></p>';
        echo '<p><label><input type="radio" name="mode" value="split"> Safe Mode (split into multiple ZIPs: db/plugins/themes/uploads by year)</label></p>';
        echo '<p><label>Uploads cutoff (optional, days): <input type="number" name="uploads_days" min="0" step="1" placeholder="0 = all"></label></p>';

        echo '<p><button class="button button-primary">Create & Download ZIP</button></p>';
        echo '</form>';

        // RESTORE
        echo '<hr><h2>Restore Backup</h2>';
        echo '<p><strong>Warning:</strong> restoring will DROP and REPLACE this site’s database tables and overwrite files in selected directories.</p>';

        echo '<form method="post" action="'.esc_url($post_url).'" enctype="multipart/form-data" onsubmit="return confirm(\'This will overwrite this site. Are you sure?\')">';
        echo '<input type="hidden" name="action" value="twb_restore_backup">';
        echo '<input type="hidden" name="'.self::NONCE_NAME.'" value="'.$nonce.'">';
        echo '<input type="hidden" name="blog_id" value="'.intval($blog_id).'">';
        if ($force_network_post) {
            echo '<input type="hidden" name="twb_ctx" value="network">';
        }

        echo '<p><label>Upload ZIP: <input type="file" name="twb_zip" accept=".zip"></label></p>';
        // List existing ZIPs for server-side restore
        $uploads_dir = wp_get_upload_dir();

        $existing = [];
        $rii = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($uploads_dir['basedir'], FilesystemIterator::SKIP_DOTS)
        );
        foreach ($rii as $file) {
            if ($file->isFile() && str_ends_with(strtolower($file->getFilename()), '.zip')) {
                $existing[] = $file->getPathname();
            }
        }

        echo '<p><strong>Or restore from a ZIP already on the server:</strong></p>';
        echo '<p><label>Choose backup file: <select name="twb_server_zip">';
        echo '<option value="">— none —</option>';
        if ($existing) {
            foreach ($existing as $f) {
                echo '<option value="'.esc_attr($f).'">'.esc_html(basename($f)).' ('.size_format(filesize($f)).')</option>';
            }
        }
        echo '</select></label></p>';

        echo '<p><label><input type="checkbox" name="restore_plugins"> Restore plugins</label></p>';
        echo '<p><label><input type="checkbox" name="restore_themes"> Restore themes</label></p>';
        echo '<p><label><input type="checkbox" name="restore_muplugins"> Restore mu-plugins</label></p>';
        echo '<p><label><input type="checkbox" name="restore_uploads" checked> Restore uploads</label></p>';
        echo '<p><label><input type="checkbox" name="restore_database" checked> Restore database (this site tables only)</label></p>';

        echo '<h3>Search & Replace (for cross-domain restores)</h3>';
        echo '<p><label>Search (old URL / path): <input type="text" name="srch" placeholder="https://old-domain.com" size="50"></label></p>';
        echo '<p><label>Replace (new URL / path): <input type="text" name="repl" placeholder="https://new-domain.com" size="50"></label></p>';
        echo '<p><label><input type="checkbox" name="sr_safe" checked> Safe replace in serialized tables (options, postmeta, usermeta, termmeta)</label></p>';
        echo '<p><label><input type="checkbox" name="sr_deep"> Also replace in other text columns (less safe, uses SQL REPLACE)</label></p>';

        echo '<p><em>Type to confirm "'.esc_attr(self::RESTORE_CONFIRM_TEXT).'" :</em> <input type="text" name="restore_confirm" placeholder="'.esc_attr(self::RESTORE_CONFIRM_TEXT).'" size="50" required></p>';
        echo '<p><button class="button button-secondary">Restore from ZIP</button></p>';
        echo '</form>';

        if ($switched) { restore_current_blog(); }
        echo '</div>';

        echo '<hr><h2>Increase upload limits</h2>';
        echo '<p><strong>Warning:</strong> This will increase your php memory_limit max_execution_time and max_input_time</p>';

        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        echo '<input type="hidden" name="action" value="twb_boost_limits">';
        echo '<input type="hidden" name="'.self::NONCE_NAME.'" value="'.esc_attr(wp_create_nonce(self::NONCE_ACTION)).'">';
        echo '<button class="button">Attempt to boost PHP upload limits</button>';
        echo '</form>';

        // Detect if Bitnami stack is used
        $is_bitnami = file_exists('/opt/bitnami/ctlscript.sh');

        // Define commands (display only, never executed)
        $bitnami_cmd = <<<'EOC'
        sudo bash -c 'ini="/opt/bitnami/php/etc/php.ini"; cp "$ini" "$ini.bak.$(date +%F-%H%M)"; sed -i -E -e "s|^;?\\s*upload_max_filesize\\s*=.*$|upload_max_filesize = 1024M|" -e "s|^;?\\s*post_max_size\\s*=.*$|post_max_size = 1024M|" -e "s|^;?\\s*max_execution_time\\s*=.*$|max_execution_time = 900|" -e "s|^;?\\s*max_input_time\\s*=.*$|max_input_time = 900|" -e "s|^;?\\s*memory_limit\\s*=.*$|memory_limit = 4096M|" "$ini"; /opt/bitnami/ctlscript.sh restart' 
EOC;

        $universal_cmd = <<<'EOC'
        sudo bash -c 'ini=$(php -i | grep "Loaded Configuration File" | awk "{print \\$5}"); cp "$ini" "$ini.bak.$(date +%F-%H%M)"; sed -i -E -e "s|^;?\\s*upload_max_filesize\\s*=.*$|upload_max_filesize = 1024M|" -e "s|^;?\\s*post_max_size\\s*=.*$|post_max_size = 1024M|" -e "s|^;?\\s*max_execution_time\\s*=.*$|max_execution_time = 900|" -e "s|^;?\\s*max_input_time\\s*=.*$|max_input_time = 900|" -e "s|^;?\\s*memory_limit\\s*=.*$|memory_limit = 4096M|" "$ini"; if command -v systemctl >/dev/null; then (systemctl restart apache2 2>/dev/null || systemctl restart php*-fpm 2>/dev/null || systemctl restart nginx 2>/dev/null); else service apache2 restart 2>/dev/null || service php*-fpm restart 2>/dev/null || service nginx restart 2>/dev/null; fi'
EOC;

        echo '
        <style>
        .twb-cmd-section { margin: 24px 0; padding: 16px; background: #fff; border: 1px solid #ccd0d4; border-radius: 6px; }
        .twb-cmd-section h2 { margin-top: 0; font-size: 18px; }
        .twb-cmd-note { color: #444; font-size: 13px; margin-bottom: 10px; }
        .twb-cmd { display: block; width: 100%; background: #f6f7f7; color: #1d2327; font-family: Menlo, Consolas, monospace; font-size: 13px; padding: 10px; border-radius: 4px; border: 1px solid #dcdfe4; white-space: pre-wrap; }
        </style>';

        echo '<div class="twb-cmd-section">
        <h2>Increase PHP upload & execution limits (server commands)</h2>
        <p class="twb-cmd-note">
            These commands are meant to be run <strong>via SSH</strong>...
        </p>';

        if ($is_bitnami) {
        echo '<h3>For Bitnami WordPress servers:</h3>';
        echo '<pre class="twb-cmd">' . esc_html($bitnami_cmd) . '</pre>';
        echo '<p class="twb-cmd-note">This updates <code>/opt/bitnami/php/etc/php.ini</code> and restarts the Bitnami stack.</p>';
        }

        echo '<h3>For most Linux-based servers (Apache, Nginx, or PHP-FPM):</h3>';
        echo '<pre class="twb-cmd">' . esc_html($universal_cmd) . '</pre>';
        echo '<p class="twb-cmd-note">This finds your active <code>php.ini</code> ...</p>';
        echo '</div>';


        if ($res = get_transient('twb_boost_result_' . get_current_user_id())) {
            echo '<div class="notice notice-info"><p><strong>PHP limit boost attempt:</strong></p><ul>';
            foreach ($res['messages'] as $m) echo '<li>'.esc_html($m).'</li>';
            echo '</ul><p>Current (this request): upload_max_filesize='.esc_html($res['current']['upload_max_filesize']).
                ', post_max_size='.esc_html($res['current']['post_max_size']).'</p>';
            echo '<p><em>Note:</em> .user.ini changes apply to new requests only and may take a few minutes.</p></div>';
            delete_transient('twb_boost_result_' . get_current_user_id());
            
        }
    }


    /** Backup handler */
    public static function handle_create_backup() {

        self::boost_runtime_limits();

        if (!self::check_nonce_and_caps()) { wp_die('Not allowed'); }

        $blog_id = isset($_POST['blog_id']) ? intval($_POST['blog_id']) : get_current_blog_id();
        $include = [
            'plugins'   => !empty($_POST['include_plugins']),
            'themes'    => !empty($_POST['include_themes']),
            'muplugins' => !empty($_POST['include_muplugins']),
            'uploads'   => !empty($_POST['include_uploads']),
        ];
        $exclude_caches = !empty($_POST['exclude_caches']);

        // Sanitize mode
        $mode = isset($_POST['mode']) && $_POST['mode'] === 'split' ? 'split' : 'single';
        $uploads_days = max(0, intval($_POST['uploads_days'] ?? 0));

        if (is_multisite()) { switch_to_blog($blog_id); }
        $result = ($mode === 'split')
            ? self::create_backup_zip_split($include, $exclude_caches, $blog_id, $uploads_days)
            : self::create_backup_zip($include, $exclude_caches, $blog_id);
        if (is_multisite()) { restore_current_blog(); }  // ← keep this one

        // (Bug fix) Removed the duplicate restore_current_blog() here.

        if (is_wp_error($result)) {
            wp_die('Backup failed: ' . esc_html($result->get_error_message()));
        }

        if ($mode === 'split') {
            $created = isset($result['created']) && is_array($result['created']) ? $result['created'] : [];
            $q = ['page' => is_network_admin() ? self::SLUG.'-network' : self::SLUG, 'split_done' => 1];
            set_transient('twb_last_split_files_' . get_current_user_id(), $created, 15 * MINUTE_IN_SECONDS);
            wp_safe_redirect(add_query_arg($q, is_network_admin() ? network_admin_url('admin.php') : admin_url('admin.php')));
            exit;
        }

        // Single file streaming
        $zip_path = $result['zip_path'] ?? '';
        if (!$zip_path || !file_exists($zip_path)) { wp_die('Backup ZIP not found'); }

        // Prevent caching & header issues
        if (function_exists('nocache_headers')) { nocache_headers(); }
        while (ob_get_level()) { ob_end_clean(); }

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="'.basename($zip_path).'"');
        header('Content-Length: ' . filesize($zip_path));
        header('X-Content-Type-Options: nosniff');

        $fh = fopen($zip_path, 'rb');
        if ($fh) {
            fpassthru($fh);
            fclose($fh);
        } else {
            readfile($zip_path);
        }
        @unlink($zip_path);
        exit;
    }


    /** Restore handler */
    public static function handle_restore_backup() {
        self::boost_runtime_limits();

        $sr = [
            'search'  => isset($_POST['srch']) ? trim((string)$_POST['srch']) : '',
            'replace' => isset($_POST['repl']) ? trim((string)$_POST['repl']) : '',
            'safe'    => !empty($_POST['sr_safe']),
            'deep'    => !empty($_POST['sr_deep']),
        ];

        if (!self::check_nonce_and_caps()) { wp_die('Not allowed'); }

        $confirm = sanitize_text_field($_POST['restore_confirm'] ?? '');
        if ($confirm !== self::RESTORE_CONFIRM_TEXT) {
            wp_die('Confirmation text mismatch.');
        }

        $blog_id = isset($_POST['blog_id']) ? intval($_POST['blog_id']) : get_current_blog_id();
        $do = [
            'plugins'   => !empty($_POST['restore_plugins']),
            'themes'    => !empty($_POST['restore_themes']),
            'muplugins' => !empty($_POST['restore_muplugins']),
            'uploads'   => !empty($_POST['restore_uploads']),
            'database'  => !empty($_POST['restore_database']),
        ];

        // Prefer server file if provided
        $server_zip = isset($_POST['twb_server_zip']) ? trim((string)$_POST['twb_server_zip']) : '';
        $uploaded_tmp = false;
        if ($server_zip !== '' && file_exists($server_zip)) {
            $tmp = $server_zip;
        } else {
            // Fall back to HTTP upload (may hit 413 if too large)
            if (empty($_FILES['twb_zip']['tmp_name']) || $_FILES['twb_zip']['error'] !== UPLOAD_ERR_OK) {
                wp_die('Upload failed (or choose a server file).');
            }
            $tmp = wp_tempnam('twb_restore_');
            if (!$tmp) wp_die('Could not create temp file.');
            if (!move_uploaded_file($_FILES['twb_zip']['tmp_name'], $tmp)) {
                wp_die('Could not save uploaded file.');
            }
            $uploaded_tmp = true;
        }

        if (is_multisite()) { switch_to_blog($blog_id); }
        $result = self::restore_from_zip($tmp, $do, $blog_id, $sr);
        if (is_multisite()) { restore_current_blog(); }

        if (!empty($uploaded_tmp)) { @unlink($tmp); }

        if (is_wp_error($result)) {
            wp_die('Restore failed: ' . esc_html($result->get_error_message()));
        }

        // Redirect safely to dashboard (not plugin page) to avoid capability mismatch
        if (is_multisite()) {
            wp_safe_redirect(network_admin_url('index.php?twb_restored=1'));
        } else {
            wp_safe_redirect(admin_url('index.php?twb_restored=1'));
        }
        exit;
    }


    /** Split backup into multiple smaller ZIPs (db/plugins/themes/uploads per year) */
    private static function create_backup_zip_split(array $include, bool $exclude_caches, int $blog_id, int $uploads_days = 0) {
        global $wpdb;

        if (!class_exists('ZipArchive')) {
            return new WP_Error('zip_missing', 'ZipArchive unavailable');
        }
        $uploads = wp_upload_dir();
        $baseout = trailingslashit($uploads['basedir']) . 'twistify-backups';
        if (!wp_mkdir_p($baseout)) return new WP_Error('dir', 'Could not create backups dir');

        $host  = parse_url(home_url(), PHP_URL_HOST);
        $stamp = date('Ymd-His');
        $created = [];

        // 1) DB
        $work = $uploads['basedir'] . '/twb-split-tmp-' . wp_generate_password(8, false);
        wp_mkdir_p($work);
        $db_file = $work . '/db.sql';
        $ok = self::dump_site_database($db_file, $blog_id);
        if (is_wp_error($ok)) { self::rrmdir($work); return $ok; }
        file_put_contents($work.'/manifest.json', wp_json_encode([
            'plugin'=>'twistify-backup','version'=>'1.0.0','generatedAt'=>current_time('mysql'),
            'siteUrl'=>site_url(),'homeUrl'=>home_url(),'blogId'=>$blog_id,'tablePrefix'=>$wpdb->get_blog_prefix($blog_id),
            'include'=>$include,'mode'=>'split'
        ], JSON_PRETTY_PRINT));

        $dbzip = "$baseout/twb-{$host}-blog{$blog_id}-{$stamp}-db.zip";
        $zip = new ZipArchive();
        $zip->open($dbzip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFile($db_file, 'db.sql');
        $zip->addFile($work.'/manifest.json', 'manifest.json');
        $zip->close();
        $created[] = $dbzip;
        self::rrmdir($work);

        // 2) Plugins/Themes/MU
        $map = [
            'plugins'   => WP_PLUGIN_DIR,
            'themes'    => get_theme_root(),
            'muplugins' => WPMU_PLUGIN_DIR,
        ];
        foreach ($map as $key => $dir) {
            if (empty($include[$key]) || !is_dir($dir)) continue;
            $zipPath = "$baseout/twb-{$host}-blog{$blog_id}-{$stamp}-$key.zip";
            $zip = new ZipArchive();
            $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            self::zip_dir($zip, $dir, 'wp-content/'.basename($dir), $exclude_caches);
            $zip->close();
            $created[] = $zipPath;
        }

        // 3) Uploads by year (optionally only last N days)
        if (!empty($include['uploads']) && is_dir($uploads['basedir'])) {
            if ($uploads_days > 0) {
                // One zip only for files newer than N days
                $zipPath = "$baseout/twb-{$host}-blog{$blog_id}-{$stamp}-uploads-last{$uploads_days}d.zip";
                $zip = new ZipArchive();
                $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
                $cut = time() - ($uploads_days * DAY_IN_SECONDS);
                $rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploads['basedir'], FilesystemIterator::SKIP_DOTS));
                foreach ($rii as $file) {
                    if ($file->isDir()) continue;
                    if ($file->getMTime() < $cut) continue;
                    $local = 'wp-content/uploads' . substr($file->getPathname(), strlen($uploads['basedir']));
                    $zip->addFile($file->getPathname(), str_replace('\\','/',$local));
                }
                $zip->close();
                $created[] = $zipPath;
            } else {
                // Split by year
                $years = array_filter(glob($uploads['basedir'].'/*', GLOB_ONLYDIR), 'is_dir');
                foreach ($years as $yearDir) {
                    $year = basename($yearDir);
                    if (!ctype_digit($year) || strlen($year) !== 4) continue;
                    $zipPath = "$baseout/twb-{$host}-blog{$blog_id}-{$stamp}-uploads-$year.zip";
                    $zip = new ZipArchive();
                    $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
                    self::zip_dir($zip, $yearDir, 'wp-content/uploads/'.$year, true);
                    $zip->close();
                    $created[] = $zipPath;
                }
            }
        }

        return ['created' => $created];
    }

    /** Create the ZIP backup */
    private static function create_backup_zip(array $include, bool $exclude_caches, int $blog_id) {
        global $wpdb;

        if (!class_exists('ZipArchive')) {
            return new WP_Error('zip_missing', 'ZipArchive unavailable');
        }

        // Paths
        $abspath  = untrailingslashit(ABSPATH);
        $wpcontent = WP_CONTENT_DIR;
        $dirs = [
            'plugins'   => WP_PLUGIN_DIR,
            'themes'    => get_theme_root(),
            'muplugins' => WPMU_PLUGIN_DIR,
            'uploads'   => wp_get_upload_dir()['basedir'],
        ];

        // Temp workspace
        $work = wp_upload_dir()['basedir'] . '/twistify-backup-tmp-' . wp_generate_password(8, false);
        if (!wp_mkdir_p($work)) return new WP_Error('dir', 'Could not create temp dir');

        // Dump DB (only this site’s tables)
        $db_file = $work . '/db.sql';
        $err = self::dump_site_database($db_file, $blog_id);
        if (is_wp_error($err)) { self::rrmdir($work); return $err; }

        // Manifest
        $manifest = [
            'plugin'      => 'twistify-backup',
            'version'     => '1.0.0',
            'generatedAt' => current_time('mysql'),
            'siteUrl'     => site_url(),
            'homeUrl'     => home_url(),
            'blogId'      => $blog_id,
            'tablePrefix' => $wpdb->get_blog_prefix($blog_id),
            'include'     => $include,
        ];
        file_put_contents($work.'/manifest.json', wp_json_encode($manifest, JSON_PRETTY_PRINT));

        // Build ZIP
        $zip_name = 'twistify-backup-' . parse_url(home_url(), PHP_URL_HOST) . '-blog' . $blog_id . '-' . date('Ymd-His') . '.zip';
        $zip_path = $work . '/' . $zip_name;
        $zip = new ZipArchive();
        if (true !== $zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE)) {
            self::rrmdir($work);
            return new WP_Error('zip_open', 'Could not open zip for writing');
        }

        // Add db + manifest
        $zip->addFile($db_file, 'db.sql');
        $zip->addFile($work.'/manifest.json', 'manifest.json');

        // Add directories
        foreach ($dirs as $key => $dir) {
            if (empty($include[$key])) continue;
            if (!is_dir($dir)) continue;
            self::zip_dir($zip, $dir, 'wp-content/'.basename($dir), $exclude_caches);
        }

        $zip->close();

        // Move zip out of work so we can cleanup
        $final = wp_upload_dir()['basedir'] . '/' . $zip_name;
        if (!@rename($zip_path, $final)) {
            // Fallback copy
            copy($zip_path, $final);
        }

        self::rrmdir($work);
        return ['zip_path' => $final];
    }

    /** Dump only the current site’s tables */
    private static function dump_site_database(string $file, int $blog_id) {
        global $wpdb;

        $prefix = $wpdb->get_blog_prefix($blog_id);
        $tables = $wpdb->get_col($wpdb->prepare(
            "SHOW TABLES LIKE %s",
            $wpdb->esc_like($prefix) . '%'
        ));
        if (!$tables) return new WP_Error('db_tables', 'No tables found for this site');

        $fh = @fopen($file, 'w');
        if (!$fh) return new WP_Error('db_file', 'Could not create db.sql');

        fwrite($fh, "-- Twistify Backup DB dump\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");

        foreach ($tables as $table) {
            $create = $wpdb->get_row("SHOW CREATE TABLE `$table`", ARRAY_N);
            if (!$create) { fclose($fh); return new WP_Error('db_create', "Could not read structure for $table"); }

            fwrite($fh, "\n-- Structure for $table\nDROP TABLE IF EXISTS `$table`;\n" . $create[1] . ";\n");

            $rows = $wpdb->get_results("SELECT * FROM `$table`", ARRAY_A);
            if ($rows) {
                fwrite($fh, "\n-- Data for $table\n");
                foreach ($rows as $row) {
                    $vals = array_map(function($v) {
                        if (is_null($v)) return 'NULL';
                        return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], (string)$v) . "'";
                    }, array_values($row));
                    $cols = array_map(fn($c)=>"`$c`", array_keys($row));
                    fwrite($fh, "INSERT INTO `$table` (".implode(',', $cols).") VALUES (".implode(',', $vals).");\n");
                }
            }
        }

        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);
        return true;
    }

    private static function sql_esc($v) {
        // Escape single quotes and backslashes for SQL literal strings
        return str_replace(["\\", "'"], ["\\\\", "\\'"], $v);
    }

    /** Add directory recursively to zip */
    private static function zip_dir(ZipArchive $zip, string $path, string $inZipPath, bool $excludeCaches) {
        $path = rtrim($path, '/');
        $rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
        foreach ($rii as $file) {
            /** @var SplFileInfo $file */
            if ($file->isDir()) continue;
            $fpath = $file->getPathname();

            // Exclusions
            $rel = ltrim(str_replace(WP_CONTENT_DIR, 'wp-content', $fpath), '/\\');
            if ($excludeCaches) {
                $lower = strtolower($rel);
                if (strpos($lower, 'wp-content/cache') === 0 || str_contains($lower, '/cache/') || str_contains($lower, '/object-cache/')) {
                    continue;
                }
            }

            // Store under the provided base path to keep things tidy
            $local = $inZipPath . substr($fpath, strlen($path));
            $local = str_replace('\\', '/', $local);
            $zip->addFile($fpath, $local);
        }
    }

    /** Restore from ZIP (files + database, multisite-safe) */
    private static function restore_from_zip(string $zip_path, array $do, int $blog_id, array $sr = []) {
        global $wpdb;

        if (!class_exists('ZipArchive')) {
            return new WP_Error('zip_missing', 'ZipArchive unavailable');
        }

        // --- Extract ZIP ---
        $zip = new ZipArchive();
        if (true !== $zip->open($zip_path)) {
            return new WP_Error('zip_open', 'Could not open ZIP');
        }

        $uploads = wp_get_upload_dir();
        $work = trailingslashit($uploads['basedir']) . 'twistify-restore-tmp-' . wp_generate_password(8, false);
        if (!wp_mkdir_p($work)) {
            $zip->close();
            return new WP_Error('dir', 'Could not create temp dir');
        }
        $zip->extractTo($work);
        $zip->close();

        // --- Manifest ---
        $manifest = null;
        if (file_exists("$work/manifest.json")) {
            $manifest = json_decode(file_get_contents("$work/manifest.json"), true);
        }

        // Logging (handle permission/open_basedir safely; no stream handles)
        $logFile = trailingslashit($uploads['basedir']) . 'twistify-restore.log';

        // Ensure log dir exists
        wp_mkdir_p(dirname($logFile));

        // Lightweight logger that never fatals
        $log = function (string $msg) use ($logFile) {
            $line = '['.date('c').'] '.$msg."\n";
            // Try writing to uploads log
            if (@file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX) === false) {
                // Fallback to PHP error_log if uploads not writable
                @error_log('[Twistify Restore] '.$msg);
            }
        };

        $log("=== Begin restore (ZIP: {$zip_path}) ===");

        // --- FILES (auto-detect source subdir) ---
        $targetUploads = self::uploads_basedir_for_blog($blog_id);
        $map = [
            'plugins'   => WP_PLUGIN_DIR,
            'themes'    => get_theme_root(),
            'muplugins' => WPMU_PLUGIN_DIR,
            'uploads'   => $targetUploads,
        ];

        // Source blog id (from backup)
        $srcBlogId = null;
        if (is_array($manifest) && isset($manifest['blogId'])) {
            $srcBlogId = (int) $manifest['blogId'];
        }

        $tryDirs = function (string $key, string $target) use ($work, $srcBlogId, $log) : ?string {
            // Likely on-disk names inside the ZIP extraction
            $candidates = [];

            if ($key === 'uploads') {
                // Most common layouts
                $candidates[] = $work . '/wp-content/uploads'; // single-site backups
                if ($srcBlogId) {
                    $candidates[] = $work . '/wp-content/uploads/sites/' . $srcBlogId; // multisite standard
                    $candidates[] = $work . '/wp-content/' . $srcBlogId;               // earlier basename() packing
                }

                // Last-chance: anything under wp-content that looks like uploads
                // (avoid being too broad; only add if nothing else exists)
                if (!is_dir($candidates[0] ?? '') && $srcBlogId && !is_dir($candidates[1] ?? '') && !is_dir($candidates[2] ?? '')) {
                    $wild = glob($work . '/wp-content/*', GLOB_ONLYDIR) ?: [];
                    foreach ($wild as $dir) {
                        $base = basename($dir);
                        if (ctype_digit($base)) { $candidates[] = $dir; } // wp-content/{number}
                    }
                }
            } else {
                // plugins / themes / mu-plugins
                $name = ($key === 'muplugins') ? 'mu-plugins' : $key; // normalize
                $candidates[] = $work . '/wp-content/' . $name;
            }

            foreach ($candidates as $cand) {
                if (is_dir($cand)) {
                    $log("Found source for {$key}: {$cand}");
                    return $cand;
                }
            }
            return null;
        };

        foreach ($map as $key => $target) {
            if (empty($do[$key])) { $log("Skip {$key}: user unchecked"); continue; }

            $src = $tryDirs($key, $target);
            if (!$src) { $log("Skip {$key}: no source directory found in ZIP"); continue; }

            if (!is_dir($target)) {
                if (!wp_mkdir_p($target)) { $log("Cannot create target dir for {$key}: {$target}"); continue; }
            }

            $log("Copying {$key}: {$src} → {$target}");
            self::rcopy($src, $target);
        }

        // --- DATABASE ---
        if (!empty($do['database'])) {
            $db_file = self::find_file_recursive($work, 'db.sql');
            if (!$db_file || !file_exists($db_file)) {
                self::rrmdir($work);
                return new WP_Error('db', 'db.sql missing in ZIP');
            }

            $srcPrefix = $manifest['tablePrefix'] ?? '';
            $dstPrefix = $wpdb->get_blog_prefix($blog_id);

            // Switch into site context
            $switched = false;
            if (is_multisite() && get_current_blog_id() !== $blog_id) {
                switch_to_blog($blog_id);
                $switched = true;
            }

            $sql = file_get_contents($db_file);
            $queries = self::split_sql($sql);

            $wpdb->query("SET NAMES utf8mb4");
            $wpdb->query("SET FOREIGN_KEY_CHECKS=0");

            foreach ($queries as $q) {
                $q = trim($q);
                if ($q === '' || str_starts_with($q, '--')) continue;

                // prefix mapping
                if ($srcPrefix && $srcPrefix !== $dstPrefix) {
                    $q = preg_replace('/`' . preg_quote($srcPrefix, '/') . '(\w+)`/', '`' . $dstPrefix . '$1`', $q);
                    $q = preg_replace('/\b' . preg_quote($srcPrefix, '/') . '(\w+)\b/', $dstPrefix . '$1', $q);
                }

                $wpdb->query($q);
            }
            $wpdb->query("SET FOREIGN_KEY_CHECKS=1");

            // Search-replace (optional)
            $s = trim($sr['search'] ?? '');
            $r = trim($sr['replace'] ?? '');
            if ($s && $r) {
                // Build common variants (protocol + trailing slash)
                $pairs = [
                    [$s, $r],
                    [rtrim($s,'/'), rtrim($r,'/')],
                ];

                // If user gave full URL, also add the other protocol variant
                if (preg_match('#^https?://#i', $s)) {
                    $s_http = preg_replace('#^https://#i', 'http://', $s);
                    $s_https = preg_replace('#^http://#i', 'https://', $s);
                    $r_http = preg_replace('#^https://#i', 'http://', $r);
                    $r_https = preg_replace('#^http://#i', 'https://', $r);

                    // cover with/without trailing slash
                    foreach ([[$s_http,$r_http], [rtrim($s_http,'/'), rtrim($r_http,'/')], [$s_https,$r_https], [rtrim($s_https,'/'), rtrim($r_https,'/')]] as $p) {
                        if (!in_array($p, $pairs, true)) $pairs[] = $p;
                    }
                }

                // Domain-only fallback (handles JSON or text that stored just the host)
                $host = parse_url($s, PHP_URL_HOST);
                if ($host) {
                    $pairs[] = [$host, rtrim(parse_url($r, PHP_URL_HOST) ?: $r, '/')];
                }

                $log("Running search-replace for ".count($pairs)." variants");
                self::run_multi_search_replace($blog_id, $pairs, !empty($sr['safe']), !empty($sr['deep']), $log);

                global $wpdb;

                $searchHost = parse_url($sr['search'] ?? '', PHP_URL_HOST);
                if (!$searchHost) { $searchHost = (string)($sr['search'] ?? ''); }

                $replaceHost = parse_url($sr['replace'] ?? '', PHP_URL_HOST);
                if (!$replaceHost) { $replaceHost = (string)($sr['replace'] ?? ''); }

                if ($searchHost && $replaceHost) {
                    // wp_site (network domain)
                    $wpdb->query(
                        $wpdb->prepare("UPDATE {$wpdb->base_prefix}site SET domain=%s WHERE domain=%s", $replaceHost, $searchHost)
                    );

                    // wp_blogs (per-site domains)
                    $wpdb->query(
                        $wpdb->prepare("UPDATE {$wpdb->base_prefix}blogs SET domain=%s WHERE domain=%s", $replaceHost, $searchHost)
                    );
                }

            }

            if ($switched) restore_current_blog();
        }

        // --- Repair Media ---
        if (method_exists(__CLASS__, 'repair_media_after_restore')) {
            try { self::repair_media_after_restore($blog_id, $manifest); } catch (\Throwable $e) { $log('repair error: '.$e->getMessage()); }
        }

        // --- Persistently fix corrupted Gutenberg inline styles in post_content ---
        try {
            self::fix_imported_styles_persistently($blog_id, $log);
        } catch (\Throwable $e) {
            $log('style-fix error: '.$e->getMessage());
        }

        // --- Normalize uploads paths across single/multisite after DB import ---
        $srcBlogId = isset($manifest['blogId']) ? (int)$manifest['blogId'] : null;
        $dstBlogId = (is_multisite() ? (int)$blog_id : null);

        $uploads = wp_get_upload_dir(); // target site uploads
        $uploadPairs = self::build_upload_pairs($srcBlogId, $dstBlogId, $uploads);

        if (!empty($uploadPairs)) {
            $log("Normalizing uploads paths (srcBlogId=" . ($srcBlogId ?? 'null') . ", dstBlogId=" . ($dstBlogId ?? 'null') . ")");
            self::run_multi_search_replace($blog_id, $uploadPairs, true, true, $log);
        }

        self::rrmdir($work);

        if (method_exists(__CLASS__, 'repair_flex_basis_after_restore')) {
            try { self::repair_flex_basis_after_restore($blog_id, $log); } 
            catch (\Throwable $e) { $log('flex-basis repair error: '.$e->getMessage()); }
        }

        $log("=== Restore complete ===");


        $mu_dir = WP_CONTENT_DIR . '/mu-plugins';
        if ( ! is_dir($mu_dir) ) { wp_mkdir_p($mu_dir); }

        // Write MU plugin
        $mu_file = $mu_dir . '/twistify-nipio-bridge.php';
        if ( ! file_exists($mu_file) ) {
            $muCode = <<<'PHP'
<?php
/**
 * Twistify nip.io Bridge (MU)
 * Ensures login works on *.nip.io by keeping cookies/URLs sane.
 * Safe to leave in place; it only acts on nip.io hosts.
 */
if ( ! defined('ABSPATH') ) { exit; }

add_action('plugins_loaded', function() {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ( ! preg_match('/\.nip\.io(?::\d+)?$/i', $host) ) { return; }

    // Cookie safety
    if ( ! defined('COOKIE_DOMAIN') ) { define('COOKIE_DOMAIN', false); }
    if (
        (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') ||
        (isset($_SERVER['HTTP_X_FORWARDED_SSL']) && $_SERVER['HTTP_X_FORWARDED_SSL'] === 'on')
    ) {
        $_SERVER['HTTPS'] = 'on';
    }

    add_filter('allowed_redirect_hosts', function($hosts) use ($host){
        $hosts[] = $host; return array_unique($hosts);
    });

    if ( is_admin() ) {
        add_action('admin_notices', function(){
            echo '<div class="notice notice-info"><p>Twistify: nip.io emergency access is active. Once the network domain is correct, you can remove <code>mu-plugins/twistify-nipio-bridge.php</code>.</p></div>';
        });
    }
});
PHP;
            @file_put_contents($mu_file, $muCode);
        }

        // Ensure sunrise flag in wp-config (idempotent; only add if missing)
        $cfg = file_get_contents( ABSPATH . 'wp-config.php' );
        if ( $cfg !== false && strpos($cfg, "define('SUNRISE'") === false ) {
            $cfg = preg_replace('/(<\?php\s+)/', "\\1\ndefine('SUNRISE', true);\n", $cfg, 1);
            @file_put_contents( ABSPATH . 'wp-config.php', $cfg );
        }

        // Write sunrise.php
        $sunrise_file = WP_CONTENT_DIR . '/sunrise.php';
        if ( ! file_exists($sunrise_file) ) {
            $sunriseCode = <<<'PHP'
<?php
// sunrise.php — runs before multisite bootstrap.
// When visiting *.nip.io, treat that host as the network domain so Network Admin is reachable.

if ( ! defined('MULTISITE') || ! MULTISITE ) { return; }
if ( file_exists( WP_CONTENT_DIR . '/twistify-nipio.off' ) ) { return; }

$host = $_SERVER['HTTP_HOST'] ?? '';
if ( ! preg_match('/\.nip\.io(?::\d+)?$/i', $host) ) { return; }

// Cookie sanity + HTTPS detection behind proxy/CDN
if ( ! defined('COOKIE_DOMAIN') ) { define('COOKIE_DOMAIN', false); }
if (
    (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') ||
    (isset($_SERVER['HTTP_X_FORWARDED_SSL']) && $_SERVER['HTTP_X_FORWARDED_SSL'] === 'on')
) {
    $_SERVER['HTTPS'] = 'on';
}

// Override network object early to stop canonical redirects
global $current_site;
if ( isset($current_site) && is_object($current_site) ) {
    $current_site->domain = $host;
    $current_site->path   = '/';
}

add_filter('allowed_redirect_hosts', function($hosts) use ($host){
    $hosts[] = $host; return array_unique($hosts);
});

// Force site/network URLs + options while on nip.io (prevents login loops)
$mkurl = function() use ($host){ return (is_ssl() ? 'https' : 'http') . '://' . $host; };
add_filter('pre_option_home',    fn() => $mkurl());
add_filter('pre_option_siteurl', fn() => $mkurl());
PHP;
            @file_put_contents($sunrise_file, $sunriseCode);
        }
        

        return true;
    }




    /** Utilities */

    private static function split_sql(string $sql): array {
        $lines = preg_split("/\r\n|\n|\r/", $sql);
        $buffer = '';
        $queries = [];
        foreach ($lines as $line) {
            if (str_starts_with(trim($line), '--')) continue;
            $buffer .= $line . "\n";
            if (preg_match('/;\s*$/', $line)) {
                $queries[] = $buffer;
                $buffer = '';
            }
        }
        if (trim($buffer) !== '') $queries[] = $buffer;
        return $queries;
    }

    private static function rcopy($src, $dst) {
        if (is_dir($src)) {
            if (!is_dir($dst)) wp_mkdir_p($dst);
            $objects = scandir($src);
            foreach ($objects as $object) {
                if ($object === '.' || $object === '..') continue;
                $from = $src . '/' . $object;
                $to   = $dst . '/' . $object;
                if (is_dir($from)) {
                    self::rcopy($from, $to);
                } else {
                    @copy($from, $to);
                }
            }
        } else {
            @copy($src, $dst);
        }
    }

    private static function rrmdir($dir) {
        if (!is_dir($dir)) return;
        $objects = scandir($dir);
        foreach ($objects as $object) {
            if ($object === '.' || $object === '..') continue;
            $path = $dir . '/' . $object;
            if (is_dir($path)) self::rrmdir($path);
            else @unlink($path);
        }
        @rmdir($dir);
    }

    private static function check_nonce_and_caps(): bool {
        $ok = isset($_POST[self::NONCE_NAME]) && wp_verify_nonce($_POST[self::NONCE_NAME], self::NONCE_ACTION);
        if (!$ok) return false;

        $ctx = isset($_POST['twb_ctx']) ? sanitize_text_field($_POST['twb_ctx']) : '';
        if ($ctx === 'network') {
            return current_user_can(self::NCAP); // network admin
        }
        return current_user_can(self::CAP) || current_user_can(self::NCAP);
    }


    // search and replace in the database, safely handling serialized data
    /** Top-level SR runner (fixed deep pass) */
    private static function run_safe_search_replace(int $blog_id, string $search, string $replace, bool $safe=true, bool $deep=false): void {
        global $wpdb;

        $prefix = $wpdb->get_blog_prefix($blog_id);

        // --- 1) Serialized-safe in common tables ---
        if ($safe) {
            self::sr_table_serialized("{$prefix}options",  'option_value', 'option_id', $search, $replace);
            self::sr_table_serialized("{$prefix}postmeta", 'meta_value',   'meta_id',   $search, $replace);
            // Global tables (no blog suffix in multisite):
            self::sr_table_serialized($wpdb->usermeta,     'meta_value',   'umeta_id',  $search, $replace);
            if (!empty($wpdb->termmeta)) {
                self::sr_table_serialized($wpdb->termmeta, 'meta_value',   'meta_id',   $search, $replace);
            }
        }

        // --- 2) Deep replace in all text-ish columns (non-serialized) ---
        if (!$deep) return;

        // Escape once for literal SQL
        $search_l  = esc_sql($search);
        $replace_l = esc_sql($replace);

        // All tables in this site
        $tables = $wpdb->get_col(
            $wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($prefix) . '%')
        );

        foreach ($tables as $t) {
            // Skip the 4 serialized tables we handled safely
            if (in_array($t, ["{$prefix}options","{$prefix}postmeta", $wpdb->usermeta, $wpdb->termmeta ?: '___none___'], true)) {
                continue;
            }

            $cols = $wpdb->get_results("SHOW COLUMNS FROM `$t`", ARRAY_A);
            if (!$cols) { continue; }

            // Build SET parts for text-like columns
            $setParts = [];
            foreach ($cols as $c) {
                $type = strtolower($c['Type']);
                if (strpos($type,'text') !== false || strpos($type,'varchar') !== false || strpos($type,'mediumtext') !== false || strpos($type,'longtext') !== false) {
                    $col = $c['Field'];
                    // no placeholders here; we drop the values in literally (already esc_sql'd)
                    $setParts[] = "`$col` = REPLACE(`$col`, '{$search_l}', '{$replace_l}')";
                }
            }
            if (!$setParts) { continue; }

            // Chunk by integer PK if present to avoid long locks
            $pk = self::detect_primary_key($t);
            if ($pk) {
                $maxId = (int)$wpdb->get_var("SELECT MAX(`$pk`) FROM `$t`");
                if ($maxId <= 0) {
                    // Just run once if no rows
                    $sql = "UPDATE `$t` SET " . implode(',', $setParts);
                    $wpdb->query($sql);
                    continue;
                }
                $chunk = 2000;
                for ($start = 0; $start <= $maxId; $start += $chunk) {
                    $end = $start + $chunk - 1;
                    // ints are safe to interpolate
                    $sql = "UPDATE `$t` SET " . implode(',', $setParts) . " WHERE `$pk` BETWEEN {$start} AND {$end}";
                    $wpdb->query($sql);
                }
            } else {
                // No PK: single pass (can be heavy on very large tables)
                $sql = "UPDATE `$t` SET " . implode(',', $setParts);
                $wpdb->query($sql);
            }
        }
    }

    /** Detect a simple integer primary key for chunking */
    private static function detect_primary_key(string $table): ?string {
        global $wpdb;
        $idx = $wpdb->get_results("SHOW INDEX FROM `$table`", ARRAY_A);
        if (!$idx) return null;
        foreach ($idx as $row) {
            if (strcasecmp($row['Key_name'], 'PRIMARY') === 0) {
                return $row['Column_name'] ?? null;
            }
        }
        return null;
    }

    /** Serialized-safe replace on a single table’s value column, chunked */
    private static function sr_table_serialized(string $table, string $valueCol, string $idCol, string $search, string $replace): void {
        global $wpdb;

        // Only rows that might contain the search to reduce work
        $like = '%' . $wpdb->esc_like($search) . '%';

        // Iterate in batches
        $lastId = 0;
        $batch  = 1000;
        while (true) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT `$idCol`, `$valueCol` FROM `$table`
                    WHERE `$idCol` > %d AND `$valueCol` LIKE %s
                    ORDER BY `$idCol` ASC LIMIT %d",
                    $lastId, $like, $batch
                ), ARRAY_A
            );
            if (!$rows) break;

            foreach ($rows as $r) {
                $id  = (int)$r[$idCol];
                $val = $r[$valueCol];

                $new = self::replace_maybe_serialized($val, $search, $replace);
                if ($new !== $val) {
                    $wpdb->update($table, [$valueCol => $new], [$idCol => $id]);
                }
                $lastId = $id;
            }

            // Be nice to the server
            if (function_exists('usleep')) { usleep(10000); } // 10ms
        }
    }

    /** Recursively replace inside serialized or plain strings */
    private static function replace_maybe_serialized($value, string $search, string $replace) {
        // Attempt to unserialize; if fails, treat as string
        $maybe = @maybe_unserialize($value);
        if ($maybe === $value) {
            // Not serialized (or unserialize failed): simple string replace
            if (is_string($value)) {
                return str_replace($search, $replace, $value);
            }
            return $value;
        }

        $replaced = self::recursive_str_replace($maybe, $search, $replace);
        return maybe_serialize($replaced);
    }

    private static function recursive_str_replace($data, string $search, string $replace) {
        if (is_string($data)) {
            return str_replace($search, $replace, $data);
        }
        if (is_array($data)) {
            foreach ($data as $k => $v) {
                $nk = is_string($k) ? str_replace($search, $replace, $k) : $k;
                $data[$nk] = self::recursive_str_replace($v, $search, $replace);
                if ($nk !== $k) unset($data[$k]);
            }
            return $data;
        }
        if (is_object($data)) {
            foreach ($data as $k => $v) {
                $nk = is_string($k) ? str_replace($search, $replace, $k) : $k;
                $data->$nk = self::recursive_str_replace($v, $search, $replace);
                if ($nk !== $k) unset($data->$k);
            }
            return $data;
        }
        return $data;
    }



    //end search and replace


    private static function boost_runtime_limits(): void {
        // These work at runtime
        @ini_set('memory_limit', '4024M');
        @ini_set('max_execution_time', '900');
        @ini_set('max_input_time', '900');
        if (function_exists('set_time_limit')) { @set_time_limit(900); }
        // Nice-to-have
        if (function_exists('ignore_user_abort')) { @ignore_user_abort(true); }
    }

    public static function handle_boost_limits() {
        if (!self::check_nonce_and_caps()) wp_die('Not allowed');

        $target_upload = '1024M';
        $target_post   = '1024M';

        $messages = [];

        // Try .user.ini first (PHP-FPM/CGI)
        $userIniFile = ini_get('user_ini.filename'); // usually ".user.ini"
        if ($userIniFile) {
            $path = trailingslashit(ABSPATH) . $userIniFile;
            $content  = "; Added by Twistify Backup\n";
            $content .= "upload_max_filesize = {$target_upload}\n";
            $content .= "post_max_size = {$target_post}\n";
            $content .= "max_execution_time = 900\n";
            $content .= "max_input_time = 900\n";
            if (@file_put_contents($path, $content) !== false) {
                $messages[] = "Wrote {$userIniFile} in site root. Changes may take a few minutes to apply.";
            } else {
                $messages[] = "Could not write {$userIniFile} in site root.";
            }
        } else {
            $messages[] = "This PHP build doesn’t use per-dir user_ini files.";
        }

        // Try .htaccess for mod_php (be careful—some hosts disallow php_value)
        $htaccess = trailingslashit(ABSPATH) . '.htaccess';
        if (file_exists($htaccess) && is_writable($htaccess)) {
            $rules  = "\n# BEGIN Twistify Backup\n";
            $rules .= "<IfModule mod_php7.c>\n";
            $rules .= "  php_value upload_max_filesize {$target_upload}\n";
            $rules .= "  php_value post_max_size {$target_post}\n";
            $rules .= "  php_value max_execution_time 900\n";
            $rules .= "  php_value max_input_time 900\n";
            $rules .= "</IfModule>\n";
            $rules .= "<IfModule mod_php8.c>\n";
            $rules .= "  php_value upload_max_filesize {$target_upload}\n";
            $rules .= "  php_value post_max_size {$target_post}\n";
            $rules .= "  php_value max_execution_time 900\n";
            $rules .= "  php_value max_input_time 900\n";
            $rules .= "</IfModule>\n";
            $rules .= "# END Twistify Backup\n";
            if (@file_put_contents($htaccess, $rules, FILE_APPEND) !== false) {
                $messages[] = "Appended mod_php directives to .htaccess.";
            } else {
                $messages[] = "Could not append to .htaccess.";
            }
        } else {
            $messages[] = ".htaccess not writable or not present.";
        }

        // Show current vs target (won’t reflect .user.ini until next request)
        $curr = [
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size'       => ini_get('post_max_size'),
            'max_execution_time'  => ini_get('max_execution_time'),
            'max_input_time'      => ini_get('max_input_time'),
            'memory_limit'        => ini_get('memory_limit'),
        ];
        set_transient('twb_boost_result_' . get_current_user_id(), [
            'messages' => $messages,
            'current'  => $curr,
            'target'   => ['upload_max_filesize'=>$target_upload,'post_max_size'=>$target_post,'max_execution_time'=>900,'max_input_time'=>900],
        ], 5 * MINUTE_IN_SECONDS);

        wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page='.self::SLUG));
        exit;
    }

    private static function find_file_recursive(string $root, string $needle): ?string {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
        );
        $needle = strtolower($needle);
        foreach ($it as $file) {
            if ($file->isFile() && strtolower($file->getFilename()) === $needle) {
                return $file->getPathname();
            }
        }
        return null;
    }

    /** After-restore media repair: paths + metadata */
    private static function repair_media_after_restore(int $blog_id, ?array $manifest): void {
        if (is_multisite() && get_current_blog_id() !== $blog_id) {
            switch_to_blog($blog_id);
            $switched = true;
        } else {
            $switched = false;
        }

        // 1) Ensure WP uses default upload path/URL (avoid stale hard-coded values)
        self::normalize_upload_options();

        // 2) Build path rewrite rules based on manifest's source blog/site
        $srcBlogId = isset($manifest['blogId']) ? intval($manifest['blogId']) : null;
        $rules = self::media_path_rewrite_rules($srcBlogId, $blog_id);

        // 3) Rewrite _wp_attached_file meta to the correct relative path under current uploads
        self::rewrite_attachment_filemeta($rules);

        // 4) Regenerate attachment metadata where thumbnails are missing or broken
        self::regen_missing_attachment_meta();

        if (!empty($switched)) restore_current_blog();
    }

    /** Reset upload_path & upload_url_path so WP derives them from the current site */
    private static function normalize_upload_options(): void {
        // Empty values = use default wp-content/uploads (and multisite sites/{blog_id})
        update_option('upload_path', '');
        delete_option('upload_url_path');
    }

    /** Build path rewrite rules for attachment meta (handles single<->multisite, blogId changes) */
    private static function media_path_rewrite_rules(?int $srcBlogId, int $dstBlogId): array {
        $uploads = wp_get_upload_dir(); // current site uploads (dst)
        $dstBaseRel = ltrim(str_replace(ABSPATH, '', trailingslashit($uploads['basedir'])), '/');
        // Typical relative bases:
        // - Single site: wp-content/uploads/
        // - Multisite:   wp-content/uploads/sites/{blog_id}/

        $rules = [];

        // Old multisite paths → new multisite paths
        if ($srcBlogId !== null && $srcBlogId !== $dstBlogId) {
            // New-style multisite
            $rules[] = [
                'from' => 'wp-content/uploads/sites/' . $srcBlogId . '/',
                'to'   => 'wp-content/uploads/sites/' . $dstBlogId . '/',
            ];
            // Legacy multisite (very old): blogs.dir/{id}/files → uploads/sites/{id}
            $rules[] = [
                'from' => 'wp-content/blogs.dir/' . $srcBlogId . '/files/',
                'to'   => 'wp-content/uploads/sites/' . $dstBlogId . '/',
            ];
        }

        // If moving from single-site → multisite (or vice versa), normalize to current base
        // Map any absolute or mismatched bases to current relative base.
        // Common patterns to collapse into the current base:
        $commonFroms = [
            'wp-content/uploads/',
            'content/uploads/',               // some custom setups
            'uploads/',                       // rare, but seen
        ];
        foreach ($commonFroms as $from) {
            if ($dstBlogId > 1) {
                // For current multisite, prefer sites/{dstBlogId}
                $rules[] = ['from' => $from, 'to' => 'wp-content/uploads/sites/'.$dstBlogId.'/'];
            } else {
                // Current single site
                $rules[] = ['from' => $from, 'to' => 'wp-content/uploads/'];
            }
        }

        // Also fix absolute paths that might have been saved (rare)
        // Replace absolute ABSPATH of old servers with current relative uploads base.
        // We can’t know old ABSPATH; we’ll normalize any leading slash to relative if it points into wp-content/uploads
        // (Handled later in rewrite function.)

        return $rules;
    }

    /** Rewrite _wp_attached_file values based on rules; keep them relative to uploads */
    private static function rewrite_attachment_filemeta(array $rules): void {
        global $wpdb;
        $prefix = $wpdb->get_blog_prefix();

        // Get attachment ids + current meta
        $ids = $wpdb->get_col("SELECT ID FROM `{$prefix}posts` WHERE post_type='attachment'");
        if (!$ids) return;

        foreach ($ids as $attId) {
            $file = get_post_meta($attId, '_wp_attached_file', true);
            if (!$file || !is_string($file)) continue;

            $orig = $file;

            // Normalize backslashes and leading slashes
            $file = ltrim(str_replace('\\', '/', $file), '/');

            // If the meta accidentally contains full URLs, strip to path part
            if (preg_match('#https?://[^/]+/(.*)$#i', $file, $m)) {
                $file = $m[1];
            }

            // Apply from→to rules
            foreach ($rules as $r) {
                $from = $r['from'];
                $to   = $r['to'];
                if (stripos($file, $from) === 0) {
                    $file = $to . substr($file, strlen($from));
                }
            }

            // As a final safety, ensure it’s relative to current uploads base
            // i.e., strip any leading "wp-content/uploads/" prefix if WP expects just "yyyy/mm/filename.jpg"
            $uploads = wp_get_upload_dir();
            $uploadsRel = 'wp-content/uploads/';
            $uploadsRelSites = 'wp-content/uploads/sites/';
            if (stripos($file, $uploadsRelSites) === 0) {
                // Leave "sites/{id}/yyyy/mm/file.jpg" as-is (WP supports this)
                // but we should remove the leading "wp-content/uploads/" for the meta to be relative to basedir?
                // In WP, _wp_attached_file is relative to uploads basedir, not including 'wp-content/uploads'
                // So convert to relative-from-basedir form:
                $want = substr($file, strlen('wp-content/uploads/')); // "sites/{id}/yyyy/mm/file.jpg"
                $file = ltrim($want, '/');
            } elseif (stripos($file, $uploadsRel) === 0) {
                $file = ltrim(substr($file, strlen($uploadsRel)), '/'); // "yyyy/mm/file.jpg"
            }

            if ($file !== $orig) {
                update_post_meta($attId, '_wp_attached_file', $file);
            }
        }
    }

    /** Regenerate metadata for attachments that lack thumbnails or where files don’t exist */
    private static function regen_missing_attachment_meta(): void {
        // Load image functions
        if (!function_exists('wp_generate_attachment_metadata')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }

        $q = new WP_Query([
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => 500,
            'fields'         => 'ids',
            'paged'          => 1,
        ]);

        $uploads = wp_get_upload_dir();

        while ($q->have_posts()) {
            $ids = $q->posts;
            foreach ($ids as $attId) {
                $relative = get_post_meta($attId, '_wp_attached_file', true);
                if (!$relative) continue;

                $abs = trailingslashit($uploads['basedir']) . ltrim($relative, '/');
                // If the original file doesn’t exist, skip (user might restore later)
                if (!file_exists($abs)) continue;

                $meta = wp_get_attachment_metadata($attId);
                $needs = false;

                if (empty($meta) || empty($meta['sizes']) || !is_array($meta['sizes'])) {
                    $needs = true;
                } else {
                    // Check one derived size exists physically; if not, trigger regen
                    foreach ($meta['sizes'] as $s) {
                        if (!empty($s['file'])) {
                            $thumb = dirname($abs) . '/' . $s['file'];
                            if (!file_exists($thumb)) {
                                $needs = true;
                                break;
                            }
                        }
                    }
                }

                if ($needs) {
                    $newMeta = wp_generate_attachment_metadata($attId, $abs);
                    if (!empty($newMeta)) {
                        wp_update_attachment_metadata($attId, $newMeta);
                    }
                }
            }

            // Next page
            $page = $q->get('paged') + 1;
            $q = new WP_Query([
                'post_type'      => 'attachment',
                'post_status'    => 'inherit',
                'posts_per_page' => 500,
                'fields'         => 'ids',
                'paged'          => $page,
            ]);
            if (!$q->have_posts()) break;
        }
    }

    /** Get uploads basedir for a specific blog (handles multisite switch safely) */
    private static function uploads_basedir_for_blog(int $blog_id): string {
        if (!is_multisite()) {
            $u = wp_get_upload_dir();
            return $u['basedir'];
        }
        $cur = get_current_blog_id();
        $switched = false;
        if ($cur !== $blog_id) { switch_to_blog($blog_id); $switched = true; }
        $u = wp_get_upload_dir();
        if ($switched) restore_current_blog();
        return $u['basedir'];
    }

    /** Build path/URL replacement pairs for uploads normalization across single/multisite */
    private static function build_upload_pairs(?int $srcBlogId, ?int $dstBlogId, array $uploads): array {
        // $uploads is wp_get_upload_dir() of the TARGET site
        $baseUrl = rtrim($uploads['baseurl'] ?? '', '/');   // e.g. http://site/wp-content/uploads
        $baseRaw = '/wp-content/uploads';

        // Utility to produce pairs for both http/https + with/without trailing slash
        $variants = function(string $from, string $to): array {
            $pairs = [];
            $from_ns = rtrim($from, '/').'/';
            $to_ns   = rtrim($to, '/').'/';

            // Raw path pair
            if (str_starts_with($from, '/')) {
                $pairs[] = [$from_ns, $to_ns];
                $pairs[] = [rtrim($from,'/'), rtrim($to,'/')];
                return $pairs;
            }

            // URL variants
            $pairs[] = [$from_ns, $to_ns];
            $pairs[] = [rtrim($from,'/'), rtrim($to,'/')];
            // http/https flips
            if (preg_match('#^https?://#i', $from_ns)) {
                $from_http = preg_replace('#^https://#i', 'http://', $from_ns);
                $to_http   = preg_replace('#^https://#i', 'http://', $to_ns);
                $pairs[] = [$from_http, $to_http];
                $pairs[] = [rtrim($from_http,'/'), rtrim($to_http,'/')];

                $from_https = preg_replace('#^http://#i', 'https://', $from_ns);
                $to_https   = preg_replace('#^http://#i', 'https://', $to_ns);
                $pairs[] = [$from_https, $to_https];
                $pairs[] = [rtrim($from_https,'/'), rtrim($to_https,'/')];
            }
            return $pairs;
        };

        $pairs = [];

        // Legacy multisite on very old WP: blogs.dir/{id}/files → uploads[/sites/{dst}/]
        $legacy_from = "/wp-content/blogs.dir/%d/files"; // raw path only

        // CASE A: multi → single (or to main blog 1 treated as single layout)
        if (!empty($srcBlogId) && (empty($dstBlogId) || (int)$dstBlogId === 1)) {
            // Absolute URL pairs
            $pairs = array_merge($pairs, $variants("{$baseUrl}/sites/{$srcBlogId}", $baseUrl));
            // Raw path pairs
            $pairs = array_merge($pairs, $variants("{$baseRaw}/sites/{$srcBlogId}", $baseRaw));
            // Legacy raw path
            $pairs[] = [sprintf($legacy_from, (int)$srcBlogId).'/', "{$baseRaw}/"];
            $pairs[] = [sprintf($legacy_from, (int)$srcBlogId), rtrim("{$baseRaw}", '/')];
        }
        // CASE B: single → multi
        elseif ((empty($srcBlogId) || (int)$srcBlogId === 1) && !empty($dstBlogId) && (int)$dstBlogId > 1) {
            $pairs = array_merge($pairs, $variants($baseUrl, "{$baseUrl}/sites/{$dstBlogId}"));
            $pairs = array_merge($pairs, $variants($baseRaw, "{$baseRaw}/sites/{$dstBlogId}"));
            // No legacy source in single site by default, so no blogs.dir here.
        }
        // CASE C: multi → multi (different blog IDs)
        elseif (!empty($srcBlogId) && !empty($dstBlogId) && (int)$srcBlogId !== (int)$dstBlogId) {
            $pairs = array_merge($pairs, $variants("{$baseUrl}/sites/{$srcBlogId}", "{$baseUrl}/sites/{$dstBlogId}"));
            $pairs = array_merge($pairs, $variants("{$baseRaw}/sites/{$srcBlogId}", "{$baseRaw}/sites/{$dstBlogId}"));
            // Legacy
            $pairs[] = [sprintf($legacy_from, (int)$srcBlogId).'/', "{$baseRaw}/sites/{$dstBlogId}/"];
            $pairs[] = [sprintf($legacy_from, (int)$srcBlogId), rtrim("{$baseRaw}/sites/{$dstBlogId}", '/')];
        }
        // CASE D: single → single (no-op). We still normalize odd leftovers to current base just in case.
        else {
            // Nothing required, but can normalize stray absolute to baseUrl and raw to baseRaw if you like.
        }

        return $pairs;
    }

    /** Run many S&R pairs using your safe + deep passes (re-usable helper) */
    private static function run_multi_search_replace(int $blog_id, array $pairs, bool $safe, bool $deep, ?callable $log = null): void {
        foreach ($pairs as [$from, $to]) {
            if ($log) { $log("SR pair: {$from} → {$to}"); }
            self::run_safe_search_replace($blog_id, $from, $to, $safe, $deep);
        }
    }

    /** 
     * Auto-repair malformed Gutenberg inline CSS (e.g. flex-basis:60{hash} → flex-basis:60%)
     */
    private static function repair_flex_basis_after_restore(int $blog_id, ?callable $log = null): void {
        global $wpdb;

        $prefix = $wpdb->get_blog_prefix($blog_id);
        $table  = "{$prefix}posts";

        // Regex pattern for flex-basis:NN{hash}
        $regex = 'flex-basis:([0-9]{1,3})\{[a-f0-9]{8,64}\}';
        $sql   = "
            UPDATE `$table`
            SET post_content = REGEXP_REPLACE(
                post_content,
                'flex-basis:([0-9]{1,3})\\{[a-f0-9]{8,64}\\}',
                CONCAT('flex-basis:', '\\1', '%')
            )
            WHERE post_content REGEXP 'flex-basis:[0-9]{1,3}\\{[a-f0-9]{8,64}\\}';
        ";

        $rows = $wpdb->query($sql);
        if ($log) $log("Repaired flex-basis hashes → flex-basis:%  (rows affected: {$rows})");
    }
    
    /** Apply the three content transforms used in filters */
    private static function twb_transform_content_html(string $content): string {
        // 1) Fix corrupted flex-basis with curly-hash
        //    e.g. flex-basis:60{deadbeef...}  -> flex-basis:60%
        // - Allow 1-3 digits + optional decimals before the "{"
        $content = preg_replace(
            '/flex-basis:\s*([0-9]{1,3}(?:\.[0-9]+)?)\s*\{[a-f0-9]{8,64}\}/i',
            'flex-basis:$1%',
            $content
        );

        // 2) Fix hero/2-col where both columns ended up as 1%
        //    Change first 1% to 60%, second to 40% (inside the same wp-block-columns group)
        $content = preg_replace_callback(
            '#(<div[^>]+class="[^"]*\bwp-block-columns\b[^"]*"[^>]*>)(.*?)(</div>)#is',
            function ($m) {
                $open  = $m[1]; $inner = $m[2]; $close = $m[3];

                $replacements = 0;
                $inner = preg_replace_callback(
                    '/style="([^"]*?)flex-basis:\s*1%\s*([^"]*?)"/i',
                    function ($mm) use (&$replacements) {
                        $replacements++;
                        $val = ($replacements === 1) ? '60%' : (($replacements === 2) ? '40%' : '1%');
                        if ($val === '1%') return $mm[0];
                        return 'style="'.$mm[1].'flex-basis:'.$val.$mm[2].'"';
                    },
                    $inner,
                    2 // only touch the first two 1% in this columns group
                );

                return $open.$inner.$close;
            },
            $content
        );

        // 3) Fix icon column in px + sibling stuck at 1% → calc(100% - {px})
        $content = preg_replace_callback(
            '#(<div[^>]+class="[^"]*\bwp-block-columns\b[^"]*"[^>]*>)(.*?)(</div>)#is',
            function ($m) {
                $open  = $m[1]; $inner = $m[2]; $close = $m[3];

                if (preg_match('/flex-basis:\s*(\d{2,4})\s*px/i', $inner, $pxMatch)) {
                    $px = (int)$pxMatch[1];
                    if ($px > 20 && $px < 300) {
                        $left = 2; // commonly there is a pair (icon + text)
                        $inner = preg_replace_callback(
                            '/style="([^"]*?)flex-basis:\s*1%\s*([^"]*?)"/i',
                            function ($mm) use (&$left, $px) {
                                if ($left <= 0) return $mm[0];
                                $left--;
                                $val = 'calc(100% - '.$px.'px)';
                                return 'style="'.$mm[1].'flex-basis:'.$val.$mm[2].'"';
                            },
                            $inner,
                            2
                        );
                    }
                }

                return $open.$inner.$close;
            },
            $content
        );

        return $content;
    }

    /** Permanently fix imported block styles inside post_content */
    private static function fix_imported_styles_persistently(int $blog_id, callable $log): void {
        global $wpdb;

        $prefix = $wpdb->get_blog_prefix($blog_id);

        // Narrow scan: only posts/pages/blocks likely to contain Gutenberg layouts
        $ids = $wpdb->get_col("
            SELECT ID
            FROM `{$prefix}posts`
            WHERE post_status IN ('publish','pending','draft','future','private')
            AND post_type IN ('post','page','wp_block')
            AND (
                    post_content LIKE '%flex-basis:%{%'     /* corrupted hash pattern */
                OR post_content LIKE '%flex-basis:1%%'     /* twin 1% / stuck 1% */
                OR post_content REGEXP 'flex-basis:[[:space:]]*[0-9]{2,4}[[:space:]]*px'
            )
            LIMIT 20000
        ");

        if (!$ids) { $log('No posts matched for persistent style fixes.'); return; }

        $log('Scanning '.count($ids).' posts for style repair.');

        foreach ($ids as $pid) {
            $post = get_post($pid);
            if (!$post) { continue; }

            $before = $post->post_content;
            $after  = self::twb_transform_content_html($before);

            if ($after !== $before) {
                // Backup original once
                if (!get_post_meta($pid, '_twb_content_before_fix', true)) {
                    update_post_meta($pid, '_twb_content_before_fix', $before);
                }

                // Update content (use $wpdb to avoid hooks that might re-break)
                $wpdb->update(
                    "{$prefix}posts",
                    [
                        'post_content'    => $after,
                        'post_modified'   => current_time('mysql'),
                        'post_modified_gmt' => current_time('mysql', 1),
                    ],
                    ['ID' => $pid],
                    ['%s','%s','%s'],
                    ['%d']
                );
            }
        }

        // Clear caches so front-end sees the new content
        if (function_exists('wp_cache_flush')) { wp_cache_flush(); }
        if (function_exists('clean_post_cache')) {
            foreach ($ids as $pid) { clean_post_cache((int)$pid); }
        }
        $log('Persistent style repair done for matched posts.');
    }






}


Twistify_Backup::init();
