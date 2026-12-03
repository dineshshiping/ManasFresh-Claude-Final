<?php

declare(strict_types=1);

/**
 * Generates the original ManasFresh leaf logo (no third-party artwork) for the Flutter app:
 * Android mipmaps, every iOS AppIcon size listed in Contents.json, and app/assets/images/logo.png.
 *   php bin/generate-app-icons.php
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}

function mf_icon(int $size, bool $opaque): GdImage
{
    $s = $size * 4; // supersample for smooth edges
    $img = imagecreatetruecolor($s, $s);
    imagesavealpha($img, true);
    imagealphablending($img, true);
    $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
    $bgGreen = imagecolorallocate($img, 0x2F, 0x7D, 0x32);
    $leaf = imagecolorallocate($img, 0xC5, 0xE1, 0xA5);
    $vein = imagecolorallocate($img, 0x2F, 0x7D, 0x32);
    if ($opaque) {
        imagefill($img, 0, 0, $bgGreen); // iOS icons must not contain transparency
    } else {
        imagefill($img, 0, 0, $transparent);
        imagefilledellipse($img, intdiv($s, 2), intdiv($s, 2), (int) ($s * 0.94), (int) ($s * 0.94), $bgGreen);
    }
    // Leaf: lens shape rotated 45°, centred.
    $cx = $s / 2;
    $cy = $s / 2;
    $len = $s * 0.62;
    $wid = $s * 0.34;
    $pts = [];
    $n = 90;
    for ($i = 0; $i <= $n; $i++) {
        $t = $i / $n;
        $x = ($t - 0.5) * $len;
        $y = sin(M_PI * $t) * $wid / 2;
        $pts[] = [$x, $y];
    }
    for ($i = $n; $i >= 0; $i--) {
        $t = $i / $n;
        $pts[] = [($t - 0.5) * $len, -sin(M_PI * $t) * $wid / 2];
    }
    $a = -M_PI / 4;
    $flat = [];
    foreach ($pts as [$x, $y]) {
        $flat[] = (int) round($cx + $x * cos($a) - $y * sin($a));
        $flat[] = (int) round($cy + $x * sin($a) + $y * cos($a));
    }
    imagefilledpolygon($img, $flat, $leaf);
    imagesetthickness($img, max(2, (int) ($s * 0.025)));
    $x1 = (int) round($cx - $len * 0.55 * cos($a));
    $y1 = (int) round($cy - $len * 0.55 * sin($a));
    $x2 = (int) round($cx + $len * 0.42 * cos($a));
    $y2 = (int) round($cy + $len * 0.42 * sin($a));
    imageline($img, $x1, $y1, $x2, $y2, $vein);
    $out = imagecreatetruecolor($size, $size);
    imagealphablending($out, false);
    imagesavealpha($out, true);
    imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
    imagecopyresampled($out, $img, 0, 0, 0, 0, $size, $size, $s, $s);
    return $out;
}

$app = dirname(__DIR__) . '/app';
$android = ['mdpi' => 48, 'hdpi' => 72, 'xhdpi' => 96, 'xxhdpi' => 144, 'xxxhdpi' => 192];
foreach ($android as $dpi => $px) {
    $dir = "$app/android/app/src/main/res/mipmap-$dpi";
    @mkdir($dir, 0755, true);
    imagepng(mf_icon($px, false), "$dir/ic_launcher.png");
}
$iosDir = "$app/ios/Runner/Assets.xcassets/AppIcon.appiconset";
$contents = json_decode((string) file_get_contents("$iosDir/Contents.json"), true);
foreach ($contents['images'] as $img) {
    if (empty($img['filename'])) {
        continue;
    }
    [$w] = array_map('floatval', explode('x', $img['size']));
    $px = (int) round($w * (int) rtrim($img['scale'], 'x'));
    imagepng(mf_icon($px, true), "$iosDir/{$img['filename']}");
}
@mkdir("$app/assets/images", 0755, true);
imagepng(mf_icon(512, false), "$app/assets/images/logo.png");
echo "Icons generated.\n";
