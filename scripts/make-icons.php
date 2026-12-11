<?php
// Vẽ lại biểu tượng PWA (192, 512 px) vào public/assets/img/. Chỉ cần chạy khi đổi hình.
foreach ([192, 512] as $n) {
    $im = imagecreatetruecolor($n, $n);
    imagesavealpha($im, true);
    $bg = imagecolorallocate($im, 30, 34, 46);
    $fg = imagecolorallocate($im, 250, 250, 252);
    $acc = imagecolorallocate($im, 74, 98, 226);
    imagefilledrectangle($im, 0, 0, $n, $n, $bg);
    $k = $n / 26;
    $t = max(2, (int) round($k * 1.6));
    imagesetthickness($im, $t);
    // các góc khung cắt (giống biểu tượng svg)
    $m = (int) round($n * 0.18); $L = (int) round($n * 0.2); $e = $n - $m;
    foreach ([[$m, $m, 1, 1], [$e, $m, -1, 1], [$m, $e, 1, -1], [$e, $e, -1, -1]] as [$x, $y, $dx, $dy]) {
        imageline($im, $x, $y, $x + $dx * $L, $y, $fg);
        imageline($im, $x, $y, $x, $y + $dy * $L, $fg);
    }
    $px = (int) round($n * 0.33); $py = (int) round($n * 0.36);
    imagefilledrectangle($im, $px, $py, $n - $px, $n - $py, $acc);
    imagepng($im, __DIR__ . "/../public/assets/img/icon-$n.png");
}
