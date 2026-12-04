<?php

if (!defined('ABSPATH'))
    die('Restricted Access');

class JSSTwphdsession {

    public $jsst_sessionid;
    public $jsst_sessionexpire;
    private $jsst_sessiondata;
    private $jsst_datafor;
    private $jsst_nextsessionexpire;

    function __construct( ) {
        // add_action( 'init', array($this , 'init') );
        $this->init();

        if(in_array('sociallogin', jssupportticket::$_active_addons)){
            add_action( 'parse_request', array($this , 'jssupportticket_custom_session_handling') );

        }
    }

    function getSessionId(){
        return $this->jsst_sessionid;
    }

    /* How long a session lasts, and how long before it is extended. The
       cookie carries both, signed; a value later than these allow is refused. */
    const LIFETIME = 1800;
    const RENEW_AFTER = 3600;
    /* Clock difference between web servers tolerated in those checks. */
    const CLOCK_SLACK = 300;

    function init(){
        $jsst_valid = false;
        if (isset($_COOKIE['_wpjshd_session_'])) {
            $jsst_cookie = jssupportticket::JSST_sanitizeData(stripslashes($_COOKIE['_wpjshd_session_'])); // JSST_sanitizeData() function uses wordpress santize functions
            $jsst_user_cookie = jssupportticketphplib::JSST_explode('/', $jsst_cookie);
            /* Only a session this site issued is used: the cookie is signed,
               and its times can be no later than the site would have set
               them. A visitor could otherwise pick their own session id and
               keep its stored data for as long as they liked (reported by
               Patchstack against 5.0.9). A cookie from before 5.1.0 has no
               signature and is replaced by a new session. */
            if (is_array($jsst_user_cookie) && count($jsst_user_cookie) === 4) {
                $jsst_id = jssupportticketphplib::JSST_preg_replace("/[^A-Za-z0-9_]/", '', $jsst_user_cookie[0]);
                $jsst_expire = absint($jsst_user_cookie[1]);
                $jsst_next = absint($jsst_user_cookie[2]);
                $jsst_now = time();
                if ($jsst_id !== ''
                    && hash_equals(self::signature($jsst_id, $jsst_expire, $jsst_next), (string) $jsst_user_cookie[3])
                    && $jsst_expire <= $jsst_now + self::LIFETIME + self::CLOCK_SLACK
                    && $jsst_next <= $jsst_now + self::RENEW_AFTER + self::CLOCK_SLACK) {
                    $jsst_valid = true;
                    $this->jsst_sessionid = $jsst_id;
                    $this->jsst_sessionexpire = $jsst_expire;
                    $this->jsst_nextsessionexpire = $jsst_next;
                    // Update options session expiration
                    if ($jsst_now > $this->jsst_nextsessionexpire) {
                        $this->jshd_set_cookies_expiration();
                    }
                }
            }
        }
        if (!$jsst_valid) {
            $jsst_sessionid = $this->jshd_generate_id();
            $this->jsst_sessionid = $jsst_sessionid . get_option( '_wpjshd_session_', 0 );
            $this->jshd_set_cookies_expiration();
        }
        $this->jshd_set_user_cookies();
        return $this->jsst_sessionid;
    }

    private function jshd_set_cookies_expiration(){
        $this->jsst_sessionexpire = time() + self::LIFETIME;
        $this->jsst_nextsessionexpire = time() + self::RENEW_AFTER;
    }

    /** The cookie's signature over its id and both times, with this site's keys. */
    private static function signature($jsst_id, $jsst_expire, $jsst_next) {
        return jssupportticket::cookieSignature('_wpjshd_session_', $jsst_id . '/' . (int) $jsst_expire . '/' . (int) $jsst_next);
    }

    private function jshd_generate_id(){
        do_action('jssupportticket_load_phpass');
        $jsst_hash = new PasswordHash( 16, false );

        return jssupportticketphplib::JSST_md5( $jsst_hash->get_random_bytes( 32 ) );
    }

    private function jshd_set_user_cookies(){
        /* WordPress defines the cookie constants part way through wp-settings,
           after the mu-plugins have loaded and before the ordinary plugins do.
           This class is constructed from the plugin bootstrap, which is
           normally after that point and is not always: a copy dropped in
           mu-plugins, and the WordPress test suite, both construct it earlier,
           and an undefined constant is a fatal rather than a warning in PHP 8.
           The defaults here are WordPress's own for a site at the domain root. */
        $jsst_cookiepath   = defined('COOKIEPATH') ? COOKIEPATH : '/';
        $jsst_cookiedomain = defined('COOKIE_DOMAIN') ? COOKIE_DOMAIN : '';

        /* Read only by the server: HttpOnly, SameSite=Lax (so another site's
           form post does not carry it), and Secure on an https site. */
        $jsst_value = $this->jsst_sessionid . '/' . $this->jsst_sessionexpire . '/' . $this->jsst_nextsessionexpire;
        $jsst_value .= '/' . self::signature($this->jsst_sessionid, $this->jsst_sessionexpire, $this->jsst_nextsessionexpire);
        jssupportticketphplib::JSST_setcookie( '_wpjshd_session_', $jsst_value, $this->jsst_sessionexpire, $jsst_cookiepath, $jsst_cookiedomain, is_ssl(), true);
        $jsst_count = get_option( '_wpjshd_session_', 0 );
        update_option( '_wpjshd_session_', ++$jsst_count);
    }

    public function jssupportticket_custom_session_handling(){
        if(function_exists('session_start')){
            if(session_status() == PHP_SESSION_NONE){
                session_start();
            }
        }
    }

}

?>
