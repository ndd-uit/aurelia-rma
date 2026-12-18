<?php
defined('ABSPATH') || exit;
final class Aurelia_Evidence {
 static function editable($r){
  return in_array($r['status'],['pending','need_info'],true)
   && ($r['status']!=='need_info'||time()<(int)$r['info_deadline']);
 }
 static function owner($r){
  return get_current_user_id()>0 && get_current_user_id()===(int)$r['customer_id'];
 }
 static function listing($id){
  global $wpdb;
  $rows=$wpdb->get_results($wpdb->prepare('SELECT id,filename,mime,created_at FROM '.Aurelia_RMA::table('files').' WHERE request_id=%d ORDER BY id',$id),ARRAY_A);
  if($wpdb->last_error)Aurelia_RMA::fail('Không đọc được danh sách minh chứng.');
  return $rows;
 }
 private static function stage($file,$dir){
  $tmp=$file['tmp_name']??null;
  if(($file['error']??1)!==UPLOAD_ERR_OK||!is_string($tmp)||!is_uploaded_file($tmp)||
     !($size=filesize($tmp))||$size>5*MB_IN_BYTES)Aurelia_RMA::fail('Tệp không hợp lệ hoặc quá 5MB.');
  $name=sanitize_file_name(wp_unslash($file['name']??''));
  $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
  $type=wp_check_filetype($name,['jpg|jpeg'=>'image/jpeg','png'=>'image/png','pdf'=>'application/pdf']);
  if(!$name||!$mime||$type['type']!==$mime||($mime!=='application/pdf'&&wp_get_image_mime($tmp)!==$mime))
   Aurelia_RMA::fail('Chỉ nhận JPEG, PNG, PDF có phần mở rộng đúng định dạng.');
  $path=trailingslashit($dir).wp_generate_uuid4();
  if(!move_uploaded_file($tmp,$path))Aurelia_RMA::fail('Không lưu được tệp.');
  return ['path'=>$path,'filename'=>$name,'mime'=>$mime,'created_at'=>time()];
 }
 // Never accept a path from an HTTP client. Only remove unreferenced UUIDs in the private directory.
 static function cleanup($uuid){
  global $wpdb;
  $root=Aurelia_RMA::private_dir();
  if(!$root||!wp_is_uuid($uuid,4))return;
  $path=trailingslashit($root).$uuid;
  if(is_link($path)||!is_file($path)||dirname(realpath($path))!==$root)return;
  $used=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.Aurelia_RMA::table('files').' WHERE path=%s OR path=%s LIMIT 1',$path,$root.'/'.$uuid));
  if($used||$wpdb->last_error)return;
  if(!@unlink($path)&&!wp_next_scheduled('aurelia_evidence_cleanup',[$uuid]))
   wp_schedule_single_event(time()+HOUR_IN_SECONDS,'aurelia_evidence_cleanup',[$uuid]);
 }
 static function change($id,$action,$fileId=0,$upload=[]){
  global $wpdb;
  $id=(int)$id;$fileId=(int)$fileId;
  if(!in_array($action,['add','replace','delete'],true)||($action!=='add'&&$fileId<1))Aurelia_RMA::fail('Thao tác không hợp lệ.');
  $r=Aurelia_RMA::row($id);$order=(int)$r['order_id'];
  $table=Aurelia_RMA::table('files');
  Aurelia_RMA::lock($order);
  $transaction=false;$new=null;$old=null;$committing=false;
  try{
   $r=Aurelia_RMA::row($id);
   if(!self::owner($r)&&!($action==='add'&&current_user_can('aurelia_manage_returns')))Aurelia_RMA::fail('Chỉ chủ yêu cầu được sửa minh chứng.');
   if(!self::editable($r))Aurelia_RMA::fail('Hồ sơ đã khóa hoặc hết hạn bổ sung.');
   $dir=Aurelia_RMA::private_dir();
   if(!$dir||!is_writable($dir))Aurelia_RMA::fail('Kho minh chứng riêng chưa sẵn sàng.');
   if($action!=='add'){
    $old=$wpdb->get_row($wpdb->prepare("SELECT id,path FROM $table WHERE id=%d AND request_id=%d",$fileId,$id),ARRAY_A);
    if(!$old||!wp_is_uuid(basename($old['path']),4)||wp_normalize_path(dirname($old['path']))!==wp_normalize_path($dir))
     Aurelia_RMA::fail('Minh chứng không còn tồn tại hoặc không thuộc yêu cầu này.');
   }elseif(count(self::listing($id))>=5)Aurelia_RMA::fail('Tối đa 5 tệp mỗi yêu cầu.');
   if($action!=='delete')$new=self::stage($upload,$dir);
   if(false===$wpdb->query('START TRANSACTION'))Aurelia_RMA::fail('Không thể mở giao dịch.');
   $transaction=true;
   if(!self::editable(Aurelia_RMA::row($id)))Aurelia_RMA::fail('Hồ sơ đã khóa hoặc hết hạn bổ sung.');
   // Insert first. A replacement has a fresh ID so a stale browser cannot delete the new version.
   if($new&&1!==$wpdb->insert($table,['request_id'=>$id]+$new))Aurelia_RMA::fail('Không lưu được minh chứng mới.');
   $newId=$new?(int)$wpdb->insert_id:0;
   if($old&&1!==$wpdb->delete($table,['id'=>$fileId,'request_id'=>$id]))Aurelia_RMA::fail('Minh chứng đã thay đổi.');
   [$event,$note]=['add'=>['evidence_added',"Đã thêm minh chứng #$newId."],
    'replace'=>['evidence_replaced',"Đã thay minh chứng #$fileId bằng #$newId."],
    'delete'=>['evidence_deleted',"Đã xóa minh chứng #$fileId."]][$action];
   Aurelia_RMA::event($id,$event,$note);
   $committing=true;
   if(false===$wpdb->query('COMMIT'))Aurelia_RMA::fail('Chưa xác nhận được kết quả. Tải lại hồ sơ trước khi thử lại.');
   $transaction=false;
   if($old)self::cleanup(basename($old['path']));
   return $newId;
  }catch(Throwable $e){
   if($transaction)$wpdb->query('ROLLBACK');
   if($new&&!$committing)self::cleanup(basename($new['path']));
   throw $e;
  }finally{Aurelia_RMA::unlock($order);}
 }
 static function routes(){
  $base='/returns/(?P<id>[1-9][0-9]*)/evidence';
  foreach([''=>'GET','/(?P<file_id>[1-9][0-9]*)'=>'DELETE','/(?P<file_id>[1-9][0-9]*)/replace'=>'POST'] as $suffix=>$method){
   register_rest_route('aurelia/v1',$base.$suffix,['methods'=>$method,'permission_callback'=>static function($req){
    if(!is_user_logged_in())return new WP_Error('login_required','Cần đăng nhập.',['status'=>401]);
    try{if(self::owner(Aurelia_RMA::row((int)$req->get_url_params()['id'])))return true;}catch(Aurelia_RMA_Error $e){}
    return new WP_Error('not_found','Không tìm thấy yêu cầu.',['status'=>404]);
   },'callback'=>[self::class,'handle']]);
  }
 }
 static function handle($req){
  $url=$req->get_url_params();$id=(int)$url['id'];
  try{
   $method=$req->get_method();
   if(in_array($method,['POST','DELETE'],true)){
    self::change($id,$method==='POST'?'replace':'delete',(int)$url['file_id'],$req->get_file_params()['evidence']??[]);
   }
   $r=Aurelia_RMA::row($id);
   return new WP_REST_Response(['request_id'=>$id,'editable'=>self::editable($r),'files'=>self::listing($id)],200,['Cache-Control'=>'private, no-store']);
  }catch(Aurelia_RMA_Error $e){return new WP_Error('evidence_conflict',$e->getMessage(),['status'=>409]);}
  catch(Throwable $e){return new WP_Error('evidence_error','Hãy tải lại danh sách minh chứng.',['status'=>500]);}
 }
}
add_action('aurelia_evidence_cleanup',[Aurelia_Evidence::class,'cleanup']);
