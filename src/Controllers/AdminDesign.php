<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Db;
use App\Design;
use App\Settings;
use App\TextRender;

/**
 * Admin › Sản phẩm & giá (giai đoạn 7, SPEC 5–7, 13.4): kiểu polaroid, bố cục collage, hình dạng sticker.
 * Khổ collage và cỡ sticker sửa ở bảng "Khổ & giá" chung. Gọi từ AdminCatalog::saveCatalog (đã kiểm chủ tiệm + CSRF).
 */
final class AdminDesign
{
    public const FONT_LABELS = ['hand' => 'Viết tay (Pangolin)', 'sans' => 'Đơn giản (Noto Sans)', 'serif' => 'Cổ điển (Noto Serif)'];
    public const SHAPE_LABELS = ['rect' => 'Vuông góc (vuông / chữ nhật)', 'rounded' => 'Bo góc', 'circle' => 'Tròn (bầu dục với cỡ chữ nhật)'];

    private static function dec(mixed $v): ?float
    {
        $v = str_replace(',', '.', trim((string) $v));
        return is_numeric($v) ? (float) $v : null;
    }

    /**
     * Kiểu polaroid: khổ product_type = polaroid; thông số (viền, màu, phông, cỡ chữ, số ký tự) trong cột spec.
     * @return list<string> lỗi (dòng lỗi không được lưu)
     */
    public static function savePolaroids(array $rows): array
    {
        $errors = [];
        foreach ($rows as $sid => $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = mb_substr(trim((string) ($row['name'] ?? '')), 0, 40);
            if ($sid === 'new' && $name === '') {
                continue;
            }
            $label = $name !== '' ? $name : ('kiểu #' . $sid);
            $w = self::dec($row['w'] ?? '');
            $h = self::dec($row['h'] ?? '');
            $b = array_map(fn ($k) => self::dec($row['b' . $k] ?? ''), ['l', 't', 'r', 'b']);
            $price = AdminCatalog::money((string) ($row['price'] ?? ''));
            $fontMm = self::dec($row['font_mm'] ?? '');
            $max = (int) ($row['max_chars'] ?? -1);
            $fonts = array_values(array_intersect(TextRender::FACES, (array) ($row['fonts'] ?? [])));
            $font = (string) ($row['font'] ?? '');
            $color = Design::color($row['color'] ?? '', '');
            $text = Design::color($row['text'] ?? '', '');
            $why = match (true) {
                $name === '' => 'tên không được trống',
                $w === null || $h === null || $w < 30 || $h < 30 || $w > 210 || $h > 297 => 'kích thước thẻ từ 30 mm, không lớn hơn A4 (210×297)',
                in_array(null, $b, true) || min($b) < 0 => 'viền mỗi cạnh là số mm, không âm',
                $w - $b[0] - $b[2] < 10 || $h - $b[1] - $b[3] < 10 => 'vùng ảnh (thẻ trừ viền) phải từ 10 mm mỗi chiều',
                $price === null || $price < 1 => 'giá không hợp lệ',
                $fontMm === null || $fontMm < 2 || $fontMm > 15 => 'cỡ chữ chú thích từ 2 đến 15 mm',
                $max < 0 || $max > 80 => 'số ký tự chú thích từ 0 (không cho chú thích) đến 80',
                $fonts === [] => 'chọn ít nhất một kiểu chữ',
                !in_array($font, $fonts, true) => 'kiểu chữ mặc định phải nằm trong các kiểu chữ cho chọn',
                $color === '' || $text === '' => 'màu viết dạng #ffffff',
                default => null,
            };
            if ($why !== null) {
                $errors[] = $label . ': ' . $why . '.';
                continue;
            }
            $spec = (string) json_encode(['border' => $b, 'color' => $color, 'text' => $text, 'font' => $font, 'fonts' => $fonts,
                'font_mm' => $fontMm, 'max_chars' => $max]);
            $names = AdminCatalog::namesOf($row['names'] ?? []);
            $names = $names ? json_encode($names, JSON_UNESCAPED_UNICODE) : null;
            if ($sid === 'new') {
                Db::insert('sizes', [
                    'product_type' => 'polaroid', 'name' => $name, 'names' => $names, 'w_mm' => (int) round($w), 'h_mm' => (int) round($h), 'media_id' => 1,
                    'spec' => $spec, 'price' => $price, 'enabled' => 1, 'sort' => (int) Db::value('SELECT COALESCE(MAX(sort),0)+1 FROM sizes'),
                ]);
            } else {
                Db::run("UPDATE sizes SET name = ?, names = ?, w_mm = ?, h_mm = ?, spec = ?, price = ?, enabled = ?, sort = ? WHERE id = ? AND product_type = 'polaroid'",
                    [$name, $names, (int) round($w), (int) round($h), $spec, $price, !empty($row['enabled']) ? 1 : 0, (int) ($row['sort'] ?? 0), (int) $sid]);
            }
        }
        return $errors;
    }

    /**
     * Bố cục collage (bảng layouts): ô theo % khổ, dạng JSON [[x, y, rộng, cao], …]. Bố cục sai không được lưu.
     * @return list<string>
     */
    public static function saveLayouts(array $rows): array
    {
        $errors = [];
        foreach ($rows as $lid => $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = mb_substr(trim((string) ($row['name'] ?? '')), 0, 60);
            if ($lid === 'new' && $name === '') {
                continue;
            }
            $label = $name !== '' ? $name : ('bố cục #' . $lid);
            $cells = Design::layoutCells(trim((string) ($row['cells'] ?? '')));
            if ($name === '') {
                $errors[] = $label . ': tên không được trống.';
                continue;
            }
            if ($cells === null) {
                $errors[] = $label . ': ô viết dạng [[x, y, rộng, cao], …] theo % khổ (0–100), 1–' . Design::CELLS_MAX . ' ô, mỗi cạnh ≥ 5 %, không chồng nhau.';
                continue;
            }
            $names = AdminCatalog::namesOf($row['names'] ?? []);
            $names = $names ? json_encode($names, JSON_UNESCAPED_UNICODE) : null;
            if ($lid === 'new') {
                Db::insert('layouts', ['name' => $name, 'names' => $names, 'cells' => json_encode($cells), 'enabled' => 1,
                    'sort' => (int) Db::value('SELECT COALESCE(MAX(sort),0)+1 FROM layouts')]);
            } else {
                Db::run('UPDATE layouts SET name = ?, names = ?, cells = ?, enabled = ?, sort = ? WHERE id = ?',
                    [$name, $names, json_encode($cells), !empty($row['enabled']) ? 1 : 0, (int) ($row['sort'] ?? 0), (int) $lid]);
            }
        }
        if (Design::layouts() === []) {
            $errors[] = 'Cảnh báo: không còn bố cục collage nào đang bật — khách sẽ không tạo được collage.';
        }
        return $errors;
    }

    /** Hình dạng sticker cho khách chọn (cài đặt sticker_shapes). @return list<string> */
    public static function saveStickers(array $in): array
    {
        $on = array_values(array_intersect(Design::SHAPES, (array) ($in['shapes'] ?? [])));
        if ($on === []) {
            return ['Chọn ít nhất một hình dạng sticker.'];
        }
        Settings::set('sticker_shapes', implode(',', $on));
        return [];
    }
}
