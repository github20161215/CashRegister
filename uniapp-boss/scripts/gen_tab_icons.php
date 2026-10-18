<?php
/**
 * 生成老板助手底部 tab 图标（10 张 PNG，81x81，线形风格）
 * 运行：C:\php83\php.exe gen_tab_icons.php
 */
$colors = [
    ''        => [138, 148, 166],   // #8A94A6 常规
    '-active' => [37, 99, 235],     // #2563EB 选中
];
$outDir = __DIR__ . '/../src/static/tab';
if (!is_dir($outDir)) mkdir($outDir, 0777, true);

/** 画布初始化 */
function canvas() {
    $im = imagecreatetruecolor(81, 81);
    imagesavealpha($im, true);
    $transparent = imagecolorallocatealpha($im, 0, 0, 0, 127);
    imagefill($im, 0, 0, $transparent);
    imagesetthickness($im, 5);
    imageantialias($im, true);
    return $im;
}

$draw = [
    // 经营：小房子（屋顶 + 屋身 + 门）
    'home' => function ($im, $c) {
        imageline($im, 15, 41, 40, 20, $c);
        imageline($im, 40, 20, 66, 41, $c);
        imageline($im, 15, 41, 22, 41, $c);
        imageline($im, 59, 41, 66, 41, $c);
        imageline($im, 22, 38, 22, 64, $c);
        imageline($im, 59, 38, 59, 64, $c);
        imageline($im, 22, 64, 59, 64, $c);
        imageline($im, 34, 64, 34, 50, $c);
        imageline($im, 47, 64, 47, 50, $c);
        imageline($im, 34, 50, 47, 50, $c);
    },
    // 订单：单据（外框 + 三行）
    'order' => function ($im, $c) {
        imagerectangle($im, 21, 15, 60, 66, $c);
        imageline($im, 30, 29, 51, 29, $c);
        imageline($im, 30, 40, 51, 40, $c);
        imageline($im, 30, 51, 43, 51, $c);
    },
    // 报表：三根柱
    'report' => function ($im, $c) {
        imagerectangle($im, 19, 45, 28, 62, $c);
        imagerectangle($im, 36, 32, 45, 62, $c);
        imagerectangle($im, 53, 22, 62, 62, $c);
    },
    // 菜品：双圆盘
    'dish' => function ($im, $c) {
        imagearc($im, 40, 40, 48, 48, 0, 360, $c);
        imagearc($im, 40, 40, 20, 20, 0, 360, $c);
    },
    // 设置：齿轮（外圈 + 8 齿 + 中孔）
    'setting' => function ($im, $c) {
        imagearc($im, 40, 40, 34, 34, 0, 360, $c);
        imagearc($im, 40, 40, 14, 14, 0, 360, $c);
        for ($i = 0; $i < 8; $i++) {
            $a = $i * M_PI / 4;
            $x1 = 40 + cos($a) * 18;
            $y1 = 40 + sin($a) * 18;
            $x2 = 40 + cos($a) * 27;
            $y2 = 40 + sin($a) * 27;
            imageline($im, (int)$x1, (int)$y1, (int)$x2, (int)$y2, $c);
        }
    },
];

foreach ($draw as $name => $fn) {
    foreach ($colors as $suffix => $rgb) {
        $im = canvas();
        $c = imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]);
        $fn($im, $c);
        $path = "$outDir/$name$suffix.png";
        imagepng($im, $path);
        imagedestroy($im);
        echo "OK $path\n";
    }
}
echo "done\n";
