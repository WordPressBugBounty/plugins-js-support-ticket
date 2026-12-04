<?php

if (!defined('ABSPATH'))
    die('Restricted Access');

class JSSTuploads {

    /**
     * Is $jsst_ext one of the comma-separated extensions in $jsst_list?
     *
     * A substring test passed any extension found inside another one - "ph"
     * inside "php" was never the risk, but "htm" inside "html" or a short
     * WordPress-known extension inside a longer listed one was. Whole items
     * only. (Security review, 5 November 2026)
     */
    public static function extensionListed($jsst_list, $jsst_ext) {
        $jsst_ext = strtolower(trim((string) $jsst_ext));
        if ($jsst_ext === '') {
            return false;
        }
        $jsst_items = array_map(function ($jsst_e) { return ltrim(trim($jsst_e), '.'); }, explode(',', strtolower((string) $jsst_list)));
        return in_array($jsst_ext, $jsst_items, true);
    }


    private $jsst_ticketid;
    private $jsst_articleid;
    private $jsst_downloadid;
    private $jsst_categoryid;
    private $jsst_staffid;
    private $jsst_uploadfor;

    function jssupportticket_upload_dir( $jsst_dir ) {
        $jsst_form_request = JSSTrequest::getVar('form_request');
        if($jsst_form_request == 'jssupportticket' OR $this->jsst_uploadfor == 'agent'){
            $jsst_datadirectory = jssupportticket::$_config['data_directory'];
            $jsst_path = $jsst_datadirectory . '/attachmentdata';

            $jsst_foldername = '';

            if($this->jsst_uploadfor == 'ticket'){
                if(!is_numeric($this->jsst_ticketid)) return false;
                $jsst_path = $jsst_path . '/ticket';
                $jsst_query = jssupportticket::$_db->prepare("SELECT attachmentdir FROM `".jssupportticket::$_db->prefix."js_ticket_tickets` WHERE id = %d", $this->jsst_ticketid);
                $jsst_foldername = jssupportticket::$_db->get_var($jsst_query);
            }elseif($this->jsst_uploadfor == 'article'){
                $jsst_path = $jsst_path . '/articles/article_'.$this->jsst_articleid;
            }elseif($this->jsst_uploadfor == 'download'){
                $jsst_path = $jsst_path . '/downloads/download_'.$this->jsst_downloadid;
            }elseif($this->jsst_uploadfor == 'category'){
                $jsst_path = $jsst_datadirectory . '/knowledgebasedata/categories/category_'.$this->jsst_categoryid;
            }elseif($this->jsst_uploadfor == 'agent'){
                $jsst_path = $jsst_datadirectory . '/staffdata/staff_'.$this->jsst_staffid;
            }

            $jsst_userpath = $jsst_path . '/' . $jsst_foldername;
            $jsst_array = array(
                'path'   => $jsst_dir['basedir'] . '/' . $jsst_userpath,
                'url'    => $jsst_dir['baseurl'] . '/' . $jsst_userpath,
                'subdir' => '/'. $jsst_userpath,
            ) + $jsst_dir;
            return $jsst_array;
        }elseif($this->jsst_uploadfor == 'notificationlogo'){
            $jsst_datadirectory = jssupportticket::$_config['data_directory'];
            $jsst_path = $jsst_datadirectory;
            return $jsst_path;

        }else{
            return $jsst_dir;
        }
    }

    function storeTicketAttachment($jsst_data, $jsst_caller){
        $jsst_ticketid = $jsst_data['ticketid'];
        $jsst_filesize = jssupportticket::$_config['file_maximum_size'];
        if (!function_exists('wp_handle_upload')) {
            do_action('jssupportticket_load_wp_file');
        }
        /* No WP_Filesystem() check here. wp_handle_upload() moves the file with
           plain PHP, and so does everything after it; on a host without direct
           file access that check returned false and every attachment was
           dropped in silence while the ticket itself was saved. */
        $this->jsst_ticketid = $jsst_ticketid;
        $this->jsst_uploadfor = 'ticket';
        // Register our path override.
        add_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
        // Do our thing. WordPress will move the file to 'uploads/mycustomdir'.
        //
        // Roadmap 3.2-CORE-03: every exit from here now runs through the single
        // cleanup at the bottom. The early returns this method used to take left
        // the upload_dir override registered for the rest of the request, which
        // sent any later upload (this plugin's or another's) into the ticket
        // attachment folder. A problem with one file also aborted the loop, so
        // the attachments after it were dropped without a word to the customer.
        $jsst_result = array();
        $jsst_file_directory = '';
        $jsst_files = isset($_FILES['filename']) ? filter_var_array($_FILES['filename']) : null;

        if (is_array($jsst_files) && isset($jsst_files['name']) && is_array($jsst_files['name'])) {
            foreach ($jsst_files['name'] as $jsst_key => $jsst_value) {
                if (!$jsst_files['name'][$jsst_key]) {
                    continue;
                }
                $jsst_file = array(
                        'name'     => $jsst_files['name'][$jsst_key],
                        'type'     => $jsst_files['type'][$jsst_key],
                        'tmp_name' => $jsst_files['tmp_name'][$jsst_key],
                        'error'    => $jsst_files['error'][$jsst_key],
                        'size'     => $jsst_files['size'][$jsst_key]
                        );
                $jsst_displayname = sanitize_file_name($jsst_files['name'][$jsst_key]);
                $jsst_uploadfilesize = $jsst_file['size'] / 1024; //kb
                if($jsst_uploadfilesize > $jsst_filesize){
                    JSSTmessage::setMessage(
                        sprintf(
                            /* translators: %s: the attachment file name */
                            esc_html(__('"%s" was not attached because it is larger than the maximum allowed file size.', 'js-support-ticket')),
                            esc_html($jsst_displayname)
                        ),
                        'error',
                        'attachments'
                    );
                    continue;
                }
                $jsst_filetyperesult = wp_check_filetype($jsst_displayname);
                if(empty($jsst_filetyperesult['ext']) || empty($jsst_filetyperesult['type'])){
                    // Previously skipped in silence, so the ticket arrived
                    // without the screenshot the customer thought they attached.
                    JSSTmessage::setMessage(
                        sprintf(
                            /* translators: %s: the attachment file name */
                            esc_html(__('"%s" was not attached because that file type is not allowed.', 'js-support-ticket')),
                            esc_html($jsst_displayname)
                        ),
                        'error',
                        'attachments'
                    );
                    continue;
                }
                $jsst_document_file_types = JSSTincluder::getJSModel('configuration')->getConfigValue('file_extension');
                if(!self::extensionListed($jsst_document_file_types, $jsst_filetyperesult['ext'])){
                    JSSTmessage::setMessage(
                        sprintf(
                            /* translators: %s: the attachment file name */
                            esc_html(__('"%s" was not attached because that file type is not allowed.', 'js-support-ticket')),
                            esc_html($jsst_displayname)
                        ),
                        'error'
                    );
                    continue;
                }

                // What the file actually contains, not what its name claims.
                // Runs on the temporary upload, before anything is moved
                // anywhere permanent, and gives a malware scanner its chance.
                // (Roadmap 4.0-SEC-03)
                $jsst_guard = JSSTattachmentguard::validate($jsst_file['tmp_name'], $jsst_displayname);
                if ($jsst_guard !== true) {
                    JSSTmessage::setMessage(
                        sprintf(
                            /* translators: 1: the attachment file name, 2: why it was refused */
                            esc_html(__('"%1$s" was not attached. %2$s', 'js-support-ticket')),
                            esc_html($jsst_displayname),
                            $jsst_guard
                        ),
                        'error'
                    );
                    continue;
                }

                $jsst_result = wp_handle_upload($jsst_file, array('test_form' => false));
                if ( $jsst_result && ! isset( $jsst_result['error'] ) ) {
                    // Get the folder where the file was uploaded
                    $jsst_file_directory = dirname($jsst_result['file']);
                    $jsst_filename = jssupportticketphplib::JSST_basename( $jsst_result['file'] );
                    $jsst_replyattachmentid = isset($jsst_data['replyattachmentid']) ? $jsst_data['replyattachmentid'] : '';
                    $jsst_result = $jsst_caller->storeTicketAttachment($jsst_ticketid, $jsst_replyattachmentid, $jsst_uploadfilesize, $jsst_filename);
                } else {
                    /**
                     * Error generated by _wp_handle_upload()
                     * @see _wp_handle_upload() in wp-admin/includes/file.php
                     */
                    JSSTmessage::setMessage(
                        sprintf(
                            /* translators: 1: the attachment file name, 2: why it was not saved */
                            esc_html(__('"%1$s" was not attached. %2$s', 'js-support-ticket')),
                            esc_html($jsst_displayname),
                            isset($jsst_result['error']) ? esc_html($jsst_result['error']) : esc_html(__('The file could not be saved on the server.', 'js-support-ticket'))
                        ),
                        'error'
                    );
                }
            }
        }
        // generate index file
        if (!empty($jsst_file_directory)) {
            JSSTincluder::getJSModel('jssupportticket')->generateIndexFile($jsst_file_directory);
            $this->protectTicketAttachmentDirectory($jsst_file_directory);
        }
        // Set everything back to normal.
        remove_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
        return;
    }

    // Ticket attachments are only ever served via the ownership-checked PHP download
    // endpoints, never by direct URL, so block direct web access to the storage folder.
    /**
     * Protect the directory this attachment landed in, and its parent.
     *
     * Both, because the parent is the one an attacker would try to list and the
     * child is the one holding the file. The guard writes an index.php and a
     * web.config alongside the .htaccess this used to write on its own, and it
     * no longer needs WP_Filesystem to have been initialised to do anything at
     * all. (Roadmap 4.0-SEC-03)
     */
    private function protectTicketAttachmentDirectory($jsst_file_directory){
        JSSTattachmentguard::protectDirectory($jsst_file_directory);
        JSSTattachmentguard::protectDirectory(dirname($jsst_file_directory));
    }

    /** Why the last e-mail attachment was refused, for the caller's log. */
    public $jsst_email_refusal = '';

    /**
     * Check a file that arrived by e-mail the way an upload is checked.
     *
     * The web form puts every file through the size limit, WordPress's file
     * types, the site's allowed types and JSSTattachmentguard::validate(). Mail
     * went straight to disk: a shell.php sent to the support address was saved
     * under its own name. A mailbox is the least authenticated door into the
     * help desk, so it gets the same checks.
     *
     * @return true|string true, or why it was refused.
     */
    private function checkEmailAttachment($jsst_name, $jsst_bytes) {
        if ($jsst_name === '' || JSSTattachmentguard::isDangerousName($jsst_name)) {
            return 'that file type is not allowed';
        }
        $jsst_maxkb = (int) jssupportticket::$_config['file_maximum_size'];
        if ($jsst_maxkb > 0 && strlen($jsst_bytes) / 1024 > $jsst_maxkb) {
            return 'it is larger than the maximum allowed file size';
        }
        $jsst_type = wp_check_filetype($jsst_name);
        if (empty($jsst_type['ext']) || empty($jsst_type['type'])) {
            return 'that file type is not allowed';
        }
        $jsst_allowed = array_map('trim', explode(',', strtolower((string) jssupportticket::$_config['file_extension'])));
        if (!in_array(strtolower($jsst_type['ext']), $jsst_allowed, true)) {
            return 'that file type is not allowed';
        }
        if (!function_exists('wp_tempnam')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $jsst_tmp = wp_tempnam($jsst_name);
        if (!$jsst_tmp || file_put_contents($jsst_tmp, $jsst_bytes) === false) {
            return 'it could not be checked';
        }
        $jsst_guard = JSSTattachmentguard::validate($jsst_tmp, $jsst_name);
        @unlink($jsst_tmp);
        return ($jsst_guard === true) ? true : wp_strip_all_tags((string) $jsst_guard);
    }

    /**
     * Save one e-mail attachment into the ticket's folder.
     *
     * @return string|false The name it was saved under (record that one), or
     *                      false when it was refused - see $jsst_email_refusal.
     */
    function storeTicketViaEmailAttachment($jsst_idsarray,$jsst_key,$jsst_value){
        $this->jsst_email_refusal = '';
        $jsst_ticketid = $jsst_idsarray[0];
        /* A ticket that exists, or nothing is saved: mail the desk refused
           came here with ticket 0 and its files were written to the
           attachment folder with no ticket to belong to, kept forever.
           (5.1.0 review) */
        if(!is_numeric($jsst_ticketid) || (int) $jsst_ticketid <= 0)
            return false;
        $jsst_name = sanitize_file_name((string) $jsst_key);
        $jsst_check = $this->checkEmailAttachment($jsst_name, (string) $jsst_value);
        if ($jsst_check !== true) {
            $this->jsst_email_refusal = $jsst_check;
            $this->fixOldPipingRow($jsst_ticketid, (string) $jsst_key, false);
            return false;
        }
        $jsst_datadirectory = jssupportticket::$_config['data_directory'];
        $jsst_maindir = wp_upload_dir();
        $jsst_path = $jsst_maindir['basedir'];
        $jsst_path = $jsst_path .'/'.$jsst_datadirectory;
        if (!file_exists($jsst_path)) { // create user directory
            JSSTincluder::getJSModel('jssupportticket')->makeDir($jsst_path);
        }
        $jsst_path = $jsst_path . '/attachmentdata';
        if (!file_exists($jsst_path)) { // create user directory
            JSSTincluder::getJSModel('jssupportticket')->makeDir($jsst_path);
        }
        $jsst_path = $jsst_path . '/ticket';
        if (!file_exists($jsst_path)) { // create user directory
            JSSTincluder::getJSModel('jssupportticket')->makeDir($jsst_path);
        }
        $jsst_query = jssupportticket::$_db->prepare("SELECT attachmentdir FROM `".jssupportticket::$_db->prefix."js_ticket_tickets` WHERE id = %d", $jsst_idsarray[0]);
        $jsst_foldername = jssupportticket::$_db->get_var($jsst_query);

        $jsst_path = $jsst_path . '/' . $jsst_foldername;
        if (!file_exists($jsst_path)) { // create user directory
            JSSTincluder::getJSModel('jssupportticket')->makeDir($jsst_path);
        }
        $this->protectTicketAttachmentDirectoryPlain(dirname($jsst_path));

        // A unique name, so a second file called the same never replaces the first.
        $jsst_name = wp_unique_filename($jsst_path, $jsst_name);
        if (file_put_contents($jsst_path . '/' . $jsst_name, $jsst_value) === false) { // save the file
            $this->jsst_email_refusal = 'it could not be saved';
            $this->fixOldPipingRow($jsst_ticketid, (string) $jsst_key, false);
            return false;
        }
        $this->fixOldPipingRow($jsst_ticketid, (string) $jsst_key, $jsst_name);
        return $jsst_name;
    }

    /**
     * Keep the old Email Piping add-on's attachment row in step with the file.
     *
     * The add-on of the 3.x/4.x days (2.x, still running on sites that have not
     * moved to Email Suite) records the attachment itself - under the name the
     * e-mail gave, with an empty size - and only then asks for the file to be
     * saved. The file is saved under a cleaned, unique name ("a b.pdf" becomes
     * "a-b.pdf"), so the row pointed at a file that was not there and the
     * attachment could never be downloaded; a refused file left a row for a
     * file that was never saved. Its row is the ticket's newest one, with the
     * raw name and no size - Email Suite records after saving, under the saved
     * name and with a size, so its rows never match. (5.0.5)
     */
    private function fixOldPipingRow($jsst_ticketid, $jsst_raw, $jsst_saved) {
        if ($jsst_saved === $jsst_raw || $jsst_raw === '') {
            return;
        }
        $jsst_table = jssupportticket::$_db->prefix . 'js_ticket_attachments';
        $jsst_row = jssupportticket::$_db->get_row(jssupportticket::$_db->prepare(
            "SELECT id, filename, filesize FROM `" . $jsst_table . "` WHERE ticketid = %d ORDER BY id DESC LIMIT 1", $jsst_ticketid));
        if (empty($jsst_row) || (string) $jsst_row->filesize !== '' || (string) $jsst_row->filename !== $jsst_raw) {
            return;
        }
        if ($jsst_saved === false) {
            jssupportticket::$_db->delete($jsst_table, array('id' => (int) $jsst_row->id));
        } else {
            jssupportticket::$_db->update($jsst_table, array('filename' => $jsst_saved), array('id' => (int) $jsst_row->id));
        }
    }

    // Same protection as protectTicketAttachmentDirectory() but for call sites that
    // don't have WP_Filesystem initialized.
    private function protectTicketAttachmentDirectoryPlain($jsst_ticket_dir){
        $jsst_htaccess_file = $jsst_ticket_dir . '/.htaccess';
        if (!file_exists($jsst_htaccess_file)) {
            $jsst_htaccess_contents = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
            @file_put_contents($jsst_htaccess_file, $jsst_htaccess_contents);
        }
    }

    function storeArticleAttachment($jsst_data, $jsst_caller){
        $jsst_id = $jsst_data['id'];
        $jsst_filesize = jssupportticket::$_config['file_maximum_size'];
        if (!function_exists('wp_handle_upload')) {
            do_action('jssupportticket_load_wp_file');
        }
        if ( ! WP_Filesystem() ) {
            return false;
        }
        $this->jsst_articleid = $jsst_id;
        $this->jsst_uploadfor = 'article';
        // Register our path override.
        add_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
        // Do our thing. WordPress will move the file to 'uploads/mycustomdir'.
        $jsst_result = array();
        if(!isset($_FILES['filename'])){
            return;
        }
        $jsst_files = filter_var_array($_FILES['filename']);
        if(!is_array($jsst_files['name'])){
            return;
        }

        foreach ($jsst_files['name'] as $jsst_key => $jsst_value) {
            if ($jsst_files['name'][$jsst_key]) {
                $jsst_file = array(
                        'name'     => $jsst_files['name'][$jsst_key],
                        'type'     => $jsst_files['type'][$jsst_key],
                        'tmp_name' => $jsst_files['tmp_name'][$jsst_key],
                        'error'    => $jsst_files['error'][$jsst_key],
                        'size'     => $jsst_files['size'][$jsst_key]
                        );
                $jsst_uploadfilesize = $jsst_file['size'] / 1024; //kb
                if($jsst_uploadfilesize > $jsst_filesize){
                    JSSTmessage::setMessage(esc_html(__('Error file size too large', 'js-support-ticket')), 'error');
                    return;
                }

                $jsst_filetyperesult = wp_check_filetype(sanitize_file_name($_FILES['filename']['name'][$jsst_key]));
                if(!empty($jsst_filetyperesult['ext']) && !empty($jsst_filetyperesult['type'])){
                    $jsst_document_file_types = JSSTincluder::getJSModel('configuration')->getConfigValue('file_extension');
                    if(self::extensionListed($jsst_document_file_types, $jsst_filetyperesult['ext'])){

                        $jsst_result = wp_handle_upload($jsst_file, array('test_form' => false));
                        if ( $jsst_result && ! isset( $jsst_result['error'] ) ) {
                            // Get the folder where the file was uploaded
                            $jsst_file_directory = dirname($jsst_result['file']);
                            $jsst_filename = jssupportticketphplib::JSST_basename( $jsst_result['file'] );
                            $jsst_result = $jsst_caller->storeArticleAttachmet($jsst_id , $jsst_uploadfilesize, $jsst_filename);
                        } else {
                            /**
                             * Error generated by _wp_handle_upload()
                             * @see _wp_handle_upload() in wp-admin/includes/file.php
                             */
                            JSSTmessage::setMessage($jsst_result['error'], 'error');
                        }
                    }
                }
            }
        }
        // generate index file
        if (!empty($jsst_file_directory)) {
            JSSTincluder::getJSModel('jssupportticket')->generateIndexFile($jsst_file_directory);
        }
        // Set everything back to normal.
        remove_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
        return;
    }

    function storeDownloadAttachment($jsst_data, $jsst_caller){
        $jsst_id = $jsst_data['id'];
        $jsst_filesize = jssupportticket::$_config['file_maximum_size'];
        if (!function_exists('wp_handle_upload')) {
            do_action('jssupportticket_load_wp_file');
        }
        if ( ! WP_Filesystem() ) {
            return false;
        }
        $this->jsst_downloadid = $jsst_id;
        $this->jsst_uploadfor = 'download';
        // Register our path override.
        add_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
        // Do our thing. WordPress will move the file to 'uploads/mycustomdir'.
        $jsst_result = array();
        if(!isset($_FILES['filename'])){
            return;
        }
        $jsst_files = filter_var_array($_FILES['filename']);
        if(!is_array($jsst_files['name'])){
            return;
        }

        foreach ($jsst_files['name'] as $jsst_key => $jsst_value) {
            if ($jsst_files['name'][$jsst_key]) {
                $jsst_file = array(
                        'name'     => $jsst_files['name'][$jsst_key],
                        'type'     => $jsst_files['type'][$jsst_key],
                        'tmp_name' => $jsst_files['tmp_name'][$jsst_key],
                        'error'    => $jsst_files['error'][$jsst_key],
                        'size'     => $jsst_files['size'][$jsst_key]
                        );
                $jsst_uploadfilesize = $jsst_file['size'] / 1024; //kb
                if($jsst_uploadfilesize > $jsst_filesize){
                    JSSTmessage::setMessage(esc_html(__('Error file size too large', 'js-support-ticket')), 'error');
                    return;
                }
                $jsst_filetyperesult = wp_check_filetype(sanitize_file_name($_FILES['filename']['name'][$jsst_key]));
                if(!empty($jsst_filetyperesult['ext']) && !empty($jsst_filetyperesult['type'])){
                    $jsst_document_file_types = JSSTincluder::getJSModel('configuration')->getConfigValue('file_extension');
                    if(self::extensionListed($jsst_document_file_types, $jsst_filetyperesult['ext'])){
                        $jsst_result = wp_handle_upload($jsst_file, array('test_form' => false));
                        if ( $jsst_result && ! isset( $jsst_result['error'] ) ) {
                            // Get the folder where the file was uploaded
                            $jsst_file_directory = dirname($jsst_result['file']);
                            $jsst_filename = jssupportticketphplib::JSST_basename( $jsst_result['file'] );
                            $jsst_result = $jsst_caller->storeDownloadAttachment($jsst_id , $jsst_uploadfilesize, $jsst_filename);
                        } else {
                            /**
                             * Error generated by _wp_handle_upload()
                             * @see _wp_handle_upload() in wp-admin/includes/file.php
                             */
                            JSSTmessage::setMessage($jsst_result['error'], 'error');
                        }
                    }
                }
            }
        }
        // generate index file
        if (!empty($jsst_file_directory)) {
            JSSTincluder::getJSModel('jssupportticket')->generateIndexFile($jsst_file_directory);
        }
        // Set everything back to normal.
        remove_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
        return;
    }

    function uploadCategoryLogo($jsst_id , $jsst_caller){

        if(!is_numeric($jsst_id))
            return false;
        $jsst_filesize = jssupportticket::$_config['file_maximum_size'];
        if (!function_exists('wp_handle_upload')) {
            do_action('jssupportticket_load_wp_file');
        }
        if ( ! WP_Filesystem() ) {
            return false;
        }
        $this->jsst_categoryid = $jsst_id;
        $this->jsst_uploadfor = 'category';
        // Register our path override.
        add_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
        // Do our thing. WordPress will move the file to 'uploads/mycustomdir'.
        $jsst_result = array();
        $jsst_file = array(
            'name'     => sanitize_file_name($_FILES['filename']['name']),
            'type'     => jssupportticket::JSST_sanitizeData($_FILES['filename']['type']),
            'tmp_name' => jssupportticket::JSST_sanitizeData($_FILES['filename']['tmp_name']),
            'error'    => jssupportticket::JSST_sanitizeData($_FILES['filename']['error']),
            'size'     => jssupportticket::JSST_sanitizeData($_FILES['filename']['size']),
        ); // JSST_sanitizeData() function uses wordpress santize functions
        $jsst_uploadfilesize = $jsst_file['size'] / 1024; //kb
        if($jsst_uploadfilesize > $jsst_filesize){
            JSSTmessage::setMessage(esc_html(__('Error file size too large', 'js-support-ticket')), 'error');
            return;
        }

        $jsst_filetyperesult = wp_check_filetype(sanitize_file_name($_FILES['filename']['name']));
        if(!empty($jsst_filetyperesult['ext']) && !empty($jsst_filetyperesult['type'])){
            $jsst_image_file_types = JSSTincluder::getJSModel('configuration')->getConfigValue('file_extension');

            if(self::extensionListed($jsst_image_file_types, $jsst_filetyperesult['ext'])){

                $jsst_result = wp_handle_upload($jsst_file, array('test_form' => false));
                if ( $jsst_result && ! isset( $jsst_result['error'] ) ) {
                    // Get the folder where the file was uploaded
                    $jsst_file_directory = dirname($jsst_result['file']);
                    $jsst_filename = jssupportticketphplib::JSST_basename( $jsst_result['file'] );
                    $jsst_result = $jsst_caller->storeCategoryLogo($jsst_id , $jsst_filename);
                    // generate index file
                    JSSTincluder::getJSModel('jssupportticket')->generateIndexFile($jsst_file_directory);
                } else {
                    /**
                     * Error generated by _wp_handle_upload()
                     * @see _wp_handle_upload() in wp-admin/includes/file.php
                     */
                    JSSTmessage::setMessage($jsst_result['error'], 'error');
                }
            }
        }
        // Set everything back to normal.
        remove_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
        return;
    }

    function uploadStaffLogo($jsst_id , $jsst_caller){
        if(!is_numeric($jsst_id))
            return false;
        $jsst_filesize = jssupportticket::$_config['file_maximum_size'];
        if (!function_exists('wp_handle_upload')) {
            do_action('jssupportticket_load_wp_file');
        }
        if ( ! WP_Filesystem() ) {
            return false;
        }
        $this->jsst_staffid = $jsst_id;
        $this->jsst_uploadfor = 'agent';
        // Register our path override.
        add_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
        // Do our thing. WordPress will move the file to 'uploads/mycustomdir'.
        $jsst_result = array();
        $jsst_file = array(
            'name'     => sanitize_file_name($_FILES['filename']['name']),
            'type'     => jssupportticket::JSST_sanitizeData($_FILES['filename']['type']),
            'tmp_name' => jssupportticket::JSST_sanitizeData($_FILES['filename']['tmp_name']),
            'error'    => jssupportticket::JSST_sanitizeData($_FILES['filename']['error']),
            'size'     => jssupportticket::JSST_sanitizeData($_FILES['filename']['size']),
        ); // JSST_sanitizeData() function uses wordpress santize functions
        $jsst_uploadfilesize = $jsst_file['size'] / 1024; //kb
        if($jsst_uploadfilesize > $jsst_filesize){
            JSSTmessage::setMessage(esc_html(__('Error file size too large', 'js-support-ticket')), 'error');
            return;
        }
        $jsst_filetyperesult = wp_check_filetype(sanitize_file_name($_FILES['filename']['name']));
        if(!empty($jsst_filetyperesult['ext']) && !empty($jsst_filetyperesult['type'])){
            $jsst_image_file_types = JSSTincluder::getJSModel('configuration')->getConfigValue('file_extension');
            if(self::extensionListed($jsst_image_file_types, $jsst_filetyperesult['ext'])){
                // The same content check every other upload gets (script inside an image, etc.). (5.0.7)
                $jsst_guardok = JSSTattachmentguard::validate($jsst_file['tmp_name'], $jsst_file['name']);
                if ($jsst_guardok !== true) {
                    JSSTmessage::setMessage($jsst_guardok, 'error');
                    return false;
                }

                $jsst_result = wp_handle_upload($jsst_file, array('test_form' => false));
                if ( $jsst_result && ! isset( $jsst_result['error'] ) ) {
                    // Get the folder where the file was uploaded
                    $jsst_file_directory = dirname($jsst_result['file']);
                    $jsst_filename = jssupportticketphplib::JSST_basename( $jsst_result['file'] );
                    $jsst_result = $jsst_caller->storeStaffLogo($jsst_id , $jsst_filename);
                    // generate index file
                    JSSTincluder::getJSModel('jssupportticket')->generateIndexFile($jsst_file_directory);
                } else {
                    /**
                     * Error generated by _wp_handle_upload()
                     * @see _wp_handle_upload() in wp-admin/includes/file.php
                     */
                    JSSTmessage::setMessage($jsst_result['error'], 'error');
                }
            }
        }
        // Set everything back to normal.
        remove_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
        return;
    }

    function storeTicketCustomUploadFile($jsst_id, $jsst_field){
        if(!isset($_FILES[$jsst_field])){
            return;
        }
        $jsst_filename = '';
        if (!function_exists('wp_handle_upload')) {
            do_action('jssupportticket_load_wp_file');
        }
        if ( ! WP_Filesystem() ) {
            return false;
        }
        $jsst_filesize = jssupportticket::$_config['file_maximum_size'];
        $this->jsst_ticketid = $jsst_id;
        $this->jsst_uploadfor = 'ticket';
        // Register our path override.
        add_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
        // Do our thing. WordPress will move the file to 'uploads/mycustomdir'.
        $jsst_result = array();
        $jsst_file = array(
            'name'     => sanitize_file_name($_FILES[$jsst_field]['name']),
            'type'     => jssupportticket::JSST_sanitizeData($_FILES[$jsst_field]['type']),
            'tmp_name' => jssupportticket::JSST_sanitizeData($_FILES[$jsst_field]['tmp_name']),
            'error'    => jssupportticket::JSST_sanitizeData($_FILES[$jsst_field]['error']),
            'size'     => jssupportticket::JSST_sanitizeData($_FILES[$jsst_field]['size'])
        ); // JSST_sanitizeData() function uses wordpress santize functions
        $jsst_uploadfilesize = jssupportticket::JSST_sanitizeData($_FILES[$jsst_field]['size']) / 1024; //kb // JSST_sanitizeData() function uses wordpress santize functions
        if($jsst_uploadfilesize > $jsst_filesize){
            JSSTmessage::setMessage(esc_html(__('Error file size too large', 'js-support-ticket')), 'error');
            return;
        }
        $jsst_filetyperesult = wp_check_filetype(sanitize_file_name($_FILES[$jsst_field]['name']));
        if(!empty($jsst_filetyperesult['ext']) && !empty($jsst_filetyperesult['type'])){
            $jsst_image_file_types = JSSTincluder::getJSModel('configuration')->getConfigValue('file_extension');
            if(self::extensionListed($jsst_image_file_types, $jsst_filetyperesult['ext'])){
                // The same content check every other upload gets (script inside an image, etc.). (5.0.7)
                $jsst_guardok = JSSTattachmentguard::validate($jsst_file['tmp_name'], $jsst_file['name']);
                if ($jsst_guardok !== true) {
                    JSSTmessage::setMessage($jsst_guardok, 'error');
                    return false;
                }

                $jsst_result = wp_handle_upload($jsst_file, array('test_form' => false));
                if (isset( $jsst_result['error'] ) ) {
                    /**
                     * Error generated by _wp_handle_upload()
                     * @see _wp_handle_upload() in wp-admin/includes/file.php
                     */
                    JSSTmessage::setMessage($jsst_result['error'], 'error');
                }else{
                    $jsst_filename = jssupportticketphplib::JSST_basename( $jsst_result['file'] );
                    // Get the folder where the file was uploaded
                    $jsst_file_directory = dirname($jsst_result['file']);
                    // generate index file
                    JSSTincluder::getJSModel('jssupportticket')->generateIndexFile($jsst_file_directory);
                    $this->protectTicketAttachmentDirectory($jsst_file_directory);
                }
            }
        }
        // Set everything back to normal.
        remove_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
        //to store name of custom file in params
        JSSTincluder::getJSModel('ticket')->storeUploadFieldValueInParams($jsst_id,$jsst_filename,$jsst_field);
        return;
    }

	function uploadInternalNoteAttachment($jsst_id,$jsst_field){
        if(!isset($_FILES[$jsst_field]) || empty($_FILES[$jsst_field]['name'])){
            return;
        }
        $jsst_filename = '';
        $jsst_filesize = '';
        if (!function_exists('wp_handle_upload')) {
            do_action('jssupportticket_load_wp_file');
        }
        // No WP_Filesystem() check: see storeTicketAttachment().
        $jsst_filesize = jssupportticket::$_config['file_maximum_size'];
        $this->jsst_ticketid = $jsst_id;
        $this->jsst_uploadfor = 'ticket';
        // Register our path override.
        add_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
        // Do our thing. WordPress will move the file to 'uploads/mycustomdir'.
        $jsst_result = array();
        $jsst_file = array(
            'name'     => sanitize_file_name($_FILES[$jsst_field]['name']),
            'type'     => jssupportticket::JSST_sanitizeData($_FILES[$jsst_field]['type']),
            'tmp_name' => jssupportticket::JSST_sanitizeData($_FILES[$jsst_field]['tmp_name']),
            'error'    => jssupportticket::JSST_sanitizeData($_FILES[$jsst_field]['error']),
            'size'     => jssupportticket::JSST_sanitizeData($_FILES[$jsst_field]['size'])
        ); // JSST_sanitizeData() function uses wordpress santize functions
        $jsst_uploadfilesize = jssupportticket::JSST_sanitizeData($_FILES[$jsst_field]['size']) / 1024; //kb // JSST_sanitizeData() function uses wordpress santize functions
        $jsst_displayname = $jsst_file['name'];
        if($jsst_uploadfilesize > $jsst_filesize){
            JSSTmessage::setMessage(
                sprintf(
                    /* translators: %s: the attachment file name */
                    esc_html(__('"%s" was not attached because it is larger than the maximum allowed file size.', 'js-support-ticket')),
                    esc_html($jsst_displayname)
                ),
                'error'
            );
            remove_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
            return false;
        }
        $jsst_filetyperesult = wp_check_filetype(sanitize_file_name($_FILES[$jsst_field]['name']));
        $jsst_image_file_types = JSSTincluder::getJSModel('configuration')->getConfigValue('file_extension');
        // The same checks as a ticket attachment, and said out loud when refused.
        $jsst_guard = true;
        if (empty($jsst_filetyperesult['ext']) || empty($jsst_filetyperesult['type']) || !self::extensionListed($jsst_image_file_types, $jsst_filetyperesult['ext'])) {
            $jsst_guard = esc_html(__('That file type is not allowed.', 'js-support-ticket'));
        } else {
            $jsst_guard = JSSTattachmentguard::validate($jsst_file['tmp_name'], $jsst_displayname);
        }
        if ($jsst_guard !== true) {
            JSSTmessage::setMessage(
                sprintf(
                    /* translators: 1: the attachment file name, 2: why it was refused */
                    esc_html(__('"%1$s" was not attached. %2$s', 'js-support-ticket')),
                    esc_html($jsst_displayname),
                    $jsst_guard
                ),
                'error'
            );
        }
        if ($jsst_guard === true) {
                $jsst_result = wp_handle_upload($jsst_file, array('test_form' => false));
                if (isset( $jsst_result['error'] ) ) {
                    /**
                     * Error generated by _wp_handle_upload()
                     * @see _wp_handle_upload() in wp-admin/includes/file.php
                     */
                    JSSTmessage::setMessage(
                        sprintf(
                            /* translators: 1: the attachment file name, 2: why it was not saved */
                            esc_html(__('"%1$s" was not attached. %2$s', 'js-support-ticket')),
                            esc_html($jsst_displayname),
                            esc_html($jsst_result['error'])
                        ),
                        'error'
                    );
                }else{
					$jsst_filename = jssupportticketphplib::JSST_basename( $jsst_result['file'] );
					$jsst_filesize = $jsst_file['size'];
                    // Get the folder where the file was uploaded
                    $jsst_file_directory = dirname($jsst_result['file']);
                    // generate index file
                    JSSTincluder::getJSModel('jssupportticket')->generateIndexFile($jsst_file_directory);
                    $this->protectTicketAttachmentDirectory($jsst_file_directory);
				}
        }
        // Set everything back to normal.
        remove_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
		if($jsst_filename != '' && $jsst_filesize != ''){
			$jsst_array = array('filename' => $jsst_filename, 'filesize' => $jsst_filesize);
			return $jsst_array;
		}else{
			return false;
		}
	}

    function uploadDesktopNotificationLogo(){
        $jsst_filesize = jssupportticket::$_config['file_maximum_size'];
        if (!function_exists('wp_handle_upload')) {
            do_action('jssupportticket_load_wp_file');
        }
        if ( ! WP_Filesystem() ) {
            return false;
        }
        $this->jsst_uploadfor = 'notificationlogo';
        // Register our path override.
        add_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
        // Do our thing. WordPress will move the file to 'uploads/mycustomdir'.
        $jsst_result = array();
        $jsst_file = array(
            'name'     => sanitize_file_name($_FILES['logo_for_desktop_notfication']['name']),
            'type'     => jssupportticket::JSST_sanitizeData($_FILES['logo_for_desktop_notfication']['type']),
            'tmp_name' => jssupportticket::JSST_sanitizeData($_FILES['logo_for_desktop_notfication']['tmp_name']),
            'error'    => jssupportticket::JSST_sanitizeData($_FILES['logo_for_desktop_notfication']['error']),
            'size'     => jssupportticket::JSST_sanitizeData($_FILES['logo_for_desktop_notfication']['size']),
        ); // JSST_sanitizeData() function uses wordpress santize functions
        $jsst_uploadfilesize = $jsst_file['size'] / 1024; //kb
        if($jsst_uploadfilesize > $jsst_filesize){
            JSSTmessage::setMessage(esc_html(__('Error file size too large', 'js-support-ticket')), 'error');
            return;
        }
        $jsst_filetyperesult = wp_check_filetype(sanitize_file_name($_FILES['logo_for_desktop_notfication']['name']));
        if(!empty($jsst_filetyperesult['ext']) && !empty($jsst_filetyperesult['type'])){
            $jsst_image_file_types = JSSTincluder::getJSModel('configuration')->getConfigValue('file_extension');
            if(self::extensionListed($jsst_image_file_types, $jsst_filetyperesult['ext'])){
                $jsst_result = wp_handle_upload($jsst_file, array('test_form' => false));
                if ( $jsst_result && ! isset( $jsst_result['error'] ) ) {
                    $jsst_filename = jssupportticketphplib::JSST_basename( $jsst_result['file'] );
                    $jsst_result = JSSTincluder::getJSModel('configuration')->storeDesktopNotificationLogo($jsst_filename);
                } else {
                    JSSTmessage::setMessage($jsst_result['error'], 'error');
                }
            }
        }
        // Set everything back to normal.
        remove_filter( 'upload_dir', array($this,'jssupportticket_upload_dir'));
        return;
    }

}

?>
