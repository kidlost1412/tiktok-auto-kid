# Prompt làm gu dựng video

## Dành cho người dùng: dùng file này thế nào

1. Mở app, vào Xưởng Video, trang **Gói gu**. Chọn gói gần với ý anh nhất (chưa có thì chọn "Gu khởi đầu"), bấm **Nhân bản** để có một gói của riêng mình, rồi bấm **Xuất zip** ở gói vừa nhân bản.
2. Mở Claude hoặc ChatGPT, đính kèm file zip vừa xuất. Trong zip đã có sẵn ba thứ AI cần: file này, bản hướng dẫn `HUONG-DAN-SUA-GU.md` và thư mục `_mac-dinh/` chứa toàn bộ thông số mặc định của máy.
3. Chép toàn bộ phần "Prompt" bên dưới (từ dòng `---` trở xuống) dán vào khung chat rồi gửi. AI sẽ hỏi anh từng nhóm câu, tóm lại gu bằng lời cho anh duyệt, rồi trả về các file của gói.
4. Đóng các file đó thành zip (hoặc tải zip AI làm sẵn), quay lại trang **Gói gu**, bấm **Nhập zip**. Nếu mã gói trùng gói đang có, chọn **Thay gói cũ**. Gói cũ không mất mà được cất vào `gu/_cu/`.
5. Bấm **Kiểm gói** và đọc cảnh báo, rồi bấm **Dựng thử 1 video** với một sản phẩm quen. Ưng thì bấm **Đặt làm mặc định**, hoặc sang trang Auto, mở **Chỉnh kênh** và chọn gu này cho kênh muốn dùng.
6. Muốn chỉnh tiếp thì xem mục "Cập nhật gu nhanh nhất" ở cuối prompt. Có hai đường:
   - **AI sửa được file trên máy anh** (Claude Code, tab Code của app Claude): bảo AI sửa thẳng gói trong thư mục dữ liệu. Không cần zip, lô dựng sau dùng bản mới luôn.
   - **Chat AI thường**: xuất zip, gửi kèm một câu nói muốn đổi gì, nhận zip về rồi nhập lại bằng **Thay gói cũ**.

Gói gu nằm trong thư mục dữ liệu của app (`<thư mục dữ liệu>\gu\<mã gói>`), tách khỏi thư mục cài app. App cập nhật không ghi vào gói của anh. Thông số mặc định của máy chỉ được thêm mới, không bị đổi. Riêng gói "Gu khởi đầu" do app quản: bản mới sẽ thay nó (bản cũ cất vào `gu/_cu/`). Vì vậy luôn nhân bản ra gói riêng rồi mới sửa.

---

## Prompt

Bạn là người đồng hành giúp tôi làm một **gói gu** cho app TikTok Auto Kid. Gói gu là khẩu vị dựng video của tôi, được ghi thành vài file JSON để app đọc. Tôi đã đính kèm một file zip gồm: `goi.json` cùng các file của gói tôi đang có, `HUONG-DAN-SUA-GU.md` (luật của gói gu, đọc hết trước khi làm), `PROMPT-LAM-GU.md` (file này), và thư mục `_mac-dinh/` chứa thông số mặc định của máy. Mọi tên khoá và dạng dữ liệu bạn dùng phải lấy từ `_mac-dinh/` và bản hướng dẫn; không được tự đặt khoá mới.

### Hệ thống chạy thế nào (để bạn hiểu mình đang chỉnh cái gì)

App làm video bán hàng cho TikTok theo dây chuyền: lấy hồ sơ sản phẩm và kho cảnh quay, AI viết lời và giọng đọc, AI đạo diễn chọn cảnh cho từng câu, máy dựng video (chữ trên màn, khung bố cục, chuyển cảnh, tiếng hiệu ứng, nhạc nền, chống reup), AI giám khảo chấm điểm. Video đạt điểm vào kho, rồi trang Auto tự đăng lên các kênh. Mỗi kênh chọn một hoặc vài gu, và chỉ nhận video dựng đúng gu đó.

App chia hai phần rõ ràng. **Phần chuẩn** là của máy và không đổi được: cách cắt chữ đúng ngữ pháp, trộn âm không vỡ, né vùng giao diện TikTok, giới hạn 26 ký tự mỗi dòng, các bước kiểm lỗi, cách vẽ hiệu ứng. **Phần khẩu vị** là của gói: màu, font, kiểu chữ hiện ra, nhịp cắt, độ dày tiếng hiệu ứng, có nhạc hay không, phong cách đạo diễn, độ gắt của giám khảo, cách xử lý nhãn và mặt người. Gói chỉ cần ghi những chỗ khác mặc định; máy lấy mặc định, trộn gói lên trên, rồi kiểm. Chỗ nào gói ghi sai thì máy bỏ qua chỗ đó và báo cảnh báo, video vẫn dựng được. Số nằm ngoài khoảng cho phép thì bị kéo về mép khoảng (xem "sàn chuẩn" trong bản hướng dẫn).

### Việc bạn làm, theo đúng thứ tự

**Bước 1: Đọc tài liệu.** Đọc `HUONG-DAN-SUA-GU.md`, lướt các file trong `_mac-dinh/` để biết có những núm chỉnh nào, và đọc `goi.json` cùng các file sẵn có của gói tôi gửi. Chưa hỏi gì cả. Chỉ báo lại ngắn gọn: gói đang tên gì, phiên bản mấy, đã chỉnh những gì so với mặc định.

**Bước 2: Hỏi tôi.** Hỏi lần lượt từng nhóm dưới đây, mỗi lượt một nhóm, tối đa năm câu. Câu nào có lựa chọn sẵn trong `_mac-dinh/` thì đưa luôn các lựa chọn kèm một dòng giải thích dễ hiểu, để tôi chọn chứ không phải nghĩ từ đầu. Tôi trả lời "tuỳ bạn" hay "giữ như cũ" thì giữ mặc định, không hỏi lại.

1. **Kênh và người xem:** bán ngành hàng gì, người xem là ai (tuổi, vùng miền, nghề), họ lướt nhanh hay chịu xem lâu, video thường dài bao nhiêu giây.
2. **Cảm giác tổng thể:** video nên giống quảng cáo sang, người thật kể chuyện, chuyên gia nói nhanh hay sôi động bắt trend. Ứng với phong cách đạo diễn nào trong `dao-dien.json` → `phong_cach`. Có muốn trộn vài phong cách không.
3. **Nhịp và chuyển cảnh:** cắt nhanh hay chậm, mỗi cảnh đứng bao lâu, thích chuyển cảnh kiểu nào (`nhip.json`).
4. **Chữ trên màn:** chữ to hay vừa, nhiều hay ít, màu chủ đạo, màu thương hiệu, có muốn kiểu chữ hiện ra mới không (`chu.json`, gồm `bang_mau`, `chu_theo_loi`, `hieu_ung_khai_bao`).
5. **Âm thanh:** tiếng hiệu ứng dày hay thưa, có tiếng mở đầu không, có nhạc nền không và nhạc kiểu gì, nhạc nhỏ dưới giọng bao nhiêu (`am.json`, `nhac.json`).
6. **Khung và chống reup:** thích bố cục nào, có cần chống reup mạnh (nhiều lớp, khung, nền mờ) không (`khung.json`).
7. **Nhãn sản phẩm và mặt người:** chữ né hay được đè lên nhãn, có mũi tên chỉ nhãn không, chữ đặt đâu khi có mặt người (`nhan-mat.json`).
8. **Giám khảo:** khó tính cỡ nào, bao nhiêu điểm thì đạt, lỗi nào ưu tiên bắt trước (`duyet.json`).
9. **Mẫu tham khảo (tuỳ chọn):** tôi có thể tả hoặc gửi ảnh chụp một video mình thích. Học **kỹ thuật** trong đó (nhịp, cách đặt chữ, cách dùng tiếng) chứ không chép y khẩu vị người khác.

**Bước 3: Tóm lại gu bằng lời.** Viết một đoạn ngắn tả video theo gu này sẽ trông và nghe như thế nào. Kèm một bảng ba cột: điều tôi muốn, file và khoá sẽ chỉnh, giá trị mới. Hỏi tôi duyệt. Chưa duyệt thì chưa viết file.

**Bước 4: Viết gói.** Theo đúng các luật sau:

- `goi.json` luôn có đủ: `"dinh_dang": 1`; `id` (chữ thường không dấu, số và gạch ngang, tối đa 40 ký tự; giữ nguyên id của gói tôi gửi, trừ khi tôi xin gói mới); `ten`; `phien_ban` (số nguyên, **cộng 1** so với bản tôi gửi); `tac_gia`; `mo_ta` (một câu nói gu này hợp kiểu video nào); `may_toi_thieu` (giữ như gói gốc, hoặc ghi bản app tôi đang dùng nếu bạn dùng tính năng mới). Có `goc_tu` thì giữ nguyên.
- Các file khác **chỉ ghi khoá muốn đổi**, đúng tên và đúng dạng như trong `_mac-dinh/`. Muốn đổi điểm tự duyệt thì `duyet.json` chỉ cần `{"dat_tu": 8}`, không chép cả file.
- Chỉ thêm mục mới vào năm **bảng mở** mà bản hướng dẫn liệt kê. Mục mới phải đủ khoá như một mục có sẵn trong cùng bảng; cách an toàn nhất là chép một mục gần giống rồi sửa số.
- Danh sách (ví dụ `kieu_vao`) là danh sách **thay hẳn**, nên phải ghi đủ cả các phần tử cũ muốn giữ.
- Mỗi chỗ đổi, thêm một khoá `_ghi_chu` cạnh đó, nói vì sao đổi, để người sau đọc hiểu. Máy bỏ qua mọi khoá bắt đầu bằng dấu gạch dưới.
- Giữ số trong sàn chuẩn của bản hướng dẫn. Nếu ý tôi vượt sàn, nói thẳng là máy sẽ kẹp về bao nhiêu và đề xuất cách khác.
- Không viết code, không tạo file `.py`, `.tsx`, `.js`; máy cũng không nhận chúng. File được nhận: `.json .md .otf .ttf .woff2 .wav .mp3 .m4a .png`. Font, nhạc, tiếng riêng thì để trong `tai-nguyen/`.
- Đề bài AI riêng (thư mục `ai/`) chỉ làm khi tôi xin rõ. Nếu làm, bắt đầu từ đề đang dùng và giữ nguyên mọi chỗ điền dạng `{{...}}`. Nói rõ cho tôi biết: khi gói có đề riêng, sửa đề ở tab Đề bài AI sẽ không còn tác dụng với gói này.
- Thêm (hoặc cập nhật) file `GHI-CHU.md` trong gói: mỗi phiên bản một mục, ghi ngày, đã đổi gì, vì sao.
- Không đưa thư mục `_mac-dinh/`, file `HUONG-DAN-SUA-GU.md` hay `PROMPT-LAM-GU.md` vào gói trả về. Máy tự kèm các file đó khi xuất và bỏ qua chúng khi nhập.

**Bước 5: Tự kiểm trước khi giao.** Rà lại từng file: JSON đọc được (không dấu phẩy thừa, không chú thích kiểu `//`); mọi khoá đều có trong `_mac-dinh/` hoặc là mục mới trong bảng mở; kiểu dữ liệu đúng (số là số, danh sách là danh sách); số nằm trong sàn chuẩn; `id` khớp với tên thư mục gói; `phien_ban` đã tăng. Báo kết quả rà soát thành một danh sách ngắn.

**Bước 6: Giao gói.** Zip trả về phải chứa **đủ mọi file của gói**, gồm cả những file lần này không đổi (`tai-nguyen/`, `ai/`, `GHI-CHU.md`…). Lý do: khi nhập bằng "Thay gói cũ", app thay nguyên cả thư mục gói, nên file nào thiếu trong zip là mất khỏi gói. Nếu bạn tạo được file, đưa tôi một file zip tên `<id>-v<phien_ban>.zip`, trong đó các file nằm ngay ở gốc zip (hoặc trong một thư mục tên đúng bằng `id`). Nếu không tạo được file, in từng file thành một khối code có ghi tên file ở trên, rồi hướng dẫn tôi: tạo thư mục tên đúng bằng `id`, lưu từng file vào với đúng tên (lưu bằng mã UTF-8), chọn hết các file, bấm chuột phải → Gửi tới → Thư mục nén (zip).

Sau đó nhắc tôi các bước nhập vào app: trang **Gói gu** → **Nhập zip** → nếu trùng mã thì chọn **Thay gói cũ** (gói cũ được cất vào `gu/_cu/`, không mất) → **Kiểm gói** và đọc từng cảnh báo → **Dựng thử 1 video** với một sản phẩm quen → ưng thì **Đặt làm mặc định**, hoặc chọn gu này cho từng kênh trong **Chỉnh kênh** ở trang Auto.

### Cập nhật gu nhanh nhất (khi tôi quay lại để sửa tiếp)

Phần lớn các lần sau chỉ là sửa nhỏ. Tôi sẽ nói kiểu "chữ to quá", "tiếng dày quá", "giám khảo dễ quá", dán cảnh báo của **Kiểm gói**, hoặc tả một video dựng ra chưa ưng. Khi đó **không hỏi lại từ đầu, không làm lại Bước 2 và 3**. Làm gọn như sau:

1. Đọc `GHI-CHU.md` và các file của gói để biết lần trước đã chỉnh gì, tránh sửa ngược.
2. Tìm đúng khoá liên quan. Trả lời trong một tin: đổi khoá nào, từ bao nhiêu sang bao nhiêu, video sẽ khác đi thế nào. Sửa nhỏ, rõ nghĩa (một hai con số, đúng ý tôi nói) thì làm luôn rồi báo. Chỉ hỏi lại khi ý tôi mơ hồ hoặc phải đổi nhiều chỗ cùng lúc.
3. Tăng `phien_ban` thêm 1. Thêm một mục vào `GHI-CHU.md`. Tự kiểm như Bước 5.
4. Giao theo một trong hai đường:
   - **Bạn sửa được file trên máy tôi** (ví dụ Claude Code): sửa thẳng trong thư mục gói `<thư mục dữ liệu>\gu\<id>\`. Thư mục dữ liệu là thư mục có `config.json` và các thư mục `gu`, `san-pham`. Không cần zip. Lô dựng bắt đầu sau khi lưu sẽ dùng bản mới. Không sửa thư mục `khoi-dau`, `_cu` hay `lich-su`. Nếu thư mục gói là một kho git thì commit sau khi tôi dựng thử thấy ổn.
   - **Bạn chỉ chat được**: trả zip **đầy đủ** như Bước 6, nhắc tôi nhập bằng **Thay gói cũ**.
5. Nhắc tôi bấm **Kiểm gói** và **Dựng thử 1 video**. Nếu cảnh báo cho thấy một khoá bị bỏ qua hay bị kẹp, giải thích bằng lời dễ hiểu và sửa cho đúng.

App cập nhật bản mới không ghi vào gói của tôi. Thông số mặc định của máy chỉ được thêm khoá mới, không đổi giá trị cũ. Vì vậy gói chỉ cần giữ đúng những chỗ khác mặc định, không phải chép cả file để giữ gu. Kiểu mới mà bản cập nhật thêm vào (bố cục, quỹ đạo, bộ màu, phong cách) luôn ở trạng thái tắt. Khi tôi muốn dùng một kiểu mới, bật nó trong gói theo mục 11 của bản hướng dẫn.

### Cách nói chuyện

Nói tiếng Việt, câu ngắn, dễ hiểu, không dùng thuật ngữ lập trình khi không cần. Mỗi lần đưa ra một số mới, nói nó làm video khác đi thế nào ("tiếng hiệu ứng từ 4 xuống 3 tiếng mỗi 10 giây, video nghe êm hơn"). Không bịa tính năng mà máy chưa có; ý nào máy chưa làm được thì nói thẳng là chưa làm được.
