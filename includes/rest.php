<?php
defined('ABSPATH') || exit;
final class Aurelia_RMA_REST {
    const ACTIONS=['approve','reject','request-info','supplement','refund','reconcile','dispatch','pack','evidence'];
    static function routes(){
        if(!Aurelia_RMA::api_enabled())return;
        foreach([''=>'GET,POST','/(?P<id>[1-9][0-9]*)'=>'GET','/(?P<id>[1-9][0-9]*)/(?P<op>'.implode('|',self::ACTIONS).')'=>'POST'] as $path=>$methods){
            register_rest_route('aurelia/v1','/returns'.$path,['methods'=>$methods,'permission_callback'=>[self::class,'permit'],'callback'=>[self::class,'handle']]);
        }
    }
    static function permit($request){
        if(!is_user_logged_in())return new WP_Error('login_required','Cần đăng nhập.',['status'=>401]);
        $path=$request->get_url_params();
        $op=$path['op']??'';
        if(in_array($op,['dispatch','pack'],true))return current_user_can('aurelia_dispatch_exchange');
        if(in_array($op,['approve','reject','request-info','refund','reconcile'],true))return current_user_can('aurelia_manage_returns');
        return true;
    }
    static function detail($r){
        $id=(int)$r['id'];
        $o=wc_get_order($r['order_id']);
        $payment=Aurelia_RMA::operation($id);
        $result=array_intersect_key($r,array_flip(['id','order_id','kind','status','items','reason','note','info_deadline']));
        $result['id']=$id;
        if($o){
            $result['order_status']=$o->get_status();
            $result['refunded_total']=(float)$o->get_total_refunded();
            $result['paid_total']=(float)$o->get_total();
        }
        $result['payment']=$payment?array_intersect_key($payment,array_flip(['state','refund_id','amount'])):null;
        return $result;
    }
    static function handle($request){
        global $wpdb;
        $path=$request->get_url_params();
        $id=(int)($path['id']??0);
        $op=$path['op']??'';
        $get=$request->get_method()==='GET';
        $bad=new WP_Error('invalid_input','Kiểm tra dữ liệu gửi lên.',['status'=>400]);
        $missing=new WP_Error('not_found','Không tìm thấy hồ sơ.',['status'=>404]);
        $headers=['Cache-Control'=>'private, no-store'];
        try{
            if(!$id && $get){
                $where=$wpdb->prepare('customer_id=%d',get_current_user_id());
                if(current_user_can('aurelia_manage_returns'))$where='1=1';
                elseif(current_user_can('aurelia_dispatch_exchange'))$where.=" OR kind='exchange'";
                $rows=$wpdb->get_results('SELECT id,order_id,kind,status FROM '.Aurelia_RMA::table('requests').' WHERE '.$where.' ORDER BY id DESC LIMIT 100',ARRAY_A);
                return new WP_REST_Response(['requests'=>$rows],200,$headers);
            }
            if($id){
                try{$r=Aurelia_RMA::row($id);}catch(Aurelia_RMA_Error $e){return $missing;}
                if(!Aurelia_RMA::access($r))return $missing;
            }
            if(!$get){
                $b=$request->get_json_params();
                if($op!=='evidence'&&(!is_array($b)||!$request->is_json_content_type()))return $bad;
                foreach(['note','kind','reason','key','mode','reference','result'] as $key)if(isset($b[$key])&&!is_string($b[$key]))return $bad;
                $note=sanitize_textarea_field($b['note']??'');
                $ref=sanitize_text_field($b['reference']??'');
                switch($op){
                    case '':
                        if(!is_int($b['order_id']??null)||$b['order_id']<1||empty($b['items'])||!is_array($b['items']))return $bad;
                        foreach($b['items'] as $line){
                            if(!is_array($line))return $bad;
                            foreach(['item_id','qty'] as $field)if(!is_int($line[$field]??null)||$line[$field]<1)return $bad;
                            if(isset($line['target_id'])&&(!is_int($line['target_id'])||$line['target_id']<1))return $bad;
                        }
                        $order=wc_get_order($b['order_id']);
                        if(!$order||$order->get_customer_id()!==get_current_user_id())return $missing;
                        $id=Aurelia_RMA::submit($b['order_id'],$b['kind']??'',$b['items'],sanitize_textarea_field($b['reason']??''),$b['key']??'');
                        break;
                    case 'refund':
                        $mode=$b['mode']??'';
                        $payment=Aurelia_RMA::operation($id);
                        if(($payment['state']??'')==='unknown')return new WP_Error('refund_pending_reconciliation','Chờ đối soát, không được chi thêm.',['status'=>409]);
                        if($mode==='manual'&&!$ref)return $bad;
                        Aurelia_RMA::refund($id,$mode,$ref);break;
                    case 'reconcile': Aurelia_RMA::reconcile($id,$b['result']??'',$ref);break;
                    case 'dispatch': Aurelia_RMA::dispatch($id);break;
                    case 'pack': Aurelia_RMA::pack($id);break;
                    case 'evidence': Aurelia_RMA::upload($id,$request->get_file_params()['evidence']??[]);break;
                    default: Aurelia_RMA::act($id,$op==='request-info'?'need_info':$op,$note);
                }
            }
            return new WP_REST_Response(self::detail(Aurelia_RMA::row($id)),200,$headers);
        }catch(Aurelia_RMA_Error $e){
            return new WP_Error('rma_conflict',$e->getMessage(),['status'=>409]);
        }catch(Throwable $e){
            return new WP_Error('rma_error','Kiểm tra lại trạng thái trước khi thử lại.',['status'=>500]);
        }
    }
}
add_action('rest_api_init',[Aurelia_RMA_REST::class,'routes']);
