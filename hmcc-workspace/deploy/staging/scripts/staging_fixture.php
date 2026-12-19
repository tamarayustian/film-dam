<?php
// Create a deterministic synthetic JPEG fixture for local staging smoke.
// Usage: php staging_fixture.php <path>
declare(strict_types=1);

if ($argc < 2) {
    fwrite(STDERR, "usage: staging_fixture.php <path>\n");
    exit(2);
}
$path = $argv[1];
$dir = dirname($path);
if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
    fwrite(STDERR, "cannot create fixture directory: $dir\n");
    exit(1);
}
// Wide enough for ResourceSpace's 1400px "scr" preview (with enlarge disabled).
$width = 1600;
$height = 1200;
$im = imagecreatetruecolor($width, $height);
if ($im === false) {
    fwrite(STDERR, "imagecreatetruecolor failed\n");
    exit(1);
}
// High-frequency checkerboard with deterministic variation for realistic preview work.
for ($y = 0; $y < $height; $y += 16) {
    for ($x = 0; $x < $width; $x += 16) {
        $cell = ((int)($x / 16) + (int)($y / 16)) % 2;
        $jitter = (($x / 16) * 7 + ($y / 16) * 13) % 17;
        $base = $cell === 0 ? 36 : 208;
        $v = max(0, min(255, $base + $jitter - 8));
        $color = imagecolorallocate($im, $v, min(255, $v + 8), max(0, $v - 6));
        imagefilledrectangle($im, $x, $y, $x + 15, $y + 15, $color);
    }
}
if (!imagejpeg($im, $path, 90)) {
    fwrite(STDERR, "imagejpeg failed: $path\n");
    exit(1);
}
imagedestroy($im);
clearstatcache(true, $path);
echo json_encode(array(
    'path' => $path,
    'bytes' => filesize($path),
    'sha256' => hash_file('sha256', $path),
)) . "\n";
