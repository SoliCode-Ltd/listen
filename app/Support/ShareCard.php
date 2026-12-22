<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * The picture chat apps and social sites show for a shared voice's link (1200×630 JPEG): the
 * voice's portrait in the glowing circles, a play button, the Listen logo and the voice's length
 * (or the orb, for a member's own voice and a dialogue). Put together with GD from the layers in
 * public/images/share (made by scripts/ui/share-card-layers.mjs), so the server needs no browser
 * and no font: the picture holds no words, only the logo's picture and the digits' pictures.
 *
 * Each picture is made once and kept in storage/app/share-cards, named by what it shows; a voice's
 * links share it. Null when GD cannot make it: the page then names the site's own picture.
 */
final class ShareCard
{
    /** Part of every kept picture's name: change it when the look changes, and old pictures are left behind. */
    public const VERSION = 1;

    private const DIR = 'images/share';

    /** The kept picture's path (made now if needed), or null when it cannot be made. */
    public static function file(?string $avatar, string $locale, ?string $duration): ?string
    {
        $locale = $locale === 'en' ? 'en' : 'ar';
        $avatarFile = $avatar !== null ? public_path(SpeakerAvatar::DIR.'/'.$avatar.'.webp') : null;
        if ($avatarFile !== null && (! is_file($avatarFile) || ! function_exists('imagecreatefromwebp'))) {
            $avatarFile = null;
        }
        $duration = $duration !== null && preg_match('/^\d{1,2}:\d{2}$/', $duration) === 1 ? $duration : null;

        $key = sha1(json_encode([self::VERSION, $avatarFile !== null ? $avatar : null, $avatarFile !== null ? filemtime($avatarFile) : 0, $locale, $duration]));
        $dir = storage_path('app/share-cards');
        $path = $dir.'/'.$key.'.jpg';
        if (is_file($path) && filesize($path) > 0) {
            return $path;
        }

        try {
            if (! function_exists('imagecreatefromjpeg') || ! function_exists('imagejpeg')) {
                return null;
            }
            $image = self::build($avatarFile, $locale, $duration);
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            // Written aside and moved into place, so a picture asked for twice at once is never read half made.
            $temporary = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
            $written = imagejpeg($image, $temporary, 86);
            imagedestroy($image);
            if (! $written || ! @rename($temporary, $path)) {
                @unlink($temporary);

                return null;
            }

            return $path;
        } catch (\Throwable $e) {
            Log::warning('Share card could not be made.', ['avatar' => $avatar, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** @return \GdImage */
    private static function build(?string $avatarFile, string $locale, ?string $duration)
    {
        $layout = json_decode((string) file_get_contents(public_path(self::DIR.'/layout.json')), true);
        $card = imagecreatefromjpeg(public_path(self::DIR.'/'.($avatarFile !== null ? 'bg-face.jpg' : 'bg-orb.jpg')));
        if ($card === false) {
            throw new \RuntimeException('background');
        }
        imagealphablending($card, true);

        if ($avatarFile !== null) {
            self::portrait($card, $avatarFile, (int) $layout['face']['cx'], (int) $layout['face']['cy'], (int) $layout['face']['r']);
        }

        self::layer($card, 'play.png', (int) $layout['play']['x'], (int) $layout['play']['y']);
        $logo = $layout['logo_'.$locale];
        self::layer($card, 'logo-'.$locale.'.png', (int) $logo['x'], (int) $logo['y']);

        if ($duration !== null) {
            $pill = $layout['pill'.strlen($duration)] ?? null;
            if (is_array($pill)) {
                self::layer($card, 'pill'.strlen($duration).'.png', (int) $pill['x'], (int) $pill['y']);
                foreach (str_split($duration) as $i => $mark) {
                    $slot = $pill['slots'][$i];
                    self::layer($card, 'digits/'.($mark === ':' ? 'colon' : $mark).'.png', (int) round($pill['x'] + $slot[0]), (int) round($pill['y'] + $slot[1]));
                }
            }
        }

        return $card;
    }

    /** A picture from the layers, laid on with its own transparency. */
    private static function layer($card, string $file, int $x, int $y): void
    {
        $layer = imagecreatefrompng(public_path(self::DIR.'/'.$file));
        if ($layer === false) {
            throw new \RuntimeException($file);
        }
        imagecopy($card, $layer, $x, $y, 0, 0, imagesx($layer), imagesy($layer));
        imagedestroy($layer);
    }

    /** The portrait, cut to a smooth circle of radius $r around ($cx, $cy). */
    private static function portrait($card, string $file, int $cx, int $cy, int $r): void
    {
        $source = imagecreatefromwebp($file);
        if ($source === false) {
            throw new \RuntimeException('portrait');
        }
        $size = 2 * $r;
        $face = imagecreatetruecolor($size, $size);
        imagecopyresampled($face, $source, 0, 0, 0, 0, $size, $size, imagesx($source), imagesy($source));
        imagedestroy($source);

        $x0 = $cx - $r;
        $y0 = $cy - $r;
        $centre = $r - 0.5;
        for ($y = 0; $y < $size; $y++) {
            $dy = $y - $centre;
            for ($x = 0; $x < $size; $x++) {
                $dx = $x - $centre;
                // How much of this pixel lies inside the circle: 1 inside, 0 outside, a blend on the edge.
                $cover = $r - sqrt($dx * $dx + $dy * $dy) + 0.5;
                if ($cover <= 0) {
                    continue;
                }
                $rgb = imagecolorat($face, $x, $y);
                $alpha = $cover >= 1 ? 0 : (int) round(127 * (1 - $cover));
                imagesetpixel($card, $x0 + $x, $y0 + $y, imagecolorallocatealpha($card, ($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF, $alpha));
            }
        }
        imagedestroy($face);
    }
}
