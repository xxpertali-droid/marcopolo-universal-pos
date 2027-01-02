<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * Assigns role-appropriate professional avatars to the seeded demo staff.
 *
 * Manifest: database/seeders/data/demo_avatar_manifest.json (built by
 * scripts/build_role_avatars.py from the demo users export). Each avatar is an
 * original illustration whose uniform/headwear/badge matches the person's role
 * and vertical — no stock photographs of real people are misattributed.
 *
 * Safety rules:
 *  - the super_owner is never touched;
 *  - a user who already has an avatar that is not one of ours is left alone;
 *  - the manifest entry must match the user's email (ids differ between DBs);
 *  - when the artwork file is missing on a fresh checkout a deterministic GD
 *    initials avatar is generated so seeding stays repeatable.
 */
class DemoAvatarSeeder
{
    private const ACCENT = [
        'retail' => '#C2410C',
        'grocery' => '#15803D',
        'restaurant' => '#B91C1C',
        'bakery' => '#B45309',
        'medical' => '#1D4ED8',
        'hotel' => '#6D28D9',
        'catering' => '#BE123C',
        'wholesale' => '#0F766E',
        'electronics' => '#0369A1',
        'garments' => '#BE185D',
        'general' => '#334155',
    ];

    public function seed(): array
    {
        $manifestPath = database_path('seeders/data/demo_avatar_manifest.json');
        if (! is_file($manifestPath)) {
            return ['applied' => 0, 'unchanged' => 0, 'preserved' => 0, 'missing_user' => 0, 'missing_file' => 0, 'generated' => 0, 'note' => 'manifest not found'];
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($manifest)) {
            return ['applied' => 0, 'unchanged' => 0, 'preserved' => 0, 'missing_user' => 0, 'missing_file' => 0, 'generated' => 0, 'note' => 'manifest invalid'];
        }

        $stats = ['applied' => 0, 'unchanged' => 0, 'preserved' => 0, 'missing_user' => 0, 'missing_file' => 0, 'generated' => 0];

        foreach ($manifest as $entry) {
            $email = $entry['email'] ?? null;
            $path = $entry['avatar_path'] ?? null;
            if (! $email || ! $path) {
                continue;
            }

            $user = User::where('email', $email)->first();
            if (! $user) {
                $stats['missing_user']++;

                continue;
            }
            if ($user->role === 'super_owner') {
                $stats['preserved']++;

                continue;
            }

            $current = $user->avatar;
            $isOurs = $current !== null && str_starts_with((string) $current, 'avatars/demo/');
            if ($current !== null && $current !== '' && ! $isOurs) {
                // Never overwrite an avatar the account uploaded itself.
                $stats['preserved']++;

                continue;
            }

            if (! Storage::disk('public')->exists($path)) {
                if (! $this->generateInitials($user, (string) ($entry['business_type'] ?? 'general'), $path)) {
                    $stats['missing_file']++;

                    continue;
                }
                $stats['generated']++;
            }

            if ($current !== $path) {
                $user->avatar = $path;
                $user->save();
                $stats['applied']++;
            } else {
                $stats['unchanged']++;
            }
        }

        return $stats;
    }

    /**
     * Deterministic GD fallback: accent disc with the person's initials.
     */
    private function generateInitials(User $user, string $vertical, string $path): bool
    {
        if (! function_exists('imagecreatetruecolor')) {
            return false;
        }

        $size = 512;
        $img = imagecreatetruecolor($size, $size);
        $accentHex = self::ACCENT[$vertical] ?? self::ACCENT['general'];
        $accent = $this->gdColor($img, $accentHex);
        $soft = $this->gdColor($img, $this->tint($accentHex, 0.88));
        $white = imagecolorallocate($img, 255, 255, 255);
        imagefilledrectangle($img, 0, 0, $size, $size, $soft);
        imagefilledellipse($img, 256, 256, 380, 380, $accent);

        $initials = $this->initials((string) $user->name);
        $font = $this->gdFontPath();
        if ($font !== null) {
            $box = imagettfbbox(150, 0, $font, $initials);
            if ($box !== false) {
                $w = abs($box[2] - $box[0]);
                $h = abs($box[7] - $box[1]);
                imagettftext($img, 150, 0, (int) ((512 - $w) / 2), (int) ((512 + $h) / 2), $white, $font, $initials);
            }
        } else {
            imagestring($img, 5, 236, 248, $initials, $white);
        }

        $absolute = Storage::disk('public')->path($path);
        if (! is_dir(dirname($absolute))) {
            @mkdir(dirname($absolute), 0775, true);
        }
        $ok = imagejpeg($img, $absolute, 90);
        imagedestroy($img);

        return $ok && is_file($absolute);
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = mb_substr($parts[0] ?? '', 0, 1);
        $last = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';

        return strtoupper($first.$last) ?: 'MP';
    }

    private function tint(string $hex, float $whiteMix): string
    {
        $hex = ltrim($hex, '#');
        $out = '#';
        foreach ([0, 2, 4] as $i) {
            $c = (int) hexdec(substr($hex, $i, 2));
            $out .= str_pad(dechex((int) round($c + (255 - $c) * $whiteMix)), 2, '0', STR_PAD_LEFT);
        }

        return $out;
    }

    private function gdColor(\GdImage $img, string $hex): int
    {
        $hex = ltrim($hex, '#');

        return (int) imagecolorallocate($img, (int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2)));
    }

    private function gdFontPath(): ?string
    {
        foreach ([
            storage_path('fonts/DejaVuSans-Bold.ttf'),
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            'C:/Windows/Fonts/segoeuib.ttf',
            'C:/Windows/Fonts/arialbd.ttf',
        ] as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }
}
