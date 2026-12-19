<?php
/**
 * Plugin Name: AURELIA RMA
 * GitHub Plugin URI: https://github.com/ndd-uit/aurelia-rma
 * Primary Branch: main
 * Description: Đổi trả trong 7 ngày từ khi nhận hàng, đối soát và ghi nhận hoàn tiền một phần.
 * Version: 0.4.0-beta3
 * Requires at least: 7.0
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 * Author: AURELIA
 * License: GPL-2.0-or-later
 */
defined('ABSPATH') || exit;
require_once __DIR__.'/includes/trial.php';
define('AURELIA_RMA_FILE',__FILE__);
require_once __DIR__.'/includes/class-aurelia-rma.php';
require_once __DIR__.'/includes/class-aurelia-rma-ui.php';
register_activation_hook(__FILE__,array('Aurelia_RMA','install'));
add_action('before_woocommerce_init',static function(){
 if(class_exists('Automattic\WooCommerce\Utilities\FeaturesUtil')) \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables',__FILE__,true);
});
add_action('aurelia_rma_expire',array('Aurelia_RMA','expire'));
add_action('woocommerce_create_refund',array('Aurelia_RMA','guard_refund'),5,2);
add_action('plugins_loaded',static function(){
 if(Aurelia_RMA::conflict()){
  add_action('admin_notices',static function(){
   if(current_user_can('manage_woocommerce')) echo '<div class="notice notice-error"><p>AURELIA RMA tạm khóa giao diện và API vì WP Swings RMA đang hoạt động. Kiểm tra hồ sơ cũ và chọn một quy trình trước khi tiếp tục.</p></div>';
  });
  return;
 }
 require_once __DIR__.'/includes/evidence.php';
 add_action('rest_api_init',[Aurelia_Evidence::class,'routes'],15);
 Aurelia_RMA_UI::boot();
 require_once __DIR__.'/includes/rest.php';
},20);

function aurelia_rma_staff_access($user){
 return Aurelia_Trial::role($user)!=='' || user_can($user,'aurelia_manage_returns') || user_can($user,'aurelia_dispatch_exchange');
}
add_filter('woocommerce_prevent_admin_access',static function($blocked){
 global $pagenow;
 if($blocked && $pagenow==='admin.php' && ($_GET['page']??'')==='aurelia-rma' && aurelia_rma_staff_access(wp_get_current_user()))return false;
 return $blocked;
});
add_filter('login_redirect',static function($url,$requested,$user){
 if($user instanceof WP_User && !user_can($user,'manage_options') && aurelia_rma_staff_access($user))return admin_url('admin.php?page=aurelia-rma');
 return $url;
},99,3);

require_once __DIR__.'/includes/cloud.php';
require_once __DIR__.'/includes/sepay.php';

