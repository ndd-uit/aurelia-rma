<?php
defined('ABSPATH') || exit;
final class Aurelia_RMA_UI {
 static function boot(){
  add_action('admin_menu',array(self::class,'menu'));
  add_action('woocommerce_account_dashboard',array(self::class,'account'));
  add_filter('woocommerce_my_account_my_orders_actions',array(self::class,'order_action'),10,2);
  add_action('admin_post_aurelia_rma',array(self::class,'post'));
  add_action('admin_post_aurelia_rma_file',array(self::class,'download'));
  add_shortcode('aurelia_rma',array(self::class,'shortcode'));
 }
 static function url($id=0){return add_query_arg(array('aurelia_returns'=>1,'rma_id'=>$id),wc_get_page_permalink('myaccount'));}
 static function label($status){return array('pending'=>'Chờ duyệt','need_info'=>'Cần bổ sung thông tin','approved'=>'Đã duyệt','processing'=>'Đang xử lý','ready_to_ship'=>'Đã trừ tồn, chờ xuất hàng','completed'=>'Hoàn tất','rejected'=>'Từ chối','expired'=>'Hết hạn bổ sung','unfulfilled'=>'Không thực hiện được','unknown'=>'Chờ đối soát','failed'=>'Thất bại đã xác nhận')[$status]??$status;}
 static function order_action($actions,$order){if($order->has_status('completed'))$actions['aurelia-rma']=array('url'=>add_query_arg('order',$order->get_id(),self::url()),'name'=>'Đổi trả / hoàn tiền');return $actions;}
 static function menu(){if(!aurelia_rma_staff_access(wp_get_current_user()))return;add_menu_page('Đổi trả AURELIA','Đổi trả AURELIA','read','aurelia-rma',array(self::class,'admin'),'dashicons-image-rotate');}
 static function shortcode(){ob_start();self::account(true);return ob_get_clean();}
 static function form($op,$id=0){echo '<form method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('aurelia_rma');echo '<input type="hidden" name="action" value="aurelia_rma"><input type="hidden" name="op" value="'.esc_attr($op).'"><input type="hidden" name="request_id" value="'.esc_attr($id).'">';}
 static function css(){echo '<style>.ar-box{border:1px solid #d7c8cf;background:#fff;padding:16px;margin:16px 0;color:#30242c}.ar-box label{display:block;margin:12px 0 4px}.ar-box input,.ar-box select,.ar-box textarea{max-width:100%;min-height:44px}.ar-box button,.ar-box .button{min-height:44px;margin:8px 8px 0 0}.ar-box table{width:100%;border-collapse:collapse}.ar-box td,.ar-box th{padding:8px;text-align:left;border-bottom:1px solid #ddd}.ar-note{padding:12px;background:#fff4d8}.ar-scroll{overflow-x:auto}.ar-box textarea{width:100%}</style>';}
 static function flash(){if(isset($_GET['rma_message']))echo '<p role="status" class="ar-note">'.esc_html(wp_unslash($_GET['rma_message'])).'</p>';}
 static function account($forced=false){
  if(!is_user_logged_in()){echo '<p>Hãy đăng nhập để xem yêu cầu của bạn.</p>';return;}
  if(!$forced&&!isset($_GET['aurelia_returns'])){echo '<p><a class="button" href="'.esc_url(self::url()).'">Đổi trả / hoàn tiền AURELIA</a></p>';return;}
  self::css();echo '<h2>Đổi trả / hoàn tiền</h2><p>Gửi yêu cầu trong 7 ngày từ lúc nhận hàng. Chỉ áp dụng đơn đã hoàn thành.</p>';self::flash();
  try{if(!empty($_GET['rma_id'])){self::detail(absint($_GET['rma_id']),false);return;}}catch(Aurelia_RMA_Error $e){echo '<p>'.esc_html($e->getMessage()).'</p>';return;}
  global $wpdb;$rows=$wpdb->get_results($wpdb->prepare('SELECT id,status FROM '.Aurelia_RMA::table('requests').' WHERE customer_id=%d ORDER BY id DESC',get_current_user_id()),ARRAY_A);
  echo '<div class="ar-box"><h3>Yêu cầu của bạn</h3>';foreach($rows as $r)echo '<p><a href="'.esc_url(self::url($r['id'])).'">#'.esc_html($r['id']).'</a> - '.esc_html(self::label($r['status'])).'</p>';if(!$rows)echo '<p>Chưa có yêu cầu.</p>';echo '</div>';
  $orders=wc_get_orders(array('customer_id'=>get_current_user_id(),'status'=>'completed','limit'=>30));
  echo '<div class="ar-box"><h3>Chọn đơn hàng</h3><form method="get"><input type="hidden" name="aurelia_returns" value="1"><label for="ar-order">Đơn đã hoàn thành</label><select id="ar-order" name="order">';foreach($orders as $o)if(get_current_user_id()!==Aurelia_Trial::ids()[3]||Aurelia_Trial::demo($o->get_id())||ar_test_order($o->get_id()))echo '<option value="'.esc_attr($o->get_id()).'" '.selected(absint($_GET['order']??0),$o->get_id(),false).'>#'.esc_html($o->get_order_number()).'</option>';echo '</select><button type="submit">Xem sản phẩm trong đơn</button></form></div>';
  $order=wc_get_order(absint($_GET['order']??0));if(!$order||$order->get_customer_id()!==get_current_user_id()||!$order->has_status('completed'))return;
  if(get_current_user_id()===Aurelia_Trial::ids()[3]&&!Aurelia_Trial::demo($order->get_id())&&!ar_test_order($order->get_id()))return;
  $delivered=(int)$order->get_meta('aurelia_delivered_at');echo '<div class="ar-box"><h3>Yêu cầu cho đơn #'.esc_html($order->get_order_number()).'</h3><p>Ngày nhận: '.($delivered?esc_html(wp_date('d/m/Y H:i',$delivered)):'Chưa được ghi nhận').'</p>';
  self::form('submit');echo '<input type="hidden" name="order_id" value="'.esc_attr($order->get_id()).'"><input type="hidden" name="submission_key" value="'.esc_attr(wp_generate_uuid4()).'">';
  $demo=Aurelia_Trial::demo($order->get_id());
  if($demo&&!Aurelia_Trial::config()['demo']){echo '<p>Đã tắt demo.</p></form></div>';return;}
  if($demo)echo '<p>Demo UC17 · Chỉ dùng hàng mẫu và hoàn tiền mô phỏng. Không chuyển tiền thật.</p>';
  echo '<label for="ar-kind">Loại yêu cầu</label><select name="kind" id="ar-kind"><option value="exchange">Đổi hàng</option><option value="refund">Hoàn tiền</option></select>';
  $targets=$demo?array_filter([Aurelia_Trial::target($order)]):wc_get_products(array('status'=>'publish','limit'=>-1,'type'=>array('simple','variation')));
  foreach($order->get_items() as $item_id=>$item){echo '<fieldset><legend>'.esc_html($item->get_name()).'</legend><label>Số lượng (0 = không chọn; còn '.esc_html(Aurelia_RMA::remaining($order,(int)$item_id)).')</label><input aria-label="Số lượng '.esc_attr($item->get_name()).'" type="number" min="0" '.($demo?'max="'.absint(Aurelia_RMA::remaining($order,(int)$item_id)).'" value="'.min(1,absint(Aurelia_RMA::remaining($order,(int)$item_id))).'"':'value="0"').' name="qty['.esc_attr($item_id).']"><div class="ar-target"><label>Sản phẩm thay thế (chỉ cho đổi hàng ngang giá)</label><select name="target['.esc_attr($item_id).']"><option value="0">Chọn nếu đổi hàng</option>';foreach($targets as $p)if(($demo||($p->is_purchasable()&&$p->is_visible()))&&abs((float)$p->get_price()-(float)$item->get_total()/$item->get_quantity())<0.00001)echo '<option value="'.esc_attr($p->get_id()).'">'.esc_html($p->get_name()).'</option>';echo '</select></div></fieldset>';}
  wp_enqueue_script('aurelia-rma-choice',plugins_url('choice.js',AURELIA_RMA_FILE),[],'0.3.0',true);
  echo '<label for="ar-reason">Lý do</label><textarea id="ar-reason" name="reason" required></textarea><button type="submit">Gửi yêu cầu</button></form><p>Có thể thêm JPEG, PNG hoặc PDF tối đa 5MB/tệp sau khi tạo yêu cầu.</p></div>';
 }
 static function admin(){
  if(!aurelia_rma_staff_access(wp_get_current_user()))wp_die('Không có quyền.');
  self::css();echo '<div class="wrap"><h1>Đổi trả AURELIA</h1>';self::flash();
  try{if(!empty($_GET['rma_id']))self::detail(absint($_GET['rma_id']),true);else{
   global $wpdb;$where=current_user_can('aurelia_manage_returns')?'':" WHERE kind='exchange'";
   if(current_user_can('manage_options'))echo '<p><a href="'.esc_url(admin_url('options-general.php?page=aurelia-rma-settings')).'">Cấu hình đổi trả</a></p>';
   if($role=Aurelia_Trial::role()){
    $where=$wpdb->prepare(" WHERE order_id IN (%d,%d) AND customer_id=%d".($role==='kho'?" AND kind='exchange'":''),Aurelia_Trial::ids()[0],absint(get_option('ar_test_id')),Aurelia_Trial::ids()[3]);
    echo '<p>Demo UC17 · '.($role==='kho'?'Thủ kho':'CSKH').' · Chỉ xử lý đơn mẫu</p>';
   }
   $rows=$wpdb->get_results('SELECT id,order_id,kind,status FROM '.Aurelia_RMA::table('requests').$where.' ORDER BY id DESC LIMIT 100',ARRAY_A);
   if(!$rows)echo '<p>Chưa có yêu cầu trong phạm vi xử lý.</p>';
   foreach($rows as $r)echo '<div class="ar-box"><a href="'.esc_url(add_query_arg(array('page'=>'aurelia-rma','rma_id'=>$r['id']),admin_url('admin.php'))).'">Yêu cầu #'.esc_html($r['id']).'</a> - đơn #'.esc_html($r['order_id']).' - '.esc_html($r['kind']==='exchange'?'Đổi hàng':'Hoàn tiền').' - '.esc_html(self::label($r['status'])).'</div>';
   if(current_user_can('aurelia_manage_returns')){echo '<div class="ar-box"><h2>Ghi nhận ngày khách nhận hàng</h2><p>Không tự lấy ngày Completed làm ngày nhận.</p>';self::form('delivered');echo '<label>ID đơn</label><input name="order_id" type="number" min="1" required><label>Ngày giờ nhận hàng (múi giờ website)</label><input name="delivered" type="datetime-local" required><button>Ghi nhận</button></form></div>';}
  }}catch(Aurelia_RMA_Error $e){echo '<p>'.esc_html($e->getMessage()).'</p>';}echo '</div>';
 }
 static function detail($id,$admin){
  global $wpdb;$r=Aurelia_RMA::row($id);if(!Aurelia_RMA::access($r))Aurelia_RMA::fail('Không có quyền xem yêu cầu.');
  echo '<div class="ar-box"><h3>Yêu cầu #'.esc_html($id).' - '.esc_html(self::label($r['status'])).'</h3><p>Đơn #'.esc_html($r['order_id']).' - '.esc_html($r['kind']==='exchange'?'Đổi hàng':'Hoàn tiền').'</p><p>'.nl2br(esc_html($r['reason'])).'</p>';
  $order=wc_get_order($r['order_id']);foreach($r['items'] as $line){$item=$order?$order->get_item($line['item_id']):false;echo '<p>'.esc_html($item?$item->get_name():'Dòng hàng không còn tồn tại').' × '.esc_html($line['qty']).($line['target_id']?' → #'.esc_html($line['target_id']):'').'</p>';}
  if($r['info_deadline'])echo '<p>Hạn bổ sung: '.esc_html(wp_date('d/m/Y H:i',(int)$r['info_deadline'])).'</p>';
  $demo=Aurelia_Trial::demo($r['order_id']);
  if($demo)echo '<p><strong>Demo UC17 · Không chuyển tiền thật</strong></p>';
  $op=Aurelia_RMA::operation($id);if($op)echo '<p>Hoàn tiền: '.esc_html(self::label($op['state'])).' - '.wp_kses_post(wc_price($op['amount'],array('currency'=>$order->get_currency()))).' - '.esc_html($op['reference']).'</p>';
  $owner=Aurelia_Evidence::owner($r);
  $editable=Aurelia_Evidence::editable($r);
  if($owner||current_user_can('aurelia_manage_returns')||Aurelia_Trial::allowed($r,'cskh')){
   $files=Aurelia_Evidence::listing($id);
   foreach($files as $f){
    $fid=(int)$f['id'];
    $url=add_query_arg(['action'=>'aurelia_rma_file','file'=>$fid,'_wpnonce'=>wp_create_nonce('rma_file_'.$fid)],admin_url('admin-post.php'));
    $name=esc_html($f['filename']);
    echo '<div class="aur-proof" style="margin:12px 0;overflow-wrap:anywhere">';
    if(in_array($f['mime'],['image/jpeg','image/png'],true)){
     wp_enqueue_script('aurelia-proof-preview',plugins_url('preview.js',AURELIA_RMA_FILE),[],'0.3.2',true);
     $src=esc_url(add_query_arg('preview','1',$url));
     echo '<a class="aur-open" href="'.$src.'" target="_blank" rel="noopener noreferrer"><img src="'.$src.'" alt="" loading="lazy" style="width:84px;height:84px;object-fit:contain;display:block;border-radius:8px;border:1px solid #dccbbb;margin-bottom:6px">Xem ảnh · '.$name.'</a>';
    }else echo $name;
    echo ' &nbsp; <a class="aur-download" href="'.esc_url($url).'" aria-label="Tải xuống '.esc_attr($f['filename']).'">Tải xuống</a></div>';
    if(!$owner||!$editable)continue;
    foreach(['replace','delete'] as $method){
     $label=$method==='replace'?'Thay minh chứng':'Xóa minh chứng';
     echo '<details><summary style="cursor:pointer">'.esc_html($label).'</summary>';
     self::form('evidence_'.$method,$id);
     echo '<input type="hidden" name="file_id" value="'.$fid.'">';
     wp_nonce_field('evidence_'.$method.'_'.$id.'_'.$fid,'evidence_nonce',false);
     if($method==='replace')echo '<label>Chọn tệp mới (JPEG, PNG hoặc PDF, tối đa 5 MB)</label><input type="file" name="evidence" accept="image/jpeg,image/png,application/pdf" required>';
     else echo '<p>Tệp sẽ bị xóa khỏi hồ sơ. Thao tác này không thể hoàn tác.</p>';
     echo '<button type="submit">'.($method==='replace'?'Lưu tệp thay thế':'Xác nhận xóa').' · '.esc_html($f['filename']).'</button></form></details>';
    }
   }
   if($editable&&($owner||current_user_can('aurelia_manage_returns'))&&count($files)<5){
    self::form('upload',$id);
    echo '<label>Minh chứng riêng tư - JPEG/PNG/PDF, tối đa 5 MB mỗi tệp, 5 tệp</label><input type="file" name="evidence" accept="image/jpeg,image/png,application/pdf" required><button>Tải minh chứng</button></form>';
   }
  }
  if(!$admin&&$owner&&$editable&&$r['status']==='need_info'){self::form('supplement',$id);echo '<label>Nội dung bổ sung</label><textarea name="note" required></textarea><button>Gửi bổ sung</button></form>';}
  if($admin&&(current_user_can('aurelia_manage_returns')||Aurelia_Trial::allowed($r,'cskh'))){
   if($r['status']==='pending'){self::form('review',$id);echo '<label>Quyết định</label><select name="decision"><option value="approve">Duyệt</option><option value="need_info">Yêu cầu bổ sung</option><option value="reject">Từ chối</option></select><label>Lý do / nội dung bổ sung</label><textarea name="note"></textarea><button>Lưu quyết định</button></form>';}
   if($r['kind']==='refund'&&in_array($r['status'],array('approved','processing'),true)){

    $amount=$op['amount']??Aurelia_RMA::allocation($r,$order)['amount'];
    echo '<p>Số tiền hoàn · <strong>'.wp_kses_post(wc_price($amount,['currency'=>$order->get_currency()])).'</strong> · RMA-'.absint($id).'</p>';
    if($order->get_payment_method()==='aurelia_sepay_test'){
     self::form('refund',$id);
     echo '<p>SePay Test mode · Không chuyển tiền thật.</p>';
     if(($op['state']??'')==='failed')echo '<input type="hidden" name="mode" value="test_manual"><label>Mã chi mô phỏng sau khi cổng từ chối</label><input name="reference" required><button>Ghi sổ mô phỏng</button>';
     else echo '<input type="hidden" name="mode" value="sepay_test"><button>'.($op?'Đối soát SePay Sandbox':'Hoàn qua SePay Sandbox').'</button>';
     echo '</form>';
    }elseif(Aurelia_RMA::manual_allowed($order,$op)){
     echo $demo?'<p>Mô phỏng chuyển khoản sau khi xác nhận cổng chưa chi. Dùng mã giả lập.</p>':'<p class="ar-note">Chỉ ghi sổ sau khi đã chuyển tiền và kiểm tra mã giao dịch. WooCommerce không chuyển tiền tại bước này.</p>';
     self::form('refund',$id);
     echo '<input type="hidden" name="mode" value="manual"><label>Mã tham chiếu xác nhận chi thủ công</label><input name="reference" required><button>'.($demo?'Mô phỏng chi thủ công':'Xác nhận đã hoàn thủ công').'</button></form>';
    }elseif(Aurelia_RMA::can_simulate($order)&&(!$op||$op['state']==='pending')){
     echo '<p class="ar-note">Đơn thử nghiệm. Mô phỏng không chuyển tiền thật.</p>';
     self::form('refund',$id);
     echo '<label>Kịch bản thử nghiệm</label><select name="mode">'.($demo?'<option value="demo_cod">COD · Xác nhận chuyển khoản mẫu</option>':'').'<option value="demo_success">Online · Thành công</option><option value="demo_failure">Thất bại đã xác nhận</option><option value="demo_timeout">Timeout, cần đối soát</option></select><label>Mã chuyển khoản mẫu (bắt buộc với COD)</label><input name="reference" placeholder="DEMO-COD"><button>Mô phỏng hoàn tiền</button></form>';
    }elseif(!$op && Aurelia_Trial::gateway($order)){
     self::form('refund',$id);
     echo '<input type="hidden" name="mode" value="gateway"><input type="hidden" name="approval" value="'.esc_attr(wp_create_nonce('rma_pay_'.$id.'_'.$amount.'_'.$order->get_payment_method().'_'.$order->get_transaction_id())).'"><label>Chi tiền thật qua '.esc_html($order->get_payment_method_title()).'. Nhập RMA-'.absint($id).' để xác nhận hoàn đúng số tiền trên.</label><input name="reference" required autocomplete="off"><button>Hoàn tiền thật qua cổng</button></form>';
    }elseif(!$op||$op['state']==='pending'){
     echo '<p class="ar-note">Chưa tích hợp cổng hoàn tiền cho phương thức này. Không được xác nhận đã chi.</p>';
    }
    if($order->get_payment_method()!=='aurelia_sepay_test'&&$op&&in_array($op['state'],array('unknown','processing'),true)){self::form('reconcile',$id);echo '<label>Kết quả đối soát</label><select name="result"><option value="unknown">Vẫn chưa rõ</option><option value="success">Đã chi thành công</option><option value="failed">Xác nhận chưa chi / thất bại</option></select><label>Mã đối soát</label><input name="reference" required><button>Ghi kết quả đối soát</button></form>';}
   }
  }
  if($admin&&$r['kind']==='exchange'&&$r['status']==='approved'&&(current_user_can('aurelia_dispatch_exchange')||Aurelia_Trial::allowed($r,'kho'))){self::form('dispatch',$id);echo '<button>Xác nhận xuất - kiểm tra lại và trừ tồn</button></form>';}
  if($admin&&$r['kind']==='exchange'&&$r['status']==='ready_to_ship'&&(current_user_can('aurelia_dispatch_exchange')||Aurelia_Trial::allowed($r,'kho'))){self::form('pack',$id);echo '<button>Xác nhận đã đóng gói và xuất hàng đổi</button></form>';}
  echo '<h4>Lịch sử / thông báo</h4><ol>';foreach($wpdb->get_results($wpdb->prepare('SELECT * FROM '.Aurelia_RMA::table('events').' WHERE request_id=%d ORDER BY id',$id),ARRAY_A) as $e)echo '<li>'.esc_html(wp_date('d/m H:i',(int)$e['created_at']).' - '.self::label($e['event']).' - '.$e['detail'].' (người xử lý #'.$e['actor_id'].')').'</li>';echo '</ol></div>';
 }
 static function post(){
  if(!is_user_logged_in())wp_die('Cần đăng nhập.',403);check_admin_referer('aurelia_rma');$id=absint($_POST['request_id']??0);$op=sanitize_key($_POST['op']??'');$admin=Aurelia_Trial::role()!==''||current_user_can('aurelia_manage_returns')||current_user_can('aurelia_dispatch_exchange');
  try{
   $note=is_string($_POST['note']??null)?wp_unslash($_POST['note']):'';
   if($op==='submit'){$lines=array();foreach((array)($_POST['qty']??array()) as $item=>$qty){if((string)$qty!=='0'&&(string)$qty!=='')$lines[]=array('item_id'=>$item,'qty'=>$qty,'target_id'=>$_POST['target'][$item]??0);}$id=Aurelia_RMA::submit(absint($_POST['order_id']??0),sanitize_key($_POST['kind']??''),$lines,sanitize_textarea_field(wp_unslash($_POST['reason']??'')),sanitize_text_field($_POST['submission_key']??''));}
   elseif($op==='review')Aurelia_RMA::act($id,sanitize_key($_POST['decision']??''),$note);
   elseif($op==='supplement')Aurelia_RMA::act($id,'supplement',$note);
   elseif($op==='refund'){
    if(($_POST['mode']??'')==='gateway'){
     if(!current_user_can('aurelia_manage_returns'))Aurelia_RMA::fail('Không có quyền.');
     $r=Aurelia_RMA::row($id);$order=wc_get_order($r['order_id']);
     $amount=Aurelia_RMA::allocation($r,$order)['amount'];
     if(!wp_verify_nonce($_POST['approval']??'','rma_pay_'.$id.'_'.$amount.'_'.$order->get_payment_method().'_'.$order->get_transaction_id()))Aurelia_RMA::fail('Số tiền hoặc giao dịch đã thay đổi. Xem lại hồ sơ.');
    }
    Aurelia_RMA::refund($id,sanitize_key($_POST['mode']??''),sanitize_text_field(wp_unslash($_POST['reference']??'')));
   }elseif($op==='reconcile')Aurelia_RMA::reconcile($id,sanitize_key($_POST['result']??''),sanitize_text_field(wp_unslash($_POST['reference']??'')));
   elseif($op==='dispatch')Aurelia_RMA::dispatch($id);
   elseif($op==='pack')Aurelia_RMA::pack($id);
   elseif(in_array($op,['evidence_replace','evidence_delete'],true)){
    $fid=absint($_POST['file_id']??0);
    check_admin_referer($op.'_'.$id.'_'.$fid,'evidence_nonce');
    Aurelia_Evidence::change($id,$op==='evidence_replace'?'replace':'delete',$fid,$_FILES['evidence']??[]);
   }
   elseif($op==='upload')Aurelia_RMA::upload($id,$_FILES['evidence']??array());
   elseif($op==='delivered'){
    if(!current_user_can('aurelia_manage_returns'))Aurelia_RMA::fail('Không có quyền ghi ngày nhận.');
    $order=wc_get_order(absint($_POST['order_id']??0));$date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',sanitize_text_field($_POST['delivered']??''),wp_timezone());
    if(!$order||!$date||$date->format('Y-m-d\TH:i')!==($_POST['delivered']??'')||$date->getTimestamp()>time()||($order->get_date_created()&&$date->getTimestamp()+59<$order->get_date_created()->getTimestamp()))Aurelia_RMA::fail('Ngày nhận hàng/đơn không hợp lệ.');$order->update_meta_data('aurelia_delivered_at',$date->getTimestamp());$order->save();$order->add_order_note('AURELIA: ghi nhận ngày khách nhận hàng bởi #'.get_current_user_id());
   }else Aurelia_RMA::fail('Thao tác không hợp lệ.');
   $message='Đã ghi nhận. Xem trạng thái và lịch sử bên dưới.';
  }catch(Throwable $e){$message=$e instanceof Aurelia_RMA_Error?$e->getMessage():'Không xử lý được. Hãy kiểm tra trạng thái trước khi thử lại.';}
  $url=$admin?add_query_arg(array('page'=>'aurelia-rma','rma_id'=>$id),admin_url('admin.php')):self::url($id);wp_safe_redirect(add_query_arg('rma_message',$message,$url));exit;
 }
 static function download(){
  global $wpdb;$id=absint($_GET['file']??0);check_admin_referer('rma_file_'.$id);$file=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.Aurelia_RMA::table('files').' WHERE id=%d',$id),ARRAY_A);
  if(!$file||!($r=Aurelia_RMA::row($file['request_id']))||!Aurelia_RMA::access($r)||!((int)$r['customer_id']===get_current_user_id()||current_user_can('aurelia_manage_returns')||Aurelia_Trial::allowed($r,'cskh')))wp_die('Không có quyền.',403);
  $root=Aurelia_RMA::private_dir();$path=realpath($file['path']);if(!$root||!$path||!str_starts_with($path,$root.DIRECTORY_SEPARATOR))wp_die('Không tìm thấy tệp.',404);
  if(!is_file($path)||!is_readable($path))wp_die('Không tìm thấy tệp.',404);
  $preview=($_GET['preview']??'')==='1';
  if($preview&&(!in_array($file['mime'],['image/jpeg','image/png'],true)||wp_get_image_mime($path)!==$file['mime']))
   wp_die('Chỉ xem trước ảnh JPEG hoặc PNG hợp lệ.',415);
  nocache_headers();
  header('X-Content-Type-Options: nosniff');
  header('Content-Type: '.$file['mime']);
  header('Content-Disposition: '.($preview?'inline':'attachment').'; filename="'.rawurlencode($file['filename']).'"');
  readfile($path);exit;
 }
}


