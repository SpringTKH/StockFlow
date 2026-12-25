<?php

namespace App\Services;

use App\Models\Product;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class ProductImageService
{
    public const DISK = 'product_images';

    public const MAX_FILE_BYTES = 2 * 1024 * 1024;

    public const MIN_DIMENSION = 1;

    public const MAX_DIMENSION = 4096;

    /**
     * @var array<string, string>
     */
    private const ALLOWED_MIME_TO_EXTENSION = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /**
     * @var array<string, int>
     */
    private const ALLOWED_MIME_TO_IMAGETYPE = [
        'image/jpeg' => IMAGETYPE_JPEG,
        'image/png' => IMAGETYPE_PNG,
        'image/webp' => IMAGETYPE_WEBP,
    ];

    private const MANAGED_KEY_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\.(?:jpg|png|webp)\z/';

    public static function isManagedKey(?string $key): bool
    {
        return is_string($key) && preg_match(self::MANAGED_KEY_PATTERN, $key) === 1;
    }

    /**
     * Validate an uploaded file's actual bytes using finfo and getimagesize().
     *
     * Never trusts client-provided MIME types or filename extensions.
     *
     * @return array{mime: string, extension: string, width: int, height: int}
     */
    public function inspectUploadedFile(UploadedFile $file): array
    {
        if (! $file->isValid()) {
            throw ValidationException::withMessages([
                'image' => ['The uploaded image is invalid.'],
            ]);
        }

        $realPath = $file->getRealPath();
        if (! is_string($realPath) || $realPath === '' || ! is_file($realPath) || ! is_readable($realPath)) {
            throw ValidationException::withMessages([
                'image' => ['The uploaded image could not be read.'],
            ]);
        }

        $size = filesize($realPath);
        if ($size === false || $size <= 0) {
            throw ValidationException::withMessages([
                'image' => ['The uploaded image file is empty.'],
            ]);
        }

        if ($size > self::MAX_FILE_BYTES) {
            throw ValidationException::withMessages([
                'image' => ['The image must not exceed 2 MB.'],
            ]);
        }

        $detectedMime = $this->detectMime($realPath);

        if ($this->looksLikeSvg($realPath, $detectedMime)) {
            throw ValidationException::withMessages([
                'image' => ['SVG images are not supported. Upload a JPEG, PNG, or WebP image.'],
            ]);
        }

        if ($detectedMime === null || ! array_key_exists($detectedMime, self::ALLOWED_MIME_TO_EXTENSION)) {
            throw ValidationException::withMessages([
                'image' => ['The image must be a valid JPEG, PNG, or WebP file.'],
            ]);
        }

        $imageInfo = @getimagesize($realPath);
        if ($imageInfo === false || ! isset($imageInfo[0], $imageInfo[1], $imageInfo[2])) {
            throw ValidationException::withMessages([
                'image' => ['The uploaded file is not a valid image.'],
            ]);
        }

        $width = (int) $imageInfo[0];
        $height = (int) $imageInfo[1];
        $imageType = (int) $imageInfo[2];

        if ($imageType !== self::ALLOWED_MIME_TO_IMAGETYPE[$detectedMime]) {
            throw ValidationException::withMessages([
                'image' => ['The uploaded file content does not match a valid JPEG, PNG, or WebP image.'],
            ]);
        }

        if (
            $width < self::MIN_DIMENSION
            || $height < self::MIN_DIMENSION
            || $width > self::MAX_DIMENSION
            || $height > self::MAX_DIMENSION
        ) {
            throw ValidationException::withMessages([
                'image' => ['The image dimensions must be between 1x1 and 4096x4096 pixels.'],
            ]);
        }

        return [
            'mime' => $detectedMime,
            'extension' => self::ALLOWED_MIME_TO_EXTENSION[$detectedMime],
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * Store a new managed product image and update products.image_reference atomically.
     *
     * - Locks the Product row before mutating image_reference.
     * - Removes the newly written file immediately if the database transaction fails.
     * - Deletes any previously managed file strictly inside DB::afterCommit().
     *
     * @param  null|callable(Product): void  $afterDatabaseSave  Test/verification hook invoked inside the DB transaction after save().
     */
    public function upload(
        Product $product,
        UploadedFile $file,
        ?callable $afterDatabaseSave = null,
    ): Product {
        $verified = $this->inspectUploadedFile($file);
        $newKey = strtolower((string) Str::uuid()).'.'.$verified['extension'];
        $realPath = $file->getRealPath();

        if (! is_string($realPath) || $realPath === '') {
            throw ValidationException::withMessages([
                'image' => ['The uploaded image could not be read.'],
            ]);
        }

        $stream = fopen($realPath, 'rb');
        if ($stream === false) {
            throw ValidationException::withMessages([
                'image' => ['The uploaded image could not be read.'],
            ]);
        }

        $storedNewFile = false;

        try {
            $written = Storage::disk(self::DISK)->put($newKey, $stream);

            if ($written === false) {
                throw new RuntimeException('Failed to store uploaded product image.');
            }

            $storedNewFile = true;
        } catch (Throwable $exception) {
            if (is_resource($stream)) {
                fclose($stream);
            }

            $this->deleteManagedFileQuietly($newKey);

            throw $exception;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        try {
            return DB::transaction(function () use ($product, $newKey, $afterDatabaseSave): Product {
                $lockedProduct = Product::query()
                    ->lockForUpdate()
                    ->findOrFail($product->getKey());

                $previousKey = $lockedProduct->image_reference;
                $lockedProduct->image_reference = $newKey;
                $lockedProduct->save();

                if ($afterDatabaseSave !== null) {
                    $afterDatabaseSave($lockedProduct);
                }

                if ($previousKey !== null && $previousKey !== $newKey && self::isManagedKey($previousKey)) {
                    DB::afterCommit(function () use ($previousKey): void {
                        $this->deleteManagedFileQuietly($previousKey);
                    });
                }

                return $lockedProduct->load(['category', 'prices']);
            });
        } catch (Throwable $exception) {
            if ($storedNewFile) {
                $this->deleteManagedFileQuietly($newKey);
            }

            throw $exception;
        }
    }

    /**
     * Clear a product's image reference atomically and delete any managed file only after commit.
     *
     * Idempotent when image_reference is already null.
     *
     * @param  null|callable(Product): void  $afterDatabaseSave  Test/verification hook invoked inside the DB transaction after save().
     */
    public function delete(
        Product $product,
        ?callable $afterDatabaseSave = null,
    ): Product {
        return DB::transaction(function () use ($product, $afterDatabaseSave): Product {
            $lockedProduct = Product::query()
                ->lockForUpdate()
                ->findOrFail($product->getKey());

            $previousKey = $lockedProduct->image_reference;

            if ($previousKey === null) {
                return $lockedProduct->load(['category', 'prices']);
            }

            $lockedProduct->image_reference = null;
            $lockedProduct->save();

            if ($afterDatabaseSave !== null) {
                $afterDatabaseSave($lockedProduct);
            }

            if (self::isManagedKey($previousKey)) {
                DB::afterCommit(function () use ($previousKey): void {
                    $this->deleteManagedFileQuietly($previousKey);
                });
            }

            return $lockedProduct->load(['category', 'prices']);
        });
    }

    /**
     * Safely resolve a stored managed product image key to an absolute path and verified MIME type.
     *
     * Rejects null, non-managed keys, path traversal, symlinks escaping the private root,
     * missing files, or files whose actual MIME type is outside the JPEG/PNG/WebP allowlist.
     *
     * @return array{path: string, mime: string}|null
     */
    public function resolveReadableImage(?string $imageReference): ?array
    {
        if (! self::isManagedKey($imageReference)) {
            return null;
        }

        $rootConfig = config('filesystems.disks.'.self::DISK.'.root');
        if (! is_string($rootConfig) || trim($rootConfig) === '') {
            return null;
        }

        $realRoot = realpath($rootConfig);
        if ($realRoot === false || ! is_dir($realRoot)) {
            return null;
        }

        $candidatePath = $realRoot.DIRECTORY_SEPARATOR.$imageReference;
        $realPath = realpath($candidatePath);

        if ($realPath === false || ! is_file($realPath) || ! is_readable($realPath)) {
            return null;
        }

        $normalizedRoot = rtrim($realRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        if (! str_starts_with($realPath, $normalizedRoot)) {
            return null;
        }

        $mime = $this->detectMime($realPath);
        if ($mime === null || ! array_key_exists($mime, self::ALLOWED_MIME_TO_EXTENSION)) {
            return null;
        }

        return [
            'path' => $realPath,
            'mime' => $mime,
        ];
    }

    public function deleteManagedFileQuietly(string $key): void
    {
        if (! self::isManagedKey($key)) {
            return;
        }

        try {
            $disk = Storage::disk(self::DISK);
            if ($disk->exists($key)) {
                $disk->delete($key);
            }
        } catch (Throwable $exception) {
            Log::warning('Failed to delete managed product image file.', [
                'exception_type' => $exception::class,
            ]);
        }
    }

    private function detectMime(string $filePath): ?string
    {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detected = $finfo->file($filePath);

        return is_string($detected) && $detected !== '' ? strtolower($detected) : null;
    }

    private function looksLikeSvg(string $filePath, ?string $detectedMime): bool
    {
        if ($detectedMime === 'image/svg+xml' || $detectedMime === 'image/svg') {
            return true;
        }

        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            return false;
        }

        try {
            $snippet = fread($handle, 1024);
        } finally {
            fclose($handle);
        }

        if (! is_string($snippet) || $snippet === '') {
            return false;
        }

        $trimmed = ltrim($snippet, "\xEF\xBB\xBF \t\r\n");

        return preg_match('/\A<svg[\s>]/i', $trimmed) === 1
            || (str_starts_with($trimmed, '<?xml') && preg_match('/<svg[\s>]/i', $trimmed) === 1);
    }
}
