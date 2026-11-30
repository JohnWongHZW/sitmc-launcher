<?php

namespace SITMinecraft\Launcher\Skin;

/**
 * Pure validation rules for textures uploaded through the launcher skin API.
 *
 * Keeping these rules framework-free lets them mirror Blessing Skin's web
 * SkinlibController exactly while remaining directly testable without booting
 * Laravel.
 */
final class TextureRules
{
    public const DEFAULT_MAX_TEXTURE_WIDTH = 8192;

    public const MIN_MAX_TEXTURE_WIDTH = 64;

    public const TYPES = ['steve', 'alex', 'cape'];

    /**
     * Resolves the site's configured `max_texture_width` option to a safe pixel
     * ceiling, defaulting to Blessing Skin's own 8192px cap when unset.
     */
    public static function resolveMaxWidth(mixed $configured): int
    {
        if (is_int($configured) || (is_string($configured) && ctype_digit(trim($configured)))) {
            $value = (int) trim((string) $configured);

            if ($value >= self::MIN_MAX_TEXTURE_WIDTH) {
                return $value;
            }
        }

        return self::DEFAULT_MAX_TEXTURE_WIDTH;
    }

    /**
     * Returns the reason a texture of `$type` cannot have the given dimensions,
     * or null when valid.
     *
     * Mirrors Blessing Skin's web upload rules (`SkinlibController::handleUpload`):
     * - width and height must be positive, <= `$maxWidth`, and multiples of 64x32;
     * - `steve` (classic) accepts both 1:1 (modern 64x64+) and 2:1 (legacy 64x32+);
     * - `alex` (slim) accepts 1:1 (64x64+) only;
     * - `cape` accepts 2:1 (64x32+, 512x256, 1280x640, 2048x1024, ...) only.
     */
    public static function dimensionProblem(
        string $type,
        int $width,
        int $height,
        int $maxWidth = self::DEFAULT_MAX_TEXTURE_WIDTH
    ): ?string {
        $maxWidth = self::resolveMaxWidth($maxWidth);

        if ($width <= 0 || $height <= 0 || $width > $maxWidth || $height > $maxWidth) {
            return "A texture cannot be {$width}x{$height} (maximum {$maxWidth}px).";
        }

        if ($width % 64 !== 0 || $height % 32 !== 0) {
            return "A texture must be a multiple of 64x32; got {$width}x{$height}.";
        }

        $isSquare = $width === $height;
        $isTwoToOne = $width === $height * 2;

        if ($type === 'cape') {
            return $isTwoToOne
                ? null
                : "A cape must be twice as wide as it is tall; got {$width}x{$height}.";
        }

        if ($type === 'alex') {
            return $isSquare
                ? null
                : "The slim model needs a square texture; got {$width}x{$height}.";
        }

        if ($type === 'steve') {
            return ($isSquare || $isTwoToOne)
                ? null
                : "A skin must be square or twice as wide as it is tall; got {$width}x{$height}.";
        }

        return 'Type must be steve, alex or cape.';
    }

    /**
     * Validates a texture name against Blessing Skin's `texture_name_regexp`
     * option, supporting both delimited regexes (e.g. `/^[\w-]+$/u`, Laravel's
     * standard `regex:` format) and undelimited patterns.
     */
    public static function nameAllowed(string $name, mixed $regexp): bool
    {
        if (! is_string($regexp)) {
            return true;
        }

        $regexp = trim($regexp);

        if ($regexp === '') {
            return true;
        }

        $pattern = self::normalizeRegex($regexp);
        $matched = @preg_match($pattern, $name);

        if ($matched === false) {
            // An unparseable admin regexp should fail open like Blessing Skin's
            // empty regexp rather than silently breaking every upload.
            return true;
        }

        return $matched === 1;
    }

    /**
     * Whether two texture types belong to the same equippable slot (`cape` vs skin).
     */
    public static function sameSlotCategory(string $leftType, string $rightType): bool
    {
        return ($leftType === 'cape') === ($rightType === 'cape');
    }

    private static function normalizeRegex(string $regexp): string
    {
        if (strlen($regexp) >= 2) {
            $delimiter = $regexp[0];
            $isDelimiter = ! ctype_alnum($delimiter) && $delimiter !== '\\' && ! ctype_space($delimiter);

            if ($isDelimiter) {
                $lastPos = strrpos($regexp, $delimiter);

                if ($lastPos !== false && $lastPos > 0) {
                    $flags = substr($regexp, $lastPos + 1);

                    if ($flags === '' || preg_match('/^[imsxuADSUXJ]+$/', $flags) === 1) {
                        return $regexp;
                    }
                }
            }
        }

        return '/'.str_replace('/', '\/', $regexp).'/u';
    }
}
