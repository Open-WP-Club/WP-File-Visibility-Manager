<?php
/**
 * Plugin Name: File Visibility Manager
 * Tested up to: 7.1.4
 * Description: Manage visibility of files through WordPress admin panel
 * Version: 1.1.0
 * Author: OpenWPClub.com
 * License: GPL-2.0-or-later
 * Plugin URI: https://github.com/Open-WP-Club/WP-File-Visibility-Manager
 * Author URI: https://openwpclub.com/
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.8
 * Requires PHP: 8.2
 * Text Domain: wp-file-visibility-manager
 */

// Prevent direct file access
defined('ABSPATH') || exit;

class FileVisibilityManager {
    /** Marker of the rules this plugin writes to the uploads .htaccess. */
    const HTACCESS_MARKER = 'File Visibility Manager';

    private $options;

    public function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_notices', array($this, 'server_notice'));
        add_action('init', array($this, 'protect_files'), 1);
        add_action('update_option_fvm_settings', array($this, 'settings_saved'), 10, 2);
        add_action('add_option_fvm_settings', array($this, 'settings_saved'), 10, 2);
        $this->options = get_option('fvm_settings');
    }

    public function add_admin_menu() {
        add_menu_page(
            'File Visibility Manager',
            'File Visibility',
            'manage_options',
            'file-visibility-manager',
            array($this, 'admin_page'),
            'dashicons-hidden'
        );
    }

    public function register_settings() {
        register_setting('fvm_settings_group', 'fvm_settings', array(
            'sanitize_callback' => array($this, 'sanitize_settings'),
        ));

        add_settings_section(
            'fvm_general_section',
            'General Settings',
            null,
            'file-visibility-manager'
        );

        register_setting(
            'fvm_settings_group',
            'fvm_keep_data',
            array(
                'type'              => 'string',
                'default'           => 'no',
                'sanitize_callback' => static fn( $value ) => 'yes' === $value ? 'yes' : 'no',
            )
        );
        add_settings_field(
            'fvm_keep_data',
            __( 'Uninstall', 'wp-file-visibility-manager' ),
            static function () {
                printf(
                    '<label><input type="checkbox" name="fvm_keep_data" value="yes" %1$s /> %2$s</label><p class="description">%3$s</p>',
                    checked( 'yes', get_option( 'fvm_keep_data' ), false ),
                    esc_html__( 'Keep data when the plugin is deleted', 'wp-file-visibility-manager' ),
                    esc_html__( 'When unticked, deleting the plugin from the Plugins screen also removes its settings and data.', 'wp-file-visibility-manager' )
                );
            },
            'file-visibility-manager',
            'fvm_general_section'
        );

        add_settings_field(
            'protected_extensions',
            'Protected File Extensions',
            array($this, 'protected_extensions_callback'),
            'file-visibility-manager',
            'fvm_general_section'
        );

        add_settings_field(
            'excluded_files',
            'Excluded Files',
            array($this, 'excluded_files_callback'),
            'file-visibility-manager',
            'fvm_general_section'
        );

        add_settings_field(
            'redirect_url',
            'Redirect URL',
            array($this, 'redirect_url_callback'),
            'file-visibility-manager',
            'fvm_general_section'
        );
    }

    /**
     * Keep only extensions made of letters and digits: they go into a regular
     * expression and into the server's rewrite rules.
     */
    public function sanitize_settings($input) {
        $input = is_array($input) ? $input : array();
        return array(
            'protected_extensions' => implode(',', self::parse_extensions($input['protected_extensions'] ?? '')),
            'excluded_files' => sanitize_textarea_field($input['excluded_files'] ?? ''),
            'redirect_url' => esc_url_raw($input['redirect_url'] ?? '') ?: home_url(),
        );
    }

    /**
     * @param string $value Comma-separated extensions
     * @return string[] Lowercase extensions, letters and digits only
     */
    private static function parse_extensions($value) {
        $extensions = array();
        foreach (explode(',', (string) $value) as $ext) {
            $ext = strtolower(trim($ext, " \t\n\r\0\x0B."));
            if ($ext !== '' && preg_match('/^[a-z0-9]+$/', $ext)) {
                $extensions[] = $ext;
            }
        }
        return array_values(array_unique($extensions));
    }

    public function admin_page() {
        if (!current_user_can('manage_options')) {
            return;
        }
        ?>
        <div class="wrap">
            <h1><?php echo esc_html(get_admin_page_title()); ?></h1>
            <form action="options.php" method="post">
                <?php
                settings_fields('fvm_settings_group');
                do_settings_sections('file-visibility-manager');
                submit_button('Save Settings');
                ?>
            </form>
        </div>
        <?php
    }

    public function protected_extensions_callback() {
        $value = isset($this->options['protected_extensions']) ? $this->options['protected_extensions'] : 'pdf';
        ?>
        <input type="text" name="fvm_settings[protected_extensions]" value="<?php echo esc_attr($value); ?>" class="regular-text">
        <p class="description">Comma-separated list of file extensions to protect (e.g., pdf,doc,docx)</p>
        <?php
    }

    public function excluded_files_callback() {
        $value = isset($this->options['excluded_files']) ? $this->options['excluded_files'] : '';
        ?>
        <textarea name="fvm_settings[excluded_files]" rows="5" cols="50" class="large-text"><?php echo esc_textarea($value); ?></textarea>
        <p class="description">Enter one filename per line to exclude from protection</p>
        <?php
    }

    public function redirect_url_callback() {
        $value = isset($this->options['redirect_url']) ? $this->options['redirect_url'] : home_url();
        ?>
        <input type="url" name="fvm_settings[redirect_url]" value="<?php echo esc_url($value); ?>" class="regular-text">
        <p class="description">URL to redirect unauthorized users (defaults to homepage)</p>
        <?php
    }

    /**
     * Files in the uploads folder are served by the web server without
     * loading WordPress, so they are protected only when the server sends
     * requests for them to WordPress: the rules written to uploads/.htaccess
     * on Apache, or the rule shown on the settings page for nginx.
     */
    public function protect_files() {
        if (is_admin() || empty($this->options['protected_extensions'])) {
            return;
        }
        $extensions = self::parse_extensions($this->options['protected_extensions']);
        if (!$extensions) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public file request; nothing is changed.
        if (isset($_GET['fvm_file'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public file request; nothing is changed.
            $this->serve_upload(sanitize_text_field(wp_unslash($_GET['fvm_file'])), $extensions);
            return;
        }

        // Requests that reach WordPress for other reasons (a missing file, a
        // server that routes everything through index.php).
        $path = (string) wp_parse_url(isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '', PHP_URL_PATH);
        if ($this->is_protected_name(rawurldecode(basename($path)), $extensions) && !is_user_logged_in()) {
            $this->deny();
        }
    }

    private function is_protected_name($filename, array $extensions) {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return $ext !== '' && in_array($ext, $extensions, true) && !in_array($filename, $this->excluded_files(), true);
    }

    private function excluded_files() {
        return array_filter(array_map('trim', explode("\n", isset($this->options['excluded_files']) ? $this->options['excluded_files'] : '')));
    }

    /**
     * Serve a file the uploads .htaccess sent here, to logged-in users or,
     * for an excluded file, to anyone.
     *
     * @param string $relative Path below the uploads folder
     * @param string[] $extensions Protected extensions
     */
    private function serve_upload($relative, array $extensions) {
        $uploads = wp_get_upload_dir();
        $base = realpath($uploads['basedir']);
        $file = $base ? realpath($base . '/' . ltrim($relative, '/')) : false;
        // Only regular files inside the uploads folder, with a protected
        // extension: the parameter must not open any other file.
        $ext = $file ? strtolower(pathinfo($file, PATHINFO_EXTENSION)) : '';
        if (!$file || strpos($file, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($file) || !in_array($ext, $extensions, true)) {
            status_header(404);
            nocache_headers();
            exit;
        }
        if ($this->is_protected_name(basename($file), $extensions) && !is_user_logged_in()) {
            $this->deny();
        }

        $type = wp_check_filetype($file);
        nocache_headers();
        header('Content-Type: ' . ($type['type'] ?: 'application/octet-stream'));
        header('Content-Length: ' . filesize($file));
        header('X-Content-Type-Options: nosniff');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams the file without loading it into memory.
        readfile($file);
        exit;
    }

    private function deny() {
        // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The redirect URL is set by an administrator and may be on another site.
        wp_redirect(!empty($this->options['redirect_url']) ? $this->options['redirect_url'] : home_url());
        exit;
    }

    public function settings_saved($old = null, $new = null) {
        $this->options = get_option('fvm_settings');
        self::write_htaccess($this->options);
    }

    /**
     * Write (or, with no extensions, remove) the rules that send requests
     * for existing protected files in the uploads folder to WordPress.
     *
     * @param array|false $options Plugin settings
     * @return bool Whether the rules are in place
     */
    public static function write_htaccess($options) {
        $uploads = wp_get_upload_dir();
        $htaccess = trailingslashit($uploads['basedir']) . '.htaccess';
        $extensions = self::parse_extensions(is_array($options) ? ($options['protected_extensions'] ?? '') : '');
        $lines = array();
        if ($extensions) {
            $index = (string) wp_parse_url(home_url('/index.php'), PHP_URL_PATH);
            $lines = array(
                '<IfModule mod_rewrite.c>',
                'RewriteEngine On',
                'RewriteCond %{REQUEST_FILENAME} -f',
                'RewriteRule ^(.+\.(?:' . implode('|', $extensions) . '))$ ' . $index . '?fvm_file=$1 [QSA,L,NC,B]',
                '</IfModule>',
            );
        }
        if (!function_exists('insert_with_markers')) {
            require_once ABSPATH . 'wp-admin/includes/misc.php';
        }
        if (!$lines && !file_exists($htaccess)) {
            return true;
        }
        return insert_with_markers($htaccess, self::HTACCESS_MARKER, $lines);
    }

    private static function uses_apache() {
        global $is_apache;
        return !empty($is_apache);
    }

    /**
     * On the plugin's page, explain what the server needs when the rules
     * could not be written or the server does not read .htaccess files.
     */
    public function server_notice() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->id !== 'toplevel_page_file-visibility-manager' || empty($this->options['protected_extensions'])) {
            return;
        }
        $extensions = self::parse_extensions($this->options['protected_extensions']);
        if (!$extensions) {
            return;
        }
        $uploads = wp_get_upload_dir();
        $htaccess = trailingslashit($uploads['basedir']) . '.htaccess';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
        $written = file_exists($htaccess) && strpos((string) file_get_contents($htaccess), '# BEGIN ' . self::HTACCESS_MARKER) !== false;
        if (self::uses_apache() && $written) {
            return;
        }
        $path = (string) wp_parse_url($uploads['baseurl'], PHP_URL_PATH);
        $index = (string) wp_parse_url(home_url('/index.php'), PHP_URL_PATH);
        $rule = 'location ~* ^' . $path . '/(.+\.(?:' . implode('|', $extensions) . '))$ { rewrite ^' . $path . '/(.+)$ ' . $index . '?fvm_file=$1 last; }';
        ?>
        <div class="notice notice-warning">
            <p><strong>Files are not protected yet.</strong>
            <?php if (self::uses_apache()) : ?>
                The rules could not be written to <code><?php echo esc_html($htaccess); ?></code>. Make the file writable and save the settings again.
            <?php else : ?>
                This server does not read .htaccess files, so it serves uploaded files without asking WordPress. Add this rule to the site's nginx configuration and reload nginx:
            <?php endif; ?>
            </p>
            <?php if (!self::uses_apache()) : ?>
                <p><code><?php echo esc_html($rule); ?></code></p>
            <?php endif; ?>
        </div>
        <?php
    }
}

// Initialize the plugin
$file_visibility_manager = new FileVisibilityManager();

// Activation hook
register_activation_hook(__FILE__, function() {
    $default_options = array(
        'protected_extensions' => 'pdf',
        'excluded_files' => '',
        'redirect_url' => home_url()
    );
    add_option('fvm_settings', $default_options);
    FileVisibilityManager::write_htaccess(get_option('fvm_settings'));
});

// Deactivation: stop routing files through WordPress, keep the settings.
register_deactivation_hook(__FILE__, function() {
    FileVisibilityManager::write_htaccess(false);
});

// Uninstall: remove the settings.
register_uninstall_hook(__FILE__, 'fvm_uninstall');
function fvm_uninstall() {
    // Keep everything when the site owner chose to keep the data.
    if ('yes' === get_option('fvm_keep_data')) {
        return;
    }
    delete_option('fvm_settings');
    delete_option('fvm_keep_data');
}
