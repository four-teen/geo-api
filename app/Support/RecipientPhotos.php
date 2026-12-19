<?php

namespace App\Support;

use GdImage;
use RuntimeException;

class RecipientPhotos
{
    public const UPLOAD_LIMITS = [
        'uploads/recipients' => [480, 50 * 1024],
        'uploads/recipients/houses' => [640, 80 * 1024],
    ];

    private const PREVIEW_DIRECTORY = 'uploads/recipients/optimized';

    public static function url(?string $path): ?string
    {
        $path = trim((string) $path);
        if ($path === '' || preg_match('~^(?:https?://|data:)~i', $path)) {
            return $path === '' ? null : $path;
        }

        $preview = self::previewPath($path);
        if ($preview !== null && is_file(public_path($preview))) {
            return url('/' . $preview);
        }

        return url('/' . ltrim($path, '/'));
    }

    public static function removePreview(?string $path): void
    {
        $preview = self::previewPath((string) $path);
        if ($preview !== null && is_file(public_path($preview))) {
            @unlink(public_path($preview));
        }
    }

    public static function createPreview(string $path): string
    {
        $preview = self::previewPath($path);
        if ($preview === null) {
            return 'skipped';
        }

        $source = public_path($path);
        $destination = public_path($preview);
        if (is_file($destination)) {
            return 'existing';
        }

        $imageInfo = @getimagesize($source);
        if (!$imageInfo || $imageInfo[0] * $imageInfo[1] > 30_000_000) {
            return 'skipped';
        }

        [$width, $height, $type] = $imageInfo;
        [$maxEdge, $maxBytes] = self::UPLOAD_LIMITS[dirname($path)];
        $originalBytes = @filesize($source);
        if ($originalBytes === false) {
            return 'skipped';
        }
        if (max($width, $height) <= $maxEdge && $originalBytes <= $maxBytes) {
            return 'small';
        }

        $image = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($source),
            IMAGETYPE_PNG => @imagecreatefrompng($source),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($source) : false,
            default => false,
        };
        if (!$image) {
            return 'skipped';
        }

        $directory = dirname($destination);
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create the optimized photo directory.');
        }

        $orientation = $type === IMAGETYPE_JPEG && function_exists('exif_read_data')
            ? (int) (@exif_read_data($source, 'IFD0')['Orientation'] ?? 1) : 1;
        $temporary = @tempnam($directory, '.photo-');
        if ($temporary === false) {
            throw new RuntimeException('Could not create a temporary file for the optimized photo.');
        }

        try {
            $byteLimit = min($maxBytes, $originalBytes - 1);
            $edge = min($maxEdge, max($width, $height));
            while (true) {
                $resized = self::resize($image, $edge, $orientation);
                foreach ([84, 72, 60, 50] as $quality) {
                    if (!@imagejpeg($resized, $temporary, $quality)) {
                        throw new RuntimeException('Could not write the optimized photo.');
                    }
                    clearstatcache(true, $temporary);
                    $size = filesize($temporary);
                    if ($size > 0 && $size <= $byteLimit) {
                        clearstatcache(true, $source);
                        if (!is_file($source)) {
                            return 'skipped';
                        }
                        if (!@chmod($temporary, 0644) || !@rename($temporary, $destination)) {
                            if (is_file($destination)) {
                                return 'existing';
                            }
                            throw new RuntimeException('Could not publish the optimized photo.');
                        }
                        clearstatcache(true, $source);
                        if (!is_file($source)) {
                            self::removePreview($path);
                            return 'skipped';
                        }

                        return 'created';
                    }
                }

                if ($edge <= 240) {
                    return 'small';
                }
                $edge = max(240, (int) floor($edge * 0.8));
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private static function resize(GdImage $image, int $maxEdge, int $orientation): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = $maxEdge / max($width, $height);
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        $resized = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($resized, 0, 0, 0xffffff);
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($resized, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };

        return $angle === 0 ? $resized : imagerotate($resized, $angle, 0xffffff);
    }

    private static function previewPath(string $path): ?string
    {
        $path = ltrim(trim($path), '/');
        if (str_contains($path, '\\') || str_contains($path, "\0") || !isset(self::UPLOAD_LIMITS[dirname($path)])) {
            return null;
        }

        return self::PREVIEW_DIRECTORY . '/' . hash('sha256', $path) . '.jpg';
    }
}
