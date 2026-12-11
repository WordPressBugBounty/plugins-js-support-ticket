<?php
   if(!defined('ABSPATH'))
    die('Restricted Access');
// The verification provider registers its own script — Turnstile, hCaptcha,
// either reCAPTCHA, or the self-hosted check. (Roadmap 4.0-SEC-01)
$jsst_verification = null;
if (JSSTincluder::getObjectClass('user')->isguest() && jssupportticket::$_config['show_captcha_on_visitor_from_ticket'] == 1) {
    $jsst_verification = JSSTincluder::getObjectClass('verification');
    $jsst_verification->scripts();
}

// Mirrors getInstantResolveSearch() exactly: an absent row means on, and any
// value other than 1 means off. Resolved here, at the top of the template, so
// the script block and the panel markup below cannot disagree about it.
$jsst_ir_on = !isset(jssupportticket::$_config['aiagent_enable'])
           || jssupportticket::$_config['aiagent_enable'] == 1;

// The same minimum getInstantResolveSearch() enforces, so the form does not
// send requests the server will only answer with nothing.
$jsst_ir_min = isset(jssupportticket::$_config['aiagent_min_chars'])
    ? intval(jssupportticket::$_config['aiagent_min_chars']) : 15;

// The same cap getBasicFixSuggestions() applies, so results added when the
// customer leaves a field cannot push the panel past it.
$jsst_ir_max = isset(jssupportticket::$_config['aiagent_max_results'])
    ? intval(jssupportticket::$_config['aiagent_max_results']) : 5;
if ($jsst_ir_max < 1 || $jsst_ir_max > 10) $jsst_ir_max = 5;

// Click and view tracking needs the addon: it owns the module the events post
// to, and it is the only thing that reads aiagent_analytics or writes
// the analytics table. The second half mirrors logDeflectionEvent()'s own gate,
// so the browser stops sending exactly when the endpoint would stop recording.
$jsst_ir_track = in_array('aiagent', jssupportticket::$_active_addons)
              && (!isset(jssupportticket::$_config['aiagent_analytics'])
                  || jssupportticket::$_config['aiagent_analytics'] == 1);
?>
<div class="jsst-main-up-wrapper">
<?php
if (jssupportticket::$_config['offline'] == 2) {
    if (isset(jssupportticket::$jsst_data['permission_granted']) && !jssupportticket::$jsst_data['permission_granted']) {
        // The controller refused the edit, so the form data was never loaded.
        // Stop here: the form below reads fieldordering and would fatal.
        JSSTmessage::getMessage();
        JSSTlayout::getPermissionNotGranted();
    } elseif (JSSTincluder::getObjectClass('user')->uid() != 0 || jssupportticket::$_config['visitor_can_create_ticket'] == 1) {
        JSSTmessage::getMessage();
        wp_enqueue_script('jquery-ui-datepicker');
        wp_enqueue_script('file_validate.js', JSST_PLUGIN_URL . 'includes/js/file_validate.js', array(), jssupportticket::$_config['productversion'], true);

		wp_enqueue_style('jquery-ui-css', JSST_PLUGIN_URL . 'includes/css/jquery-ui-smoothness.css', array(), jssupportticket::$_config['productversion']);
        // Emitted only while suggestions are on. These handlers used to bind
        // regardless, and jsstRunInstantResolve() reveals the panel before the
        // request comes back - so with the feature switched off every blur still
        // cost a round trip and flashed "Searching for solutions..." until the
        // empty reply hid it again. Not sending the code is the only fix that
        // also stops the request.
        $jsst_jssupportticket_js = "";
        if ($jsst_ir_on) {
        $jsst_jssupportticket_js .="
            var jsst_aiagent_timer = null;
            var jsst_aiagent_last = '';
            var jsst_aiagent_busy = false;
            var jsst_aiagent_queued = null;
            var jsst_aiagent_composing = false;
            var jsst_aiagent_min = ". intval($jsst_ir_min) .";
            var jsst_aiagent_max = ". intval($jsst_ir_max) .";
            // What the panel is showing, and for which words. Leaving a field
            // with the words unchanged adds to this rather than replacing it.
            var jsst_aiagent_shownwords = '';
            var jsst_aiagent_shownkeys = [];
            function jsstReadInstantResolve() {
                var editor = (typeof tinyMCE !== 'undefined') ? tinyMCE.get('jsticket_message') : null;
                var message = (editor && !editor.isHidden())
                    ? editor.getContent({format: 'text'})
                    : (jQuery('#jsticket_message').val() || '');

                return { subject: jQuery('#subject').val() || '', message: message };
            }
            /* The words the search would see. Typing a space, a comma or a full
               stop does not change them, so it does not cost a request. */
            function jsstInstantResolveWords(text) {
                return (text.subject + ' ' + text.message).toLowerCase()
                    .replace(/[^\\p{L}\\p{N}]+/gu, ' ').trim();
            }
            function jsstHideInstantResolve() {
                jQuery('#jsst-instant-fix-wrapper').hide();
                jQuery('#jsst-instant-fix-container').empty();
            }
            function jsstRunInstantResolve(withAnswer) {
                var text = jsstReadInstantResolve();
                var words = jsstInstantResolveWords(text);

                if (words.length < jsst_aiagent_min) {
                    jsstHideInstantResolve();
                    jsst_aiagent_last = '';
                    return;
                }

                // Unchanged words return identical links and, with the AI layer
                // on, pay for the same answer a second time.
                var signature = (withAnswer ? 'A|' : 'L|') + words;
                if (signature === jsst_aiagent_last) return;

                // One request at a time. Aborting in the browser does not stop
                // the server, so a new search waits for the current one and then
                // runs once, on whatever the text is by then. An answer request
                // that had to wait is not downgraded to a links-only one.
                if (jsst_aiagent_busy) {
                    jsst_aiagent_queued = (jsst_aiagent_queued === true) || withAnswer;
                    return;
                }
                jsst_aiagent_busy = true;
                jsst_aiagent_last = signature;

                // Results already on screen stay there until new ones replace
                // them; the spinner is only for an empty panel.
                var container = jQuery('#jsst-instant-fix-container');
                if (container.children('.jsst-fix-grid').length === 0) {
                    container.html('<div class=\"jsst-fix-loading\"><img src=\"". esc_url(JSST_PLUGIN_URL) ."includes/images/loading.gif\" alt=\"".esc_html(__("Loading...", "js-support-ticket")) ."\" />". esc_html(__("Searching for solutions...", "js-support-ticket")) ."</div>');
                    jQuery('#jsst-instant-fix-wrapper').show();
                }

                jQuery.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    dataType: 'json',
                    // A server that does not answer must not leave the panel
                    // saying 'Searching' for ever.
                    timeout: 8000,
                    data: {
                        action: 'jsticket_ajax',
                        jstmod: 'ticket',
                        task: 'getInstantResolveSearch',
                        subject: text.subject,
                        message: text.message,
                        summary: withAnswer ? 1 : 0,
                        '_wpnonce': '". esc_attr(wp_create_nonce("get-aiagent-search")) ."'
                    }
                }).done(function(results) {
                    jsstRenderInstantResolve(jQuery.isArray(results) ? results : [], { answer: withAnswer, words: words });
                }).fail(function() {
                    // Timeout, an expired nonce ('Security check Failed' is not
                    // JSON), a PHP notice in the output: all end here. Nothing
                    // useful can be shown, so a spinner is taken down rather than
                    // left running, and the same text may be tried again.
                    jsst_aiagent_last = '';
                    if (jQuery('#jsst-instant-fix-container').children('.jsst-fix-grid').length === 0) {
                        jsstHideInstantResolve();
                    }
                }).always(function() {
                    jsst_aiagent_busy = false;
                    if (jsst_aiagent_queued !== null) {
                        var queued = jsst_aiagent_queued;
                        jsst_aiagent_queued = null;
                        jsstRunInstantResolve(queued);
                    }
                });
            }

            /* Typing: links only, debounced. No AI call, no tokens. */
            function jsstTriggerInstantResolve() {
                // Mid-composition text is not a question yet. Typing Japanese,
                // Chinese or Korean emits an event per keystroke while the
                // candidate is still being assembled, and searching on those
                // fragments is both wasted work and, briefly, wrong.
                if (jsst_aiagent_composing) return;

                clearTimeout(jsst_aiagent_timer);
                jsst_aiagent_timer = setTimeout(function() {
                    jsstRunInstantResolve(false);
                }, 800);
            }

            /* Finished with a field: one request that may include the answer,
               and the only one that searches WordPress posts. */
            function jsstTriggerInstantResolveAnswer() {
                clearTimeout(jsst_aiagent_timer);
                jsstRunInstantResolve(true);
            }

            var jsst_viewed_aiagent = [];
            var jsst_aiagent_events = [];

            /*
             * Tracking posts to jstmod 'aiagent', and that module ships
             * with the addon. getPluginPath() only resolves a module name that
             * is in \$_active_addons, so without the addon the request falls
             * through to a core modules/aiagent/ that does not exist and
             * getJSModel() warns on the include before failing on the class.
             *
             * The functions still have to exist either way - the rendered cards
             * call them from onclick - so the switch is here rather than around
             * their definitions.
             */
            var jsst_aiagent_track = ". ($jsst_ir_track ? 'true' : 'false') .";

            function jsstTrackInstantResolveEvent(type, id, action) {
                if (!jsst_aiagent_track) return;
                jsst_aiagent_events.push({ type: type, id: id, action: action });
            }

            function jsstSendInstantResolveEvents() {
                if (!jsst_aiagent_track) return;
                if (jsst_aiagent_events.length === 0) return;
                var events_to_send = jsst_aiagent_events.slice();
                jsst_aiagent_events = [];

                jQuery.post(ajaxurl, {
                    action: 'jsticket_ajax',
                    jstmod: 'aiagent',
                    task: 'logInstantResolveEvent',
                    events: JSON.stringify(events_to_send),
                    '_wpnonce': '". esc_attr(wp_create_nonce("log-aiagent-event")) ."'
                });
            }

            // Send events every 5 seconds or when leaving the page. Not even
            // registered when there is nothing to send them to, so no timer
            // wakes up every 5s to do nothing.
            if (jsst_aiagent_track) {
                setInterval(jsstSendInstantResolveEvents, 5000);
                jQuery(window).on('beforeunload', jsstSendInstantResolveEvents);
            }

            /* Everything a result carries is text from a source table or a post,
               so it is escaped before it goes into the page. */
            function jsstEscInstantResolve(value) {
                return String(value === null || value === undefined ? '' : value)
                    .replace(/[&<>\"']/g, function(c) { return '&#' + c.charCodeAt(0) + ';'; });
            }
            function jsstUrlInstantResolve(value) {
                return (typeof value === 'string' && /^https?:\/\//i.test(value)) ? jsstEscInstantResolve(value) : '';
            }

            function jsstInstantResolveKey(item) {
                if (item.type === 'ai_suggestion') return 'ai';
                return String(item.type || item.content_type || '') + '_' + (parseInt(item.id, 10) || 0);
            }

            function jsstRenderInstantResolve(results, ctx) {
                var container = jQuery('#jsst-instant-fix-container');
                var grid = container.children('.jsst-fix-grid');

                /* Leaving a field asks once more for the same words, and that
                   request may find more (WordPress pages, a written answer).
                   What the customer is already reading stays where it is: new
                   results are added around it, and nothing new means nothing
                   changes. Only different words replace the list. */
                var merging = !!(ctx && ctx.answer && ctx.words === jsst_aiagent_shownwords && grid.length > 0);
                if (merging) {
                    var room = jsst_aiagent_max - grid.children('.jsst-fix-card').not('.jsst-ai-card').length;
                    results = jQuery.grep(results, function(item) {
                        if (jQuery.inArray(jsstInstantResolveKey(item), jsst_aiagent_shownkeys) !== -1) return false;
                        if (item.type === 'ai_suggestion') return true;
                        return (room-- > 0);
                    });
                    if (results.length === 0) return;
                } else {
                    container.empty();
                    jsst_aiagent_shownkeys = [];
                    jsst_aiagent_shownwords = (ctx && ctx.words) ? ctx.words : '';

                    if(results.length === 0) {
                        jQuery('#jsst-instant-fix-wrapper').hide();
                        return;
                    }
                }
                jQuery('#jsst-instant-fix-wrapper').show();

                var aiHtml = '';
                var html = '';
                jQuery.each(results, function(index, item) {
                    jsst_aiagent_shownkeys.push(jsstInstantResolveKey(item));
                    if(item.type === 'ai_suggestion') {
                        var html_before_ai = html;
                        html = '';
                        html += '<div class=\"jsst-fix-card jsst-ai-card\" data-type=\"ai_suggestion\" data-id=\"0\">';
                        html += '<div class=\"jsst-ai-icon-wrp\">';
                        html += '<svg class=\"jsst-ai-sparkle\" xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 24 24\" fill=\"currentColor\"><path d=\"M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09l2.846.813-2.846.813a4.5 4.5 0 00-3.09 3.09zM18.259 8.715L18 9.75l-.259-1.035a3.375 3.375 0 00-2.455-2.456L14.25 6l1.036-.259a3.375 3.375 0 002.455-2.456L18 2.25l.259 1.035a3.375 3.375 0 002.456 2.456L21.75 6l-1.035.259a3.375 3.375 0 00-2.456 2.456zM16.894 20.567L16.5 21.75l-.394-1.183a2.25 2.25 0 00-1.423-1.423L13.5 18.75l1.183-.394a2.25 2.25 0 001.423-1.423l.394-1.183.394 1.183a2.25 2.25 0 001.423 1.423l1.183.394-1.183.394a2.25 2.25 0 00-1.423 1.423z\"></path></svg>';
                        html += '</div>';
                        html += '<div class=\"jsst-fix-content jsst-ai-content\">';
                        /* The addon sends this already translated and escaped,
                           naming the assistant rather than the engine behind it.
                           The fallback only matters if something produces an AI
                           card without one. */
                        html += '<span class=\"jsst-ai-badge\">' + (item.badge || '". esc_html(__('Powered by AI', 'js-support-ticket')) ."') + '</span>';
                        html += '<p class=\"jsst-ai-text\">' + jsstEscInstantResolve(item.excerpt) + '</p>';
                        html += '</div>';
                        html += '</div>';
                        aiHtml += html;
                        html = html_before_ai;
                        return; // Skip to next item in loop
                    }

                    // --- STANDARD RENDERING FOR KB/FAQ/EXTERNAL ---
                    var thumb = jsstUrlInstantResolve(item.thumbnail);
                    var thumbHtml = thumb ? '<div class=\"jsst-fix-thumb\"><img src=\"' + thumb + '\" alt=\"\" /></div>' : '';

                    var timestampHtml = '';
                    if(item.timestamp) {
                        timestampHtml = '<span class=\"jsst-fix-timestamp\">' + jsstEscInstantResolve(item.timestamp) + '</span>';
                    }

                    /*
                     * Three names for the same idea, so all three are tried.
                     * The addon sends display_type to separate a video from a
                     * web page inside the one 'scraped' source; core's free
                     * search sends only content_type. Reading item.type alone
                     * labelled every video - and every free-tier result - as an
                     * article. item.type is left to tracking, which records the
                     * source rather than the kind of document.
                     */
                    var kind = item.display_type || item.type || item.content_type;

                    var typeLabel = '". esc_js(__('Article', 'js-support-ticket')) ."';
                    if(kind === 'video' || kind === 'video_timestamp') typeLabel = '". esc_js(__('Video', 'js-support-ticket')) ."';
                    else if(kind === 'kb') typeLabel = '". esc_js(__('Knowledge Base', 'js-support-ticket')) ."';
                    else if(kind === 'faq') typeLabel = '". esc_js(__('FAQ', 'js-support-ticket')) ."';
                    else if(kind === 'canned') typeLabel = '". esc_js(__('Quick answer', 'js-support-ticket')) ."';

                    var source = jsstEscInstantResolve(item.type || item.content_type || '');
                    var id = parseInt(item.id, 10) || 0;
                    var url = jsstUrlInstantResolve(item.url);

                    // Clicks are tracked by the delegated handler bound below,
                    // not by an onclick built out of result data.
                    if(url) {
                        html += '<a href=\"' + url + '\" target=\"_blank\" rel=\"noopener\" class=\"jsst-fix-card\" data-type=\"' + source + '\" data-id=\"' + id + '\">';
                    } else {
                        html += '<div class=\"jsst-fix-card jsst-fix-card-static\" data-type=\"' + source + '\" data-id=\"' + id + '\">';
                    }
                    html += thumbHtml;
                    html += '<div class=\"jsst-fix-content\">';
                    html += '<span class=\"jsst-fix-type\">' + typeLabel + ' ' + timestampHtml + '</span>';
                    html += '<h4 class=\"jsst-fix-title\">' + jsstEscInstantResolve(item.title) + '</h4>';
                    html += '<p class=\"jsst-fix-excerpt\">' + jsstEscInstantResolve(item.excerpt) + '</p>';
                    /* A quick answer has no page to open, so the whole reply
                       opens in the card. answer_html comes from the server
                       already reduced to a short allow-list (wp_kses) and is
                       inserted as it is - never built here from raw text. */
                    if (!url && typeof item.answer_html === 'string' && item.answer_html !== '') {
                        var answerId = 'jsst-fix-answer-' + source + '-' + id;
                        html += '<div class=\"jsst-fix-answer\" id=\"' + answerId + '\" hidden>' + item.answer_html + '</div>';
                        html += '<button type=\"button\" class=\"jsst-fix-toggle\" aria-expanded=\"false\" aria-controls=\"' + answerId + '\">". esc_js(__('Show answer', 'js-support-ticket')) ."</button>';
                    }
                    html += '</div>';
                    html += url ? '</a>' : '</div>';
                    // Track View (only once per item per session)
                    var viewKey = source + '_' + id;
                    if (jQuery.inArray(viewKey, jsst_viewed_aiagent) === -1) {
                        jsst_viewed_aiagent.push(viewKey);
                        jsstTrackInstantResolveEvent(source, id, 'view');
                    }
                });

                if (merging) {
                    grid.prepend(aiHtml);
                    grid.append(html);
                    return;
                }
                html = '<div class=\"jsst-fix-grid\">' + aiHtml + html + '</div>';

                // Add 'Did this solve your issue?' button
                html += '<div class=\"jsst-fix-footer\"><button type=\"button\" class=\"button js-form-save\" onclick=\"jsstMarkSolved()\">". esc_html(__('Yes, this solved my issue!', 'js-support-ticket')) ."</button></div>';

                container.html(html);
            }

            function jsstMarkSolved() {
                // Track solve for all currently viewed items
                jQuery('.jsst-fix-card').each(function() {
                    var type = jQuery(this).data('type');
                    var id = jQuery(this).data('id');
                    if(type && id !== undefined) {
                        jsstTrackInstantResolveEvent(type, id, 'solve');
                    }
                });
                jsstSendInstantResolveEvents();
                
                // A note in the page, not a browser pop-up that blocks it.
                jQuery('#jsst-instant-fix-container').html('<div class=\"jsst-fix-solved\" role=\"status\" style=\"padding:10px 12px;border-radius:6px;background:#e6f4ea;color:#0f5132;\">". esc_js(__('Great! You can close this tab or submit a new ticket if you need more help.', 'js-support-ticket')) ."</div>');
                jQuery('#jsst-instant-fix-wrapper').show();
            }

            // Bind to inputs
            function jsstBindInstantResolveEditor(editor) {
                if (!editor || editor.jsstInstantResolveBound) return;
                editor.jsstInstantResolveBound = true;

                editor.on('keyup change undo redo', jsstTriggerInstantResolve);

                // Paste, cut and drop fire before the content lands in the
                // editor, so reading it now returns the previous text.
                editor.on('paste cut drop', function() {
                    setTimeout(jsstTriggerInstantResolve, 0);
                });

                editor.on('blur', jsstTriggerInstantResolveAnswer);
            }

            /*
             * Wait for the editor rather than for an event announcing it.
             *
             * tinyMCE.on('AddEditor') only reports editors added after it is
             * registered. wp_editor() initialises this field during the same
             * document-ready cycle, so by the time a handler here binds, that
             * event has usually already fired for jsticket_message and will
             * never fire again - which is why binding through it alone silently
             * never binds at all. Polling for the instance does not care which
             * of the two ran first, and stops the moment it finds one.
             */
            function jsstWatchInstantResolveEditor(attempt) {
                if (typeof tinyMCE === 'undefined') return;

                var jsst_list = tinyMCE.editors || [];
                for (var jsst_i = 0; jsst_i < jsst_list.length; jsst_i++) {
                    jsstBindInstantResolveEditor(jsst_list[jsst_i]);
                }

                // ~10s, then give up: the Text tab has no editor to wait for.
                if (!tinyMCE.get('jsticket_message') && attempt < 40) {
                    setTimeout(function() {
                        jsstWatchInstantResolveEditor(attempt + 1);
                    }, 250);
                }
            }

            jQuery(document).ready(function() {
                // 'input' alone, not 'input keyup'. For a text field input
                // fires for everything keyup does and for what it does not -
                // paste from the mouse, drag-drop, autofill, undo - so binding
                // both only meant calling the handler twice per keystroke.
                var jsst_fields = '#subject, #jsticket_message';

                jQuery(document).on('input', jsst_fields, jsstTriggerInstantResolve);

                // Show / hide a quick answer in its card; opening it counts as a click.
                jQuery(document).on('click', '#jsst-instant-fix-container .jsst-fix-toggle', function(e) {
                    e.preventDefault();
                    var btn = jQuery(this);
                    var card = btn.closest('.jsst-fix-card');
                    var open = btn.attr('aria-expanded') !== 'true';
                    btn.attr('aria-expanded', open ? 'true' : 'false');
                    btn.text(open ? '". esc_js(__('Hide', 'js-support-ticket')) ."' : '". esc_js(__('Show answer', 'js-support-ticket')) ."');
                    card.toggleClass('is-open', open);
                    card.find('.jsst-fix-answer').prop('hidden', !open);
                    if (open && !card.data('jsstOpened')) {
                        card.data('jsstOpened', 1);
                        jsstTrackInstantResolveEvent(card.data('type'), card.data('id'), 'click');
                        jsstSendInstantResolveEvents();
                    }
                });

                jQuery(document).on('click', '#jsst-instant-fix-container a.jsst-fix-card', function() {
                    jsstTrackInstantResolveEvent(jQuery(this).data('type'), jQuery(this).data('id'), 'click');
                    jsstSendInstantResolveEvents();
                });

                // The expensive request happens once, when they leave a field.
                jQuery(document).on('blur', jsst_fields, jsstTriggerInstantResolveAnswer);

                // An IME is composing; the field holds a half-built character.
                jQuery(document).on('compositionstart', jsst_fields, function() {
                    jsst_aiagent_composing = true;
                });
                jQuery(document).on('compositionend', jsst_fields, function() {
                    jsst_aiagent_composing = false;
                    jsstTriggerInstantResolve();
                });

                if (typeof tinyMCE === 'undefined') return;

                tinyMCE.on('AddEditor', function(e) {
                    jsstBindInstantResolveEditor(e.editor);
                });
                jsstWatchInstantResolveEditor(0);
            });
            // instant fix end
        ";
        }
        $jsst_jssupportticket_js .="
            var ajaxurl ='".esc_url(admin_url('admin-ajax.php'))."';
            function onSubmit(token) {
                document.getElementById('adminTicketform').submit();
            }
            jQuery(document).ready(function ($) {
                /*
                 * Roadmap 3.2-CORE-03 - keep submission working behind a page cache.
                 *
                 * The form nonce is part of the action URL, so on a cached site
                 * every visitor gets the same nonce and, once it expires, every
                 * guest submission is rejected. Ask for a fresh one over
                 * admin-ajax, which caching plugins do not cache.
                 *
                 * This is an enhancement, not a requirement: if the request
                 * fails, times out, or JavaScript is unavailable, the form still
                 * posts with the nonce it was rendered with, and the server
                 * returns the customer to the form with their input intact.
                 * Only the create-ticket form is refreshed; edits keep theirs.
                 */
                var jsstTicketForm = document.getElementById('adminTicketform');
                var jsstIdField = jsstTicketForm ? jsstTicketForm.querySelector('input[name=\"id\"]') : null;
                var jsstIsNewTicket = !jsstIdField || jsstIdField.value === '';
                if (jsstTicketForm && jsstIsNewTicket) {
                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        timeout: 8000,
                        data: {action: 'jsticket_ajax', jstmod: 'ticket', task: 'refreshTicketFormNonce'}
                    }).done(function (nonce) {
                        nonce = $.trim(String(nonce));
                        if (!/^[A-Za-z0-9]{6,64}$/.test(nonce)) {
                            return; // unexpected body (a login wall, an error page) - keep the rendered nonce
                        }
                        jsstTicketForm.action = jsstTicketForm.action.replace(/([?&]_wpnonce=)[^&]*/, '$1' + nonce);
                    });
                }

                $('.custom_date').datepicker({
                    dateFormat: 'yy-mm-dd'
                });
                jQuery('#tk_attachment_add').click(function () {
                    var obj = this;
                    var current_files = jQuery('input[name=\'filename[]\']').length;
                    var total_allow =". esc_attr(jssupportticket::$_config['no_of_attachement']) .";
                    var append_text = '<span class=\'tk_attachment_value_text\'><input name=\'filename[]\' type=\'file\' onchange=\"uploadfile(this,\'". esc_js(jssupportticket::$_config['file_maximum_size']) ."\',\'".esc_js(jssupportticket::$_config['file_extension']) ."\');\" size=\'20\' maxlenght=\'30\'  /><span  class=\'tk_attachment_remove\'></span></span>';
                    if (current_files < total_allow) {
                        jQuery('.tk_attachment_value_wrapperform').append(append_text);
                    } else if ((current_files === total_allow) || (current_files > total_allow)) {
                        alert('". esc_html(__('File upload limit exceeds', 'js-support-ticket'))."');
                        jQuery(obj).hide();
                    }
                });
                jQuery(document).delegate('.tk_attachment_remove', 'click', function (e) {
                    jQuery(this).parent().remove();
                    var current_files = jQuery('input[name=\'filename[]\']').length;
                    var total_allow =". esc_attr(jssupportticket::$_config['no_of_attachement']) .";
                    if (current_files < total_allow) {
                        jQuery('#tk_attachment_add').show();
                    }
                });
                /* \"You have not answered all required fields\" alone did not
                   say which one - a terms box below the fold was easy to miss.
                   The fields still needing an answer are named above the form. */
                $.validate({
                    onError: function (\$form) {
                        var names = [];
                        \$form.find('.error, .has-error input, .has-error select, .has-error textarea').each(function () {
                            var \$f = jQuery(this);
                            var \$wrap = \$f.closest('.js-ticket-from-field-wrp');
                            var label = \$wrap.find('.js-ticket-from-field-title').first().text();
                            if (!jQuery.trim(label)) { label = \$f.closest('label').text() || \$wrap.text(); }
                            label = jQuery.trim(label.replace(/\\*/g, '')).split('\\n')[0];
                            if (label && names.indexOf(label) === -1) { names.push(label); }
                        });
                        \$form.find('.jsst-missing-fields').remove();
                        if (names.length) {
                            jQuery('<div class=\"jsst-missing-fields\" role=\"alert\" style=\"margin:0 0 14px;padding:10px 12px;border-radius:6px;background:#fcf0f1;color:#8a2424;\"></div>')
                                .text('". esc_js(__('Please complete:', 'js-support-ticket')) ." ' + names.join(', '))
                                .prependTo(\$form);
                        }
                    },
                    onSuccess: function (\$form) { \$form.find('.jsst-missing-fields').remove(); return true; }
                });
            });
            // to get premade and append to isssue summery
            function getHelpTopicByDepartment(val) {
                // context tells the endpoint which form it is answering, so the
                // select it returns carries this form's classes and placeholder.
                // The empty state comes back from the server too, so both forms
                // show the same thing for a department with no topics.
                jQuery.post(ajaxurl, {action: 'jsticket_ajax', val: val, jstmod: 'department', task: 'getHelpTopicByDepartment', context: 'front', multiformid: jQuery('input[name=multiformid]').val() || '', '_wpnonce':'".esc_attr(wp_create_nonce('get-help-topic-by-department')) ."'}, function (data) {
                    if (data) {
                        jQuery('div#helptopic').html(data);
                        /* A department with no topics: nothing for the customer
                           to choose, so the field is hidden rather than showing
                           \"No help topic found\". */
                        var none = (String(data).indexOf('helptopic-no-rec') !== -1);
                        jQuery('div#helptopic').closest('.js-ticket-from-field-wrp').toggle(!none);
                    }
                });//jquery closed
            }

            // woocommerce
            function jsst_wc_order_products(){
                var orderid = jQuery('#wcorderid').val();
				emptycombo = '<select name=\'wcproductid\' id=\'wcproductid\'  class=\'inputbox js-form-select-field js-ticket-select-field\' ><option value=\'\'>" . esc_js(__('Select Product', 'js-support-ticket')) . "</option></select>';
				jQuery('#wcproductid-wrap').html(emptycombo);
                jQuery.post(
                    ajaxurl,
                    {action: 'jsticket_ajax', jstmod: 'woocommerce', task: 'getWcOrderProductsAjax',orderid:orderid, '_wpnonce':'". esc_attr(wp_create_nonce("get-wcorder-products-ajax"))."'},
                    function (data) {
						data1 = JSON.parse(data);
                        jQuery('#wcproductid-wrap').html(jsstDecodeHTML(data1['html']));
                    }
                );
            }

            function jsst_edd_order_products(){
                var orderid = jQuery('select#eddorderid').val();
                jQuery.post(ajaxurl, {action: 'jsticket_ajax', jstmod: 'easydigitaldownloads', task: 'getEDDOrderProductsAjax', eddorderid:orderid, '_wpnonce':'". esc_attr(wp_create_nonce('get-eddorder-products-ajax')) ."'}, function (data) {
                        jQuery('#eddproductid-wrap').html(data);
                    }
                );
            }

            function jsst_eed_product_licenses(){
                var eddproductid = jQuery('select#eddproductid').val();
                var orderid = jQuery('select#eddorderid').val();
                jQuery.post(ajaxurl, {action: 'jsticket_ajax', jstmod: 'easydigitaldownloads', task: 'getEDDProductlicensesAjax', eddproductid:eddproductid, eddorderid:orderid, '_wpnonce':'". esc_attr(wp_create_nonce('get-edd-productlicenses-ajax')) ."'}, function (data) {
                        jQuery('#eddlicensekey-wrap').html(data);
                    }
                );
            }

            jQuery(document).ready(function(){
                jQuery('select#eddorderid').change(function(){
                    jsst_edd_order_products();
                });
                ";
                if(!isset(jssupportticket::$jsst_data[0]->id)){
                    $jsst_jssupportticket_js .="
                    if(jQuery('select#eddorderid').val()){
                        jsst_edd_order_products();
                    }";
                }
                $jsst_jssupportticket_js .="
                jQuery(document).on('change', 'select#eddproductid', function() {
                    jsst_eed_product_licenses();
                });
                if(jQuery('select#eddproductid').val()){
                    jsst_eed_product_licenses();
                }

                jQuery('#wcorderid').change(function(){
                    jsst_wc_order_products();
                });
                if(jQuery('#wcorderid').val()){
                    jsst_wc_order_products();
                }
            });
        ";
        wp_add_inline_script('js-support-ticket-main-js',$jsst_jssupportticket_js);
        ?>
        <span style="display:none" id="filesize"><?php echo esc_html(__('Error file size too large', 'js-support-ticket')); ?></span>
        <span style="display:none" id="fileext"><?php echo esc_html(__('The uploaded file extension not valid', 'js-support-ticket')); ?></span>
        <?php
        $jsst_loginuser_name = '';
        $jsst_loginuser_email = '';
        if (!JSSTincluder::getObjectClass('user')->isguest()) {
            $jsst_current_user = JSSTincluder::getObjectClass('user')->getJSSTCurrentUser();
            /*$jsst_loginuser_name = $jsst_current_user->user_firstname . ' ' . esc_attr($jsst_current_user->user_lastname);
            if(str_replace(' ', '', $jsst_loginuser_name) == ''){
                $jsst_loginuser_name = $jsst_current_user->user_nicename;
            }*/
            if(empty($jsst_current_user->display_name) == true){
                $jsst_loginuser_name = $jsst_current_user->user_nicename;
            }else{
                $jsst_loginuser_name = $jsst_current_user->display_name;
            }
            $jsst_loginuser_email = $jsst_current_user->user_email;
        }
        ?>
        <?php JSSTmessage::getMessage(); ?>
        <?php $jsst_formdata = JSSTformfield::getFormData(); ?>
        <?php /* JSSTbreadcrumbs::getBreadcrumbs(); */ ?>
        <?php include_once(JSST_PLUGIN_PATH . 'includes/header.php'); ?>
        <?php if (jssupportticket::$_config['new_ticket_message']) { ?>
            <div class="js-col-xs-12 js-col-md-12 js-ticket-form-instruction-message">
                <?php echo wp_kses(jssupportticket::$_config['new_ticket_message'], JSST_ALLOWED_TAGS); ?>
            </div>
            <?php }
        ?>
        <?php
        /* Support credits, said before the form rather than only when it is
           submitted: the balance, and no form at all when every department
           needs credits and there are none left. New tickets only - an existing
           ticket can always be edited. Above the form wrapper, which lays its
           children out in a row. */
        $jsst_credit_state = (!isset(jssupportticket::$jsst_data[0]->id) && in_array('paidsupport', jssupportticket::$_active_addons) && class_exists('JSSTsupportcredits'))
            ? JSSTsupportcredits::formState($jsst_loginuser_email) : null;
        /* The purchase this ticket will be linked to: the one the customer
           picked, or their only one. With several and none picked, the form
           offers them as an optional field instead. */
        $jsst_paidsupport_row = isset(jssupportticket::$jsst_data['paidsupport']) ? jssupportticket::$jsst_data['paidsupport'] : null;
        if ($jsst_paidsupport_row !== null) {
            $jsst_paidsupportid = $jsst_paidsupport_row->itemid;
        }
        if ($jsst_credit_state !== null) {
            JSSTsupportcredits::formBar($jsst_credit_state, $jsst_paidsupport_row);
        } ?>
        <div class="js-ticket-add-form-wrapper">

            <?php if ($jsst_credit_state === null || !$jsst_credit_state['blocked']): ?>
            <?php $jsst_nonce_id = isset(jssupportticket::$jsst_data[0]->id) ?jssupportticket::$jsst_data[0]->id :''; ?>
            <form class="js-ticket-form js-support-ticket-form" method="post" action="<?php echo esc_url(wp_nonce_url(jssupportticket::makeUrl(array('jstmod'=>'ticket', 'task'=>'saveticket')),"save-ticket-".$jsst_nonce_id)); ?>" id="adminTicketform" enctype="multipart/form-data">
                <?php
                $jsst_i = '';
                $jsst_fieldcounter = 0;
                $jsst_eddorderid = '';
                apply_filters('js_support_ticket_frontend_ticket_form_start',1);
                $jsst_suggestion_target = in_array('issuesummary', array_column((array) jssupportticket::$jsst_data['fieldordering'], 'field')) ? 'issuesummary' : 'subject';
                // The topic this form opens on, and the department and priority it
                // routes to. Resolved before the field loop because the fields
                // can be ordered either way round, and because a topic the
                // *server* chose - the one marked default - has to fill the same
                // blanks that picking a topic by hand does. Without it the form
                // shows an empty Priority while saveticket() quietly applies the
                // topic's own through applyFormRules(), so what the customer sees
                // is not what gets saved. (Roadmap 4.0-CORE-20)
                $jsst_topicmodel = JSSTincluder::getJSModel('helptopic');
                if(isset($jsst_formdata['helptopicid'])) $jsst_formtopicid = $jsst_formdata['helptopicid'];
                elseif(isset(jssupportticket::$jsst_data[0]->helptopicid)) $jsst_formtopicid = jssupportticket::$jsst_data[0]->helptopicid;
                elseif(JSSTrequest::getVar('helptopicid','get',0) > 0) $jsst_formtopicid = JSSTrequest::getVar('helptopicid','get');
                // Guarded because on a site still running the legacy Help Topic
                // add-on this model is the add-on's and has neither method.
                // (Roadmap 4.0-CORE-19)
                elseif(method_exists($jsst_topicmodel, 'getDefaultTopicId') && $jsst_topicmodel->getDefaultTopicId() > 0) $jsst_formtopicid = $jsst_topicmodel->getDefaultTopicId();
                else $jsst_formtopicid = '';
                $jsst_topicrouting = method_exists($jsst_topicmodel, 'getRouting') ? $jsst_topicmodel->getRouting($jsst_formtopicid) : array();
                /* Which of the two the form filled in by itself rather than being
                   told. Only these may be rewritten when the topic changes; a value
                   that came from the submitted form, from the ticket being edited or
                   from the URL is somebody's decision and is left alone. */
                $jsst_autofilled = array();
                if(!isset($jsst_formdata['departmentid']) && !isset(jssupportticket::$jsst_data[0]->departmentid) && !(JSSTrequest::getVar('departmentid','get',0) > 0)) $jsst_autofilled[] = 'departmentid';
                if(!isset($jsst_formdata['priorityid']) && !isset(jssupportticket::$jsst_data[0]->priorityid)) $jsst_autofilled[] = 'priorityid';
                foreach (jssupportticket::$jsst_data['fieldordering'] AS $jsst_field):
                    $jsst_readonlyclass = $jsst_field->readonly ? " js-form-ticket-readonly " : "";
                    $jsst_visibleclass = "";
                    if (!empty($jsst_field->visibleparams) && $jsst_field->visibleparams != '[]'){
                        $jsst_visibleclass = ' visible ';
                    }
                    $jsst_jsVisibleFunction = '';
                    if ($jsst_field->visible_field != null) {
                        $jsst_visibleparams = JSSTincluder::getJSModel('fieldordering')->getDataForVisibleField($jsst_field->visible_field);
                        if (!empty($jsst_visibleparams)) {
                            $jsst_wpnonce = wp_create_nonce("is-field-required-".$jsst_field->visible_field);
                            $jsst_jsObject = wp_json_encode($jsst_visibleparams);
                            $jsst_jsVisibleFunction = " getDataForVisibleField('".$jsst_wpnonce."', this.value, '".esc_js($jsst_field->visible_field)."', ".$jsst_jsObject.");";
                        }
                    }
                    switch ($jsst_field->field) {
                        case 'email':
                            if($jsst_fieldcounter % 2 == 0){
                                if($jsst_fieldcounter != 0){
                                    echo '</div>';
                                }
                                echo '<div class="js-ticket-add-form-wrapper">';
                            }
                            $jsst_fieldcounter++;
                            ?>
                            <div class="js-ticket-from-field-wrp <?php echo esc_attr($jsst_visibleclass); ?>">
                                <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                <div class="js-ticket-from-field">
                                    <?php
                                        if(isset($jsst_formdata['email'])) $jsst_email = $jsst_formdata['email'];
                                        elseif(isset(jssupportticket::$jsst_data[0]->email)) $jsst_email = jssupportticket::$jsst_data[0]->email;
                                        elseif(!empty($jsst_field->defaultvalue)) $jsst_email = $jsst_field->defaultvalue;
                                        else $jsst_email = $jsst_loginuser_email;

										$jsst_email = jssupportticketphplib::JSST_strip_tags($jsst_email); // in some case, p tag is attached to email
                                        echo wp_kses(JSSTformfield::text('email', $jsst_email, array('class' => 'inputbox js-ticket-form-field-input', 'data-validation' => ($jsst_field->required) ? 'required email' : 'email', 'data-validation-optional' => ($jsst_field->required) ? 'false' : 'true', 'onchange' => $jsst_jsVisibleFunction, 'placeholder'=> jssupportticket::JSST_getVarValue($jsst_field->placeholder)) + ($jsst_field->readonly ? ['readonly' => 'readonly'] : [])), JSST_ALLOWED_TAGS);
                                    ?>
                                </div>
                                <?php if(!empty($jsst_field->description)): ?>
                                    <div class="js-ticket-from-field-description">
                                        <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?php
                            break;
                        case 'fullname':
                            if($jsst_fieldcounter % 2 == 0){
                                if($jsst_fieldcounter != 0){
                                    echo '</div>';
                                }
                                echo '<div class="js-ticket-add-form-wrapper">';
                            }
                            $jsst_fieldcounter++;
                            ?>
                            <div class="js-ticket-from-field-wrp <?php echo esc_attr($jsst_visibleclass); ?>">
                                <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                <div class="js-ticket-from-field">
                                    <?php
                                        if(isset($jsst_formdata['name'])) $jsst_name = $jsst_formdata['name'];
                                        elseif(isset(jssupportticket::$jsst_data[0]->name)) $jsst_name = jssupportticket::$jsst_data[0]->name;
                                        elseif(!empty($jsst_field->defaultvalue)) $jsst_name = $jsst_field->defaultvalue;
                                        else $jsst_name = $jsst_loginuser_name;
                                        echo wp_kses(JSSTformfield::text('name', $jsst_name, array('class' => 'inputbox js-ticket-form-field-input', 'data-validation' => ($jsst_field->required) ? 'required' : '', 'onchange' => $jsst_jsVisibleFunction, 'placeholder'=> jssupportticket::JSST_getVarValue($jsst_field->placeholder)) + ($jsst_field->readonly ? ['readonly' => 'readonly'] : [])), JSST_ALLOWED_TAGS);
                                    ?>
                                </div>
                                <?php if(!empty($jsst_field->description)): ?>
                                    <div class="js-ticket-from-field-description">
                                        <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?php
                            break;
                        case 'phone':
                            if($jsst_fieldcounter % 2 == 0){
                                if($jsst_fieldcounter != 0){
                                    echo '</div>';
                                }
                                echo '<div class="js-ticket-add-form-wrapper">';
                            }
                            $jsst_fieldcounter++;
                            ?>
                            <div class="js-ticket-from-field-wrp <?php echo esc_attr($jsst_visibleclass); ?>">
                                <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                <div class="js-ticket-from-field">
                                    <?php
                                        if(isset($jsst_formdata['phone'])) $jsst_phone = $jsst_formdata['phone'];
                                        elseif(isset(jssupportticket::$jsst_data[0]->phone)) $jsst_phone = jssupportticket::$jsst_data[0]->phone;
                                        else $jsst_phone = $jsst_field->defaultvalue;
                                        echo wp_kses(JSSTformfield::text('phone', $jsst_phone, array('class' => 'inputbox js-ticket-form-field-input', 'data-validation' => ($jsst_field->required) ? 'required' : '', 'onchange' => $jsst_jsVisibleFunction, 'placeholder'=> jssupportticket::JSST_getVarValue($jsst_field->placeholder)) + ($jsst_field->readonly ? ['readonly' => 'readonly'] : [])), JSST_ALLOWED_TAGS);
                                    ?>
                                </div>
                                <?php if(!empty($jsst_field->description)): ?>
                                    <div class="js-ticket-from-field-description">
                                        <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?php
                            break;
                        case 'phoneext':
                            if($jsst_fieldcounter % 2 == 0){
                                if($jsst_fieldcounter != 0){
                                    echo '</div>';
                                }
                                echo '<div class="js-ticket-add-form-wrapper">';
                            }
                            $jsst_fieldcounter++;
                            ?>
                            <div class="js-ticket-from-field-wrp <?php echo esc_attr($jsst_visibleclass); ?>">
                                <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                <div class="js-ticket-from-field">
                                    <?php
                                        if(isset($jsst_formdata['phoneext'])) $jsst_phoneext = $jsst_formdata['phoneext'];
                                        elseif(isset(jssupportticket::$jsst_data[0]->phoneext)) $jsst_phoneext = jssupportticket::$jsst_data[0]->phoneext;
                                        else $jsst_phoneext = $jsst_field->defaultvalue;
                                        echo wp_kses(JSSTformfield::text('phoneext', $jsst_phoneext, array('class' => 'inputbox js-ticket-form-field-input', 'data-validation' => ($jsst_field->required) ? 'required' : '', 'placeholder'=> jssupportticket::JSST_getVarValue($jsst_field->placeholder)) + ($jsst_field->readonly ? ['readonly' => 'readonly'] : [])), JSST_ALLOWED_TAGS);
                                    ?>
                                </div>
                                <?php if(!empty($jsst_field->description)): ?>
                                    <div class="js-ticket-from-field-description">
                                        <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?php
                            break;
                        case 'department':
                            if($jsst_fieldcounter % 2 == 0){
                                if($jsst_fieldcounter != 0){
                                    echo '</div>';
                                }
                                echo '<div class="js-ticket-add-form-wrapper">';
                            }
                            $jsst_fieldcounter++;
                            ?>
                            <div class="js-ticket-from-field-wrp <?php echo esc_attr($jsst_visibleclass); ?>">
                                <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                <div class="js-ticket-from-field js-ticket-form-field-select">
                                    <?php 
										$jsst_disabled ="";
                                        if(isset($jsst_formdata['departmentid'])) $jsst_departmentid = $jsst_formdata['departmentid'];
                                        elseif(isset(jssupportticket::$jsst_data[0]->departmentid)) $jsst_departmentid = jssupportticket::$jsst_data[0]->departmentid;
                                        elseif(JSSTrequest::getVar('departmentid','get',0) > 0) $jsst_departmentid = JSSTrequest::getVar('departmentid','get');
                                        elseif(!empty($jsst_topicrouting['departmentid'])) $jsst_departmentid = $jsst_topicrouting['departmentid'];
                                        else $jsst_departmentid = JSSTincluder::getJSModel('department')->getDefaultDepartmentID();
										if(isset(jssupportticket::$jsst_data['formid'])){
											if(in_array('multiform',jssupportticket::$_active_addons)){
												$jsst_departmentid = JSSTincluder::getJSModel('multiform')->getDepartmentIdByFormId(jssupportticket::$jsst_data['formid']);
												if($jsst_departmentid > 0){
													//$jsst_disabled = "disabled";
												}
											}
											
										}
                                        // code for visible field
                                        if ($jsst_field->visible_field != null) {
                                            $jsst_visibleparams = JSSTincluder::getJSModel('fieldordering')->getDataForVisibleField($jsst_field->visible_field);
                                            // For default function (initial value setting)
                                            if (!empty($jsst_visibleparams)) {
                                                $jsst_wpnonce = wp_create_nonce("is-field-required-" . $jsst_field->visible_field);
                                                $jsst_jsObject = wp_json_encode($jsst_visibleparams);
                                                // Build JS function without esc_js on JSON
                                                $jsst_defaultFunc = "getDataForVisibleField('" . esc_js($jsst_wpnonce) . "', '" . esc_js($jsst_departmentid) . "', '" . esc_js($jsst_field->visible_field) . "', " . $jsst_jsObject . ");";
                                                // Attach default function on document ready
                                                if (!isset(jssupportticket::$jsst_data[0]->id)) {
                                                    $jsst_jssupportticket_js = "
                                                        jQuery(document).ready(function(){
                                                            ".$jsst_defaultFunc."
                                                        });
                                                    ";
                                                    wp_add_inline_script('js-support-ticket-main-js', $jsst_jssupportticket_js);
                                                }
                                            }
                                        }
										if($jsst_disabled == ""){
											echo wp_kses(JSSTformfield::select('departmentid', JSSTincluder::getJSModel('department')->getDepartmentForCombobox(), $jsst_departmentid, esc_html(__('Select', 'js-support-ticket')).' '.esc_html($jsst_field->fieldtitle), array('class' => 'inputbox js-ticket-select-field' . esc_attr($jsst_readonlyclass), 'onchange' => $jsst_jsVisibleFunction.' getHelpTopicByDepartment(this.value);', 'data-validation' => ($jsst_field->required) ? 'required' : '') + ($jsst_field->readonly ? ['tabindex' => '-1'] : [])), JSST_ALLOWED_TAGS);
										}else{
											echo wp_kses(JSSTformfield::select('departmentid', JSSTincluder::getJSModel('department')->getDepartmentForCombobox(), $jsst_departmentid, esc_html(__('Select', 'js-support-ticket')).' '.esc_html($jsst_field->fieldtitle), array('class' => 'inputbox js-ticket-select-field', 'onchange' => $jsst_jsVisibleFunction.' getHelpTopicByDepartment(this.value);', 'data-validation' => ($jsst_field->required) ? 'required' : '','disabled'=>'disabled')), JSST_ALLOWED_TAGS);
										}
                                    ?>
                                </div>
                                <?php if(!empty($jsst_field->description)): ?>
                                    <div class="js-ticket-from-field-description">
                                        <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?php
                            break;
                        case 'helptopic':
                            if(!JSSTmergedaddon::featureEnabled('helptopic')){
                                break;
                            }
                            if($jsst_fieldcounter % 2 == 0){
                                if($jsst_fieldcounter != 0){
                                    echo '</div>';
                                }
                                echo '<div class="js-ticket-add-form-wrapper">';
                            }
                            $jsst_fieldcounter++;
                            ?>
                            <div class="js-ticket-from-field-wrp <?php echo esc_attr($jsst_visibleclass); ?>">
                                <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                <div class="js-ticket-from-field js-ticket-form-field-select" id="helptopic">
                                    <?php
                                        // Resolved above the field loop, together with the department
                                        // and priority this topic routes to. (Roadmap 4.0-CORE-20)
                                        $jsst_helptopicid = $jsst_formtopicid;
                                        /* Filter the topic list by a department somebody actually
                                           chose. A department this form filled in by itself - from
                                           the default topic's own routing, or the site default -
                                           must not narrow the list, or the topic that set it becomes
                                           the only one reachable and every topic belonging to
                                           another department vanishes. */
                                        if (isset($jsst_departmentid) && !in_array('departmentid', $jsst_autofilled, true)) {
                                            $jsst_dep_id = $jsst_departmentid;
                                        } else{
                                            $jsst_dep_id = 0;
                                        }
                                        echo wp_kses(JSSTformfield::select('helptopicid', $jsst_topicmodel->getHelpTopicsForCombobox($jsst_dep_id), $jsst_helptopicid, esc_html(__('Select', 'js-support-ticket')).' '.esc_html($jsst_field->fieldtitle), array('class' => 'inputbox js-ticket-select-field' .esc_attr($jsst_readonlyclass), 'data-validation' => ($jsst_field->required) ? 'required' : '', 'onchange' => $jsst_jsVisibleFunction) + ($jsst_field->readonly ? ['tabindex' => '-1'] : [])), JSST_ALLOWED_TAGS);
                                        // Choosing a topic fills the department and priority the form
                                        // has not already set. (Roadmap 4.0-CORE-20)
                                        if (method_exists($jsst_topicmodel, 'formRulesScript')) {
                                            echo $jsst_topicmodel->formRulesScript($jsst_autofilled); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built here from wp_json_encode()
                                        }
                                    ?>
                                </div>
                                <?php if(!empty($jsst_field->description)): ?>
                                    <div class="js-ticket-from-field-description">
                                        <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?php
                            break;
                        case 'product':
                            if($jsst_fieldcounter % 2 == 0){
                                if($jsst_fieldcounter != 0){
                                    echo '</div>';
                                }
                                echo '<div class="js-ticket-add-form-wrapper">';
                            }
                            $jsst_fieldcounter++;
                            ?>
                            <div class="js-ticket-from-field-wrp <?php echo esc_attr($jsst_visibleclass); ?>">
                                <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                <div class="js-ticket-from-field js-ticket-form-field-select" id="product">
                                    <?php
                                        if(isset($jsst_formdata['productid'])) $jsst_productid = $jsst_formdata['productid'];
                                        elseif(isset(jssupportticket::$jsst_data[0]->productid)) $jsst_productid = jssupportticket::$jsst_data[0]->productid;
                                        else $jsst_productid = '';
                                        echo wp_kses(JSSTformfield::select('productid', JSSTincluder::getJSModel('product')->getProductForCombobox(), $jsst_productid, esc_html(__('Select', 'js-support-ticket')).' '.esc_html($jsst_field->fieldtitle), array('class ' => 'js-ticket-select-field' .esc_attr($jsst_readonlyclass), 'data-validation' => ($jsst_field->required) ? 'required' : '', 'onchange' => $jsst_jsVisibleFunction) + ($jsst_field->readonly ? ['tabindex' => '-1'] : [])), JSST_ALLOWED_TAGS);
                                    ?>
                                </div>
                                <?php if(!empty($jsst_field->description)): ?>
                                    <div class="js-ticket-from-field-description">
                                        <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?php
                            break;
                        case 'priority':
                            if($jsst_fieldcounter % 2 == 0){
                                if($jsst_fieldcounter != 0){
                                    echo '</div>';
                                }
                                echo '<div class="js-ticket-add-form-wrapper">';
                            }
                            $jsst_fieldcounter++;
                            ?>
                            <div class="js-ticket-from-field-wrp <?php echo esc_attr($jsst_visibleclass); ?>">
                                <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                <div class="js-ticket-from-field js-ticket-form-field-select">
                                    <?php
                                        if(isset($jsst_formdata['priorityid'])) $jsst_priorityid = $jsst_formdata['priorityid'];
                                        elseif(isset(jssupportticket::$jsst_data[0]->priorityid)) $jsst_priorityid = jssupportticket::$jsst_data[0]->priorityid;
                                        elseif(!empty($jsst_topicrouting['priorityid'])) $jsst_priorityid = $jsst_topicrouting['priorityid'];
                                        else $jsst_priorityid = JSSTincluder::getJSModel('priority')->getDefaultPriorityID();
                                        if (!empty($jsst_visibleparams)) {
                                            $jsst_wpnonce = wp_create_nonce("is-field-required-" . $jsst_field->visible_field);
                                            // Build JS function without esc_js on JSON
                                            $jsst_jsObject = wp_json_encode($jsst_visibleparams);
                                            $jsst_defaultFunc = "getDataForVisibleField('" . esc_js($jsst_wpnonce) . "', '" . esc_js($jsst_priorityid) . "', '" . esc_js($jsst_field->visible_field) . "', " . $jsst_jsObject . ");";
                                            // Attach default function on document ready
                                            if (!isset(jssupportticket::$jsst_data[0]->id)) {
                                                $jsst_jssupportticket_js = "
                                                    jQuery(document).ready(function(){
                                                        ".$jsst_defaultFunc."
                                                    });
                                                ";
                                                wp_add_inline_script('js-support-ticket-main-js', $jsst_jssupportticket_js);
                                            }
                                        }
                                        echo wp_kses(JSSTformfield::select('priorityid', JSSTincluder::getJSModel('priority')->getPriorityForCombobox(), $jsst_priorityid, esc_html(__('Select', 'js-support-ticket')).' '.esc_html($jsst_field->fieldtitle), array('class' => 'inputbox js-ticket-select-field' . esc_attr($jsst_readonlyclass), 'data-validation' => ($jsst_field->required) ? 'required' : '', 'onchange' => $jsst_jsVisibleFunction) + ($jsst_field->readonly ? ['tabindex' => '-1'] : [])), JSST_ALLOWED_TAGS);
                                    ?>
                                </div>
                                <?php if(!empty($jsst_field->description)): ?>
                                    <div class="js-ticket-from-field-description">
                                        <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?php
                            break;
                        case 'subject':
                            if($jsst_fieldcounter % 2 == 0){
                                if($jsst_fieldcounter != 0){
                                    echo '</div>';
                                }
                                echo '<div class="js-ticket-add-form-wrapper">';
                            }
                            $jsst_fieldcounter++;
                            ?>
                            <div class="js-ticket-from-field-wrp js-ticket-from-field-wrp-full-width">
                                <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<span style="color:red">*</span></div>
                                <div class="js-ticket-from-field">
                                    <?php
                                        if(isset($jsst_formdata['subject'])) $jsst_subject = $jsst_formdata['subject'];
                                        elseif(isset(jssupportticket::$jsst_data[0]->subject)) $jsst_subject = jssupportticket::$jsst_data[0]->subject;
                                        else $jsst_subject = $jsst_field->defaultvalue;
                                        echo wp_kses(JSSTformfield::text('subject', $jsst_subject, array('class' => 'inputbox js-ticket-form-field-input', 'data-validation' => 'required', 'onchange' => $jsst_jsVisibleFunction, 'placeholder'=> jssupportticket::JSST_getVarValue($jsst_field->placeholder)) + ($jsst_field->readonly ? ['readonly' => 'readonly'] : [])), JSST_ALLOWED_TAGS);
                                    ?>
                                </div>
                                <?php if(!empty($jsst_field->description)): ?>
                                    <div class="js-ticket-from-field-description">
                                        <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?php
                            break;
                        case 'issuesummary':
                            if($jsst_fieldcounter != 0){
                                echo '</div>';
                                $jsst_fieldcounter = 0;
                            }
                            ?>
                            <div class="js-ticket-from-field-wrp js-ticket-from-field-wrp-full-width <?php echo esc_attr($jsst_visibleclass); ?>">
                                <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                <div class="js-ticket-from-field">
                                    <?php
                                        if(isset($jsst_formdata['message'])) $jsst_message = JSSTincluder::getJSModel('jssupportticket')->getSanitizedEditorData($jsst_formdata['message']);
                                        elseif(isset(jssupportticket::$jsst_data[0]->message)) $jsst_message = jssupportticket::$jsst_data[0]->message;
                                        // defaultvalue is a nullable column, and an unset default arrives
                                        // here as null. wp_editor() runs its first argument through
                                        // stripos(), which is deprecated on null from PHP 8.1.
                                        else $jsst_message = (string) $jsst_field->defaultvalue;
                                        // $jsst_message = '';
                                        if ($jsst_field->readonly) {
                                            echo wp_kses(JSSTformfield::textarea('jsticket_message', $jsst_message, array('class' => 'inputbox js-form-textarea-field one', 'rows' => 5, 'cols' => 25, 'placeholder'=> jssupportticket::JSST_getVarValue($jsst_field->placeholder), 'readonly'=> 'readonly')), JSST_ALLOWED_TAGS);
                                        } else {
                                            wp_editor($jsst_message, 'jsticket_message', array('media_buttons' => false));
                                        }
                                        /*
                                        * Use following settings for minimal editor as all are offering
                                        */
                                        // $jsst_settings = array(
                                        //     'media_buttons' => false,
                                        //     'textarea_rows' => 10,
                                        //     'quicktags'     => false,
                                        //     'tinymce'       => array(
                                        //         'toolbar1' => 'bold,italic,underline,strikethrough,hr,|,bullist,numlist,|,link,unlink',
                                        //         'toolbar2' => ''
                                        //     ),
                                        // );
                                        // wp_editor($jsst_message, 'jsticket_message', $jsst_settings);
                                    ?>
                                </div>
                                <?php if(!empty($jsst_field->description)): ?>
                                    <div class="js-ticket-from-field-description">
                                        <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?php
                            break;
                        case 'attachments':
                            if($jsst_fieldcounter != 0){
                                echo '</div>';
                                $jsst_fieldcounter = 0;
                            }
                            ?>
                            <div class="js-ticket-reply-attachments"><!-- Attachments -->
                                <div class="js-attachment-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?><?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                <?php
                                if(isset(jssupportticket::$jsst_data[5]) && count(jssupportticket::$jsst_data[5]) > 0){
                                    $jsst_attachmentreq = '';
                                }else{
                                    $jsst_attachmentreq = $jsst_field->required == 1 ? 'required' : '';
                                }
                                ?>
                                <div class="js-attachment-field">
                                    <div class="tk_attachment_value_wrapperform tk_attachment_user_reply_wrapper">
                                        <span class="tk_attachment_value_text">
                                            <input type="file" class="inputbox js-attachment-inputbox" name="filename[]" onchange="uploadfile(this, '<?php echo esc_js(jssupportticket::$_config['file_maximum_size']); ?>', '<?php echo esc_js(jssupportticket::$_config['file_extension']); ?>');" size="20" data-validation="<?php echo esc_attr($jsst_attachmentreq); ?>" />
                                            <span class='tk_attachment_remove'></span>
                                        </span>
                                    </div>
                                    <span class="tk_attachments_configform">
                                        <?php echo esc_html(__('Maximum File Size', 'js-support-ticket'));
                                            echo ' (' . esc_html(jssupportticket::$_config['file_maximum_size']); ?>KB)<br><?php echo esc_html(__('File Extension Type', 'js-support-ticket'));
                                            echo ' (' . esc_html(jssupportticket::$_config['file_extension']) . ')'; ?>
                                    </span>
                                    <span id="tk_attachment_add" data-ident="tk_attachment_user_reply_wrapper" class="tk_attachments_addform"><?php echo esc_html(__('Add More','js-support-ticket')); ?></span>
                                </div>
                                <?php 
                                if (!empty(jssupportticket::$jsst_data[5])) {
                                    foreach (jssupportticket::$jsst_data[5] AS $jsst_attachment) {
                                        echo wp_kses('
                                        <div class="js-ticket-attached-files-wrp">
                                            <div class="js_ticketattachment">
                                                ' . esc_html($jsst_attachment->filename) . ' ( ' . esc_html($jsst_attachment->filesize) . ' ) ' . '
                                            </div>
                                            <a class="js-ticket-delete-attachment" href="'.wp_nonce_url(jssupportticket::makeUrl(array('jstmod'=>'attachment', 'task'=>'deleteattachment', 'action'=>'jstask', 'id'=>$jsst_attachment->id, 'tikcetid'=>jssupportticket::$jsst_data[0]->id, 'jsstpageid'=>jssupportticket::getPageid())),'delete-attachement-'.$jsst_attachment->id) . '">' . esc_html(__('Remove','js-support-ticket')) . '</a>
                                        </div>', JSST_ALLOWED_TAGS);
                                    }
                                }
                                if(!empty($jsst_field->description)): ?>
                                    <div class="js-ticket-from-field-description">
                                        <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                    </div>
                                    <?php 
                                endif; ?>
                            </div>
                            <?php
                            break;
                            case 'wcorderid':
                                if(!in_array('woocommerce', jssupportticket::$_active_addons)){
                                    break;
                                }
                                if(!class_exists('WooCommerce')){
                                    break;
                                }
                                if($jsst_fieldcounter % 2 == 0){
                                    if($jsst_fieldcounter != 0){
                                        echo '</div>';
                                    }
                                    echo '<div class="js-ticket-add-form-wrapper">';
                                }
                                $jsst_fieldcounter++;

                                $jsst_orderlist = array();
								if(get_current_user_id() > 0){
									/* Orders still being processed or on hold too, not only
									   completed ones: "where is my order?" is asked before
									   it is completed. Up to 100, newest first (the default
									   was the site's posts-per-page, usually 10). The
									   label is the shop's order number, which an order-
									   numbering plugin may make different from the ID.
									   (customer report, 3 November 2026) */
									foreach(wc_get_orders(array('customer_id'=>JSSTincluder::getObjectClass('user')->wpuid(),'status' => array('wc-processing', 'wc-on-hold', 'wc-completed'),'limit' => 100)) as $jsst_order){ // wp uid because of woocommerce store wp uid
										$jsst_created = $jsst_order->get_date_created();
										$jsst_orderlist[] = (object) array('id' => $jsst_order->get_id(),'text'=>'#'.$jsst_order->get_order_number().($jsst_created ? ' - '.$jsst_created->date_i18n(wc_date_format()) : ''));
									}
								}
                                if(isset($jsst_formdata['wcorderid'])) $jsst_wcorderid = $jsst_formdata['wcorderid'];
                                elseif(isset(jssupportticket::$jsst_data[0]->wcorderid)) $jsst_wcorderid = jssupportticket::$jsst_data[0]->wcorderid;
                                /* "Get Help" on an order in My Account opens this form
                                   with ?wcorderid=; it was never read, so the order had
                                   to be picked again. Only one of the customer's own,
                                   listed above. */
                                elseif(isset($_GET['wcorderid']) && in_array(absint($_GET['wcorderid']), array_map(function ($jsst_o) { return (int) $jsst_o->id; }, $jsst_orderlist), true)) $jsst_wcorderid = absint($_GET['wcorderid']);
                                else $jsst_wcorderid = '';  ?>
                                <div class="js-ticket-from-field-wrp <?php echo esc_attr($jsst_visibleclass); ?>">
                                    <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                    <div class="js-ticket-from-field js-ticket-form-field-select">
                                        <?php echo wp_kses(JSSTformfield::select('wcorderid', $jsst_orderlist, $jsst_wcorderid, esc_html(__('Select', 'js-support-ticket')).' '.esc_html($jsst_field->fieldtitle), array('class' => 'inputbox js-ticket-select-field', 'data-validation' => ($jsst_field->required) ? 'required' : '')), JSST_ALLOWED_TAGS); ?>
                                    </div>
                                    <?php if(!empty($jsst_field->description)): ?>
                                        <div class="js-ticket-from-field-description">
                                            <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <?php
                                break;
                            case 'wcproductid':
                                if(!in_array('woocommerce', jssupportticket::$_active_addons)){
                                    break;
                                }
                                if(!class_exists('WooCommerce')){
                                    break;
                                }
                                if($jsst_fieldcounter % 2 == 0){
                                    if($jsst_fieldcounter != 0){
                                        echo '</div>';
                                    }
                                    echo '<div class="js-ticket-add-form-wrapper">';
                                }
                                $jsst_fieldcounter++;

                                $jsst_itemlist = array();
                                if(isset($jsst_formdata['wcproductid'])) $jsst_wcproductid = $jsst_formdata['wcproductid'];
                                elseif(isset(jssupportticket::$jsst_data[0]->wcproductid)) $jsst_wcproductid = jssupportticket::$jsst_data[0]->wcproductid;
                                else $jsst_wcproductid = '';  ?>
                                <div class="js-ticket-from-field-wrp <?php echo esc_attr($jsst_visibleclass); ?>">
                                    <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                    <div class="js-ticket-from-field js-ticket-form-field-select" id="wcproductid-wrap">
                                        <?php echo wp_kses(JSSTformfield::select('wcproductid', $jsst_itemlist, $jsst_wcproductid, esc_html(__('Select', 'js-support-ticket')).' '.esc_html($jsst_field->fieldtitle), array('class' => 'inputbox js-ticket-select-field', 'data-validation' => ($jsst_field->required) ? 'required' : '')), JSST_ALLOWED_TAGS); ?>
                                    </div>
                                    <?php if(!empty($jsst_field->description)): ?>
                                        <div class="js-ticket-from-field-description">
                                            <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <?php
                                break;
                            case 'eddorderid':
                                if(!in_array('easydigitaldownloads', jssupportticket::$_active_addons)){
                                    break;
                                }
                                if(!class_exists('Easy_Digital_Downloads')){
                                    break;
                                }
                                if($jsst_fieldcounter % 2 == 0){
                                    if($jsst_fieldcounter != 0){
                                        echo '</div>';
                                    }
                                    echo '<div class="js-ticket-add-form-wrapper">';
                                }
                                $jsst_fieldcounter++;

                                $jsst_itemlist = array();

                                if(isset($jsst_formdata['eddorderid'])) $jsst_eddorderid = $jsst_formdata['eddorderid'];
                                elseif(isset(jssupportticket::$jsst_data[0]->eddorderid)) $jsst_eddorderid = jssupportticket::$jsst_data[0]->eddorderid;
                                elseif(isset(jssupportticket::$jsst_data['edd_order_id'])) $jsst_eddorderid = jssupportticket::$jsst_data['edd_order_id'];
                                $jsst_user_id = JSSTincluder::getObjectClass('user')->uid();
                                if(is_numeric($jsst_user_id) && $jsst_user_id > 0){
                                    $jsst_user_purchases = edd_get_users_purchases($jsst_user_id);
                                    $jsst_user_purchase_array = array();
                                    if (is_array($jsst_user_purchases) || $jsst_user_purchases instanceof Countable) {
                                        foreach ($jsst_user_purchases AS $jsst_user_purchase) {
                                            $jsst_user_purchase_array[] = (object) array('id' => $jsst_user_purchase->ID, 'text' => '#'.$jsst_user_purchase->ID.'&nbsp;('. esc_html(__('Dated','js-support-ticket')).':&nbsp;' .date_i18n(jssupportticket::$_config['date_format'], jssupportticketphplib::JSST_strtotime($jsst_user_purchase->post_date)).')');
                                        }
                                    }
                                     ?>
                                    <div class="js-ticket-from-field-wrp <?php echo esc_attr($jsst_visibleclass); ?>">
                                        <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                        <div class="js-ticket-from-field js-ticket-form-field-select" id="eddorderid-wrap">
                                            <?php echo wp_kses(JSSTformfield::select('eddorderid', $jsst_user_purchase_array, $jsst_eddorderid, esc_html(__('Select', 'js-support-ticket')).' '.esc_html($jsst_field->fieldtitle), array('class' => 'inputbox js-ticket-select-field', 'data-validation' => ($jsst_field->required) ? 'required' : '')), JSST_ALLOWED_TAGS); ?>
                                        </div>
                                        <?php if(!empty($jsst_field->description)): ?>
                                            <div class="js-ticket-from-field-description">
                                                <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php
                                }else{ ?>
                                    <div class="js-ticket-from-field-wrp <?php echo esc_attr($jsst_visibleclass); ?>">
                                        <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                        <div class="js-ticket-from-field js-ticket-form-field-select" id="eddorderid-wrap">
                                            <?php  echo wp_kses(JSSTformfield::text('eddorderid', $jsst_eddorderid, array('class' => 'inputbox js-ticket-form-field-input', 'data-validation' => ($jsst_field->required) ? 'required' : '', 'placeholder'=> jssupportticket::JSST_getVarValue($jsst_field->placeholder))), JSST_ALLOWED_TAGS); ?>
                                        </div>
                                        <?php if(!empty($jsst_field->description)): ?>
                                            <div class="js-ticket-from-field-description">
                                                <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php
                                }
                                break;
                            case 'eddproductid':
                                if(!in_array('easydigitaldownloads', jssupportticket::$_active_addons)){
                                    break;
                                }
                                if(!class_exists('Easy_Digital_Downloads')){
                                    break;
                                }
                                if(is_numeric($jsst_user_id) && $jsst_user_id > 0){
                                    if($jsst_fieldcounter % 2 == 0){
                                        if($jsst_fieldcounter != 0){
                                            echo '</div>';
                                        }
                                        echo '<div class="js-ticket-add-form-wrapper">';
                                    }
                                    $jsst_fieldcounter++;

                                    $jsst_order_products_array = array();
                                    if($jsst_eddorderid != '' && is_numeric($jsst_eddorderid)){
                                        $jsst_order_products = edd_get_payment_meta_cart_details($jsst_eddorderid);
                                        foreach ($jsst_order_products as $jsst_order_product) {
                                            $jsst_order_products_array[] = (object) array('id'=>$jsst_order_product['id'], 'text'=>$jsst_order_product['name']);
                                        }
                                    }

                                    if(isset($jsst_formdata['eddproductid'])) $jsst_eddproductid = $jsst_formdata['eddproductid'];
                                    elseif(isset(jssupportticket::$jsst_data[0]->eddproductid)) $jsst_eddproductid = jssupportticket::$jsst_data[0]->eddproductid;
                                    else $jsst_eddproductid = '';  ?>
                                    <div class="js-ticket-from-field-wrp <?php echo esc_attr($jsst_visibleclass); ?>">
                                        <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                        <div class="js-ticket-from-field" id="eddproductid-wrap">
                                            <?php echo wp_kses(JSSTformfield::select('eddproductid', $jsst_order_products_array, $jsst_eddproductid, esc_html(__('Select', 'js-support-ticket')).' '.esc_html($jsst_field->fieldtitle), array('class' => 'inputbox js-form-select-field', 'data-validation' => ($jsst_field->required) ? 'required' : '')), JSST_ALLOWED_TAGS); ?>
                                        </div>
                                        <?php if(!empty($jsst_field->description)): ?>
                                            <div class="js-ticket-from-field-description">
                                                <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php
                            }
                                break;
                            case 'eddlicensekey':
                                if(!in_array('easydigitaldownloads', jssupportticket::$_active_addons)){
                                    break;
                                }
                                if(!class_exists('Easy_Digital_Downloads')){
                                    break;
                                }
                                if(!class_exists('EDD_Software_Licensing')){
                                    break;
                                }
                                if($jsst_fieldcounter % 2 == 0){
                                    if($jsst_fieldcounter != 0){
                                        echo '</div>';
                                    }
                                    echo '<div class="js-ticket-add-form-wrapper">';
                                }
                                $jsst_fieldcounter++;
                                $jsst_license_key_array = array();
                                if($jsst_eddorderid != '' && is_numeric($jsst_eddorderid)){
                                    $jsst_license = EDD_Software_Licensing::instance();
                                    $jsst_result = $jsst_license->get_licenses_of_purchase($jsst_eddorderid);
                                    foreach ($jsst_result AS $jsst_license_record) {
                                        $jsst_license_record_licensekey = $jsst_license->get_license_key($jsst_license_record->ID);
                                        if($jsst_license_record_licensekey != ''){
                                            $jsst_license_key_array[] = (object) array('id' => $jsst_license_record_licensekey,'text' => $jsst_license_record_licensekey);
                                        }
                                    }
                                }

                                $jsst_itemlist = array();
                                if(isset($jsst_formdata['eddlicensekey'])) $jsst_eddlicensekey = $jsst_formdata['eddlicensekey'];
                                elseif(isset(jssupportticket::$jsst_data[0]->eddlicensekey)) $jsst_eddlicensekey = jssupportticket::$jsst_data[0]->eddlicensekey;
                                else $jsst_eddlicensekey = '';
                                $jsst_user_id = JSSTincluder::getObjectClass('user')->uid();
                                if(is_numeric($jsst_user_id) && $jsst_user_id > 0){
                                ?>
                                    <div class="js-ticket-from-field-wrp <?php echo esc_attr($jsst_visibleclass); ?>">
                                        <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                        <div class="js-ticket-from-field js-ticket-form-field-select" id="eddlicensekey-wrap">
                                            <?php echo wp_kses(JSSTformfield::select('eddlicensekey', $jsst_license_key_array, $jsst_eddlicensekey, esc_html(__('Select', 'js-support-ticket')).' '.esc_html($jsst_field->fieldtitle), array('class' => 'inputbox js-ticket-select-field', 'data-validation' => ($jsst_field->required) ? 'required' : '')), JSST_ALLOWED_TAGS); ?>
                                        </div>
                                        <?php if(!empty($jsst_field->description)): ?>
                                            <div class="js-ticket-from-field-description">
                                                <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <?php
                                }else{
                                    ?>
                                    <div class="js-ticket-from-field-wrp <?php echo esc_attr($jsst_visibleclass); ?>">
                                        <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                        <div class="js-ticket-from-field js-ticket-form-field-select" id="eddlicensekey-wrap">
                                            <?php  echo wp_kses(JSSTformfield::text('eddlicensekey', $jsst_eddlicensekey, array('class' => 'inputbox js-ticket-form-field-input', 'data-validation' => ($jsst_field->required) ? 'required' : '', 'placeholder'=> jssupportticket::JSST_getVarValue($jsst_field->placeholder))), JSST_ALLOWED_TAGS); ?>
                                        </div>
                                        <?php if(!empty($jsst_field->description)): ?>
                                            <div class="js-ticket-from-field-description">
                                                <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php
                                }
                                break;
                            case 'envatopurchasecode':
                                if(!in_array('envatovalidation', jssupportticket::$_active_addons)){
                                    break;
                                }
                                if(!empty(jssupportticket::$jsst_data[0]->envatodata)){
                                    $jsst_envlicense = json_decode(jssupportticket::$jsst_data[0]->envatodata, true);
                                }else{
                                    $jsst_envlicense = array();
                                }
                                if($jsst_fieldcounter % 2 == 0){
                                    if($jsst_fieldcounter != 0){
                                        echo '</div>';
                                    }
                                    echo '<div class="js-ticket-add-form-wrapper">';
                                }
                                $jsst_fieldcounter++;

                                if(isset($jsst_formdata['envatopurchasecode'])) $jsst_envatopurchasecode = $jsst_formdata['envatopurchasecode'];
                                elseif(isset($jsst_envlicense['license'])) $jsst_envatopurchasecode = $jsst_envlicense['license'];
                                else $jsst_envatopurchasecode = '';  ?>
                                <div class="js-ticket-from-field-wrp <?php echo esc_attr($jsst_visibleclass); ?>">
                                    <div class="js-ticket-from-field-title"><?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->fieldtitle)); ?>&nbsp;<?php if($jsst_field->required == 1) echo '&nbsp;<span style="color:red">*</span>'; ?></div>
                                    <div class="js-ticket-from-field js-ticket-form-field-select" id="envatopurchasecode-wrap">
                                        <?php echo wp_kses(JSSTformfield::text('envatopurchasecode', $jsst_envatopurchasecode, array('class' => 'inputbox js-ticket-form-field-input','data-validation'=>($jsst_field->required ? 'required' : ''), 'placeholder'=> jssupportticket::JSST_getVarValue($jsst_field->placeholder))), JSST_ALLOWED_TAGS); ?>
                                    </div>
                                    <?php if(!empty($jsst_field->description)): ?>
                                        <div class="js-ticket-from-field-description">
                                            <?php echo esc_html(jssupportticket::JSST_getVarValue($jsst_field->description)); ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <?php
                                break;
                        default:
                            if ($jsst_field->userfieldtype != 'termsandconditions') {
                                JSSTincluder::getObjectClass('customfields')->formCustomFields($jsst_field);
                            }
                            break;
                    }

                    //do_action_ref_array('jsst_ticket_form_field_loop', array($jsst_field, &$jsst_fieldcounter));
                    if ($jsst_ir_on && $jsst_field->field === $jsst_suggestion_target) { ?>
                        <?php // Element ids and classes below are deliberately unchanged - stylesheets key off them. ?>
                        <!-- SUGGESTIONS CONTAINER -->
                        <div id="jsst-instant-fix-wrapper" class="js-ticket-from-field-wrp js-ticket-from-field-wrp-full-width" style="display:none; margin-top: 15px;">
                            <div class="js-ticket-from-field-title">
                                <i class="js-icon-bulb"></i>
                                <?php echo esc_html(__('Suggested Answers', 'js-support-ticket')); ?>
                            </div>
                            <div class="js-ticket-from-field" id="jsst-instant-fix-container">
                                <!-- Results will be injected here via JS -->
                            </div>
                        </div>
                        <?php
                    }

                endforeach;
                if($jsst_fieldcounter != 0){
                    echo '</div>'; // close extra div open in user field
                }
                echo '<input type="hidden" id="userfeilds_total" name="userfeilds_total"  value="' . esc_attr($jsst_i) . '"  />';
                ?>
                <?php echo wp_kses(JSSTformfield::hidden('id', isset(jssupportticket::$jsst_data[0]->id) ? jssupportticket::$jsst_data[0]->id : ''), JSST_ALLOWED_TAGS); ?>
                <?php echo wp_kses(JSSTformfield::hidden('multiformid', isset(jssupportticket::$jsst_data['formid']) ? jssupportticket::$jsst_data['formid'] : '1'), JSST_ALLOWED_TAGS); ?>
                <?php echo wp_kses(JSSTformfield::hidden('attachmentdir', isset(jssupportticket::$jsst_data[0]->attachmentdir) ? jssupportticket::$jsst_data[0]->attachmentdir : ''), JSST_ALLOWED_TAGS); ?>
                <?php echo wp_kses(JSSTformfield::hidden('ticketid', isset(jssupportticket::$jsst_data[0]->ticketid) ? jssupportticket::$jsst_data[0]->ticketid : ''), JSST_ALLOWED_TAGS); ?>
                <?php echo wp_kses(JSSTformfield::hidden('created', isset(jssupportticket::$jsst_data[0]->created) ? jssupportticket::$jsst_data[0]->created : ''), JSST_ALLOWED_TAGS); ?>
                <?php echo wp_kses(JSSTformfield::hidden('uid', JSSTincluder::getObjectClass('user')->uid()), JSST_ALLOWED_TAGS); ?>
                <?php echo wp_kses(JSSTformfield::hidden('updated', isset(jssupportticket::$jsst_data[0]->updated) ? jssupportticket::$jsst_data[0]->updated : ''), JSST_ALLOWED_TAGS); ?>
                <?php echo wp_kses(JSSTformfield::hidden('form_request', 'jssupportticket'), JSST_ALLOWED_TAGS); ?>
                <?php echo wp_kses(JSSTformfield::hidden('jsstpageid', get_the_ID()), JSST_ALLOWED_TAGS); ?>
                <?php
                if(isset($jsst_paidsupportid)){
                    echo wp_kses(JSSTformfield::hidden('paidsupportid', $jsst_paidsupportid), JSST_ALLOWED_TAGS);
                } elseif (!empty(jssupportticket::$jsst_data['paidsupportitems'])) {
                    $jsst_purchases = array();
                    foreach (jssupportticket::$jsst_data['paidsupportitems'] AS $jsst_row) {
                        $jsst_purchases[] = (object) array('id' => $jsst_row->itemid, 'text' => sprintf(
                            /* translators: 1: WooCommerce order number, 2: product name */
                            __('Order #%1$s · %2$s', 'js-support-ticket'), $jsst_row->orderid, $jsst_row->itemname));
                    } ?>
                    <div class="js-ticket-from-field-wrp">
                        <div class="js-ticket-from-field-title"><?php echo esc_html(__('Purchase (optional)', 'js-support-ticket')); ?></div>
                        <div class="js-ticket-from-field js-ticket-form-field-select">
                            <?php echo wp_kses(JSSTformfield::select('paidsupportid', $jsst_purchases, '', esc_html(__('Select', 'js-support-ticket')), array('class' => 'inputbox js-ticket-select-field')), JSST_ALLOWED_TAGS); ?>
                        </div>
                    </div>
                <?php }
                ?>
                <?php
                foreach (jssupportticket::$jsst_data['fieldordering'] AS $jsst_field):
                    $jsst_visibleclass = "";
                    if (!empty($jsst_field->visibleparams) && $jsst_field->visibleparams != '[]'){
                        $jsst_visibleclass = ' visible ';
                    }
                    $jsst_jsVisibleFunction = '';
                    if ($jsst_field->visible_field != null) {
                        $jsst_visibleparams = JSSTincluder::getJSModel('fieldordering')->getDataForVisibleField($jsst_field->visible_field);
                        if (!empty($jsst_visibleparams)) {
                            $jsst_wpnonce = wp_create_nonce("is-field-required-".$jsst_field->visible_field);
                            $jsst_jsObject = wp_json_encode($jsst_visibleparams);
                            $jsst_jsVisibleFunction = " getDataForVisibleField('".$jsst_wpnonce."', this.value, '".esc_js($jsst_field->visible_field)."', ".$jsst_jsObject.");";
                        }
                    }
                    switch ($jsst_field->field) {
                        case 'termsandconditions1':
                        case 'termsandconditions2':
                        case 'termsandconditions3':
                            if (isset(jssupportticket::$jsst_data[0]->id)) {
                                break;
                            }
                            if (!empty($jsst_field->userfieldparams)) {
                                $jsst_obj_option = json_decode($jsst_field->userfieldparams,true);

                                $jsst_url = '#';
                                if( isset($jsst_obj_option['termsandconditions_linktype']) && $jsst_obj_option['termsandconditions_linktype'] == 1){
                                    $jsst_url = $jsst_obj_option['termsandconditions_link'];
                                }if( isset($jsst_obj_option['termsandconditions_linktype']) && $jsst_obj_option['termsandconditions_linktype'] == 2){
                                    $jsst_url  = get_permalink($jsst_obj_option['termsandconditions_page']);
                                }

                                $jsst_link_start = '<a href="' . esc_url($jsst_url) . '" class="termsandconditions_link_anchor" target="_blank" >';
                                $jsst_link_end = '</a>';

                                if(strstr($jsst_obj_option['termsandconditions_text'], '[link]') && jssupportticketphplib::JSST_strstr($jsst_obj_option['termsandconditions_text'], '[/link]')){
                                    $jsst_label_string = jssupportticketphplib::JSST_str_replace('[link]', $jsst_link_start, $jsst_obj_option['termsandconditions_text']);
                                    $jsst_label_string = jssupportticketphplib::JSST_str_replace('[/link]', $jsst_link_end, $jsst_label_string);
                                }elseif($jsst_obj_option['termsandconditions_linktype'] == 3){
                                    $jsst_label_string = $jsst_obj_option['termsandconditions_text'];
                                }else{
                                    $jsst_label_string = $jsst_link_start.$jsst_obj_option['termsandconditions_text'].$jsst_link_end;
                                }
                                $jsst_c_field_required = '';
                                if($jsst_field->required == 1){
                                    $jsst_c_field_required = 'required';
                                }
                                // ticket terms and conditonions are required.
                                if($jsst_field->fieldfor == 1){
                                    if (!isset($jsst_field->visibleparams)) {
                                        $jsst_c_field_required = 'required';
                                    } else {
                                        $jsst_c_field_required = '';
                                    }
                                } ?>
                                <div class="js-ticket-from-field-wrp js-ticket-from-field-wrp-full-width js-ticket-system-terms-and-condition-box ">
                                    <div class="js-ticket-from-field js-ticket-form-field-select" id="envatopurchasecode-wrap">
                                        <input type="checkbox" class="radiobutton js-ticket-append-radio-btn" value="1" id="<?php echo esc_attr($jsst_field->field); ?>" name="<?php echo esc_attr($jsst_field->field) ?>" data-validation="<?php echo esc_attr($jsst_c_field_required) ?>">
                                        <label for="<?php echo esc_attr($jsst_field->field) ?>" id="foruf_checkbox1"><?php echo wp_kses($jsst_label_string, JSST_ALLOWED_TAGS) ?></label>
                                    </div>
                                </div>   
                                <?php
                            }
                            break;
                        default:
                            if ($jsst_field->userfieldtype == 'termsandconditions') {
                                JSSTincluder::getObjectClass('customfields')->formCustomFields($jsst_field);
                            }
                            break;
                    }
                endforeach;
                // Human verification. The provider decides what, if anything, the
                // visitor sees. (Roadmap 4.0-SEC-01)
                $jsst_verification_markup = '';
                if ($jsst_verification !== null) {
                    $jsst_verification_markup = $jsst_verification->field('ticket');
                }
                if ($jsst_verification_markup != '') { ?>
                        <div class="js-ticket-from-field-wrp js-ticket-from-field-wrp-full-width<?php echo JSSTverification::hasVisibleField() ? '' : ' jsst-verification-quiet'; ?>">
                            <?php // The built-in check shows the visitor nothing, so a heading
                            // here would sit over an empty box. (Roadmap 4.0-SEC-01)
                            if (JSSTverification::hasVisibleField()) { ?>
                            <div class="js-ticket-from-field-title">
                                <?php echo esc_html(__('Security check', 'js-support-ticket')); ?>
                            </div>
                            <?php } ?>
                            <div class="js-ticket-from-field">
                                <?php echo wp_kses($jsst_verification_markup, JSST_ALLOWED_TAGS); ?>
                            </div>
                        </div>
                    <?php
                }
                ?>
                <div class="js-ticket-form-btn-wrp">
                    <?php echo wp_kses(JSSTformfield::submitbutton('save', esc_html(__('Submit Ticket', 'js-support-ticket')), array('class' => 'js-ticket-save-button')), JSST_ALLOWED_TAGS); ?>
                    <a href="<?php echo esc_url(jssupportticket::makeUrl(array('jstmod'=>'jssupportticket', 'jstlay'=>'controlpanel')));?>" class="js-ticket-cancel-button"><?php echo esc_html(__('Cancel','js-support-ticket'));?></a>
                </div>
            </form>
            <?php
            // reCAPTCHA v3 has to mint its token as the form is submitted.
            if ($jsst_verification !== null) {
                echo $jsst_verification->recaptchaV3Script('adminTicketform', 'jsst_ticket'); // phpcs:ignore WordPress.Security.EscapeOutput -- inline script built from wp_json_encode'd values
            }
            ?>
            <?php endif; ?>
        </div>
        <?php
    } else {// User is guest
        $jsst_redirect_url = jssupportticket::makeUrl(array('jstmod'=>'ticket', 'jstlay'=>'addticket'));
        $jsst_redirect_url = jssupportticketphplib::JSST_safe_encoding($jsst_redirect_url);
        JSSTlayout::getUserGuest($jsst_redirect_url);
    }
} else { // System is offline
    JSSTlayout::getSystemOffline();
}
?>

</div>
