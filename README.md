# AURELIA RMA 0.3.3

Git Updater dùng nhánh `main` từ bản 0.3.3. Bản cũ thiếu `Primary Branch` cần được chọn nhánh `main` hoặc cài bản này thủ công lần đầu.

Ảnh JPEG/PNG có hình thu nhỏ, xem lớn và tải riêng. Nhấn Esc hoặc Đóng để quay lại. Khi tắt JavaScript, liên kết mở ảnh trong tab mới. PDF chỉ tải xuống. Giữ nguyên kiểm tra quyền, nonce và thư mục riêng. Không thay đổi bảng dữ liệu.

## Thiết lập

## Chuyển từ bản 0.2.1

Sao lưu trước khi thay plugin. Giữ AURELIA UC17 Demo hoạt động nếu thư mục minh chứng đang do plugin này cung cấp. Không bật đồng thời WP Swings. Không cần xóa bảng hoặc gỡ plugin cũ.

Vào Cài đặt → Đổi trả AURELIA bằng tài khoản quản trị. Khi dùng chế độ demo, nhập ID khách hàng, đơn mẫu, hai sản phẩm và hai nhân viên trong trang cài đặt. Bản công khai giữ cấu hình đã lưu và không tự dò tên đăng nhập nhân viên. Giữ cổng tự động tắt. Không gán vai trò nhân viên thật cho tài khoản demo.

Mẫu phải là đơn do UC17 Demo tạo với một dòng sản phẩm, không có mã giao dịch thật và hai sản phẩm nháp ẩn mang cờ mẫu. Không đổi cấu hình khi còn hồ sơ mẫu đang xử lý. Nhân viên mẫu dùng vai trò Thành viên đăng ký. Ngoài phạm vi mẫu, CSKH và kho dùng vai trò AURELIA riêng. Đơn mới cần ghi thời điểm nhận thực tế trong Đổi trả AURELIA. Hạn gửi là 7 ngày từ khi nhận. Hạn bổ sung độc lập là 7 ngày kể từ khi yêu cầu bổ sung. Cần duy trì Action Scheduler và WP-Cron.

## Kiểm tra ba vai trò

1. Khách vào Tài khoản → Đổi trả / hoàn tiền. Chọn đơn và loại trước, nhập số lượng và lý do, gửi rồi thêm minh chứng nếu cần. Chọn Đổi hàng sẽ hiện danh sách thay thế ngang giá. Hoàn tiền không cần hàng thay thế.
2. CSKH mở Đổi trả AURELIA. Có thể yêu cầu bổ sung, từ chối kèm lý do hoặc duyệt. Nếu đổi, thủ kho xác nhận trừ tồn rồi xác nhận đóng gói. Chỉ giảm tồn SKU nháp một lần. Nếu thiếu hàng, yêu cầu chuyển sang Không thực hiện được.
3. Nếu hoàn, CSKH chọn COD và nhập mã giả lập, hoặc thử online thành công, thất bại hay timeout. Timeout phải đối soát trước. Xác nhận chưa chi mới cho phép chuyển qua mô phỏng thủ công. Mỗi yêu cầu chỉ có một giao dịch.
4. Khách xem kết quả và lũy kế trong lịch sử. Một đơn có 2 đơn vị giá đã giảm 90.000 ₫ có thể đổi 1, hoàn 1. Nếu hoàn cả 2 thì không còn số lượng để đổi. Chỉ dùng một kịch bản cho mỗi bộ dữ liệu. Không thay đổi doanh thu hoặc trạng thái thanh toán WooCommerce khi mô phỏng. Đơn mẫu không thể chi thật qua RMA.

## Đơn thật

COD do nhân viên chuyển khoản bên ngoài và ghi nhận mã chi. Với online, chỉ chọn cổng đã cài, bật và hỗ trợ hoàn tiền WooCommerce. Kiểm thử sandbox của cổng trước. Quản trị xác nhận bật cổng trong Cài đặt. CSKH kiểm tra số tiền, phương thức, mã giao dịch và nhập mã RMA hiển thị khi chi. Cổng phải khớp đơn gốc. Lỗi cổng được giữ chờ đối soát. Kiểm tra kết quả trực tiếp tại cổng. Tránh hoàn song song từ dashboard cổng hoặc WooCommerce. Không tự động nhận webhook riêng của từng nhà cung cấp.

Hoàn dựa trên giá trị dòng đã trả, theo số lượng và thuế của đơn, không tự hoàn phí vận chuyển. WooCommerce ghi sổ từng khoản trên đơn thật. Đơn hoàn một phần vẫn có thể ở Completed. Không tự nhập lại kho hàng trả. Đổi hàng không tự thu hoặc trả tiền chênh lệch. Thông báo trong trang tài khoản. REST dành cho local hoặc staging có cấu hình, chi tự động chỉ dùng giao diện quản trị.

## Kiểm thử

Kiểm tra trên bản sao local với cổng giả. Kết quả không chứng nhận môi trường ngân hàng, webhook hoặc sandbox của nhà cung cấp. Đối chiếu lại cấu hình và ba phiên trên cloud sau khi triển khai. Trường hợp cần khôi phục, giữ bản sao DB và ZIP cũ. Không quay lại bản cũ để xử lý hồ sơ hoàn mô phỏng vì cách tính số lượng đã sử dụng khác.
# AURELIA RMA 0.3.1 · Minh chứng riêng tư

Chủ yêu cầu mở chi tiết trong Tài khoản, chọn Thay minh chứng hoặc Xóa minh chứng bên cạnh đúng tệp. Chọn tệp mới rồi bấm Lưu tệp thay thế, hoặc bấm Xác nhận xóa. Thay hoặc xóa không tự gửi bổ sung, không gia hạn và không thay đổi trạng thái hồ sơ. Muốn gửi bổ sung, nhập nội dung rồi bấm Gửi bổ sung.

Chỉ áp dụng khi Chờ duyệt hoặc Cần bổ sung thông tin còn hạn. Tối đa 5 tệp, 5 MB mỗi tệp. Nhận JPEG, PNG, PDF khớp loại và đuôi. Thay được khi đủ 5 tệp. Không xóa tệp cũ trước khi thay. Khi thay thành công tệp mới có ID mới. Dùng InnoDB cho bảng files và events để hỗ trợ rollback. Giữ cấu hình thư mục riêng ngoài webroot. Không có bước di chuyển dữ liệu.

## API cho FE cùng website

Dùng phiên đăng nhập chủ yêu cầu và X-WP-Nonce tạo bởi wp_create_nonce('wp_rest'). Các đường dẫn dưới đây ghép sau /wp-json/aurelia/v1/returns/{request_id}/.

| Method | Đường dẫn | Nội dung |
|---|---|---|
| GET | evidence | Liệt kê và trả editable |
| POST | evidence/{file_id}/replace | multipart/form-data, trường evidence |
| DELETE | evidence/{file_id} | Không cần body |

HTTP 200 trả request_id, editable và files. Luôn dùng danh sách mới trả về, không giữ ID cũ. 401/403 khi thiếu xác thực hoặc nonce sai, 404 nếu không phải chủ hồ sơ, 409 khi hồ sơ khóa hoặc tệp không hợp lệ. Không trả đường dẫn kho. Các API quản trị và thanh toán vẫn giới hạn như bản 0.3.0. Thêm tệp trên cloud qua form Tải minh chứng sẵn có.

