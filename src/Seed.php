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
    /** Loại sản phẩm. Chỉ "print" bật sẵn; các loại khác bật được khi đã làm xong (Catalog::IMPLEMENTED). */
    public const PRODUCT_TYPES = [
        ['print', 'In ảnh', ['en' => 'Photo prints', 'zh' => '照片冲印', 'ru' => 'Печать фото', 'ko' => '사진 인화'], 1, 1],
        ['id_photo', 'Ảnh thẻ', ['en' => 'ID photos', 'zh' => '证件照', 'ru' => 'Фото на документы', 'ko' => '증명사진'], 0, 2],
        ['polaroid', 'Ảnh kiểu Polaroid', ['en' => 'Polaroid-style prints', 'zh' => '拍立得风格照片', 'ru' => 'Фото в стиле полароид', 'ko' => '폴라로이드 스타일 사진'], 0, 3],
        ['collage', 'Ghép nhiều ảnh', ['en' => 'Photo collage', 'zh' => '拼贴照片', 'ru' => 'Коллаж', 'ko' => '콜라주'], 0, 4],
        ['sticker', 'Sticker / decal ảnh', ['en' => 'Photo stickers', 'zh' => '照片贴纸', 'ru' => 'Фотонаклейки', 'ko' => '사진 스티커'], 0, 5],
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
