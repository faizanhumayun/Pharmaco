<?php

namespace App\Domain\Businesses\Actions;

use App\Models\Business;
use App\Models\BusinessLogo;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Puts a logo on a business's bills, or takes it off.
 *
 * Whatever is uploaded is drawn again as a small PNG: sharp on paper, light
 * enough to travel with every backup, and never the file as it was sent.
 */
class SetBusinessLogo
{
    /** Twice what the A4 heading needs, so it prints sharp. */
    private const WIDTH = 600;

    private const HEIGHT = 300;

    /** Without PHP's image library the file is kept as it is, so it must be small. */
    private const PLAIN_LIMIT = 300 * 1024;

    /** @param  ?UploadedFile  $file  null takes the logo off */
    public function handle(Business $business, ?UploadedFile $file, User $by): void
    {
        if ($file === null) {
            if (BusinessLogo::forBusiness($business)->delete() === 0) {
                return;
            }
        } else {
            BusinessLogo::forBusiness($business)->updateOrCreate(
                ['business_id' => $business->id],
                ['image' => $this->picture($file)],
            );
        }

        $business->unsetRelation('logo');

        activity()->performedOn($business)->causedBy($by)->event('business.logo')
            ->log($file === null ? 'Logo removed from bills' : 'Logo on bills changed');
    }

    private function picture(UploadedFile $file): string
    {
        $bytes = (string) $file->get();

        if (! function_exists('imagecreatefromstring')) {
            if (strlen($bytes) > self::PLAIN_LIMIT) {
                throw ValidationException::withMessages(['logo' => 'This picture is too large. Choose one smaller than 300 KB.']);
            }

            return 'data:'.$file->getMimeType().';base64,'.base64_encode($bytes);
        }

        $from = @imagecreatefromstring($bytes);

        if ($from === false) {
            throw ValidationException::withMessages(['logo' => 'This picture could not be read. Save it as PNG or JPG and try again.']);
        }

        [$w, $h] = [imagesx($from), imagesy($from)];
        $scale = min(1, self::WIDTH / $w, self::HEIGHT / $h);
        [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];

        $to = imagecreatetruecolor($nw, $nh);
        imagealphablending($to, false);
        imagesavealpha($to, true);
        imagefill($to, 0, 0, imagecolorallocatealpha($to, 255, 255, 255, 127));
        imagecopyresampled($to, $from, 0, 0, 0, 0, $nw, $nh, $w, $h);

        ob_start();
        imagepng($to, null, 9);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }
}
