const sepayInfo = wp.element.createElement('span',null,'Dùng Mô phỏng giao dịch trong SePay Test mode. Không chuyển tiền thật.');
wc.wcBlocksRegistry.registerPaymentMethod({name:'aurelia_sepay_test',label:'SePay Sandbox',ariaLabel:'SePay Sandbox',content:sepayInfo,edit:sepayInfo,canMakePayment:()=>true,supports:{features:['products']}});
