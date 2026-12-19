<?php
defined('ABSPATH')||exit;
function ar_test_config(){
 $v=get_option('ar_test_config',[]);
 if(!is_array($v)||home_url()!=='https://aurelia.id.vn'||!is_ssl())return [];
 return $v;
}
function ar_test_customer(){
 $uid=get_current_user_id();
 return $uid>0&&$uid===Aurelia_Trial::ids()[3]&&Aurelia_Trial::config()['demo']&&!empty(ar_test_config()['token'])&&!get_option('ar_test_id');
}
function ar_test_order($id){
 if(!$id||(int)get_option('ar_test_id')!==(int)$id||!ar_test_config())return false;
 $o=wc_get_order($id);
 return $o&&$o->get_payment_method()==='aurelia_sepay_test'&&$o->get_customer_id()>0&&$o->get_customer_id()===Aurelia_Trial::ids()[3]&&$o->get_meta('_test_memo')!=='';
}
add_action('rest_api_init',function(){
 register_rest_route('aurelia/v1','/sepay-test',[
  'methods'=>'POST',
  'permission_callback'=>function($req){
   $secret=ar_test_config()['hook']??'';
   $ts=(string)$req->get_header('x-sepay-timestamp');
   $sig=(string)$req->get_header('x-sepay-signature');
   if(strlen($secret)<32||!preg_match('/^[0-9]{10}$/D',$ts)||abs(time()-(int)$ts)>300)return false;
   return hash_equals('sha256='.hash_hmac('sha256',$ts.'.'.$req->get_body(),$secret),$sig);
  },
  'callback'=>function($req){
   $id=(int)get_option('ar_test_id');
   if(!ar_test_order($id))return new WP_REST_Response(['success'=>false],409);
   $o=wc_get_order($id);
   if(($req['transferType']??'')!=='in'||trim((string)$req['content'])!==$o->get_meta('_test_memo')||(float)$req['transferAmount']!==(float)$o->get_total())return new WP_REST_Response(['success'=>false],400);
   try{LocalSepay::payment($o);}catch(Throwable $e){return new WP_REST_Response(['success'=>false],503);}
   $ok=(bool)wc_get_order($id)->get_transaction_id();
   return new WP_REST_Response(['success'=>$ok],$ok?200:503);
  }
 ]);
});
add_action('admin_menu',function(){
 add_submenu_page('woocommerce','SePay Sandbox','SePay Sandbox','manage_options','ar-test',function(){
  if(!current_user_can('manage_options')||!is_ssl())return;
  $id=absint(get_option('ar_test_id'));
  if(isset($_POST['ar_task'])){
   check_admin_referer('ar_test');
   if($_POST['ar_task']==='config'&&!$id){
    $cfg=[];
    foreach(['token','bank_account_id','account_number','hook'] as $k){
     $cfg[$k]=trim(wp_unslash($_POST[$k]??''));
     if(!preg_match('/^[a-zA-Z0-9._~+\/=-]{1,1024}$/D',$cfg[$k]))wp_die('Kiểm tra dữ liệu');
    }
    if(strlen($cfg['hook'])<32||$cfg['hook']===$cfg['token'])wp_die('Dùng khóa webhook riêng ít nhất 32 ký tự.');
    update_option('ar_test_config',$cfg,false);
   }
   if($_POST['ar_task']==='deliver'&&ar_test_order($id)){
    $o=wc_get_order($id);
    if($o->has_status('on-hold')&&$o->get_transaction_id()&&get_option('sepay_tx_'.md5($o->get_transaction_id()))==$id){
     $o->update_meta_data('aurelia_delivered_at',time());
     $o->update_status('completed','Mô phỏng nhận hàng UC17');
    }
   }
   if($_POST['ar_task']==='off')delete_option('ar_test_config');
  }
  echo '<div class="wrap"><h1>SePay Sandbox</h1><p>Chỉ cho tài khoản khách demo. Không chuyển tiền, không giao hàng thật.</p><form method="post" autocomplete="off">';
  wp_nonce_field('ar_test');
  if(!$id){
   foreach(['token','bank_account_id','account_number','hook'] as $key)echo '<p>'.esc_html($key).' <input type="password" autocomplete="new-password" name="'.esc_attr($key).'"></p>';
   echo '<button name="ar_task" value="config">Lưu cấu hình Test mode</button>';
  }
  if(ar_test_config()){
   echo '<p>Đã cấu hình</p>';
   if(ar_test_order($id))echo '<p>Đơn #'.$id.' '.esc_html(wc_get_order($id)->get_status()).'</p><button name="ar_task" value="deliver">Xác nhận nhận hàng thử</button>';
   echo '<button name="ar_task" value="off">Tắt và gỡ khóa thử</button>';
  }
  echo '</form></div>';
 });
});
add_filter('woocommerce_email_enabled_new_order','ar_test_email',10,2);
function ar_test_email($on,$o){
 if($o instanceof WC_Order_Refund)$o=wc_get_order($o->get_parent_id());
 return $o instanceof WC_Order&&$o->get_payment_method()==='aurelia_sepay_test'?false:$on;
}
foreach(['customer_processing_order','customer_on_hold_order','customer_completed_order','customer_refunded_order','customer_partially_refunded_order','customer_note'] as $mail)add_filter('woocommerce_email_enabled_'.$mail,'ar_test_email',10,2);

