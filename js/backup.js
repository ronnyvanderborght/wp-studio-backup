jQuery(document).ready(function($) {
    'use strict';
    
    var statusCheckInterval;
    var currentBackupId = null;
    
    $('#wp-studio-backup-form').on('submit', function(e) {
        e.preventDefault();
        
        var $form = $(this);
        var $btn = $('#create-backup-btn');
        var $progress = $('#backup-progress');
        var $progressBar = $('#backup-progress-bar');
        var $progressText = $('#backup-progress-text');
        var $statusText = $('#backup-status-text');
        var $result = $('#backup-result');
        
        // Disable button and show progress
        $btn.prop('disabled', true).text('Creating Backup...');
        $progress.show();
        $result.hide().html('');
        
        updateProgress(0, 'Starting backup...');
        
        // Collect form data
        var formData = {
            action: 'wp_studio_create_backup_ajax',
            nonce: wpStudioBackup.nonce,
            include_database: $('#include_database').is(':checked'),
            include_plugins: $('#include_plugins').is(':checked'),
            include_themes: $('#include_themes').is(':checked'),
            include_uploads: $('#include_uploads').is(':checked'),
            include_wp_content: $('#include_wp_content').is(':checked')
        };
        
        // Make AJAX request to start backup
        $.ajax({
            url: wpStudioBackup.ajaxUrl,
            type: 'POST',
            data: formData,
            timeout: 30000, // 30 second timeout for initial request
            success: function(response) {
                if (response.success && response.data.backup_id) {
                    currentBackupId = response.data.backup_id;
                    console.log('Backup started with ID:', currentBackupId);
                    
                    // Start polling for status updates
                    startStatusPolling();
                } else {
                    var errorMsg = response.data && response.data.message ? response.data.message : 'Failed to start backup';
                    showError(errorMsg);
                    console.error('Backup start error:', response);
                    $btn.prop('disabled', false).text('Create Backup Now');
                }
            },
            error: function(xhr, status, error) {
                console.error('AJAX Error starting backup:', {
                    status: status,
                    error: error,
                    statusCode: xhr.status
                });
                
                showError('Failed to start backup: ' + status + ' (' + xhr.status + ')');
                $btn.prop('disabled', false).text('Create Backup Now');
            }
        });
    });
    
    function startStatusPolling() {
        var pollAttempts = 0;
        var maxPollAttempts = 600; // 10 minutes max (600 * 1 second)
        
        statusCheckInterval = setInterval(function() {
            pollAttempts++;
            
            if (pollAttempts > maxPollAttempts) {
                clearInterval(statusCheckInterval);
                showError('Backup is taking too long. Please check the backups list below or WordPress error logs.');
                $('#create-backup-btn').prop('disabled', false).text('Create Backup Now');
                return;
            }
            
            checkBackupStatus();
        }, 1000); // Check every second
    }
    
    function checkBackupStatus() {
        if (!currentBackupId) {
            return;
        }
        
        $.ajax({
            url: wpStudioBackup.ajaxUrl,
            type: 'POST',
            data: {
                action: 'wp_studio_check_backup_status',
                nonce: wpStudioBackup.nonce,
                backup_id: currentBackupId
            },
            timeout: 10000, // 10 second timeout
            success: function(response) {
                if (response.success && response.data) {
                    var status = response.data.status;
                    var message = response.data.message || 'Processing...';
                    var progress = response.data.progress || 0;
                    
                    updateProgress(progress, message);
                    
                    if (status === 'completed') {
                        clearInterval(statusCheckInterval);
                        
                        setTimeout(function() {
                            $('#backup-progress').hide();
                            $('#backup-result').html(
                                '<div class="notice notice-success">' +
                                    '<p><strong>Backup created successfully!</strong></p>' +
                                    '<p>File: ' + response.data.filename + ' (' + response.data.size + ')</p>' +
                                    '<p>The page will reload to show the backup in the list below.</p>' +
                                '</div>'
                            ).show();
                            
                            // Reload page after 2 seconds
                            setTimeout(function() {
                                window.location.reload();
                            }, 2000);
                        }, 500);
                        
                    } else if (status === 'error') {
                        clearInterval(statusCheckInterval);
                        showError(message);
                        $('#create-backup-btn').prop('disabled', false).text('Create Backup Now');
                    }
                    // Otherwise keep polling (status is 'running')
                } else {
                    // Status check failed - might be completed or not started yet
                    console.log('Status check returned no data, will retry...');
                }
            },
            error: function(xhr, status, error) {
                // Don't stop polling on temporary errors, just log them
                console.warn('Status check error (will retry):', status, error);
            }
        });
    }
    
    function updateProgress(percent, status) {
        $('#backup-progress-bar').css('width', percent + '%');
        $('#backup-progress-text').text(Math.round(percent) + '%');
        $('#backup-status-text').text(status);
    }
    
    function showError(message) {
        $('#backup-progress').hide();
        $('#backup-result').html(
            '<div class="notice notice-error">' +
                '<p><strong>Backup failed!</strong></p>' +
                '<p>' + message + '</p>' +
                '<p class="description">Check the WordPress debug.log for more details.</p>' +
                '<p class="description">Common causes:<br>' +
                '• Large site or uploads (try excluding uploads)<br>' +
                '• Low server resources<br>' +
                '• File permission issues<br>' +
                '• Check if the backup appears in the list below - it may have completed despite the error</p>' +
            '</div>'
        ).show();
    }
});
