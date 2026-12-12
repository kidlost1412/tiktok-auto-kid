# Hướng dẫn sửa gói gu

Tài liệu này dành cho người dùng và cho Claude khi cần chỉnh một gói gu mà không làm hỏng video. Đọc hết một lần là đủ; sau đó dùng như sổ tra.

## 1. Gói gu là gì

Gu dựng video (đạo diễn chọn cảnh thế nào, chữ trên màn ra sao, tiếng hiệu ứng dày hay thưa, có nhạc nền không, khung và bố cục, độ gắt của giám khảo) không nằm trong code mà nằm trong một thư mục gọi là gói gu. Mỗi gói là một thư mục `gu/<id>/` trong thư mục dữ liệu của máy. Máy chỉ giữ phần "làm cho chuẩn": cắt chữ đúng ngữ pháp, trộn âm không vỡ, né vùng giao diện TikTok, kiểm lỗi. Mọi thứ thuộc về khẩu vị thì nằm trong gói và sửa được.

Một gói tối thiểu chỉ cần một file `goi.json`. File nào gói không có thì máy dùng mặc định của máy. Chỗ nào gói ghi thì gói thắng, trừ những giới hạn chuẩn ghi ở mục 4.

## 2. Từng file trong gói chứa gì

`goi.json` là lý lịch của gói. Có các khoá: `dinh_dang` (cấu trúc gói, do máy quản, đừng đổi), `id` (mã gói, chữ thường không dấu, số và gạch ngang, phải trùng tên thư mục), `ten` (tên hiển thị), `phien_ban` (số nguyên, tác giả tự quản), `tac_gia`, `mo_ta` (một câu nói gu này hợp kiểu video nào), `may_toi_thieu` (bản app thấp nhất hiểu hết các chỉnh trong gói) và `goc_tu` (gói này nhân bản từ gói nào, máy tự ghi khi nhân bản).

`dao-dien.json` chứa gu đạo diễn và chọn cảnh. Bảng `phong_cach` gom mọi thứ đi theo từng phong cách đạo diễn (câu mô tả chèn vào đề, mật độ tiếng, kiểu chuyển cảnh được phép, thực đơn nhạc). Ngoài ra có độ rộng ứng viên mỗi câu (`ung_vien`), trọng số chấm điểm cảnh (`diem`), chống lặp cảnh (`chong_lap`), các bước sửa sau khi đạo diễn lên bảng dựng (`buoc_sau`), kế hoạch dự phòng khi đạo diễn AI hỏng (`du_phong`), thực đơn cho đạo diễn chọn (`thuc_don`) và cách xử lý người thật xuất hiện trong video (`nguoi`). Số tờ ảnh, cỡ ô, định dạng bảng dựng và cách xin thêm cảnh là của máy.

`cong-thuc.json` chứa công thức dựng và cách xếp khối chữ: danh sách công thức, dạng bài nào hợp công thức nào (`theo_dang`), số khối tối đa, các mốc giờ của hook và đoạn chốt (`moc`), câu chữ thẻ quà (`qua`), kế hoạch dự phòng, độ đa dạng. Hợp đồng dữ liệu của khối, thời lượng khối tối thiểu, xử lý va vùng và giới hạn 26 ký tự mỗi dòng là của máy.

`chu.json` chứa chữ trên màn phần Python: font chính, bảng màu theo bộ (`bang_mau`), khung "Chữ theo lời", từ khoá để tô màu theo nghĩa (từ cảnh báo, từ giá trị, đoạn chốt), cách tô và font của khối chữ lớn, màu nhãn và màu thương hiệu, phụ đề ý. Số liệu nằm trong các file giao diện của Remotion chưa được tách ra gói. Cách cắt cụm theo ngữ pháp, cách đọc số và vùng an toàn là của máy.

`am.json` chứa âm thanh hiệu ứng: mức dB theo từng vai tiếng (`muc_theo_vai`), tối đa bao nhiêu tiếng mỗi video, khoảng cách tối thiểu giữa hai tiếng, bảng luật khối chữ thành tiếng (`luat_khoi`), tiếng mở đầu, tiếng đếm số, tiếng rải, kiểu nhấn (`cach`). Máy luôn giữ phần trộn, hạ nhạc khi có giọng, giới hạn đỉnh và lệch kênh.

`nhac.json` chứa nhạc nền: xác suất có nhạc theo từng khung dựng (0 nghĩa là không bao giờ có nhạc ở khung đó), các nhóm nhạc, nhạc nền thấp hơn giọng bao nhiêu dB (để trống thì theo cài đặt của máy). Chọn bài, điểm bắt đầu, độ dài tối thiểu của bài và cách né giọng là của máy.

`nhip.json` chứa nhịp và chuyển cảnh: phong cách mặc định, bảng nhịp, kiểu chuyển cảnh theo nhịp, tiếng đi kèm chuyển cảnh, số nhát ở khung chữ theo lời, độ dài cảnh trong bảng dựng. Cách vẽ từng kiểu chuyển cảnh và độ dài hiệu ứng là của máy.

`khung.json` chứa khung, bố cục và chống reup: hình học (viền, bo góc, nghiêng, dải chạy, quỹ đạo), trọng số kiểu bố cục khi đạo diễn không chọn, luật trần và sàn, tuỳ chọn chống reup, nền mờ, mặt người nằm ở đâu trong ô, và một dòng mô tả cho từng bố cục để gửi cho đạo diễn AI. Cách dựng lệnh ffmpeg, mask và thuật toán chọn bố cục là của máy.

`nhan-mat.json` chứa chuyện nhãn sản phẩm và mặt người: né hay đè, ngưỡng, chữ nằm ở vị trí nào khi né mặt, mũi tên chỉ nhãn.

`duyet.json` chứa gu của giám khảo: điểm đạt (`nguong_dat`), thứ tự các mục chấm (thứ tự là thứ tự ưu tiên khi chọn ba lỗi nặng nhất), danh sách mục giám khảo AI hỏi (`ai_hoi`) và điểm tự duyệt `dat_tu`. Để `dat_tu` là `null` thì video của gói theo cài đặt Tự duyệt của máy.

Thư mục `ai/` là chỗ ghi đè đề bài AI, xem mục 6. Thư mục `tai-nguyen/` chứa file riêng của gói (font, nhạc, tiếng, mask); thiếu thì máy lấy từ thư viện chung. Thư mục `lich-su/` do máy tự ghi, không sửa và không xuất ra zip.

## 3. Cách máy đọc gói và các lỗi được tha

Máy lấy mặc định của máy, trộn sâu gói lên trên, rồi kiểm. Nên chỉ cần ghi đúng những chỗ muốn đổi, không phải chép cả file. Ví dụ muốn nâng điểm tự duyệt thì `duyet.json` chỉ cần `{"dat_tu": 8}`.

Mọi lỗi trong gói chỉ thành cảnh báo cộng với dùng mặc định cho đúng chỗ đó; một chỗ sai không làm hỏng video. Cụ thể: khoá máy không có sẽ bị bỏ qua và báo; giá trị sai kiểu (ví dụ chữ ở chỗ cần số) bị thay bằng mặc định; file json không đọc được thì cả file đó dùng mặc định; lỗi schema ở khoá nào thì khoá cấp một đó về mặc định. Trang Gu hiện số cảnh báo của từng gói, bấm vào để xem từng dòng, và nên mở xem sau mỗi lần sửa. Gói hỏng `goi.json` (thiếu hoặc sai) thì cả gói không nạp được và lô dựng báo lỗi rõ ràng, máy không lặng lẽ dựng bằng gu khác.

Khoá bắt đầu bằng dấu gạch dưới, như `_ghi_chu`, chỉ để ghi chú và máy bỏ qua. Cứ viết ghi chú cho chính mình hoặc cho người sau.

## 4. Sàn chuẩn: giá trị số bị kẹp

Một số số liệu có khoảng cho phép do máy đặt để video không hỏng. Gói ghi ngoài khoảng thì máy kéo về mép gần nhất và ghi một cảnh báo "sàn chuẩn kéo A thành B". Các khoảng hiện có: mức dB của từng vai tiếng chỉ được lệch quanh mặc định vài dB (tiếng hiệu ứng không được lấn giọng); khoảng cách tối thiểu giữa hai tiếng từ 0,2 đến 0,6 giây; tỉ lệ mặt trong ô từ 30 đến 45 phần trăm chiều cao ô; viền và bo góc không âm; số ứng viên mỗi câu của đạo diễn từ 3 đến 14; điểm đạt và điểm tự duyệt từ 0 đến 10; nhạc luôn thấp hơn giọng ít nhất 6 dB; đoạn chốt dài từ 2 đến 15 giây. Muốn biết chắc một con số có bị kẹp không thì bấm "Kiểm gói" trên trang Gu.

## 5. Sửa gói một cách an toàn

Nguyên tắc là đừng sửa gói khởi đầu mà hãy nhân bản ra một gói riêng (nút Nhân bản trên trang Gu) rồi sửa gói đó. Gói khởi đầu được máy cập nhật khi có bản mới; sửa trực tiếp vào đó thì mất chỗ sửa.

Mỗi lần lưu một chỉnh sửa, tăng `phien_ban` trong `goi.json` thêm 1. Số này được ghi vào từng video, nhờ đó biết video nào dựng bằng bản gu nào. Máy cũng tính một "vân tay" từ nội dung gói: nếu sửa tay mà quên tăng `phien_ban`, vân tay vẫn đổi và trang Gu cho thấy gói đã khác đi.

Quy trình gợi ý khi nhờ Claude sửa: mở gói trong thư mục dữ liệu, sửa đúng file cần sửa, giữ nguyên phần còn lại, tăng `phien_ban`, rồi bấm "Kiểm gói" và đọc cảnh báo; cuối cùng bấm "Dựng thử 1 video" cho một sản phẩm quen để xem kết quả. Nếu gói là một kho git riêng thì commit sau khi dựng thử ổn.

Giữ `id` đúng bằng tên thư mục. Đổi `id` mà không đổi tên thư mục (hoặc ngược lại) thì máy bỏ qua gói đó trong danh sách.

## 6. Bảng mở: thêm kiểu mới

Phần lớn bảng trong gói chỉ cho đổi giá trị của khoá có sẵn. Riêng vài bảng được đánh dấu là bảng mở (trong mặc định của máy có `"_mo": true`), gói được thêm mục mới vào. Hiện có năm bảng: `chu.json` mục `bang_mau` (thêm bộ màu mới, mỗi bộ đủ `warn`, `val`, `res`, `brand`, `dan`); `dao-dien.json` mục `phong_cach` (thêm một phong cách đạo diễn, phải đủ mọi khoá như các phong cách có sẵn); `nhac.json` mục `xac_suat_co_nhac` (thêm khung dựng mới với xác suất riêng); `am.json` mục `cach` (thêm một kiểu nhấn tiếng); `chu.json` mục `hieu_ung_khai_bao` (tự khai báo một kiểu chữ vào, xem mục 6.1). Mục thêm vào phải đúng dạng của các mục có sẵn trong cùng bảng; cách an toàn nhất là chép một mục gần giống rồi sửa số.

Chỗ nào không phải bảng mở mà gói ghi khoá lạ thì khoá đó bị bỏ qua và báo cảnh báo; thêm bố cục, hiệu ứng hay kiểu chuyển cảnh mà máy chưa biết cách vẽ thì không có tác dụng, vì phần vẽ là của máy.

### 6.1. Tự khai báo một kiểu chữ vào (không cần code)

Chữ của khung "Chữ theo lời" hiện ra theo một trong tám kiểu có sẵn (`slam`, `type`, `fade`, `dau`, `nay`, `quet`, `glitch`, `roi`). Gói có thể tự thêm kiểu thứ chín, thứ mười bằng cách mô tả chuyển động bằng JSON: chữ bắt đầu ở trạng thái nào, kết thúc ở trạng thái nào, nhanh hay chậm. Máy lo phần vẽ. Gói không mang mã, chỉ mang mô tả, và máy chỉ hiểu những thuộc tính nằm trong danh sách bên dưới.

Một khai báo nằm trong `chu.json`, mục `hieu_ung_khai_bao`, với tên do anh đặt (chữ thường không dấu, số, gạch dưới, tối đa 24 ký tự, không trùng tám kiểu có sẵn):

- `tung`: chuyển động chạy theo đơn vị nào. `chu` là từng chữ cái, `tu` là từng từ, `dong` là cả từ chính như một khối, `ca_khoi` là cả khối gồm chữ dẫn, từ chính và đuôi (khối chạy từ lúc khối bắt đầu, các kiểu còn lại chạy từ lúc từ chính hiện).
- `tu` và `den`: trạng thái lúc đầu và lúc xong. Mỗi trạng thái là một nhóm thuộc tính: `scale` (phóng to, 0,2 đến 4), `x` và `y` (dời theo px, âm 600 đến 600), `rotate` (xoay theo độ, âm 180 đến 180), `opacity` (độ đậm, 0 đến 1), `blur` (nhoè theo px, 0 đến 40) và `mau` (màu `#RRGGBB`, chỉ ăn vào chữ màu trơn, chữ bóng kim loại hay chữ nhãn dán giữ màu của chúng). Thuộc tính nào chỉ ghi ở một đầu thì đầu kia lấy giá trị đứng yên (phóng 1, dời 0, xoay 0, đậm 1, nhoè 0, màu của khối).
- `giua` (tuỳ chọn): tối đa bốn mốc chen giữa, mỗi mốc có `t` từ 0 đến 1 (không gồm hai đầu, phải tăng dần) cùng các thuộc tính. Dùng để làm chữ phóng quá rồi về, ví dụ mốc `t` 0,6 phóng 1,15.
- `ease`: đường cong chuyển động, ghi theo tên GSAP quen thuộc: `none`, hoặc `<họ>.<chiều>` với họ là `power1`, `power2`, `power3`, `power4`, `expo`, `sine`, `circ`, `back` và chiều là `in`, `out`, `inOut`. Tên khác thì khai báo bị bỏ.
- `dai_s`: số giây một đơn vị chạy từ `tu` sang `den` (0,05 đến 2; mặc định 0,3). `so_le_s`: số giây lệch giữa hai đơn vị liền nhau (0 đến 0,5; mặc định 0).
- `ra` (tuỳ chọn): chuyển động ra cuối khối, `{"den": {...}, "dai_s": 0.2, "ease": "power3.in"}`, chạy trong `dai_s` giây cuối trước khi khối sau cắt vào. Ở đây không dùng `mau`. Không ghi `ra` thì khối bị cắt cứng như các kiểu khác.
- `am` (tuỳ chọn): tiếng đi kèm, `fade` là im lặng (mặc định, an toàn nhất) hoặc `slam` là tiếng đập như chữ đập vào màn.
- `toi_da` (tuỳ chọn): số lần tối đa kiểu này xuất hiện trong một video (1 đến 10; mặc định 2), để kiểu lạ không dày quá.

Khai báo xong thì kiểu đó chưa được dùng. Muốn máy bốc nó, ghi tên vào danh sách kiểu vào của vai chữ trong `chu.json`, mục `chu_theo_loi`, `kieu_vao` (các vai là `brand_so`, `brand`, `nang`, `so`, `warn`, `val`, `res`). Máy bốc ngẫu nhiên trong danh sách như với kiểu có sẵn, vẫn không lặp hai khối liền nhau.

Ví dụ: chữ cảnh báo trồi từ dưới lên từng từ, nhoè rồi nét, nhấn thêm một chút ở mốc giữa:

```json
{
  "hieu_ung_khai_bao": {
    "troi_nay": {
      "tung": "tu",
      "tu":  { "y": 70, "opacity": 0, "blur": 10 },
      "giua": [ { "t": 0.7, "y": -8, "opacity": 1, "blur": 0 } ],
      "den": { "y": 0, "opacity": 1, "blur": 0 },
      "ease": "power3.out",
      "dai_s": 0.4,
      "so_le_s": 0.07,
      "ra": { "den": { "opacity": 0, "blur": 6 }, "dai_s": 0.2 },
      "am": "fade",
      "toi_da": 3
    }
  },
  "chu_theo_loi": {
    "kieu_vao": {
      "warn": ["slam", "fade", "quet", "troi_nay"]
    }
  }
}
```

Lưu ý: danh sách `kieu_vao` là danh sách thay hẳn, nên phải ghi đủ các kiểu cũ muốn giữ, như trong ví dụ. Gói có hai file này đủ để dùng; máy kiểm từng khai báo, chỗ nào sai (thuộc tính lạ, tên ease lạ, mốc `giua` không tăng dần, sai kiểu dữ liệu, tên trùng kiểu có sẵn) thì khai báo đó bị bỏ kèm một dòng cảnh báo trong trang Gói gu, các khai báo còn lại và cả video vẫn dựng bình thường; tên kiểu vào không có thật cũng bị gỡ khỏi danh sách. Số ngoài khoảng cho phép được kẹp về mép khoảng và cũng có cảnh báo. Nếu lúc dựng hình mà khai báo vẫn hỏng (ví dụ file props sửa tay), chữ rơi về kiểu `slam` chứ video không dừng. Hai điểm cần biết: video dùng chữ GSAP vẫn vẽ các khối khai báo bằng bản vẽ thường (bản vẽ GSAP chỉ có tám kiểu cũ), và chữ chỉ giống nhau giữa các lần dựng vì chuyển động tính theo số khung chứ không dùng ngẫu nhiên.

## 7. Ghi đè đề bài AI bằng thư mục `ai/`

Các đề gửi cho AI (đạo diễn, đạo diễn bản Antigravity, giám khảo, sổ tay editor, đề hệ thống) là văn bản. Gói có thể mang đề riêng bằng cách đặt file `ai/<tên>.md`, với tên là `dao-dien`, `dao-dien-agy`, `giam-khao`, `so-tay-editor` hoặc `he-thong`. Khi gói có file này, video của gói dùng đúng đề đó.

Hệ quả cần nhớ: đề trong gói thắng đề trong tab "Đề bài AI". Nếu gói mặc định có `ai/dao-dien.md` thì sửa đề đạo diễn ở tab Đề bài AI không có tác dụng với video của gói này; tab đó hiện thông báo ở đề tương ứng để khỏi nhầm. Muốn sửa thì sửa file trong gói, hoặc xoá file `ai/<tên>.md` để quay về đề của tab Đề bài AI. Đề thiếu một chỗ điền bắt buộc dạng `{{...}}` thì AI không nhận được dữ liệu, nên khi sửa đề phải giữ nguyên các chỗ điền này.

## 8. Những gì chỉ máy làm, gói không đổi được

Gói không đổi được các thứ sau, dù ghi vào file cũng bị bỏ qua hoặc kẹp lại: thuật toán dựng (ffmpeg, mask, chọn bố cục), cách trộn âm, hạ nhạc khi có giọng, giới hạn đỉnh âm lượng, cách cắt cụm chữ theo ngữ pháp, cách đọc số, vùng an toàn của TikTok, hợp đồng dữ liệu của khối chữ, giới hạn 26 ký tự mỗi dòng, định dạng bảng dựng, số tờ ảnh và cỡ ô gửi cho đạo diễn, các bước kiểm lỗi tự động, cách vẽ các hiệu ứng và chuyển cảnh. Mã nguồn `.tsx` và `.py` cũng không nằm trong gói và không bao giờ được nhập từ zip.

## 9. Xuất, nhập và gỡ gói

Xuất zip cho ra một file chứa nội dung gói cùng bản hướng dẫn này, file `PROMPT-LAM-GU.md` (prompt để nhờ Claude hay ChatGPT làm gu) và thư mục `_mac-dinh/` (thông số mặc định của máy, để AI biết tên khoá), không có `.git/` và `lich-su/`. Khi nhập, ba thứ kèm theo này được bỏ qua. Nhập zip chỉ nhận các đuôi `.json .md .otf .ttf .woff2 .wav .mp3 .m4a .png`; file khác bị bỏ qua và được liệt kê cho anh biết. Zip có đường dẫn lạ thì bị từ chối cả file. Nếu mã gói trong zip trùng một gói đang có, máy không ghi đè âm thầm mà hỏi: nhập thành gói mới (đặt mã khác) hay thay gói cũ. Thay thì gói cũ được cất vào `gu/_cu/<id>-<giờ>`. Gói khởi đầu không bao giờ bị thay.

Xoá một gói cũng chỉ là cất vào `gu/_cu/`, muốn lấy lại thì chép thư mục về `gu/` và đặt đúng tên theo `id`. Gói đang là mặc định và gói khởi đầu không xoá được.

## 10. Gói khởi đầu mới

Khi app có bản gói khởi đầu mới hơn bản mà gói của anh nhân bản từ đó (số `phien_ban` trong `goc_tu` nhỏ hơn), trang Gu hiện nhãn "Có gói khởi đầu mới". Đây chỉ là thông tin: máy không tự đổi gì trong gói của anh. Nếu muốn, so hai bản rồi tự lấy phần anh thích sang gói của mình, sau đó tăng `phien_ban`.

## 11. Bản cập nhật app không đổi gu của anh

Gói gu nằm trong thư mục dữ liệu, tách khỏi thư mục cài app, nên cập nhật app không ghi vào gói. Thông số mặc định của máy chỉ được thêm khoá mới, không được đổi giá trị cũ (có test chặn). Riêng gói khởi đầu do app quản và được thay khi có bản mới.

Khi bản cập nhật thêm một **kiểu mới** vào bảng mà máy tự bốc (bố cục trong `khung.json` → `trong_so` và `mo_ta_cho_dao_dien`, quỹ đạo trong `khung.json` → `quy_dao`, bộ màu trong `chu.json` → `bang_mau`, phong cách trong `dao-dien.json` → `phong_cach`), kiểu đó vào ở trạng thái **tắt**, nên video của gói cũ không tự có thêm kiểu lạ. Muốn dùng thì bật trong gói của mình:

- Bố cục mới: trong `khung.json`, ghi trọng số lớn hơn 0 ở `trong_so` (để máy tự chọn) và/hoặc ghi một dòng mô tả ở `mo_ta_cho_dao_dien` (để đạo diễn AI được chọn).
- Quỹ đạo, bộ màu, phong cách mới: ghi `{"<tên kiểu>": {"bat": true}}` vào đúng bảng đó.

Ghi chú phát hành của app sẽ nêu tên các kiểu mới để anh biết mà bật.
