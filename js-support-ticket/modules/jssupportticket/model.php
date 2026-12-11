<?php

if (!defined('ABSPATH'))
    die('Restricted Access');

class JSSTjssupportticketModel {

    /*
     * Called by 4.0.0 while WordPress updates it to this version.
     *
     * During an update the code running is still 4.0.0's, and its
     * upgrader_process_complete handler calls these two on the model it loads
     * from the NEW files. Licensing moved to JSSTlicense in 5.0.0 and both went
     * with it, so every 4.0.0 -> 5.0.0 update ended in a fatal error (found in
     * the installation test of 26 September 2026). They stay, empty, so that
     * update finishes. Nothing in 5.0.0 calls them.
     */
    function jsst_check_license_status() {
    }

    function JSSTAddonsAutoUpdate() {
    }

    function getControlPanelData() {

        //determine user
        $jsst_user_is = 'unknown';
        if(JSSTincluder::getObjectClass('user')->isguest()){
            $jsst_user_is = 'visitor';
        }else{
            if(in_array('agent', jssupportticket::$_active_addons) && JSSTincluder::getJSModel('agent')->isUserStaff()){
                $jsst_user_is = 'agent';
            }else{
                $jsst_user_is = 'user';
            }
        }
        //check if any addon is installed
        $jsst_addon_are_installed = !empty(jssupportticket::$_active_addons) ? true : false;

        if( $jsst_user_is == 'agent' ){

            $jsst_uid = JSSTincluder::getObjectClass('user')->uid();
            $jsst_staffid = JSSTincluder::getJSModel('agent')->getStaffId($jsst_uid);
            jssupportticket::$jsst_data[0]['user-name'] = JSSTincluder::getJSModel('agent')->getMyName($jsst_staffid);

            $jsst_tickets = $this->getAgentLatestTicketsForCp($jsst_staffid);
            if($jsst_tickets){
                jssupportticket::$jsst_data[0]['agent-tickets'] = $jsst_tickets;
            }

            $jsst_ticketStats = $this->getAgentTicketStats($jsst_staffid);
            if($jsst_ticketStats){
                jssupportticket::$jsst_data[0]['count'] = $jsst_ticketStats;
            }

            //data for graph
            $this->getAgentCpChartData($jsst_staffid);

        }

        if( $jsst_user_is == 'user' ){
            $jsst_uid = JSSTincluder::getObjectClass('user')->uid();

            $jsst_user_name =  '';
            if(is_numeric($jsst_uid) && $jsst_uid > 0){
                $jsst_currentUserName = JSSTincluder::getObjectClass('user')->getUserNameByUid($jsst_uid);
                if ($jsst_currentUserName->display_name){
                    $jsst_user_name =  $jsst_currentUserName->display_name;
                } elseif ($jsst_currentUserName->user_nicename){
                    $jsst_user_name =  $jsst_currentUserName->user_nicename;
                }
            }
            jssupportticket::$jsst_data[0]['user-name'] = $jsst_user_name;

            $jsst_tickets = $this->getUserLatestTicketsForCp($jsst_uid);
            if($jsst_tickets){
                jssupportticket::$jsst_data[0]['user-tickets'] = $jsst_tickets;
            }

            $jsst_ticketStats = $this->getUserTicketStats($jsst_uid);

            if($jsst_ticketStats){
                jssupportticket::$jsst_data[0]['count'] = $jsst_ticketStats;
            }

            //data for graph
            $this->getUserCpChartData($jsst_uid);
        }

        if( ( $jsst_user_is == 'agent' || $jsst_user_is == 'user' || $jsst_user_is == 'visitor' ) && $jsst_addon_are_installed ){

            $jsst_downloads = $this->getLatestDownloadsForCp();
            if($jsst_downloads){
                jssupportticket::$jsst_data[0]['latest-downloads'] = $jsst_downloads;
            }

            $jsst_announcements = $this->getLatestAnnouncementsForCp();
            if($jsst_announcements){
                jssupportticket::$jsst_data[0]['latest-announcements'] = $jsst_announcements;
            }

            $jsst_articles = $this->getLatestArticlesForCp();
            if($jsst_articles){
                jssupportticket::$jsst_data[0]['latest-articles'] = $jsst_articles;
            }

            $jsst_faqs = $this->getLatestFaqsForCp();
            if($jsst_faqs){
                jssupportticket::$jsst_data[0]['latest-faqs'] = $jsst_faqs;
            }
        }
    }

    /**
     * How many days the dashboard reports cover: 7 or 30. (Roadmap 4.0-CORE-09)
     *
     * Stored per administrator, because two people looking at the same site
     * usually want different windows.
     */
    public static function dashboardRangeDays() {
        $jsst_days = (int) get_user_meta(get_current_user_id(), 'jsst_dashboard_range', true);
        return ($jsst_days === 30) ? 30 : 7;
    }

    /**
     * New, pending, answered and closed counts per day for the last N days.
     *
     * One grouped query per measure instead of one query per day per measure: the
     * old code ran four queries for every day on the chart, which is 28 at a
     * 7-day range and would have been 120 once 30 days were offered.
     * (Roadmap 4.0-CORE-09, 4.0-PERF-01)
     */
    function getTicketTrends($jsst_days = 7) {
        $jsst_days = (int) $jsst_days;
        if ($jsst_days < 1) {
            $jsst_days = 7;
        }
        if ($jsst_days > 366) {
            $jsst_days = 366;
        }
        $jsst_table = jssupportticket::$_db->prefix . 'js_ticket_tickets';
        // Site time: DATE(created) is stored via date_i18n(), so bucketing by UTC
        // days put tickets in the wrong column for any site off UTC.
        $jsst_from = date_i18n('Y-m-d', strtotime('-' . ($jsst_days - 1) . ' days'));

        // Every day in the range, so a day with no tickets still plots as zero.
        $jsst_dates = array();
        $jsst_index = array();
        for ($jsst_i = $jsst_days - 1; $jsst_i >= 0; $jsst_i--) {
            $jsst_date = date_i18n('Y-m-d', strtotime("-$jsst_i days"));
            $jsst_index[$jsst_date] = count($jsst_dates);
            $jsst_dates[] = $jsst_date;
        }
        $jsst_zero = array_fill(0, count($jsst_dates), 0);
        $jsst_series = array(
            'new'      => $jsst_zero,
            'pending'  => $jsst_zero,
            'answered' => $jsst_zero,
            'closed'   => $jsst_zero,
        );

        // The four measures the chart draws, as their WHERE clauses. Kept
        // identical to what the per-day queries asked for.
        $jsst_measures = array(
            'new'      => "status != 5 AND status != 6",
            'pending'  => "isanswered != 1 AND status != 5 AND status != 6 AND lastreply != '0000-00-00 00:00:00'",
            'answered' => "isanswered = 1 AND status != 5 AND status != 6 AND status != 1",
            'closed'   => "status IN (5,6)",
        );
        foreach ($jsst_measures AS $jsst_key => $jsst_where) {
            $jsst_query = jssupportticket::$_db->prepare(
                "SELECT DATE(created) AS created_day, COUNT(id) AS total
                    FROM `" . $jsst_table . "`
                    WHERE DATE(created) >= %s AND " . $jsst_where . "
                    GROUP BY DATE(created)",
                $jsst_from
            );
            $jsst_rows = jssupportticket::$_db->get_results($jsst_query);
            if (!is_array($jsst_rows)) {
                continue;
            }
            foreach ($jsst_rows AS $jsst_row) {
                if (isset($jsst_index[$jsst_row->created_day])) {
                    $jsst_series[$jsst_key][$jsst_index[$jsst_row->created_day]] = (int) $jsst_row->total;
                }
            }
        }

        return array(
            'dates'    => $jsst_dates,
            'days'     => $jsst_days,
            'new'      => $jsst_series['new'],
            'pending'  => $jsst_series['pending'],
            'answered' => $jsst_series['answered'],
            'closed'   => $jsst_series['closed'],
        );
    }

    function getControlPanelDataAdmin(){
        $jsst_curdate = date_i18n('Y-m-d');
        $jsst_cur_datetime = date_i18n('Y-m-d H:i:s');
        $jsst_fromdate = date_i18n('Y-m-d', jssupportticketphplib::JSST_strtotime("now -1 month"));

        // Section 1: Top Metrics
        $jsst_query = jssupportticket::$_db->prepare("SELECT COUNT(id) FROM ".jssupportticket::$_db->prefix."js_ticket_tickets WHERE status = 1 AND (lastreply = '0000-00-00 00:00:00') AND date(created) >= %s AND date(created) <= %s", $jsst_fromdate, $jsst_curdate);
        jssupportticket::$jsst_data['new_tickets'] = jssupportticket::$_db->get_var($jsst_query);

        $jsst_query = jssupportticket::$_db->prepare("SELECT COUNT(id) FROM ".jssupportticket::$_db->prefix."js_ticket_tickets WHERE isanswered != 1 AND status != 5 AND status != 6 AND (lastreply != '0000-00-00 00:00:00') AND date(created) >= %s AND date(created) <= %s", $jsst_fromdate, $jsst_curdate);
        jssupportticket::$jsst_data['pending_tickets'] = jssupportticket::$_db->get_var($jsst_query);

        $jsst_query = jssupportticket::$_db->prepare("SELECT COUNT(id) FROM ".jssupportticket::$_db->prefix."js_ticket_tickets WHERE isanswered = 1 AND status != 5 AND status != 6 AND status != 1 AND date(created) >= %s AND date(created) <= %s", $jsst_fromdate, $jsst_curdate);
        jssupportticket::$jsst_data['answered_tickets'] = jssupportticket::$_db->get_var($jsst_query);

        $jsst_query = "SELECT COUNT(id) FROM ".jssupportticket::$_db->prefix."js_ticket_tickets";
        jssupportticket::$jsst_data['total_tickets'] = jssupportticket::$_db->get_var($jsst_query);

        $jsst_query = jssupportticket::$_db->prepare("SELECT COUNT(id) FROM ".jssupportticket::$_db->prefix."js_ticket_tickets WHERE DATE(closed) >= %s AND DATE(closed) <= %s AND (status = 5 OR status = 6)", $jsst_fromdate, $jsst_curdate);
        jssupportticket::$jsst_data['closed_today'] = jssupportticket::$_db->get_var($jsst_query);

        $jsst_query = jssupportticket::$_db->prepare("SELECT COUNT(id) FROM ".jssupportticket::$_db->prefix."js_ticket_tickets WHERE DATE(closed) = %s AND (status = 5 OR status = 6)", $jsst_curdate);
        jssupportticket::$jsst_data['tickets_closed_today'] = jssupportticket::$_db->get_var($jsst_query);

        $jsst_query = jssupportticket::$_db->prepare("SELECT COUNT(id) FROM ".jssupportticket::$_db->prefix."js_ticket_tickets WHERE DATE(created) = %s", $jsst_curdate);
        jssupportticket::$jsst_data['tickets_created_today'] = jssupportticket::$_db->get_var($jsst_query);

        // Section 2: Overdue Tickets
        if(in_array('overdue', jssupportticket::$_active_addons)) {
            $jsst_query = jssupportticket::$_db->prepare("SELECT COUNT(id) FROM ".jssupportticket::$_db->prefix."js_ticket_tickets WHERE isoverdue = 1 AND status != 5 AND status != 6 AND date(created) >= %s AND date(created) <= %s", $jsst_fromdate, $jsst_curdate);
            jssupportticket::$jsst_data['overdue_tickets_count'] = jssupportticket::$_db->get_var($jsst_query);
        }
        
        // Section 3: Unassigned Tickets
        $jsst_query = "SELECT ticket.id, ticket.uid, ticket.name, ticket.subject, ticket.status,  ticket.created, priority.priority, priority.prioritycolour FROM ".jssupportticket::$_db->prefix."js_ticket_tickets AS ticket
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_priorities` AS priority ON ticket.priorityid = priority.id
        WHERE ticket.staffid = 0 AND ticket.status NOT IN (5,6) ORDER BY ticket.created DESC LIMIT 3";
        jssupportticket::$jsst_data['unassigned_tickets'] = jssupportticket::$_db->get_results($jsst_query);

        // Section 4: Ticket Action History
        if(JSSTmergedaddon::featureEnabled('tickethistory')) {
            JSSTmergedaddon::ensureSchema('tickethistory');
            $jsst_query = "SELECT al.id, al.eventtype, al.message, al.referenceid, tic.ticketid, user.display_name AS name, al.datetime
                        FROM ".jssupportticket::$_db->prefix."js_ticket_activity_log AS al
                        JOIN ".jssupportticket::$_db->prefix."js_ticket_tickets AS tic ON al.referenceid = tic.id
                        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_users` AS user ON  al.uid = user.id
                        WHERE al.eventfor = 1 AND al.event = 'ticket'
                        ORDER BY al.datetime DESC LIMIT 8";
            jssupportticket::$jsst_data['ticket_action_history'] = jssupportticket::$_db->get_results($jsst_query);
        }

        // Section 5: Ticket trends over the chosen range. (Roadmap 4.0-CORE-09)
        jssupportticket::$jsst_data['ticket_trends'] = $this->getTicketTrends(self::dashboardRangeDays());


        // Section 6: Today's Ticket Distribution (Chart Data)
        $jsst_query_new_today = jssupportticket::$_db->prepare("SELECT COUNT(id) FROM ".jssupportticket::$_db->prefix."js_ticket_tickets WHERE DATE(created) = %s AND status = 1", $jsst_curdate);
        $jsst_query_answered_today = jssupportticket::$_db->prepare("SELECT COUNT(id) FROM ".jssupportticket::$_db->prefix."js_ticket_tickets WHERE DATE(created) = %s AND isanswered = 1 AND status != 5 AND status != 6 AND status != 1", $jsst_curdate);
        $jsst_query_pending_today = jssupportticket::$_db->prepare("SELECT COUNT(id) FROM ".jssupportticket::$_db->prefix."js_ticket_tickets WHERE DATE(created) = %s AND isanswered != 1 AND status != 5 AND (lastreply != '0000-00-00 00:00:00') AND status != 6", $jsst_curdate);
        jssupportticket::$jsst_data['today_distribution']['new'] = (int) jssupportticket::$_db->get_var($jsst_query_new_today);
        jssupportticket::$jsst_data['today_distribution']['answered'] = (int) jssupportticket::$_db->get_var($jsst_query_answered_today);
        jssupportticket::$jsst_data['today_distribution']['pending'] = (int) jssupportticket::$_db->get_var($jsst_query_pending_today);

        // Fetch colors from statuses table (adjust table name if needed)
        $jsst_query_colors = "SELECT id, statusbgcolour FROM ".jssupportticket::$_db->prefix."js_ticket_statuses WHERE id IN (1,2,3,4,5)";
        $jsst_color1s = jssupportticket::$_db->get_results($jsst_query_colors, OBJECT_K);

        // Map colors
        jssupportticket::$jsst_data['today_distribution']['colors'] = [
            'new'      => isset($jsst_color1s[1]) ? esc_attr($jsst_color1s[1]->statusbgcolour) : '#4f46e5',
            'answered' => isset($jsst_color1s[2]) ? esc_attr($jsst_color1s[2]->statusbgcolour) : '#10b981',
            'pending'  => isset($jsst_color1s[3]) ? esc_attr($jsst_color1s[3]->statusbgcolour) : '#f59e0b',
            'closed'  => isset($jsst_color1s[5]) ? esc_attr($jsst_color1s[5]->statusbgcolour) : '#9ca3af',
        ];

        // Section 7: Latest Tickets
        $jsst_query = "SELECT ticket.id, ticket.uid, ticket.name, ticket.subject, ticket.status,  ticket.created, priority.priority, priority.prioritycolour  FROM ".jssupportticket::$_db->prefix."js_ticket_tickets AS ticket
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_priorities` AS priority ON ticket.priorityid = priority.id
         ORDER BY ticket.created DESC LIMIT 3";
        jssupportticket::$jsst_data['latest_tickets'] = jssupportticket::$_db->get_results($jsst_query);

        // Section : Recently Replied Tickets
        $jsst_query = "SELECT ticket.id, ticket.uid, ticket.name, ticket.subject, ticket.status,  ticket.created, priority.priority, priority.prioritycolour  FROM ".jssupportticket::$_db->prefix."js_ticket_tickets AS ticket
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_priorities` AS priority ON ticket.priorityid = priority.id
        WHERE ticket.status = 4
        ORDER BY ticket.lastreply DESC LIMIT 3";
        jssupportticket::$jsst_data['recently_replied_tickets'] = jssupportticket::$_db->get_results($jsst_query);

        // Section : Recently Closed Tickets
        $jsst_query = "SELECT ticket.id, ticket.uid, ticket.name, ticket.subject, ticket.status,  ticket.created, priority.priority, priority.prioritycolour  FROM ".jssupportticket::$_db->prefix."js_ticket_tickets AS ticket
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_priorities` AS priority ON ticket.priorityid = priority.id
        WHERE ticket.status IN (5,6)
        ORDER BY ticket.closed DESC LIMIT 3";
        jssupportticket::$jsst_data['recently_closed_tickets'] = jssupportticket::$_db->get_results($jsst_query);

        // Get department names for latest tickets
        $jsst_query = "SELECT id, departmentname FROM ".jssupportticket::$_db->prefix."js_ticket_departments";
        $jsst_departments = jssupportticket::$_db->get_results($jsst_query);
        $jsst_department_map = [];
        foreach ($jsst_departments as $jsst_dept) {
            $jsst_department_map[$jsst_dept->id] = $jsst_dept->departmentname;
        }
        jssupportticket::$jsst_data['department_map'] = $jsst_department_map;

        // Get status titles for latest tickets
        $jsst_query = "SELECT id, status, statuscolour, statusbgcolour FROM ".jssupportticket::$_db->prefix."js_ticket_statuses";
        $jsst_statuses = jssupportticket::$_db->get_results($jsst_query);
        $jsst_status_map = [];
        foreach ($jsst_statuses as $jsst_status) {
            $jsst_status_map[$jsst_status->id] = $jsst_status;
        }
        jssupportticket::$jsst_data['status_map'] = $jsst_status_map;

        // Section 8: Agent Workload
        if(in_array('agent', jssupportticket::$_active_addons)) {
            $jsst_query = "SELECT s.id, s.uid, CONCAT(s.firstname, ' ', s.lastname) AS agent_name,
                        SUM(CASE WHEN t.status = 1 THEN 1 ELSE 0 END) AS open_tickets,
                        SUM(CASE WHEN t.status = 2 AND t.isanswered = 0 THEN 1 ELSE 0 END) AS pending,
                        SUM(CASE WHEN t.status != 5 AND t.status != 6 THEN 1 ELSE 0 END) AS total_tickets,
                        SUM(CASE WHEN t.status != 1 AND t.status != 5 AND t.status != 6 AND t.isanswered = 1 THEN 1 ELSE 0 END) AS answered,
                        SUM(CASE WHEN t.status = 5 OR t.status = 6 THEN 1 ELSE 0 END) AS closed,
                        SUM(CASE WHEN t.isoverdue = 1 AND t.status != 5 AND t.status != 6 THEN 1 ELSE 0 END) AS overdue
                        FROM ".jssupportticket::$_db->prefix."js_ticket_staff AS s
                        LEFT JOIN ".jssupportticket::$_db->prefix."js_ticket_tickets AS t ON s.id = t.staffid
                        GROUP BY s.id ORDER BY total_tickets DESC LIMIT 5";
            jssupportticket::$jsst_data['agent_workload'] = jssupportticket::$_db->get_results($jsst_query);
        }
        
        // Section 10: Tickets By Statuses
        $jsst_query = "SELECT s.status, s.statusbgcolour, COUNT(t.id) AS ticket_count
                    FROM ".jssupportticket::$_db->prefix."js_ticket_statuses AS s
                    LEFT JOIN ".jssupportticket::$_db->prefix."js_ticket_tickets AS t ON s.id = t.status
                    GROUP BY s.id ORDER BY ticket_count DESC";

        $jsst_statuses = jssupportticket::$_db->get_results($jsst_query);

        $jsst_labels = [];
        $jsst_data   = [];
        $jsst_color1s = [];

        foreach ($jsst_statuses as $jsst_status) {
            $jsst_labels[] = esc_html(jssupportticket::JSST_getVarValue($jsst_status->status));
            $jsst_data[]   = (int) $jsst_status->ticket_count;
            $jsst_color1s[] = esc_attr($jsst_status->statusbgcolour ?: '#9ca3af'); // fallback gray
        }

        jssupportticket::$jsst_data['tickets_by_status'] = [
            'labels' => $jsst_labels,
            'data'   => $jsst_data,
            'colors' => $jsst_color1s,
        ];

        // Section 11: Tickets By Departments
        $jsst_query = "SELECT d.departmentname, COUNT(t.id) AS ticket_count
                    FROM ".jssupportticket::$_db->prefix."js_ticket_departments AS d
                    LEFT JOIN ".jssupportticket::$_db->prefix."js_ticket_tickets AS t ON d.id = t.departmentid
                    GROUP BY d.id ORDER BY ticket_count DESC";

        $jsst_departments = jssupportticket::$_db->get_results($jsst_query);

        $jsst_labels = [];
        $jsst_data   = [];
        $jsst_color1s = [];

        $jsst_available_colors = ['#a855f7', '#10b981', '#d946b1', '#6b7280', '#06b6d4', '#6366f1', '#ec4899'];
        $jsst_color1_index = 0;

        foreach ($jsst_departments as $jsst_department) {
            $jsst_labels[] = esc_html(jssupportticket::JSST_getVarValue($jsst_department->departmentname));
            $jsst_data[]   = (int) $jsst_department->ticket_count;

            // Assign colors round-robin from predefined palette
            $jsst_color1s[] = $jsst_available_colors[$jsst_color1_index % count($jsst_available_colors)];
            $jsst_color1_index++;
        }

        jssupportticket::$jsst_data['tickets_by_department'] = [
            'labels' => $jsst_labels,
            'data'   => $jsst_data,
            'colors' => $jsst_color1s,
        ];
        
        // Section 12: Tickets by Priorities
        $jsst_query = "SELECT p.priority, p.prioritycolour, COUNT(t.id) AS ticket_count
                    FROM ".jssupportticket::$_db->prefix."js_ticket_priorities AS p
                    LEFT JOIN ".jssupportticket::$_db->prefix."js_ticket_tickets AS t ON p.id = t.priorityid
                    GROUP BY p.id ORDER BY ticket_count DESC";

        $jsst_priorities = jssupportticket::$_db->get_results($jsst_query);

        $jsst_labels = [];
        $jsst_data   = [];
        $jsst_color1s = [];

        foreach ($jsst_priorities as $jsst_priority) {
            $jsst_labels[] = esc_html(jssupportticket::JSST_getVarValue($jsst_priority->priority));
            $jsst_data[]   = (int) $jsst_priority->ticket_count;
            $jsst_color1s[] = esc_attr($jsst_priority->prioritycolour ?: '#999999');
        }

        jssupportticket::$jsst_data['tickets_by_priorities'] = [
            'labels' => $jsst_labels,
            'data'   => $jsst_data,
            'colors' => $jsst_color1s,
        ];


// Section 13: Tickets By Products
$jsst_query = "SELECT product.product, COUNT(t.id) AS ticket_count
            FROM ".jssupportticket::$_db->prefix."js_ticket_products AS product
            LEFT JOIN ".jssupportticket::$_db->prefix."js_ticket_tickets AS t ON product.id = t.productid
            GROUP BY product.id ORDER BY ticket_count DESC";

        $jsst_products = jssupportticket::$_db->get_results($jsst_query);

        $jsst_labels = [];
        $jsst_data   = [];
        $jsst_color1s = [];
        $jsst_borderColors = [];

        $jsst_available_colors = ['#6366f1', '#ec4899', '#06b6d4', '#84cc16', '#ef4444', '#f59e0b', '#3b82f6'];
        $jsst_color1_index = 0;

        foreach ($jsst_products as $jsst_product) {
            $jsst_labels[] = esc_html(jssupportticket::JSST_getVarValue($jsst_product->product));
            $jsst_data[]   = (int) $jsst_product->ticket_count;

            $jsst_base = $jsst_available_colors[$jsst_color1_index % count($jsst_available_colors)];
            $jsst_color1s[] = $jsst_base . 'b3';   // ~70% opacity (hex + alpha)
            $jsst_borderColors[] = $jsst_base;    // solid border

            $jsst_color1_index++;
        }

        jssupportticket::$jsst_data['tickets_by_products'] = [
            'labels' => $jsst_labels,
            'data'   => $jsst_data,
            'colors' => $jsst_color1s,
            'border' => $jsst_borderColors,
        ];
        
        // Section 14: List of Saved Replies (Canned Responses)
        if(JSSTmergedaddon::featureEnabled('cannedresponses')) {
            JSSTmergedaddon::ensureSchema('cannedresponses');
            $jsst_query = "SELECT id, title FROM ".jssupportticket::$_db->prefix."js_ticket_department_message_premade LIMIT 6";
            jssupportticket::$jsst_data['saved_replies'] = jssupportticket::$_db->get_results($jsst_query);
        }
        
        // Section 15: Open Tickets By Age
        $jsst_today       = date_i18n('Y-m-d');
        $jsst_yesterday   = date_i18n('Y-m-d', strtotime('-1 day'));
        $jsst_two_days    = date_i18n('Y-m-d', strtotime('-2 days'));
        $jsst_three_days  = date_i18n('Y-m-d', strtotime('-3 days'));
        $jsst_four_days   = date_i18n('Y-m-d', strtotime('-4 days'));
        $jsst_five_days   = date_i18n('Y-m-d', strtotime('-5 days'));
        $jsst_six_days    = date_i18n('Y-m-d', strtotime('-6 days'));

        // Today
        $jsst_query_today = jssupportticket::$_db->prepare("SELECT COUNT(id)
            FROM ".jssupportticket::$_db->prefix."js_ticket_tickets
            WHERE status NOT IN (5,6) AND DATE(created) = %s", $jsst_today);

        // Yesterday
        $jsst_query_yesterday = jssupportticket::$_db->prepare("SELECT COUNT(id)
            FROM ".jssupportticket::$_db->prefix."js_ticket_tickets
            WHERE status NOT IN (5,6) AND DATE(created) = %s", $jsst_yesterday);

        // 2 days ago
        $jsst_query_2_days = jssupportticket::$_db->prepare("SELECT COUNT(id)
            FROM ".jssupportticket::$_db->prefix."js_ticket_tickets
            WHERE status NOT IN (5,6) AND DATE(created) = %s", $jsst_two_days);

        // 3 days ago
        $jsst_query_3_days = jssupportticket::$_db->prepare("SELECT COUNT(id)
            FROM ".jssupportticket::$_db->prefix."js_ticket_tickets
            WHERE status NOT IN (5,6) AND DATE(created) = %s", $jsst_three_days);

        // 4 days ago
        $jsst_query_4_days = jssupportticket::$_db->prepare("SELECT COUNT(id)
            FROM ".jssupportticket::$_db->prefix."js_ticket_tickets
            WHERE status NOT IN (5,6) AND DATE(created) = %s", $jsst_four_days);

        // 5 days ago
        $jsst_query_5_days = jssupportticket::$_db->prepare("SELECT COUNT(id)
            FROM ".jssupportticket::$_db->prefix."js_ticket_tickets
            WHERE status NOT IN (5,6) AND DATE(created) = %s", $jsst_five_days);

        // 6+ days ago
        $jsst_query_6_plus = jssupportticket::$_db->prepare("SELECT COUNT(id)
            FROM ".jssupportticket::$_db->prefix."js_ticket_tickets
            WHERE status NOT IN (5,6) AND DATE(created) <= %s", $jsst_six_days);

        jssupportticket::$jsst_data['tickets_by_age'] = [
            'today'      => (int) jssupportticket::$_db->get_var($jsst_query_today),
            'yesterday'  => (int) jssupportticket::$_db->get_var($jsst_query_yesterday),
            'two_days'   => (int) jssupportticket::$_db->get_var($jsst_query_2_days),
            'three_days' => (int) jssupportticket::$_db->get_var($jsst_query_3_days),
            'four_days'  => (int) jssupportticket::$_db->get_var($jsst_query_4_days),
            'five_days'  => (int) jssupportticket::$_db->get_var($jsst_query_5_days),
            'six_plus'   => (int) jssupportticket::$_db->get_var($jsst_query_6_plus),
        ];

        // Section 16: Most Active Customers
        $jsst_query = "SELECT t.uid, 
                         COALESCE(u.display_name, '') AS name, 
                         COUNT(t.id) AS ticket_count
                  FROM " . jssupportticket::$_db->prefix . "js_ticket_tickets AS t
                  LEFT JOIN " . jssupportticket::$_db->prefix . "js_ticket_users AS u 
                         ON t.uid = u.id
                  WHERE t.uid != 0
                  GROUP BY t.uid
                  ORDER BY ticket_count DESC
                  LIMIT 4";

        jssupportticket::$jsst_data['most_active_customers'] = jssupportticket::$_db->get_results($jsst_query);
        
        // Section 17: Active Timers
        if(in_array('timetracking', jssupportticket::$_active_addons)) {
            $jsst_query = "SELECT t.id, t.ticketid, t.name, t.subject, st.usertime, st.created FROM ".jssupportticket::$_db->prefix."js_ticket_tickets AS t 
                    JOIN ".jssupportticket::$_db->prefix."js_ticket_staff_time AS st ON t.id = st.ticketid 
                    WHERE st.status = 1 ORDER BY st.created DESC LIMIT 5";
            jssupportticket::$jsst_data['active_timers'] = jssupportticket::$_db->get_results($jsst_query);
        }

        $jsst_default_options = [
            'unassigned_ticket' => true,
            'ticket_trends' => true,
            'today_distribution' => true,
            'tickets_by_status' => true,
            'tickets_by_priorities' => true,
            'tickets_by_department' => true,
            'tickets_by_products' => true,
            'latest_tickets' => true,
            'agent_workload' => true,
            'ticket_history' => true,
            'overdue_ticket' => true,
            'canned_responses' => true,
            'tickets_by_age' => true,
            'active_customers' => true,
            'active_timer' => true,
            'available_addons' => true,
            'installation_guide' => true,
        ];

        jssupportticket::$jsst_data['jssupportticket_admin_charts_visibility'] = get_option('jssupportticket_admin_charts_visibility', $jsst_default_options);

    }

    function getJSSTAddonsArray(){
        $jsst_addons = array();
        if (class_exists('JSSTbundle')) {
            foreach (JSSTbundle::catalogue() as $jsst_file => $jsst_bundle) {
                $jsst_addons[$jsst_file] = array(
                    'title'       => esc_html($jsst_bundle['title']),
                    'description' => $jsst_bundle['description'],
                    'url'         => $jsst_bundle['url'],
                    'icon'        => $jsst_bundle['icon'],
                    'color'       => $jsst_bundle['color'],
                    'price'       => 0,
                    'status'      => 1,
                    'legacy'      => false,
                );
            }
        }
        return $jsst_addons + array(
            'js-support-ticket-aipoweredreply' => array('title' => esc_html(__('AI Powered Reply (now free in core)', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-actions' => array('title' => esc_html(__('Ticket Actions', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-agent' => array('title' => esc_html(__('Agents', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-autoclose' => array('title' => esc_html(__('Ticket Auto Close', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-faq' => array('title' => esc_html(__('FAQs', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-helptopic' => array('title' => esc_html(__('Help Topic', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-maxticket' => array('title' => esc_html(__('Max Tickets', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-overdue' => array('title' => esc_html(__('Ticket Overdue', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-smtp' => array('title' => esc_html(__('SMTP', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-tickethistory' => array('title' => esc_html(__('Ticket History', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-useroptions' => array('title' => esc_html(__('User Options', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-mailchimp' => array('title' => esc_html(__('Mailchimp', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-export' => array('title' => esc_html(__('Export', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-announcement' => array('title' => esc_html(__('Announcements', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-mail' => array('title' => esc_html(__('Internal Mail', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-note' => array('title' => esc_html(__('Private Note', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-cannedresponses' => array('title' => esc_html(__('Canned Response', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-woocommerce' => array('title' => esc_html(__('WooCommerce', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-privatecredentials' => array('title' => esc_html(__('Private Credentials', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-envatovalidation' => array('title' => esc_html(__('Envato Validation', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-emailcc' => array('title' => esc_html(__('Email CC', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-feedback' => array('title' => esc_html(__('Feedback', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-knowledgebase' => array('title' => esc_html(__('Knowledge Base', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-mergeticket' => array('title' => esc_html(__('Merge Tickets', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-emailpiping' => array('title' => esc_html(__('Email Piping', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-timetracking' => array('title' => esc_html(__('Time Tracking', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-banemail' => array('title' => esc_html(__('Ban Email', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-notification' => array('title' => esc_html(__('Desktop Notification', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-download' => array('title' => esc_html(__('Downloads', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-agentautoassign' => array('title' => esc_html(__('Agent Auto Assign', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-multiform' => array('title' => esc_html(__('Multiform', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-dashboardwidgets' => array('title' => esc_html(__('Admin Widgets', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-widgets' => array('title' => esc_html(__('Front-End Widgets', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-paidsupport' => array('title' => esc_html(__('Paid Support', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-easydigitaldownloads' => array('title' => esc_html(__('Easy Digital Downloads', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-multilanguageemailtemplates' => array('title' => esc_html(__('Multi Language Email Templates', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-autocleanup' => array('title' => esc_html(__('Auto Cleanup', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
            'js-support-ticket-aiagent' => array('title' => esc_html(__('AI Agent', 'js-support-ticket')), 'price' => 0, 'status' => 1, 'legacy' => true),
        );
    }

    function getAgentLatestTicketsForCp($jsst_staffid){
        if(!is_numeric($jsst_staffid)){
            return false;
        }

        $jsst_allowed = JSSTincluder::getJSModel('userpermissions')->checkPermissionGrantedForTask('All Tickets');
        if($jsst_allowed == true){
            $jsst_agent_conditions = "1 = 1";
        }else{
            $jsst_agent_conditions = "ticket.staffid = ".intval($jsst_staffid)." OR ticket.departmentid IN ( SELECT dept.departmentid FROM `" . jssupportticket::$_db->prefix . "js_ticket_acl_user_access_departments` AS dept WHERE dept.staffid = ".intval($jsst_staffid)." )";
        }

        //latest tickets with latest reply
        $jsst_query = "SELECT DISTINCT ticket.*,
            department.departmentname AS departmentname,
            priority.priority AS priority,
            priority.prioritycolour AS prioritycolour,
            staff.photo AS staffphoto,
            staff.id AS staffid,
            assignstaff.firstname AS staffname,
            " . JSSTqueue::statusTitleSql() . " AS statustitle,
            status.statuscolour,
            status.statusbgcolour,
            r.name AS last_reply_name,
            r.uid AS last_reply_uid,
            r.created AS last_reply_created
            FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` AS ticket
            LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_priorities` AS priority ON ticket.priorityid = priority.id
            LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_departments` AS department ON ticket.departmentid = department.id
            LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_staff` AS staff ON staff.uid = ticket.uid
            LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_staff` AS assignstaff ON ticket.staffid = assignstaff.id
            LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_statuses` AS status ON status.id = ticket.status
            LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_replies` AS r 
                ON r.id = (
                    SELECT r2.id 
                    FROM `" . jssupportticket::$_db->prefix . "js_ticket_replies` AS r2 
                    WHERE r2.ticketid = ticket.id 
                    ORDER BY r2.created DESC 
                    LIMIT 1
                )
            WHERE (".$jsst_agent_conditions.")
            ORDER BY ticket.created DESC
            LIMIT 3";
        
        $jsst_tickets = jssupportticket::$_db->get_results($jsst_query);
        return $jsst_tickets;
    }

    /**
     * The tiles on an agent's control panel, counted the way the reports count.
     *
     * Same pair of closed statuses as everywhere else - 5 `Closed` and 6 `Close
     * Due To Merge` - and this function had three different answers to that
     * question in five queries: Open and Closed already knew about 6, Answered
     * and Pending did not, and Overdue filtered on no status at all, so a
     * ticket that was closed last month still sat in the agent's Overdue tile
     * forever. The charts directly below this already read the pair correctly;
     * the tiles above them did not, on the same screen. (Roadmap 5.0-ANA-05)
     */
    function getAgentTicketStats($jsst_staffid){
        if(!is_numeric($jsst_staffid)){
            return false;
        }

        $jsst_result = array();

        $jsst_allowed = JSSTincluder::getJSModel('userpermissions')->checkPermissionGrantedForTask('All Tickets');
        if($jsst_allowed == true){
            $jsst_agent_conditions = "1 = 1";
        }else{
            $jsst_agent_conditions = "ticket.staffid = ".intval($jsst_staffid)." OR ticket.departmentid IN (SELECT dept.departmentid FROM `" . jssupportticket::$_db->prefix . "js_ticket_acl_user_access_departments` AS dept WHERE dept.staffid = ".intval($jsst_staffid).")";
        }

        $jsst_query = "SELECT COUNT(ticket.id)
        FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` AS ticket
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_priorities` AS priority ON ticket.priorityid = priority.id
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_departments` AS department ON ticket.departmentid = department.id
        WHERE (".$jsst_agent_conditions.") AND (ticket.status != 5 AND ticket.status !=6) ";
        $jsst_result['openticket'] = jssupportticket::$_db->get_var($jsst_query);

        $jsst_query = "SELECT COUNT(ticket.id)
        FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` AS ticket
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_priorities` AS priority ON ticket.priorityid = priority.id
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_departments` AS department ON ticket.departmentid = department.id
        WHERE (".$jsst_agent_conditions.") AND ticket.isanswered = 1 AND ticket.status != 5 AND ticket.status != 6 AND ticket.status != 1 ";
        $jsst_result['answeredticket'] = jssupportticket::$_db->get_var($jsst_query);

        $jsst_query = "SELECT COUNT(ticket.id)
        FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` AS ticket
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_priorities` AS priority ON ticket.priorityid = priority.id
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_departments` AS department ON ticket.departmentid = department.id
        WHERE (".$jsst_agent_conditions.") AND ticket.isanswered != 1 AND ticket.status != 5 AND ticket.status != 6 AND ticket.status != 1 AND (lastreply != '0000-00-00 00:00:00') ";
        $jsst_result['pendingticket'] = jssupportticket::$_db->get_var($jsst_query);

        $jsst_query = "SELECT COUNT(ticket.id)
        FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` AS ticket
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_priorities` AS priority ON ticket.priorityid = priority.id
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_departments` AS department ON ticket.departmentid = department.id
        WHERE (".$jsst_agent_conditions.") AND (ticket.status = 5 OR ticket.status = 6) ";
        $jsst_result['closedticket'] = jssupportticket::$_db->get_var($jsst_query);


        $jsst_query = "SELECT COUNT(ticket.id)
        FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` AS ticket
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_priorities` AS priority ON ticket.priorityid = priority.id
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_departments` AS department ON ticket.departmentid = department.id
        WHERE (".$jsst_agent_conditions.") AND ticket.isoverdue = 1 AND ticket.status != 5 AND ticket.status != 6 ";
        $jsst_result['overdue'] = jssupportticket::$_db->get_var($jsst_query);

        $jsst_query = "SELECT COUNT(ticket.id)
        FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` AS ticket
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_priorities` AS priority ON ticket.priorityid = priority.id
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_departments` AS department ON ticket.departmentid = department.id
        WHERE (".$jsst_agent_conditions.")  ";
        $jsst_result['allticket'] = jssupportticket::$_db->get_var($jsst_query);

        return $jsst_result;
    }

    function getAgentCpChartData($jsst_staffid){
        if(!is_numeric($jsst_staffid) || jssupportticket::$_config['cplink_ticketstats_staff'] != 1){
            return false;
        }

        $jsst_curdate  = date_i18n('Y-m-d');
        $jsst_fromdate = date_i18n('Y-m-d', jssupportticketphplib::JSST_strtotime("now -7 days")); // last 7 days

        // Chart header
        jssupportticket::$jsst_data['stack_chart_horizontal']['title'] =
            "['Date','". esc_html(__('Overdue','js-support-ticket'))."','". esc_html(__('Pending','js-support-ticket'))."','". esc_html(__('Answered','js-support-ticket'))."','". esc_html(__('New','js-support-ticket'))."']";

        $jsst_rows = [];

        // Loop each day in range
        $jsst_period = new DatePeriod(
            new DateTime($jsst_fromdate),
            new DateInterval('P1D'),
            (new DateTime($jsst_curdate))->modify('+1 day')
        );

        foreach ($jsst_period as $jsst_dateObj) {
            $jsst_day = $jsst_dateObj->format('Y-m-d');

            // Count tickets for this day
            $jsst_overdue = jssupportticket::$_db->get_var(jssupportticket::$_db->prepare("
                SELECT COUNT(id) FROM `".jssupportticket::$_db->prefix."js_ticket_tickets`
                WHERE isoverdue = 1 AND status != 5 AND status != 6 AND DATE(created) = %s
            ", $jsst_day));

            $jsst_pending = jssupportticket::$_db->get_var(jssupportticket::$_db->prepare("
                SELECT COUNT(id) FROM `".jssupportticket::$_db->prefix."js_ticket_tickets`
                WHERE isanswered != 1 AND status != 5 AND status != 6 AND (lastreply != '0000-00-00 00:00:00') AND DATE(created) = %s
            ", $jsst_day));

            $jsst_answered = jssupportticket::$_db->get_var(jssupportticket::$_db->prepare("
                SELECT COUNT(id) FROM `".jssupportticket::$_db->prefix."js_ticket_tickets`
                WHERE isanswered = 1 AND status NOT IN (1,5,6) AND DATE(created) = %s
            ", $jsst_day));

            $jsst_new = jssupportticket::$_db->get_var(jssupportticket::$_db->prepare("
                SELECT COUNT(id) FROM `".jssupportticket::$_db->prefix."js_ticket_tickets`
                WHERE status = 1 AND DATE(created) = %s
            ", $jsst_day));

            $jsst_rows[] = "['{$jsst_day}', ".intval($jsst_overdue).", ".intval($jsst_pending).", ".intval($jsst_answered).", ".intval($jsst_new)."]";
        }

        jssupportticket::$jsst_data['stack_chart_horizontal']['data'] = implode(",", $jsst_rows);
    }

    function getUserCpChartData($jsst_uid){
        if(!is_numeric($jsst_uid)){
            return false;
        }

        $jsst_curdate  = date_i18n('Y-m-d');
        $jsst_fromdate = date_i18n('Y-m-d', jssupportticketphplib::JSST_strtotime("now -7 days")); // last 7 days

        // Chart header
        jssupportticket::$jsst_data['stack_chart_horizontal']['title'] =
            "['Date','". esc_html(__('Overdue','js-support-ticket'))."','". esc_html(__('Pending','js-support-ticket'))."','". esc_html(__('Answered','js-support-ticket'))."','". esc_html(__('New','js-support-ticket'))."']";

        $jsst_rows = [];

        // Loop each day in range
        $jsst_period = new DatePeriod(
            new DateTime($jsst_fromdate),
            new DateInterval('P1D'),
            (new DateTime($jsst_curdate))->modify('+1 day')
        );

        foreach ($jsst_period as $jsst_dateObj) {
            $jsst_day = $jsst_dateObj->format('Y-m-d');

            // Count tickets for this day
            $jsst_overdue = jssupportticket::$_db->get_var(jssupportticket::$_db->prepare("
                SELECT COUNT(id) FROM `".jssupportticket::$_db->prefix."js_ticket_tickets`
                WHERE uid = %d AND isoverdue = 1 AND status != 5 AND status != 6 AND DATE(created) = %s
            ", $jsst_uid, $jsst_day));

            $jsst_pending = jssupportticket::$_db->get_var(jssupportticket::$_db->prepare("
                SELECT COUNT(id) FROM `".jssupportticket::$_db->prefix."js_ticket_tickets`
                WHERE uid = %d AND isanswered != 1 AND status != 5 AND status != 6 AND (lastreply != '0000-00-00 00:00:00') AND DATE(created) = %s
            ", $jsst_uid, $jsst_day));

            $jsst_answered = jssupportticket::$_db->get_var(jssupportticket::$_db->prepare("
                SELECT COUNT(id) FROM `".jssupportticket::$_db->prefix."js_ticket_tickets`
                WHERE uid = %d AND isanswered = 1 AND status NOT IN (1,5,6) AND DATE(created) = %s
            ", $jsst_uid, $jsst_day));

            $jsst_new = jssupportticket::$_db->get_var(jssupportticket::$_db->prepare("
                SELECT COUNT(id) FROM `".jssupportticket::$_db->prefix."js_ticket_tickets`
                WHERE uid = %d AND status = 1 AND DATE(created) = %s
            ", $jsst_uid, $jsst_day));

            $jsst_rows[] = "['{$jsst_day}', ".intval($jsst_overdue).", ".intval($jsst_pending).", ".intval($jsst_answered).", ".intval($jsst_new)."]";
        }

        jssupportticket::$jsst_data['stack_chart_horizontal']['data'] = implode(",", $jsst_rows);
    }

    function getUserLatestTicketsForCp($jsst_uid){
        if(!is_numeric($jsst_uid)){
            return false;
        }

        do_action('jsst_addon_user_cp_tickets');

        $jsst_query = "SELECT ticket.*,
            department.departmentname AS departmentname,
            priority.priority AS priority,
            priority.prioritycolour AS prioritycolour,
            " . JSSTqueue::statusTitleSql() . " AS statustitle,
            status.statuscolour,
            status.statusbgcolour,
            r.name AS last_reply_name,
            r.uid AS last_reply_uid,
            r.created AS last_reply_created
            ".jssupportticket::$_addon_query['select']."
        FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` AS ticket
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_priorities` AS priority 
            ON ticket.priorityid = priority.id
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_departments` AS department 
            ON ticket.departmentid = department.id
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_statuses` AS status 
            ON status.id = ticket.status
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_replies` AS r 
            ON r.id = (
                SELECT r2.id 
                FROM `" . jssupportticket::$_db->prefix . "js_ticket_replies` AS r2 
                WHERE r2.ticketid = ticket.id 
                ORDER BY r2.created DESC 
                LIMIT 1
            )
        ".jssupportticket::$_addon_query['join']."
        WHERE ticket.uid = %d
        ORDER BY ticket.created DESC
        LIMIT 3";

        $jsst_query = jssupportticket::$_db->prepare($jsst_query, $jsst_uid);

        $jsst_tickets = jssupportticket::$_db->get_results($jsst_query);

        do_action('jsst_reset_aadon_query');

        return $jsst_tickets;
    }

    function getUserTicketStats($jsst_uid){
        if(!is_numeric($jsst_uid)){
            return false;
        }

        $jsst_result = array();

        $jsst_query = "SELECT COUNT(ticket.id)
        FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` AS ticket
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_priorities` AS priority ON ticket.priorityid = priority.id
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_departments` AS department ON ticket.departmentid = department.id
        WHERE ticket.uid = %d AND (ticket.status != 5 AND ticket.status != 6)";
        $jsst_result['openticket'] = jssupportticket::$_db->get_var(jssupportticket::$_db->prepare($jsst_query, $jsst_uid));

        $jsst_query = "SELECT COUNT(ticket.id)
        FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` AS ticket
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_departments` AS department ON ticket.departmentid = department.id
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_priorities` AS priority ON ticket.priorityid = priority.id
        WHERE ticket.uid = %d AND ticket.status = 4 ";
        $jsst_result['answeredticket'] = jssupportticket::$_db->get_var(jssupportticket::$_db->prepare($jsst_query, $jsst_uid));

        $jsst_query = "SELECT COUNT(ticket.id)
        FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` AS ticket
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_departments` AS department ON ticket.departmentid = department.id
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_priorities` AS priority ON ticket.priorityid = priority.id
        WHERE ticket.uid = %d AND (ticket.status = 5 OR ticket.status = 6)";
        $jsst_result['closedticket'] = jssupportticket::$_db->get_var(jssupportticket::$_db->prepare($jsst_query, $jsst_uid));

        $jsst_query = "SELECT COUNT(ticket.id)
        FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` AS ticket
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_departments` AS department ON ticket.departmentid = department.id
        LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_priorities` AS priority ON ticket.priorityid = priority.id
        WHERE ticket.uid = %d";
        $jsst_result['allticket'] = jssupportticket::$_db->get_var(jssupportticket::$_db->prepare($jsst_query, $jsst_uid));

        return $jsst_result;
    }

    function getLatestDownloadsForCp(){
        if( in_array('download', jssupportticket::$_active_addons) ){
            $jsst_query = "SELECT download.title, download.id AS downloadid
            FROM `" . jssupportticket::$_db->prefix . "js_ticket_downloads` AS download
            WHERE download.status = 1 ORDER BY download.created DESC LIMIT 4";
            return jssupportticket::$_db->get_results($jsst_query);
        }
        return false;
    }

    function getLatestAnnouncementsForCp(){
        if( in_array('announcement', jssupportticket::$_active_addons) ){
            $jsst_query = "SELECT announcement.id, announcement.title
            FROM `" . jssupportticket::$_db->prefix . "js_ticket_announcements` AS announcement
            WHERE announcement.status = 1 ORDER BY announcement.created DESC LIMIT 4";
            return jssupportticket::$_db->get_results($jsst_query);
        }
        return false;
    }


    function getLatestArticlesForCp(){
        if( in_array('knowledgebase', jssupportticket::$_active_addons) ){
            $jsst_query = "SELECT article.subject,article.content, article.id AS articleid
            FROM `" . jssupportticket::$_db->prefix . "js_ticket_articles` AS article
            WHERE article.status = 1 ORDER BY article.created DESC LIMIT 4";
            return jssupportticket::$_db->get_results($jsst_query);
        }
        return false;
    }

    function getLatestFaqsForCp(){
        if( in_array('faq', jssupportticket::$_active_addons) ){
            $jsst_query = "SELECT faq.id, faq.subject, faq.content
            FROM `" . jssupportticket::$_db->prefix . "js_ticket_faqs` AS faq
            WHERE faq.status = 1 ORDER BY faq.created DESC LIMIT 4";
            return jssupportticket::$_db->get_results($jsst_query);
        }
        return false;
    }


    /**
     * The six totals on the staff control panel - the same six numbers as
     * `JSSTreportsModel::getOverallReportData()`, and now the same definition of
     * closed behind them, so the dashboard and the report agree about a merged
     * ticket instead of differing by one. (Roadmap 5.0-ANA-05)
     */
    function getStaffControlPanelData() {

        $jsst_query = "SELECT COUNT(id) FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` ";
        $jsst_allticket = jssupportticket::$_db->get_var($jsst_query);

        $jsst_query = "SELECT COUNT(id) FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` WHERE status = 1 AND (lastreply = '0000-00-00 00:00:00')";
        $jsst_openticket = jssupportticket::$_db->get_var($jsst_query);

        $jsst_query = "SELECT COUNT(id) FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` WHERE (status = 5 OR status = 6)";
        $jsst_closeticket = jssupportticket::$_db->get_var($jsst_query);

        $jsst_query = "SELECT COUNT(id) FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` WHERE isanswered = 1 AND status != 5 AND status != 6 AND status != 1";
        $jsst_answeredticket = jssupportticket::$_db->get_var($jsst_query);

        $jsst_query = "SELECT COUNT(id) FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` WHERE isoverdue = 1 AND status != 5 AND status != 6";
        $jsst_overdueticket = jssupportticket::$_db->get_var($jsst_query);

        $jsst_query = "SELECT COUNT(id) FROM `" . jssupportticket::$_db->prefix . "js_ticket_tickets` WHERE isanswered != 1 AND status != 5 AND status != 6 AND (lastreply != '0000-00-00 00:00:00')";
        $jsst_pendingticket = jssupportticket::$_db->get_var($jsst_query);

        jssupportticket::$jsst_data['ticket_total']['allticket'] = $jsst_allticket;
        jssupportticket::$jsst_data['ticket_total']['openticket'] = $jsst_openticket;
        jssupportticket::$jsst_data['ticket_total']['closeticket'] = $jsst_closeticket;
        jssupportticket::$jsst_data['ticket_total']['answeredticket'] = $jsst_answeredticket;
        jssupportticket::$jsst_data['ticket_total']['overdueticket'] = $jsst_overdueticket;
        jssupportticket::$jsst_data['ticket_total']['pendingticket'] = $jsst_pendingticket;

        $jsst_query = "SELECT COUNT(id) FROM `".jssupportticket::$_db->prefix."js_ticket_tickets`";
        jssupportticket::$jsst_data['total_tickets']['total_ticket'] = jssupportticket::$_db->get_var($jsst_query);
        $jsst_query = "SELECT COUNT(id) FROM `".jssupportticket::$_db->prefix."js_ticket_departments`";
        jssupportticket::$jsst_data['total_tickets']['total_department'] = jssupportticket::$_db->get_var($jsst_query);

        if(in_array('agent', jssupportticket::$_active_addons)){
            $jsst_query = "SELECT COUNT(id) FROM `".jssupportticket::$_db->prefix."js_ticket_staff`";
            jssupportticket::$jsst_data['total_tickets']['total_staff'] = jssupportticket::$_db->get_var($jsst_query);
        }else{
            jssupportticket::$jsst_data['total_tickets']['total_staff'] = 0;
        }
        if(in_array('feedback', jssupportticket::$_active_addons)){
            /* Answers, from the one table satisfaction is kept in since 6.5.
               The state filter is not optional: a survey that has been sent
               and not replied to is a row here too, and counting it would put
               a number on this dashboard that no customer has said anything
               to. (Roadmap 5.0-ANA-03) */
            $jsst_query = "SELECT COUNT(id) FROM `".jssupportticket::$_db->prefix."js_ticket_satisfaction` WHERE state = 'answered'";
            jssupportticket::$jsst_data['total_tickets']['total_feedback'] = jssupportticket::$_db->get_var($jsst_query);
        }else{
            jssupportticket::$jsst_data['total_tickets']['total_feedback'] = 0;
        }
    }

    function makeDir($jsst_path) {
        if (empty($jsst_path)) {
            return;
        }

        // --- INITIALIZE WP_FILESYSTEM ---
        global $wp_filesystem;
        if (empty($wp_filesystem)) {
            do_action('jssupportticket_load_wp_file');
        }
        if ( ! WP_Filesystem() ) {
            return false;
        }
        $jsst_wp_filesystem = $wp_filesystem;

        // Replaced file_exists() with $jsst_wp_filesystem->exists()
        if (!$jsst_wp_filesystem->exists($jsst_path)) {
            // Replaced mkdir() with $jsst_wp_filesystem->mkdir()
            // 0755 is the standard permission for WordPress directories
            $jsst_wp_filesystem->mkdir($jsst_path, 0755);

            $jsst_index_file = $jsst_path . '/index.html';
            
            // Replaced fopen() and fclose() with $jsst_wp_filesystem->put_contents()
            // We pass an empty string to create a blank index.html file
            $jsst_wp_filesystem->put_contents($jsst_index_file, '', FS_CHMOD_FILE);
        }
    }

    function checkExtension($jsst_filename) {
        $jsst_i = strrpos($jsst_filename, ".");
        if (!$jsst_i)
            return 'N';
        $jsst_l = jssupportticketphplib::JSST_strlen($jsst_filename) - $jsst_i;
        $jsst_ext = jssupportticketphplib::JSST_substr($jsst_filename, $jsst_i + 1, $jsst_l);
        $jsst_extensions = jssupportticketphplib::JSST_explode(",", jssupportticket::$_config['file_extension']);
        $jsst_match = 'N';
        foreach ($jsst_extensions as $jsst_extension) {
            if (strtolower($jsst_extension) == jssupportticketphplib::JSST_strtolower($jsst_ext)) {
                $jsst_match = 'Y';
                break;
            }
        }
        return $jsst_match;
    }

    function getColorCode($jsst_filestring, $jsst_color1No) {
        if (strstr($jsst_filestring, '$jsst_color1' . $jsst_color1No)) {
            $jsst_path1 = jssupportticketphplib::JSST_strpos($jsst_filestring, '$jsst_color1' . $jsst_color1No);
            $jsst_path1 = jssupportticketphplib::JSST_strpos($jsst_filestring, '#', $jsst_path1);
            $jsst_path2 = jssupportticketphplib::JSST_strpos($jsst_filestring, ';', $jsst_path1);
            $jsst_color1code = jssupportticketphplib::JSST_substr($jsst_filestring, $jsst_path1, $jsst_path2 - $jsst_path1 - 1);
            return $jsst_color1code;
        }
    }

    function stripslashesFull($jsst_input){// testing this function/.
        if (is_array($jsst_input)) {
            $jsst_input = array_map(array($this,'stripslashesFull'), $jsst_input);
        } elseif (is_object($jsst_input)) {
            $jsst_vars = get_object_vars($jsst_input);
            foreach ($jsst_vars as $jsst_k=>$jsst_v) {
                $jsst_input->{$jsst_k} = $this->stripslashesFull($jsst_v);
            }
        } else {
            $jsst_input = jssupportticketphplib::JSST_stripslashes($jsst_input);
        }
        return $jsst_input;
    }

    function getUserNameById($jsst_id){
        if (!is_numeric($jsst_id))
            return false;
        $jsst_query = jssupportticket::$_db->prepare("SELECT user_nicename AS name FROM `" . jssupportticket::$_db->prefix . "js_ticket_users` WHERE id = %d", $jsst_id);
        $jsst_username = jssupportticket::$_db->get_var($jsst_query);
        return $jsst_username;
    }

    /**
     * May the current user browse the customer list behind the "Select user"
     * popup? Administrators may, and so may somebody on the Agents list — the
     * popup is how an agent picks the customer on an export or a new ticket.
     *
     * Asked from both halves of that popup, the listing and the search, because
     * a popup that lists customers but finds none when you search it looks like
     * a site with no customers rather than a refusal.
     */
    private function canBrowseUserList() {
        if (current_user_can('manage_options')) {
            return true;
        }
        if (in_array('agent', jssupportticket::$_active_addons)) {
            $jsst_agent_model = JSSTincluder::getJSModel('agent');
            if ($jsst_agent_model && method_exists($jsst_agent_model, 'isUserStaff') && $jsst_agent_model->isUserStaff()) {
                return true;
            }
        }
        return false;
    }

    function getusersearchajax() {
        $jsst_nonce = JSSTrequest::getVar('_wpnonce');
        if (! wp_verify_nonce( $jsst_nonce, 'get-usersearch-ajax') ) {
            die( esc_html__( 'Security check Failed', 'js-support-ticket' ) );
        }
        if (!$this->canBrowseUserList()) {
            return '';
        }
        $jsst_username = JSSTrequest::getVar('username');
        $jsst_name = JSSTrequest::getVar('name');
        $jsst_emailaddress = JSSTrequest::getVar('emailaddress');
        /* The picker's single box: one term matched against name, username
           and email together. The three separate fields are still honoured
           for any screen that posts them. */
        $jsst_q = trim((string) JSSTrequest::getVar('q'));
        $jsst_canloadresult = false;
        $jsst_args = array();
        $jsst_query = "SELECT DISTINCT user.id AS userid, user.name AS username, user.user_email AS useremail, user.display_name AS userdisplayname
                    FROM `" . jssupportticket::$_db->prefix . "js_ticket_users` AS user ";
                    if(in_array('agent',jssupportticket::$_active_addons)){
                        $jsst_query .= " WHERE NOT EXISTS( SELECT staff.id FROM `" . jssupportticket::$_db->prefix . "js_ticket_staff` AS staff WHERE user.id = staff.uid) ";
                    }else{
                        $jsst_query .= " WHERE 1 = 1 "; // to handle filter cases
                    }
        if (jssupportticketphplib::JSST_strlen($jsst_q) > 0) {
            $jsst_like = '%' . jssupportticket::$_db->esc_like($jsst_q) . '%';
            $jsst_query .= " AND (user.display_name LIKE %s OR user.user_email LIKE %s OR user.name LIKE %s)";
            array_push($jsst_args, $jsst_like, $jsst_like, $jsst_like);
            $jsst_canloadresult = true;
        }
        if (jssupportticketphplib::JSST_strlen($jsst_name) > 0) {
            $jsst_query .= " AND user.display_name LIKE %s";
            $jsst_args[] = '%'.$jsst_name.'%';
            $jsst_canloadresult = true;
        }
        if (jssupportticketphplib::JSST_strlen($jsst_emailaddress) > 0) {
            $jsst_query .= " AND user.user_email LIKE %s";
            $jsst_args[] = '%'.$jsst_emailaddress.'%';
            $jsst_canloadresult = true;
        }
        if (jssupportticketphplib::JSST_strlen($jsst_username) > 0) {
            $jsst_query .= " AND user.name LIKE %s";
            $jsst_args[] = '%'.$jsst_username.'%';
            $jsst_canloadresult = true;
        }
        if($jsst_canloadresult){
            if(!empty($jsst_args)){
                $jsst_query = jssupportticket::$_db->prepare($jsst_query, $jsst_args);
            }
            $jsst_users = jssupportticket::$_db->get_results($jsst_query);
            if(!empty($jsst_users)){
                $jsst_result = $this->userPickTable($jsst_users);
            }else{
                $jsst_result= JSSTlayout::getNoRecordFound();
            }
        }else{ // reset button
            //$jsst_result ='<div class="js-staff-searc-desc">'. esc_html(__('Use search feature to select the user','js-support-ticket')).'</div>';
            $jsst_result = $this->getuserlistajax(0);
        }

        return $jsst_result;
    }

    function getuserlistajax($jsst_ajaxCall = 1){
        if ($jsst_ajaxCall == 1) {
            $jsst_nonce = JSSTrequest::getVar('_wpnonce');
            if (! wp_verify_nonce( $jsst_nonce, 'get-user-list-ajax') ) {
                die( esc_html__( 'Security check Failed', 'js-support-ticket' ) );
            }
        }

        // Administrators and agents only.
        if (!$this->canBrowseUserList()) {
            die(esc_html__( 'Security check Failed: Insufficient permissions', 'js-support-ticket' ));
        }

        // SECURITY FIX: Cast to integer to prevent SQL injection in the LIMIT clause
        $jsst_userlimit = absint(JSSTrequest::getVar('userlimit', null, 0)); 
        // Ten a page: four meant paging through a dialog to find anybody.
        $jsst_maxrecorded = 10;
        
        $jsst_query = "SELECT DISTINCT COUNT(user.id)
                    FROM `" . jssupportticket::$_db->prefix . "js_ticket_users` AS user 
                    WHERE user.status = 1 ";
                    if(in_array('agent',jssupportticket::$_active_addons)){
                        $jsst_query .= " AND NOT EXISTS( SELECT staff.id FROM `" . jssupportticket::$_db->prefix . "js_ticket_staff` AS staff WHERE user.id = staff.uid) ";
                    }

        $jsst_total = jssupportticket::$_db->get_var($jsst_query);
        $jsst_limit = $jsst_userlimit * $jsst_maxrecorded;
        if($jsst_limit >= $jsst_total){
            $jsst_limit = 0;
        }
        
        $jsst_query = "SELECT DISTINCT user.id AS userid, user.name AS username, user.user_email AS useremail,
                    user.display_name AS userdisplayname
                    FROM `" . jssupportticket::$_db->prefix . "js_ticket_users` AS user 
                    WHERE user.status = 1";
                    if(in_array('agent',jssupportticket::$_active_addons)){
                        $jsst_query .= " AND NOT EXISTS( SELECT staff.id FROM `" . jssupportticket::$_db->prefix . "js_ticket_staff` AS staff WHERE user.id = staff.uid) ";
                    }
                    $jsst_query .= " LIMIT $jsst_limit, $jsst_maxrecorded";
                    
        $jsst_users = jssupportticket::$_db->get_results($jsst_query);
        $jsst_html = $this->makeUserList($jsst_users,$jsst_total,$jsst_maxrecorded,$jsst_userlimit);
        
        return $jsst_html;
    }


    /* One user list, for the "pick a user" dialog. (Roadmap 6.5-UI-07)
       The search result and the browse list drew the same four columns from
       two copies of the same markup, and the copies had already drifted - one
       of them closed a </a></span> it never opened. Both call this now. */
    private function userPickTable($jsst_users) {
        /* Two columns rather than four: the name, with the username and
           address under it, and the ID. Four columns ran off a phone, and the
           Username and Name columns usually said the same thing. The address
           is still the .js-userpopup-link each page's setUserLink() wires, and
           the picker makes the whole row click it. */
        $jsst_html = '
        <div class="jsst-table-wrap">
            <table class="jsst-table jsst-table-dense jsst-userpick-table">
                <thead>
                    <tr>
                        <th>'. esc_html(__('User', 'js-support-ticket')).'</th>
                        <th class="jsst-col-fit jsst-num">'. esc_html(__('ID', 'js-support-ticket')).'</th>
                    </tr>
                </thead>
                <tbody>';
        foreach ($jsst_users AS $jsst_user) {
            $jsst_display = ($jsst_user->userdisplayname !== '' && $jsst_user->userdisplayname !== null) ? $jsst_user->userdisplayname : $jsst_user->username;
            $jsst_login = ($jsst_user->username !== $jsst_display) ? esc_html($jsst_user->username) . ' · ' : '';
            $jsst_html .= '
                    <tr>
                        <td><span class="jsst-userpick-name">'. esc_html($jsst_display) .'</span>
                            <span class="jsst-userpick-sub">'. $jsst_login .'<a href="#" class="js-userpopup-link" data-id="'. esc_attr($jsst_user->userid) .'" data-email="'. esc_attr($jsst_user->useremail) .'" data-username="'. esc_attr($jsst_user->username) .'" data-name="'. esc_attr($jsst_user->userdisplayname) .'">'. esc_html($jsst_user->useremail) .'</a></span></td>
                        <td class="jsst-col-fit jsst-num">#'. esc_html($jsst_user->userid) .'</td>
                    </tr>';
        }
        $jsst_html .= '
                </tbody>
            </table>
        </div>';
        return $jsst_html;
    }

    function makeUserList($jsst_users,$jsst_total,$jsst_maxrecorded,$jsst_userlimit){
        $jsst_html = '';
        if(!empty($jsst_users)){
            if(is_array($jsst_users)){
                $jsst_html = $this->userPickTable($jsst_users);
            }
            $jsst_num_of_pages = ceil($jsst_total / $jsst_maxrecorded);
            $jsst_num_of_pages = ($jsst_num_of_pages > 0) ? ceil($jsst_num_of_pages) : floor($jsst_num_of_pages);
            if($jsst_num_of_pages > 0){
                $jsst_page_html = '';
                $jsst_prev = $jsst_userlimit;
                if($jsst_prev > 0){
                    $jsst_page_html .= '<a class="jsst_userlink" href="#" onclick="updateuserlist('.esc_js(($jsst_prev - 1)).');">'. esc_html(__('Previous','js-support-ticket')).'</a>';
                }
                for($jsst_i = 0; $jsst_i < $jsst_num_of_pages; $jsst_i++){
                    if($jsst_i == $jsst_userlimit)
                        $jsst_page_html .= '<span class="jsst_userlink selected" >'.($jsst_i + 1).'</span>';
                    else
                        $jsst_page_html .= '<a class="jsst_userlink" href="#" onclick="updateuserlist('.esc_js($jsst_i).');">'.esc_js(($jsst_i + 1)).'</a>';

                }
                $jsst_next = $jsst_userlimit + 1;
                if($jsst_next < $jsst_num_of_pages){
                    $jsst_page_html .= '<a class="jsst_userlink" href="#" onclick="updateuserlist('.esc_js($jsst_next).');">'. esc_html(__('Next','js-support-ticket')).'</a>';
                }
                if($jsst_page_html != ''){
                    $jsst_html .= '<div class="jsst_userpages">'.wp_kses($jsst_page_html, JSST_ALLOWED_TAGS).'</div>';
                }
            }

        }else{
            $jsst_html = JSSTlayout::getNoRecordFound();
        }
        echo wp_kses($jsst_html, JSST_ALLOWED_TAGS);
        die();
        return $jsst_html;
    }

    function storeOrderingFromPage($jsst_data) {//
        if (empty($jsst_data)) {
            return false;
        }
        $jsst_sorted_array = array();
        jssupportticketphplib::JSST_parse_str($jsst_data['fields_ordering_new'],$jsst_sorted_array);
        $jsst_sorted_array = reset($jsst_sorted_array);
        if(!empty($jsst_sorted_array)){

            if($jsst_data['ordering_for'] == 'department'){
                $jsst_row = JSSTincluder::getJSTable('departments');
                $jsst_ordering_coloumn = 'ordering';
            }elseif($jsst_data['ordering_for'] == 'priority'){
                $jsst_row = JSSTincluder::getJSTable('priorities');
                $jsst_ordering_coloumn = 'ordering';
            }elseif($jsst_data['ordering_for'] == 'status'){
                $jsst_row = JSSTincluder::getJSTable('statuses');
                $jsst_ordering_coloumn = 'ordering';
            }elseif($jsst_data['ordering_for'] == 'product'){
                $jsst_row = JSSTincluder::getJSTable('products');
                $jsst_ordering_coloumn = 'ordering';
            }elseif($jsst_data['ordering_for'] == 'fieldsordering'){
                $jsst_row = JSSTincluder::getJSTable('fieldsordering');
                $jsst_ordering_coloumn = 'ordering';
            }elseif($jsst_data['ordering_for'] == 'announcement'){
                $jsst_row = JSSTincluder::getJSTable('announcement');
                $jsst_ordering_coloumn = 'ordering';
            }elseif($jsst_data['ordering_for'] == 'faq'){
                $jsst_row = JSSTincluder::getJSTable('faq');
                $jsst_ordering_coloumn = 'ordering';
            }elseif($jsst_data['ordering_for'] == 'helptopic'){
                $jsst_row = JSSTincluder::getJSTable('helptopic');
                $jsst_ordering_coloumn = 'ordering';
            }elseif($jsst_data['ordering_for'] == 'article'){
                $jsst_row = JSSTincluder::getJSTable('articles');
                $jsst_ordering_coloumn = 'ordering';
            }elseif($jsst_data['ordering_for'] == 'download'){
                $jsst_row = JSSTincluder::getJSTable('download');
                $jsst_ordering_coloumn = 'ordering';
            }elseif($jsst_data['ordering_for'] == 'fieldordering'){
                $jsst_row = JSSTincluder::getJSTable('fieldsordering');
                $jsst_ordering_coloumn = 'ordering';
            }elseif($jsst_data['ordering_for'] == 'multiform'){
                $jsst_row = JSSTincluder::getJSTable('multiform');
                $jsst_ordering_coloumn = 'ordering';
            }

            $jsst_page_multiplier = 1;
            if($jsst_data['pagenum_for_ordering'] > 1){
                $jsst_page_multiplier = ($jsst_data['pagenum_for_ordering'] - 1) * jssupportticket::$_config['pagination_default_page_size'] + 1;
            }
            for ($jsst_i=0; $jsst_i < count($jsst_sorted_array) ; $jsst_i++) {
                $jsst_row->update(array('id' => $jsst_sorted_array[$jsst_i], $jsst_ordering_coloumn => $jsst_page_multiplier + $jsst_i));
            }
        }
        JSSTmessage::setMessage(esc_html(__('Ordering updated', 'js-support-ticket')), 'updated');
        return ;
    }

    /**
     * Called by every 4.0.0-era add-on as it activates.
     *
     * The name is historical: it was the per-add-on licence check, against
     * jshelpdesk.com/setup/, and a refusal ended the activation with die().
     * 5.0.0 does not gate an add-on on a key - a licence buys updates, not the
     * right to run what is installed - so this asks nobody and says yes. The
     * method stays because add-ons already in the field call it by name.
     */
    function updateDate($jsst_addon_name,$jsst_plugin_version){
        return JSSTincluder::getJSModel('premiumplugin')->verfifyAddonActivation($jsst_addon_name);
    }

    function getAddonSqlForActivation($jsst_addon_name,$jsst_addon_version){
        return JSSTincluder::getJSModel('premiumplugin')->verifyAddonSqlFile($jsst_addon_name,$jsst_addon_version);
    }

    function installPluginFromAjax(){
        if(!current_user_can('manage_options')){
            return false;
        }
        $jsst_nonce = JSSTrequest::getVar('_wpnonce');
        if (! wp_verify_nonce( $jsst_nonce, 'install-plugin-ajax') ) {
             die( esc_html__( 'Security check Failed', 'js-support-ticket' ) ); 
        }
        if(current_user_can( 'install_plugins' )){
            $jsst_pluginslug = JSSTrequest::getVar('pluginslug');
            if(file_exists(plugins_url($jsst_pluginslug . '/' . $jsst_pluginslug . '.php'))){
                return false;
            }
            if($jsst_pluginslug != ""){
                do_action('jssupportticket_load_wp_plugin_file');
                do_action('jssupportticket_load_wp_upgrader');
                do_action('jssupportticket_load_wp_ajax_upgrader_skin');
                do_action('jssupportticket_load_wp_plugin_upgrader');

                // Get Plugin Info
                $jsst_api = plugins_api( 'plugin_information',
                    array(
                        'slug' => $jsst_pluginslug,
                        'fields' => array(
                            'short_description' => false,
                            'sections' => false,
                            'requires' => false,
                            'rating' => false,
                            'ratings' => false,
                            'downloaded' => false,
                            'last_updated' => false,
                            'added' => false,
                            'tags' => false,
                            'compatibility' => false,
                            'homepage' => false,
                            'donate_link' => false,
                        ),
                    )
                );
                $jsst_skin     = new WP_Ajax_Upgrader_Skin();
                $jsst_upgrader = new Plugin_Upgrader( $jsst_skin );
                $jsst_upgrader->install( $jsst_api->download_link );
                if(file_exists(plugins_url($jsst_pluginslug . '/' . $jsst_pluginslug . '.php'))){
                    return true;
                }
            }
        }
        return false;
    }

    function activatePluginFromAjax(){
        if(!current_user_can('manage_options')){
            return false;
        }
        $jsst_nonce = JSSTrequest::getVar('_wpnonce');
        if (! wp_verify_nonce( $jsst_nonce, 'activate-plugin-ajax') ) {
             die( esc_html__( 'Security check Failed', 'js-support-ticket' ) ); 
        }
        if(current_user_can( 'activate_plugins')){
            $jsst_pluginslug = JSSTrequest::getVar('pluginslug');
            do_action('jssupportticket_load_wp_plugin_file');
            if(file_exists(plugins_url($jsst_pluginslug . '/' . $jsst_pluginslug . '.php'))){
                $jsst_isactivate = is_plugin_active($jsst_pluginslug.'/'.$jsst_pluginslug.'.php');
                if($jsst_isactivate){
                    return false;
                }
                if($jsst_pluginslug != ""){
                    if(!defined( 'WP_ADMIN')){
                        define( 'WP_ADMIN', TRUE );
                    }
                    // define( 'WP_NETWORK_ADMIN', TRUE ); // Need for Multisite
                    if(!defined( 'WP_USER_ADMIN')){
                        define( 'WP_USER_ADMIN', TRUE );
                    }

                    ob_get_clean();
                    do_action('jssupportticket_load_wp_admin_file');
                    do_action('jssupportticket_load_wp_plugin_file');
                    activate_plugin( $jsst_pluginslug.'/'.$jsst_pluginslug.'.php' );
                    // $jsst_isactivate = $this->run_activate_plugin( $jsst_pluginslug.'/'.$jsst_pluginslug.'.php' );
                    $jsst_isactivate = is_plugin_active($jsst_pluginslug.'/'.$jsst_pluginslug.'.php');
                    if($jsst_isactivate){
                        return true;
                    }
                }
            }
        }
        return false;
    }

    function getJSSTDateFormat(){
        $jsst_dateformat = jssupportticket::$_config['date_format'];
        if ($jsst_dateformat == 'm/d/Y' || $jsst_dateformat == 'd/m/y' || $jsst_dateformat == 'm/d/y' || $jsst_dateformat == 'd/m/Y') {
            $jsst_dash = '/';
        } else {
            $jsst_dash = '-';
        }
        $jsst_firstdash = jssupportticketphplib::JSST_strpos($jsst_dateformat, $jsst_dash, 0);
        $jsst_firstvalue = jssupportticketphplib::JSST_substr($jsst_dateformat, 0, $jsst_firstdash);
        $jsst_firstdash = $jsst_firstdash + 1;
        $jsst_seconddash = jssupportticketphplib::JSST_strpos($jsst_dateformat, $jsst_dash, $jsst_firstdash);
        $jsst_secondvalue = jssupportticketphplib::JSST_substr($jsst_dateformat, $jsst_firstdash, $jsst_seconddash - $jsst_firstdash);
        $jsst_seconddash = $jsst_seconddash + 1;
        $jsst_thirdvalue = jssupportticketphplib::JSST_substr($jsst_dateformat, $jsst_seconddash, jssupportticketphplib::JSST_strlen($jsst_dateformat) - $jsst_seconddash);
        $jsst_js_dateformat = '%' . $jsst_firstvalue . $jsst_dash . '%' . $jsst_secondvalue . $jsst_dash . '%' . $jsst_thirdvalue;
        $jsst_js_scriptdateformat = $jsst_firstvalue . $jsst_dash . $jsst_secondvalue . $jsst_dash . $jsst_thirdvalue;
        $jsst_js_scriptdateformat = jssupportticketphplib::JSST_str_replace('Y', 'yy', $jsst_js_scriptdateformat);
        $jsst_js_scriptdateformat = jssupportticketphplib::JSST_str_replace('m', 'mm', $jsst_js_scriptdateformat);
        $jsst_js_scriptdateformat = jssupportticketphplib::JSST_str_replace('d', 'dd', $jsst_js_scriptdateformat);
        return $jsst_js_scriptdateformat;
    }

    function hidePopupFromAdmin(){
        if(!current_user_can('manage_options')){
            return false;
        }
        $jsst_nonce = JSSTrequest::getVar('_wpnonce');
        if (! wp_verify_nonce( $jsst_nonce, 'hide-popup-from-admin') ) {
            die( esc_html__( 'Security check Failed', 'js-support-ticket' ) );
        }
        update_option( 'jsst_hide_jsstadmin_top_banner', 1 );
    }
    function getWPUidById($jsst_id){
        if(!is_numeric($jsst_id)){
            return false;
        }

        $jsst_query = jssupportticket::$_db->prepare("SELECT user.wpuid
                    FROM `" . jssupportticket::$_db->prefix . "js_ticket_users` AS user
                    WHERE id = %d", $jsst_id);
        $jsst_wpuid = jssupportticket::$_db->get_var($jsst_query);
        return $jsst_wpuid;
    }

    function reviewBoxAction(){
        if(!current_user_can('manage_options')){
            return false;
        }
        $jsst_nonce = JSSTrequest::getVar('_wpnonce');
        if (! wp_verify_nonce( $jsst_nonce, 'review-box-action') ) {
            die( esc_html__( 'Security check Failed', 'js-support-ticket' ) );
        }
        $jsst_days = JSSTrequest::getVar('days');
        if($jsst_days == -1) {
            add_option("jssupportticket_hide_review_box", "1");
        } else {
			//jssupportticketphplib::JSST_strtotime not work porperly
            //$jsst_date = gmdate("Y-m-d", jssupportticketphplib::JSST_strtotime("+".$jsst_days." days"));
			$jsst_date = gmdate("Y-m-d", strtotime("+".$jsst_days." days"));
            update_option("jssupportticket_show_review_box_after", $jsst_date);
        }
        return true;
    }

    function getShortCodeData(){
        if( in_array('multiform', jssupportticket::$_active_addons) ){
            $jsst_query = "SELECT multiform.id, multiform.title, department.departmentname FROM `" . jssupportticket::$_db->prefix . "js_ticket_multiform` AS multiform
                LEFT JOIN `" . jssupportticket::$_db->prefix . "js_ticket_departments` AS department ON multiform.departmentid = department.id WHERE multiform.status = 1 ORDER BY multiform.id ASC";
            jssupportticket::$jsst_data[0]['multiforms'] = jssupportticket::$_db->get_results($jsst_query);
        }
        return true;
    }

    function checkIfMainCssFileIsEnqued(){
        global $wp_styles;
        if (!in_array('jssupportticket-main-css',$wp_styles->queue)) {
            // assetVersion(), not the bare product version. This is the copy that
            // actually runs on the front end - jsst_register_plugin_styles() only
            // enqueues directly when $wp_styles->queue is unset and otherwise
            // delegates here - so leaving it on 'productversion' meant every
            // front-end stylesheet shipped as ?ver=400 and stayed in the browser
            // cache across edits, which reads as "the latest changes are missing".
            wp_enqueue_style('jssupportticket-main-css', JSST_PLUGIN_URL . 'includes/css/style.css', array(), jssupportticket::assetVersion('includes/css/style.css'));
            // responsive style sheets
            wp_enqueue_style('jssupportticket-tablet-css', JSST_PLUGIN_URL . 'includes/css/style_tablet.css', array(), jssupportticket::assetVersion('includes/css/style_tablet.css'), '(min-width: 668px) and (max-width: 782px)');
            wp_enqueue_style('jssupportticket-mobile-css', JSST_PLUGIN_URL . 'includes/css/style_mobile.css', array(), jssupportticket::assetVersion('includes/css/style_mobile.css'), '(min-width: 481px) and (max-width: 667px)');
            wp_enqueue_style('jssupportticket-oldmobile-css', JSST_PLUGIN_URL . 'includes/css/style_oldmobile.css', array(), jssupportticket::assetVersion('includes/css/style_oldmobile.css'), '(max-width: 480px)');
            //wp_enqueue_style('jssupportticket-main-css');
            if(is_rtl()){
                //wp_register_style('jssupportticket-main-css-rtl', JSST_PLUGIN_URL . 'includes/css/stylertl.css');
                wp_enqueue_style('jssupportticket-main-css-rtl', JSST_PLUGIN_URL . 'includes/css/stylertl.css', array(), jssupportticket::assetVersion('includes/css/stylertl.css'));
                //wp_enqueue_style('jssupportticket-main-css-rtl');
            }
            $jsst_color1 = require_once(JSST_PLUGIN_PATH . 'includes/css/style.php');
            // wp_enqueue_style('jssupportticket-color-css', JSST_PLUGIN_URL . 'includes/css/color.css');
        }
        return true;
    }

    function updateColorFile(){
        // require_once(JSST_PLUGIN_PATH . 'includes/css/style.php');
    }

    function getSiteUrl(){
        $jsst_site_url = site_url();
        $jsst_site_url = jssupportticketphplib::JSST_str_replace("https://","",$jsst_site_url);
        $jsst_site_url = jssupportticketphplib::JSST_str_replace("http://","",$jsst_site_url);
        return $jsst_site_url;
    }

    function getNetworkSiteUrl(){
        $jsst_network_site_url = network_site_url();
        $jsst_network_site_url = jssupportticketphplib::JSST_str_replace("https://","",$jsst_network_site_url);
        $jsst_network_site_url = jssupportticketphplib::JSST_str_replace("http://","",$jsst_network_site_url);
        return $jsst_network_site_url;
    }

    /**
     * Copy WordPress users who have no help desk record into js_ticket_users.
     *
     * Nothing is created in WordPress: this is a one-way repair that gives an
     * existing WordPress account the help desk record every other route already
     * creates for it (registration, first login, an import), so accounts that
     * predate the plugin can be picked as a ticket owner. Running it twice adds
     * nothing the second time.
     */
    function addMissingUsers($jsst_show_message = 1){
        $jsst_added = 0;
        // wpdb::$users, not the site prefix: the users table is network-wide on
        // multisite, where a prefixed name is a table that does not exist. The
        // help desk's own table stays on the site prefix, which is where
        // JSSTusersTable writes.
        $jsst_wp_users_table = jssupportticket::$_db->users;
        $jsst_jsst_users_table = jssupportticket::$_db->prefix . 'js_ticket_users';

        $jsst_wpUsers = jssupportticket::$_db->get_col("SELECT ID FROM `" . $jsst_wp_users_table . "`");
        $jsst_jsstUsers = jssupportticket::$_db->get_col("SELECT wpuid FROM `" . $jsst_jsst_users_table . "`");
        if (jssupportticket::$_db->last_error != null) {
            JSSTincluder::getJSModel('systemerror')->addSystemError();
        }
        if (!is_array($jsst_wpUsers)) {
            $jsst_wpUsers = array();
        }
        if (!is_array($jsst_jsstUsers)) {
            $jsst_jsstUsers = array();
        }

        $jsst_missingUsers = array_diff($jsst_wpUsers, $jsst_jsstUsers);
        foreach ($jsst_missingUsers as $jsst_missingUser) {
            $jsst_query = jssupportticket::$_db->prepare("SELECT * FROM `" . $jsst_wp_users_table . "` WHERE ID = %d", $jsst_missingUser);
            $jsst_user = jssupportticket::$_db->get_row($jsst_query);
            if (!isset($jsst_user)) {
                continue;
            }
            $jsst_row = JSSTincluder::getJSTable('users');
            $jsst_data = array();
            $jsst_data['wpuid'] = $jsst_user->ID;
            $jsst_data['name'] = $jsst_user->user_login; // the username; the full name is display_name
            $jsst_data['display_name'] = $jsst_user->display_name;
            $jsst_data['user_nicename'] = $jsst_user->user_nicename;
            $jsst_data['user_email'] = $jsst_user->user_email;
            $jsst_data['issocial'] = 0;
            $jsst_data['socialid'] = null;
            $jsst_data['status'] = 1;
            $jsst_data['autogenerated'] = 0;
            $jsst_data['created'] = date_i18n('Y-m-d H:i:s');
            $jsst_row->bind($jsst_data);
            if ($jsst_row->store()) {
                // Counted, rather than flagged: the old flag shared its variable
                // with the loop, so the message depended on the last row seen.
                $jsst_added++;
            }
        }
        if ($jsst_show_message == 1) {
            if ($jsst_added > 0) {
                /* translators: %d: number of WordPress users copied into the help desk. */
                JSSTmessage::setMessage(sprintf(esc_html(_n('%d WordPress user added to the help desk.', '%d WordPress users added to the help desk.', $jsst_added, 'js-support-ticket')), $jsst_added), 'updated');
            } else {
                JSSTmessage::setMessage(esc_html(__('Every WordPress user already has a help desk record.', 'js-support-ticket')), 'updated');
            }
        }
        return $jsst_added;
    }

    function jsstremovetags($jsst_message){
        $jsst_message = jssupportticketphplib::JSST_preg_replace('#<(/?\s*script\b[^>]*)>#i', '&lt;$1&gt;', $jsst_message);
        return $jsst_message;
    }

    function getSanitizedEditorData($jsst_data){
       $jsst_data = wp_filter_post_kses(wpautop((string) $jsst_data)); // (string): a message-less e-mail passed null (PHP 8 notice)
       /* `data-vbtype` is what marks a ticket page's own attachment links for the
          image viewer, and nothing else uses it, so written content may not carry
          it: a message can then never pass for one of those links. KSES output
          is slashed, hence the strip and re-add. */
       $jsst_data = addslashes(self::removeViewerAttributes(stripslashes($jsst_data)));
       return $jsst_data;
    }

    /**
     * A ticket message, reply or note as it is stored: getSanitizedEditorData()
     * and then the rules for text written by someone other than its reader
     * (see untrustedHtml()). The editor fields an administrator writes for the
     * site (signatures, offline and visitor messages, articles) keep using
     * getSanitizedEditorData() alone. Slashed, like getSanitizedEditorData().
     * (5.1.1)
     */
    function getSanitizedTicketText($jsst_data){
        $jsst_data = $this->getSanitizedEditorData($jsst_data);
        return addslashes($this->untrustedHtml(stripslashes($jsst_data)));
    }

    /**
     * Ticket content as shown on a ticket page: untrustedHtml(). Run after
     * wp_kses_post().
     *
     * Until 5.1.1 this only took away the image viewer's markers (`data-vbtype`,
     * `data-href`): getSanitizedEditorData() strips `data-vbtype` on save, but
     * replies are shown through html_entity_decode(), so an entity-encoded tag
     * got past that and became a real attachment-viewer link on the page
     * (reported by Wordfence against 5.0.4). Filtering on the way out also
     * covers content stored before a change and content saved by other routes.
     */
    function stripViewerMarkup($jsst_html){
        return $this->untrustedHtml($jsst_html);
    }

    /**
     * HTML written by someone other than the person reading it - a visitor's
     * ticket, a customer's reply, an e-mail, an agent's note - made safe to put
     * inside one of the plugin's own pages.
     *
     * wp_kses_post() is the right filter for a post an editor publishes, not for
     * this. It keeps `id`, `class`, `name` and `data-*` on every tag, and with
     * them a message can pass for part of the page around it: the page's own
     * scripts find elements by those names. Reported by Patchstack against
     * 5.1.0: the ticket screens started jQuery UI Tabs on `#tabs`, which neither
     * screen has, so a visitor's `<div id="tabs">` holding a link to their own
     * site was taken for the tabs, the link's page was loaded into the
     * administrator's screen and its script ran. 5.0.6 and 5.0.7 had closed two
     * single cases of the same thing (a `data-vbtype` link taken for an
     * attachment, a button with the AI toggle's class and `data-id`). This
     * closes the kind:
     *
     * - no `id`, `name`, `class` or `data-*`, so no selector, getElementById or
     *   named property of the page can reach written content;
     * - no `for`, `commandfor`, `popovertarget` or `usemap`, which point at
     *   another element by its id;
     * - no form controls, labels, dialogs, image maps or embedded objects;
     * - only CSS that cannot move content or paint outside its own box:
     *   colours, fonts, text alignment and decoration, borders and padding.
     *   Margins, sizes, display, float, shadows, outlines and positioning are
     *   dropped, so a message cannot cover the screen around it. Published
     *   content (publishedHtml) keeps its layout and loses only positioning.
     *
     * Text, links, images, lists, tables, quotes and inline styling are kept.
     * Works on every supported WordPress version (plain kses, no tag parser).
     * (5.1.1)
     */
    function untrustedHtml($jsst_html, $jsst_keepanchors = false){
        $jsst_html = (string) $jsst_html;
        if ($jsst_html === '' || strpos($jsst_html, '<') === false) {
            return $jsst_html;
        }
        $jsst_styles = $jsst_keepanchors ? 'untrustedStyles' : 'untrustedTextStyles';
        add_filter('safe_style_css', array(__CLASS__, $jsst_styles), PHP_INT_MAX);
        $jsst_html = wp_kses($jsst_html, self::untrustedAllowedHtml($jsst_keepanchors));
        remove_filter('safe_style_css', array(__CLASS__, $jsst_styles), PHP_INT_MAX);
        return $jsst_html;
    }

    /**
     * Knowledge-base articles, FAQs, announcements and download descriptions:
     * untrustedHtml() that keeps `id` and `class`. They are site content an
     * agent may write and an administrator reads, like a post, and they use ids
     * for links within an article and classes for the theme's styling. The
     * pages that show them have no script that takes an element by its id or
     * class and acts on it (5.1.1 checked them; makeMultiFormUrl() now accepts
     * only an address on the site). Everything else untrustedHtml() removes,
     * this removes too. (5.1.1)
     */
    function publishedHtml($jsst_html){
        $jsst_html = $this->untrustedHtml($jsst_html, true);
        if (stripos($jsst_html, ' id=') === false && stripos($jsst_html, ' class=') === false) {
            return $jsst_html;
        }
        /* Ids and classes are kept only when they look like an author's own
           anchor or style names, never the plugin's (js-..., jsst..., mjtc...):
           an article cannot pass for one of the page's controls either. Needs
           WordPress's tag parser (6.2); before that, none are kept. */
        if (!class_exists('WP_HTML_Tag_Processor')) {
            return $this->untrustedHtml($jsst_html);
        }
        $jsst_tags = new WP_HTML_Tag_Processor($jsst_html);
        while ($jsst_tags->next_tag()) {
            $jsst_id = $jsst_tags->get_attribute('id');
            if (is_string($jsst_id) && !self::isAuthorsName($jsst_id)) {
                $jsst_tags->remove_attribute('id');
            }
            $jsst_class = $jsst_tags->get_attribute('class');
            if (is_string($jsst_class)) {
                $jsst_keep = array();
                foreach (preg_split('/\s+/', trim($jsst_class)) as $jsst_one) {
                    if ($jsst_one !== '' && self::isAuthorsName($jsst_one)) {
                        $jsst_keep[] = $jsst_one;
                    }
                }
                if ($jsst_keep) {
                    $jsst_tags->set_attribute('class', implode(' ', $jsst_keep));
                } else {
                    $jsst_tags->remove_attribute('class');
                }
            }
        }
        return $jsst_tags->get_updated_html();
    }

    /** An id or class an article's author would write, and none of the plugin's own names. (5.1.1) */
    private static function isAuthorsName($jsst_name) {
        return (bool) preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', (string) $jsst_name)
            && !preg_match('/^(js-|js_|jsst|jsticket|mjtc|zywrap|zy_|venobox|vbox|ui-|tk_|multiform|wp-|jssupportticket|jstran)/i', (string) $jsst_name)
            /* Unprefixed names the plugin's own scripts look up, and the
               globals an element id could shadow. (5.1.1) */
            && !preg_match('/^(ajaxurl|records|filesize|fileext|specialclass|timer|nonce|premade|helptopic|common)$/i', (string) $jsst_name);
    }

    private static $jsst_untrustedtags = array();

    /** The tags and attributes untrustedHtml() keeps. (5.1.1) */
    public static function untrustedAllowedHtml($jsst_keepanchors = false) {
        $jsst_key = $jsst_keepanchors ? 'published' : 'untrusted';
        if (isset(self::$jsst_untrustedtags[$jsst_key])) {
            return self::$jsst_untrustedtags[$jsst_key];
        }
        $jsst_tags = wp_kses_allowed_html('post');
        $jsst_droptags = array('form', 'input', 'button', 'select', 'option', 'optgroup', 'datalist', 'textarea',
            'output', 'fieldset', 'legend', 'label', 'dialog', 'map', 'area', 'object', 'embed', 'iframe',
            'frame', 'frameset', 'template', 'slot', 'script', 'noscript', 'style', 'link', 'meta', 'base', 'svg', 'math');
        foreach ($jsst_droptags as $jsst_tag) {
            unset($jsst_tags[$jsst_tag]);
        }
        $jsst_dropattrs = array('id', 'name', 'class', 'for', 'form', 'list', 'command', 'commandfor', 'popover',
            'popovertarget', 'popovertargetaction', 'usemap', 'tabindex', 'accesskey', 'autofocus', 'contenteditable',
            'draggable', 'slot', 'is', 'itemid', 'itemref', 'anchor', 'interestfor');
        if ($jsst_keepanchors) {
            $jsst_dropattrs = array_values(array_diff($jsst_dropattrs, array('id', 'class')));
        }
        foreach ($jsst_tags as $jsst_tag => $jsst_attrs) {
            if (!is_array($jsst_attrs)) {
                $jsst_tags[$jsst_tag] = array();
                continue;
            }
            foreach (array_keys($jsst_attrs) as $jsst_attr) {
                $jsst_name = strtolower((string) $jsst_attr);
                if (in_array($jsst_name, $jsst_dropattrs, true) || strpos($jsst_name, 'data-') === 0 || strpos($jsst_name, 'on') === 0) {
                    unset($jsst_tags[$jsst_tag][$jsst_attr]);
                }
            }
        }
        self::$jsst_untrustedtags[$jsst_key] = $jsst_tags;
        return $jsst_tags;
    }

    /**
     * `safe_style_css` while untrustedHtml() runs on someone else's text: only
     * properties that cannot move content or paint outside its own box. A
     * negative margin, a size, `display`, a shadow or an outline could otherwise
     * draw a fake customer block or link over the page around the message.
     * Kept only where the site allows them already. (5.1.1)
     */
    public static function untrustedTextStyles($jsst_props) {
        $jsst_keep = array('color', 'background-color', 'font', 'font-family', 'font-size', 'font-style', 'font-variant',
            'font-weight', 'text-align', 'text-decoration', 'text-decoration-color', 'text-decoration-line',
            'text-decoration-style', 'text-decoration-thickness', 'text-transform', 'line-height',
            'border', 'border-width', 'border-style', 'border-color', 'border-radius', 'border-collapse',
            'border-top', 'border-right', 'border-bottom', 'border-left',
            'border-top-color', 'border-top-style', 'border-top-width', 'border-right-color', 'border-right-style',
            'border-right-width', 'border-bottom-color', 'border-bottom-style', 'border-bottom-width',
            'border-left-color', 'border-left-style', 'border-left-width',
            'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'list-style', 'list-style-type');
        return array_values(array_intersect((array) $jsst_props, $jsst_keep));
    }

    /** `safe_style_css` while publishedHtml() runs: nothing that moves content out of its place. (5.1.1) */
    public static function untrustedStyles($jsst_props) {
        $jsst_moving = array('position', 'top', 'right', 'bottom', 'left', 'inset', 'inset-block', 'inset-inline',
            'inset-block-start', 'inset-block-end', 'inset-inline-start', 'inset-inline-end', 'z-index', 'transform',
            'translate');
        return array_values(array_diff((array) $jsst_props, $jsst_moving));
    }

    /**
     * `data-vbtype` and `data-href` removed from every tag.
     *
     * This runs after kses, so nothing checks its result again: it must only
     * ever take attributes away. The first version used a regular expression,
     * which could not tell an attribute from text inside another attribute's
     * value - `class="a data-href = b" title="x onfocus=..."` lost its closing
     * quote and the title's text became live attributes. WordPress's own HTML
     * tag parser reads the markup as a browser does, so only real attributes
     * are touched. It arrived in WordPress 6.2; before that, content that
     * mentions either marker is shown as plain text rather than guessed at.
     */
    private static function removeViewerAttributes($jsst_html) {
        $jsst_html = (string) $jsst_html;
        if (stripos($jsst_html, 'data-vbtype') === false && stripos($jsst_html, 'data-href') === false) {
            return $jsst_html;
        }
        if (!class_exists('WP_HTML_Tag_Processor')) {
            return esc_html(wp_strip_all_tags($jsst_html));
        }
        $jsst_tags = new WP_HTML_Tag_Processor($jsst_html);
        while ($jsst_tags->next_tag()) {
            $jsst_tags->remove_attribute('data-vbtype');
            $jsst_tags->remove_attribute('data-href');
        }
        return $jsst_tags->get_updated_html();
    }

    function getEncriptedSiteLink(){
        $jsst_siteLink = get_option('jsst_encripted_site_link');
        if ($jsst_siteLink == '') {
            include_once JSST_PLUGIN_PATH . 'includes/encoder.php';
            $jsst_encoder = new JSSTEncoder();
            $jsst_siteLink = $jsst_encoder->encrypt(get_site_url());
            update_option('jsst_encripted_site_link', $jsst_siteLink);
        }
       return $jsst_siteLink;
    }

    function checkJSSTAddoneInfo($jsst_name){
        $jsst_slug = $jsst_name.'/'.$jsst_name.'.php';
        if(file_exists(WP_PLUGIN_DIR . '/'.$jsst_slug) && is_plugin_active($jsst_slug)){
            $jsst_status = __("Activated","js-support-ticket");
            $jsst_action = __("Deactivate","js-support-ticket");
            $jsst_actionClass = 'jsst-admin-adons-status-Deactive';
            $jsst_url = "plugins.php?s=".$jsst_name."&plugin_status=active";
            $jsst_disabled = "disabled";
            $jsst_class = "js-btn-activated";
            $jsst_availability = "-1";
            $jsst_version = "";
        }else if(file_exists(WP_PLUGIN_DIR . '/'.$jsst_slug) && !is_plugin_active($jsst_slug)){
            $jsst_status = __("Deactivated","js-support-ticket");
            $jsst_action = __("Activate","js-support-ticket");
            $jsst_actionClass = 'jsst-admin-adons-status-Active';
            $jsst_url = "plugins.php?s=".$jsst_name."&plugin_status=inactive";
            $jsst_disabled = "";
            $jsst_class = "js-btn-green js-btn-active-now";
            $jsst_availability = "1";
            $jsst_version = "";
        }else if(!file_exists(WP_PLUGIN_DIR . '/'.$jsst_slug)){
            $jsst_status = __("Not Installed","js-support-ticket");
            $jsst_action = __("Install Now","js-support-ticket");
            $jsst_actionClass = 'jsst-admin-adons-status-Install';
            $jsst_url = admin_url("admin.php?page=jssupportticket&jstlay=license");
            $jsst_disabled = "";
            $jsst_class = "js-btn-install-now";
            $jsst_availability = "0";
            $jsst_version = "---";
        }
        return array("status" => $jsst_status, "action" => $jsst_action, "url" => $jsst_url, "disabled" => $jsst_disabled, "class" => $jsst_class, "availability" => $jsst_availability, "actionClass" => $jsst_actionClass, "version" => $jsst_version);
    }

    function jsstRemoveAddonUpdatesFolder($jsst_dir) {
        if (empty($jsst_dir)) return;

        // --- INITIALIZE WP_FILESYSTEM ---
        global $wp_filesystem;
        if (!function_exists('wp_handle_upload')) {
            do_action('jssupportticket_load_wp_file');
        }
        if ( ! WP_Filesystem() ) {
            return false;
        }
        $jsst_wp_filesystem = $wp_filesystem;

        // Use WP_Filesystem exists() and delete()
        if ($jsst_wp_filesystem->exists($jsst_dir)) {
            /**
             * The second parameter 'true' makes the delete recursive.
             * This single line replaces glob(), is_dir(), is_file(), and rmdir().
             */
            $jsst_wp_filesystem->delete($jsst_dir, true);
        }
    }

    function generateIndexFile($jsst_file_directory) {
        /* A blank index.html in each folder from this one up to uploads, so no
           folder lists its files. Plain PHP: these are folders PHP itself made
           in uploads. Through WP_Filesystem a host without direct file access
           printed the FTP login form here, or stopped the request outright -
           in the middle of saving a ticket's attachments. */
        $jsst_uploads_dir = wp_upload_dir();
        $jsst_uploads_path = rtrim(wp_normalize_path($jsst_uploads_dir['basedir']), '/');
        $jsst_current_dir = rtrim(wp_normalize_path($jsst_file_directory), '/');

        // Only folders inside uploads.
        if (jssupportticketphplib::JSST_strpos($jsst_current_dir, $jsst_uploads_path . '/') !== 0) {
            return;
        }
        while ($jsst_current_dir !== $jsst_uploads_path && jssupportticketphplib::JSST_strlen($jsst_current_dir) > jssupportticketphplib::JSST_strlen($jsst_uploads_path)) {
            $jsst_index_file = $jsst_current_dir . '/index.html';
            if (is_dir($jsst_current_dir) && !file_exists($jsst_index_file)) {
                @file_put_contents($jsst_index_file, ''); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            }
            $jsst_current_dir = dirname($jsst_current_dir);
        }
        return;
    }

    function jsst_get_theme_colors() {
        require_once(JSST_PLUGIN_PATH . 'includes/css/style.php');
        // Use a static variable to cache the colors after the first run.
        static $jsst_color1s = null;

        // If we already have the colors, return them immediately.
        if ($jsst_color1s !== null) {
            return $jsst_color1s;
        }

        // --- If colors are not cached, generate them now ---
        $jsst_default_colors = [
            'color1' => '#4f46e5',
            'color2' => '#2b2b2b',
            'color3' => '#f8f8f8',
            'color4' => '#636363',
            'color5' => '#d1d1d1',
            'color6' => '#e7e7e7',
            'color7' => '#ffffff',
            'color8' => '#2DA1CB',
            'color9' => '#000000'
        ];
        
        $jsst_saved_colors_json = get_option("jsst_set_theme_colors");
        $jsst_saved_colors = json_decode($jsst_saved_colors_json, true);

        $jsst_final_colors = is_array($jsst_saved_colors) && !empty($jsst_saved_colors)
            ? array_merge($jsst_default_colors, $jsst_saved_colors)
            : $jsst_default_colors;
        
        // Sanitize before and after the filter
        foreach ($jsst_final_colors as $jsst_key => $jsst_value) {
            $jsst_final_colors[$jsst_key] = jsst_validate_css_color($jsst_value); // Assumes jsst_validate_css_color() exists
        }
        $jsst_final_colors = apply_filters('cm_theme_colors', $jsst_final_colors, 'js-support-ticket');
        foreach ($jsst_final_colors as $jsst_key => $jsst_value) {
            $jsst_final_colors[$jsst_key] = jsst_validate_css_color($jsst_value);
        }
        
        // Cache the final, sanitized colors in our static variable
        $jsst_color1s = $jsst_final_colors;
        
        // Also update the class property if you still need it for other reasons
        jssupportticket::$jsst_colors = $jsst_color1s;

        return $jsst_color1s;
    }

}

?>
