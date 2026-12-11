<?php
if (!defined('ABSPATH')) die('Restricted Access');

class JSSTzywrapModel {

    /**
     * May the Zywrap Co-Pilot window send anything right now?
     *
     * A key and an open hosted lane were all it asked, so with another engine
     * chosen - every AI page saying "not working yet" - the window could still
     * post ticket text to Zywrap and spend credits. It now also needs Zywrap to
     * be the engine the site chose, the same answer every other AI tool gives.
     */
    public static function usable() {
        /* Every Zywrap key read goes through the engine registry, so a key from
           a connected account works here as well as one typed on this screen. */
        if (JSSTaiengine::apiKey('zywrap') === '') {
            return false;
        }
        if (class_exists('JSSTaiengine') && JSSTaiengine::currentId() !== 'zywrap') {
            return false;
        }
        return !class_exists('JSSTaipolicy') || JSSTaipolicy::allowsEngine('zywrap');
    }

    function saveApiKey() {
        $jsst_nonce = JSSTrequest::getVar('_wpnonce');
        if (!wp_verify_nonce($jsst_nonce, 'save_api_key')) {
            wp_send_json_error(array('message' => __('Security check Failed', 'js-support-ticket')));
        }
        
        // SECURITY: ONLY ADMINISTRATORS CAN ACCESS
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Security Error: Unauthorized access. Administrators only.', 'js-support-ticket')));
            return;
        }

        $api_key = JSSTrequest::getVar('api_key');
        
        if (empty($api_key)) {
            wp_send_json_error(array('message' => __('API Key cannot be empty', 'js-support-ticket')));
        }

        // Through the engine registry, so AI Agent and this screen hold one key.
        JSSTaiengine::saveKey('zywrap', sanitize_text_field($api_key));
        // A key typed here replaces a connected account's, so its summary no longer applies.
        delete_option('jsst_zywrap_account');
        if (class_exists('JSSTaicredits')) {
            JSSTaicredits::forget();
        }
        wp_send_json_success(array('message' => __('API Key saved successfully.', 'js-support-ticket')));
    }

    
    function savePreferences() {
        $jsst_nonce = JSSTrequest::getVar('_wpnonce');
        if (!wp_verify_nonce($jsst_nonce, 'save_preferences')) {
            wp_send_json_error(array('message' => __('Security check Failed', 'js-support-ticket')));
        }
        
        // SECURITY: ONLY ADMINISTRATORS CAN ACCESS
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Security Error: Unauthorized access. Administrators only.', 'js-support-ticket')));
            return;
        }

        // Capture fields
        $default_model = JSSTrequest::getVar('default_model');
        $default_lang = JSSTrequest::getVar('default_lang', 'English');

        // Save safely
        update_option('jsst_zywrap_default_model', sanitize_text_field($default_model));
        delete_transient('jsst_zywrap_model_gone');
        update_option('jsst_zywrap_default_lang', sanitize_text_field($default_lang));

        // Return success
        wp_send_json_success(array('message' => __('Preferences saved successfully.', 'js-support-ticket')));
    }

    function syncDataBundle() {
        // NONCE SECURITY CHECK
        $jsst_nonce = JSSTrequest::getVar('_wpnonce');
        if (!wp_verify_nonce($jsst_nonce, 'sync_data_bundle')) {
            wp_send_json_error(array('message' => __('Security check Failed', 'js-support-ticket')));
        }

        // SECURITY: ONLY ADMINISTRATORS CAN ACCESS
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Security Error: Unauthorized access. Administrators only.', 'js-support-ticket')));
            return;
        }

        $api_key = JSSTaiengine::apiKey('zywrap');
        if (empty($api_key)) {
            wp_send_json_error(array('message' => __('Please save your API key first.', 'js-support-ticket')));
        }

        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- admin-only, manual bundle sync can process a large dataset; best-effort raise, silently ignored on restricted hosts.
        @ini_set('memory_limit', '768M');
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- same admin-only sync operation; download/extract/process can exceed default execution time on large bundles.
        @set_time_limit(700);

        // Fetch the local version to see if we qualify for a Delta Update
        $local_version = get_option('jsst_zywrap_data_version', '');
        
        $sync_url = 'https://api.zywrap.com/v1/sdk/v1/sync?fromVersion=' . urlencode($local_version);
        $response = wp_remote_get($sync_url, array(
            'timeout' => 600,
            'sslverify' => true,
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_key,
                'Accept' => 'application/json'
            )
        ));

        if (is_wp_error($response)) {
            wp_send_json_error(array('message' => __('Sync failed', 'js-support-ticket') . ': ' . $response->get_error_message()));
        }

        $http_code = wp_remote_retrieve_response_code($response);
        if ($http_code !== 200) {
            wp_send_json_error(array('message' => __('API Error: Invalid response code ', 'js-support-ticket') . $http_code));
        }

        $json = json_decode(wp_remote_retrieve_body($response), true);
        if (!$json) {
            wp_send_json_error(array('message' => __('Failed to parse Sync JSON data.', 'js-support-ticket')));
        }

        $mode = isset($json['mode']) ? $json['mode'] : 'UNKNOWN';

        if ($mode === 'FULL_RESET') {
            // --- SCENARIO A: FULL RESET (Streaming Download & Replace All) ---
            $download_url = isset($json['wrappers']['downloadUrl']) ? $json['wrappers']['downloadUrl'] : 'https://api.zywrap.com/v1/sdk/v1/download';
            /* The API key is sent with this request, so it goes to Zywrap over
               HTTPS and nowhere else, whatever the response named.
               (Security review, 5 November 2026) */
            $download_host = strtolower((string) wp_parse_url($download_url, PHP_URL_HOST));
            if ('https' !== wp_parse_url($download_url, PHP_URL_SCHEME)
                || ($download_host !== 'zywrap.com' && substr($download_host, -11) !== '.zywrap.com')) {
                wp_send_json_error(array('message' => __('Download failed: ', 'js-support-ticket') . __('the download address is not a Zywrap address.', 'js-support-ticket')));
            }
            
            // 1. Define safe paths in the uploads directory (Guaranteed write permissions)
            $upload_dir = wp_upload_dir();
            $temp_file = trailingslashit($upload_dir['basedir']) . 'zywrap_bundle_' . time() . '.zip';
            $extract_path = trailingslashit($upload_dir['basedir']) . 'jsst-zywrap-temp';

            // 2. Stream the download directly to the disk (Bypasses RAM limits)
            $zip_response = wp_remote_get($download_url, array(
                'timeout'   => 600, // Generous timeout for large files
                'sslverify' => true,
                'headers'   => array('Authorization' => 'Bearer ' . $api_key),
                'stream'    => true,
                'filename'  => $temp_file
            ));

            if (is_wp_error($zip_response)) {
                // Standardized WordPress way to delete a file
                wp_delete_file($temp_file);
                wp_send_json_error(array('message' => __('Download failed: ', 'js-support-ticket') . $zip_response->get_error_message()));
            }

            $response_code = wp_remote_retrieve_response_code($zip_response);
            if ($response_code !== 200) {
                wp_delete_file($temp_file);
                wp_send_json_error(array('message' => __('Download rejected. HTTP Code:', 'js-support-ticket') . ' ' . $response_code));
            }

            // 3. Initialize WordPress Filesystem
            global $wp_filesystem;
            if (empty($wp_filesystem)) {
                require_once(ABSPATH . 'wp-admin/includes/file.php');
                WP_Filesystem();
            }

            // 4. Prepare extraction folder
            if ($wp_filesystem->exists($extract_path)) {
                $wp_filesystem->rmdir($extract_path, true);
            }
            wp_mkdir_p($extract_path);

            // 5. Unzip the file
            $unzip_result = unzip_file($temp_file, $extract_path);
            
            // Always clean up the temp zip file immediately after extracting
            // Standardized WordPress way to delete a file
            wp_delete_file($temp_file);

            /* The extraction folder is under uploads, so it is removed on every
               way out, not only after a good sync: a bundle without valid JSON
               would otherwise leave whatever else it held there. (5.1.1) */
            if (is_wp_error($unzip_result)) {
                $wp_filesystem->rmdir($extract_path, true);
                wp_send_json_error(array('message' => __('Unzip failed:', 'js-support-ticket') . ' ' . $unzip_result->get_error_message()));
            }

            // 6. Process the JSON data
            $json_file = trailingslashit($extract_path) . 'zywrap-data.json';
            if (!file_exists($json_file)) {
                 $wp_filesystem->rmdir($extract_path, true);
                 wp_send_json_error(array('message' => __('zywrap-data.json not found in bundle.', 'js-support-ticket')));
            }

            $json_data = file_get_contents($json_file);
            $data = json_decode($json_data, true);
            // Everything needed is in memory now.
            $wp_filesystem->rmdir($extract_path, true);

            if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
                wp_send_json_error(array('message' => __('Failed to parse bundle JSON data.', 'js-support-ticket')));
            }

            // 7. Save to Database
            $this->process_full_sync($data);
            if (isset($data['version'])) {
                update_option('jsst_zywrap_data_version', sanitize_text_field($data['version']));
            }
            
        } elseif ($mode === 'DELTA_UPDATE') {
            // --- SCENARIO B: DELTA UPDATE (Fast Upsert & Reconcile) ---
            $this->process_delta_sync($json);
            if (!empty($json['newVersion'])) {
                update_option('jsst_zywrap_data_version', sanitize_text_field($json['newVersion']));
            }
        } else {
             wp_send_json_error(array('message' => __('Unknown Sync Mode.', 'js-support-ticket')));
        }

        update_option('jsst_zywrap_last_sync', time());

        $clean_mode = str_replace('_', ' ', $mode);
        wp_send_json_success(array('message' => __('AI Data Synced Successfully!', 'js-support-ticket') . ' (' . __('Mode', 'js-support-ticket') . ': ' . $clean_mode . ')'));
    }

    private function process_full_sync($data) {
        $prefix = jssupportticket::$_db->prefix . "js_ticket_";

        jssupportticket::$_db->query("TRUNCATE TABLE `" . $prefix . "zywrap_categories`");
        jssupportticket::$_db->query("TRUNCATE TABLE `" . $prefix . "zywrap_use_cases`");
        jssupportticket::$_db->query("TRUNCATE TABLE `" . $prefix . "zywrap_wrappers`");
        jssupportticket::$_db->query("TRUNCATE TABLE `" . $prefix . "zywrap_ai_models`");
        jssupportticket::$_db->query("TRUNCATE TABLE `" . $prefix . "zywrap_languages`");
        jssupportticket::$_db->query("TRUNCATE TABLE `" . $prefix . "zywrap_block_templates`");

        if (!empty($data['categories'])) {
            $cats = $this->extract_tabular($data['categories']);
            foreach ($cats as $c) {
                $jsst_query = jssupportticket::$_db->prepare(
                    "INSERT INTO `" . $prefix . "zywrap_categories` (`code`, `name`, `ordering`) VALUES (%s, %s, %d)",
                    $c['code'], $c['name'], ($c['ordering'] ?? 9999)
                );
                jssupportticket::$_db->query($jsst_query);
            }
        }

        // ---------------------------------------------------------
        // BATCH INSERT: USE CASES
        // ---------------------------------------------------------
        if (!empty($data['useCases'])) {
            $ucs = $this->extract_tabular($data['useCases']);
            $chunk_size = 500; // Safe chunk size to respect MySQL max_allowed_packet
            $chunks = array_chunk($ucs, $chunk_size);
            
            foreach ($chunks as $chunk) {
                $placeholders = array();
                $values = array();
                foreach ($chunk as $uc) {
                    $schemaJson = !empty($uc['schema']) ? wp_json_encode($uc['schema']) : null;
                    $placeholders[] = "(%s, %s, %s, %s, %s, %d)";
                    $values[] = $uc['code'];
                    $values[] = $uc['name'];
                    $values[] = ($uc['desc'] ?? '');
                    $values[] = ($uc['cat'] ?? '');
                    $values[] = $schemaJson;
                    $values[] = ($uc['ordering'] ?? 9999);
                }

                // Construct a single query with multiple values
                $jsst_query = "INSERT INTO `" . $prefix . "zywrap_use_cases` (`code`, `name`, `description`, `category_code`, `schema_data`, `ordering`) VALUES " . implode(', ', $placeholders);
                $jsst_query = jssupportticket::$_db->prepare($jsst_query, $values);
                jssupportticket::$_db->query($jsst_query);
            }
        }

        // ---------------------------------------------------------
        // BATCH INSERT: WRAPPERS (Massive Dataset Optimization)
        // ---------------------------------------------------------
        if (!empty($data['wrappers'])) {
            $wrappers = $this->extract_tabular($data['wrappers']);
            $chunk_size = 1000; // Grouping 1000 wrappers per query
            $chunks = array_chunk($wrappers, $chunk_size);
            
            foreach ($chunks as $chunk) {
                $placeholders = array();
                $values = array();
                foreach ($chunk as $w) {
                    $placeholders[] = "(%s, %s, %s, %s, %d, %d, %d)";
                    $values[] = $w['code'];
                    $values[] = $w['name'];
                    $values[] = ($w['desc'] ?? '');
                    $values[] = ($w['usecase'] ?? '');
                    $values[] = (!empty($w['featured']) ? 1 : 0);
                    $values[] = (!empty($w['base']) ? 1 : 0);
                    $values[] = ($w['ordering'] ?? 9999);
                }

                // Construct a single query with 1000 rows
                $jsst_query = "INSERT INTO `" . $prefix . "zywrap_wrappers` (`code`, `name`, `description`, `use_case_code`, `featured`, `base`, `ordering`) VALUES " . implode(', ', $placeholders);
                $jsst_query = jssupportticket::$_db->prepare($jsst_query, $values);
                jssupportticket::$_db->query($jsst_query);
            }
        }

        if (!empty($data['aiModels'])) {
            $models = $this->extract_tabular($data['aiModels']);
            foreach ($models as $m) {
                $jsst_query = jssupportticket::$_db->prepare(
                    "INSERT INTO `" . $prefix . "zywrap_ai_models` (`code`, `name`, `ordering`) VALUES (%s, %s, %d)",
                    $m['code'], $m['name'], ($m['ordering'] ?? 9999)
                );
                jssupportticket::$_db->query($jsst_query);
            }
        }

        if (!empty($data['languages'])) {
            $langs = $this->extract_tabular($data['languages']);
            foreach ($langs as $l) {
                $jsst_query = jssupportticket::$_db->prepare(
                    "INSERT INTO `" . $prefix . "zywrap_languages` (`code`, `name`, `ordering`) VALUES (%s, %s, %d)",
                    $l['code'], $l['name'], ($l['ordering'] ?? 9999)
                );
                jssupportticket::$_db->query($jsst_query);
            }
        }

        if (!empty($data['templates'])) {
            foreach ($data['templates'] as $type => $tabular) {
                $templates = $this->extract_tabular($tabular);
                foreach ($templates as $t) {
                    $jsst_query = jssupportticket::$_db->prepare(
                        "INSERT INTO `" . $prefix . "zywrap_block_templates` (`type`, `code`, `name`) VALUES (%s, %s, %s)",
                        $type, $t['code'], $t['name']
                    );
                    jssupportticket::$_db->query($jsst_query);
                }
            }
        }
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
    }

    private function process_delta_sync($json) {
        $prefix = jssupportticket::$_db->prefix . "js_ticket_";

        if (!empty($json['metadata']['categories'])) {
            foreach ($json['metadata']['categories'] as $r) {
                $status = (!isset($r['status']) || $r['status']) ? 1 : 0;
                $ordering = $r['position'] ?? $r['displayOrder'] ?? $r['ordering'] ?? 9999;
                $jsst_query = jssupportticket::$_db->prepare(
                    "INSERT INTO `" . $prefix . "zywrap_categories` (`code`, `name`, `status`, `ordering`)
                               VALUES (%s, %s, %d, %d)
                               ON DUPLICATE KEY UPDATE `name`=VALUES(`name`), `status`=VALUES(`status`), `ordering`=VALUES(`ordering`)",
                    $r['code'], $r['name'], $status, $ordering
                );
                jssupportticket::$_db->query($jsst_query);
            }
        }

        if (!empty($json['metadata']['languages'])) {
            foreach ($json['metadata']['languages'] as $r) {
                $status = (!isset($r['status']) || $r['status']) ? 1 : 0;
                $ordering = $r['ordering'] ?? 9999;
                $jsst_query = jssupportticket::$_db->prepare(
                    "INSERT INTO `" . $prefix . "zywrap_languages` (`code`, `name`, `status`, `ordering`)
                               VALUES (%s, %s, %d, %d)
                               ON DUPLICATE KEY UPDATE `name`=VALUES(`name`), `status`=VALUES(`status`), `ordering`=VALUES(`ordering`)",
                    $r['code'], $r['name'], $status, $ordering
                );
                jssupportticket::$_db->query($jsst_query);
            }
        }

        if (!empty($json['metadata']['aiModels'])) {
            foreach ($json['metadata']['aiModels'] as $r) {
                $status = (!isset($r['status']) || $r['status']) ? 1 : 0;
                $ordering = $r['displayOrder'] ?? $r['ordering'] ?? 9999;
                $jsst_query = jssupportticket::$_db->prepare(
                    "INSERT INTO `" . $prefix . "zywrap_ai_models` (`code`, `name`, `status`, `ordering`)
                               VALUES (%s, %s, %d, %d)
                               ON DUPLICATE KEY UPDATE `name`=VALUES(`name`), `status`=VALUES(`status`), `ordering`=VALUES(`ordering`)",
                    $r['code'], $r['name'], $status, $ordering
                );
                jssupportticket::$_db->query($jsst_query);
            }
        }

        if (!empty($json['metadata']['templates'])) {
            foreach ($json['metadata']['templates'] as $type => $items) {
                foreach ($items as $item) {
                    $status = (!isset($item['status']) || $item['status']) ? 1 : 0;
                    $name = $item['label'] ?? $item['name'] ?? '';
                    $jsst_query = jssupportticket::$_db->prepare(
                        "INSERT INTO `" . $prefix . "zywrap_block_templates` (`type`, `code`, `name`, `status`)
                                   VALUES (%s, %s, %s, %d)
                                   ON DUPLICATE KEY UPDATE `name`=VALUES(`name`), `status`=VALUES(`status`)",
                        $type, $item['code'], $name, $status
                    );
                    jssupportticket::$_db->query($jsst_query);
                }
            }
        }

        if (!empty($json['useCases']['upserts'])) {
            foreach ($json['useCases']['upserts'] as $uc) {
                $schemaJson = !empty($uc['schema']) ? wp_json_encode($uc['schema']) : null;
                $status = (!isset($uc['status']) || $uc['status']) ? 1 : 0;
                $ordering = $uc['displayOrder'] ?? $uc['ordering'] ?? 9999;
                $jsst_query = jssupportticket::$_db->prepare(
                    "INSERT INTO `" . $prefix . "zywrap_use_cases` (`code`, `name`, `description`, `category_code`, `schema_data`, `status`, `ordering`)
                               VALUES (%s, %s, %s, %s, %s, %d, %d)
                               ON DUPLICATE KEY UPDATE `name`=VALUES(`name`), `description`=VALUES(`description`), `category_code`=VALUES(`category_code`), `schema_data`=VALUES(`schema_data`), `status`=VALUES(`status`), `ordering`=VALUES(`ordering`)",
                    $uc['code'], $uc['name'], ($uc['description'] ?? ''), ($uc['categoryCode'] ?? ''), $schemaJson, $status, $ordering
                );
                jssupportticket::$_db->query($jsst_query);
            }
        }

        if (!empty($json['useCases']['deletes'])) {
            foreach ($json['useCases']['deletes'] as $code) {
                $jsst_query = jssupportticket::$_db->prepare("DELETE FROM `" . $prefix . "zywrap_use_cases` WHERE `code` = %s", $code);
                jssupportticket::$_db->query($jsst_query);
            }
        }

        if (!empty($json['wrappers']['upserts'])) {
            foreach ($json['wrappers']['upserts'] as $w) {
                $featured = !empty($w['featured'] ?? $w['isFeatured']) ? 1 : 0;
                $base = !empty($w['base'] ?? $w['isBaseWrapper']) ? 1 : 0;
                $status = (!isset($w['status']) || $w['status']) ? 1 : 0;
                $ordering = $w['displayOrder'] ?? $w['ordering'] ?? 9999;
                $jsst_query = jssupportticket::$_db->prepare(
                    "INSERT INTO `" . $prefix . "zywrap_wrappers` (`code`, `name`, `description`, `use_case_code`, `featured`, `base`, `status`, `ordering`)
                               VALUES (%s, %s, %s, %s, %d, %d, %d, %d)
                               ON DUPLICATE KEY UPDATE `name`=VALUES(`name`), `description`=VALUES(`description`), `use_case_code`=VALUES(`use_case_code`), `featured`=VALUES(`featured`), `base`=VALUES(`base`), `status`=VALUES(`status`), `ordering`=VALUES(`ordering`)",
                    $w['code'], $w['name'], ($w['description'] ?? ''), ($w['useCaseCode'] ?? $w['categoryCode'] ?? ''), $featured, $base, $status, $ordering
                );
                jssupportticket::$_db->query($jsst_query);
            }
        }

        if (!empty($json['wrappers']['deletes'])) {
            foreach ($json['wrappers']['deletes'] as $code) {
                $jsst_query = jssupportticket::$_db->prepare("DELETE FROM `" . $prefix . "zywrap_wrappers` WHERE `code` = %s", $code);
                jssupportticket::$_db->query($jsst_query);
            }
        }
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
    }


    private function extract_tabular($tabularData) {
        if (empty($tabularData['cols']) || empty($tabularData['data'])) return array();
        $cols = $tabularData['cols'];
        $result = array();
        foreach ($tabularData['data'] as $row) {
            $result[] = array_combine($cols, $row);
        }
        return $result;
    }

    private function log_usage($body_json, $wrapper_code, $latency_ms) {
        $usage = isset($body_json['usage']) ? $body_json['usage'] : array();
        $cost = isset($body_json['cost']) ? $body_json['cost'] : array();
        
        $jsst_query = jssupportticket::$_db->prepare(
            "INSERT INTO `" . jssupportticket::$_db->prefix . "js_ticket_zywrap_usage_logs` (
            `trace_id`, `wrapper_code`, `model_code`, `prompt_tokens`, `completion_tokens`, `total_tokens`, `credits_used`, `latency_ms`, `created_at`
        ) VALUES (
            %s, %s, %s, %d, %d, %d, %f, %d, %s
        )",
            ($body_json['id'] ?? ''),
            $wrapper_code,
            ($body_json['model'] ?? ''),
            ($usage['prompt_tokens'] ?? 0),
            ($usage['completion_tokens'] ?? 0),
            ($usage['total_tokens'] ?? 0),
            ($cost['credits_used'] ?? 0),
            $latency_ms,
            current_time('mysql', 1)
        );
        jssupportticket::$_db->query($jsst_query);
    }
    /**
     * Fetch all active AI Wrappers grouped by Category
     */
    /**
     * Fetch ONLY Use Cases for Customer Support
     */
    function getSupportUseCases() {
        $prefix = jssupportticket::$_db->prefix . "js_ticket_";
        $jsst_query = "SELECT code, name FROM `" . $prefix . "zywrap_use_cases` 
                       WHERE category_code = 'customer_support_replies' AND status = 1 
                       ORDER BY ordering ASC, name ASC";
                          
        $jsst_results = jssupportticket::$_db->get_results($jsst_query);
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        return $jsst_results;
    }

    /**
     * Fetch Wrappers (Base + 8 Variations) for a specific Use Case
     */
    function getWrappersByUseCase($use_case_code) {
        $prefix = jssupportticket::$_db->prefix . "js_ticket_";
        $jsst_query = jssupportticket::$_db->prepare("SELECT code, name, base FROM `" . $prefix . "zywrap_wrappers`
                       WHERE use_case_code = %s AND status = 1
                       ORDER BY base DESC, ordering ASC", $use_case_code); // Base wrapper shows first
                          
        $jsst_results = jssupportticket::$_db->get_results($jsst_query);
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        return $jsst_results;
    }

    /**
     * Fetch all active Tones from Block Templates
     */
    function getDynamicTones() {
        $prefix = jssupportticket::$_db->prefix . "js_ticket_";
        
        $jsst_query = "SELECT code, name FROM `" . $prefix . "zywrap_block_templates` 
                  WHERE type = 'tones' AND status = 1 
                  ORDER BY name ASC";
                          
        $jsst_results = jssupportticket::$_db->get_results($jsst_query);
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        return $jsst_results;
    }

    static function ajaxGetWrappers() {
        $jsst_nonce = JSSTrequest::getVar('_wpnonce');
        if (!wp_verify_nonce($jsst_nonce, 'zywrap_ajax_action')) {
            wp_send_json_error(array('message' => __('Security check Failed', 'js-support-ticket')));
        }

        // SECURITY: ONLY ADMINISTRATORS CAN ACCESS
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Security Error: Unauthorized access. Administrators only.', 'js-support-ticket')));
            return;
        }

        $use_case_code = JSSTrequest::getVar('use_case_code');
        $ticket_id = absint( JSSTrequest::getVar('ticket_id') ); // We now receive the Ticket ID

        $model_instance = new self();
        $wrappers = $model_instance->getWrappersByUseCase($use_case_code);

        $prefix = jssupportticket::$_db->prefix . "js_ticket_";
        $jsst_query = jssupportticket::$_db->prepare("SELECT schema_data FROM `" . $prefix . "zywrap_use_cases` WHERE code = %s", $use_case_code);
        $schema_json = jssupportticket::$_db->get_var($jsst_query);
        $schema = !empty($schema_json) ? json_decode($schema_json, true) : null;

        // Fetch Clean Ticket Data from PHP
        $ticketData = $model_instance->getTicketContext($ticket_id);

        // Native WP JSON sender automatically sets secure headers (no parse errors)
        wp_send_json_success(array(
            'wrappers' => $wrappers,
            'schema' => $schema,
            'ticketData' => $ticketData
        ));
    }

    // --- 3. UPGRADED: Uses native wp_send_json & Zywrap Stream Parser ---
    function generateReply() {
        // 1. Verify Nonce Securely
        $jsst_nonce = JSSTrequest::getVar('_wpnonce');
        if (!wp_verify_nonce($jsst_nonce, 'zywrap_ajax_action')) {
            wp_send_json_error(array('message' => __('Security check Failed', 'js-support-ticket')));
        }

        // SECURITY: ONLY ADMINISTRATORS CAN ACCESS
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Security Error: Unauthorized access. Administrators only.', 'js-support-ticket')));
            return;
        }

        $api_key = JSSTaiengine::apiKey('zywrap');
        if (empty($api_key)) {
            wp_send_json_error(array('message' => __('API Key is missing.', 'js-support-ticket')));
        }
        if (!self::usable()) {
            wp_send_json_error(array('message' => __('Zywrap is not the AI engine in use, so nothing was sent.', 'js-support-ticket')));
        }

        // 2. Fetch parameters directly from $_POST to bypass JSST framework stripping
        $wrapper_code = sanitize_text_field(JSSTrequest::getVar('wrapper_code'));
        $prompt       = sanitize_textarea_field(JSSTrequest::getVar('prompt'));
        $model_code   = sanitize_text_field(JSSTrequest::getVar('model_code')); 
        $tone         = sanitize_text_field(JSSTrequest::getVar('tone'));
        $language     = sanitize_text_field(JSSTrequest::getVar('language'));
        
        if (empty($wrapper_code)) {
            wp_send_json_error(array('message' => __('Please select an AI action.', 'js-support-ticket')));
        }

        // 3. Process Dynamic Variables securely
        $variables_json = wp_unslash(JSSTrequest::getVar('variables', '{}'));
        $variables = json_decode($variables_json, true);
        if (!is_array($variables)) { $variables = array(); }

        $sanitized_vars = array();
        foreach ($variables as $k => $v) {
            $sanitized_vars[sanitize_text_field($k)] = sanitize_textarea_field($v);
        }

        /* The same scrub JSSTaiengine applies to everything it sends. This
           window posts to the vendor itself, and the variables carry the ticket
           thread, so skipping it here sent the very text the scrub exists for. */
        if (class_exists('JSSTaipolicy')) {
            $prompt = JSSTaipolicy::redact($prompt);
            foreach ($sanitized_vars as $k => $v) {
                $sanitized_vars[$k] = JSSTaipolicy::redact($v);
            }
        }

        // 4. Build Payload exactly matching the Zywrap SDK Docs
        $body = array(
            'wrapperCodes' => array($wrapper_code),
            'source'       => 'js-support-ticket'
        );

        if (!empty($prompt)) {
            $body['prompt'] = $prompt; // The Agent's Extra Instructions
        }
        if (!empty($model_code)) {
            $body['model'] = $model_code;
        }
        if (!empty($tone)) {
            $body['toneCode'] = $tone;
        }
        if (!empty($language)) {
            $body['language'] = $language;
        }
        if (!empty($sanitized_vars)) {
            $body['variables'] = (object)$sanitized_vars;
        }

        
        // (Optional) Catch any other advanced overrides if added to the UI later
        $overrides = ['styleCode', 'formatCode', 'complexityCode', 'lengthCode', 'audienceCode', 'responseGoalCode', 'outputCode'];
        foreach ($overrides as $override) {
            $val = JSSTrequest::getVar($override);
            if (!empty($val)) { $body[$override] = sanitize_text_field($val); }
        }
        
        /* The master switch reaches here too. (Roadmap 4.0-AI-04, 6.0-AI-01)
           This screen predates the policy and called the proxy directly, so
           before this it was the one AI path in the product that a site could
           not switch off - which is exactly the failure a kill switch exists to
           prevent, and it is worth stating plainly rather than fixing quietly. */
        if (class_exists('JSSTaipolicy') && !JSSTaipolicy::allows(JSSTaipolicy::LANE_HOSTED)) {
            wp_send_json_error(array('message' => JSSTaipolicy::explain(JSSTaipolicy::LANE_HOSTED)['detail']));
        }

        /* The budget reaches here too, and it has to be asked before the
           request rather than after it: this screen posts to the vendor itself
           rather than through JSSTaiengine, so the meter that wraps every other
           call in the product does not see it. (Roadmap 6.0-AI-07) */
        if (class_exists('JSSTaiusage')) {
            $jsst_meter = array(
                'engine' => 'zywrap', 'model' => $model_code, 'lane' => 'hosted',
                'funded' => JSSTaiusage::FUNDED_PLAN, 'feature' => 'reply',
                'ticket' => absint(JSSTrequest::getVar('ticket_id')),
            );
            $jsst_allowed = JSSTaiusage::guard($jsst_meter);
            if ($jsst_allowed['state'] !== 'ok') {
                wp_send_json_error(array('message' => $jsst_allowed['detail']));
            }
        }

        // 5. Execute API Call
        $api_url = 'https://api.zywrap.com/v1/proxy';
        $start_time = microtime(true);
        
        $response = wp_remote_post($api_url, array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_key, 
                'Content-Type'  => 'application/json'
            ),
            'body'      => wp_json_encode($body),
            'timeout'   => 60, // Somebody is waiting for this answer.
            'sslverify' => true,
        ));
        $latency_ms = round((microtime(true) - $start_time) * 1000);

        if (is_wp_error($response)) {
            wp_send_json_error(array('message' => __('Connection Error: ', 'js-support-ticket') . $response->get_error_message()));
        }

        $http_code = wp_remote_retrieve_response_code($response);
        $raw_response = wp_remote_retrieve_body($response);

        $body_json = $this->parseEngineResponse($raw_response);

        /* Recorded whichever way it went. A request that was charged for and
           then returned an error is exactly the spend nobody can otherwise
           account for, so the failures are on the meter too. */
        if (class_exists('JSSTaiusage')) {
            $jsst_usage = (is_array($body_json) && isset($body_json['usage'])) ? $body_json['usage'] : array();
            $jsst_meter['ms']    = (int) $latency_ms;
            $jsst_meter['model'] = isset($body_json['model']) ? (string) $body_json['model'] : $model_code;
            // No counts in the response = "unknown" on the meter, not zero.
            JSSTaiusage::record($jsst_meter, array_merge(array(
                'ok'        => ($http_code === 200 && $body_json && isset($body_json['output'])),
                'error'     => (is_array($body_json) && isset($body_json['error']) && is_string($body_json['error']))
                    ? $body_json['error'] : '',
            ), self::usageFrom($body_json)));
        }

        // 7. Output Handling
        if ($http_code === 200 && $body_json && isset($body_json['output'])) {
            $this->log_usage($body_json, $wrapper_code, $latency_ms);
            wp_send_json_success(array('output' => $body_json['output']));
        } else {
            $error_msg = __('Unknown API Error', 'js-support-ticket');
            if ($body_json && isset($body_json['error'])) {
                $error_msg = is_string($body_json['error']) ? $body_json['error'] : wp_json_encode($body_json['error']);
            } elseif ($body_json && isset($body_json['message'])) {
                $error_msg = $body_json['message'];
            } elseif (!$body_json && !empty($raw_response)) {
                $error_msg = __('Parse Error:', 'js-support-ticket') . ' ' . substr(wp_strip_all_tags($raw_response), 0, 150);
            }
            wp_send_json_error(array('message' => $error_msg));
        }
    }
    /**
     * Fetch all active AI Models
     */
    function getDynamicModels() {
        $prefix = jssupportticket::$_db->prefix . "js_ticket_";
        $jsst_query = "SELECT code, name FROM `" . $prefix . "zywrap_ai_models` 
                       WHERE status = 1 
                       ORDER BY ordering ASC, name ASC";
                          
        $jsst_results = jssupportticket::$_db->get_results($jsst_query);
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        return $jsst_results;
    }

    // --- 1. NEW: Fetch pure ticket data directly from the DB ---
    // --- 1. NEW: Fetch pure ticket data directly from the DB ---
    function getTicketContext($ticket_id) {
        if (!$ticket_id) {
            return array('subject' => '', 'initialMsg' => '', 'fullThread' => '', 'latestCustomerMsg' => '');
        }

        $prefix = jssupportticket::$_db->prefix . "js_ticket_";

        // Fetch Main Ticket
        $jsst_query = jssupportticket::$_db->prepare("SELECT subject, message, uid FROM `{$prefix}tickets` WHERE id = %d", $ticket_id);
        $ticket = jssupportticket::$_db->get_row($jsst_query);
        if (!$ticket) {
            return array('subject' => '', 'initialMsg' => '', 'fullThread' => '', 'latestCustomerMsg' => '');
        }

        $subject = wp_strip_all_tags(strip_shortcodes($ticket->subject));
        $initialMsg = wp_strip_all_tags(strip_shortcodes($ticket->message));
        $latestCustomerMsg = $initialMsg;

        $history = "CUSTOMER (Initial Issue):\n" . $initialMsg . "\n\n";

        // The column name in js_ticket_replies is 'message', not 'reply'
        $jsst_query = jssupportticket::$_db->prepare("SELECT message, uid FROM `{$prefix}replies` WHERE ticketid = %d ORDER BY created ASC", $ticket_id);
        $replies = jssupportticket::$_db->get_results($jsst_query);

        if (!empty($replies)) {
            foreach ($replies as $reply) {
                // FIX: Use $reply->message instead of $reply->reply
                $clean_reply = wp_strip_all_tags(strip_shortcodes($reply->message));
                
                // If reply UID matches ticket UID, it is the Customer. Otherwise, Support.
                if ($reply->uid == $ticket->uid) {
                    $author = "CUSTOMER";
                    if (!empty($clean_reply)) {
                        $latestCustomerMsg = $clean_reply; // Track absolute latest
                    }
                } else {
                    $author = "SUPPORT AGENT";
                }

                if (!empty($clean_reply)) {
                    $history .= "--- " . $author . " ---\n" . $clean_reply . "\n\n";
                }
            }
        }

        return array(
            'subject' => $subject,
            'initialMsg' => $initialMsg,
            'fullThread' => trim($history),
            'latestCustomerMsg' => $latestCustomerMsg
        );
    }

    function saveSettings() {
        $jsst_nonce = JSSTrequest::getVar('_wpnonce');
        if (!wp_verify_nonce($jsst_nonce, 'zywrap_ajax_action')) {
            wp_send_json_error(array('message' => __('Security check Failed', 'js-support-ticket')));
        }

        // Changes the site's AI key, so administrators only - as saveApiKey() is.
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Security Error: Unauthorized access. Administrators only.', 'js-support-ticket')));
        }

        $api_key = sanitize_text_field(JSSTrequest::getVar('api_key'));
        $default_model = sanitize_text_field(JSSTrequest::getVar('default_model'));
        $default_lang = sanitize_text_field(JSSTrequest::getVar('default_lang', 'English'));

        // Empty means "keep the stored key", never "delete it" (saveKey() rule).
        JSSTaiengine::saveKey('zywrap', $api_key);
        update_option('jsst_zywrap_default_model', $default_model);
        delete_transient('jsst_zywrap_model_gone');
        update_option('jsst_zywrap_default_lang', $default_lang);

        wp_send_json_success(array('message' => __('Global AI Settings saved successfully.', 'js-support-ticket')));
    }

    // =========================================================
    // ZYWRAP LOGS & ERRORS PAGES (MODEL)
    // =========================================================

    function getLogs() {
        // Filter variables
        $jsst_trace_id = isset(jssupportticket::$_search['zywrap_logs']) ? jssupportticket::$_search['zywrap_logs']['trace_id'] : '';
        $jsst_pagesize = isset(jssupportticket::$_search['zywrap_logs']) ? jssupportticket::$_search['zywrap_logs']['pagesize'] : 20;

        $jsst_trace_id = jssupportticket::parseSpaces($jsst_trace_id);
        $jsst_inquery = "";
        if ($jsst_trace_id != null) {
            $jsst_inquery .= jssupportticket::$_db->prepare(" WHERE trace_id LIKE %s", '%'.$jsst_trace_id.'%');
        }

        jssupportticket::$jsst_data['filter']['trace_id'] = $jsst_trace_id;
        jssupportticket::$jsst_data['filter']['pagesize'] = $jsst_pagesize;

        // Pagination Limit
        if ($jsst_pagesize) {
            JSSTpagination::setLimit($jsst_pagesize);
        }

        // Get Total Count for Pagination
        $jsst_query = "SELECT COUNT(`id`) FROM `" . jssupportticket::$_db->prefix . "js_ticket_zywrap_usage_logs`";
        $jsst_query .= $jsst_inquery;
        $jsst_total = jssupportticket::$_db->get_var($jsst_query);
        
        jssupportticket::$jsst_data['total'] = $jsst_total;
        jssupportticket::$jsst_data[1] = JSSTpagination::getPagination($jsst_total, 'zywrap_logs');

        // Get Paginated Data
        $jsst_query = "SELECT * FROM `" . jssupportticket::$_db->prefix . "js_ticket_zywrap_usage_logs`";
        $jsst_query .= $jsst_inquery;
        $jsst_query .= " ORDER BY id DESC LIMIT " . JSSTpagination::getOffset() . ", " . JSSTpagination::getLimit();
        
        jssupportticket::$jsst_data[0] = jssupportticket::$_db->get_results($jsst_query);
        
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        return;
    }

    function getErrors() {
        // Filter variables (Only pagesize needed for errors usually)
        $jsst_pagesize = isset(jssupportticket::$_search['zywrap_errors']) ? jssupportticket::$_search['zywrap_errors']['pagesize'] : 20;
        jssupportticket::$jsst_data['filter']['pagesize'] = $jsst_pagesize;

        if ($jsst_pagesize) {
            JSSTpagination::setLimit($jsst_pagesize);
        }

        // Force query to only show errors
        $jsst_inquery = " WHERE status = 'error'";

        $jsst_query = "SELECT COUNT(`id`) FROM `" . jssupportticket::$_db->prefix . "js_ticket_zywrap_usage_logs`";
        $jsst_query .= $jsst_inquery;
        $jsst_total = jssupportticket::$_db->get_var($jsst_query);
        
        jssupportticket::$jsst_data['total'] = $jsst_total;
        jssupportticket::$jsst_data[1] = JSSTpagination::getPagination($jsst_total, 'zywrap_errors');

        $jsst_query = "SELECT * FROM `" . jssupportticket::$_db->prefix . "js_ticket_zywrap_usage_logs`";
        $jsst_query .= $jsst_inquery;
        $jsst_query .= " ORDER BY id DESC LIMIT " . JSSTpagination::getOffset() . ", " . JSSTpagination::getLimit();
        
        jssupportticket::$jsst_data[0] = jssupportticket::$_db->get_results($jsst_query);
        
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        return;
    }

    function deleteLog($jsst_id) {
        if (!is_numeric($jsst_id)) return false;

        $jsst_query = jssupportticket::$_db->prepare("DELETE FROM `" . jssupportticket::$_db->prefix . "js_ticket_zywrap_usage_logs` WHERE id = %d", $jsst_id);
        jssupportticket::$_db->query($jsst_query);

        if (jssupportticket::$_db->last_error == null) {
            JSSTmessage::setMessage(esc_html(__('Log deleted successfully.', 'js-support-ticket')), 'updated');
        } else {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
            JSSTmessage::setMessage(esc_html(__('Failed to delete log.', 'js-support-ticket')), 'error');
        }
        return;
    }

    // Required for the native Search/Filter functionality to work
    function getAdminZywrapSearchFormData() {
        $jsst_search_array = array();
        $jsst_layout = JSSTrequest::getVar('jstlay'); // e.g., 'logs' or 'errors'
        
        if ($jsst_layout == 'logs') {
            $jsst_search_array['trace_id'] = jssupportticketphplib::JSST_addslashes(jssupportticketphplib::JSST_trim(JSSTrequest::getVar('trace_id')));
        }
        $jsst_search_array['pagesize'] = absint(JSSTrequest::getVar('pagesize'));
        return $jsst_search_array;
    }

    // =========================================================
    // ADVANCED PLAYGROUND (AJAX ENDPOINTS)
    // =========================================================

    function pgGetCategories() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Security Error: Unauthorized access. Administrators only.', 'js-support-ticket')));
            return;
        }
        $jsst_query = "SELECT code, name FROM `" . jssupportticket::$_db->prefix . "js_ticket_zywrap_categories` WHERE status = 1 ORDER BY ordering ASC";
        $jsst_results = jssupportticket::$_db->get_results($jsst_query);
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        wp_send_json($jsst_results);
    }

    function pgGetUseCases() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Security Error: Unauthorized access. Administrators only.', 'js-support-ticket')));
            return;
        }
        $cat = sanitize_text_field(JSSTrequest::getVar('category'));
        $jsst_query = jssupportticket::$_db->prepare("SELECT code, name FROM `" . jssupportticket::$_db->prefix . "js_ticket_zywrap_use_cases` WHERE category_code = %s AND status = 1 ORDER BY ordering ASC", $cat);
        $jsst_results = jssupportticket::$_db->get_results($jsst_query);
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        wp_send_json($jsst_results);
    }

    function pgGetWrappers() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Security Error: Unauthorized access. Administrators only.', 'js-support-ticket')));
            return;
        }
        $uc = sanitize_text_field(JSSTrequest::getVar('usecase'));
        $jsst_query = jssupportticket::$_db->prepare("SELECT code, name, featured, base FROM `" . jssupportticket::$_db->prefix . "js_ticket_zywrap_wrappers` WHERE use_case_code = %s AND status = 1 ORDER BY ordering ASC", $uc);
        $jsst_results = jssupportticket::$_db->get_results($jsst_query);
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        wp_send_json($jsst_results);
    }

    function pgGetSchema() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Security Error: Unauthorized access. Administrators only.', 'js-support-ticket')));
            return;
        }
        $w = sanitize_text_field(JSSTrequest::getVar('wrapper'));
        $jsst_query = jssupportticket::$_db->prepare("SELECT uc.schema_data FROM `" . jssupportticket::$_db->prefix . "js_ticket_zywrap_use_cases` uc JOIN `" . jssupportticket::$_db->prefix . "js_ticket_zywrap_wrappers` w ON w.use_case_code = uc.code WHERE w.code = %s", $w);
        $res = jssupportticket::$_db->get_var($jsst_query);
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        wp_send_json($res ? json_decode($res, true) : null);
    }

    function pgGetLanguages() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Security Error: Unauthorized access. Administrators only.', 'js-support-ticket')));
            return;
        }
        $jsst_query = "SELECT code, name FROM `" . jssupportticket::$_db->prefix . "js_ticket_zywrap_languages` WHERE status = 1 ORDER BY ordering ASC";
        $jsst_results = jssupportticket::$_db->get_results($jsst_query);
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        wp_send_json($jsst_results);
    }

    function pgGetModels() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Security Error: Unauthorized access. Administrators only.', 'js-support-ticket')));
            return;
        }
        $jsst_query = "SELECT code, name FROM `" . jssupportticket::$_db->prefix . "js_ticket_zywrap_ai_models` WHERE status = 1 ORDER BY ordering ASC";
        $jsst_results = jssupportticket::$_db->get_results($jsst_query);
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        wp_send_json($jsst_results);
    }

    function pgGetBlockTemplates() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Security Error: Unauthorized access. Administrators only.', 'js-support-ticket')));
            return;
        }
        $jsst_query = "SELECT type, code, name FROM `" . jssupportticket::$_db->prefix . "js_ticket_zywrap_block_templates` WHERE status = 1 ORDER BY type, name ASC";
        $res = jssupportticket::$_db->get_results($jsst_query);
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        $grouped = [];
        if ($res) {
            foreach ($res as $r) { $grouped[$r->type][] = ['code' => $r->code, 'name' => $r->name]; }
        }
        wp_send_json($grouped);
    }

    function pgExecute() {
        $jsst_nonce = JSSTrequest::getVar('_wpnonce');
        if (!wp_verify_nonce($jsst_nonce, 'zywrap_ajax_action')) wp_send_json_error(['message' => __('Security check Failed', 'js-support-ticket')]);

        // SECURITY: ONLY ADMINISTRATORS CAN ACCESS
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Security Error: Unauthorized access. Administrators only.', 'js-support-ticket')));
            return;
        }

        $apiKey = JSSTaiengine::apiKey('zywrap');
        if (empty($apiKey)) wp_send_json_error(['message' => __('API Key is not configured.', 'js-support-ticket')]);
        // The same answer the reply window gives: Zywrap chosen and allowed.
        if (!self::usable()) {
            wp_send_json_error(array('message' => __('Zywrap is not the AI engine in use, so nothing was sent.', 'js-support-ticket')));
        }

        $model = sanitize_text_field(JSSTrequest::getVar('model'));
        $wrapperCode = sanitize_text_field(JSSTrequest::getVar('wrapperCode'));

        $prompt = wp_unslash(JSSTrequest::getVar('prompt'));
        $language = sanitize_text_field(JSSTrequest::getVar('language'));

        $variables = json_decode(wp_unslash(JSSTrequest::getVar('variables', '[]')), true);
        $overrides = json_decode(wp_unslash(JSSTrequest::getVar('overrides', '[]')), true);

        /* Scrubbed like everything JSSTaiengine sends: text pasted into the
           Prompt Lab is as likely to hold a customer's details as a ticket. */
        if (class_exists('JSSTaipolicy')) {
            // The overrides are merged last, so they must not carry the text back in unscrubbed.
            if (is_array($overrides)) {
                unset($overrides['prompt'], $overrides['variables']);
            }
            $prompt = JSSTaipolicy::redact($prompt);
            if (is_array($variables)) {
                array_walk_recursive($variables, function (&$jsst_value) {
                    if (is_string($jsst_value)) {
                        $jsst_value = JSSTaipolicy::redact($jsst_value);
                    }
                });
            }
        }

        $payloadData = [
            'wrapperCodes' => [$wrapperCode], 
            'source' => 'js-support-ticket-playground'
        ];
        
        if (!empty($model)) $payloadData['model'] = $model;
        if (!empty($prompt)) $payloadData['prompt'] = $prompt;
        if (!empty($variables)) $payloadData['variables'] = $variables;
        if (!empty($language)) $payloadData['language'] = $language;
        if (!empty($overrides)) $payloadData = array_merge($payloadData, $overrides);

        /* The Prompt Lab is an administrator experimenting, not a customer's
           ticket being answered - but it still posts text to somebody else's
           server, so it answers to the same switch as everything else. */
        if (class_exists('JSSTaipolicy') && !JSSTaipolicy::allows(JSSTaipolicy::LANE_HOSTED)) {
            wp_send_json_error(array('message' => JSSTaipolicy::explain(JSSTaipolicy::LANE_HOSTED)['detail']));
        }

        /* Same meter, same reason as the reply modal above: the Prompt Lab
           posts to the vendor itself, so the budget has to be asked here or it
           is not asked at all. (Roadmap 6.0-AI-07) */
        if (class_exists('JSSTaiusage')) {
            $jsst_meter = array(
                'engine' => 'zywrap', 'model' => $model, 'lane' => 'hosted',
                'funded' => JSSTaiusage::FUNDED_PLAN, 'feature' => 'playground', 'ticket' => 0,
            );
            $jsst_allowed = JSSTaiusage::guard($jsst_meter);
            if ($jsst_allowed['state'] !== 'ok') {
                wp_send_json_error(array('message' => $jsst_allowed['detail']));
            }
        }

        $startTime = microtime(true);
        $response = wp_remote_post('https://api.zywrap.com/v1/proxy', [
            'timeout' => 60, // Somebody is waiting for this answer.
            'sslverify' => true,
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $apiKey,
            ],
            'body' => wp_json_encode($payloadData),
        ]);

        $latencyMs = round((microtime(true) - $startTime) * 1000);

        // --- IMPROVED ERROR CATCHING & PARSING ---
        if (is_wp_error($response)) {
            if (class_exists('JSSTaiusage')) {
                $jsst_meter['ms'] = (int) $latencyMs;
                JSSTaiusage::record($jsst_meter, array('ok' => false, 'error' => $response->get_error_message()));
            }
            wp_send_json_error(['message' => __('Server Connection Error: ', 'js-support-ticket') . $response->get_error_message()]);
        }

        $rawResponse = wp_remote_retrieve_body($response);
        $httpCode = wp_remote_retrieve_response_code($response);

        $finalJson = null;
        $responseData = null;

        // 1. Check if the API threw a direct JSON error (e.g. 400 Bad Request)
        $directJson = json_decode($rawResponse, true);
        if ($directJson !== null && isset($directJson['error'])) {
            $responseData = $directJson;
        } else {
            // 2. Parse it as a successful Data Stream (SSE)
            foreach (explode("\n", $rawResponse) as $line) {
                $line = trim($line);
                if (strpos($line, 'data: ') === 0) {
                    $data = json_decode(substr($line, 6), true);
                    if ($data && (isset($data['output']) || isset($data['error']))) {
                        $responseData = $data;
                    }
                }
            }
        }

        // Determine actual status
        $status = ($httpCode === 200 && $responseData && !isset($responseData['error'])) ? 'success' : 'error';
        
        // Extract the exact error message if it failed
        $errorMessage = null;
        if ($status === 'error') {
            if (isset($responseData['error'])) {
                $errorMessage = is_array($responseData['error']) ? json_encode($responseData['error']) : $responseData['error'];
            } else {
                // WordPress standard: Use wp_strip_all_tags instead of strip_tags
                // Also adjusted concatenation to avoid potential translation placeholder issues later
                $errorMessage = __('API Error (HTTP ', 'js-support-ticket') . $httpCode . '): ' . substr(wp_strip_all_tags($rawResponse), 0, 200);
            }
        }

        /* On the product's own meter as well as Zywrap's, and both outcomes.
           (Roadmap 6.0-AI-07) */
        if (class_exists('JSSTaiusage')) {
            $jsst_meter['ms']    = (int) $latencyMs;
            $jsst_meter['model'] = isset($responseData['model']) ? (string) $responseData['model'] : $model;
            JSSTaiusage::record($jsst_meter, array_merge(array(
                'ok'        => ($status === 'success'),
                'error'     => (string) $errorMessage,
            ), self::usageFrom(isset($responseData) ? $responseData : array())));
        }

        // --- LOG USAGE ---
        try {
            $jsst_query = jssupportticket::$_db->prepare(
                "INSERT INTO `" . jssupportticket::$_db->prefix . "js_ticket_zywrap_usage_logs` (
                trace_id, wrapper_code, model_code, prompt_tokens, completion_tokens, total_tokens, credits_used, latency_ms, status, error_message, created_at
            ) VALUES (
                %s, %s, %s, %d, %d, %d, %f, %d, %s, %s, %s
            )",
                ($responseData['id'] ?? null),
                $wrapperCode,
                ($model ?: 'default'),
                ($responseData['usage']['prompt_tokens'] ?? 0),
                ($responseData['usage']['completion_tokens'] ?? 0),
                ($responseData['usage']['total_tokens'] ?? 0),
                ($responseData['cost']['credits_used'] ?? 0),
                $latencyMs,
                $status,
                $errorMessage,
                current_time('mysql')
            );
            jssupportticket::$_db->query($jsst_query);
        } catch (Exception $e) {}

        // --- RESPOND TO FRONTEND ---
        if ($status === 'success') {
            wp_send_json_success($responseData);
        } else {
            wp_send_json_error(['message' => $errorMessage]);
        }
    }
    
    // =========================================================
    // ZYWRAP MAIN DASHBOARD (MODEL)
    // =========================================================
    function getDashboardStats() {
        $prefix = jssupportticket::$_db->prefix . "js_ticket_";
        
        $dashboard_data = array(
            'api_key'     => JSSTaiengine::apiKey('zywrap'),
            'last_sync'   => get_option('jsst_zywrap_last_sync'),
            'total_reqs'  => 0,
            'total_toks'  => 0,
            'total_errs'  => 0,
            'recent_logs' => array()
        );

        try {
            // Aggregate stats
            $jsst_query = "SELECT COUNT(*) as total_reqs, SUM(total_tokens) as total_toks, SUM(CASE WHEN status='error' THEN 1 ELSE 0 END) as errors FROM `{$prefix}zywrap_usage_logs`";
            $stats = jssupportticket::$_db->get_row($jsst_query);
            
            if ($stats) {
                $dashboard_data['total_reqs'] = (int) $stats->total_reqs;
                $dashboard_data['total_toks'] = (int) $stats->total_toks;
                $dashboard_data['total_errs'] = (int) $stats->errors;
            }
            
            // Recent logs
            $jsst_query = "SELECT * FROM `{$prefix}zywrap_usage_logs` ORDER BY id DESC LIMIT 10";
            $dashboard_data['recent_logs'] = jssupportticket::$_db->get_results($jsst_query);
            
        } catch (Exception $e) {
            // Fail gracefully if table doesn't exist yet
        }

        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }

        // Pass data to the View
        jssupportticket::$jsst_data['dashboard_stats'] = $dashboard_data;
    }

    /**
     * Call the Zywrap AI Engine for RAG / Instant Deflection
     *
     * @param string $api_key The Zywrap API key.
     * @param array  $payload The payload containing 'wrapper_code' and 'prompt'.
     * @return string|false The AI output string on success, false on failure.
    */
    /**
     * Read a Zywrap proxy response, whichever shape it arrives in.
     *
     * The proxy answers with one JSON object ({"output": ...} or
     * {"error": ...}); older SDK builds streamed it as server-sent "data: "
     * lines. Both are accepted, plain JSON first. Reading only the streamed
     * form made every call look empty and every AI feature fail silently.
     *
     * @return array|null the decoded object, or null when neither shape fits
     */
    /** Why the last callZywrapEngine() returned false, for the caller to show. */
    public $jsst_lasterror = '';

    /** Token counts from the last engine response, when it reported any. */
    public $jsst_lastusage = array();

    /**
     * What kind of failure the last call was - transport, api, empty or
     * policy - and the HTTP status, so JSSTaiengine can tell "Zywrap did not
     * answer" (worth the spare engine) from "Zywrap said no" (not).
     */
    public $jsst_lastkind = '';
    public $jsst_lastcode = 0;

    /** The model Zywrap says it ran the last request on. (5.0.4) */
    public $jsst_lastmodel = '';

    /**
     * The credit balance a Zywrap reply reports, kept for Engine & key. (5.0.4)
     *
     * Without it the screen only knows what the account had when it
     * connected. A key typed by hand has no account summary, so one is started
     * with no e-mail address; saving a key clears it again.
     */
    public static function noteCredits($jsst_body) {
        if (!isset($jsst_body['cost']['credits_remaining']) || !is_numeric($jsst_body['cost']['credits_remaining'])) return;
        $jsst_account = get_option('jsst_zywrap_account');
        if (!is_array($jsst_account)) {
            $jsst_account = array('email' => '', 'key_name' => '', 'connected_at' => 0);
        }
        $jsst_account['credits']    = (int) floor((float) $jsst_body['cost']['credits_remaining']);
        $jsst_account['credits_at'] = time();
        update_option('jsst_zywrap_account', $jsst_account, false);
        // What is left of the licence's monthly credits, when Zywrap says.
        if (isset($jsst_body['cost']['plan_credits_remaining']) && class_exists('JSSTaicredits')) {
            JSSTaicredits::noteRemaining($jsst_body['cost']['plan_credits_remaining']);
        }
    }

    /**
     * Read token counts out of a response, under whichever names it uses.
     * Empty when it reports none - which is then logged as "unknown", never
     * as zero.
     */
    public static function usageFrom($jsst_body) {
        if (!is_array($jsst_body)) return array();
        $jsst_places = array($jsst_body);
        foreach (array('usage', 'tokens', 'meta', 'metadata') as $jsst_key) {
            if (isset($jsst_body[$jsst_key]) && is_array($jsst_body[$jsst_key])) $jsst_places[] = $jsst_body[$jsst_key];
        }
        $jsst_names = array(
            'in'  => array('input_tokens', 'prompt_tokens', 'inputTokens', 'promptTokens', 'input'),
            'out' => array('output_tokens', 'completion_tokens', 'outputTokens', 'completionTokens', 'output_tokens_count'),
        );
        $jsst_found = array();
        foreach ($jsst_places as $jsst_place) {
            foreach ($jsst_names as $jsst_side => $jsst_keys) {
                foreach ($jsst_keys as $jsst_key) {
                    if (!isset($jsst_found[$jsst_side]) && isset($jsst_place[$jsst_key]) && is_numeric($jsst_place[$jsst_key])) {
                        $jsst_found[$jsst_side] = (int) $jsst_place[$jsst_key];
                    }
                }
            }
        }
        if (!isset($jsst_found['in']) && !isset($jsst_found['out'])) return array();
        return array(
            'intokens'  => isset($jsst_found['in']) ? $jsst_found['in'] : 0,
            'outtokens' => isset($jsst_found['out']) ? $jsst_found['out'] : 0,
        );
    }

    private function parseEngineResponse($jsst_raw) {
        $jsst_direct = json_decode((string) $jsst_raw, true);
        /* An error is `error` (the call failed), or `code` with `message` (a key
           or limit refused it). Both are answers to read, not noise. (5.0.4) */
        if (is_array($jsst_direct) && (isset($jsst_direct['output']) || isset($jsst_direct['error']) || isset($jsst_direct['code']))) {
            return $jsst_direct;
        }
        $jsst_found = null;
        foreach (explode("\n", (string) $jsst_raw) as $jsst_line) {
            $jsst_line = trim($jsst_line);
            if (strpos($jsst_line, 'data: ') === 0) {
                $jsst_data = json_decode(substr($jsst_line, 6), true);
                if (is_array($jsst_data) && (isset($jsst_data['output']) || isset($jsst_data['error']))) {
                    $jsst_found = $jsst_data;
                }
            }
        }
        return $jsst_found;
    }

    /** The words of a Zywrap error, whichever field they came in. (5.0.4) */
    private static function errorText($jsst_body) {
        if (!is_array($jsst_body)) return '';
        if (isset($jsst_body['error'])) {
            return is_string($jsst_body['error']) ? $jsst_body['error'] : (string) wp_json_encode($jsst_body['error']);
        }
        return isset($jsst_body['message']) ? (string) $jsst_body['message'] : (isset($jsst_body['code']) ? (string) $jsst_body['code'] : '');
    }

    public function callZywrapEngine($api_key, $payload) {
        /* Asked again here even though JSSTaiengine::ask() has already asked.
           This method is public and older than the policy, so it has callers
           that never went through the engine registry; a chokepoint that only
           holds for the callers you remembered is not a chokepoint. */
        $this->jsst_lasterror = '';
        $this->jsst_lastusage = array();
        $this->jsst_lastkind = '';
        $this->jsst_lastcode = 0;
        $this->jsst_lastmodel = '';
        if (class_exists('JSSTaipolicy') && !JSSTaipolicy::allows(JSSTaipolicy::LANE_HOSTED)) {
            $this->jsst_lasterror = __('The hosted lane is switched off in AI Agent settings.', 'js-support-ticket');
            $this->jsst_lastkind = 'policy';
            return false;
        }

        $api_url = 'https://api.zywrap.com/v1/proxy';
        $start_time = microtime(true); // Start timing for latency tracking

        // Prepare the API request body
        $body = array(
            'wrapperCodes' => array($payload['wrapper_code']),
            'source'       => 'js-help-desk', // Changed from majestic-support to match JS Help Desk
            'prompt'       => $payload['prompt']
        );
        /* The wrapper's own inputs, when the caller has them. A wrapper given
           everything as one prompt has to guess which part is the question
           and which the documentation; given its variables it applies its
           own rules to each (instant_knowledge_answer: docs only). */
        if (!empty($payload['variables']) && is_array($payload['variables'])) {
            $body['variables'] = (object) $payload['variables'];
        }
        foreach (array('toneCode', 'language', 'model') as $jsst_field) {
            if (!empty($payload[$jsst_field])) {
                $body[$jsst_field] = (string) $payload[$jsst_field];
            }
        }
        // A model Zywrap said it no longer has is left to Zywrap for a day; see below.
        if (isset($body['model']) && get_transient('jsst_zywrap_model_gone') === $body['model']) {
            unset($body['model']);
        }

        $args = array(
            'headers'   => array(
                'Authorization' => 'Bearer ' . $api_key, 
                'Content-Type'  => 'application/json'
            ),
            'body'      => wp_json_encode($body),
            'timeout'   => 60, // As JSSTaiengine: a hung proxy must not hold a request for ten minutes.
            'sslverify' => true,
        );

        $response = wp_remote_post($api_url, $args);

        /* Zywrap retires models, and the catalogue a site synced months ago
           still lists them. A saved model it no longer has must not stop every
           AI feature, so the request goes again with the model left to Zywrap,
           and System Errors says which setting to change. A model that only
           needs bought credits is skipped for an hour, not a day, so it comes
           back soon after a top-up; saving the model clears either. (5.0.4) */
        if (isset($body['model']) && !is_wp_error($response)) {
            $jsst_check = $this->parseEngineResponse(wp_remote_retrieve_body($response));
            $jsst_code  = (is_array($jsst_check) && isset($jsst_check['code'])) ? (string) $jsst_check['code'] : '';
            $jsst_gone  = ($jsst_code === 'model_not_found')
                || preg_match('/\bmodel\b.*\bnot found\b/i', self::errorText($jsst_check));
            $jsst_paid  = ($jsst_code === 'model_requires_paid_credits');
            if ($jsst_gone || $jsst_paid) {
                set_transient('jsst_zywrap_model_gone', $body['model'], $jsst_paid ? HOUR_IN_SECONDS : DAY_IN_SECONDS);
                JSSTincluder::getJSModel('systemerror')->addSystemError($jsst_paid
                    ? sprintf(
                        /* translators: %s: the code of an AI model */
                        __('The model "%s" needs bought Zywrap credits, so Zywrap chose one instead. Buy credits on zywrap.com or pick another model under AI Agent > Settings > Engine & key.', 'js-support-ticket'),
                        $body['model'])
                    : sprintf(
                        /* translators: %s: the code of an AI model */
                        __('Zywrap no longer offers the model "%s", so Zywrap chose one instead. Pick another model under AI Agent > Settings > Engine & key.', 'js-support-ticket'),
                        $body['model']));
                unset($body['model']);
                $args['body'] = wp_json_encode($body);
                $response = wp_remote_post($api_url, $args);
            }
        }
        $latency_ms = round((microtime(true) - $start_time) * 1000);

        // Handle connection errors
        if (is_wp_error($response)) {
            $error_msg = __('Zywrap API connection error', 'js-support-ticket') . ': ' . $response->get_error_message();
            
            // Use JS Help Desk's native system error logging
            JSSTincluder::getJSModel('systemerror')->addSystemError($error_msg);
            $this->jsst_lasterror = $error_msg;
            $this->jsst_lastkind = 'transport';
            return false;
        }

        $raw_response = wp_remote_retrieve_body($response);
        $body_json = $this->parseEngineResponse($raw_response);
        $this->jsst_lastcode = (int) wp_remote_retrieve_response_code($response);

        // Handle API Structural Errors (e.g., Insufficient credits, invalid wrapper code)
        if ($body_json && !isset($body_json['output']) && (isset($body_json['error']) || isset($body_json['code']))) {
            /* translators: %s: the error message returned by the Zywrap Engine API */
            $error_msg = sprintf( esc_html__( 'Zywrap Engine API Error: %s', 'js-support-ticket' ), esc_html( self::errorText($body_json) ) );
            
            // Push the clean string trace message to your system error logs layout view
            JSSTincluder::getJSModel('systemerror')->addSystemError($error_msg);
            /* Out of credits stops every AI feature on Zywrap, so it is said in
               plain words with the place to top up, and shown on Engine & key
               and Usage & Cost until an answer comes back. (5.0.4) */
            $jsst_err = self::errorText($body_json);
            if ($this->jsst_lastcode === 402
                    || (isset($body_json['code']) && in_array($body_json['code'], array('insufficient_credits', 'model_requires_paid_credits'), true))
                    || (stripos((string) $jsst_err, 'credit') !== false
                        && preg_match('/insufficient|not enough|run out|ran out|exhaust|no credits|out of|balance/i', (string) $jsst_err))) {
                set_transient(JSSTaiengine::OPT_ZYWRAP_NO_CREDITS, time(), DAY_IN_SECONDS);
                JSSTincluder::getJSModel('systemerror')->addSystemError(sprintf(
                    /* translators: %s: the address of the credits page on zywrap.com */
                    __('Your Zywrap credits have run out, so Zywrap refused the request. Top up here: %s', 'js-support-ticket'),
                    JSSTaiengine::zywrapUrl('dashboard/credits')));
            }
            $this->jsst_lasterror = $error_msg;
            $this->jsst_lastkind = 'api';
            $this->jsst_lastusage = self::usageFrom($body_json);
            return false;
        }

        // Handle Success
        if ($body_json && isset($body_json['output'])) {
            $this->jsst_lastusage = self::usageFrom($body_json);
            $this->jsst_lastmodel = isset($body_json['model']) ? (string) $body_json['model'] : '';
            /* On the Zywrap screen's usage log, like the requests made there, so
               its credit totals include the AI Agent's; and the balance Zywrap
               reports, for Engine & key. (5.0.4) */
            $this->log_usage($body_json, $payload['wrapper_code'], $latency_ms);
            self::noteCredits($body_json);
            if (get_transient(JSSTaiengine::OPT_ZYWRAP_NO_CREDITS)) {
                delete_transient(JSSTaiengine::OPT_ZYWRAP_NO_CREDITS);
            }
            return $body_json['output'];
        }

        /* Zywrap down: Cloudflare answers with an HTML page, not JSON. Said as
           "unavailable", and marked so the spare engine is tried. (5.0.4) */
        if ($this->jsst_lastcode >= 500 && !is_array(json_decode((string) $raw_response, true))) {
            $this->jsst_lasterror = __('The AI provider is unavailable right now. Nothing was changed — try again shortly.', 'js-support-ticket');
            JSSTincluder::getJSModel('systemerror')->addSystemError('Zywrap: HTTP ' . $this->jsst_lastcode . ' (not JSON)');
            $this->jsst_lastkind = 'api';
            return false;
        }

        /* Neither an answer nor an error: say what did come back rather than
           returning empty with nothing written down. */
        $this->jsst_lasterror = sprintf(
            /* translators: 1: HTTP status code, 2: start of the response body */
            __('Zywrap returned an unexpected response (HTTP %1$s): %2$s', 'js-support-ticket'),
            wp_remote_retrieve_response_code($response),
            substr(wp_strip_all_tags((string) $raw_response), 0, 200)
        );
        JSSTincluder::getJSModel('systemerror')->addSystemError($this->jsst_lasterror);
        $this->jsst_lastkind = 'empty';
        return false;
    }
}
