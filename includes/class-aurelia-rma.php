<?php
defined('ABSPATH') || exit;
class Aurelia_RMA_Error extends RuntimeException {}
final class Aurelia_RMA {
 const DAYS=7;
 static function conflict(){
  $active=(array)get_option('active_plugins',[]);
  if(is_multisite()) $active=array_merge($active,array_keys(get_site_option('active_sitewide_plugins',[])));
  foreach($active as $file){
   if(preg_match('~^(woo-refund-and-exchange-lite|woo-refund-and-exchange|rma-return-refund-exchange-for-woocommerce-pro)/~i',$file))return true;
  }
  return defined('WPS_RMA_VERSION') || class_exists('Woo_Refund_And_Exchange_Lite',false);
 }
 static function api_enabled(){
  $env=wp_get_environment_type();
  return $env==='local'||($env==='staging'&&is_ssl()&&defined('AURELIA_DEMO_API')&&AURELIA_DEMO_API===true);
 }
 static function can_simulate($order){
  if($order && Aurelia_Trial::demo($order->get_id()))return Aurelia_Trial::config()['demo']&&Aurelia_Trial::matches($order,Aurelia_Trial::ids());
  return $order && self::api_enabled() && $order->get_meta('_aurelia_rma_fixture')==='yes'
   && $order->get_payment_method()!== 'cod'
   && (wp_get_environment_type()==='local'||(defined('AURELIA_SIMULATE_REFUNDS')&&AURELIA_SIMULATE_REFUNDS===true));
 }
 static function manual_allowed($order,$op){
  if(!$order || in_array($op['state']??'',['unknown','processing','completed'],true))return false;
  if(Aurelia_Trial::demo($order->get_id()))return ($op['state']??'')==='failed';
  return $order->get_payment_method()==='cod'||($op['state']??'')==='failed';
 }
 static function private_dir(){
  $local=wp_get_environment_type()==='local';
  $dir=defined('AURELIA_RMA_PRIVATE_DIR')?AURELIA_RMA_PRIVATE_DIR:($local?dirname(untrailingslashit(ABSPATH)).'/aurelia-rma-private':'');
  if(!is_string($dir)||!$dir||!path_is_absolute($dir))return false;
  if($local&&!is_dir($dir))wp_mkdir_p($dir);
  $root=realpath($dir);
  if(!$root||!is_dir($root)||!is_readable($root))return false;
  foreach([ABSPATH,$_SERVER['DOCUMENT_ROOT']??''] as $web){
   if(!$web&&$local)continue;
   if(!$web||!realpath($web))return false;
   $public=strtolower(trailingslashit(wp_normalize_path(realpath($web))));
   $private=strtolower(trailingslashit(wp_normalize_path($root)));
   if(str_starts_with($private,$public)||str_starts_with($public,$private))return false;
  }
  return $root;
 }
 private static $locks=array();
 static function table($name){global $wpdb;return $wpdb->prefix.'aurelia_rma_'.$name;}
 static function install(){
  global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$collation=$wpdb->get_charset_collate();
  dbDelta('CREATE TABLE '.self::table('requests')." (
   id bigint unsigned NOT NULL AUTO_INCREMENT, order_id bigint unsigned NOT NULL, customer_id bigint unsigned NOT NULL,
   kind varchar(16) NOT NULL, status varchar(32) NOT NULL, submission_key varchar(64) NOT NULL,
   items longtext NOT NULL, reason text NOT NULL, note text NOT NULL, created_at bigint NOT NULL,
   delivered_at bigint NOT NULL, info_deadline bigint NOT NULL DEFAULT 0,
   PRIMARY KEY (id), UNIQUE KEY submission (customer_id,submission_key), KEY by_order (order_id), KEY status_deadline (status,info_deadline)
  ) $collation;");
  dbDelta('CREATE TABLE '.self::table('events')." (
   id bigint unsigned NOT NULL AUTO_INCREMENT, request_id bigint unsigned NOT NULL, actor_id bigint unsigned NOT NULL,
   event varchar(64) NOT NULL, detail text NOT NULL, created_at bigint NOT NULL,
   PRIMARY KEY (id), KEY request_events (request_id,id)
  ) $collation;");
  dbDelta('CREATE TABLE '.self::table('operations')." (
   id bigint unsigned NOT NULL AUTO_INCREMENT, request_id bigint unsigned NOT NULL, state varchar(32) NOT NULL,
   reference varchar(160) NOT NULL DEFAULT '', refund_id bigint unsigned NOT NULL DEFAULT 0,
   amount decimal(24,8) NOT NULL DEFAULT 0, updated_at bigint NOT NULL,
   PRIMARY KEY (id), UNIQUE KEY one_operation (request_id)
  ) $collation;");
  dbDelta('CREATE TABLE '.self::table('files')." (
   id bigint unsigned NOT NULL AUTO_INCREMENT, request_id bigint unsigned NOT NULL, path text NOT NULL,
   filename varchar(255) NOT NULL, mime varchar(64) NOT NULL, created_at bigint NOT NULL,
   PRIMARY KEY (id), KEY request_files (request_id)
  ) $collation;");
  $admin=get_role('administrator');if($admin){$admin->add_cap('aurelia_manage_returns');$admin->add_cap('aurelia_dispatch_exchange');}
 }
 static function fail($message){throw new Aurelia_RMA_Error($message);}
 static function lock($order_id){
  global $wpdb;$key='aurelia_rma_'.md5(DB_NAME.$wpdb->prefix.':'.$order_id);
  if(isset(self::$locks[$key]))return;
  if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$key))!==1)self::fail('Đơn đang được xử lý. Hãy thử lại.');
  self::$locks[$key]=true;
 }
 static function unlock($order_id){global $wpdb;$key='aurelia_rma_'.md5(DB_NAME.$wpdb->prefix.':'.$order_id);if(isset(self::$locks[$key])){$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$key));unset(self::$locks[$key]);}}
 static function release_all(){foreach(array_keys(self::$locks) as $key){global $wpdb;$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$key));}self::$locks=array();}
 static function row($id){global $wpdb;$r=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table('requests').' WHERE id=%d',$id),ARRAY_A);if(!$r)self::fail('Không tìm thấy yêu cầu.');$r['items']=json_decode($r['items'],true);return $r;}
 static function access($r){if(Aurelia_Trial::role())return Aurelia_Trial::allowed($r,Aurelia_Trial::role());return get_current_user_id()&&(get_current_user_id()===(int)$r['customer_id']||current_user_can('aurelia_manage_returns')||($r['kind']==='exchange'&&current_user_can('aurelia_dispatch_exchange')));}
 static function event($id,$event,$detail=''){
  global $wpdb;if(!$wpdb->insert(self::table('events'),array('request_id'=>$id,'actor_id'=>get_current_user_id(),'event'=>$event,'detail'=>sanitize_textarea_field($detail),'created_at'=>time())))self::fail('Không ghi được lịch sử.');
  do_action('aurelia_rma_event',(int)$id,$event);
 }
 static function update($id,$values){global $wpdb;if(false===$wpdb->update(self::table('requests'),$values,array('id'=>$id)))self::fail('Không cập nhật được hồ sơ.');}
 static function remaining($order,$item_id,$exclude=0){
  global $wpdb;$item=$order->get_item($item_id);if(!$item||!$item->is_type('line_item')||(int)$item->get_order_id()!==(int)$order->get_id())return 0;
  $used=abs((float)$order->get_qty_refunded_for_item($item_id));
  $rows=$wpdb->get_results($wpdb->prepare('SELECT id,kind,status,items FROM '.self::table('requests')." WHERE order_id=%d AND id<>%d AND status NOT IN ('rejected','expired','unfulfilled')",$order->get_id(),$exclude),ARRAY_A);
  if($wpdb->last_error)return 0;
  foreach($rows as $r){if($r['kind']==='refund'&&$r['status']==='completed'&&(int)(self::operation($r['id'])['refund_id']??0)>0)continue;foreach(json_decode($r['items'],true) as $line)if((int)$line['item_id']===$item_id)$used+=(float)$line['qty'];}
  return max(0,(float)$item->get_quantity()-$used);
 }
 static function submit($order_id,$kind,$lines,$reason,$key){
  global $wpdb;if(!get_current_user_id())self::fail('Cần đăng nhập.');
  if((get_current_user_id()===Aurelia_Trial::ids()[3]&&!Aurelia_Trial::demo($order_id)&&!ar_test_order($order_id))||Aurelia_Trial::role())self::fail('Tài khoản demo chỉ được thao tác theo vai trò trên đơn mẫu.');
  if(!in_array($kind,array('refund','exchange'),true)||!trim($reason)||!preg_match('/^[A-Za-z0-9_-]{16,64}$/D',$key))self::fail('Thông tin yêu cầu không hợp lệ.');
  self::lock($order_id);
  try{
   $existing=$wpdb->get_row($wpdb->prepare('SELECT id,order_id FROM '.self::table('requests').' WHERE customer_id=%d AND submission_key=%s',get_current_user_id(),$key),ARRAY_A);
   if($existing){if((int)$existing['order_id']!==$order_id)self::fail('Khóa gửi yêu cầu đã được sử dụng.');return (int)$existing['id'];}
   $order=wc_get_order($order_id);
   if(!$order||$order->get_customer_id()!==get_current_user_id()||!$order->has_status('completed'))self::fail('Đơn không thuộc bạn hoặc chưa hoàn thành.');
   $delivered=(int)$order->get_meta('aurelia_delivered_at',true);
   if(!$delivered||$delivered>time()||time()>$delivered+self::DAYS*DAY_IN_SECONDS)self::fail('Thiếu ngày nhận hàng hợp lệ hoặc đã quá 7 ngày từ lúc nhận hàng.');
   $demo=Aurelia_Trial::demo($order_id);
   if(!$demo&&$order->get_created_via()==='uc17-demo')self::fail('Đơn mẫu chưa được cấu hình.');
   if($demo)Aurelia_Trial::validate($order,$kind,$lines);
   $normalized=array();foreach((array)$lines as $line){
    $item_id=absint($line['item_id']??0);$qty=filter_var($line['qty']??null,FILTER_VALIDATE_INT,array('options'=>array('min_range'=>1)));
    if(!$qty||isset($normalized[$item_id])||$qty>self::remaining($order,$item_id))self::fail('Số lượng vượt mức còn lại hoặc dòng hàng bị trùng.');
    $item=$order->get_item($item_id);$target=$kind==='refund'?0:absint($line['target_id']??0);
    if($kind==='exchange'){
     $p=wc_get_product($target);$source=$item->get_product();
     if(!$p||(!$demo&&(!$p->is_purchasable()||!$p->is_visible()))||$p->is_type('variable')||!$source||abs((float)$p->get_price()-(float)$item->get_total()/$item->get_quantity())>0.00001)self::fail('Chỉ hỗ trợ đổi ngang giá trị hàng đã trả, chọn sản phẩm/variation cụ thể.');
    }
    $normalized[$item_id]=array('item_id'=>$item_id,'qty'=>$qty,'target_id'=>$target);
   }
   if(!$normalized)self::fail('Hãy chọn ít nhất một dòng hàng.');
   if(!$wpdb->insert(self::table('requests'),array('order_id'=>$order_id,'customer_id'=>get_current_user_id(),'kind'=>$kind,'status'=>'pending','submission_key'=>$key,'items'=>wp_json_encode(array_values($normalized)),'reason'=>sanitize_textarea_field($reason),'note'=>'','created_at'=>time(),'delivered_at'=>$delivered)))self::fail('Không lưu được yêu cầu.');
   $id=(int)$wpdb->insert_id;self::event($id,'submitted','Đã nhận yêu cầu; thông báo trong tài khoản.');return $id;
  }finally{self::unlock($order_id);}
 }
 static function act($id,$action,$note=''){
  $r=self::row($id);$staff=Aurelia_Trial::allowed($r,'cskh')||current_user_can('aurelia_manage_returns');
  if($action==='supplement'){if(get_current_user_id()!==(int)$r['customer_id'])self::fail('Không có quyền bổ sung.');}
  elseif(!$staff)self::fail('Không có quyền xử lý.');
  self::lock((int)$r['order_id']);
  try{
   $r=self::row($id);
   if($action==='supplement'){
    if($r['status']!=='need_info'||time()>=(int)$r['info_deadline']||!trim($note))self::fail('Không trong thời gian bổ sung hoặc thiếu thông tin.');
    self::update($id,array('status'=>'pending','info_deadline'=>0));self::event($id,'supplemented',$note);return;
   }
   if($r['status']!=='pending')self::fail('Chỉ xét duyệt khi hồ sơ đang chờ duyệt.');
   if(!in_array($action,array('approve','reject','need_info'),true))self::fail('Thao tác không hợp lệ.');
   if($action!=='approve'&&!trim($note))self::fail('Cần nhập lý do/nội dung bổ sung.');
   if($action==='approve')Aurelia_Trial::check($r);
   $status=array('approve'=>'approved','reject'=>'rejected','need_info'=>'need_info')[$action];
   $deadline=0;
   if($action==='need_info'){
    $deadline=time()+self::DAYS*DAY_IN_SECONDS;
    if(!function_exists('as_schedule_single_action')||!as_schedule_single_action($deadline,'aurelia_rma_expire',array($id),'aurelia-rma'))
     self::fail('Không đặt được lịch hết hạn. Hồ sơ vẫn chờ duyệt.');
   }
   self::update($id,array('status'=>$status,'note'=>sanitize_textarea_field($note),'info_deadline'=>$deadline));
   self::event($id,$status,$note);
   if($status==='approved'&&$r['kind']==='exchange')self::initial_stock($r);
  }finally{self::unlock((int)$r['order_id']);}
 }
 static function expire($id){
  $r=self::row($id);self::lock((int)$r['order_id']);try{$r=self::row($id);if($r['status']==='need_info'&&time()>=(int)$r['info_deadline']){self::update($id,array('status'=>'expired'));self::event($id,'expired','Quá 7 ngày bổ sung.');}}finally{self::unlock((int)$r['order_id']);}
 }
 static function demo_total($order){
  global $wpdb;
  $sum=$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(o.amount),0) FROM ".self::table('operations')." o JOIN ".self::table('requests')." r ON r.id=o.request_id WHERE r.order_id=%d AND o.state='completed' AND o.refund_id=0",$order->get_id()));
  if(!is_numeric($sum))self::fail('Không xác định được số tiền đã hoàn.');
  return (float)$sum+(float)$order->get_total_refunded();
 }
 static function allocation($r,$order){
  $lines=array();$amount=0;$dp=wc_get_price_decimals();
  foreach($r['items'] as $line){
   $id=(int)$line['item_id'];$item=$order->get_item($id);$q=(int)$line['qty'];
   if(!$item||$q>self::remaining($order,$id,(int)$r['id']))self::fail('Số lượng đã thay đổi, cần kiểm tra lại.');
   $den=(float)$item->get_quantity();$remaining_qty=$den-abs((float)$order->get_qty_refunded_for_item($id));
   $net_left=(float)$item->get_total()-abs((float)$order->get_total_refunded_for_item($id));
   $net=round(abs($q-$remaining_qty)<0.000001?$net_left:min($net_left,(float)$item->get_total()*$q/$den),$dp);
   $taxes=array();foreach(($item->get_taxes()['total']??array()) as $rate=>$total){$left=(float)$total-abs((float)$order->get_tax_refunded_for_item($id,$rate));$taxes[$rate]=round(abs($q-$remaining_qty)<0.000001?$left:min($left,(float)$total*$q/$den),$dp);}
   if($net<0||array_sum($taxes)<0)self::fail('Số tiền hoàn không hợp lệ.');
   $lines[$id]=array('qty'=>$q,'refund_total'=>$net,'refund_tax'=>$taxes);$amount+=$net+array_sum($taxes);
  }
  $amount=round($amount,$dp);
  if(Aurelia_Trial::demo($order->get_id()) && $amount+self::demo_total($order)>(float)$order->get_total()+0.00001)self::fail('Vượt tổng đã thanh toán.');
  if($amount<=0||$amount>(float)$order->get_remaining_refund_amount()+0.000001)self::fail('Tiền hoàn vượt mức còn lại hoặc bằng 0.');
  return array('amount'=>$amount,'lines'=>$lines);
 }
 static function operation($id){global $wpdb;return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table('operations').' WHERE request_id=%d',$id),ARRAY_A);}
 static function op_update($id,$values){global $wpdb;$values['updated_at']=time();if(false===$wpdb->update(self::table('operations'),$values,array('request_id'=>$id)))self::fail('Không ghi được đối soát.');}
 static function refund($id,$mode,$reference=''){
  global $wpdb;if((!Aurelia_Trial::allowed(self::row($id),'cskh')&&!current_user_can('aurelia_manage_returns')))self::fail('Không có quyền hoàn tiền.');
  $r=self::row($id);self::lock((int)$r['order_id']);
  try{
   $r=self::row($id);Aurelia_Trial::check($r);$order=wc_get_order($r['order_id']);$op=self::operation($id);
   $demo=Aurelia_Trial::demo($r['order_id']);
   if($op&&$op['state']==='completed'){if($r['status']!=='completed')self::update($id,['status'=>'completed']);return (int)$op['refund_id'];}
   if($r['kind']!=='refund'||!in_array($r['status'],array('approved','processing'),true))self::fail('Chưa duyệt yêu cầu hoàn tiền.');
   if(!$order)self::fail('Không tìm thấy đơn.');
   // Recover the ledger after a crash between WC save and updating our operation row.
   foreach($order->get_refunds() as $saved)if((int)$saved->get_meta('_aurelia_rma_id')===$id){self::complete($id,$saved->get_id());return $saved->get_id();}
   if($order->get_payment_method()==='aurelia_sepay_test'){
    if(!ar_test_order($order->get_id()))self::fail('Sai đơn thử.');
    if($mode==='test_manual'&&class_exists('LocalSepay')&&($op['state']??'')==='failed'&&trim(sanitize_text_field($reference))){
     self::event($id,'sandbox_manual','TEST '.sanitize_text_field($reference));
     return self::record_refund($r,self::allocation($r,$order));
    }
    if($mode!=='sepay_test'||!class_exists('LocalSepay'))self::fail('Đơn chỉ dùng SePay Sandbox.');
    return LocalSepay::refund($r,$order,$op);
   }
   if($op&&$op['state']==='unknown')self::fail('Chờ đối soát: không được chi thêm tiền.');
   if($op&&$op['state']==='processing')self::fail('Đang xử lý, cần kiểm tra kết quả trước khi thử lại.');
   if($mode==='demo_cod'){
    if(!$demo||$op||!trim(sanitize_text_field($reference)))self::fail('Cần mã chi mô phỏng cho COD.');
   }elseif($mode==='gateway'){
    if((defined('REST_REQUEST')&&REST_REQUEST)||$demo || !Aurelia_Trial::gateway($order) || $op || $reference!=='RMA-'.$id)self::fail('Cổng chưa bật, chưa xác nhận hoặc đã xử lý.');
   }elseif($mode==='manual'){
    $reference=sanitize_text_field($reference);
    if(!self::manual_allowed($order,$op)||!trim($reference))self::fail('Cần mã chi và đơn COD hoặc kết quả xác nhận chưa chi.');
   }elseif(!self::can_simulate($order)||!in_array($mode,['demo_success','demo_failure','demo_timeout'],true)){
    self::fail('Không có cổng hoàn tiền phù hợp cho đơn này.');
   }
   $allocation=self::allocation($r,$order);
   if(!$op){if(!$wpdb->insert(self::table('operations'),array('request_id'=>$id,'state'=>'pending','amount'=>$allocation['amount'],'updated_at'=>time())))self::fail('Không lưu được giao dịch.');$op=self::operation($id);}
   if(!$op)self::fail('Không tạo được mã hoàn tiền.');
   if(abs((float)$op['amount']-$allocation['amount'])>0.00001)self::fail('Số tiền đã thay đổi. Cần đối soát.');
   if($mode==='gateway'){
    if(!wp_verify_nonce($_POST['approval']??'','rma_pay_'.$id.'_'.$allocation['amount'].'_'.$order->get_payment_method().'_'.$order->get_transaction_id()))self::fail('Cần xác nhận lại số tiền.');
    $key='RMA-'.$id;
    self::op_update($id,['state'=>'processing','reference'=>$key]);
    self::update($id,['status'=>'processing']);
    self::event($id,'gateway_sent',$key);
    // Do not retry ambiguous processor errors. Only an explicit reconciliation can release them.
    try{$ok=wc_refund_payment($order,$allocation['amount'],$key);}catch(Throwable $e){$ok=false;}
    if($ok!==true){
     self::op_update($id,['state'=>'unknown']);
     self::event($id,'unknown','Cần đối soát '.$key.'. Chặn chi thêm.');
     return 0;
    }
    self::event($id,'gateway_confirmed',$key);
   }elseif(in_array($mode,['demo_cod','manual'],true)){
    if(!trim($reference))self::fail('Cần mã tham chiếu xác nhận đã chi thủ công.');
    // A failed-confirmed operation can be paid manually; an unknown one was blocked above.
    self::op_update($id,array('state'=>'processing','reference'=>(Aurelia_Trial::demo($r['order_id'])?'DEMO-':'').sanitize_text_field($reference)));
   }else{
    if(!in_array($mode,array('demo_success','demo_failure','demo_timeout'),true))self::fail('Adapter không hợp lệ.');
    if(!in_array($op['state'],array('pending'),true))self::fail('Không gửi lại lệnh cổng đã có kết quả.');
    self::op_update($id,array('state'=>'processing','reference'=>'DEMO-RMA-'.$id));
    self::update($id,array('status'=>'processing'));
    self::event($id,'demo_gateway_sent','Mô phỏng; không có chuyển tiền thật.');
    if($mode!=='demo_success'){$state=$mode==='demo_timeout'?'unknown':'failed';self::op_update($id,array('state'=>$state));self::event($id,$state,$state==='unknown'?'Chờ đối soát, cấm hoàn thủ công.':'Cổng xác nhận thất bại; cho phép xử lý thủ công.');return 0;}
   }
   self::update($id,array('status'=>'processing'));
   return self::record_refund($r,$allocation);
  }finally{self::unlock((int)$r['order_id']);}
 }
 static function record_refund($r,$allocation){
  $id=(int)$r['id'];
  $order=wc_get_order($r['order_id']);
  $op=self::operation($id);
  if(!$order||!$op||abs((float)$op['amount']-$allocation['amount'])>0.00001)self::fail('Cần kiểm tra số tiền trước khi ghi sổ.');
  if(Aurelia_Trial::demo($r['order_id'])){
   Aurelia_Trial::check($r);
   self::op_update($id,['state'=>'completed','refund_id'=>0]);
   self::update($id,['status'=>'completed']);
   $total=self::demo_total($order);
   self::event($id,'completed','Mô phỏng hoàn '.($total+0.00001>=(float)$order->get_total()?'toàn phần':'một phần').' · Lũy kế '.$total.' '.$order->get_currency().'. Không chuyển tiền.');
   return 0;
  }
  if($order->get_created_via()==='uc17-demo')self::fail('Không ghi sổ thật cho đơn mẫu.');
  $refund=wc_create_refund(array('order_id'=>$r['order_id'],'amount'=>$allocation['amount'],'line_items'=>$allocation['lines'],'reason'=>'AURELIA RMA #'.$id,'refund_payment'=>false,'restock_items'=>false,'_aurelia_rma_id'=>$id));
  if(is_wp_error($refund)){self::op_update($id,array('state'=>'unknown'));self::event($id,'ledger_error','Khoản chi cần đối soát; không tự gọi cổng lại.');self::fail('Không ghi được sổ hoàn tiền. Chờ đối soát.');}
  self::complete($id,$refund->get_id());return $refund->get_id();
 }
 static function complete($id,$refund_id){self::op_update($id,array('state'=>'completed','refund_id'=>$refund_id));self::update($id,array('status'=>'completed'));self::event($id,'completed','Woo refund #'.$refund_id.'; không tự nhập lại kho hàng trả.');}
 static function reconcile($id,$result,$reference){
  if(wc_get_order(self::row($id)['order_id'])->get_payment_method()==='aurelia_sepay_test')self::fail('Cần đối soát qua API thử nghiệm.');
  if((!Aurelia_Trial::allowed(self::row($id),'cskh')&&!current_user_can('aurelia_manage_returns'))||!trim($reference)||!in_array($result,array('success','failed','unknown'),true))self::fail('Không đủ quyền hoặc thiếu kết quả/mã đối soát.');
  $r=self::row($id);self::lock((int)$r['order_id']);try{
   $r=self::row($id);Aurelia_Trial::check($r);$op=self::operation($id);if(!$op)self::fail('Chưa có giao dịch cần đối soát.');
   if($op['state']==='completed'){if($r['status']!=='completed')self::update($id,['status'=>'completed']);return (int)$op['refund_id'];}
   $order=wc_get_order($r['order_id']);foreach($order->get_refunds() as $saved)if((int)$saved->get_meta('_aurelia_rma_id')===$id){self::complete($id,$saved->get_id());return $saved->get_id();}
   if(!in_array($op['state'],array('unknown','processing'),true))self::fail('Chỉ đối soát giao dịch chưa rõ kết quả.');
   self::event($id,'reconciled',$result.'; '.sanitize_text_field($reference));
   if($result==='unknown')return 0;
   if($result==='failed'){
    global $wpdb;
    $paid=$wpdb->get_var($wpdb->prepare("SELECT id FROM ".self::table('events')." WHERE request_id=%d AND event='gateway_confirmed' LIMIT 1",$id));
    if($paid||$wpdb->last_error)self::fail('Cổng đã xác nhận chi hoặc chưa kiểm tra được. Cấm chi lại.');self::op_update($id,array('state'=>'failed','reference'=>(Aurelia_Trial::demo($r['order_id'])?'DEMO-':'').sanitize_text_field($reference)));return 0;}
   self::op_update($id,array('state'=>'processing','reference'=>(Aurelia_Trial::demo($r['order_id'])?'DEMO-':'').sanitize_text_field($reference)));
   return self::record_refund($r,self::allocation($r,$order));
  }finally{self::unlock((int)$r['order_id']);}
 }
 static function guard_refund($refund,$args){
  global $wpdb;$order_id=(int)$args['order_id'];self::lock($order_id);
  if(empty($args['_aurelia_rma_id'])&&wc_get_order($order_id)->get_payment_method()==='aurelia_sepay_test')self::fail('Đơn thử chỉ hoàn qua RMA.');
  $rma=(int)($args['_aurelia_rma_id']??0);if(Aurelia_Trial::demo($order_id))self::fail('Đơn mô phỏng không ghi sổ WooCommerce.');
  if(!$rma){$active=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.self::table('requests')." WHERE order_id=%d AND status IN ('pending','need_info','approved','processing','ready_to_ship') LIMIT 1",$order_id));if($active)self::fail('Đơn có RMA đang xử lý. Hoàn qua hồ sơ RMA để tránh trùng.');}
  else{$r=self::row($rma);if((int)$r['order_id']!==$order_id)self::fail('Sai đơn liên kết RMA.');$refund->update_meta_data('_aurelia_rma_id',$rma);}
 }
 static function initial_stock($r){
  $qtys=[];
  foreach($r['items'] as $line){
   $p=wc_get_product($line['target_id']);
   if(!$p)return;
   $pid=$p->get_stock_managed_by_id();
   $qtys[$pid]=($qtys[$pid]??0)+$line['qty'];
  }
  foreach($qtys as $pid=>$qty){
   $p=wc_get_product($pid);
   if(!$p||!$p->managing_stock()||!is_numeric($p->get_stock_quantity()))continue;
   if($p->get_stock_quantity()-wc_get_held_stock_quantity($p)<$qty){
    self::update($r['id'],['status'=>'unfulfilled']);
    self::event($r['id'],'exchange_unfulfilled','Không đủ tồn khi duyệt, chưa xuất hàng.');
    return;
   }
  }
 }
 static function dispatch($id){
  global $wpdb;if(!current_user_can('aurelia_dispatch_exchange')&&!Aurelia_Trial::allowed(self::row($id),'kho'))self::fail('Không có quyền xuất kho.');
  $r=self::row($id);self::lock((int)$r['order_id']);$products=array();
  try{
   $r=self::row($id);Aurelia_Trial::check($r);if($r['kind']!=='exchange')self::fail('Không phải yêu cầu đổi hàng.');if(in_array($r['status'],array('ready_to_ship','completed'),true))return;
   if($r['status']==='unfulfilled')return;
   if($r['status']!=='approved')self::fail('Chưa duyệt đổi hàng.');
   $qtys=array();foreach($r['items'] as $line){$p=wc_get_product($line['target_id']);if(!$p||(!Aurelia_Trial::demo($r['order_id'])&&!$p->is_purchasable())||(Aurelia_Trial::demo($r['order_id'])&&$p->get_stock_managed_by_id()!==Aurelia_Trial::ids()[2]))self::fail('Sản phẩm thay thế không còn khả dụng; cần kiểm tra lại.');$stock_id=$p->get_stock_managed_by_id();$qtys[$stock_id]=($qtys[$stock_id]??0)+$line['qty'];}ksort($qtys);
   if(false===$wpdb->query('START TRANSACTION'))self::fail('Không mở được giao dịch xuất kho.');
   foreach($qtys as $pid=>$qty){$p=wc_get_product($pid);$products[]=$pid;
    // Lock and read the current stock, rather than a cached product/snapshot.
    // Sorted product IDs keep multi-product requests in a consistent lock order.
    $stock=$wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_stock' FOR UPDATE",$pid));
    if($wpdb->last_error||!$p||!$p->managing_stock()||!is_numeric($stock))self::fail('Không xác định được tồn kho. Giữ hồ sơ chờ kiểm tra.');
    $held=wc_get_held_stock_quantity($p);
    if($wpdb->last_error||!is_numeric($held))self::fail('Không đọc được lượng hàng đang giữ.');
    if((float)$stock-$held<$qty)throw new RuntimeException('stock_unavailable');
    $left=wc_update_product_stock($p,(float)$stock-$qty,'set');if(!is_numeric($left)||(float)$left!==(float)$stock-$qty)self::fail('Không cập nhật được tồn kho.');
   }
   self::update($id,array('status'=>'ready_to_ship'));self::event($id,'ready_to_ship','Đã xác nhận và trừ tồn một lần; chờ đóng gói, xuất hàng đổi.');if(false===$wpdb->query('COMMIT'))self::fail('Cần kiểm tra kết quả xuất kho trước khi thử lại.');
  }catch(Throwable $e){$wpdb->query('ROLLBACK');foreach($products as $pid)wc_delete_product_transients($pid);if($e->getMessage()==='stock_unavailable'){self::update($id,array('status'=>'unfulfilled'));self::event($id,'exchange_unfulfilled','Không đủ tồn kho: chưa xuất hàng.');return;}throw $e;
  }finally{self::unlock((int)$r['order_id']);}
 }
 static function pack($id){
  if(!current_user_can('aurelia_dispatch_exchange')&&!Aurelia_Trial::allowed(self::row($id),'kho'))self::fail('Không có quyền xuất kho.');
  $r=self::row($id);self::lock((int)$r['order_id']);try{
   $r=self::row($id);Aurelia_Trial::check($r);if($r['kind']!=='exchange')self::fail('Không phải yêu cầu đổi hàng.');if($r['status']==='completed')return;
   if($r['status']!=='ready_to_ship')self::fail('Chưa xác nhận và trừ tồn thành công.');
   self::update($id,array('status'=>'completed'));self::event($id,'exchange_dispatched','Thủ kho xác nhận đã đóng gói, xuất hàng đổi; không trừ tồn thêm.');
  }finally{self::unlock((int)$r['order_id']);}
 }
 static function upload($id,$file){
  return Aurelia_Evidence::change($id,'add',0,$file);
 }
}
register_shutdown_function(array('Aurelia_RMA','release_all'));
