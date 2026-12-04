<?php

if (!defined('ABSPATH'))
    die('Restricted Access');

/*
 * These classes are loaded from the plugin bootstrap with include_once. That
 * normally guarantees one declaration, but it deduplicates by resolved path, so
 * anything that reaches this file by a second spelling of the same path - or any
 * route that runs the bootstrap twice - redeclares the class and takes the whole
 * site down with a fatal. Returning early costs nothing and makes the file safe
 * to include however many times and by whatever route. (Roadmap 4.0-CORE-19)
 */
if (class_exists('JSSTattachmentguard')) {
    return;
}


/**
 * Attachment protection. (Roadmap 4.0-SEC-03)
 *
 * Ticket attachments are customer data — screenshots of dashboards, invoices,
 * logs with credentials in them — stored under wp-content/uploads, which is a
 * web-readable directory. Three things keep them from being world-readable, and
 * all three are needed because each one fails on its own:
 *
 *  - A dropped .htaccess / web.config denies direct requests, but only on Apache
 *    and IIS. Nginx reads neither, and no file dropped in a directory can change
 *    that: there is no per-directory configuration to drop.
 *  - So every attachment is served by PHP instead, through a route that checks
 *    who is asking before it reads a byte. That is the protection that works on
 *    every server, and the dropped files are defence in depth behind it.
 *  - And the directory name is unguessable, so a leaked URL for one attachment
 *    does not hand over the rest of the ticket.
 *
 * The other half of the job is what gets stored in the first place: a file is
 * checked by its contents, not by what its name claims, and a scanner can refuse
 * it outright.
 */
class JSSTattachmentguard {

    /** Bumped when the protection files below change, or the folders they go in. */
    const GUARD_VERSION = '510';

    /** How many bytes of a file are sniffed when looking for embedded code. */
    const SNIFF_BYTES = 4096;

    /**
     * Extensions that are never accepted, whatever the site has configured.
     *
     * An administrator can widen the allowed types; they cannot widen them to
     * include something the server might execute. Note this is not the whole
     * defence — a .php file renamed to .png is caught by the content check
     * below, not by this list.
     */
    public static function forbiddenExtensions() {
        return apply_filters('jsst_attachment_forbidden_extensions', array(
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'phtml', 'phps', 'phar',
            'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'com', 'bat', 'cmd', 'exe', 'dll', 'so',
            'jsp', 'jspx', 'asp', 'aspx', 'ashx', 'asmx', 'cfm',
            'htaccess', 'htpasswd', 'ini', 'conf',
        ));
    }

    /**
     * The "allowed file types" setting without the types that are never accepted.
     *
     * An administrator could save `php` there and believe it allowed; the
     * upload then failed with "type not allowed" and nothing said why. The
     * setting is cleaned when it is saved so the list shows what really works.
     * Other entries are kept exactly as typed.
     *
     * @return array 'list' => the cleaned comma list, 'removed' => the blocked types taken out.
     */
    public static function cleanExtensionList($jsst_list) {
        $jsst_forbidden = array_map('strtolower', self::forbiddenExtensions());
        $jsst_keep = array();
        $jsst_removed = array();
        foreach (explode(',', (string) $jsst_list) as $jsst_item) {
            $jsst_item = trim($jsst_item);
            if ($jsst_item === '') {
                continue;
            }
            if (in_array(strtolower(ltrim($jsst_item, '.')), $jsst_forbidden, true)) {
                $jsst_removed[] = strtolower(ltrim($jsst_item, '.'));
                continue;
            }
            $jsst_keep[] = $jsst_item;
        }
        return array('list' => implode(',', $jsst_keep), 'removed' => array_values(array_unique($jsst_removed)));
    }

    /** The note shown under the setting: what is never allowed, and what is listed anyway. */
    public static function extensionNote($jsst_current = '') {
        $jsst_note = esc_html(__('For safety, program and server files (such as php, exe, sh and htaccess) are never accepted, even if they are listed here.', 'js-support-ticket'));
        $jsst_clean = self::cleanExtensionList($jsst_current);
        if (!empty($jsst_clean['removed'])) {
            $jsst_note .= ' <strong>' . esc_html(sprintf(
                /* translators: %s: file types such as php */
                __('Listed now but never accepted: %s. They will be removed when you save.', 'js-support-ticket'),
                implode(', ', $jsst_clean['removed']))) . '</strong>';
        }
        return $jsst_note;
    }

    /**
     * Byte signatures that mean the file can be executed by something, whatever
     * its extension says.
     */
    private static function dangerousSignatures() {
        return array(
            '<?php'      => 'PHP',
            '<?='        => 'PHP',
            '<%'         => 'ASP',
            "\x7fELF"    => 'ELF',
            "MZ\x90"     => 'Windows executable',
            "\xca\xfe\xba\xbe" => 'Mach-O',
            '#!/'        => 'shell script',
        );
    }

    /**
     * Is this file name one that must never be stored?
     *
     * Catches the plain case and the double-extension case: "invoice.php.png"
     * has a harmless final extension, and on a server configured to hand any
     * path containing .php to the interpreter it is a live script.
     */
    public static function isDangerousName($jsst_name) {
        $jsst_name = strtolower(trim((string) $jsst_name));
        if ($jsst_name === '') {
            return true;
        }
        // A leading dot is a config file, not an attachment.
        if (strpos($jsst_name, '.') === 0) {
            return true;
        }
        $jsst_forbidden = array_map('strtolower', self::forbiddenExtensions());
        foreach (explode('.', $jsst_name) as $jsst_part) {
            if (in_array($jsst_part, $jsst_forbidden, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Read the first bytes of a file.
     *
     * Deliberately not the whole file: the signatures being looked for are at
     * the start, and a 40MB upload should not be pulled into memory to find out
     * it begins with "<?php".
     */
    private static function sniff($jsst_path) {
        if (!is_readable($jsst_path)) {
            return '';
        }
        /* Read through WP_Filesystem, then keep the head of it. WP_Filesystem
           has no byte-range read, so this reads the whole file where a plain
           fread() would have taken 4KB - the cost of going through the API
           WordPress asks plugins to use. It is bounded by the attachment size
           limit this class is enforcing in the first place, and a file too
           large to hold is one the upload has already refused. */
        $jsst_bytes = jssupportticketphplib::JSST_file_get($jsst_path);
        if ($jsst_bytes === false) {
            return '';
        }
        return jssupportticketphplib::JSST_substr($jsst_bytes, 0, self::SNIFF_BYTES);
    }

    /**
     * Check an upload before it is stored.
     *
     * @param string $jsst_tmp_path   the uploaded temporary file
     * @param string $jsst_name       the file name as it will be stored
     * @return true|string true when the file may be stored, otherwise the
     *                     reason to show, already escaped for output.
     */
    public static function validate($jsst_tmp_path, $jsst_name) {
        if (self::isDangerousName($jsst_name)) {
            return esc_html(__('That file type is not allowed.', 'js-support-ticket'));
        }
        if (!is_file($jsst_tmp_path)) {
            return esc_html(__('The upload could not be read.', 'js-support-ticket'));
        }

        $jsst_bytes = self::sniff($jsst_tmp_path);
        $jsst_extension = strtolower((string) pathinfo($jsst_name, PATHINFO_EXTENSION));

        // 1. Anything that looks like code, whatever the name claims. This is
        //    what catches a PHP file uploaded as shot.png.
        if ($jsst_bytes !== '') {
            foreach (self::dangerousSignatures() as $jsst_signature => $jsst_label) {
                if (strpos($jsst_bytes, $jsst_signature) === 0 || ($jsst_signature === '<?php' && stripos($jsst_bytes, '<?php') !== false)) {
                    return esc_html(__('That file was refused because it contains program code.', 'js-support-ticket'));
                }
            }
        }

        // 2. An image has to actually be one. getimagesize() reads the header
        //    rather than trusting the extension, so a text file called .png is
        //    refused here even when it contains nothing executable.
        $jsst_imagetypes = array('jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'ico');
        if (in_array($jsst_extension, $jsst_imagetypes, true)) {
            $jsst_info = @getimagesize($jsst_tmp_path);
            if ($jsst_info === false) {
                return esc_html(__('That file was refused because it is not the kind of image its name claims.', 'js-support-ticket'));
            }
        }

        // 3. SVG is an image that can carry script. It is only accepted when it
        //    carries none, because it is the one image type a browser will
        //    execute.
        if ($jsst_extension === 'svg' || $jsst_extension === 'svgz') {
            if (preg_match('/<script|on[a-z]+\s*=|javascript:|<foreignObject/i', $jsst_bytes)) {
                return esc_html(__('That drawing was refused because it contains script.', 'js-support-ticket'));
            }
        }

        /**
         * Malware scanning hook. (Roadmap 4.0-SEC-03)
         *
         * Return true to accept, or a string to refuse with that reason. The
         * temporary path is passed so a scanner can read the file before it is
         * anywhere permanent; nothing has been moved into place yet.
         */
        $jsst_scan = apply_filters('jsst_attachment_scan', true, $jsst_tmp_path, $jsst_name);
        if ($jsst_scan !== true) {
            return is_string($jsst_scan) && $jsst_scan !== ''
                    ? esc_html($jsst_scan)
                    : esc_html(__('That file was refused by the malware scanner on this site.', 'js-support-ticket'));
        }

        return true;
    }

    /**
     * A directory name that cannot be guessed from the ticket.
     *
     * The old name was seven letters with no repeated character, which is a much
     * smaller space than seven letters sounds, and it is the only thing between
     * a stranger and every attachment on a ticket. Existing tickets keep the
     * name stored on their row — nothing moves — so this only applies to
     * directories created from now on.
     */
    public static function randomFolderName() {
        if (function_exists('random_bytes')) {
            try {
                return bin2hex(random_bytes(16));
            } catch (Exception $jsst_e) {
                // fall through to the WordPress helper
            }
        }
        return strtolower(wp_generate_password(32, false, false));
    }

    /**
     * Is this a name this plugin could have produced for an attachment folder?
     *
     * It lives beside randomFolderName() deliberately. The two are one rule —
     * what we write, and what we are willing to read back — and when they were
     * apart they drifted: the check was written for the old seven-letter name
     * and was never widened when the names became 32 characters, so every
     * ticket created from 4.0 onwards failed a test on a folder this very file
     * had generated.
     *
     * Alphanumerics only, so a name can hold no separator, no dot and no
     * traversal, whatever length it is. Both shapes pass: the seven letters on
     * every existing ticket, and the 32 characters on every new one.
     */
    public static function isValidFolderName($jsst_name) {
        return is_string($jsst_name) && preg_match('/^[A-Za-z0-9]{7,64}$/', $jsst_name) === 1;
    }

    /**
     * The files that make a directory refuse to serve itself.
     *
     * index.php stops a listing on every server. The other two stop direct
     * requests on Apache and IIS; nothing dropped in a directory can do that on
     * Nginx, which is why serving goes through PHP.
     */
    private static function guardFiles() {
        return array(
            /* The rewrite block is for OpenLiteSpeed (5.0.9): it reads .htaccess
               for rewrite rules only and ignores Require/Deny, so before this an
               attachment opened for anybody holding its address. Apache obeys
               either block. */
            '.htaccess'  => "# Added by JS Help Desk. Ticket attachments are served by PHP after a\n"
                          . "# permission check; direct requests are refused. (Roadmap 4.0-SEC-03)\n"
                          . "<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule .* - [F,L]\n</IfModule>\n"
                          . "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
                          . "<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n",
            'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n"
                          . "    <authorization>\n      <deny users=\"*\" />\n    </authorization>\n"
                          . "  </system.webServer>\n</configuration>\n",
            'index.php'  => "<?php\n// Silence is golden.\n",
        );
    }

    /**
     * Write the protection files into one directory.
     *
     * Existing files are left alone: a site may have its own rules there, and
     * overwriting them would be a surprise with security consequences either
     * way. Plain PHP writes: the folder is in uploads and PHP made it. The
     * global $wp_filesystem was used when set, but on a host without direct
     * file access it is an FTP object that never connected, and calling it
     * ended the request with a fatal error - after the ticket was saved, so the
     * customer saw an error page and the folder was left unprotected.
     */
    public static function protectDirectory($jsst_dir) {
        if (empty($jsst_dir) || !is_dir($jsst_dir)) {
            return false;
        }
        foreach (self::guardFiles() as $jsst_file => $jsst_contents) {
            $jsst_target = rtrim($jsst_dir, '/\\') . '/' . $jsst_file;
            if (file_exists($jsst_target)) {
                /* One exception (5.0.9): an .htaccess this plugin wrote
                   itself, in an older form without the rewrite block, is
                   brought up to date. Anything else is left as it is. */
                if ($jsst_file === '.htaccess' && self::isOlderOwnHtaccess((string) @file_get_contents($jsst_target))) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                    @file_put_contents($jsst_target, $jsst_contents); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                }
                continue;
            }
            @file_put_contents($jsst_target, $jsst_contents); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        }
        return true;
    }

    /**
     * Is this an .htaccess written by an earlier version of this plugin?
     *
     * True only when every line, comments aside, is one of the deny lines
     * earlier versions wrote (4.x wrote it without "Order deny,allow"), and
     * there is no rewrite rule yet. A file with any line of the site's own is
     * never touched. (5.0.9)
     */
    private static function isOlderOwnHtaccess($jsst_contents) {
        $jsst_known = array(
            '<ifmodule mod_authz_core.c>', '<ifmodule !mod_authz_core.c>', '</ifmodule>',
            'require all denied', 'order deny,allow', 'deny from all',
        );
        $jsst_seen = 0;
        foreach (preg_split('/\r\n|\r|\n/', (string) $jsst_contents) as $jsst_line) {
            $jsst_line = strtolower(trim(preg_replace('/\s+/', ' ', $jsst_line)));
            if ($jsst_line === '' || $jsst_line[0] === '#') {
                continue;
            }
            if (!in_array($jsst_line, $jsst_known, true)) {
                return false;
            }
            $jsst_seen++;
        }
        return $jsst_seen > 0;
    }

    /**
     * The directories holding attachments that only some people may open.
     *
     * Ticket and note attachments, and the files attached to knowledge-base
     * articles and to downloads. Those last two are served by the Knowledge
     * pack's own routes, which check that the article or download is
     * published and that this visitor may see it; stored under their own
     * names in folders numbered by id, they also opened for anybody who typed
     * the address - a draft article's file or a download kept for signed-in
     * users included. Nothing the help desk shows links to them directly.
     * (5.1.0)
     *
     * Category logos (knowledgebasedata) and agent photos (staffdata) are
     * shown by direct URL on purpose and stay outside.
     */
    public static function protectedRoots() {
        $jsst_uploads = wp_upload_dir();
        if (empty($jsst_uploads['basedir'])) {
            return array();
        }
        $jsst_data = isset(jssupportticket::$_config['data_directory']) ? jssupportticket::$_config['data_directory'] : '';
        if ($jsst_data === '') {
            return array();
        }
        $jsst_base = $jsst_uploads['basedir'] . '/' . $jsst_data . '/attachmentdata';
        return apply_filters('jsst_attachment_protected_roots', array(
            $jsst_base . '/ticket',
            $jsst_base . '/note',
            $jsst_base . '/articles',
            $jsst_base . '/downloads',
        ));
    }

    /**
     * Put the protection in place.
     *
     * Called on activation, on upgrade and from the upload path. The option
     * guard keeps it to one filesystem check per site per release rather than
     * one per upload, but passing true forces it — which is what activation
     * does, so a site that has just changed its data directory is covered.
     */
    public static function ensureProtected($jsst_force = false) {
        if (!$jsst_force && get_option('jsst_attachment_guard') === self::GUARD_VERSION) {
            return;
        }
        $jsst_roots = self::protectedRoots();
        /* During activation the settings are not loaded yet, so there is no
           data directory and no root. Marking that as done left a new site
           without protection files until its first upload; now the next
           administrator visit does it. (5.0.9) */
        if (empty($jsst_roots)) {
            return;
        }
        foreach ($jsst_roots as $jsst_root) {
            if (!is_dir($jsst_root)) {
                wp_mkdir_p($jsst_root);
            }
            self::protectDirectory($jsst_root);
        }
        update_option('jsst_attachment_guard', self::GUARD_VERSION, false);
        // The files may have changed, so the next check asks the server again.
        delete_transient('jsst_attachment_exposed');
    }

    /**
     * Do the protection files actually work on this server?
     *
     * Apache with "AllowOverride None" ignores .htaccess, and Nginx never reads
     * it, so on many hosts the files above do nothing and an attachment opens
     * for anybody holding its address. Nothing used to say so. This drops a
     * small file in the ticket folder, asks the site for it over HTTP, and
     * removes it again.
     *
     * Kept for a day, so the check costs one loopback request per day at most.
     *
     * @return int 1 = files can be downloaded directly, 0 = refused, -1 = could not tell
     */
    public static function probe($jsst_force = false) {
        $jsst_cached = get_transient('jsst_attachment_exposed');
        if (!$jsst_force && $jsst_cached !== false) {
            return (int) $jsst_cached;
        }
        $jsst_result = -1;
        $jsst_roots = self::protectedRoots();
        $jsst_uploads = wp_upload_dir();
        if (!empty($jsst_roots) && !empty($jsst_uploads['basedir']) && !empty($jsst_uploads['baseurl'])) {
            $jsst_root = $jsst_roots[0];
            if (!is_dir($jsst_root)) {
                wp_mkdir_p($jsst_root);
            }
            $jsst_token = wp_generate_password(24, false);
            $jsst_file = rtrim($jsst_root, '/\\') . '/jsst-probe-' . $jsst_token . '.txt';
            if (@file_put_contents($jsst_file, $jsst_token) !== false) {
                $jsst_relative = ltrim(str_replace('\\', '/', substr($jsst_file, strlen($jsst_uploads['basedir']))), '/');
                $jsst_response = wp_remote_get($jsst_uploads['baseurl'] . '/' . $jsst_relative, array(
                    'timeout' => 5, 'redirection' => 0, 'sslverify' => false,
                ));
                @unlink($jsst_file);
                if (!is_wp_error($jsst_response)) {
                    $jsst_code = (int) wp_remote_retrieve_response_code($jsst_response);
                    $jsst_body = (string) wp_remote_retrieve_body($jsst_response);
                    $jsst_result = ($jsst_code === 200 && strpos($jsst_body, $jsst_token) !== false) ? 1 : 0;
                }
            }
        }
        set_transient('jsst_attachment_exposed', (string) $jsst_result, DAY_IN_SECONDS);
        return $jsst_result;
    }

    /**
     * Bring the protection files up to date after a plugin update. (5.0.9)
     *
     * A plugin update does not run activation, so newer protection files
     * reach an existing site here: on the first wp-admin request by an
     * administrator once GUARD_VERSION has changed. Every other request costs
     * one autoloaded option read.
     */
    public static function adminInit() {
        if (wp_doing_ajax() || !current_user_can('manage_options')) {
            return;
        }
        self::ensureProtected();
    }

    /** What to tell the administrator when probe() finds the folder open. */
    public static function exposedMessage() {
        return __('Ticket attachments can be downloaded by anyone who has the file address. Your web server ignores the protection file (.htaccess) in the attachment folder. Ask your host to allow .htaccess (AllowOverride All) for the uploads folder, or on Nginx to deny direct access to the help desk attachment folder.', 'js-support-ticket');
    }

    /**
     * A red notice on the help desk's own admin screens while the folder is
     * open. Only administrators see it, and only on help desk pages, so it
     * does not follow anyone around the rest of wp-admin.
     */
    public static function exposedNotice() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $jsst_screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $jsst_page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which screen, nothing is changed
        $jsst_ours = ($jsst_page === 'jssupportticket' || $jsst_page === 'ticket' || $jsst_page === 'configuration');
        if (!$jsst_ours && !($jsst_screen && $jsst_screen->id === 'dashboard')) {
            return;
        }
        if (self::probe() !== 1) {
            return;
        }
        echo '<div class="notice notice-error"><p><strong>' . esc_html(__('JS Help Desk:', 'js-support-ticket')) . '</strong> '
            . esc_html(self::exposedMessage()) . '</p></div>';
    }

}
