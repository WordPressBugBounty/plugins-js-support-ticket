<?php

if (!defined('ABSPATH'))
    die('Restricted Access');

class JSSTreplyModel {

    function getReplies($jsst_id) {
        if (!is_numeric($jsst_id))
            return false;
        // Data

        do_action('jsst_reset_aadon_query');
        do_action('jsst_aadon_getreplies');// to prepare any addon based query (action is defined in two addons)
        $jsst_ordering = jssupportticket::$_config['ticket_replies_ordering'];
        $jsst_ordering = strtoupper(trim($jsst_ordering)); // Normalize input

        // Allow only ASC or DESC
        if (!in_array($jsst_ordering, ['ASC', 'DESC'])) {
            $jsst_ordering = 'ASC'; // default fallback
        }
        $jsst_query = "SELECT replies.*,replies.id AS replyid,user.user_email AS useremail,viewer.display_name AS viewername,tickets.id,tickets.uid AS ticketsuid ".jssupportticket::$_addon_query['select']."
                    FROM `" . jssupportticket::$_db->prefix . "js_ticket_replies` AS replies
                    JOIN `" . jssupportticket::$_db->prefix . "js_ticket_tickets` AS tickets ON  replies.ticketid = tickets.id
                    LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_users` AS user ON  replies.uid = user.id
                    LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_users` AS viewer ON  replies.viewed_by = viewer.id
                    ".jssupportticket::$_addon_query['join']."
                    WHERE replies.is_ai_draft = 0 AND tickets.id = %d ORDER By replies.id ".$jsst_ordering;
        $jsst_query = jssupportticket::$_db->prepare($jsst_query, $jsst_id);
        jssupportticket::$jsst_data[4] = jssupportticket::$_db->get_results($jsst_query);
        do_action('jsst_reset_aadon_query');
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        $jsst_attachmentmodel = JSSTincluder::getJSModel('attachment');
        foreach (jssupportticket::$jsst_data[4] AS $jsst_reply) {
            $jsst_reply->attachments = $jsst_attachmentmodel->getAttachmentForReply($jsst_reply->id, $jsst_reply->replyid);
            $jsst_current_user = JSSTincluder::getObjectClass('user')->uid();
            $jsst_viewed_by = isset($jsst_current_user) ? $jsst_current_user : -1; //-1 for handle visitor case
            $jsst_update_required = false; // Flag to determine if the update is needed

            // Check if the reply has not been viewed
            if (empty($jsst_reply->viewed_by) && empty($jsst_reply->mergemessage)) {

                // If the current user is an admin
                if (is_admin()) {
                    // Admin viewing someone else's reply and it's not staff
                    if ($jsst_reply->uid != $jsst_current_user && empty($jsst_reply->staffid)) {
                        $jsst_update_required = true; // Mark update as required
                    }
                } else { // If the current user is not an admin

                    // Check if the 'agent' addon is active and the user is staff
                    if (in_array('agent', jssupportticket::$_active_addons) && JSSTincluder::getJSModel('agent')->isUserStaff()) {
                        // Check if the ticket owner is the reply owner
                        if ($jsst_reply->ticketsuid == $jsst_reply->uid) {
                            $jsst_update_required = true; // Mark update as required
                        }
                    } else { // If the user is not staff or the agent addon is inactive
                        // Check if the ticket owner is not the reply owner
                        if ($jsst_reply->ticketsuid != $jsst_reply->uid) {
                            $jsst_update_required = true; // Mark update as required
                        }
                    }
                }
            }
            // Execute the query if an update is required
            if ($jsst_update_required) {
                $jsst_query = jssupportticket::$_db->prepare("UPDATE `" . jssupportticket::$_db->prefix . "js_ticket_replies` SET viewed_by = %d, viewed_on = %s WHERE id = %d", $jsst_viewed_by, date_i18n('Y-m-d H:i:s'), $jsst_reply->replyid);
                jssupportticket::$_db->query($jsst_query);
            }
        }
        /* Templates read them from $jsst_data[4]; returned as well for callers
           that are not a template, such as the REST API's replies endpoint. */
        return jssupportticket::$jsst_data[4];
    }

    function getTicketNameForReplies() {
        $jsst_query = "SELECT id, ticketid AS text FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets`";
        $jsst_list = jssupportticket::$_db->get_results($jsst_query);
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        return $jsst_list;
    }

    function getRepliesForForm($jsst_id) {
        if ($jsst_id) {
            if (!is_numeric($jsst_id))
                return false;
            $jsst_query = "SELECT replies.*,tickets.id
                        FROM `" . jssupportticket::$_db->prefix . "js_ticket_replies` AS replies
                        JOIN `" . jssupportticket::$_db->prefix . "js_ticket_tickets` AS tickets ON  replies.ticketid = tickets.id
                        WHERE replies.id = %d";
            $jsst_query = jssupportticket::$_db->prepare($jsst_query, $jsst_id);
            $jsst_row = jssupportticket::$_db->get_row($jsst_query);
            if (!$jsst_row) {
                return false;
            }
            if (!current_user_can('manage_options') && !current_user_can(JSSTroles::CAP_TICKETS) && !(in_array('agent', jssupportticket::$_active_addons) && JSSTincluder::getJSModel('agent')->isUserStaff())) {
                $jsst_owns_ticket = (!JSSTincluder::getObjectClass('user')->isguest())
                    ? JSSTincluder::getJSModel('ticket')->validateTicketDetailForUser($jsst_row->id)
                    : JSSTincluder::getJSModel('ticket')->validateTicketDetailForVisitor($jsst_row->id);
                if (!$jsst_owns_ticket) {
                    return false;
                }
            }
            jssupportticket::$jsst_data[0] = $jsst_row;
            if (jssupportticket::$_db->last_error != null) {
                JSSTincluder::getJSModel('systemerror')->addSystemError(); // if there is an error add it to system errorrs
            }
        }
        return;
    }

    function storeReplies($jsst_data) {
        /* Duplicate replies are caught just before the row is written, by
           JSSTsubmitguard. The old check here refused ANY second reply by the
           same user within 7 seconds - a different message included - while a
           retry after 7 seconds got through. */
        //validate reply for break down
        $jsst_ticketid   = $jsst_data['ticketrandomid'];
        $jsst_hash       = $jsst_data['hash'];
        $jsst_query = jssupportticket::$_db->prepare("SELECT id FROM `".jssupportticket::$_db->prefix."js_ticket_tickets` WHERE ticketid=%s
        AND IF(`hash` is NULL,true,`hash`=%s) ", $jsst_ticketid, $jsst_hash);
        $jsst_id = jssupportticket::$_db->get_var($jsst_query);
        if($jsst_id != $jsst_data['ticketid']){
            return;
        }//end

        /* Ownership, proved rather than assumed. The check above matches the
           tracking id and a hash computed from the ticket id with no secret, so
           it proves only that the sender knows the tracking id - not that the
           ticket is theirs (security report, 28 September 2026). A customer
           replies to their own ticket, a guest to the ticket their tracking
           token opened - the same two tests this model already applies before
           showing a ticket. Staff, administrators, automations and email
           piping (ticketviaemail, set only by the piping code; the web
           controller strips it) are authorised further down / by their route. */
        $jsst_viaemail = isset($jsst_data['ticketviaemail']) && $jsst_data['ticketviaemail'] == 1;
        /* Help-desk staff by role count as staff here too: the free plugin's
           Help Desk Agent and Light Agent roles (JSSTroles::CAP_TICKETS), not only
           administrators and agents on the Agents & Teams screen. Leaving them
           out refused every reply a role agent wrote ("You can only reply to
           your own tickets.", reported 6 Oct 2026). */
        if (!$jsst_viaemail && !JSSTcapability::isSystem() && !current_user_can('manage_options')
                && !current_user_can(JSSTroles::CAP_TICKETS)
                && !(in_array('agent', jssupportticket::$_active_addons) && JSSTincluder::getJSModel('agent')->isUserStaff())) {
            $jsst_owns_ticket = (!JSSTincluder::getObjectClass('user')->isguest())
                ? JSSTincluder::getJSModel('ticket')->validateTicketDetailForUser($jsst_id)
                : JSSTincluder::getJSModel('ticket')->validateTicketDetailForVisitor($jsst_id);
            if (true !== $jsst_owns_ticket) {
                JSSTmessage::setMessage(esc_html(__('You can only reply to your own tickets.', 'js-support-ticket')), 'error');
                return;
            }
        }

        $jsst_ticketviaemailstaffid = 0;
        // set in Email Piping
        if(isset($jsst_data['staffid'])){
            $jsst_ticketviaemailstaffid = $jsst_data['staffid'];
            unset($jsst_data['staffid']);
        }
        if ( in_array('agent',jssupportticket::$_active_addons) && JSSTincluder::getJSModel('agent')->isUserStaff()) {
            $jsst_allowed = JSSTincluder::getJSModel('userpermissions')->checkPermissionGrantedForTask('Reply Ticket');
            if ($jsst_allowed != true) {
                JSSTmessage::setMessage(esc_html(__('You are not allowed', 'js-support-ticket')), 'error', 'agent-permissions');
                return;
            }
            // The role may reply; this ticket has to be one the agent may see.
            // staffMayOpenTicket() as well: the visibility check alone said
            // nothing without its module, so any ticket could be answered. (5.0.7)
            if (!isset($jsst_data['ticketid']) || !JSSTincluder::getJSModel('ticket')->staffMayOpenTicket($jsst_data['ticketid'])
                    || JSSTincluder::getJSModel('ticket')->isOutOfScopeForAgent($jsst_data['ticketid'], 'ticket.reply')) {
                JSSTmessage::setMessage(esc_html(__('This ticket is outside the tickets you can work on.', 'js-support-ticket')), 'error', 'agent-permissions');
                return;
            }
        }
        /* A light agent holds the queue capability but not the reply one: they
           read tickets and write internal notes, and nothing they write ever
           reaches a customer. Only people who work the queue are tested — a
           customer holds neither capability and gets here through their own
           ticket, whose ownership the id and hash check above has already
           established. (Roadmap 4.0-SEC-04) */
        if (current_user_can(JSSTroles::CAP_TICKETS) && !JSSTroles::canReplyPublicly()) {
            JSSTmessage::setMessage(esc_html(__('You are not allowed to reply to the customer on this ticket.', 'js-support-ticket')), 'error');
            return;
        }
        // check whether ticket is closed or not incase of ticket viw email
        if(isset($jsst_data['ticketviaemail']) && $jsst_data['ticketviaemail'] == 1){
            if(jssupportticket::$_config['reply_to_closed_ticket'] != 1){
                $jsst_closed = JSSTincluder::getJSModel('ticket')->checkActionStatusSame($jsst_data['ticketid'],array('action' => 'closeticket'));
                if($jsst_closed == false){
                    JSSTincluder::getJSModel('email')->sendMail(1, 14, $jsst_data['ticketid']); // Mailfor, Reply Ticket
                    return;
                }
                // check this ticket is not assign to any one
                if( JSSTincluder::getJSModel('ticket')->isTicketAssigned($jsst_data['ticketid']) == false){
                    // if not assigned then assign to me
                    $jsst_data['assigntome'] = 1;
                }
            }
        }
        $jsst_sendEmail = true;
        $jsst_staffid = 0;
        if (!JSSTincluder::getObjectClass('user')->isguest()) {
            //$jsst_current_user = get_userdata(JSSTincluder::getObjectClass('user')->uid());
            $jsst_currentUserName = JSSTincluder::getObjectClass('user')->fullname();
            if( in_array('agent',jssupportticket::$_active_addons) ){
                //$jsst_staffid = JSSTincluder::getJSModel('agent')->getStaffId($jsst_current_user->ID);
				$jsst_staffid = JSSTincluder::getJSModel('agent')->getStaffId(JSSTincluder::getObjectClass('user')->uid());
            }
        } else {
            $jsst_currentUserName = '';
        }

        if($jsst_staffid == 0 && $jsst_ticketviaemailstaffid != 0){
            $jsst_staffid = $jsst_ticketviaemailstaffid;
        }

        //check the assign to me on reply
        if (isset($jsst_data['assigntome']) && $jsst_data['assigntome'] == 1) {
            JSSTincluder::getJSModel('ticket')->ticketAssignToMe($jsst_data['ticketid'], $jsst_staffid);
        }
        /* These two names come from outside: a piped e-mail's From name (any
           text the sender chose, decoded from MIME) and the autopilot setting.
           They are read before JSST_sanitizeData() below and written back
           over the cleaned value, so they are cleaned here. Every screen
           escapes the name today; this keeps markup out of the table. */
        if(isset($jsst_data['ticketviaemail'])){
            if($jsst_data['ticketviaemail'] == 1)
                $jsst_currentUserName = sanitize_text_field((string) (isset($jsst_data['name']) ? $jsst_data['name'] : ''));
        }
        // An autopilot reply is stored while impersonating an administrator, so
        // without this the customer sees that administrator's display name on a
        // machine-written message and the configured autopilot name is ignored.
        if(isset($jsst_data['ticketviaautopilot']) && $jsst_data['ticketviaautopilot'] == 1){
            $jsst_currentUserName = sanitize_text_field((string) (isset($jsst_data['name']) ? $jsst_data['name'] : ''));
        }
        /* Always a new row. No caller edits through here, and a kept id let the
           table overwrite any reply by number (security report, 1 Nov 2026). */
        $jsst_data['id'] = '';
        $jsst_data['status'] = isset($jsst_data['status']) ? $jsst_data['status'] : '';
        $jsst_data['closeonreply'] = isset($jsst_data['closeonreply']) ? $jsst_data['closeonreply'] : '';
        $jsst_data['ticketviaemail'] = isset($jsst_data['ticketviaemail']) ? $jsst_data['ticketviaemail'] : 0;
        $jsst_tempmessage = isset($jsst_data['jsticket_message']) ? $jsst_data['jsticket_message'] : '';
        $jsst_data = jssupportticket::JSST_sanitizeData($jsst_data); // JSST_sanitizeData() function uses wordpress santize functions
        if(isset($jsst_data['ticketviaemail']) && $jsst_data['ticketviaemail'] == 1){
            /* A reply that came in by e-mail is HTML somebody else wrote, and it
               was stored as it arrived: the piping add-ons only take out style
               and script blocks. Filtered like every other reply now, so a mail
               cannot carry event handlers, forms or iframes into the thread or
               into the notification mails built from it. (5.0.6) */
            $jsst_data['message'] = JSSTincluder::getJSModel('jssupportticket')->getSanitizedTicketText($jsst_tempmessage);
        }elseif(isset($jsst_data['ticketviaautopilot']) && $jsst_data['ticketviaautopilot'] == 1){
            /* Model output, shaped by whatever the customer wrote: filtered like
               any other reply, so it cannot carry markup into the thread or the
               notification e-mails built from the stored text. (5.0.7) */
            $jsst_data['message'] = JSSTincluder::getJSModel('jssupportticket')->getSanitizedTicketText($jsst_tempmessage);
        }else{
            /* The form's own value first, exactly as before. A reply written by
               code — an automation rule, the REST API, an inbound webhook —
               arrives in $jsst_data and never in $_POST, and reading only the
               request meant every one of those saved an empty body and was
               refused as empty. (Roadmap 5.0-AUT-01, 5.0-API-01) */
            $jsst_posted = wp_unslash($_POST['jsticket_message'] ?? '');
            if ($jsst_posted === '' && $jsst_tempmessage !== '') {
                $jsst_posted = $jsst_tempmessage;
            }
            $jsst_data['message'] = JSSTincluder::getJSModel('jssupportticket')->getSanitizedTicketText($jsst_posted);
        }
        if(empty($jsst_data['message'])){
            JSSTmessage::setMessage(esc_html(__('Message field cannot be empty', 'js-support-ticket')), 'error');
            return false;
        }
        //check signature
        /* The admin reply form sends one radio choice, `signaturechoice`;
           other forms still send the three separate boxes. Turned into the
           three here so there is one path below. */
        if (isset($jsst_data['signaturechoice'])) {
            unset($jsst_data['ownsignature'], $jsst_data['departmentsignature'], $jsst_data['nonesignature']);
            if ($jsst_data['signaturechoice'] === 'own') {
                $jsst_data['ownsignature'] = 1;
            } elseif ($jsst_data['signaturechoice'] === 'department') {
                $jsst_data['departmentsignature'] = 1;
            } else {
                $jsst_data['nonesignature'] = 1;
            }
        }
        if (!isset($jsst_data['nonesignature'])) {
            if (isset($jsst_data['ownsignature']) && $jsst_data['ownsignature'] == 1) {
                if (is_admin()) {
                    $jsst_data['message'] .= '<br/>' . get_user_meta(JSSTincluder::getObjectClass('user')->uid(), 'jsst_signature', true);
                } elseif(in_array('agent',jssupportticket::$_active_addons)) {
                    $jsst_data['message'] .= '<br/>' . JSSTincluder::getJSModel('agent')->getMySignature();
                }
            }
            if (isset($jsst_data['departmentsignature']) && $jsst_data['departmentsignature'] == 1) {
                $jsst_data['message'] .= '<br/>' . JSSTincluder::getJSModel('department')->getSignatureByID($jsst_data['departmentid']);
            }
        }

        $jsst_data['created'] = date_i18n('Y-m-d H:i:s');
        $jsst_data['name'] = $jsst_currentUserName;
        $jsst_data['staffid'] = $jsst_staffid;

        /* One reply per submission (JSSTsubmitguard): the same person sending
           the same text to the same ticket again within ten minutes - a double
           click, a slow upload resent - is recorded once. A different message
           is always accepted. Guests are told apart by the address they reply
           from, since they all share user id 0. */
        include_once JSST_PLUGIN_PATH . 'includes/classes/submitguard.php';
        $jsst_guardkey = JSSTsubmitguard::key('reply', array(
            (int) $jsst_data['ticketid'],
            isset($jsst_data['uid']) ? (int) $jsst_data['uid'] : 0,
            isset($jsst_data['emailfrom']) ? $jsst_data['emailfrom'] : (isset($jsst_data['email']) ? $jsst_data['email'] : ''),
            isset($jsst_data['message']) ? $jsst_data['message'] : '',
        ));
        $jsst_claim = JSSTsubmitguard::claim($jsst_guardkey);
        if (true !== $jsst_claim) {
            if ((int) $jsst_claim > 0) {
                JSSTmessage::setMessage(esc_html(__('Your reply was already posted, so it was not added twice.', 'js-support-ticket')), 'updated');
                return (int) $jsst_claim;
            }
            JSSTmessage::setMessage(esc_html(__('Your reply is still being posted. Please wait a moment and refresh the ticket before sending it again.', 'js-support-ticket')), 'error');
            return false;
        }

        $jsst_row = JSSTincluder::getJSTable('replies');

        $jsst_data = JSSTincluder::getJSmodel('jssupportticket')->stripslashesFull($jsst_data);// remove slashes with quotes.
        $jsst_error = 0;
        // Returned at the end. Email piping stores the attachments that arrived
        // with a mailed reply itself, after this returns, and had no id to hang
        // them on: every one of them was filed against reply 0 and never
        // appeared under the reply it came with. (Roadmap 4.0-OPS-01)
        $jsst_replyid = 0;
        if (!$jsst_row->bind($jsst_data)) {
            $jsst_error = 1;
        }
        if (!$jsst_row->store()) {
            $jsst_error = 1;
        }
        if ($jsst_error == 1) {
            JSSTsubmitguard::release($jsst_guardkey);
        } else {
            JSSTsubmitguard::done($jsst_guardkey, (int) $jsst_row->id);
        }

        /* An AI answer held for a person to approve is not a reply yet: the
           customer has received nothing. It must not mark the ticket Replied
           or answered (that dropped it out of the new and unanswered lists),
           email the customer, or notify anyone. Approving it stores a fresh,
           real reply through this same method, which does all of that then. */
        $jsst_isdraft = !empty($jsst_data['is_ai_draft']);
        if ($jsst_error == 0 && $jsst_isdraft) {
            $jsst_replyid = $jsst_row->id;
            $jsst_sendEmail = false;
            $jsst_messagetype = esc_html(__('Successfully', 'js-support-ticket'));
        } elseif ($jsst_error == 0) {
            $jsst_replyid = $jsst_row->id;
            //tickets attachments store
            $jsst_data['replyattachmentid'] = $jsst_replyid;
            JSSTincluder::getJSModel('attachment')->storeAttachments($jsst_data);
            //reply stored change action
            if (is_admin()){
                JSSTincluder::getJSModel('ticket')->setStatus(4, $jsst_data['ticketid']); // 4 -> waiting for customer reply
                if(in_array('timetracking', jssupportticket::$_active_addons)){
                    JSSTincluder::getJSModel('timetracking')->storeTimeTaken($jsst_data,$jsst_replyid,1);// to store time for reply 1 is to identfy that current record is reply
                }
            }else {
                if ( in_array('agent',jssupportticket::$_active_addons) && JSSTincluder::getJSModel('agent')->isUserStaff()){
                    JSSTincluder::getJSModel('ticket')->setStatus(4, $jsst_data['ticketid']); // 4 -> waiting for customer reply
                    $jsst_data['staffid'] = $jsst_staffid;
                    if(in_array('timetracking', jssupportticket::$_active_addons)){
                        JSSTincluder::getJSModel('timetracking')->storeTimeTaken($jsst_data,$jsst_replyid,1);// to store time for reply 1 is to identfy that current record is reply
                    }

                }else{
                    JSSTincluder::getJSModel('ticket')->setStatus(2, $jsst_data['ticketid']); // 2 -> waiting for admin/staff reply
                }
            }
            JSSTincluder::getJSModel('ticket')->updateLastReply($jsst_data['ticketid']);
            // The reply is stored, so the draft of it is no longer a draft.
            // Leaving it would offer the agent their own sent text back as a
            // recovered draft, which reads like the reply failed to send.
            // (Roadmap 4.0-UX-04)
            if (class_exists('JSSTdraft')) {
                JSSTdraft::discardForTicket(get_current_user_id(), $jsst_data['ticketid']);
            }
            JSSTmessage::setMessage(esc_html(__('Reply posted', 'js-support-ticket')), 'updated');
            $jsst_messagetype = esc_html(__('Successfully', 'js-support-ticket'));

            // Reply notification
            if(in_array('notification', jssupportticket::$_active_addons)){
                // Get Ticket Staffid
                $jsst_ticketstaffid = JSSTincluder::getJSModel('ticket')->getStaffIdById($jsst_data['ticketid']);
                $jsst_ticketuid = JSSTincluder::getJSModel('ticket')->getUIdById($jsst_data['ticketid']);

                // to admin
                $jsst_dataarray = array();
                $jsst_dataarray['title'] = esc_html(__("Reply posted on ticket","js-support-ticket"));
                $jsst_dataarray['body'] =  JSSTincluder::getJSModel('ticket')->getTicketSubjectById($jsst_data['ticketid']);

                // To admin
                $jsst_devicetoken = JSSTincluder::getJSModel('notification')->checkSubscriptionForAdmin();
                if($jsst_devicetoken){
                    $jsst_dataarray['link'] = admin_url("admin.php?page=ticket&jstlay=ticketdetail&jssupportticketid=".esc_attr($jsst_data['ticketid']));
                    $jsst_dataarray['devicetoken'] = $jsst_devicetoken;
                    $jsst_value = jssupportticket::$_config[md5(JSTN)];
                    if($jsst_value != ''){
                      do_action('jsst_send_push_notification',$jsst_dataarray);
                    }else{
                      do_action('jsst_resetnotificationvalues');
                    }
                }

                $jsst_dataarray['link'] = jssupportticket::makeUrl(array('jstmod'=>'ticket', 'jstlay'=>'ticketdetail', "jssupportticketid"=>$jsst_data['ticketid'],'jsstpageid'=>jssupportticket::getPageid()));
                if($jsst_ticketuid != 0 && ($jsst_ticketuid != JSSTincluder::getObjectClass('user')->uid())){
                    $jsst_devicetoken = JSSTincluder::getJSModel('notification')->getUserDeviceToken($jsst_ticketuid);
                    $jsst_dataarray['devicetoken'] = $jsst_devicetoken;
                    if($jsst_devicetoken != '' && !empty($jsst_devicetoken)){
                        $jsst_value = jssupportticket::$_config[md5(JSTN)];
                        if($jsst_value != ''){
                          do_action('jsst_send_push_notification',$jsst_dataarray);
                        }else{
                          do_action('jsst_resetnotificationvalues');
                        }
                    }
                }

                if($jsst_ticketstaffid != 0 && ($jsst_ticketuid != $jsst_staffid)){
                    $jsst_devicetoken = JSSTincluder::getJSModel('notification')->getUserDeviceToken($jsst_ticketstaffid);
                    $jsst_dataarray['devicetoken'] = $jsst_devicetoken;
                    if($jsst_devicetoken != '' && !empty($jsst_devicetoken)){
                        $jsst_value = jssupportticket::$_config[md5(JSTN)];
                        if($jsst_value != ''){
                          do_action('jsst_send_push_notification',$jsst_dataarray);
                        }else{
                          do_action('jsst_resetnotificationvalues');
                        }
                    }
                }
                if($jsst_ticketuid == 0){ // for visitor
                    $jsst_tokenarray['emailaddress'] = JSSTincluder::getJSModel('ticket')->getTicketEmailById($jsst_data['ticketid']);
                    $jsst_tokenarray['trackingid'] = JSSTincluder::getJSModel('ticket')->getTrackingIdById($jsst_data['ticketid']);
                    $jsst_tokenarray['sitelink']=JSSTincluder::getJSModel('jssupportticket')->getEncriptedSiteLink();
                    $jsst_token = wp_json_encode($jsst_tokenarray);
                    include_once JSST_PLUGIN_PATH . 'includes/encoder.php';
                    $jsst_encoder = new JSSTEncoder();
                    $jsst_encryptedtext = $jsst_encoder->encrypt($jsst_token);
                    $jsst_dataarray['link'] = jssupportticket::makeUrl(array('jstmod'=>'ticket' ,'task'=>'showticketstatus','action'=>'jstask','token'=>$jsst_encryptedtext,'jsstpageid'=>jssupportticket::getPageid()));
                    $jsst_notificationid = JSSTincluder::getJSModel('ticket')->getNotificationIdById($jsst_data['ticketid']);
                    $jsst_devicetoken = JSSTincluder::getJSModel('notification')->getUserDeviceToken($jsst_notificationid,0);
                    if($jsst_devicetoken != '' && !empty($jsst_devicetoken)){
                        $jsst_value = jssupportticket::$_config[md5(JSTN)];
                        if($jsst_value != ''){
                          do_action('jsst_send_push_notification',$jsst_dataarray);
                        }else{
                          do_action('jsst_resetnotificationvalues');
                        }
                    }
                }
            }
            // End notification
        }else {
            JSSTincluder::getJSModel('systemerror')->addSystemError(); // if there is an error add it to system errorrs
            JSSTmessage::setMessage(esc_html(__('Reply posted', 'js-support-ticket')), 'error');
            $jsst_messagetype = esc_html(__('Error', 'js-support-ticket'));
            $jsst_sendEmail = false;
        }

        /* for activity log */
        $jsst_ticketid = $jsst_data['ticketid']; // get the ticket id
        $jsst_current_user = JSSTincluder::getObjectClass('user')->getJSSTCurrentUser(); // to get current user name
        $jsst_currentUserName = isset($jsst_current_user->display_name) ? $jsst_current_user->display_name : esc_html(__('Guest', 'js-support-ticket'));
        $jsst_eventtype = 'REPLIED_TICKET';
        $jsst_message = esc_html(__('Ticket is replied by', 'js-support-ticket')) . " ( " . esc_html($jsst_currentUserName) . " ) ";
        if ($jsst_isdraft) {
            $jsst_eventtype = 'AI_DRAFT';
            $jsst_message = esc_html(__('AI draft saved, waiting for a person to approve it', 'js-support-ticket'));
        }
        if(JSSTmergedaddon::featureEnabled('tickethistory')){
            JSSTincluder::getJSModel('tickethistory')->addActivityLog($jsst_ticketid, 1, $jsst_eventtype, $jsst_message, $jsst_messagetype);
        }

        // Send Emails
        if ($jsst_sendEmail == true) {
            if (current_user_can('manage_options') || (in_array('agent', jssupportticket::$_active_addons) && JSSTincluder::getJSModel('agent')->isUserStaff())) {
                JSSTincluder::getJSModel('email')->sendMail(1, 4, $jsst_ticketid); // Mailfor, Reply Ticket
            } else {
                JSSTincluder::getJSModel('email')->sendMail(1, 5, $jsst_ticketid); // Mailfor, Reply Ticket
            }
            $jsst_ticketreplyobject = jssupportticket::$_db->get_row(jssupportticket::$_db->prepare("SELECT * FROM `" . jssupportticket::$_db->prefix . "js_ticket_replies` WHERE id = %d", $jsst_replyid));
            do_action('jsst-ticketreply', $jsst_ticketreplyobject);
        }
        // if Close on reply is cheked
        if ($jsst_data['closeonreply'] == 1) {
            JSSTincluder::getJSModel('ticket')->closeTicket($jsst_ticketid);
        }
        return $jsst_replyid;

        return;
    }

    function checkIsReplyDuplicate($jsst_data){
        if(empty($jsst_data)) return false;
        
        $jsst_curdate = date_i18n('Y-m-d H:i:s');
        $jsst_inquery = '';
        if (isset($jsst_data['ticketviaemail']) && $jsst_data['ticketviaemail'] == 1) {
            $jsst_inquery .= " AND ticketviaemail = 1";
        }
        /* The piping condition belongs in the WHERE clause. It used to be
           appended after ORDER BY ... LIMIT 1, which is not valid SQL, so for
           piped replies this check never ran. */
        $jsst_query = jssupportticket::$_db->prepare("SELECT created FROM `" . jssupportticket::$_db->prefix . "js_ticket_replies` WHERE ticketid = %d AND uid = %d" . $jsst_inquery . " ORDER BY created DESC LIMIT 1", $jsst_data['ticketid'], $jsst_data['uid']);
        $jsst_datetime = jssupportticket::$_db->get_var($jsst_query);
        if($jsst_datetime){
            $jsst_diff = jssupportticketphplib::JSST_strtotime($jsst_curdate) - jssupportticketphplib::JSST_strtotime($jsst_datetime);
            if($jsst_diff <= 7){
                return false;
            }
        }
        return true;
    }

    function getLastReply($jsst_ticketid) {
        if (!is_numeric($jsst_ticketid))
            return false;
        $jsst_query = jssupportticket::$_db->prepare("SELECT created FROM `" . jssupportticket::$_db->prefix . "js_ticket_replies` WHERE ticketid =  %d ORDER BY created desc", $jsst_ticketid);
        $jsst_lastreply = jssupportticket::$_db->get_var($jsst_query);
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError(); // if there is an error add it to system errorrs
        }
        return $jsst_lastreply;
    }

    function removeTicketReplies($jsst_ticketid) {
        if(!is_numeric($jsst_ticketid)) return false;
        jssupportticket::$_db->delete(jssupportticket::$_db->prefix . 'js_ticket_replies', array('ticketid' => $jsst_ticketid));
        return;
    }

    function getReplyDataByID() {
        $jsst_replyid = JSSTrequest::getVar('val');
        $jsst_nonce = JSSTrequest::getVar('_wpnonce');
        if (! wp_verify_nonce( $jsst_nonce, 'get-reply-data-by-id-'.$jsst_replyid) ) {
            die( esc_html__( 'Security check Failed', 'js-support-ticket' ) );
        }
        if(!is_numeric($jsst_replyid)) return false;
        // --- SECURITY & PERMISSION FIX ---
        // Administrators, agents the add-on grants 'Edit Reply' to, and roles
        // holding CAP_EDIT. Nobody else amends a reply that has already gone out.
        if (!JSSTroles::canEditReply()) {
            return false; 
        }
        $jsst_query = "SELECT reply.id AS replyid, reply.message AS message
                    FROM `" . jssupportticket::$_db->prefix . "js_ticket_replies` AS reply
                    WHERE reply.id =  %d";
        $jsst_query = jssupportticket::$_db->prepare($jsst_query, $jsst_replyid);
        $jsst_lastreply = jssupportticket::$_db->get_row($jsst_query);
        if (!$jsst_lastreply) {
            return false;
        }
        // Through the viewer filter first, as when the reply is shown (5.1.1).
        $jsst_lastreply->message = jssupportticketphplib::JSST_htmlentities(JSSTincluder::getJSModel('jssupportticket')->untrustedHtml((string) $jsst_lastreply->message));

        return wp_json_encode($jsst_lastreply);
    }

    function getAttachmentByReplyId($jsst_id){
        if(!is_numeric($jsst_id)) return false;
        $jsst_query = "SELECT attachment.filename , ticket.attachmentdir, ticket.id AS jsst_ticketid
                    FROM `" . jssupportticket::$_db->prefix . "js_ticket_attachments` AS attachment
                    JOIN `" . jssupportticket::$_db->prefix . "js_ticket_tickets` AS ticket ON ticket.id = attachment.ticketid AND attachment.replyattachmentid = %d";
        $jsst_query = jssupportticket::$_db->prepare($jsst_query, $jsst_id);
        $jsst_replyattachments = jssupportticket::$_db->get_results($jsst_query);
        if (!empty($jsst_replyattachments) && !current_user_can('manage_options') && !(current_user_can(JSSTroles::CAP_TICKETS) || (in_array('agent', jssupportticket::$_active_addons) && JSSTincluder::getJSModel('agent')->isUserStaff()))) {
            $jsst_ticketid = $jsst_replyattachments[0]->jsst_ticketid;
            $jsst_owns_ticket = (!JSSTincluder::getObjectClass('user')->isguest())
                ? JSSTincluder::getJSModel('ticket')->validateTicketReadForUser($jsst_ticketid)
                : JSSTincluder::getJSModel('ticket')->validateTicketDetailForVisitor($jsst_ticketid);
            if (!$jsst_owns_ticket) {
                return array();
            }
        }
        return $jsst_replyattachments;
    }

    function editReply($jsst_data) {
        if (empty($jsst_data))
            return false;

        // --- SECURITY & PERMISSION FIX ---
        // Administrators, agents the add-on grants 'Edit Reply' to, and roles
        // holding CAP_EDIT. Nobody else amends a reply that has already gone out.
        if (!JSSTroles::canEditReply()) {
            JSSTmessage::setMessage(esc_html(__('You are not allowed to edit this reply', 'js-support-ticket')), 'error');
            return false;
        }
        // --- END PERMISSION FIX ---

        
        if (!is_numeric($jsst_data['reply-replyid']) || !is_numeric($jsst_data['reply-tikcetid']))
            return false;
        $jsst_query = jssupportticket::$_db->prepare("SELECT ticketid FROM `" . jssupportticket::$_db->prefix . "js_ticket_replies` WHERE id = %d", $jsst_data['reply-replyid']);
        $jsst_actual_ticketid = jssupportticket::$_db->get_var($jsst_query);
        if ($jsst_actual_ticketid != $jsst_data['reply-tikcetid'])
            return false;
        // And a ticket this agent may open: the permission says what, not where.
        if (!current_user_can('manage_options') && !JSSTincluder::getJSModel('ticket')->staffMayOpenTicket($jsst_actual_ticketid)) {
            JSSTmessage::setMessage(esc_html(__('You are not allowed to edit this reply', 'js-support-ticket')), 'error');
            return false;
        }
        $jsst_desc = JSSTincluder::getJSModel('jssupportticket')->getSanitizedTicketText($jsst_data['jsticket_replytext']); // use jsticket_message to avoid conflict

        $jsst_row = JSSTincluder::getJSTable('replies');
        if (!$jsst_row->update(array('id' => $jsst_data['reply-replyid'], 'message' => $jsst_desc))) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        return;
    }

    function storeMergeTicketReplies($jsst_reply,$jsst_ticketid){
        if(!is_string($jsst_reply))
            return false;
        $jsst_id          = $jsst_ticketid;
        $jsst_user_id        = JSSTincluder::getObjectClass('user')->uid();
        $jsst_username       = JSSTincluder::getJSModel('jssupportticket')->getUserNameById($jsst_user_id);
        $jsst_query_array    = array(
            'uid'       => $jsst_user_id,
            'ticketid'  => $jsst_id,
            'name'      => $jsst_username,
            'message'   => $jsst_reply,
            'status'    => 1,
            'created'   => date_i18n('Y-m-d H:i:s'),
            'mergemessage'   => 1,
        );
        jssupportticket::$_db->replace(jssupportticket::$_db->prefix . 'js_ticket_replies', $jsst_query_array);
        if (jssupportticket::$_db->last_error == null) {
            JSSTmessage::setMessage(esc_html(__('Reply Has been Posted', 'js-support-ticket')), 'updated');
            $jsst_messagetype = esc_html(__('Successfully', 'js-support-ticket'));
        }else {
            JSSTincluder::getJSModel('systemerror')->addSystemError(); // if there is an error add it to system errorrs
            JSSTmessage::setMessage(esc_html(__('Reply Has Not been Posted', 'js-support-ticket')), 'error');
            $jsst_messagetype = esc_html(__('Error', 'js-support-ticket'));
        }
    }

    function getTicketLastReplyById($jsst_ticketid) {
        if (!is_numeric($jsst_ticketid))
            return false;
        $jsst_query = jssupportticket::$_db->prepare("SELECT message FROM `" . jssupportticket::$_db->prefix . "js_ticket_replies` WHERE ticketid =  %d ORDER BY created desc LIMIT 1", $jsst_ticketid);
        $jsst_lastreply = jssupportticket::$_db->get_var($jsst_query);
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError(); // if there is an error add it to system errorrs
        }
        return $jsst_lastreply;
    }
    function getUserNameFromReplyById($jsst_replyid) { // name field value is empty in some old tickets
        if (!is_numeric($jsst_replyid))
            return false;
		$jsst_name = "";
        $jsst_query = "SELECT user.*, reply.ticketid AS jsst_reply_ticketid
			FROM `" . jssupportticket::$_db->prefix . "js_ticket_replies` AS reply
			JOIN `" . jssupportticket::$_db->prefix . "js_ticket_users` AS user ON reply.uid = user.id
			WHERE reply.id =  %d";
        $jsst_query = jssupportticket::$_db->prepare($jsst_query, $jsst_replyid);
        $jsst_replyuser = jssupportticket::$_db->get_row($jsst_query);
        if ($jsst_replyuser && !current_user_can('manage_options') && !current_user_can(JSSTroles::CAP_TICKETS) && !(in_array('agent', jssupportticket::$_active_addons) && JSSTincluder::getJSModel('agent')->isUserStaff())) {
            $jsst_owns_ticket = (!JSSTincluder::getObjectClass('user')->isguest())
                ? JSSTincluder::getJSModel('ticket')->validateTicketDetailForUser($jsst_replyuser->jsst_reply_ticketid)
                : JSSTincluder::getJSModel('ticket')->validateTicketDetailForVisitor($jsst_replyuser->jsst_reply_ticketid);
            if (!$jsst_owns_ticket) {
                return "";
            }
        }
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError(); // if there is an error add it to system errorrs
        }
		if(isset($jsst_replyuser)){
            $jsst_name = $jsst_replyuser->name;
			if($jsst_name == ""){
				$jsst_name = $jsst_replyuser->display_name;
			}
			if($jsst_name == ""){
				$jsst_name = $jsst_replyuser->user_nicename;
			}
		}
		return $jsst_name;
    }

    function markedAsAiPoweredReply() {
        $jsst_nonce = JSSTrequest::getVar('_wpnonce');

        if (!wp_verify_nonce($jsst_nonce, 'ai-powered-reply')) {
            wp_die(esc_html__( 'Security check failed', 'js-support-ticket' ));
        }

        // Force both status and id to be integers using (int)
        // This is the "Brick Wall" that stops SQL injection for numbers
        $jsst_status = (int) JSSTrequest::getVar('status');
        $jsst_type   = JSSTrequest::getVar('type');
        $jsst_id     = (int) JSSTrequest::getVar('id');

        if ($jsst_id <= 0 || !in_array($jsst_type, ['ticket', 'reply'])) {
            return false;
        }

        $jsst_table = ($jsst_type === 'ticket') ? 'js_ticket_tickets' : 'js_ticket_replies';

        $jsst_ticketid = $jsst_id;
        if ($jsst_type === 'reply') {
            $jsst_ticketid = jssupportticket::$_db->get_var(jssupportticket::$_db->prepare("SELECT ticketid FROM `" . jssupportticket::$_db->prefix . "js_ticket_replies` WHERE id = %d", $jsst_id));
        }
        /* Who may say whether a reply is a good example. (Roadmap 6.0-AI-01)
         *
         * Not the customer. The gate here let anybody through who *owned the
         * ticket*, which is the right test for reading a ticket and the wrong
         * one for this: the flag decides whether one of your agents' replies is
         * offered to another agent on a different ticket, so a customer setting
         * it would be reaching into work that is not theirs. Both screens have
         * only ever drawn the control for staff, but a control hidden in the
         * markup and open at the endpoint is not hidden - the URL survives in a
         * bookmark and in anybody's history.
         *
         * And for staff it is role-based, which the portal's markup has always
         * said and this endpoint never enforced: an agent whose role has "Set
         * AI Reply Mode for Reply" withheld could still post one. Same shape as
         * getFilteredReplies() - staff need the permission, administrators are
         * through, everybody else is refused. */
        $jsst_isstaff = (in_array('agent', jssupportticket::$_active_addons)
            && JSSTincluder::getJSModel('agent')->isUserStaff());
        if ($jsst_isstaff) {
            if (!JSSTincluder::getJSModel('userpermissions')->checkPermissionGrantedForTask('Set AI Reply Mode for Reply')) {
                return false;
            }
            // On a ticket this agent may open. (Security review, 5 November 2026)
            if (!$jsst_ticketid || !JSSTincluder::getJSModel('ticket')->staffMayOpenTicket($jsst_ticketid)) {
                return false;
            }
        } elseif (!current_user_can('manage_options')) {
            return false;
        }

        $jsst_query = jssupportticket::$_db->prepare(
            "UPDATE `" . jssupportticket::$_db->prefix . "$jsst_table`
                       SET aireplymode = %d
                       WHERE id = %d", $jsst_status, $jsst_id);

        $jsst_result = jssupportticket::$_db->query($jsst_query);

        return ($jsst_result !== false);
    }

    function getFilteredReplies() {
        // Verify nonce
        check_ajax_referer('get-filtered-replies', '_wpnonce');

        /* The on-site lane's door on the ajax side. (Roadmap 4.0-AI-04) The
           templates already hide these controls when the lane is shut, but an
           endpoint that is only guarded by the markup that calls it is not
           guarded - the URL survives in a bookmark, a stale tab and anybody's
           browser history. */
        if (class_exists('JSSTaipolicy') && !JSSTaipolicy::allows(JSSTaipolicy::LANE_ONSITE)) {
            wp_send_json_error(array('message' => esc_html(__('Suggestions from past replies are switched off for this site.', 'js-support-ticket'))));
        }

        // Secure the ID (Stops SQL Injection)
        $jsst_ticket_id = JSSTrequest::getVar('ticket_id', null, 0, 'int');

        if (!$jsst_ticket_id) {
            wp_send_json_error(['message' => __('Ticket ID is required.', 'js-support-ticket')]);
        }

        // 1. Check if the user is a Agent
        $is_staff = (in_array('agent', jssupportticket::$_active_addons) && JSSTincluder::getJSModel('agent')->isUserStaff());

        // 2. If they are staff, check if they LACK the specific AI permission
        if ($is_staff) {
            $has_ai_permission = JSSTincluder::getJSModel('userpermissions')->checkPermissionGrantedForTask('Use AI Powered Reply Feature');
            if (!$has_ai_permission) { // Note the "!" (NOT)
                wp_send_json_error(['message' => __('You do not have permission to use AI features.', 'js-support-ticket')]);
            }
            // On a ticket this agent may open. (Security review, 5 November 2026)
            if (!JSSTincluder::getJSModel('ticket')->staffMayOpenTicket($jsst_ticket_id)) {
                wp_send_json_error(['message' => __('Access Denied.', 'js-support-ticket')]);
            }
        } 
        // 3. If they are NOT staff, check if they are an Administrator
        else if (!current_user_can('manage_options')) {
            // If they aren't staff and aren't an admin, they are a normal user or guest
            wp_send_json_error(['message' => __('Access Denied.', 'js-support-ticket')]);
        }

        // If it reaches here, the user is either:
        // - Staff WITH AI permissions
        // - An Administrator

        $jsst_uids = $this->get_allowed_support_user_ids();
        if (empty($jsst_uids)) {
            wp_send_json_success(['replies' => [], 'count' => 0]);
        }

        $jsst_uids_str = implode(',', array_map('absint', $jsst_uids)); // Ensure integers

        /* A reply the agent switched off is not offered as an example.
           (Roadmap 6.0-AI-01)
         *
           2 is "disable" on the ticket screen's segmented control, and it is
           the whole point of that control: somebody who knows a reply was
           wrong, rude or specific to one customer marks it, and it stops being
           suggested. NULL is let through - a reply written before the column
           existed was never marked either way. */
        $jsst_query = "
        SELECT r.*
            FROM `" . jssupportticket::$_db->prefix . "js_ticket_replies` AS r
            WHERE r.ticketid = %d
            AND (r.aireplymode != 2 OR r.aireplymode IS NULL)
            AND r.uid IN ($jsst_uids_str)";
        $jsst_query = jssupportticket::$_db->prepare($jsst_query, $jsst_ticket_id);

        $jsst_query .= " ORDER BY r.created ASC LIMIT 50";
        $jsst_replies = jssupportticket::$_db->get_results($jsst_query);

        if (jssupportticket::$_db->last_error) {
            wp_send_json_error(['message' => __('Database error occurred.', 'js-support-ticket')]);
        }

        $jsst_formatted_replies = [];
        foreach ($jsst_replies as $jsst_reply) {
            $jsst_name = '';
            $jsst_anon_setting = jssupportticket::$_config['anonymous_name_on_ticket_reply'];

            if ($jsst_anon_setting == 1) {
                $jsst_name = jssupportticket::$_config['title'];
            } elseif ($jsst_anon_setting == 2) {
                $jsst_name = JSSTincluder::getJSModel('reply')->getUserNameFromReplyById($jsst_reply->id);
            }

            $jsst_formatted_replies[] = [
                'id'        => $jsst_reply->id,
                // Filtered on the way out too: replies stored before 5.0.6 may be raw mail.
                // The page inserts it as HTML: the rules for someone else's text (5.1.1).
                'text'      => JSSTincluder::getJSModel('jssupportticket')->stripViewerMarkup(wp_kses_post($jsst_reply->message)),
                'name'      => $jsst_name,
                'timestamp' => $jsst_reply->created,
                'isMarked'  => (bool) $jsst_reply->aireplymode
            ];
        }

        wp_send_json_success([
            'replies' => $jsst_formatted_replies,
            'count'   => count($jsst_formatted_replies)
        ]);
    }

    function get_allowed_support_user_ids() {
        $jsst_allowed_uids = [];

        // Get WordPress administrator user IDs
        $jsst_admin_wp_ids = jssupportticket::$_db->get_col(
            "SELECT user_id
            FROM `" . jssupportticket::$_wpprefixforuser . "usermeta`
            WHERE meta_key = '" . jssupportticket::$_db->prefix . "capabilities'
            AND meta_value LIKE '%administrator%'"
        );

        // Convert WP user IDs to JS Support Ticket user IDs
        if (!empty($jsst_admin_wp_ids)) {
            foreach ($jsst_admin_wp_ids as $jsst_wp_id) {
                $jsst_js_user = JSSTincluder::getObjectClass('user')->getjssupportticketuidbyuserid($jsst_wp_id);
                if (!empty($jsst_js_user) && isset($jsst_js_user[0]->id)) {
                    $jsst_allowed_uids[] = (int)$jsst_js_user[0]->id;
                }
            }
        }

        // Add agent user IDs if the 'agent' addon is active
        if (in_array('agent', jssupportticket::$_active_addons)) {
            $jsst_agent_ids = jssupportticket::$_db->get_col(
                "SELECT uid
                FROM `" . jssupportticket::$_db->prefix . "js_ticket_staff`"
            );
            foreach ($jsst_agent_ids as $jsst_id) {
                $jsst_allowed_uids[] = (int)$jsst_id;
            }
        }

        // Deduplicate and ensure all values are positive integers
        $jsst_allowed_uids = array_unique(array_filter(array_map('intval', $jsst_allowed_uids)));

        // Avoid empty IN() errors
        return !empty($jsst_allowed_uids) ? $jsst_allowed_uids : [0];
    }
}

?>
