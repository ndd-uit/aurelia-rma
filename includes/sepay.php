<?php
defined('ABSPATH') || exit;


final class LocalSepay {
 const ID='aurelia_sepay_test';
 static function refund($r,$o,$op){
  global $wpdb;
  $id=(int)$r['id'];
  $tx=$o->get_transaction_id();
  if(!ar_test_order($o->get_id())||!$tx||get_option('sepay_tx_'.md5($tx))!=$o->get_id()||$o->get_currency()!=='VND')throw new Exception('Sai giao dịch thử');
  $allocation=Aurelia_RMA::allocation($r,$o);
  $amount=(int)$allocation['amount'];
  if($amount<=0||$amount!=(float)$allocation['amount']||$amount>$o->get_remaining_refund_amount())throw new Exception('Sai số tiền hoàn');
  if(!$op){
   $key=wp_generate_uuid4();
   if(!$wpdb->insert(Aurelia_RMA::table('operations'),['request_id'=>$id,'state'=>'processing','amount'=>$amount,'updated_at'=>time(),'reference'=>$key]))throw new Exception('Không lưu được giao dịch thử');
   Aurelia_RMA::update($id,['status'=>'processing']);
   Aurelia_RMA::event($id,'sandbox_sent','Đã tạo lệnh SePay Test mode');
  }else{
   if($op['amount']!=$amount||$op['state']==='failed')throw new Exception('Kiểm tra lại giao dịch');
   $key=$op['reference'];
  }
  $slot='sepay_rf_'.$key;
  $rf=get_option($slot);
  try{
   if(!$rf){
    // A retry uses the same persisted key, original payment and amount.
    $data=self::api('transactions/'.rawurlencode($tx).'/refund',$amount,$key);
    if(empty($data['refund_id']))throw new Exception('Thiếu mã hoàn');
    $rf=$data['refund_id'];
    add_option($slot,$rf,'',false);
   }
   $data=self::api('bank-accounts/'.rawurlencode($o->get_meta('_sepay_test_bank')?:self::config()['bank_account_id']).'/refunds/'.rawurlencode($rf));
   if(($data['refund_id']??'')!==$rf||($data['transaction_id']??'')!==$tx||($data['amount']??0)!=$amount||($data['currency']??'')!=='VND')throw new Exception('Sai dữ liệu đối soát '.join(',',array_keys($data)));
   $state=$data['status']??'';
   if($state==='succeeded')return Aurelia_RMA::record_refund($r,$allocation);
   if(!in_array($state,['pending','failed','rejected'],true))throw new Exception('Chưa xác định kết quả');
   Aurelia_RMA::op_update($id,['state'=>$state==='pending'?'processing':'failed']);
   if(!$op||$state!=='pending')Aurelia_RMA::event($id,'sandbox_status',$state);
   return 0;
  }catch(Throwable $e){
   if(!$rf&&preg_match('/^Sandbox HTTP 422 curl 0 (unsupported_bank|not_available|refund_declined) /',$e->getMessage())){
    Aurelia_RMA::op_update($id,['state'=>'failed']);
    Aurelia_RMA::event($id,'failed','Cổng từ chối. Chỉ cho phép chi mô phỏng.');
    return 0;
   }
   if(Aurelia_RMA::operation($id)['state']!=='completed')Aurelia_RMA::op_update($id,['state'=>'unknown']);
   if(!$op||$op['state']!=='unknown')Aurelia_RMA::event($id,'unknown','SePay Sandbox cần đối soát. Chặn chi thêm.');
   throw $e;
  }
 }
 static function config(){
  $cfg=ar_test_config();
  foreach(['token','bank_account_id','account_number'] as $field)
   if(empty($cfg[$field])||preg_match('/[\r\n]/',$cfg[$field]))throw new Exception('Thiếu cấu hình Sandbox');
  return $cfg;
 }
 static function api($route,$amount=null,$key=null){
  $cfg=self::config();
  $ch=curl_init('https://userapi-sandbox.sepay.vn/v2/'.$route);
  $headers=['Accept: application/json','Authorization: Bearer '.$cfg['token']];
  if($amount!==null){
   if(!is_int($amount)||$amount<=0||!wp_is_uuid($key))throw new Exception('Sai số tiền hoặc khóa');
   $headers[]='Content-Type: application/json';
   $headers[]='X-Idempotency-Key: '.$key;
   curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode(['refund_amount'=>$amount]));
  }
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_TIMEOUT=>12,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
  $result=json_decode((string)curl_exec($ch),true);
  $code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
  if($code<200||$code>=300||!is_array($result['data']??null)||($result['status']??'')!=='success')
   throw new Exception('Sandbox HTTP '.$code.' curl '.curl_errno($ch).' '.sanitize_key((string)($result['error_code']??$result['error']['code']??$result['code']??(is_string($result['error']??null)?$result['error']:''))).' '.join(',',array_keys($result??[])));
  return $result['data'];
 }
 static function payment($order){
  if(!$order||!ar_test_order($order->get_id())||!$order->has_status('pending'))return;
  $id=$order->get_id();
  Aurelia_RMA::lock($id);
  try{self::matchPayment(wc_get_order($id));$order->read_meta_data(true);}
  finally{Aurelia_RMA::unlock($id);}
 }
 private static function matchPayment($order){
  if(!$order||$order->get_payment_method()!==self::ID||!$order->has_status('pending')||$order->get_currency()!=='VND')return;
  $memo=$order->get_meta('_test_memo');
  if(!preg_match('/^TTDS[0-9]{8}$/D',$memo))return;
  $cfg=self::config();
  foreach(self::api('transactions?limit=50') as $t){
   if(($t['bank_account_id']??'')!==$cfg['bank_account_id']||$t['transfer_type']!=='in'||(float)$t['amount_in']!==(float)$order->get_total()
    ||trim($t['transaction_content'])!==$memo||empty($t['id']))continue;
   $id=$order->get_id();
   $k='sepay_tx_'.md5($t['id']);
   if(!add_option($k,$id,'',false)&&(int)get_option($k)!==$id)continue;
   $order->update_meta_data('_sepay_test_bank',$cfg['bank_account_id']);
   $order->save();
   $order->set_transaction_id($t["id"]);$order->set_date_paid(time());$order->update_status("on-hold","SePay Sandbox. Không giao hàng thật.");wc_maybe_reduce_stock_levels($id);
   return;
  }
 }
}
add_action('plugins_loaded',function(){
 if(!class_exists('WC_Payment_Gateway'))return;
 class LocalSepayGateway extends WC_Payment_Gateway{
  function is_available(){return ar_test_customer();}
  function __construct(){
   $this->id=LocalSepay::ID;
   $this->enabled='yes';
   $this->title=$this->method_title='SePay Sandbox · tiền mô phỏng';
   $this->description='Chỉ dùng Mô phỏng giao dịch trong Test mode.';
  }
  function process_payment($order_id){
   if(!ar_test_customer()||wc_get_order($order_id)->get_customer_id()!==get_current_user_id())return ["result"=>"failure"];
   $o=wc_get_order($order_id);
   if(!$o->has_status('pending')||$o->get_currency()!=='VND'||$o->get_total()<=0)return ['result'=>'failure'];
   if(!add_option("ar_test_id",$order_id,"",false)&&(int)get_option("ar_test_id")!==$order_id)return ["result"=>"failure"];
   if(!$o->get_meta("_test_memo")){
    do{$memo='TTDS'.random_int(10000000,99999999);}while(!add_option('sepay_'.$memo,$order_id,'',false));
    $o->update_meta_data('_test_memo',$memo);
    $o->save();
   }
   if(WC()->cart)WC()->cart->empty_cart();
   return ['result'=>'success','redirect'=>$this->get_return_url($o)];
  }
 }
 add_filter('woocommerce_payment_gateways',function($g){$g[]=LocalSepayGateway::class;return $g;});
},11);
add_action('woocommerce_thankyou_'.LocalSepay::ID,function($id){
 $o=wc_get_order($id);
 try{LocalSepay::payment($o);$o=wc_get_order($id);}catch(Throwable $e){echo 'Đang chờ SePay Sandbox. ';}
 if($o->has_status('pending'))echo '<p>SePay Test mode · Mô phỏng tiền vào đúng số tiền đơn, nội dung <b>'.esc_html($o->get_meta('_test_memo')).'</b>. Tải lại trang để đối soát. Không chuyển tiền thật.</p>';
});
add_action('woocommerce_blocks_payment_method_type_registration',function($registry){
 $registry->register(new class extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType{
  protected $name=LocalSepay::ID;
  public function initialize(){}
  public function is_active(){return ar_test_customer()&&get_woocommerce_currency()==='VND';}
  public function get_payment_method_script_handles(){
   wp_register_script('sepay-test',plugins_url('sepay.js',__FILE__),['wc-blocks-registry','wp-element'],'1',true);
   return ['sepay-test'];
  }
 });
});

