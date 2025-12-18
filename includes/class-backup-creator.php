<?php
/**
 * Backup Creator Class
 * Creates WordPress Studio-compatible backup files
 *
 * @package WP_Studio_Backup
 * @since 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class WP_Studio_Backup_Creator {
    private $backup_dir;
    private $backup_id;
    
    public function __construct() {
        $upload_dir = wp_upload_dir();
        $this->backup_dir = $upload_dir['basedir'] . '/wp-studio-backups';
        
        if (!file_exists($this->backup_dir)) {
            wp_mkdir_p($this->backup_dir);
        }
    }
    
    /**
     * Update backup status for progress tracking
     */
    private function update_status($status, $message = '', $progress = 0) {
        if (empty($this->backup_id)) {
            return;
        }
        
        $status_data = array(
            'status' => $status,
            'message' => $message,
            'progress' => $progress,
            'timestamp' => time()
        );
        
        set_transient('wp_studio_backup_status_' . $this->backup_id, $status_data, 3600);
    }
    
    /**
     * Get backup status
     */
    public function get_status($backup_id) {
        return get_transient('wp_studio_backup_status_' . $backup_id);
    }
    
    public function create_backup($options = []) {
        try {
            // Allow the script to continue even if the user disconnects (prevents 504 errors)
            @ignore_user_abort(true);
            
            // Increase limits to prevent timeouts
            @set_time_limit(0);
            
            // Generate unique backup ID for status tracking
            if (empty($this->backup_id)) {
                $this->backup_id = uniqid('backup_', true);
            }
            
            $defaults = [
                'include_database' => true,
                'include_plugins' => true,
                'include_themes' => true,
                'include_uploads' => true,
                'include_wp_content' => true,
            ];
            
            $options = wp_parse_args($options, $defaults);
            
            $this->update_status('running', 'Initializing backup...', 5);
            
            // Get domain name for filename prefix
            $domain = wp_parse_url(get_site_url(), PHP_URL_HOST);
            $domain = str_replace(['www.', '.'], ['', '-'], $domain); // Clean domain name
            
            $filename = $domain . '-studio-backup-' . gmdate('Y-m-d-His') . '.zip';
            $filepath = $this->backup_dir . '/' . $filename;
            
            if (!class_exists('ZipArchive')) {
                return new WP_Error('zip_not_available', 'ZipArchive class is not available. Please enable the ZIP extension in PHP.');
            }
            
            $zip = new ZipArchive();
            $zip_result = $zip->open($filepath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            
            if ($zip_result !== true) {
                $error_messages = [
                    ZipArchive::ER_EXISTS => 'File already exists',
                    ZipArchive::ER_INCONS => 'Zip archive inconsistent',
                    ZipArchive::ER_INVAL => 'Invalid argument',
                    ZipArchive::ER_MEMORY => 'Malloc failure',
                    ZipArchive::ER_NOENT => 'No such file',
                    ZipArchive::ER_NOZIP => 'Not a zip archive',
                    ZipArchive::ER_OPEN => 'Can\'t open file',
                    ZipArchive::ER_READ => 'Read error',
                    ZipArchive::ER_SEEK => 'Seek error',
                ];
                $error_message = isset($error_messages[$zip_result]) ? $error_messages[$zip_result] : 'Unknown error (' . $zip_result . ')';
                return new WP_Error('zip_create_failed', 'Failed to create ZIP file: ' . $error_message);
            }
            
            // Add database in sql/local.sql format (Local app structure)
            if ($options['include_database']) {
                $this->update_status('running', 'Backing up database...', 10);
                $db_result = $this->add_database_to_zip($zip);
                if (is_wp_error($db_result)) {
                    $this->update_status('error', 'Database backup failed: ' . $db_result->get_error_message(), 0);
                    $zip->close();
                    wp_delete_file($filepath);
                    return $db_result;
                }
            }
            
            // Add WordPress core files
            $this->update_status('running', 'Backing up WordPress core files...', 30);
            $this->add_wordpress_core_to_zip($zip);
            
            // Add plugins
            if ($options['include_plugins']) {
                $this->update_status('running', 'Backing up plugins...', 50);
                $this->add_plugins_to_zip($zip);
            }
            
            // Add themes
            if ($options['include_themes']) {
                $this->update_status('running', 'Backing up themes...', 65);
                $this->add_themes_to_zip($zip);
            }
            
            // Add uploads
            if ($options['include_uploads']) {
                $this->update_status('running', 'Backing up uploads...', 75);
                $this->add_uploads_to_zip($zip);
            }
            
            // Add other wp-content items
            if ($options['include_wp_content']) {
                $this->update_status('running', 'Backing up other wp-content files...', 85);
                $this->add_wp_content_to_zip($zip);
            }
            
            $this->update_status('running', 'Finalizing backup archive...', 90);
            
            $close_result = $zip->close();
            
            if (!$close_result) {
                return new WP_Error('zip_close_failed', 'Failed to close ZIP file properly');
            }
            
            if (!file_exists($filepath)) {
                return new WP_Error('zip_file_missing', 'ZIP file does not exist after creation');
            }
            
            $filesize = filesize($filepath);
            
            $this->update_status('completed', 'Backup completed successfully!', 100);
            
            // Store result in transient for retrieval
            set_transient('wp_studio_backup_result_' . $this->backup_id, array(
                'filepath' => $filepath,
                'filename' => $filename,
                'filesize' => $filesize
            ), 3600);
            
            return $filepath;
            
        } catch (Exception $e) {

            $this->update_status('error', 'Exception: ' . $e->getMessage(), 0);
            return new WP_Error('backup_exception', 'Exception: ' . $e->getMessage());
        }
    }
    
    private function add_database_to_zip($zip) {
        global $wpdb;
        
        try {
            // Split database into multiple files to avoid memory issues during import
            // Each file will be max 15MB to ensure WordPress Studio can import it
            // Initialize WP_Filesystem
            global $wp_filesystem;
            if (empty($wp_filesystem)) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
                WP_Filesystem();
            }
            
            $max_file_size = 15 * 1024 * 1024; // 15MB per file
            $file_index = 0;
            $current_file_size = 0;
            $temp_files = [];
            $current_content = '';
            
            // Helper function to start a new SQL file
            $start_new_file = function() use (&$temp_files, &$file_index, &$current_file_size, &$current_content) {
                $temp_sql_file = wp_tempnam('backup-sql-');
                if (!$temp_sql_file) {
                    throw new Exception('Failed to create temporary SQL file');
                }
                
                $temp_files[] = $temp_sql_file;
                
                // Write header
                $header = "-- WordPress Database Backup\n";
                $header .= "-- Generated by WP Studio Backup Plugin\n";
                $header .= "-- " . gmdate('Y-m-d H:i:s') . "\n";
                $header .= "-- Part " . ($file_index + 1) . "\n\n";
                $current_content = $header;
                $current_file_size = strlen($header);
                
                $file_index++;
                
                return $temp_sql_file;
            };
            
            // Start first file
            $current_temp_file = $start_new_file();
            
            // Get all tables - no caching needed as this is a one-time backup operation
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $tables = $wpdb->get_results('SHOW TABLES', ARRAY_N);
            
            if (empty($tables)) {
                foreach ($temp_files as $f) {
                    wp_delete_file($f);
                }
                return new WP_Error('no_tables', 'No tables found in database');
            }
            
            foreach ($tables as $table) {
                $table_name = $table[0];
                
                // Build table structure
                $escaped_table = esc_sql($table_name);
                $table_header = "\n\n-- Table: $table_name\n";
                $table_header .= "DROP TABLE IF EXISTS `$escaped_table`;\n";
                
                // Try to get CREATE TABLE statement - no caching needed for backup export
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $create_table = $wpdb->get_row("SHOW CREATE TABLE `$escaped_table`", ARRAY_N);
                
                if ($create_table && isset($create_table[1])) {
                    $table_header .= $create_table[1] . ";\n\n";
                } else {
                    // Fallback: Try to get from sqlite_master
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                    $create_sql = $wpdb->get_var($wpdb->prepare(
                        "SELECT sql FROM sqlite_master WHERE type='table' AND name=%s",
                        $table_name
                    ));
                    
                    if ($create_sql) {
                        $table_header .= $create_sql . ";\n\n";
                    } else {
                        // Last resort: Build basic CREATE TABLE from first row
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                        $sample_row = $wpdb->get_row("SELECT * FROM `$escaped_table` LIMIT 1", ARRAY_A);
                        
                        if ($sample_row) {
                            $table_header .= "CREATE TABLE `$escaped_table` (\n";
                            $columns = [];
                            
                            foreach (array_keys($sample_row) as $col_name) {
                                $columns[] = "  `$col_name` TEXT";
                            }
                            
                            $table_header .= implode(",\n", $columns);
                            $table_header .= "\n);\n\n";
                        } else {
                            continue;
                        }
                    }
                }
                
                // Check if we need a new file for table structure (keep some margin)
                // Only split at table boundaries to ensure each file is self-contained
                if ($current_file_size + strlen($table_header) > $max_file_size - 1024 && $current_file_size > 1000) {
                    // Write current content to file
                    global $wp_filesystem;
                    $wp_filesystem->put_contents($current_temp_file, $current_content, FS_CHMOD_FILE);
                    $current_temp_file = $start_new_file();
                }
                
                // Add table structure to content
                $current_content .= $table_header;
                $current_file_size += strlen($table_header);
                
                // Get table data in batches
                $batch_size = 50; // Smaller batches for better size control
                $offset = 0;
                
                while (true) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $rows = $wpdb->get_results(
                        $wpdb->prepare("SELECT * FROM `$escaped_table` LIMIT %d OFFSET %d", $batch_size, $offset),
                        ARRAY_A
                    );
                    
                    if (empty($rows)) {
                        break;
                    }
                    
                    // Build SQL - one INSERT per row for compatibility with WordPress Studio
                    $batch_sql = '';
                    
                    foreach ($rows as $row) {
                        $values = [];
                        foreach ($row as $value) {
                            if (is_null($value)) {
                                $values[] = 'NULL';
                            } else {
                                // Escape special characters for SQL using MySQL's standard escaping
                                // First escape backslashes, then single quotes
                                $escaped = str_replace('\\', '\\\\', $value);
                                $escaped = str_replace("'", "\\'", $escaped);  // Backslash escape for single quotes
                                // Don't try to escape newlines - leave them as-is in the string
                                // MySQL can handle literal newlines within quoted strings
                                $values[] = "'" . $escaped . "'";
                            }
                        }
                        // Each row gets its own INSERT statement
                        $batch_sql .= "INSERT INTO `$escaped_table` VALUES (" . implode(',', $values) . ");\n";
                    }
                    
                    // Add the batch to content (don't split mid-table)
                    $current_content .= $batch_sql;
                    $current_file_size += strlen($batch_sql);
                    
                    $offset += $batch_size;
                    
                    // Free memory
                    unset($rows, $batch_sql);
                }
            }
            
            // Write final content to current file
            global $wp_filesystem;
            if (!empty($current_content)) {
                $wp_filesystem->put_contents($current_temp_file, $current_content, FS_CHMOD_FILE);
            }
            
            // Add all SQL files to ZIP
            
            foreach ($temp_files as $index => $temp_file) {
                $file_size = filesize($temp_file);
                $sql_filename = ($index === 0) ? 'sql/local.sql' : 'sql/local-' . $index . '.sql';
                $add_result = $zip->addFile($temp_file, $sql_filename);
                
                if (!$add_result) {
                    foreach ($temp_files as $f) {
                        wp_delete_file($f);
                    }
                    return new WP_Error('zip_add_sql_failed', 'Failed to add SQL file to ZIP: ' . $sql_filename);
                }
            }
            
            // Clean up temp files after ZIP is closed
            register_shutdown_function(function() use ($temp_files) {
                foreach ($temp_files as $temp_file) {
                    if (file_exists($temp_file)) {
                        wp_delete_file($temp_file);
                    }
                }
            });
            
            return true;
            
        } catch (Exception $e) {

            return new WP_Error('database_export_exception', 'Database export failed: ' . $e->getMessage());
        }
    }
    
    private function add_wordpress_core_to_zip($zip) {
        $wp_root = ABSPATH;
        
        $core_files = [
            'index.php',
            'wp-activate.php',
            'wp-blog-header.php',
            'wp-comments-post.php',
            'wp-config.php',
            'wp-cron.php',
            'wp-links-opml.php',
            'wp-load.php',
            'wp-login.php',
            'wp-mail.php',
            'wp-settings.php',
            'wp-signup.php',
            'wp-trackback.php',
            'xmlrpc.php',
        ];
        
        foreach ($core_files as $file) {
            $filepath = $wp_root . $file;
            if (file_exists($filepath)) {
                $zip->addFile($filepath, $file);
            }
        }
        
        // Add wp-admin and wp-includes directories
        $this->add_directory_to_zip($zip, $wp_root . 'wp-admin', 'wp-admin');
        $this->add_directory_to_zip($zip, $wp_root . 'wp-includes', 'wp-includes');
    }
    
    private function add_plugins_to_zip($zip) {
        $plugins_dir = WP_PLUGIN_DIR;
        $this->add_directory_to_zip($zip, $plugins_dir, 'wp-content/plugins');
    }
    
    private function add_themes_to_zip($zip) {
        $themes_dir = get_theme_root();
        $this->add_directory_to_zip($zip, $themes_dir, 'wp-content/themes');
    }
    
    private function add_uploads_to_zip($zip) {
        $upload_dir = wp_upload_dir();
        $uploads_path = $upload_dir['basedir'];
        
        // Exclude our own backup directory
        $this->add_directory_to_zip($zip, $uploads_path, 'wp-content/uploads', [$this->backup_dir]);
    }
    
    private function add_wp_content_to_zip($zip) {
        $wp_content = WP_CONTENT_DIR;
        
        // Add other wp-content items (excluding plugins, themes, uploads which are added separately)
        $exclude = [
            WP_PLUGIN_DIR,
            get_theme_root(),
            wp_upload_dir()['basedir'],
        ];
        
        $items = scandir($wp_content);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            
            $item_path = $wp_content . '/' . $item;
            
            // Skip if in exclude list
            $skip = false;
            foreach ($exclude as $exclude_path) {
                if (strpos($item_path, $exclude_path) === 0) {
                    $skip = true;
                    break;
                }
            }
            
            if (!$skip) {
                if (is_file($item_path)) {
                    $zip->addFile($item_path, 'wp-content/' . $item);
                } elseif (is_dir($item_path)) {
                    $this->add_directory_to_zip($zip, $item_path, 'wp-content/' . $item);
                }
            }
        }
    }
    
    private function add_directory_to_zip($zip, $dir, $zip_path, $exclude = []) {
        if (!is_dir($dir)) {
            return;
        }
        
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        
        foreach ($files as $file) {
            $file_path = $file->getPathname();
            
            // Check if file is in exclude list
            $skip = false;
            foreach ($exclude as $exclude_path) {
                if (strpos($file_path, $exclude_path) === 0) {
                    $skip = true;
                    break;
                }
            }
            
            if ($skip) {
                continue;
            }
            
            $relative_path = str_replace($dir, '', $file_path);
            $relative_path = ltrim($relative_path, '\\/');
            $zip_file_path = $zip_path . '/' . str_replace('\\', '/', $relative_path);
            
            if ($file->isDir()) {
                $zip->addEmptyDir($zip_file_path);
            } else {
                $zip->addFile($file_path, $zip_file_path);
            }
        }
    }
    
    public function get_backups() {
        if (!is_dir($this->backup_dir)) {
            return [];
        }
        
        $files = glob($this->backup_dir . '/*-studio-backup-*.zip');
        $backups = [];
        
        foreach ($files as $file) {
            $backups[] = [
                'filename' => basename($file),
                'filepath' => $file,
                'size' => size_format(filesize($file)),
                'date' => gmdate('Y-m-d H:i:s', filemtime($file)),
            ];
        }
        
        // Sort by date, newest first
        usort($backups, function($a, $b) {
            return strcmp($b['date'], $a['date']);
        });
        
        return $backups;
    }
    
    public function delete_backup($filename) {
        $filepath = $this->backup_dir . '/' . basename($filename);
        
        if (file_exists($filepath) && strpos($filepath, $this->backup_dir) === 0) {
            return wp_delete_file($filepath);
        }
        
        return false;
    }
}