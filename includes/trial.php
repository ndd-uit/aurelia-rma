<?php
defined('ABSPATH') || exit;

final class Aurelia_Trial {
 const OPTION='aurelia_rma_config_v1';
 static function config(){
  $config=get_option(self::OPTION);
  if(is_array($config))return $config;
  // Discover the previous helper's isolated fixture once. Never auto-enable payments.
  $ids=[0,0,0,0,0,0];
  $log=get_option('aurelia_uc17_demo_log_v1',[]);
  if($log && did_action('woocommerce_init')){
   foreach((array)$log as $line){
    if(!preg_match('/^Đơn để khách tự demo #(\d+)$/u',$line,$m))continue;
    $o=wc_get_order((int)$m[1]);
    if(!self::fixture($o))continue;
    $products=get_posts(['post_type'=>'product','post_status'=>'draft','meta_key'=>'_uc17_demo','meta_value'=>'yes','fields'=>'ids','numberposts'=>-1]);
    $src=array_values($o->get_items())[0]->get_product_id();
    $targets=array_values(array_diff($products,[$src]));
    $ids=[$o->get_id(),$src,count($targets)===1?(int)$targets[0]:0,$o->get_customer_id(),0,0];
    // Demo staff IDs are configured by an administrator, never inferred from login names.
    break;
   }
  }
  $config=['ids'=>$ids,'gateway'=>'','demo'=>!!$log];
  if($ids[0] && $ids[2])add_option(self::OPTION,$config,'',false);
  return $config;
 }
 static function ids(){return self::config()['ids'];}
 static function fixture($o){
  return $o instanceof WC_Order && $o->get_created_via()==='uc17-demo' &&
   $o->get_meta('_aurelia_rma_fixture')==='yes' && !$o->get_transaction_id() &&
   $o->get_customer_id()>0 && count($o->get_items())===1;
 }
 static function role($user=null){
  $user??=wp_get_current_user();
  if(!$user || !$user->ID || $user->roles!==['subscriber'] || !self::config()['demo'])return '';
  foreach([4=>'cskh',5=>'kho'] as $i=>$name)if($user->ID===self::ids()[$i])return $name;
  return '';
 }
 static function demo($id){return $id && (int)$id===self::ids()[0];}
 static function allowed($r,$role){
  return in_array($role,['cskh','kho'],true) && self::role()===$role && (self::demo($r['order_id'])||ar_test_order($r['order_id'])) &&
   (int)$r['customer_id']===self::ids()[3] && ($role==='cskh'||$r['kind']==='exchange');
 }
 static function matches($o,$ids){
  if(!self::fixture($o)||$o->get_id()!==$ids[0]||$o->get_customer_id()!==$ids[3])return false;
  $item=array_values($o->get_items())[0];
  $p=$item->get_product();
  return $p && $p->get_id()===$ids[1] && $p->get_status()==='draft' && $p->get_meta('_uc17_demo')==='yes'
   && $p->get_catalog_visibility()==='hidden' && $item->get_quantity()>0;
 }
 static function target($order,$ids=null){
  $ids??=self::ids();
  if(!self::matches($order,$ids)||!$ids[2]||$ids[1]===$ids[2])return false;
  $item=array_values($order->get_items())[0];
  $p=wc_get_product($ids[2]);
  return $p && $p->is_type('simple') && $p->get_status()==='draft' && $p->get_catalog_visibility()==='hidden'
   && $p->get_meta('_uc17_demo')==='yes' && $p->managing_stock() && $p->get_stock_managed_by_id()===$ids[2]
   && abs((float)$p->get_price()-(float)$item->get_total()/$item->get_quantity())<0.00001 ? $p : false;
 }
 static function validate($order,$kind,$lines){
  $line=array_values($lines)[0]??[];
  if(!self::config()['demo']||!self::matches($order,self::ids())||count($lines)!==1||
     !isset($order->get_items()[(int)($line['item_id']??0)])||
     ($kind==='exchange'&&((int)($line['target_id']??0)!==self::ids()[2]||!self::target($order))))
   Aurelia_RMA::fail('Cần kiểm tra cấu hình đơn và sản phẩm mẫu.');
 }
 static function check($r){
  $o=wc_get_order($r['order_id']);
  if(self::demo($r['order_id']))self::validate($o,$r['kind'],$r['items']);
  elseif(!$o||$o->get_created_via()==='uc17-demo')Aurelia_RMA::fail('Đơn mẫu ngoài cấu hình.');
 }
 static function gateway($o){
  if(!$o || $o->get_meta('_aurelia_rma_fixture') || $o->get_created_via()==='uc17-demo'||self::demo($o->get_id())||
    !$o->get_transaction_id() || !$o->has_status('completed') || $o->get_payment_method()==='cod')return false;
  $id=self::config()['gateway'];
  if(!$id||$id!==$o->get_payment_method())return false;
  $gateway=WC()->payment_gateways()->payment_gateways()[$id]??null;
  return $gateway && $gateway->enabled==='yes' && $gateway->supports('refunds') && $gateway->can_refund_order($o);
 }
 static function settings(){
  if(!current_user_can('manage_options'))wp_die('Không có quyền.');
  $cfg=self::config();
  $gateways=[''=>'Tắt hoàn tiền tự động'];
  foreach(WC()->payment_gateways()->payment_gateways() as $id=>$g)
   if($id!=='cod'&&$g->enabled==='yes'&&$g->supports('refunds'))$gateways[$id]=$g->get_method_title().' ('.$id.')';
  $fields=['Đơn mẫu','Sản phẩm đã mua','Sản phẩm đổi','Khách hàng','CSKH mẫu','Thủ kho mẫu'];
  if(isset($_POST['save_rma'])){
   check_admin_referer('rma_config');
   $ids=[];foreach($fields as $i=>$label)$ids[]=absint($_POST['ids'][$i]??0);
   $demo=isset($_POST['demo']);
   $gw=sanitize_key($_POST['gateway']??'');
   $valid=isset($gateways[$gw])&&(!$gw||isset($_POST['live_confirm']));
   if($demo){
    $valid=$valid && $ids[0] && self::target(wc_get_order($ids[0]),$ids) && $ids[4]!==$ids[5] &&
     in_array('customer',get_userdata($ids[3])->roles??[],true);
    foreach([4,5] as $i)$valid=$valid && (get_userdata($ids[$i])->roles??[])===['subscriber'];
   }
   if($valid){
    $cfg=['ids'=>$demo?$ids:$cfg['ids'],'demo'=>$demo,'gateway'=>$gw];
    update_option(self::OPTION,$cfg,false);
    echo '<p>Đã lưu cấu hình.</p>';
   }else echo '<p>Chưa lưu. Kiểm tra đơn UC17, hai bản nháp ẩn, tài khoản và xác nhận cổng.</p>';
  }
  echo '<div class="wrap"><h1>Cấu hình đổi trả AURELIA</h1><form method="post">';
  wp_nonce_field('rma_config');
  echo '<h2>Phạm vi demo</h2><label><input type="checkbox" name="demo" '.checked($cfg['demo'],true,false).'> Bật hồ sơ mẫu · Không chuyển tiền, chỉ trừ kho bản nháp</label>';
  foreach($fields as $i=>$label)echo '<p><label>'.esc_html($label).' · ID <input type="number" min="0" name="ids['.$i.']" value="'.absint($cfg['ids'][$i]).'"></label></p>';
  echo '<p>Chỉ dùng tài khoản Thành viên đăng ký riêng cho nhân viên mẫu. Khi đổi đơn, các hồ sơ mẫu cũ sẽ bị khóa xử lý.</p>
  <h2>Đơn thật</h2><p>Gán vai trò AURELIA CSKH hoặc AURELIA Thủ kho trong Tài khoản. Không gán cho người dùng mẫu.</p>
  <p>COD ghi sổ sau khi chi thủ công. Online chỉ hoàn qua cổng đã thu tiền.</p><select name="gateway">';
  foreach($gateways as $id=>$label)echo '<option value="'.esc_attr($id).'" '.selected($id,$cfg['gateway'],false).'>'.esc_html($label).'</option>';
  echo '</select><p><label><input type="checkbox" name="live_confirm"> Cho phép CSKH gửi lệnh chi thật qua cổng đã chọn khi xác nhận từng yêu cầu</label></p>';
  submit_button('Lưu cấu hình','primary','save_rma');
  echo '</form></div>';
 }
}
add_action('admin_menu',static function(){
 add_options_page('Đổi trả AURELIA','Đổi trả AURELIA','manage_options','aurelia-rma-settings',[Aurelia_Trial::class,'settings']);
});
add_action('admin_init',static function(){
 if(!current_user_can('manage_options'))return;
 foreach(['cskh'=>['CSKH','aurelia_manage_returns'],'kho'=>['Thủ kho','aurelia_dispatch_exchange']] as $key=>[$name,$cap])
  if(!get_role('aurelia_rma_'.$key))add_role('aurelia_rma_'.$key,'AURELIA '.$name,['read'=>true,$cap=>true]);
});
