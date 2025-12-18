<?php
/**
 * Admin Page Class
 *
 * @package WP_Studio_Backup
 * @since 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class WP_Studio_Backup_Admin_Page {
    
    private $backup_creator;
    
    /**
     * Constructor
     */
    public function __construct() {
        $this->backup_creator = new WP_Studio_Backup_Creator();
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_post_wp_studio_create_backup', array($this, 'handle_create_backup'));
        add_action('admin_post_wp_studio_download_backup', array($this, 'handle_download_backup'));
        add_action('admin_post_wp_studio_delete_backup', array($this, 'handle_delete_backup'));
        add_action('wp_ajax_wp_studio_create_backup_ajax', array($this, 'handle_create_backup_ajax'));
        add_action('wp_ajax_wp_studio_check_backup_status', array($this, 'handle_check_status'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));
    }
    
    /**
     * Enqueue scripts and styles
     */
    public function enqueue_scripts($hook) {
        if ($hook !== 'tools_page_wp-studio-backup') {
            return;
        }
        
        wp_enqueue_script(
            'wp-studio-backup',
            plugins_url('js/backup.js', dirname(__FILE__)),
            array('jquery'),
            '1.0.0',
            true
        );
        
        wp_localize_script('wp-studio-backup', 'wpStudioBackup', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('wp_studio_backup_ajax')
        ));
        
        wp_enqueue_style(
            'wp-studio-backup',
            plugins_url('css/backup.css', dirname(__FILE__)),
            array(),
            '1.0.0'
        );
    }
    
    /**
     * Handle AJAX backup creation
     */
    public function handle_create_backup_ajax() {
        try {
            check_ajax_referer('wp_studio_backup_ajax', 'nonce');
            
            if (!current_user_can('manage_options')) {
                wp_send_json_error(array('message' => esc_html__('Unauthorized', 'wp-studio-backup')));
                return;
            }
            
            $options = array(
                'include_database' => isset($_POST['include_database']) && $_POST['include_database'] === 'true',
                'include_plugins' => isset($_POST['include_plugins']) && $_POST['include_plugins'] === 'true',
                'include_themes' => isset($_POST['include_themes']) && $_POST['include_themes'] === 'true',
                'include_uploads' => isset($_POST['include_uploads']) && $_POST['include_uploads'] === 'true',
                'include_wp_content' => isset($_POST['include_wp_content']) && $_POST['include_wp_content'] === 'true'
            );
            
            // Generate unique backup ID
            $backup_id = uniqid('backup_', true);
            
            // Set initial status so polling can find it
            set_transient('wp_studio_backup_status_' . $backup_id, array(
                'status' => 'running',
                'message' => 'Initializing backup...',
                'progress' => 0,
                'timestamp' => time()
            ), 3600);
            
            // Send response to client
            header('Content-Type: application/json');
            echo json_encode(array(
                'success' => true,
                'data' => array(
                    'backup_id' => $backup_id,
                    'message' => esc_html__('Backup started. Please wait...', 'wp-studio-backup')
                )
            ));
            
            // Flush output buffers to send response immediately
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } else {
                ob_end_flush();
                flush();
            }
            
            // Now start the backup process (will continue even if connection times out)
            $this->process_backup($backup_id, $options);
            
            // Exit to prevent any additional output
            exit;
            
        } catch (Exception $e) {
            $error_message = 'Exception: ' . $e->getMessage() . ' in ' . $e->getFile() . ' on line ' . $e->getLine();
            wp_send_json_error(array('message' => $error_message));
        } catch (Error $e) {
            $error_message = 'Fatal Error: ' . $e->getMessage() . ' in ' . $e->getFile() . ' on line ' . $e->getLine();
            wp_send_json_error(array('message' => $error_message));
        }
    }
    
    /**
     * Process backup with given ID
     */
    public function process_backup($backup_id, $options) {
        // Create new backup creator instance with this backup ID
        $creator = new WP_Studio_Backup_Creator();
        
        // Use reflection to set the backup_id
        $reflection = new ReflectionClass($creator);
        $property = $reflection->getProperty('backup_id');
        $property->setAccessible(true);
        $property->setValue($creator, $backup_id);
        
        $result = $creator->create_backup($options);
        
        if (is_wp_error($result)) {
            // Backup failed
        } else {
            // Backup completed
        }
    }
    
    /**
     * Handle AJAX status check
     */
    public function handle_check_status() {
        check_ajax_referer('wp_studio_backup_ajax', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => esc_html__('Unauthorized', 'wp-studio-backup')));
            return;
        }
        
        $backup_id = isset($_POST['backup_id']) ? sanitize_text_field(wp_unslash($_POST['backup_id'])) : '';
        
        if (empty($backup_id)) {
            wp_send_json_error(array('message' => esc_html__('Invalid backup ID', 'wp-studio-backup')));
            return;
        }
        
        $status = $this->backup_creator->get_status($backup_id);
        
        if (!$status) {
            wp_send_json_error(array('message' => esc_html__('Backup status not found', 'wp-studio-backup')));
            return;
        }
        
        $response = array(
            'status' => $status['status'],
            'message' => $status['message'],
            'progress' => $status['progress']
        );
        
        // If completed, get the result
        if ($status['status'] === 'completed') {
            $result = get_transient('wp_studio_backup_result_' . $backup_id);
            
            if ($result && !empty($result['filepath']) && file_exists($result['filepath'])) {
                $filename = $result['filename'];
                $download_url = wp_nonce_url(
                    admin_url('admin-post.php?action=wp_studio_download_backup&file=' . urlencode($filename)),
                    'wp_studio_backup_download'
                );
                
                $response['filename'] = $filename;
                $response['download_url'] = $download_url;
                $response['size'] = size_format($result['filesize']);
                $response['size_bytes'] = $result['filesize'];
                
                // Clean up transients
                delete_transient('wp_studio_backup_status_' . $backup_id);
                delete_transient('wp_studio_backup_result_' . $backup_id);
            }
        }
        
        wp_send_json_success($response);
    }
    
    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        add_management_page(
            esc_html__('WP Studio Backup', 'wp-studio-backup'),
            esc_html__('Studio Backup', 'wp-studio-backup'),
            'manage_options',
            'wp-studio-backup',
            array($this, 'render_admin_page')
        );
    }
    
    /**
     * Handle create backup action
     */
    public function handle_create_backup() {
        check_admin_referer('wp_studio_backup_create', 'wp_studio_backup_nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to perform this action.', 'wp-studio-backup'));
        }
        
        $options = array(
            'include_database' => isset($_POST['include_database']),
            'include_plugins' => isset($_POST['include_plugins']),
            'include_themes' => isset($_POST['include_themes']),
            'include_uploads' => isset($_POST['include_uploads']),
            'include_wp_content' => isset($_POST['include_wp_content'])
        );
        
        $result = $this->backup_creator->create_backup($options);
        
        if (is_wp_error($result)) {
            wp_safe_redirect(admin_url('tools.php?page=wp-studio-backup&message=error&error=' . urlencode($result->get_error_message())));
        } else {
            $filename = basename($result);
            $download_url = wp_nonce_url(
                admin_url('admin-post.php?action=wp_studio_download_backup&file=' . urlencode($filename)),
                'wp_studio_backup_download'
            );
            
            $file_size = file_exists($result) ? filesize($result) : 0;
            
            wp_safe_redirect(admin_url('tools.php?page=wp-studio-backup&message=success&download=' . urlencode($download_url) . '&size=' . $file_size));
        }
        
        exit;
    }
    
    /**
     * Handle download backup action
     */
    public function handle_download_backup() {
        check_admin_referer('wp_studio_backup_download');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to perform this action.', 'wp-studio-backup'));
        }
        
        $filename = isset($_GET['file']) ? sanitize_file_name(wp_unslash($_GET['file'])) : '';
        
        if (empty($filename)) {
            wp_die(esc_html__('Invalid file specified.', 'wp-studio-backup'));
        }
        
        $upload_dir = wp_upload_dir();
        $file_path = $upload_dir['basedir'] . '/wp-studio-backups/' . $filename;
        
        // Initialize WP_Filesystem
        global $wp_filesystem;
        if (empty($wp_filesystem)) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }
        
        if (!$wp_filesystem->exists($file_path)) {
            wp_die(esc_html__('File not found.', 'wp-studio-backup'));
        }
        
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . absint($wp_filesystem->size($file_path)));
        
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary ZIP file content for download
        echo $wp_filesystem->get_contents($file_path);
        exit;
    }
    
    /**
     * Handle delete backup action
     */
    public function handle_delete_backup() {
        check_admin_referer('wp_studio_backup_delete');
        
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to perform this action.', 'wp-studio-backup'));
        }
        
        $filename = isset($_GET['file']) ? sanitize_file_name(wp_unslash($_GET['file'])) : '';
        
        if ($filename) {
            $this->backup_creator->delete_backup($filename);
        }
        
        wp_safe_redirect(admin_url('tools.php?page=wp-studio-backup'));
        exit;
    }
    
    /**
     * Render admin page
     */
    public function render_admin_page() {
        $message = isset($_GET['message']) ? sanitize_text_field(wp_unslash($_GET['message'])) : '';
        $download_url = isset($_GET['download']) ? esc_url_raw(wp_unslash($_GET['download'])) : '';
        $file_size = isset($_GET['size']) ? intval($_GET['size']) : 0;
        $error = isset($_GET['error']) ? sanitize_text_field(wp_unslash($_GET['error'])) : '';
        
        $backups = $this->backup_creator->get_backups();
        
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('WordPress Studio Backup', 'wp-studio-backup'); ?></h1>
            
            <?php if ($message === 'success' && $download_url): ?>
                <div class="notice notice-success is-dismissible">
                    <p>
                        <?php esc_html_e('Backup created successfully!', 'wp-studio-backup'); ?>
                        <strong><?php echo size_format($file_size); ?></strong>
                    </p>
                    <p>
                        <a href="<?php echo esc_url($download_url); ?>" class="button button-primary">
                            <?php esc_html_e('Download Backup', 'wp-studio-backup'); ?>
                        </a>
                    </p>
                </div>
            <?php elseif ($message === 'error'): ?>
                <div class="notice notice-error is-dismissible">
                    <p><?php echo esc_html($error); ?></p>
                </div>
            <?php endif; ?>
            
            <div class="card" style="max-width: 800px;">
                <h2><?php esc_html_e('Create WordPress Studio Compatible Backup', 'wp-studio-backup'); ?></h2>
                <p>
                    <?php esc_html_e('This tool creates a zip file that is compatible with WordPress Studio import function.', 'wp-studio-backup'); ?>
                    <a href="https://developer.wordpress.com/docs/developer-tools/studio/import-export/" target="_blank">
                        <?php esc_html_e('Learn more about WordPress Studio import/export', 'wp-studio-backup'); ?>
                    </a>
                </p>
                
                <form id="wp-studio-backup-form" method="post" action="<?php echo admin_url('admin-post.php'); ?>">
                    <?php wp_nonce_field('wp_studio_backup_create', 'wp_studio_backup_nonce'); ?>
                    <input type="hidden" name="action" value="wp_studio_create_backup">
                    
                    <h3><?php esc_html_e('Backup Options', 'wp-studio-backup'); ?></h3>
                    
                    <table class="form-table">
                        <tr>
                            <th scope="row"><?php esc_html_e('Database', 'wp-studio-backup'); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="include_database" id="include_database" value="1" checked>
                                    <?php esc_html_e('Include database export', 'wp-studio-backup'); ?>
                                </label>
                                <p class="description"><?php esc_html_e('Exports all database tables to SQL file (required for Studio import).', 'wp-studio-backup'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Plugins', 'wp-studio-backup'); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="include_plugins" id="include_plugins" value="1" checked>
                                    <?php esc_html_e('Include all plugins', 'wp-studio-backup'); ?>
                                </label>
                                <p class="description"><?php esc_html_e('Includes wp-content/plugins directory.', 'wp-studio-backup'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Themes', 'wp-studio-backup'); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="include_themes" id="include_themes" value="1" checked>
                                    <?php esc_html_e('Include all themes', 'wp-studio-backup'); ?>
                                </label>
                                <p class="description"><?php esc_html_e('Includes wp-content/themes directory.', 'wp-studio-backup'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Uploads', 'wp-studio-backup'); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="include_uploads" id="include_uploads" value="1" checked>
                                    <?php esc_html_e('Include uploaded media', 'wp-studio-backup'); ?>
                                </label>
                                <p class="description"><?php esc_html_e('Includes wp-content/uploads directory. May significantly increase backup size.', 'wp-studio-backup'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Other WP-Content', 'wp-studio-backup'); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="include_wp_content" id="include_wp_content" value="1">
                                    <?php esc_html_e('Include other wp-content files', 'wp-studio-backup'); ?>
                                </label>
                                <p class="description"><?php esc_html_e('Includes additional files in wp-content (excluding plugins, themes, and uploads).', 'wp-studio-backup'); ?></p>
                            </td>
                        </tr>
                    </table>
                    
                    <div id="backup-progress" style="display: none; margin: 20px 0;">
                        <div style="background: #f0f0f1; border: 1px solid #c3c4c7; border-radius: 4px; padding: 20px;">
                            <p><strong><?php esc_html_e('Creating backup...', 'wp-studio-backup'); ?></strong></p>
                            <div style="background: #fff; border: 1px solid #c3c4c7; height: 30px; border-radius: 3px; overflow: hidden; position: relative;">
                                <div id="backup-progress-bar" style="background: #2271b1; height: 100%; width: 0%; transition: width 0.3s ease;"></div>
                                <span id="backup-progress-text" style="position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); font-weight: 600; color: #1d2327;">0%</span>
                            </div>
                            <p id="backup-status-text" style="margin: 10px 0 0; color: #646970;"><?php esc_html_e('Initializing...', 'wp-studio-backup'); ?></p>
                        </div>
                    </div>
                    
                    <div id="backup-result" style="display: none; margin: 20px 0;"></div>
                    
                    <p class="submit">
                        <button type="submit" id="create-backup-btn" class="button button-primary button-hero">
                            <?php esc_html_e('Create Backup Now', 'wp-studio-backup'); ?>
                        </button>
                    </p>
                </form>
                
                <div class="notice notice-info inline">
                    <p><strong><?php esc_html_e('Note:', 'wp-studio-backup'); ?></strong></p>
                    <ul style="list-style: disc; margin-left: 20px;">
                        <li><?php esc_html_e('Backup creation may take several minutes depending on site size.', 'wp-studio-backup'); ?></li>
                        <li><?php esc_html_e('Large sites with many uploads may create very large backup files.', 'wp-studio-backup'); ?></li>
                        <li><?php esc_html_e('Ensure you have sufficient disk space available.', 'wp-studio-backup'); ?></li>
                        <li><?php esc_html_e('The backup file will be compatible with WordPress Studio import function.', 'wp-studio-backup'); ?></li>
                    </ul>
                </div>
            </div>
            
            <?php if (!empty($backups)): ?>
            <div class="card" style="max-width: 800px; margin-top: 20px;">
                <h2><?php esc_html_e('Existing Backups', 'wp-studio-backup'); ?></h2>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('Filename', 'wp-studio-backup'); ?></th>
                            <th><?php esc_html_e('Size', 'wp-studio-backup'); ?></th>
                            <th><?php esc_html_e('Date', 'wp-studio-backup'); ?></th>
                            <th><?php esc_html_e('Actions', 'wp-studio-backup'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($backups as $backup): ?>
                        <tr>
                            <td><?php echo esc_html($backup['filename']); ?></td>
                            <td><?php echo esc_html($backup['size']); ?></td>
                            <td><?php echo esc_html($backup['date']); ?></td>
                            <td>
                                <a href="<?php echo wp_nonce_url(admin_url('admin-post.php?action=wp_studio_delete_backup&file=' . urlencode($backup['filename'])), 'wp_studio_backup_delete'); ?>" class="button" onclick="return confirm('<?php esc_attr_e('Are you sure you want to delete this backup?', 'wp-studio-backup'); ?>');">
                                    <?php esc_html_e('Delete', 'wp-studio-backup'); ?>
                                </a>
                                <a href="<?php echo wp_nonce_url(admin_url('admin-post.php?action=wp_studio_download_backup&file=' . urlencode($backup['filename'])), 'wp_studio_backup_download'); ?>" class="button">
                                    <?php esc_html_e('Download', 'wp-studio-backup'); ?>
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
        <?php
    }
}