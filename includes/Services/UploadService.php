<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Config;
use ManasFresh\Core\Logger;

/**
 * Upload validation and storage.
 *
 * Public images (products, categories, blog, slides): JPEG/PNG/WebP only, size and dimension limits,
 * finfo MIME + GD decoder validation, polyglot/script/SVG rejection, re-encoding, random filenames
 * with extension derived from the validated MIME type.
 *
 * Payment proofs: same validation, re-encoded and stored in the private directory (outside the
 * document root when possible); served only by authenticated controllers as attachments.
 */
final class UploadService
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const MAX_DIMENSION = 6000;
    public const MIN_DIMENSION = 16;
    public const MAX_PIXELS = 24_000_000;
    public const OUTPUT_MAX_DIMENSION = 2000;
    public const PUBLIC_FOLDERS = ['products', 'categories', 'blog', 'slides'];
    private const MIME_EXT = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** Normalizes a $_FILES entry (supports single-file fields only). */
    public static function fromFiles(string $field): ?array
    {
        $f = $_FILES[$field] ?? null;
        if ($f === null || !is_array($f) || is_array($f['name'] ?? null)) {
            return null;
        }
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        return $f;
    }

    /**
     * Validates an uploaded image and returns a re-encoded GD image with its MIME type.
     * @return array{image:\GdImage,mime:string,width:int,height:int}
     */
    public static function validateImage(array $file, string $field = 'file', bool $isUploaded = true): array
    {
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK) {
            $msg = match ($err) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is too large (max 5 MB).',
                UPLOAD_ERR_NO_FILE => 'Please choose a file.',
                default => 'The upload failed. Please try again.',
            };
            throw ApiException::validation([$field => $msg]);
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp) || ($isUploaded && !is_uploaded_file($tmp))) {
            throw ApiException::validation([$field => 'The upload failed. Please try again.']);
        }
        $size = (int) filesize($tmp);
        if ($size <= 0 || $size > self::MAX_BYTES) {
            throw ApiException::validation([$field => 'The file must be between 1 byte and 5 MB.']);
        }
        $name = (string) ($file['name'] ?? '');
        if (!self::isSafeOriginalName($name)) {
            throw ApiException::validation([$field => 'Only .jpg, .jpeg, .png or .webp files with a single extension are allowed.']);
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmp);
        if (!isset(self::MIME_EXT[$mime])) {
            throw ApiException::validation([$field => 'Only JPEG, PNG or WebP images are allowed.']);
        }
        $bytes = (string) file_get_contents($tmp);
        if (self::looksLikePolyglot($bytes)) {
            Logger::warning('upload_rejected_polyglot', ['field' => $field, 'mime' => $mime]);
            throw ApiException::validation([$field => 'This file is not allowed.']);
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || ($info['mime'] ?? '') !== $mime) {
            throw ApiException::validation([$field => 'The image could not be read.']);
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if ($w < self::MIN_DIMENSION || $h < self::MIN_DIMENSION || $w > self::MAX_DIMENSION || $h > self::MAX_DIMENSION || $w * $h > self::MAX_PIXELS) {
            throw ApiException::validation([$field => 'Image dimensions must be between 16 and 6000 pixels.']);
        }
        if ($mime === 'image/webp' && !function_exists('imagecreatefromwebp')) {
            throw ApiException::validation([$field => 'WebP images are not supported on this server.']);
        }
        $img = @imagecreatefromstring($bytes);
        if (!$img instanceof \GdImage) {
            throw ApiException::validation([$field => 'The image could not be decoded.']);
        }
        return ['image' => $img, 'mime' => $mime, 'width' => $w, 'height' => $h];
    }

    public static function isSafeOriginalName(string $name): bool
    {
        if ($name === '' || strlen($name) > 255 || preg_match('/[\x00-\x1F\/\\\\]/', $name)) {
            return false;
        }
        $parts = explode('.', strtolower($name));
        if (count($parts) < 2) {
            return false;
        }
        $ext = array_pop($parts);
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return false;
        }
        // Reject double extensions such as shell.php.jpg or x.html.png
        $dangerous = ['php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'phps', 'cgi', 'pl', 'py', 'asp', 'aspx', 'jsp', 'sh', 'html', 'htm', 'svg', 'svgz', 'js', 'xml', 'shtml', 'htaccess', 'exe'];
        foreach ($parts as $p) {
            if (in_array($p, $dangerous, true)) {
                return false;
            }
        }
        return true;
    }

    public static function looksLikePolyglot(string $bytes): bool
    {
        $lower = strtolower($bytes);
        // Only multi-byte markers: short sequences occur by chance in compressed image data.
        // Re-encoding below is the primary defence; this scan rejects obvious polyglots early.
        foreach (['<?php', '<script', '<svg', '<html', '<!doctype', '<iframe', 'javascript:', '<body'] as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }
        return false;
    }

    /** Re-encodes and writes the image, returning raw bytes. Strips metadata, limits output size. */
    public static function encode(\GdImage $img, string $mime): string
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $scale = min(1.0, self::OUTPUT_MAX_DIMENSION / max($w, $h));
        if ($scale < 1.0) {
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $resized = imagecreatetruecolor($nw, $nh);
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            imagecopyresampled($resized, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
            $img = $resized;
        } elseif (!imageistruecolor($img)) {
            imagepalettetotruecolor($img);
        }
        imagesavealpha($img, true);
        ob_start();
        $ok = match ($mime) {
            'image/jpeg' => imagejpeg($img, null, 85),
            'image/png' => imagepng($img, null, 6),
            'image/webp' => imagewebp($img, null, 85),
        };
        $out = (string) ob_get_clean();
        if (!$ok || $out === '') {
            throw new \RuntimeException('Image encoding failed.');
        }
        return $out;
    }

    /** Stores a public image under uploads/images/{folder}/ and returns "folder/random.ext". */
    public static function storePublicImage(array $file, string $folder, string $field = 'image', bool $isUploaded = true): string
    {
        if (!in_array($folder, self::PUBLIC_FOLDERS, true)) {
            throw new \InvalidArgumentException('Invalid upload folder.');
        }
        $v = self::validateImage($file, $field, $isUploaded);
        $bytes = self::encode($v['image'], $v['mime']);
        $name = bin2hex(random_bytes(16)) . '.' . self::MIME_EXT[$v['mime']];
        $dir = Config::uploadDir() . '/' . $folder;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            throw new \RuntimeException('Upload directory is not writable.');
        }
        self::atomicWrite($dir . '/' . $name, $bytes, 0644);
        return $folder . '/' . $name;
    }

    public static function deletePublicImage(?string $relative): void
    {
        if ($relative !== null && preg_match('#^(products|categories|blog|slides)/[a-f0-9]{32}\.(jpg|png|webp)$#', $relative)) {
            @unlink(Config::uploadDir() . '/' . $relative);
        }
    }

    /** Stores a private payment proof and returns its relative path "YYYY/MM/random.ext". */
    public static function storeProof(array $file, string $field = 'file', bool $isUploaded = true): string
    {
        $v = self::validateImage($file, $field, $isUploaded);
        $bytes = self::encode($v['image'], $v['mime']);
        $rel = gmdate('Y') . '/' . gmdate('m') . '/' . bin2hex(random_bytes(16)) . '.' . self::MIME_EXT[$v['mime']];
        $path = Config::paymentProofDir() . '/' . $rel;
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
            throw new \RuntimeException('Proof storage is not writable.');
        }
        self::atomicWrite($path, $bytes, 0640);
        return $rel;
    }

    public static function proofPath(string $relative): ?string
    {
        if (!preg_match('#^\d{4}/\d{2}/[a-f0-9]{32}\.(jpg|png|webp)$#', $relative)) {
            return null;
        }
        $path = Config::paymentProofDir() . '/' . $relative;
        return is_file($path) ? $path : null;
    }

    public static function deleteProof(?string $relative): void
    {
        if ($relative !== null && ($p = self::proofPath($relative)) !== null) {
            @unlink($p);
        }
    }

    /** Streams a private proof as an attachment with nosniff and a sandboxing CSP. */
    public static function sendProof(string $relative, string $downloadName): never
    {
        $path = self::proofPath($relative);
        if ($path === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'File not found (it may have been removed under the retention policy).';
            exit;
        }
        $ext = pathinfo($path, PATHINFO_EXTENSION);
        $mime = array_search($ext, self::MIME_EXT, true) ?: 'application/octet-stream';
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName) . '.' . $ext;
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
    }

    private static function atomicWrite(string $path, string $bytes, int $mode): void
    {
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, $bytes, LOCK_EX) === false) {
            throw new \RuntimeException('Could not write upload.');
        }
        @chmod($tmp, $mode);
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('Could not store upload.');
        }
    }
}
