<?php
declare(strict_types=1);

namespace App;

use PDO;

/**
 * Dữ liệu mặc định của danh mục (SPEC 1). Mọi hàm chạy lại được: chỉ thêm thứ còn thiếu, không ghi đè thứ chủ tiệm đã sửa.
 * Gọi từ migration 0005 và từ test (fresh_db). Giai đoạn sau muốn thêm dữ liệu mặc định thì thêm hàm mới
 * ở đây và gọi trong một migration mới.
 */
final class Seed
{
    /** Loại sản phẩm (mọi loại đã có luồng đặt từ giai đoạn 7 nên bật sẵn; chủ tiệm tắt được trong Sản phẩm & giá). */
    public const PRODUCT_TYPES = [
        ['print', 'In ảnh', ['en' => 'Photo prints', 'zh' => '照片冲印', 'ru' => 'Печать фото', 'ko' => '사진 인화'], 1, 1],
        ['id_photo', 'Ảnh thẻ', ['en' => 'ID photos', 'zh' => '证件照', 'ru' => 'Фото на документы', 'ko' => '증명사진'], 1, 2],
        ['polaroid', 'Ảnh kiểu Polaroid', ['en' => 'Polaroid-style prints', 'zh' => '拍立得风格照片', 'ru' => 'Фото в стиле полароид', 'ko' => '폴라로이드 스타일 사진'], 1, 3],
        ['collage', 'Ghép nhiều ảnh', ['en' => 'Photo collage', 'zh' => '拼贴照片', 'ru' => 'Коллаж', 'ko' => '콜라주'], 1, 4],
        ['sticker', 'Sticker / decal ảnh', ['en' => 'Photo stickers', 'zh' => '照片贴纸', 'ru' => 'Фотонаклейки', 'ko' => '사진 스티커'], 1, 5],
    ];

    public static function defaults(PDO $pdo): void
    {
        self::productTypes($pdo);
        self::media($pdo);
        self::laminateAddon($pdo);
        self::tiers($pdo);
        self::settings($pdo);
        if (Schema::hasTable($pdo, 'printers')) {
            self::printer($pdo);
        }
        if (Schema::hasColumn($pdo, 'zones', 'names')) {
            self::translations($pdo);
        }
        self::idPresets($pdo);
        self::designs($pdo);
    }

    /** Tên khu vực giao mặc định (database/seed.sql) bằng 4 ngôn ngữ còn lại. */
    public const ZONE_NAMES = [
        'Trung tâm thành phố' => ['en' => 'City centre', 'zh' => '市中心', 'ru' => 'Центр города', 'ko' => '시내 중심'],
        'Bắc sông Cái, phía Nam thành phố' => ['en' => 'North of the Cai River, south of the city', 'zh' => '盖河以北、城南', 'ru' => 'Север реки Кай, юг города', 'ko' => '까이강 북쪽, 시 남부'],
        'Diên Khánh, Cam Lâm' => ['en' => 'Dien Khanh, Cam Lam', 'zh' => '延庆、甘林', 'ru' => 'Зьенкхань, Камлам', 'ko' => '디엔칸, 깜람'],
    ];

    /** Mô tả ngắn của loại sản phẩm (SPEC 11: mô tả sản phẩm đủ 5 ngôn ngữ). */
    public const PRODUCT_DESCS = [
        'print' => ['vi' => 'In ảnh từ điện thoại trên giấy ảnh bóng, mực 6 màu, lấy trong ngày.', 'en' => 'Photos from your phone printed on glossy photo paper with 6-colour ink, ready the same day.', 'zh' => '手机照片用6色墨水打印在光面相纸上，当天可取。', 'ru' => 'Печать фото с телефона на глянцевой фотобумаге, 6-цветные чернила, готово в тот же день.', 'ko' => '휴대폰 사진을 6색 잉크로 유광 인화지에 인화, 당일 수령.'],
        'id_photo' => ['vi' => 'Ảnh thẻ đúng cỡ hồ sơ, visa, hộ chiếu, nền trắng hoặc xanh.', 'en' => 'ID photos in the right size for documents, visas and passports, on a white or blue background.', 'zh' => '证件照，符合各类证件、签证、护照尺寸，白底或蓝底。', 'ru' => 'Фото на документы, визу и паспорт нужного размера, белый или голубой фон.', 'ko' => '서류·비자·여권 규격 증명사진, 흰색 또는 파란색 배경.'],
        'polaroid' => ['vi' => 'Ảnh kiểu Polaroid có viền trắng và dòng chú thích.', 'en' => 'Polaroid-style prints with a white frame and a caption.', 'zh' => '拍立得风格照片，白边并可加文字。', 'ru' => 'Фото в стиле полароид с белой рамкой и подписью.', 'ko' => '흰 테두리와 문구가 들어간 폴라로이드 스타일 사진.'],
        'collage' => ['vi' => 'Ghép nhiều ảnh vào một tấm theo bố cục có sẵn.', 'en' => 'Several photos combined on one print using ready-made layouts.', 'zh' => '用现成版式把多张照片拼在一张上。', 'ru' => 'Несколько фото на одном отпечатке по готовым шаблонам.', 'ko' => '준비된 레이아웃으로 여러 사진을 한 장에.'],
        'sticker' => ['vi' => 'Sticker ảnh in trên decal, cắt tròn, vuông hoặc theo hình.', 'en' => 'Photo stickers printed on vinyl, cut round, square or to shape.', 'zh' => '照片贴纸，印在不干胶上，可切圆形、方形或异形。', 'ru' => 'Фотонаклейки на виниле: круглые, квадратные или по контуру.', 'ko' => '데칼에 인쇄한 사진 스티커, 원형·사각·모양 컷.'],
    ];

    /** Bản dịch mặc định (giai đoạn 5). Chỉ điền ô còn trống, không ghi đè thứ chủ tiệm đã sửa. */
    public static function translations(PDO $pdo): void
    {
        $st = $pdo->prepare('UPDATE zones SET names = ? WHERE name = ? AND (names IS NULL OR names = \'\')');
        foreach (self::ZONE_NAMES as $vi => $names) {
            $st->execute([json_encode($names, JSON_UNESCAPED_UNICODE), $vi]);
        }
        if (Schema::hasColumn($pdo, 'product_types', 'descs')) {
            $st = $pdo->prepare('UPDATE product_types SET descs = ? WHERE code = ? AND (descs IS NULL OR descs = \'\')');
            foreach (self::PRODUCT_DESCS as $code => $d) {
                $st->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $code]);
            }
        }
    }

    public static function productTypes(PDO $pdo): void
    {
        $st = $pdo->prepare('INSERT IGNORE INTO product_types (code, name, names, enabled, sort) VALUES (?, ?, ?, ?, ?)');
        foreach (self::PRODUCT_TYPES as [$code, $name, $names, $enabled, $sort]) {
            $st->execute([$code, $name, json_encode($names, JSON_UNESCAPED_UNICODE), $enabled, $sort]);
        }
    }

    public static function media(PDO $pdo): void
    {
        $st = $pdo->prepare('INSERT IGNORE INTO media (id, name, sheet_w_mm, sheet_h_mm, cost_per_sheet, stock, warn_at, enabled, sort) VALUES (?, ?, 210, 297, ?, 0, ?, 1, ?)');
        $st->execute([1, 'Giấy ảnh bóng A4', 3000, 20, 1]);
        $st->execute([2, 'Decal in phun A4', 4000, 10, 2]);
    }

    /** "Ép plastic" lấy giá từ cài đặt laminate_price của v1 (nếu còn), áp dụng cho print và id_photo. */
    public static function laminateAddon(PDO $pdo): void
    {
        $exists = $pdo->query("SELECT COUNT(*) FROM addons WHERE code = 'laminate'")->fetchColumn();
        if ((int) $exists > 0) {
            return;
        }
        $price = $pdo->query("SELECT v FROM settings WHERE k = 'laminate_price'")->fetchColumn();
        $price = ($price !== false && ctype_digit((string) $price)) ? (int) $price : 2000;
        $names = ['en' => 'Waterproof lamination', 'zh' => '防水过塑', 'ru' => 'Ламинирование', 'ko' => '방수 코팅'];
        $pdo->prepare("INSERT IGNORE INTO addons (code, name, names, price, product_types, size_ids, consumable, enabled, sort)
                       VALUES ('laminate', 'Ép plastic', ?, ?, 'print,id_photo', '', 'laminate_pouch', 1, 1)")
            ->execute([json_encode($names, JSON_UNESCAPED_UNICODE), $price]);
    }

    /**
     * Giá bậc mặc định cho khổ 10×15 (SPEC 1.5): từ 20 tấm giảm 10%, từ 50 tấm giảm 20%, làm tròn 500 ₫.
     * Chỉ nạp khi chưa có bậc giá nào (chủ tiệm đã xoá hết bậc thì cũng không nạp lại vì bảng giá đã từng có).
     */
    public static function tiers(PDO $pdo): void
    {
        if ((int) $pdo->query('SELECT COUNT(*) FROM price_tiers')->fetchColumn() > 0) {
            return;
        }
        if ((int) $pdo->query("SELECT COUNT(*) FROM settings WHERE k = 'tiers_seeded'")->fetchColumn() > 0) {
            return;
        }
        $row = $pdo->query('SELECT id, price FROM sizes WHERE w_mm = 100 AND h_mm = 150 ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $st = $pdo->prepare('INSERT IGNORE INTO price_tiers (size_id, min_qty, price) VALUES (?, ?, ?)');
            foreach ([20 => 0.9, 50 => 0.8] as $min => $k) {
                $st->execute([(int) $row['id'], $min, self::round500((int) $row['price'] * $k)]);
            }
        }
        $pdo->exec("INSERT IGNORE INTO settings (k, v) VALUES ('tiers_seeded', '1')");
    }

    /**
     * Máy in mặc định (SPEC 8.1) khi chưa có máy nào: lấy thông số ghép khổ từ cài đặt imp_*_mm của giai đoạn 2.
     * Không lề bật sẵn (Epson L8050 in không lề được).
     */
    public static function printer(PDO $pdo): void
    {
        if ((int) $pdo->query('SELECT COUNT(*) FROM printers')->fetchColumn() > 0) {
            return;
        }
        $get = function (string $k, float $def) use ($pdo): float {
            $st = $pdo->prepare('SELECT v FROM settings WHERE k = ?');
            $st->execute([$k]);
            $v = $st->fetchColumn();
            return is_numeric($v) ? (float) $v : $def;
        };
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO printers (name, is_default, margin_mm, label_mm, gap_mm, bleed_mm, borderless, created_at, updated_at)
                       VALUES (?, 1, ?, ?, ?, ?, 1, ?, ?)')
            ->execute(['Epson L8050', $get('imp_margin_mm', 3), $get('imp_label_mm', 5), $get('imp_gap_mm', 2), $get('imp_bleed_mm', 1), $now, $now]);
    }

    /** Lưu ý mẫu ảnh thẻ dùng chung (5 ngôn ngữ). */
    private const ID_NOTES = [
        'doc' => ['vi' => 'Ảnh hồ sơ, giấy tờ thông dụng. Nhìn thẳng, không đeo kính râm, không đội mũ.', 'en' => 'For common documents and applications. Look straight ahead, no sunglasses, no hat.', 'zh' => '用于常见证件和资料。正视镜头，不戴墨镜，不戴帽子。', 'ru' => 'Для обычных документов и анкет. Смотрите прямо, без солнцезащитных очков и головного убора.', 'ko' => '일반 서류·신청서용. 정면을 보고, 선글라스와 모자는 벗어 주세요.'],
        'passport' => ['vi' => 'Nền trắng, nhìn thẳng, không đeo kính, để lộ rõ hai tai và trán.', 'en' => 'White background, look straight ahead, no glasses, ears and forehead clearly visible.', 'zh' => '白色背景，正视镜头，不戴眼镜，露出双耳和额头。', 'ru' => 'Белый фон, смотрите прямо, без очков, уши и лоб открыты.', 'ko' => '흰색 배경, 정면 응시, 안경 착용 불가, 양쪽 귀와 이마가 보이게.'],
        'visa' => ['vi' => 'Theo kích thước visa thông dụng. Nền sáng, nhìn thẳng, biểu cảm tự nhiên, miệng khép.', 'en' => 'Common visa size. Light background, look straight ahead, neutral expression, mouth closed.', 'zh' => '常用签证尺寸。浅色背景，正视镜头，表情自然，嘴巴闭合。', 'ru' => 'Стандартный размер для визы. Светлый фон, смотрите прямо, нейтральное выражение, рот закрыт.', 'ko' => '일반 비자 규격. 밝은 배경, 정면 응시, 자연스러운 표정, 입을 다문 상태.'],
    ];

    /**
     * Mẫu ảnh thẻ mặc định (SPEC 4). Thông số lấy theo quy định thông dụng tại thời điểm viết; mọi mẫu có "checked": false
     * để admin hiện nhãn "Cần chủ tiệm kiểm tra thông số". Chỉ nạp một lần (cài đặt id_presets_seeded).
     * Mỗi mẫu: [tên, tên 4 ngôn ngữ, rộng, cao, giá/bộ, tấm/bộ, tỉ lệ đầu, khoảng đỉnh đầu (mm), màu nền, lưu ý].
     */
    public const ID_PRESETS = [
        ['Ảnh thẻ 3×4', ['en' => 'ID photo 3×4 cm', 'zh' => '证件照 3×4', 'ru' => 'Фото 3×4', 'ko' => '증명사진 3×4'], 30, 40, 30000, 8, [0.60, 0.72], [2, 5], ['#ffffff', '#d6e6f5', '#3f7fcf'], 'doc'],
        ['Ảnh thẻ 4×6', ['en' => 'ID photo 4×6 cm', 'zh' => '证件照 4×6', 'ru' => 'Фото 4×6', 'ko' => '증명사진 4×6'], 40, 60, 30000, 6, [0.55, 0.65], [4, 8], ['#ffffff', '#d6e6f5', '#3f7fcf'], 'doc'],
        ['Hộ chiếu VN 4×6', ['en' => 'Vietnam passport 4×6 cm', 'zh' => '越南护照 4×6', 'ru' => 'Паспорт Вьетнама 4×6', 'ko' => '베트남 여권 4×6'], 40, 60, 40000, 4, [0.53, 0.60], [4, 6], ['#ffffff'], 'passport'],
        ['Visa Trung Quốc 33×48', ['en' => 'China visa 33×48 mm', 'zh' => '中国签证 33×48', 'ru' => 'Виза в Китай 33×48', 'ko' => '중국 비자 33×48'], 33, 48, 50000, 4, [0.58, 0.69], [3, 5], ['#ffffff'], 'visa'],
        ['Visa Hàn Quốc 35×45', ['en' => 'Korea visa 35×45 mm', 'zh' => '韩国签证 35×45', 'ru' => 'Виза в Корею 35×45', 'ko' => '한국 비자 35×45'], 35, 45, 50000, 4, [0.62, 0.78], [3, 5], ['#ffffff'], 'visa'],
        ['Visa Nga 35×45', ['en' => 'Russia visa 35×45 mm', 'zh' => '俄罗斯签证 35×45', 'ru' => 'Виза в Россию 35×45', 'ko' => '러시아 비자 35×45'], 35, 45, 50000, 4, [0.70, 0.80], [2, 6], ['#ffffff', '#e8e8e8'], 'visa'],
        ['Visa Schengen 35×45', ['en' => 'Schengen visa 35×45 mm', 'zh' => '申根签证 35×45', 'ru' => 'Шенгенская виза 35×45', 'ko' => '솅겐 비자 35×45'], 35, 45, 50000, 4, [0.70, 0.80], [2, 6], ['#ffffff', '#e8e8e8'], 'visa'],
        ['Visa Nhật 35×45', ['en' => 'Japan visa 35×45 mm', 'zh' => '日本签证 35×45', 'ru' => 'Виза в Японию 35×45', 'ko' => '일본 비자 35×45'], 35, 45, 50000, 4, [0.70, 0.80], [2, 6], ['#ffffff'], 'visa'],
        ['Visa Mỹ 5×5', ['en' => 'US visa 2×2 in (51×51 mm)', 'zh' => '美国签证 51×51', 'ru' => 'Виза в США 51×51', 'ko' => '미국 비자 51×51'], 51, 51, 60000, 2, [0.50, 0.69], [3, 8], ['#ffffff'], 'visa'],
    ];

    public static function idPresets(PDO $pdo): void
    {
        if (!Schema::hasColumn($pdo, 'sizes', 'spec')) {
            return;
        }
        if ((int) $pdo->query("SELECT COUNT(*) FROM settings WHERE k = 'id_presets_seeded'")->fetchColumn() > 0) {
            return;
        }
        $sort = (int) $pdo->query('SELECT COALESCE(MAX(sort), 0) FROM sizes')->fetchColumn();
        $st = $pdo->prepare("INSERT INTO sizes (product_type, name, names, w_mm, h_mm, media_id, spec, price, enabled, sort)
                             VALUES ('id_photo', ?, ?, ?, ?, 1, ?, ?, 1, ?)");
        foreach (self::ID_PRESETS as [$name, $names, $w, $h, $price, $perSet, $head, $top, $bgs, $note]) {
            $spec = ['head' => $head, 'top' => $top, 'bgs' => $bgs, 'per_set' => $perSet, 'notes' => self::ID_NOTES[$note], 'checked' => false];
            $st->execute([$name, json_encode($names, JSON_UNESCAPED_UNICODE), $w, $h, json_encode($spec, JSON_UNESCAPED_UNICODE), $price, ++$sort]);
        }
        $pdo->exec("INSERT IGNORE INTO settings (k, v) VALUES ('id_presets_seeded', '1'), ('id_keep_days', '3')");
    }

    /**
     * Kiểu polaroid mặc định (SPEC 5): [tên, tên 4 ngôn ngữ, rộng, cao, giá, viền trái/trên/phải/dưới (mm), cỡ chữ (mm), số ký tự tối đa].
     * "Vuông cổ điển" 88×107 vùng ảnh 79×79; "Mini" 54×86 vùng ảnh 46×62.
     */
    public const POLAROIDS = [
        ['Polaroid vuông cổ điển', ['en' => 'Classic square', 'zh' => '经典方形', 'ru' => 'Классический квадрат', 'ko' => '클래식 정사각'], 88, 107, 15000, [4.5, 6, 4.5, 22], 6.0, 40],
        ['Polaroid mini', ['en' => 'Mini', 'zh' => '迷你', 'ru' => 'Мини', 'ko' => '미니'], 54, 86, 10000, [4, 6.5, 4, 17.5], 4.5, 28],
    ];

    /** Khổ collage mặc định (SPEC 6: 10×15, 13×18, 15×21, A4) — [tên, rộng, cao, giá]. */
    public const COLLAGE_SIZES = [
        ['Collage 10×15', 100, 150, 15000], ['Collage 13×18', 130, 180, 25000], ['Collage 15×21', 150, 210, 30000], ['Collage A4', 210, 297, 50000],
    ];

    /** Cỡ sticker mặc định (SPEC 7: 3×3, 4×4, 5×5, 5×7 cm) — [tên, rộng, cao, giá]; in trên Decal A4 (chất liệu 2). */
    public const STICKER_SIZES = [['Sticker 3×3', 30, 30, 4000], ['Sticker 4×4', 40, 40, 5000], ['Sticker 5×5', 50, 50, 6000], ['Sticker 5×7', 50, 70, 8000]];

    /**
     * Bố cục collage mặc định (SPEC 6): lưới 2, 3, 4, 6, 9 ô và 4 bố cục không đều. Ô theo % khổ [x, y, rộng, cao].
     * [tên, tên 4 ngôn ngữ, ô].
     */
    public const LAYOUTS = [
        ['Lưới 2 ô', ['en' => '2 tiles', 'zh' => '2格', 'ru' => '2 фото', 'ko' => '2칸'], [[0, 0, 100, 50], [0, 50, 100, 50]]],
        ['Lưới 3 ô', ['en' => '3 tiles', 'zh' => '3格', 'ru' => '3 фото', 'ko' => '3칸'], [[0, 0, 100, 33.333], [0, 33.333, 100, 33.334], [0, 66.667, 100, 33.333]]],
        ['Lưới 4 ô', ['en' => '4 tiles', 'zh' => '4格', 'ru' => '4 фото', 'ko' => '4칸'], [[0, 0, 50, 50], [50, 0, 50, 50], [0, 50, 50, 50], [50, 50, 50, 50]]],
        ['Lưới 6 ô', ['en' => '6 tiles', 'zh' => '6格', 'ru' => '6 фото', 'ko' => '6칸'], [[0, 0, 50, 33.333], [50, 0, 50, 33.333], [0, 33.333, 50, 33.334], [50, 33.333, 50, 33.334], [0, 66.667, 50, 33.333], [50, 66.667, 50, 33.333]]],
        ['Lưới 9 ô', ['en' => '9 tiles', 'zh' => '9格', 'ru' => '9 фото', 'ko' => '9칸'], [[0, 0, 33.333, 33.333], [33.333, 0, 33.334, 33.333], [66.667, 0, 33.333, 33.333], [0, 33.333, 33.333, 33.334], [33.333, 33.333, 33.334, 33.334], [66.667, 33.333, 33.333, 33.334], [0, 66.667, 33.333, 33.333], [33.333, 66.667, 33.334, 33.333], [66.667, 66.667, 33.333, 33.333]]],
        ['1 lớn + 2 nhỏ', ['en' => '1 large + 2 small', 'zh' => '1大2小', 'ru' => '1 большое + 2 малых', 'ko' => '큰 1 + 작은 2'], [[0, 0, 60, 100], [60, 0, 40, 50], [60, 50, 40, 50]]],
        ['1 lớn + 3 nhỏ', ['en' => '1 large + 3 small', 'zh' => '1大3小', 'ru' => '1 большое + 3 малых', 'ko' => '큰 1 + 작은 3'], [[0, 0, 100, 62], [0, 62, 33.333, 38], [33.333, 62, 33.334, 38], [66.667, 62, 33.333, 38]]],
        ['2 trên + 3 dưới', ['en' => '2 on top + 3 below', 'zh' => '上2下3', 'ru' => '2 сверху + 3 снизу', 'ko' => '위 2 + 아래 3'], [[0, 0, 50, 55], [50, 0, 50, 55], [0, 55, 33.333, 45], [33.333, 55, 33.334, 45], [66.667, 55, 33.333, 45]]],
        ['3 nhỏ + 1 lớn', ['en' => '3 small + 1 large', 'zh' => '3小1大', 'ru' => '3 малых + 1 большое', 'ko' => '작은 3 + 큰 1'], [[0, 0, 38, 33.333], [0, 33.333, 38, 33.334], [0, 66.667, 38, 33.333], [38, 0, 62, 100]]],
    ];

    /** Polaroid, collage, sticker mặc định (giai đoạn 7). Chỉ nạp một lần (cài đặt design_seeded). */
    public static function designs(PDO $pdo): void
    {
        if (!Schema::hasTable($pdo, 'layouts') || !Schema::hasColumn($pdo, 'sizes', 'spec')) {
            return;
        }
        if ((int) $pdo->query("SELECT COUNT(*) FROM settings WHERE k = 'design_seeded'")->fetchColumn() > 0) {
            return;
        }
        $sort = (int) $pdo->query('SELECT COALESCE(MAX(sort), 0) FROM sizes')->fetchColumn();
        $st = $pdo->prepare('INSERT INTO sizes (product_type, name, names, w_mm, h_mm, media_id, spec, price, enabled, sort) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?)');
        foreach (self::POLAROIDS as [$name, $names, $w, $h, $price, $border, $font, $max]) {
            $spec = ['border' => $border, 'color' => '#ffffff', 'text' => '#333333', 'font' => 'hand', 'fonts' => ['hand', 'sans', 'serif'], 'font_mm' => $font, 'max_chars' => $max];
            $st->execute(['polaroid', $name, json_encode($names, JSON_UNESCAPED_UNICODE), $w, $h, 1, json_encode($spec), $price, ++$sort]);
        }
        $tr = fn (string $vi, array $words): string => (string) json_encode(array_map(fn ($w) => $w . ' ' . trim(strstr($vi, ' ') ?: ''), $words), JSON_UNESCAPED_UNICODE);
        foreach (self::COLLAGE_SIZES as [$name, $w, $h, $price]) {
            $st->execute(['collage', $name, $tr($name, ['en' => 'Collage', 'zh' => '拼贴', 'ru' => 'Коллаж', 'ko' => '콜라주']), $w, $h, 1, null, $price, ++$sort]);
        }
        foreach (self::STICKER_SIZES as [$name, $w, $h, $price]) {
            $st->execute(['sticker', $name, $tr($name, ['en' => 'Sticker', 'zh' => '贴纸', 'ru' => 'Наклейка', 'ko' => '스티커']), $w, $h, 2, null, $price, ++$sort]);
        }
        $lt = $pdo->prepare('INSERT INTO layouts (name, names, cells, enabled, sort) VALUES (?, ?, ?, 1, ?)');
        foreach (self::LAYOUTS as $i => [$name, $names, $cells]) {
            $lt->execute([$name, json_encode($names, JSON_UNESCAPED_UNICODE), json_encode($cells), $i + 1]);
        }
        $pdo->exec("INSERT IGNORE INTO settings (k, v) VALUES ('design_seeded', '1'), ('sticker_shapes', 'rect,rounded,circle')");
    }

    public static function round500(float $v): int
    {
        return (int) (round($v / 500) * 500);
    }

    /** Cài đặt mới của giai đoạn 2. Công suất cũ theo tấm (daily_cap) được đổi sang tờ A4 (≈ 3 tấm 10×15 mỗi tờ). */
    public static function settings(PDO $pdo): void
    {
        $oldCap = $pdo->query("SELECT v FROM settings WHERE k = 'daily_cap'")->fetchColumn();
        $capSheets = ($oldCap !== false && ctype_digit((string) $oldCap) && (int) $oldCap > 0) ? (string) max(1, (int) ceil((int) $oldCap / 3)) : '100';
        $def = $pdo->query('SELECT id FROM sizes WHERE w_mm = 100 AND h_mm = 150 ORDER BY id LIMIT 1')->fetchColumn();
        $new = [
            'daily_cap_sheets' => $capSheets,
            'lead_per_sheet' => '2',
            'default_size_id' => $def !== false ? (string) $def : '',
            'imp_margin_mm' => '3',
            'imp_label_mm' => '5',
            'imp_gap_mm' => '2',
            'imp_bleed_mm' => '1',
            'review_url' => '',
        ];
        $st = $pdo->prepare('INSERT IGNORE INTO settings (k, v) VALUES (?, ?)');
        foreach ($new as $k => $v) {
            $st->execute([$k, $v]);
        }
        // Giới hạn ảnh mỗi đơn mặc định của bản mới là 200 (SPEC 3.1); giữ nguyên nếu chủ tiệm đã đổi khác 100.
        $pdo->exec("UPDATE settings SET v = '200' WHERE k = 'max_photos' AND v = '100'");
    }
}
