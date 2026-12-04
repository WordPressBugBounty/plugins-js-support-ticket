<?php

if (!defined('ABSPATH'))
    die('Restricted Access');

class JSSTformfield {
    /*
     * Create the form text field
     */

    static function text($jsst_name, $jsst_value, $jsst_extraattr = array()) {
        $jsst_textfield = '<input type="text" name="' . esc_attr($jsst_name) . '" id="' . esc_attr($jsst_name) . '" value="' . esc_attr($jsst_value) . '" ';
        if (!empty($jsst_extraattr))
            foreach ($jsst_extraattr AS $jsst_key => $jsst_val)
                $jsst_textfield .= ' ' . esc_attr($jsst_key) . '="' . esc_attr($jsst_val) . '"';
        $jsst_textfield .= ' />';
        return $jsst_textfield;
    }
    /*
     * Create the form number field (pass min, max and step in $jsst_extraattr)
     */

    static function number($jsst_name, $jsst_value, $jsst_extraattr = array()) {
        $jsst_textfield = '<input type="number" name="' . esc_attr($jsst_name) . '" id="' . esc_attr($jsst_name) . '" value="' . esc_attr($jsst_value) . '" ';
        if (!empty($jsst_extraattr))
            foreach ($jsst_extraattr AS $jsst_key => $jsst_val)
                $jsst_textfield .= ' ' . esc_attr($jsst_key) . '="' . esc_attr($jsst_val) . '"';
        $jsst_textfield .= ' />';
        return $jsst_textfield;
    }
    /*
     * Create the form text field
     */

    static function email($jsst_name, $jsst_value, $jsst_extraattr = array()) {
        $jsst_textfield = '<input type="email" name="' . esc_attr($jsst_name) . '" id="' . esc_attr($jsst_name) . '" value="' . esc_attr($jsst_value) . '" ';
        if (!empty($jsst_extraattr))
            foreach ($jsst_extraattr AS $jsst_key => $jsst_val)
                $jsst_textfield .= ' ' . esc_attr($jsst_key) . '="' . esc_attr($jsst_val) . '"';
        $jsst_textfield .= ' />';
        return $jsst_textfield;
    }

    /*
     * Create the form password field
     */

    static function password($jsst_name, $jsst_value, $jsst_extraattr = array()) {
        $jsst_textfield = '<input type="password" name="' . esc_attr($jsst_name) . '" id="' . esc_attr($jsst_name) . '" value="' . esc_attr($jsst_value) . '" ';
        if (!empty($jsst_extraattr))
            foreach ($jsst_extraattr AS $jsst_key => $jsst_val)
                $jsst_textfield .= ' ' . esc_attr($jsst_key) . '="' . esc_attr($jsst_val) . '"';
        $jsst_textfield .= ' />';
        return $jsst_textfield;
    }

    /*
     * Create the form text area
     */

    static function textarea($jsst_name, $jsst_value, $jsst_extraattr = array()) {
        $jsst_textarea = '<textarea name="' . esc_attr($jsst_name) . '" id="' . esc_attr($jsst_name) . '" ';
        if (!empty($jsst_extraattr))
            foreach ($jsst_extraattr AS $jsst_key => $jsst_val)
                $jsst_textarea .= ' ' . esc_attr($jsst_key) . '="' . esc_attr($jsst_val) . '"';
        $jsst_textarea .= ' >' . esc_html($jsst_value) . '</textarea>';
        return $jsst_textarea;
    }

    /*
     * Create the form hidden field
     */

    static function hidden($jsst_name, $jsst_value, $jsst_extraattr = array()) {
        $jsst_textfield = '<input type="hidden" name="' . esc_attr($jsst_name) . '" id="' . esc_attr($jsst_name) . '" value="' . esc_attr($jsst_value) . '" ';
        if (!empty($jsst_extraattr))
            foreach ($jsst_extraattr AS $jsst_key => $jsst_val)
                $jsst_textfield .= ' ' . esc_attr($jsst_key) . '="' . esc_attr($jsst_val) . '"';
        $jsst_textfield .= ' />';
        return $jsst_textfield;
    }

    /*
     * Create the form submitbutton
     */

    static function submitbutton($jsst_name, $jsst_value, $jsst_extraattr = array()) {
        $jsst_textfield = '<input type="submit" name="' . esc_attr($jsst_name) . '" id="' . esc_attr($jsst_name) . '" value="' . esc_attr($jsst_value) . '" ';
        if (!empty($jsst_extraattr))
            foreach ($jsst_extraattr AS $jsst_key => $jsst_val)
                $jsst_textfield .= ' ' . esc_attr($jsst_key) . '="' . esc_attr($jsst_val) . '"';
        $jsst_textfield .= ' />';
        return $jsst_textfield;
    }

    /*
     * Create the form button
     */

    static function button($jsst_name, $jsst_value, $jsst_extraattr = array()) {
        $jsst_textfield = '<input type="button" name="' . esc_attr($jsst_name) . '" id="' . esc_attr($jsst_name) . '" value="' . esc_attr($jsst_value) . '" ';
        if (!empty($jsst_extraattr))
            foreach ($jsst_extraattr AS $jsst_key => $jsst_val)
                $jsst_textfield .= ' ' . esc_attr($jsst_key) . '="' . esc_attr($jsst_val) . '"';
        $jsst_textfield .= ' />';
        return $jsst_textfield;
    }

    /*
     * Create the form select field
     */

    static function select($jsst_name, $jsst_list, $jsst_defaultvalue, $jsst_title = '', $jsst_extraattr = array()) {
        $jsst_selectfield = '<select name="' . esc_attr($jsst_name) . '" id="' . esc_attr($jsst_name) . '" ';
        if (!empty($jsst_extraattr))
            foreach ($jsst_extraattr AS $jsst_key => $jsst_val) {
                $jsst_selectfield .= ' ' . esc_attr($jsst_key) . '="' . esc_attr($jsst_val) . '"';
            }
        $jsst_selectfield .= ' >';
        if ($jsst_title != '') {
            $jsst_selectfield .= '<option value="">' . esc_html(jssupportticket::JSST_getVarValue($jsst_title)) . '</option>';
        }
        /* "WC Product" answers with the order line, which differs on every
           order; each option also carries the product it is, so a form
           condition on a product can match. (6 Oct 2026) */
        $jsst_wcitems = ('wcproductid' === $jsst_name && function_exists('wc_get_order_item_meta'));
        if (!empty($jsst_list))
            foreach ($jsst_list AS $jsst_record) {
                $jsst_extra = '';
                if ($jsst_wcitems && is_numeric($jsst_record->id)) {
                    $jsst_pid = (int) wc_get_order_item_meta((int) $jsst_record->id, '_product_id', true);
                    if ($jsst_pid > 0) {
                        $jsst_extra = ' data-jsst-product="' . esc_attr($jsst_pid) . '"';
                    }
                }
                if ((is_array($jsst_defaultvalue) && in_array($jsst_record->id, $jsst_defaultvalue)) || $jsst_defaultvalue == $jsst_record->id)
                    $jsst_selectfield .= '<option selected="selected" value="' . esc_attr($jsst_record->id) . '"' . $jsst_extra . '>' . esc_html(jssupportticket::JSST_getVarValue($jsst_record->text)) . '</option>';
                else
                    $jsst_selectfield .= '<option value="' . esc_attr($jsst_record->id) . '"' . $jsst_extra . '>' . esc_html(jssupportticket::JSST_getVarValue($jsst_record->text)) . '</option>';
            }

        $jsst_selectfield .= '</select>';
        return $jsst_selectfield;
    }

    /*
     * Create the form radio button
     */

    static function radiobutton($jsst_name, $jsst_list, $jsst_defaultvalue, $jsst_extraattr = array()) {
        $jsst_radiobutton = '';
        $jsst_count = 1;
        foreach ($jsst_list AS $jsst_value => $jsst_label) {

            $jsst_radiobutton .= '<div class="jsst-formfield-radio-button-wrap" >';
            $jsst_radiobutton .= '<input type="radio" name="' . esc_attr($jsst_name) . '" id="' . esc_attr($jsst_name) . esc_attr($jsst_count) . '" value="' . esc_attr($jsst_value) . '"';
            if ($jsst_defaultvalue == $jsst_value)
                $jsst_radiobutton .= ' checked="checked"';
            if (!empty($jsst_extraattr))
                foreach ($jsst_extraattr AS $jsst_key => $jsst_val) {
                    $jsst_radiobutton .= ' ' . esc_attr($jsst_key) . '="' . esc_attr($jsst_val) . '"';
                }
            $jsst_radiobutton .= '/><label id="for' . esc_attr($jsst_name). esc_attr($jsst_count) . '" for="' . esc_attr($jsst_name) . esc_attr($jsst_count) . '">' . esc_html($jsst_label) . '</label>';
            $jsst_radiobutton .= '</div>';
            $jsst_count++;
        }
        return $jsst_radiobutton;
    }

    /*
     * Create the form checkbox
     */

    static function checkbox($jsst_name, $jsst_list, $jsst_defaultvalue, $jsst_extraattr = array()) {
        $jsst_checkbox = '';
        $jsst_count = 1;
        foreach ($jsst_list AS $jsst_value => $jsst_label) {
            $jsst_checkbox .= '<input type="checkbox" name="' . esc_attr($jsst_name) . '" id="' . esc_attr($jsst_name) . esc_attr($jsst_count) . '" value="' . esc_attr($jsst_value) . '"';
            if(is_array($jsst_defaultvalue)){
                if (in_array($jsst_value, $jsst_defaultvalue))
                    $jsst_checkbox .= ' checked="checked"';
            }else{
                if ($jsst_defaultvalue == $jsst_value)
                    $jsst_checkbox .= ' checked="checked"';
            }

            if (!empty($jsst_extraattr))
                foreach ($jsst_extraattr AS $jsst_key => $jsst_val) {
                    $jsst_checkbox .= ' ' . esc_attr($jsst_key) . '="' . esc_attr($jsst_val) . '"';
                }
            $jsst_checkbox .= '/><label id="for' . esc_attr($jsst_name) . '" for="' . esc_attr($jsst_name) . esc_attr($jsst_count) . '">' . esc_html($jsst_label) . '</label>';
            $jsst_count++;
        }
        return $jsst_checkbox;
    }

    static function setFormData($jsst_data) {
        JSSTincluder::getObjectClass('wphdnotification')->addSessionNotificationDataToTable($jsst_data,'submitform','submitform');
    }

    /**
     * A failed submission, to be shown again on its form.
     *
     * Square brackets come back as `&#091;`/`&#093;`: the values were typed by
     * a visitor who did not even need a valid form, and a form can be printed
     * where WordPress runs do_shortcode afterwards (a block, a page builder),
     * where "[shortcode]" in a field would run (reported by Patchstack against
     * 5.0.9). A browser shows and submits them as [ and ]. JSSTblocks also
     * encodes its own output; this covers every other place the form is shown.
     */
    static function getFormData() {
        $jsst_data = JSSTincluder::getObjectClass('wphdnotification')->getNotificationDatabySessionId('submitform',true);
        return self::bracketsAsReferences($jsst_data);
    }

    private static function bracketsAsReferences($jsst_value) {
        if (is_array($jsst_value)) {
            foreach ($jsst_value AS $jsst_key => $jsst_item) {
                $jsst_value[$jsst_key] = self::bracketsAsReferences($jsst_item);
            }
            return $jsst_value;
        }
        if (is_object($jsst_value)) {
            foreach (get_object_vars($jsst_value) AS $jsst_key => $jsst_item) {
                $jsst_value->$jsst_key = self::bracketsAsReferences($jsst_item);
            }
            return $jsst_value;
        }
        if (is_string($jsst_value)) {
            return str_replace(array('[', ']'), array('&#091;', '&#093;'), $jsst_value);
        }
        return $jsst_value;
    }
}

?>
