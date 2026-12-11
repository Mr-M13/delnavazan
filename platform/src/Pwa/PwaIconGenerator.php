<?php
namespace Delnavazan\Platform\Pwa;

/**
 * Generates the four install icons from one administrator-uploaded logo.
 *
 * Icon generation is deliberately contained: the source is an attachment path,
 * the output directory is fixed, and a failed run leaves the previous icon set
 * untouched because every PNG is written to a temporary file first.
 */
final class PwaIconGenerator {
    private const SIZES = array(
        'icon-192.png' => array(192, 0.90),
        'icon-512.png' => array(512, 0.90),
        'icon-maskable-512.png' => array(512, 0.70),
        'apple-touch-icon.png' => array(180, 0.90),
    );

    public static function available(): bool {
        return function_exists('imagecreatefromstring') && function_exists('imagecreatetruecolor') && function_exists('imagepng');
    }

    /**
     * @return list<string> generated file names
     * @throws \RuntimeException when the source, the image library or the output directory is unusable.
     */
    public static function generate(string $sourcePath, string $background): array {
        if (!self::available()) {
            throw new \RuntimeException('gd_unavailable');
        }
        if (!is_readable($sourcePath)) {
            throw new \RuntimeException('logo_unreadable');
        }
        $bytes = @file_get_contents($sourcePath);
        if (!is_string($bytes) || '' === $bytes) {
            throw new \RuntimeException('logo_unreadable');
        }
        $source = @imagecreatefromstring($bytes);
        if (false === $source) {
            throw new \RuntimeException('logo_not_an_image');
        }

        try {
            $width = imagesx($source);
            $height = imagesy($source);
            if ($width < 64 || $height < 64 || $width > 4000 || $height > 4000 || ($width * $height) > 12000000) {
                throw new \RuntimeException('logo_dimensions_invalid');
            }

            $directory = PwaSettings::iconDirectory();
            if ('' === $directory['path'] || !function_exists('wp_mkdir_p') || !wp_mkdir_p($directory['path'])) {
                throw new \RuntimeException('icon_directory_unavailable');
            }

            $temporary = array();
            $generated = array();
            try {
                foreach (self::SIZES as $file => $spec) {
                    [$size, $coverage] = $spec;
                    $canvas = imagecreatetruecolor($size, $size);
                    if (false === $canvas) {
                        throw new \RuntimeException('icon_canvas_failed');
                    }
                    $rgb = self::rgb($background);
                    $fill = imagecolorallocate($canvas, $rgb[0], $rgb[1], $rgb[2]);
                    if (false === $fill || !imagefilledrectangle($canvas, 0, 0, $size - 1, $size - 1, $fill)) {
                        imagedestroy($canvas);
                        throw new \RuntimeException('icon_canvas_failed');
                    }

                    $scale = min(($size * $coverage) / $width, ($size * $coverage) / $height);
                    $destinationWidth = max(1, (int) round($width * $scale));
                    $destinationHeight = max(1, (int) round($height * $scale));
                    $destinationX = (int) floor(($size - $destinationWidth) / 2);
                    $destinationY = (int) floor(($size - $destinationHeight) / 2);
                    if (!imagecopyresampled(
                        $canvas,
                        $source,
                        $destinationX,
                        $destinationY,
                        0,
                        0,
                        $destinationWidth,
                        $destinationHeight,
                        $width,
                        $height
                    )) {
                        imagedestroy($canvas);
                        throw new \RuntimeException('icon_resample_failed');
                    }

                    $target = rtrim($directory['path'], '/') . '/' . $file;
                    $temp = $target . '.tmp';
                    if (!@imagepng($canvas, $temp, 6)) {
                        imagedestroy($canvas);
                        throw new \RuntimeException('icon_write_failed');
                    }
                    imagedestroy($canvas);
                    $temporary[$temp] = $target;
                    $generated[] = $file;
                }

                foreach ($temporary as $temp => $target) {
                    if (!@rename($temp, $target)) {
                        throw new \RuntimeException('icon_replace_failed');
                    }
                }
            } catch (\Throwable $error) {
                foreach (array_keys($temporary) as $temp) {
                    if (is_file($temp)) {
                        @unlink($temp);
                    }
                }
                throw $error;
            }
        } finally {
            if (function_exists('imagedestroy')) {
                @imagedestroy($source);
            }
        }

        return $generated;
    }

    public static function remove(): void {
        foreach (PwaSettings::ICON_FILES as $file) {
            $path = PwaSettings::iconPath($file);
            if ('' !== $path && is_file($path)) {
                @unlink($path);
            }
            if ('' !== $path && is_file($path . '.tmp')) {
                @unlink($path . '.tmp');
            }
        }
    }

    /**
     * @return array{0:int,1:int,2:int}
     */
    private static function rgb(string $color): array {
        $color = PwaSettings::sanitizeColor($color, PwaSettings::DEFAULT_BACKGROUND_COLOR);
        return array(
            (int) hexdec(substr($color, 1, 2)),
            (int) hexdec(substr($color, 3, 2)),
            (int) hexdec(substr($color, 5, 2)),
        );
    }
}
