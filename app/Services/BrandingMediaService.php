<?php

namespace App\Services;

use App\Models\Company;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use Throwable;

class BrandingMediaService
{
    public const MAX_DIMENSION_PX = 512;

    public const MAX_SIGNATURE_HEIGHT_PX = 200;

    public const MAX_BASE64_DECODED_BYTES = 10485760;

    public const WEBP_QUALITY = 80;

    /**
     * @var list<string>
     */
    public const ALLOWED_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
    ];

    /**
     * Validate, resize (max 512px), force-encode to WebP, and store a company logo on the public disk.
     * Accepts either a standard UploadedFile or a cropped Base64 / Data URI image string.
     *
     * @throws ValidationException
     */
    public function storeCompanyLogo(UploadedFile|string $fileOrBase64, Company $company, ?string $oldPath = null): string
    {
        $image = $this->decodeValidatedImage($fileOrBase64, 'logo');
        $image->scaleDown(self::MAX_DIMENSION_PX, self::MAX_DIMENSION_PX);

        $binary = (string) $image->encodeUsingFormat(Format::WEBP, quality: self::WEBP_QUALITY);
        unset($image);

        $relativePath = "branding/companies/{$company->id}/logo_".Str::uuid()->toString().'.webp';
        Storage::disk('public')->put($relativePath, $binary);

        $this->deleteOldPublicFile($oldPath, $relativePath);

        return $relativePath;
    }

    /**
     * Validate, center-crop 1:1 (max 512x512), force-encode to WebP, and store a user avatar on the public disk.
     * Accepts either a standard UploadedFile or a cropped Base64 / Data URI image string.
     *
     * @throws ValidationException
     */
    public function storeUserAvatar(UploadedFile|string $fileOrBase64, User $user, ?string $oldPath = null): string
    {
        $image = $this->decodeValidatedImage($fileOrBase64, 'avatar');

        $side = max(1, min($image->width(), $image->height(), self::MAX_DIMENSION_PX));
        $image->cover($side, $side);

        $binary = (string) $image->encodeUsingFormat(Format::WEBP, quality: self::WEBP_QUALITY);
        unset($image);

        $relativePath = "branding/avatars/{$user->id}/avatar_".Str::uuid()->toString().'.webp';
        Storage::disk('public')->put($relativePath, $binary);

        $this->deleteOldPublicFile($oldPath, $relativePath);

        return $relativePath;
    }

    /**
     * Validate, scale down to max 200px height preserving aspect ratio, force-encode to transparent PNG,
     * and store a user's digital signature on the public disk.
     *
     * @throws ValidationException
     */
    public function storeUserSignature(UploadedFile|string $fileOrBase64, User $user, ?string $oldPath = null): string
    {
        $image = $this->decodeValidatedImage($fileOrBase64, 'signature');
        $image->scaleDown(height: self::MAX_SIGNATURE_HEIGHT_PX);

        $binary = (string) $image->encodeUsingFormat(Format::PNG);
        unset($image);

        $relativePath = "branding/signatures/{$user->id}/signature_".Str::uuid()->toString().'.png';
        Storage::disk('public')->put($relativePath, $binary);

        $this->deleteOldPublicFile($oldPath, $relativePath);

        return $relativePath;
    }

    /**
     * Validate MIME type / dimensions and decode either an UploadedFile or a Base64 / Data URI string via GD driver.
     *
     * @throws ValidationException
     */
    private function decodeValidatedImage(UploadedFile|string $source, string $field): ImageInterface
    {
        if (is_string($source)) {
            return $this->decodeValidatedBase64Image($source, $field);
        }

        $realPath = $source->getRealPath();
        if ($realPath === false || ! is_file($realPath)) {
            throw ValidationException::withMessages([
                $field => ['Berkas gambar tidak valid atau tidak dapat dibaca.'],
            ]);
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = (string) $finfo->file($realPath);

        if (! in_array($detectedMime, self::ALLOWED_MIME_TYPES, true)) {
            throw ValidationException::withMessages([
                $field => ['Format gambar harus berupa JPEG, PNG, WebP, atau GIF.'],
            ]);
        }

        $imageInfo = @getimagesize($realPath);
        if ($imageInfo === false || ($imageInfo[0] ?? 0) < 1 || ($imageInfo[1] ?? 0) < 1) {
            throw ValidationException::withMessages([
                $field => ['Berkas bukan merupakan gambar yang valid.'],
            ]);
        }

        try {
            $manager = ImageManager::usingDriver(GdDriver::class);

            return $manager->decodePath($realPath);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                $field => ['Gagal memproses berkas gambar. Pastikan berkas tidak rusak.'],
            ]);
        }
    }

    /**
     * Validate and decode a Base64 or Data URI image payload via GD driver.
     *
     * @throws ValidationException
     */
    private function decodeValidatedBase64Image(string $rawPayload, string $field): ImageInterface
    {
        $payload = trim($rawPayload);
        if ($payload === '') {
            throw ValidationException::withMessages([
                $field => ['Data gambar hasil pemotongan kosong atau tidak valid.'],
            ]);
        }

        if (str_starts_with($payload, 'data:')) {
            if (! preg_match('/^data:image\/(jpeg|jpg|png|webp|gif);base64,/i', $payload)) {
                throw ValidationException::withMessages([
                    $field => ['Format gambar harus berupa JPEG, PNG, WebP, atau GIF.'],
                ]);
            }
            $payload = (string) preg_replace('/^data:image\/(jpeg|jpg|png|webp|gif);base64,/i', '', $payload);
        }

        $normalized = preg_replace('/\s+/', '', $payload) ?? '';
        $binary = base64_decode($normalized, true);

        if ($binary === false || $binary === '') {
            throw ValidationException::withMessages([
                $field => ['Data gambar Base64 tidak valid atau rusak.'],
            ]);
        }

        if (strlen($binary) > self::MAX_BASE64_DECODED_BYTES) {
            throw ValidationException::withMessages([
                $field => ['Ukuran gambar hasil pemotongan melebihi batas maksimal 10 MB.'],
            ]);
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = (string) $finfo->buffer($binary);

        if (! in_array($detectedMime, self::ALLOWED_MIME_TYPES, true)) {
            throw ValidationException::withMessages([
                $field => ['Format gambar harus berupa JPEG, PNG, WebP, atau GIF.'],
            ]);
        }

        $imageInfo = @getimagesizefromstring($binary);
        if ($imageInfo === false || ($imageInfo[0] ?? 0) < 1 || ($imageInfo[1] ?? 0) < 1) {
            throw ValidationException::withMessages([
                $field => ['Berkas bukan merupakan gambar yang valid.'],
            ]);
        }

        try {
            $manager = ImageManager::usingDriver(GdDriver::class);

            return $manager->decodeBinary($binary);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                $field => ['Gagal memproses berkas gambar. Pastikan berkas tidak rusak.'],
            ]);
        }
    }

    /**
     * Remove a previously stored public branding file when replaced.
     */
    private function deleteOldPublicFile(?string $oldPath, string $newPath): void
    {
        if (! empty($oldPath) && $oldPath !== $newPath && Storage::disk('public')->exists($oldPath)) {
            Storage::disk('public')->delete($oldPath);
        }
    }
}
