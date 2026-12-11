<?php
declare(strict_types=1);

namespace App;

/**
 * Bộ ghi PDF tối giản (DECISIONS D-023): trang kích thước bất kỳ, ảnh JPEG (DCTDecode, nhúng nguyên byte, không nén lại),
 * ảnh xám thô nén zlib, đường thẳng, hình chữ nhật, chữ Helvetica (chỉ ký tự ASCII).
 * Ghi thẳng ra file theo từng đối tượng nên bộ nhớ chỉ cần chứa một ảnh mỗi lúc.
 * Một ảnh dùng nhiều lần (cùng đường dẫn) chỉ nhúng một lần.
 *
 * Toạ độ mọi hàm vẽ tính bằng mm từ góc TRÊN TRÁI trang (như SheetLayout); lớp này đổi sang điểm PDF (1/72 inch, gốc dưới trái).
 */
final class Pdf
{
    public const PT_PER_MM = 72 / 25.4;

    /** @var resource */
    private $fh;
    private int $pos = 0;
    /** @var array<int,int> số đối tượng → vị trí byte */
    private array $offsets = [];
    private int $next = 3; // 1 = Catalog, 2 = Pages
    /** @var list<int> */
    private array $pages = [];
    /** @var array<string,array{id:int,name:string}> */
    private array $images = [];
    private ?int $fontId = null;
    private string $content = '';
    /** @var array<string,int> tài nguyên ảnh dùng trên trang hiện tại */
    private array $pageImages = [];
    private float $pageW = 0;
    private float $pageH = 0;
    private bool $inPage = false;

    public function __construct(string $path, private string $title = '')
    {
        $fh = fopen($path, 'wb');
        if ($fh === false) {
            throw new \RuntimeException('cannot write ' . $path);
        }
        $this->fh = $fh;
        $this->out("%PDF-1.4\n%\xE2\xE3\xCF\xD3\n");
    }

    /** Bắt đầu trang mới kích thước w×h mm. */
    public function page(float $wMm, float $hMm): void
    {
        if ($this->inPage) {
            $this->endPage();
        }
        $this->pageW = $wMm;
        $this->pageH = $hMm;
        $this->content = '';
        $this->pageImages = [];
        $this->inPage = true;
    }

    /**
     * Đặt ảnh JPEG vào khung (x, y, w, h) mm. Ảnh được kéo vừa đúng khung (gọi hàm phải truyền khung cùng tỉ lệ ảnh).
     */
    public function jpeg(string $file, float $x, float $y, float $w, float $h): void
    {
        $img = $this->images[$file] ?? null;
        if ($img === null) {
            $info = @getimagesize($file);
            if ($info === false || $info[2] !== IMAGETYPE_JPEG) {
                throw new \InvalidArgumentException('not a jpeg: ' . basename($file));
            }
            $channels = (int) ($info['channels'] ?? 3);
            $cs = match ($channels) {
                1 => '/DeviceGray',
                4 => '/DeviceCMYK /Decode [1 0 1 0 1 0 1 0]',
                default => $this->iccRef(), // ảnh màu luôn được đánh dấu sRGB (SPEC 9)
            };
            $data = (string) file_get_contents($file);
            $img = $this->addImage($info[0], $info[1], $cs, '/DCTDecode', $data);
            $this->images[$file] = $img;
        }
        $this->place($img, $x, $y, $w, $h);
    }

    /** Ảnh xám 8 bit đã nén zlib (gzcompress) — dùng cho khối chữ dựng sẵn của trang canh chỉnh. */
    public function grayZlib(string $key, int $pxW, int $pxH, string $zlibData, float $x, float $y, float $w, float $h): void
    {
        $img = $this->images['gray:' . $key] ??= $this->addImage($pxW, $pxH, '/DeviceGray', '/FlateDecode', $zlibData);
        $this->place($img, $x, $y, $w, $h);
    }

    /** Đoạn thẳng, độ dày theo mm, màu xám 0 (đen) … 1 (trắng). */
    public function line(float $x1, float $y1, float $x2, float $y2, float $widthMm = 0.1, float $gray = 0.0): void
    {
        $this->content .= sprintf("%s G %s w %s %s m %s %s l S\n", $this->n($gray), $this->n($widthMm * self::PT_PER_MM),
            $this->n($this->px($x1)), $this->n($this->py($y1)), $this->n($this->px($x2)), $this->n($this->py($y2)));
    }

    /** Hình chữ nhật: viền (stroke) và/hoặc tô (fill) màu xám. */
    public function rect(float $x, float $y, float $w, float $h, ?float $fill = null, ?float $stroke = 0.0, float $widthMm = 0.1): void
    {
        $op = $fill !== null && $stroke !== null ? 'B' : ($fill !== null ? 'f' : 'S');
        $this->content .= ($fill !== null ? $this->n($fill) . " g\n" : '') . ($stroke !== null ? sprintf("%s G %s w\n", $this->n($stroke), $this->n($widthMm * self::PT_PER_MM)) : '')
            . sprintf("%s %s %s %s re %s\n", $this->n($this->px($x)), $this->n($this->py($y + $h)), $this->n($w * self::PT_PER_MM), $this->n($h * self::PT_PER_MM), $op);
    }

    /** Hình tròn (viền), tâm (x, y), bán kính r mm. */
    public function circle(float $x, float $y, float $r, float $widthMm = 0.1): void
    {
        $k = 0.5523 * $r;
        $p = fn (float $dx, float $dy) => $this->n($this->px($x + $dx)) . ' ' . $this->n($this->py($y + $dy));
        $this->content .= sprintf("0 G %s w\n", $this->n($widthMm * self::PT_PER_MM))
            . $p($r, 0) . " m\n"
            . $p($r, $k) . ' ' . $p($k, $r) . ' ' . $p(0, $r) . " c\n"
            . $p(-$k, $r) . ' ' . $p(-$r, $k) . ' ' . $p(-$r, 0) . " c\n"
            . $p(-$r, -$k) . ' ' . $p(-$k, -$r) . ' ' . $p(0, -$r) . " c\n"
            . $p($k, -$r) . ' ' . $p($r, -$k) . ' ' . $p($r, 0) . " c S\n";
    }

    /** Chữ Helvetica (ASCII), (x, y) là điểm đầu đường chân chữ. align: L | C | R. */
    public function text(float $x, float $y, string $s, float $sizePt = 8.0, string $align = 'L'): void
    {
        $s = (string) preg_replace('/[^\x20-\x7E]/', '?', $s);
        if ($align !== 'L') {
            $w = self::textWidth($s, $sizePt);
            $x -= $align === 'C' ? $w / 2 : $w;
        }
        $this->fontId ??= $this->reserve();
        $this->content .= sprintf("0 g BT /F1 %s Tf %s %s Td (%s) Tj ET\n", $this->n($sizePt), $this->n($this->px($x)), $this->n($this->py($y)),
            strtr($s, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']));
    }

    /** Độ rộng chữ Helvetica (mm) — bảng độ rộng chuẩn của Adobe cho ký tự ASCII. */
    public static function textWidth(string $s, float $sizePt): float
    {
        static $w = null;
        $w ??= array_combine(range(32, 126), [
            278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556,
            278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667,
            611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833,
            556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
        ]);
        $sum = 0;
        foreach (str_split($s) as $c) {
            $sum += $w[ord($c)] ?? 556;
        }
        return $sum / 1000 * $sizePt / self::PT_PER_MM;
    }

    /** Kết thúc, ghi bảng tham chiếu. Trả về số trang. */
    public function close(): int
    {
        if ($this->inPage) {
            $this->endPage();
        }
        if ($this->fontId !== null) {
            $this->obj($this->fontId, '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
        }
        $kids = implode(' ', array_map(fn ($id) => "$id 0 R", $this->pages));
        $this->obj(2, sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', $kids, count($this->pages)));
        $this->obj(1, '<< /Type /Catalog /Pages 2 0 R >>');
        $info = $this->reserve();
        $this->obj($info, sprintf('<< /Producer (Anh Trong Ngay) /Title (%s) /CreationDate (D:%s) >>',
            strtr((string) preg_replace('/[^\x20-\x7E]/', '', Text::ascii($this->title)), ['\\' => '', '(' => '', ')' => '']), Clock::now()->format('YmdHis')));
        $xref = $this->pos;
        $max = $this->next - 1;
        $x = "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) {
            $x .= isset($this->offsets[$i]) ? sprintf("%010d 00000 n \n", $this->offsets[$i]) : "0000000000 65535 f \n";
        }
        $this->out($x . sprintf("trailer\n<< /Size %d /Root 1 0 R /Info %d 0 R >>\nstartxref\n%d\n%%%%EOF\n", $max + 1, $info, $xref));
        fclose($this->fh);
        return count($this->pages);
    }

    // ------------------------------------------------------------------ bên trong

    private ?int $iccId = null;

    /** Không gian màu sRGB dùng chung (ICCBased, nhúng resources/icc/sRGB.icc một lần mỗi file). */
    private function iccRef(): string
    {
        if ($this->iccId === null) {
            $this->iccId = $this->reserve();
            $icc = Color::srgbProfile();
            $this->objStream($this->iccId, '/N 3 /Alternate /DeviceRGB', $icc);
        }
        return '[/ICCBased ' . $this->iccId . ' 0 R]';
    }

    /** @return array{id:int,name:string} */
    private function addImage(int $w, int $h, string $cs, string $filter, string $data): array
    {
        $id = $this->reserve();
        $this->objStream($id, sprintf('/Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent 8 /Filter %s', $w, $h, $cs, $filter), $data);
        return ['id' => $id, 'name' => 'Im' . $id];
    }

    /** @param array{id:int,name:string} $img */
    private function place(array $img, float $x, float $y, float $w, float $h): void
    {
        $this->pageImages[$img['name']] = $img['id'];
        $this->content .= sprintf("q %s 0 0 %s %s %s cm /%s Do Q\n", $this->n($w * self::PT_PER_MM), $this->n($h * self::PT_PER_MM),
            $this->n($this->px($x)), $this->n($this->py($y + $h)), $img['name']);
    }

    private function endPage(): void
    {
        $cid = $this->reserve();
        $this->objStream($cid, '/Filter /FlateDecode', (string) gzcompress($this->content, 6));
        $res = [];
        if ($this->fontId !== null) {
            $res[] = '/Font << /F1 ' . $this->fontId . ' 0 R >>';
        }
        if ($this->pageImages) {
            $res[] = '/XObject << ' . implode(' ', array_map(fn ($n, $id) => "/$n $id 0 R", array_keys($this->pageImages), $this->pageImages)) . ' >>';
        }
        $pid = $this->reserve();
        $this->obj($pid, sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %s %s] /Resources << /ProcSet [/PDF /Text /ImageB /ImageC] %s >> /Contents %d 0 R >>',
            $this->n($this->pageW * self::PT_PER_MM), $this->n($this->pageH * self::PT_PER_MM), implode(' ', $res), $cid));
        $this->pages[] = $pid;
        $this->inPage = false;
    }

    private function reserve(): int
    {
        return $this->next++;
    }

    private function obj(int $id, string $body): void
    {
        $this->offsets[$id] = $this->pos;
        $this->out("$id 0 obj\n$body\nendobj\n");
    }

    private function objStream(int $id, string $dict, string $data): void
    {
        $this->offsets[$id] = $this->pos;
        $this->out("$id 0 obj\n<< $dict /Length " . strlen($data) . " >>\nstream\n");
        $this->out($data);
        $this->out("\nendstream\nendobj\n");
    }

    private function out(string $s): void
    {
        fwrite($this->fh, $s);
        $this->pos += strlen($s);
    }

    private function px(float $mm): float
    {
        return $mm * self::PT_PER_MM;
    }

    private function py(float $mm): float
    {
        return ($this->pageH - $mm) * self::PT_PER_MM;
    }

    private function n(float $v): string
    {
        $s = rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
        return $s === '-0' || $s === '' ? '0' : $s;
    }
}
