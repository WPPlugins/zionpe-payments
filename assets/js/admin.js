/**
 * ZionPe Admin JavaScript v1.4.8
 * Direct API verification without WordPress AJAX for reliability
 */
(function($) {
    'use strict';

    var ZionpeAdmin = {
        init: function() {
            console.log('ZionPe Admin v1.4.8 initialized');
            this.bindEvents();
            this.autoVerifyOnLoad();
            this.checkForUpdatesOnLoad();
        },

        bindEvents: function() {
            var that = this;
            $('#zionpe-verify-btn').on('click', this.verifyConnection.bind(this));
            $('#zionpe-check-updates-btn').on('click', function(e) {
                e.preventDefault();
                that.checkForUpdates(false); // false = not silent, show feedback
            });
            $('#zionpe_api_key').on('input change', this.onKeyChange.bind(this));
            $('#zionpe_api_base_url').on('input change', this.onKeyChange.bind(this));
        },

        onKeyChange: function() {
            var $status = $('#zionpe-connection-status');
            $status.removeClass('connected error checking').html(
                '<div class="zionpe-info-notice">' +
                '<span class="dashicons dashicons-info"></span> ' +
                'Click "Verify Connection" to test your credentials.' +
                '</div>'
            );
        },

        autoVerifyOnLoad: function() {
            var apiKey = $('#zionpe_api_key').val();
            var apiBaseUrl = $('#zionpe_api_base_url').val();
            
            console.log('Auto verify - API Key exists:', !!apiKey, 'API URL exists:', !!apiBaseUrl);
            
            if (apiKey && apiKey.trim() !== '') {
                // Small delay to ensure page is fully loaded
                setTimeout(this.verifyConnection.bind(this), 500);
            }
        },

        verifyConnection: function() {
            var that = this;
            var $btn = $('#zionpe-verify-btn');
            var $status = $('#zionpe-connection-status');
            var originalText = $btn.html();
            
            // Get values from form inputs
            var apiKey = $('#zionpe_api_key').val();
            var apiBaseUrl = $('#zionpe_api_base_url').val();
            
            // Clean values
            apiKey = apiKey ? apiKey.trim() : '';
            apiBaseUrl = apiBaseUrl ? apiBaseUrl.trim() : 'https://zionpe.com/api';
            
            // Default URL if empty
            if (!apiBaseUrl) {
                apiBaseUrl = 'https://zionpe.com/api';
            }
            
            console.log('Verifying connection:', { apiKey: apiKey ? 'SET' : 'EMPTY', apiBaseUrl: apiBaseUrl });

            // Validate Site Key
            if (!apiKey) {
                $status.removeClass('checking connected').addClass('error').html(
                    '<span class="dashicons dashicons-warning"></span> ' +
                    '<strong>Configuration Required:</strong> Please enter your ZionPe Site Key and save settings.'
                );
                return;
            }

            // Validate Site Key format
            if (!apiKey.startsWith('zionpe_')) {
                $status.removeClass('checking connected').addClass('error').html(
                    '<span class="dashicons dashicons-warning"></span> ' +
                    '<strong>Invalid Format:</strong> Site Key should start with "zionpe_". Check your key from Micahguru dashboard.'
                );
                return;
            }

            // Show loading state
            $btn.prop('disabled', true).html('<span class="spinner is-active" style="float:none;margin:0;"></span> Verifying...');
            $status.removeClass('connected error').addClass('checking').html(
                '<span class="spinner is-active" style="float:none;"></span> Connecting to ZionPe API...'
            );

            // Build API URL
            var verifyUrl = apiBaseUrl.replace(/\/+$/, '') + '/wp/plugin/verify';
            
            // Get site URL and plugin version
            var siteUrl = typeof zionpe_admin !== 'undefined' && zionpe_admin.site_url ? zionpe_admin.site_url : window.location.origin;
            var pluginVersion = typeof zionpe_admin !== 'undefined' && zionpe_admin.version ? zionpe_admin.version : '1.3.4';
            
            console.log('Calling API:', verifyUrl, 'Site URL:', siteUrl);

            // Direct API call to ZionPe server
            $.ajax({
                url: verifyUrl,
                type: 'POST',
                contentType: 'application/json',
                data: JSON.stringify({ 
                    siteKey: apiKey,
                    siteUrl: siteUrl,
                    pluginVersion: pluginVersion
                }),
                timeout: 30000,
                success: function(response) {
                    console.log('API Response:', response);
                    $btn.prop('disabled', false).html(originalText);
                    $status.removeClass('checking');

                    if (response.success) {
                        var accountInfo = response.account || {};
                        var message = response.message || 'Connection successful!';
                        
                        var statusHtml = '<span class="dashicons dashicons-yes-alt"></span> ' +
                            '<strong>Connected!</strong> ' + message;
                        
                        if (accountInfo.stripeConnected === false) {
                            $status.removeClass('error').addClass('connected').css('background', '#fff3cd').css('border-color', '#ffc107').css('color', '#856404').html(
                                '<span class="dashicons dashicons-warning"></span> ' +
                                '<strong>Partial Setup:</strong> ' + message + 
                                ' <a href="https://zionpe.com/dashboard/stripe-setup" target="_blank">Complete Stripe Setup →</a>'
                            );
                        } else {
                            $status.addClass('connected').html(statusHtml);
                        }
                    } else {
                        $status.addClass('error').html(
                            '<span class="dashicons dashicons-dismiss"></span> ' +
                            '<strong>Error:</strong> ' + (response.message || 'Verification failed. Check your Site Key.')
                        );
                    }
                },
                error: function(xhr, status, error) {
                    console.error('API Error:', status, error, xhr.responseText);
                    $btn.prop('disabled', false).html(originalText);
                    $status.removeClass('checking').addClass('error');
                    
                    var errorMessage = 'Could not connect to ZionPe API.';
                    
                    if (xhr.status === 0) {
                        errorMessage = 'Network error. Check your internet connection and try again.';
                    } else if (xhr.status === 404) {
                        errorMessage = 'Invalid Site Key. Please check and try again.';
                    } else if (xhr.status === 500) {
                        errorMessage = 'Server error. Please try again later.';
                    } else if (status === 'timeout') {
                        errorMessage = 'Connection timeout. Please try again.';
                    } else if (xhr.responseJSON) {
                        errorMessage = xhr.responseJSON.message || errorMessage;
                    }
                    
                    $status.html(
                        '<span class="dashicons dashicons-dismiss"></span> ' +
                        '<strong>Connection Failed:</strong> ' + errorMessage
                    );
                }
            });
        },

        // Check for updates on page load (silent check)
        checkForUpdatesOnLoad: function() {
            this.checkForUpdates(true);
        },

        // Check for plugin updates
        checkForUpdates: function(silent) {
            var that = this;
            var $btn = $('#zionpe-check-updates-btn');
            var $alert = $('#zionpe-update-alert');
            var $message = $('#zionpe-update-message');
            var $link = $('#zionpe-update-link');
            var originalText = $btn.html();
            
            // Ensure silent is a boolean
            silent = silent === true;
            
            // Get API base URL
            var apiBaseUrl = $('#zionpe_api_base_url').val() || 'https://zionpe.com/api';
            apiBaseUrl = apiBaseUrl.trim().replace(/\/+$/, '');
            
            // Get current version
            var currentVersion = typeof zionpe_admin !== 'undefined' && zionpe_admin.version 
                ? zionpe_admin.version 
                : '1.0.0';
            
            console.log('Checking for updates... Current version:', currentVersion, 'Silent:', silent);
            
            // Show loading state (only if not silent)
            if (!silent) {
                $btn.addClass('spinning').prop('disabled', true).html(
                    '<span class="dashicons dashicons-update spinning"></span> Checking...'
                );
            }
            
            // Call update info API
            var updateUrl = apiBaseUrl + '/wp/plugin/update-info?current_version=' + encodeURIComponent(currentVersion);
            
            $.ajax({
                url: updateUrl,
                type: 'GET',
                timeout: 15000,
                success: function(response) {
                    console.log('Update check response:', response);
                    $btn.removeClass('spinning').prop('disabled', false).html(originalText);
                    
                    if (response.success && response.needs_update) {
                        // New version available!
                        var newVersion = response.current_version || response.data.version;
                        var downloadUrl = response.data.download_url || '';
                        
                        $message.html('Version ' + newVersion + ' is available. You are using ' + currentVersion + '.');
                        
                        // Update link - if self-hosted, link to download, else to plugins page
                        if (downloadUrl) {
                            $link.attr('href', downloadUrl).text('Download Update');
                        }
                        
                        $alert.slideDown(300);
                        
                        if (!silent) {
                            // Show notification
                            that.showNotice('New version ' + newVersion + ' is available!', 'warning');
                        }
                    } else {
                        // Up to date
                        $alert.slideUp(300);
                        
                        if (!silent) {
                            that.showNotice('You are running the latest version (' + currentVersion + ').', 'success');
                        }
                    }
                },
                error: function(xhr, status, error) {
                    console.error('Update check failed:', status, error);
                    $btn.removeClass('spinning').prop('disabled', false).html(originalText);
                    
                    if (!silent) {
                        that.showNotice('Could not check for updates. Please try again later.', 'error');
                    }
                }
            });
        },

        // Show temporary notice
        showNotice: function(message, type) {
            var iconClass = 'dashicons-info';
            var bgColor = '#f0f6fc';
            var borderColor = '#c3d9ed';
            var textColor = '#2271b1';
            
            if (type === 'success') {
                iconClass = 'dashicons-yes-alt';
                bgColor = '#d4edda';
                borderColor = '#c3e6cb';
                textColor = '#155724';
            } else if (type === 'warning') {
                iconClass = 'dashicons-warning';
                bgColor = '#fff3cd';
                borderColor = '#ffc107';
                textColor = '#856404';
            } else if (type === 'error') {
                iconClass = 'dashicons-dismiss';
                bgColor = '#f8d7da';
                borderColor = '#f5c6cb';
                textColor = '#721c24';
            }
            
            var $notice = $('<div class="zionpe-temp-notice" style="' +
                'position: fixed; top: 50px; right: 20px; z-index: 99999; ' +
                'background: ' + bgColor + '; border: 1px solid ' + borderColor + '; ' +
                'color: ' + textColor + '; padding: 12px 20px; border-radius: 6px; ' +
                'box-shadow: 0 4px 12px rgba(0,0,0,0.15); display: flex; align-items: center; gap: 10px; ' +
                'max-width: 400px; animation: slideIn 0.3s ease;">' +
                '<span class="dashicons ' + iconClass + '"></span>' +
                '<span>' + message + '</span>' +
                '</div>');
            
            $('body').append($notice);
            
            // Remove after 4 seconds
            setTimeout(function() {
                $notice.fadeOut(300, function() {
                    $(this).remove();
                });
            }, 4000);
        }

    };

    // Initialize module
    var self = ZionpeAdmin;

    $(document).ready(function() {
        ZionpeAdmin.init();
    });

})(jQuery);
