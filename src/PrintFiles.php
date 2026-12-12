<?php
declare(strict_types=1);

namespace App;

/**
 * File in của đơn (SPEC 8.4): các tờ A4 ghép khổ, PDF của cả đơn, PDF từng tờ, ảnh xem trước tờ.
 *
 * Luồng: đơn sang 'paid' → enqueue() → cron chạy runJob() từng phần (lập tờ → dựng ảnh từng tấm → ghi PDF).
 * Admin/agent có thể yêu cầu tạo ngay (build() với khoá theo đơn). Tệp đã tạo được dùng lại;
 * xoá cùng lúc xoá ảnh (Orders::cleanup). Sửa đơn → invalidate() rồi tạo lại.
 *
 * Tệp nằm trong storage/print/<mã số đơn>/:
 *   p<dòng>-<rộng>x<cao>-<tràn trái>-<trên>-<phải>-<dưới>.jpg   ảnh một tấm đúng ô (đơn vị 0,1 mm)
 *   <mã đơn>.pdf          các tờ gốc của đơn
 *   sheet-<id>.pdf / sheet-<id>.png   một tờ (để in lại / agent) và ảnh xem trước
 */
final class PrintFiles
{
    public const SHEET_STATUSES = ['queued', 'printing', 'printed', 'failed'];
    public const STATUS_LABEL = ['queued' => 'Chờ in', 'printing' => 'Đang in', 'printed' => 'Đã in', 'failed' => 'Lỗi'];
    /** Điểm ảnh mỗi mm của ảnh xem trước tờ. */
    public const PREVIEW_PX_MM = 3;

    // ------------------------------------------------------------------ hàng đợi

    /** Xếp việc tạo file in cho đơn. */
    public static function enqueue(int $orderId): void
    {
        Db::run("UPDATE orders SET print_state = 'queued', print_error = NULL WHERE id = ? AND print_state <> 'ready'", [$orderId]);
        Jobs::enqueue('print_file', $orderId);
    }

    /** Bộ xử lý của Jobs: làm tới $deadline, true khi xong. */
    public static function runJob(int $orderId, float $deadline): bool
    {
        $o = Orders::find($orderId);
        if ($o === null || !in_array($o['status'], self::BUILDABLE, true)) {
            return true; // đơn đã huỷ / không còn cần in: bỏ việc
        }
        $r = self::withLock($orderId, fn () => self::build($orderId, $deadline));
        return $r === true;
    }

    public const BUILDABLE = ['pending_cash', 'paid', 'printing', 'printed', 'ready', 'shipping', 'done', 'review'];

    public static function markError(int $orderId, string $msg): void
    {
        Db::run("UPDATE orders SET print_state = 'error', print_error = ? WHERE id = ?", [mb_substr($msg, 0, 300), $orderId]);
    }

    /**
     * Chạy $fn khi giữ được khoá của đơn (GET_LOCK, không chờ). Trả về null nếu đơn đang được tạo ở nơi khác.
     * @template T
     * @param callable():T $fn
     * @return T|null
     */
    public static function withLock(int $orderId, callable $fn): mixed
    {
        $name = 'inanh_print_' . $orderId;
        if ((int) Db::value('SELECT GET_LOCK(?, 0)', [$name]) !== 1) {
            return null;
        }
        try {
            return $fn();
        } finally {
            Db::value('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    // ------------------------------------------------------------------ tạo file

    /**
     * Lập tờ (nếu chưa có), dựng ảnh từng tấm, ghi PDF. Dừng sớm khi tới $deadline (trả false, gọi lại sẽ làm tiếp).
     * Gọi trong withLock().
     */
    public static function build(int $orderId, float $deadline = INF): bool
    {
        $o = Orders::find($orderId);
        if ($o === null) {
            throw new HttpException(404, 'not_found');
        }
        @set_time_limit(300);
        @ini_set('memory_limit', '384M');
        $sheets = self::plan($o);
        if (!$sheets) {
            throw new HttpException(404, 'no_photos');
        }
        if (!self::renderPieces($o, $sheets, $deadline)) {
            return false;
        }
        $pdf = self::pdfPath($o);
        if (!is_file($pdf)) {
            self::writePdf($pdf, $o, array_values(array_filter($sheets, fn ($s) => $s['kind'] === 'order')));
        }
        Db::run("UPDATE orders SET print_state = 'ready', print_error = NULL, print_built_at = ? WHERE id = ?", [Clock::sql(), $orderId]);
        Jobs::cancel('print_file', $orderId);
        return true;
    }

    /** Đã có PDF của cả đơn chưa. */
    public static function ready(array $o): bool
    {
        return $o['print_state'] === 'ready' && is_file(self::pdfPath($o));
    }

    public static function dir(int $orderId): string
    {
        return Config::storage('print') . '/' . $orderId;
    }

    public static function pdfPath(array $o): string
    {
        return self::dir((int) $o['id']) . '/' . preg_replace('/[^A-Za-z0-9\-]/', '', Orders::displayCode((string) $o['code'])) . '.pdf';
    }

    /**
     * Các tờ gốc của đơn; lập mới nếu chưa có (ghép khổ theo máy in mặc định, SheetLayout).
     * @return list<array> dòng print_sheets đã giải mã layout/spec
     */
    public static function plan(array $o): array
    {
        $rows = self::sheets((int) $o['id']);
        if (array_filter($rows, fn ($s) => $s['kind'] === 'order')) {
            return $rows;
        }
        $items = array_values(array_filter(Orders::items((int) $o['id']), fn ($it) => (int) $it['qty'] > 0));
        if (!$items) {
            return [];
        }
        $layout = self::layoutFor($items, Imposition::spec());
        Db::tx(function () use ($o, $layout): void {
            $locked = Db::one('SELECT id FROM orders WHERE id = ? FOR UPDATE', [$o['id']]);
            if ($locked === null || Db::value("SELECT COUNT(*) FROM print_sheets WHERE order_id = ? AND kind = 'order'", [$o['id']])) {
                return;
            }
            foreach ($layout as $i => $s) {
                self::insertSheet((int) $o['id'], 'order', $i + 1, $s, 'hệ thống', null, null);
            }
            Db::run('UPDATE orders SET sheets = ? WHERE id = ?', [min(65535, count($layout)), $o['id']]);
        });
        return self::sheets((int) $o['id']);
    }

    /**
     * Ghép các tấm của những dòng cho trước. $copies: số tấm mỗi dòng (mặc định = số tấm của dòng, Orders::pieceCount).
     * @param array<int,int> $copies
     * @return list<array> tờ theo SheetLayout, khoá tấm "dòng:bản"
     */
    public static function layoutFor(array $items, array $spec, array $copies = []): array
    {
        $pieces = [];
        $fill = [];
        foreach ($items as $it) {
            $id = (int) $it['id'];
            $n = $copies[$id] ?? Orders::pieceCount($it);
            $fill[$id] = $it['fit_mode'] !== 'fit';
            for ($c = 1; $c <= $n; $c++) {
                $pieces[] = ['key' => $id . ':' . $c, 'w' => (int) $it['w_mm'], 'h' => (int) $it['h_mm'], 'media' => (int) $it['media_id']];
            }
        }
        $pack = Imposition::pack($pieces, $spec);
        return SheetLayout::fromPack($pack['sheets'], $spec, fn ($key) => $fill[(int) explode(':', (string) $key)[0]] ?? true);
    }

    private static function insertSheet(int $orderId, string $kind, int $seq, array $s, string $actor, ?int $reprintOf, ?string $reason): int
    {
        $items = array_map(function ($it) {
            [$item, $copy] = array_map('intval', explode(':', (string) $it['key']));
            return ['item' => $item, 'copy' => $copy, 'x' => $it['x'], 'y' => $it['y'], 'w' => $it['w'], 'h' => $it['h'], 'rot' => $it['rot'], 'bleed' => $it['bleed']];
        }, $s['items']);
        return Db::insert('print_sheets', [
            'order_id' => $orderId, 'kind' => $kind, 'seq' => $seq, 'media_id' => $s['media'], 'full_page' => $s['full'] ? 1 : 0,
            'pieces' => count($items), 'layout' => json_encode(['items' => $items]), 'spec' => json_encode($s['spec']),
            'status' => 'queued', 'reprint_of' => $reprintOf, 'reason' => $reason !== null ? mb_substr($reason, 0, 300) : null,
            'created_by' => mb_substr($actor, 0, 60), 'created_at' => Clock::sql(), 'updated_at' => Clock::sql(),
        ]);
    }

    /** Dòng print_sheets của đơn (đã giải mã), tờ gốc trước, rồi tờ in lại. */
    public static function sheets(int $orderId): array
    {
        return array_map([self::class, 'decode'], Db::all(
            "SELECT * FROM print_sheets WHERE order_id = ? ORDER BY kind = 'reprint', seq, id", [$orderId]
        ));
    }

    public static function sheet(int $id): ?array
    {
        $r = Db::one('SELECT * FROM print_sheets WHERE id = ?', [$id]);
        return $r ? self::decode($r) : null;
    }

    /** Dòng CSDL → tờ theo định dạng SheetLayout (thêm các cột CSDL). */
    public static function decode(array $r): array
    {
        $layout = json_decode((string) $r['layout'], true) ?: ['items' => []];
        $r['full'] = (bool) $r['full_page'];
        $r['media'] = (int) $r['media_id'];
        $r['spec'] = SheetLayout::normSpec(json_decode((string) $r['spec'], true) ?: Imposition::spec());
        $r['items'] = array_map(fn ($it) => $it + ['key' => $it['item'] . ':' . $it['copy']], $layout['items']);
        return $r;
    }

    /** Đường dẫn ảnh của một tấm trên tờ (theo ô và phần tràn). */
    public static function piecePath(int $orderId, array $it, array $spec): string
    {
        [$l, $t, $r, $b] = SheetLayout::bleedOf($it, $spec);
        $u = fn (float $v) => (string) (int) round($v * 10);
        return self::dir($orderId) . '/p' . (int) $it['item'] . '-' . $u($it['w']) . 'x' . $u($it['h']) . '-' . $u($l) . '-' . $u($t) . '-' . $u($r) . '-' . $u($b) . '.jpg';
    }

    /** Dựng ảnh các tấm còn thiếu. false nếu hết giờ trước khi xong. */
    private static function renderPieces(array $o, array $sheets, float $deadline): bool
    {
        $items = [];
        foreach (Orders::items((int) $o['id']) as $it) {
            $items[(int) $it['id']] = $it;
        }
        $photos = Orders::photosById((int) $o['id']);
        foreach ($sheets as $s) {
            foreach ($s['items'] as $p) {
                $path = self::piecePath((int) $o['id'], $p, $s['spec']);
                if (is_file($path)) {
                    continue;
                }
                if (microtime(true) >= $deadline) {
                    return false;
                }
                $it = $items[(int) $p['item']] ?? null;
                $photo = $it ? ($photos[(int) $it['photo_id']] ?? null) : null;
                if ($it === null || $photo === null || $photo['file'] === '') {
                    throw new HttpException(410, 'photos_deleted');
                }
                Images::renderPiece($photo, $it, (float) $p['w'], (float) $p['h'], SheetLayout::bleedOf($p, $s['spec']), $path, $photos);
            }
        }
        return true;
    }

    /** Ghi các tờ vào một PDF. Trả về số trang. */
    public static function writePdf(string $path, array $o, array $sheets): int
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0750, true);
        }
        $media = self::mediaNames();
        $items = [];
        foreach (Orders::items((int) $o['id']) as $it) {
            $items[(int) $it['id']] = $it;
        }
        $origTotal = (int) Db::value("SELECT COUNT(*) FROM print_sheets WHERE order_id = ? AND kind = 'order'", [$o['id']]);
        $tmp = $path . '.tmp';
        $pdf = new Pdf($tmp, 'Don ' . Orders::displayCode((string) $o['code']));
        foreach ($sheets as $s) {
            $pdf->page((float) $s['spec']['sheet_w'], (float) $s['spec']['sheet_h']);
            foreach ($s['items'] as $p) {
                [$x0, $y0, $x1, $y1] = SheetLayout::imageRect($p, $s['spec']);
                $pdf->jpeg(self::piecePath((int) $o['id'], $p, $s['spec']), $x0, $y0, $x1 - $x0, $y1 - $y0);
            }
            foreach (SheetLayout::marks($s) as $m) {
                $pdf->line($m[0], $m[1], $m[2], $m[3], 0.1);
            }
            $at = $s['full'] ? null : SheetLayout::labelAt($s['spec']);
            if ($at !== null) {
                $pdf->text($at[0], $at[1], self::label($o, $s, $items, $media, $origTotal), SheetLayout::LABEL_PT);
            }
        }
        $n = $pdf->close();
        rename($tmp, $path);
        return $n;
    }

    /** Chữ dải nhãn của một tờ. */
    public static function label(array $o, array $s, array $itemsById, array $mediaNames, int $origTotal): string
    {
        $by = [];
        foreach ($s['items'] as $p) {
            $name = (string) ($itemsById[(int) $p['item']]['size_name'] ?? '?');
            $by[$name] = ($by[$name] ?? 0) + 1;
        }
        $sizes = implode(', ', array_map(fn ($k, $v) => "$k x$v", array_keys($by), $by));
        return SheetLayout::labelText([
            'code' => Orders::displayCode((string) $o['code']), 'no' => (int) $s['seq'], 'total' => $origTotal,
            'media' => $mediaNames[(int) $s['media_id']] ?? '', 'sizes' => $sizes, 'reprint' => $s['kind'] === 'reprint',
        ]);
    }

    /** @return array<int,string> */
    public static function mediaNames(): array
    {
        $out = [];
        foreach (Db::all('SELECT id, name FROM media') as $m) {
            $out[(int) $m['id']] = (string) $m['name'];
        }
        return $out;
    }

    /** PDF một tờ (dùng để in lại / tải từng tờ). Dựng ảnh tấm nếu thiếu. */
    public static function sheetPdf(array $s): string
    {
        $o = Orders::find((int) $s['order_id']);
        if ($o === null) {
            throw new HttpException(404, 'not_found');
        }
        $path = self::dir((int) $o['id']) . '/sheet-' . (int) $s['id'] . '.pdf';
        if (!is_file($path)) {
            self::renderPieces($o, [$s], INF);
            self::writePdf($path, $o, [$s]);
        }
        return $path;
    }

    /**
     * Ảnh xem trước một tờ (PNG, PREVIEW_PX_MM điểm ảnh mỗi mm) dựng từ chính ảnh các tấm của PDF:
     * nền trắng, lề không in được tô xám nhạt, vạch cắt, chữ dải nhãn (phông có sẵn của GD).
     */
    public static function preview(array $s): string
    {
        $o = Orders::find((int) $s['order_id']);
        if ($o === null) {
            throw new HttpException(404, 'not_found');
        }
        $path = self::dir((int) $o['id']) . '/sheet-' . (int) $s['id'] . '.png';
        if (!is_file($path)) {
            self::renderPieces($o, [$s], INF);
            $pieces = [];
            foreach ($s['items'] as $p) {
                $pieces[] = self::piecePath((int) $o['id'], $p, $s['spec']);
            }
            $img = self::rasterSheet($s, $pieces, self::PREVIEW_PX_MM, true);
            imagepng($img, $path . '.tmp', 6);
            imagedestroy($img);
            rename($path . '.tmp', $path);
        }
        return $path;
    }

    /**
     * Vẽ một tờ ra ảnh GD ở k điểm ảnh/mm (dùng cho xem trước, ảnh minh hoạ docs/IMPOSITION.md và test ảnh mẫu vàng).
     * @param list<string|null> $pieceFiles ảnh từng tấm theo thứ tự $s['items']; null = vẽ ô màu thay ảnh
     */
    public static function rasterSheet(array $s, array $pieceFiles, int $k, bool $shadeMargin): \GdImage
    {
        $spec = $s['spec'];
        $W = (int) round($spec['sheet_w'] * $k);
        $H = (int) round($spec['sheet_h'] * $k);
        $img = imagecreatetruecolor($W, $H);
        $white = imagecolorallocate($img, 255, 255, 255);
        imagefill($img, 0, 0, $white);
        $mm = fn (float $v) => (int) round($v * $k);
        if ($shadeMargin && !$s['full']) {
            $shade = imagecolorallocate($img, 236, 236, 236);
            [$x0, $y0, $x1, , $y2] = SheetLayout::bounds($spec);
            imagefilledrectangle($img, 0, 0, $W - 1, $mm($y0) - 1, $shade);
            imagefilledrectangle($img, 0, $mm($y2), $W - 1, $H - 1, $shade);
            imagefilledrectangle($img, 0, 0, $mm($x0) - 1, $H - 1, $shade);
            imagefilledrectangle($img, $mm($x1), 0, $W - 1, $H - 1, $shade);
        }
        $palette = [[214, 92, 64], [64, 132, 196], [92, 168, 104], [212, 168, 52], [148, 96, 180], [72, 168, 172]];
        foreach ($s['items'] as $i => $p) {
            [$x0, $y0, $x1, $y1] = SheetLayout::imageRect($p, $spec);
            $dx = $mm($x0);
            $dy = $mm($y0);
            $dw = max(1, $mm($x1) - $dx);
            $dh = max(1, $mm($y1) - $dy);
            $file = $pieceFiles[$i] ?? null;
            if ($file !== null) {
                $src = @imagecreatefromjpeg($file);
                if ($src) {
                    imagecopyresampled($img, $src, $dx, $dy, 0, 0, $dw, $dh, imagesx($src), imagesy($src));
                    imagedestroy($src);
                }
                continue;
            }
            // ô minh hoạ: phần tràn đậm, khung cắt nhạt hơn, tên khổ ở giữa
            $c = $palette[((int) ($p['item'] ?? $i)) % count($palette)];
            imagefilledrectangle($img, $dx, $dy, $dx + $dw - 1, $dy + $dh - 1, imagecolorallocate($img, $c[0], $c[1], $c[2]));
            $tx = $mm($p['x']);
            $ty = $mm($p['y']);
            imagefilledrectangle($img, $tx, $ty, $mm($p['x'] + $p['w']) - 1, $mm($p['y'] + $p['h']) - 1,
                imagecolorallocate($img, (int) ($c[0] * 0.55 + 115), (int) ($c[1] * 0.55 + 115), (int) ($c[2] * 0.55 + 115)));
            $txt = isset($p['caption']) ? (string) $p['caption'] : '';
            if ($txt !== '') {
                $fw = imagefontwidth(3) * strlen($txt);
                imagestring($img, 3, $tx + intdiv($mm($p['w']) - $fw, 2), $ty + intdiv($mm($p['h']) - imagefontheight(3), 2), $txt, imagecolorallocate($img, 30, 30, 30));
            }
        }
        $black = imagecolorallocate($img, 0, 0, 0);
        foreach (SheetLayout::marks($s) as $m) {
            imageline($img, $mm($m[0]), $mm($m[1]), $mm($m[2]), $mm($m[3]), $black);
        }
        return $img;
    }

    // ------------------------------------------------------------------ thay đổi

    /** Bỏ tờ và tệp in cũ (sửa đơn). Tờ đã in được giữ trong lịch sử của đơn (order_events). */
    public static function invalidate(int $orderId, string $actor, string $why): void
    {
        $had = (int) Db::value('SELECT COUNT(*) FROM print_sheets WHERE order_id = ?', [$orderId]);
        Db::run('DELETE FROM print_sheets WHERE order_id = ?', [$orderId]);
        Db::run("UPDATE orders SET print_state = '', print_error = NULL, print_built_at = NULL WHERE id = ?", [$orderId]);
        Orders::removePrintDir($orderId);
        if ($had) {
            self::note($orderId, $actor, 'Bỏ ' . $had . ' tờ in cũ: ' . $why);
        }
    }

    /** Đổi trạng thái một tờ (in tay / agent báo về). */
    public static function setStatus(int $sheetId, string $status, string $actor, ?string $error = null): array
    {
        if (!in_array($status, self::SHEET_STATUSES, true)) {
            throw new HttpException(422, 'bad_status');
        }
        $s = self::sheet($sheetId);
        if ($s === null) {
            throw new HttpException(404, 'not_found');
        }
        // Đổi tay (hoặc agent báo) thì bỏ hạn thuê của agent; đã in / lỗi thì không còn nhãn "kiểm tra trước khi in lại"
        Db::run('UPDATE print_sheets SET status = ?, error = ?, printed_at = ?, lease_until = NULL, needs_check = IF(? IN (\'printed\', \'failed\'), 0, needs_check), updated_at = ? WHERE id = ?', [
            $status, $status === 'failed' ? mb_substr((string) $error, 0, 300) : null, $status === 'printed' ? Clock::sql() : null, $status, Clock::sql(), $sheetId,
        ]);
        self::note((int) $s['order_id'], $actor,
            sprintf('Tờ %s: %s%s', self::sheetName($s), self::STATUS_LABEL[$status], $status === 'failed' && $error ? ' (' . $error . ')' : ''));
        if ($status === 'failed' && $s['status'] !== 'failed') {
            $o = Orders::find((int) $s['order_id']);
            if ($o !== null) {
                ShopAlerts::sheetFailed($o, self::sheetName($s), (string) $error); // SPEC 10.2: tờ in lỗi
            }
        }
        return (array) self::sheet($sheetId);
    }

    /** Ghi chú vào lịch sử đơn (không đổi trạng thái). */
    private static function note(int $orderId, string $actor, string $text): void
    {
        $st = (string) Db::value('SELECT status FROM orders WHERE id = ?', [$orderId]);
        Orders::event($orderId, $st, $st, $actor, $text);
    }

    /** Tên tờ để hiển thị: "3/5" hoặc "in lại #2". */
    public static function sheetName(array $s): string
    {
        if ($s['kind'] === 'reprint') {
            return 'in lại #' . (int) $s['seq'];
        }
        $total = (int) Db::value("SELECT COUNT(*) FROM print_sheets WHERE order_id = ? AND kind = 'order'", [$s['order_id']]);
        return (int) $s['seq'] . '/' . $total;
    }

    /** In lại một tờ (bắt buộc ghi lý do). Trả về id tờ mới. */
    public static function reprintSheet(int $sheetId, string $reason, string $actor): int
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new HttpException(422, 'reason_required');
        }
        $s = self::sheet($sheetId);
        if ($s === null) {
            throw new HttpException(404, 'not_found');
        }
        return Db::tx(function () use ($s, $reason, $actor): int {
            Db::one('SELECT id FROM orders WHERE id = ? FOR UPDATE', [$s['order_id']]);
            $seq = (int) Db::value("SELECT COALESCE(MAX(seq), 0) + 1 FROM print_sheets WHERE order_id = ? AND kind = 'reprint'", [$s['order_id']]);
            $layout = ['full' => $s['full'], 'media' => $s['media'], 'items' => $s['items'], 'spec' => $s['spec']];
            $id = self::insertSheet((int) $s['order_id'], 'reprint', $seq, $layout, $actor, (int) $s['id'], $reason);
            self::note((int) $s['order_id'], $actor, sprintf('In lại tờ %s → in lại #%d: %s', self::sheetName($s), $seq, $reason));
            return $id;
        });
    }

    /**
     * In lại một số tấm của một dòng (vd một tấm bị lem): ghép thành tờ in lại mới. Trả về id các tờ mới.
     * @return list<int>
     */
    public static function reprintItem(int $orderId, int $itemId, int $qty, string $reason, string $actor): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new HttpException(422, 'reason_required');
        }
        $item = null;
        foreach (Orders::items($orderId) as $it) {
            if ((int) $it['id'] === $itemId) {
                $item = $it;
            }
        }
        if ($item === null) {
            throw new HttpException(404, 'not_found');
        }
        if ($qty < 1 || $qty > max(1, Orders::pieceCount($item))) {
            throw new HttpException(422, 'bad_qty');
        }
        $layout = self::layoutFor([$item], Imposition::spec(), [$itemId => $qty]);
        return Db::tx(function () use ($orderId, $layout, $item, $qty, $reason, $actor): array {
            Db::one('SELECT id FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            $seq = (int) Db::value("SELECT COALESCE(MAX(seq), 0) FROM print_sheets WHERE order_id = ? AND kind = 'reprint'", [$orderId]);
            $ids = [];
            foreach ($layout as $s) {
                $ids[] = self::insertSheet($orderId, 'reprint', ++$seq, $s, $actor, null, $reason);
            }
            self::note($orderId, $actor, sprintf('In lại %d tấm %s (%d tờ): %s', $qty, $item['size_name'], count($ids), $reason));
            return $ids;
        });
    }

    /**

     * Tờ đang chờ in / lỗi của đơn (cho trang chi tiết).

     * @return array<string,int>

     */
    public static function counts(int $orderId): array
    {
        $out = ['queued' => 0, 'printing' => 0, 'printed' => 0, 'failed' => 0];
        foreach (Db::all('SELECT status, COUNT(*) n FROM print_sheets WHERE order_id = ? GROUP BY status', [$orderId]) as $r) {
            $out[(string) $r['status']] = (int) $r['n'];
        }
        return $out;
    }
}
