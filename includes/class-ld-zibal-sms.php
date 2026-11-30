<?php
/** IPPANEL notifications for students and administrators. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class LD_Zibal_SMS {
    public static function normalize_phone( $phone, $country = '' ) {
        $phone = preg_replace( '/[^0-9+]/', '', (string)$phone );
        $country = preg_replace( '/\D+/', '', (string)$country );
        if ( 0 === strpos( $phone, '+98' ) ) { $phone = substr($phone,3); }
        elseif ( 0 === strpos($phone,'0098') ) { $phone = substr($phone,4); }
        elseif ( 0 === strpos($phone,'98') && 12 === strlen($phone) ) { $phone = substr($phone,2); }
        if ( preg_match('/^09\d{9}$/',$phone) ) { return '+98' . substr($phone,1); }
        if ( preg_match('/^9\d{9}$/',$phone) && ( '' === $country || '98' === $country ) ) { return '+98'.$phone; }
        return '';
    }
    public static function get_phone( $user_id ) {
        $user = get_user_by('id',$user_id);
        if ( ! $user ) { return ''; }
        $country = get_user_meta($user_id,'digits_countrycode',true);
        $values = array(
            get_user_meta($user_id,'digits_phone_no',true),
            get_user_meta($user_id,'digits_phone',true),
            get_user_meta($user_id,'billing_phone',true),
            get_user_meta($user_id,'mobile',true),
            get_user_meta($user_id,'phone',true),
            $user->user_login,
        );
        foreach ( $values as $value ) {
            $number = self::normalize_phone($value,$country);
            if ( $number ) { return (string) apply_filters('ld_zibal_sms_recipient',$number,$user_id); }
        }
        return '';
    }
    private static function interpolate( $template, $user_id, $course_id, $order_id ) {
        $user = get_user_by('id',$user_id);
        $order_code = $order_id ? (string) absint( $order_id ) : '';
        $course_title = wp_strip_all_tags( get_the_title( $course_id ) );
        $course_link = get_permalink( $course_id );
        // The selected course option (support choice), not payment source.
        $selected_option = '';
        if ( $order_id ) {
            $bundle_items = class_exists( 'LD_Zibal_Manual_Bundle' ) ? LD_Zibal_Manual_Bundle::get_items( $order_id ) : array();
            if ( $bundle_items ) {
                $labels = array();
                foreach ( $bundle_items as $bundle_item ) {
                    $label = LD_Zibal_Options::get_option_label( isset( $bundle_item['option'] ) ? $bundle_item['option'] : '' );
                    if ( $label && ! in_array( $label, $labels, true ) ) { $labels[] = $label; }
                }
                $selected_option = implode( '، ', $labels );
            } else {
                $option_slug = get_post_meta( $order_id, '_ld_zibal_option', true );
                $selected_option = LD_Zibal_Options::get_option_label( $option_slug );
            }
        }
        if ( ! $course_id && $order_id && class_exists( 'LD_Zibal_Manual_Bundle' ) ) {
            $items = LD_Zibal_Manual_Bundle::get_items( $order_id );
            if ( $items ) {
                $titles = array();
                foreach ( $items as $item ) {
                    $titles[] = wp_strip_all_tags( get_the_title( (int) $item['product_id'] ) );
                }
                $course_title = implode( '، ', $titles );
                $course_link = get_permalink( (int) $items[0]['product_id'] );
            }
        }
        return html_entity_decode( strtr( (string)$template, array(
            '{name}' => $user ? $user->display_name : '',
            '{course}' => $course_title,
            '{site}' => get_bloginfo('name'),
            '{course_url}' => $course_link,
            '{order_id}' => (string)$order_code,
            '{option}' => $selected_option,
        ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    }
    private static function config( $kind ) {
        $prefix = 'enrollment' === $kind ? 'sms_' : ( 'admin_enrollment' === $kind ? 'sms_admin_' : 'sms_manual_' );
        return array(
            'mode' => (string)LD_Zibal_Settings::get($prefix.'mode'),
            'message' => (string)LD_Zibal_Settings::get($prefix.'message'),
            'code' => (string)LD_Zibal_Settings::get($prefix.'pattern_code'),
            'params' => (string)LD_Zibal_Settings::get($prefix.'pattern_params'),
        );
    }
    private static function send( $kind, $recipient, $phone, $user_id, $course_id, $order_id ) {
        $config = self::config($kind);
        $api_key = trim((string) LD_Zibal_Settings::get('sms_api_key'));
        $sender = trim((string) LD_Zibal_Settings::get('sms_sender'));
        $base = array(
            'kind'=>$kind, 'recipient'=>$recipient, 'phone'=>$phone,
            'order_id'=>$order_id, 'user_id'=>$user_id, 'course_id'=>$course_id,
            'mode'=>$config['mode'], 'status'=>'skipped', 'provider_id'=>'',
            'http_code'=>0, 'content'=>'',
        );
        if ( ! $api_key || ! $sender || ! $phone ) {
            $base['content'] = 'Not configured or recipient mobile missing';
            LD_Zibal_SMS_Reports::log($base);
            return false;
        }
        $body = array( 'from_number'=>$sender, 'recipients'=>array($phone) );
        if ( 'pattern' === $config['mode'] ) {
            $params = json_decode($config['params'],true);
            if ( ! $config['code'] || ! is_array($params) || ! $params ) {
                $base['content']='Pattern or JSON parameters missing';
                LD_Zibal_SMS_Reports::log($base);
                return false;
            }
            foreach ( $params as $key=>$value ) {
                if ( ! is_string($key) || ! preg_match('/^[A-Za-z0-9_]+$/',$key) || ! is_scalar($value) ) {
                    $base['content']='Invalid pattern parameter';
                    LD_Zibal_SMS_Reports::log($base);
                    return false;
                }
                $params[$key] = self::interpolate((string)$value,$user_id,$course_id,$order_id);
            }
            $body['sending_type']='pattern';
            $body['code']=$config['code'];
            $body['params']=$params;
            $base['content']='Pattern: '.$config['code'].' '.wp_json_encode($params,JSON_UNESCAPED_UNICODE);
        } else {
            $msg = self::interpolate($config['message'],$user_id,$course_id,$order_id);
            if ( ! trim($msg) ) {
                $base['content']='Empty SMS template';
                LD_Zibal_SMS_Reports::log($base);
                return false;
            }
            $body['sending_type']='webservice';
            $body['message']=$msg;
            $body['params']=array('recipients'=>array($phone));
            $base['content']=$msg;
        }
        $response = wp_safe_remote_post('https://edge.ippanel.com/v1/api/send',array(
            'timeout'=>12, 'redirection'=>0,
            'headers'=>array('Authorization'=>$api_key,'Content-Type'=>'application/json'),
            'body'=>wp_json_encode($body,JSON_UNESCAPED_UNICODE),
        ));
        $ok = ! is_wp_error($response);
        $status_code = $ok ? (int)wp_remote_retrieve_response_code($response) : 0;
        $decoded = $ok ? json_decode(wp_remote_retrieve_body($response),true) : null;
        $ok = $ok && $status_code >= 200 && $status_code < 300
            && is_array($decoded) && ! empty($decoded['meta']['status']);
        $base['status']=$ok ? 'accepted' : 'failed';
        $base['http_code']=$status_code;
        if ( is_array($decoded) ) {
            $base['provider_id'] = isset($decoded['data']['message_outbox_ids'][0])
                ? (string)$decoded['data']['message_outbox_ids'][0]
                : (isset($decoded['data']['message_id']) ? (string)$decoded['data']['message_id'] : '');
        }
        LD_Zibal_SMS_Reports::log($base);
        if ( ! $ok ) {
            LD_Zibal_Logger::log('IPPANEL notification failed',array('kind'=>$kind,'http_code'=>$status_code,'order_id'=>$order_id));
        }
        return $ok;
    }
    public static function notify_new_enrollment( $user_id, $course_id, $product_type, $order_id = 0 ) {
        if ( LD_Zibal_Settings::get('sms_enabled') ) {
            $key = '_ld_zibal_sms_' . $product_type . '_' . absint($course_id);
            if ( ! get_user_meta($user_id,$key,true) && add_user_meta($user_id,$key,'sending',true) ) {
                if ( self::send('enrollment','student',self::get_phone($user_id),$user_id,$course_id,$order_id) ) {
                    update_user_meta($user_id,$key,'sent');
                } else {
                    delete_user_meta($user_id,$key,'sending');
                }
            }
        }
        if ( LD_Zibal_Settings::get('sms_admin_enabled') ) {
            $phones = preg_split('/[,;\r\n]+/',(string)LD_Zibal_Settings::get('sms_admin_phones'));
            foreach (array_unique(array_filter(array_map('trim',$phones))) as $raw) {
                $phone = self::normalize_phone($raw);
                if ( ! $phone ) { continue; }
                $key = '_ld_zibal_admin_sms_' . $product_type . '_' . absint($course_id) . '_' . md5($phone);
                if ( ! get_user_meta($user_id,$key,true) && add_user_meta($user_id,$key,'sending',true) ) {
                    if ( self::send('admin_enrollment','admin',$phone,$user_id,$course_id,$order_id) ) {
                        update_user_meta($user_id,$key,'sent');
                    } else {
                        delete_user_meta($user_id,$key,'sending');
                    }
                }
            }
        }
    }
    /** Explicit, optional notification on manual order creation; separate template. */
    public static function send_manual_order( $user_id, $course_id, $order_id ) {
        if ( ! LD_Zibal_Settings::get('sms_manual_enabled') ) { return false; }
        if ( get_post_meta($order_id,'_ld_zibal_manual_sms_sent',true) ) { return false; }
        $message_course_id = $course_id;
        if ( class_exists( 'LD_Zibal_Manual_Bundle' ) && count( LD_Zibal_Manual_Bundle::get_items( $order_id ) ) > 1 ) {
            $message_course_id = 0; // Use every course title in the manual order message.
        }
        $ok=self::send('manual_order','student',self::get_phone($user_id),$user_id,$message_course_id,$order_id);
        if ( $ok ) { update_post_meta($order_id,'_ld_zibal_manual_sms_sent',1); }
        return $ok;
    }
}

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]