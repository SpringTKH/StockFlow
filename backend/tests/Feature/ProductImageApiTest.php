<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\User;
use App\Services\ProductImageService;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Build a minimal valid PNG binary with the requested dimensions (no GD extension required).
 */
function makePngBytes(int $width = 1, int $height = 1, int $extraTextBytes = 0): string
{
    $chunk = static function (string $type, string $data): string {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    };

    $ihdr = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
    $idat = gzcompress("\x00\xFF\x00\x00");
    $extra = $extraTextBytes > 0
        ? $chunk('tEXt', "Comment\x00".str_repeat('A', $extraTextBytes))
        : '';

    return "\x89PNG\r\n\x1a\n"
        .$chunk('IHDR', $ihdr)
        .$extra
        .$chunk('IDAT', (string) $idat)
        .$chunk('IEND', '');
}

/**
 * Minimal valid 1x1 JPEG binary (verified by finfo as image/jpeg and getimagesize as IMAGETYPE_JPEG).
 */
function makeJpegBytes(): string
{
    return (string) base64_decode(
        '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/'.
        '2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAABAAEDASIAAhEBAxEB/8QA'.
        'FAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/xAAUAQEAAAAAAAAAAAAAAAAAAAAA/8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAwD'.
        'AQACEQMRAD8AKwA//9k=',
        true,
    );
}

/**
 * Minimal valid 1x1 lossless WebP binary (verified by finfo as image/webp and getimagesize as IMAGETYPE_WEBP).
 */
function makeWebpBytes(): string
{
    return (string) base64_decode(
        'UklGRh4AAABXRUJQVlA4TBEAAAAvAAAAAAfQ//73v/+BiOh/AAA=',
        true,
    );
}

function makeUploadedFileFromBytes(
    string $bytes,
    string $clientFilename,
    string $clientMime,
    array &$tempFiles,
): UploadedFile {
    $path = tempnam(sys_get_temp_dir(), 'sf-img-');
    expect($path)->toBeString();
    file_put_contents($path, $bytes);
    $tempFiles[] = $path;

    return new UploadedFile($path, $clientFilename, $clientMime, null, true);
}

beforeEach(function () {
    $this->imageDiskRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stockflow-prod-img-'.Str::uuid();
    mkdir($this->imageDiskRoot, 0755, true);
    config()->set('filesystems.disks.product_images.root', $this->imageDiskRoot);
    Storage::forgetDisk(ProductImageService::DISK);

    $this->createdProductIds = [];
    $this->createdCategoryIds = [];
    $this->createdUserIds = [];
    $this->tempFiles = [];

    foreach (['Admin', 'Manager', 'Staff', 'Viewer', 'Customer'] as $roleName) {
        Role::query()->firstOrCreate(['role_name' => $roleName]);
    }
});

afterEach(function () {
    foreach ($this->createdProductIds as $productId) {
        ProductPrice::query()->where('product_id', $productId)->delete();
        Product::query()->where('id', $productId)->delete();
    }

    foreach ($this->createdCategoryIds as $categoryId) {
        Category::query()->where('id', $categoryId)->delete();
    }

    foreach ($this->createdUserIds as $userId) {
        DB::table('user_role')->where('user_id', $userId)->delete();
        User::query()->where('id', $userId)->delete();
    }

    foreach ($this->tempFiles as $file) {
        if (is_string($file) && file_exists($file)) {
            @unlink($file);
        }
    }

    if (is_dir($this->imageDiskRoot)) {
        $items = scandir($this->imageDiskRoot);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $full = $this->imageDiskRoot.DIRECTORY_SEPARATOR.$item;
                if (is_file($full)) {
                    @unlink($full);
                }
            }
        }
        @rmdir($this->imageDiskRoot);
    }

    Storage::forgetDisk(ProductImageService::DISK);
});

function createProductImageTestUser(
    object $test,
    array $roleNames,
    ?string $country = null,
): User {
    $user = new User;
    $user->name = 'Img Test '.implode('-', $roleNames ?: ['NoRole']);
    $user->email = 'img-'.Str::uuid().'@example.test';
    $user->password = Hash::make('StrongTestPassword123!');
    $user->account_country = $country;
    $user->save();

    if ($roleNames !== []) {
        $roleIds = Role::query()->whereIn('role_name', $roleNames)->pluck('id')->all();
        $user->roles()->sync($roleIds);
    }

    $test->createdUserIds[] = $user->getKey();

    return $user;
}

function createProductImageFixture(
    object $test,
    bool $productActive = true,
    bool $categoryActive = true,
    ?string $imageReference = null,
    array $currencies = ['MYR'],
): Product {
    $category = new Category;
    $category->name = 'Img Cat '.Str::uuid();
    $category->is_active = $categoryActive;
    $category->save();
    $test->createdCategoryIds[] = $category->getKey();

    $product = new Product;
    $product->name = 'Img Product '.Str::uuid();
    $product->sku = 'IMG-'.strtoupper(Str::random(10));
    $product->description = 'Product for image testing';
    $product->category_id = $category->getKey();
    $product->image_reference = $imageReference;
    $product->is_active = $productActive;
    $product->save();
    $test->createdProductIds[] = $product->getKey();

    foreach ($currencies as $currency) {
        $price = new ProductPrice;
        $price->product_id = $product->getKey();
        $price->currency_code = $currency;
        $price->selling_price = '25.00';
        $price->cost_price = '10.00';
        $price->price_version = 1;
        $price->save();
    }

    return $product->fresh(['category', 'prices']);
}

test('Admin can upload JPEG, PNG, and WebP images with UUID v4 keys derived from verified MIME', function (
    string $format,
    string $bytes,
    string $clientFilename,
    string $clientMime,
    string $expectedExtension,
    string $expectedMime,
) {
    $admin = createProductImageTestUser($this, ['Admin']);
    $product = createProductImageFixture($this);

    $upload = makeUploadedFileFromBytes($bytes, $clientFilename, $clientMime, $this->tempFiles);

    $response = $this->actingAs($admin, 'web')
        ->post("/api/products/{$product->getKey()}/image", ['image' => $upload], ['Accept' => 'application/json']);

    $response->assertOk();

    $storedKey = $response->json('data.image_reference');
    expect($storedKey)->toBeString()
        ->and(ProductImageService::isManagedKey($storedKey))->toBeTrue()
        ->and(str_ends_with($storedKey, '.'.$expectedExtension))->toBeTrue()
        ->and($storedKey)->not->toContain($clientFilename)
        ->and(Storage::disk(ProductImageService::DISK)->exists($storedKey))->toBeTrue();

    $getResponse = $this->get("/api/products/{$product->getKey()}/image");
    $getResponse->assertOk()
        ->assertHeader('Content-Type', $expectedMime)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Disposition', 'inline');

    expect($getResponse->headers->get('Cache-Control'))
        ->toContain('private')
        ->toContain('no-store');
})->with([
    'JPEG with spoofed client extension and MIME' => ['jpeg', makeJpegBytes(), 'spoof.png', 'image/png', 'jpg', 'image/jpeg'],
    'PNG with spoofed SVG client extension' => ['png', makePngBytes(16, 16), 'spoof.svg', 'image/svg+xml', 'png', 'image/png'],
    'WebP image' => ['webp', makeWebpBytes(), 'photo.webp', 'image/webp', 'webp', 'image/webp'],
]);

test('SVG uploads are rejected even when disguised with a PNG filename and MIME type', function (string $svgPayload) {
    $admin = createProductImageTestUser($this, ['Admin']);
    $product = createProductImageFixture($this);

    $upload = makeUploadedFileFromBytes($svgPayload, 'disguised.png', 'image/png', $this->tempFiles);

    $response = $this->actingAs($admin, 'web')
        ->post("/api/products/{$product->getKey()}/image", ['image' => $upload], ['Accept' => 'application/json']);

    $response->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['error' => ['errors' => ['image']]]);

    expect($product->fresh()->image_reference)->toBeNull()
        ->and(Storage::disk(ProductImageService::DISK)->allFiles())->toBe([]);
})->with([
    'plain SVG' => ['<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>'],
    'XML-prefixed SVG' => ['<?xml version="1.0" encoding="UTF-8"?><svg xmlns="http://www.w3.org/2000/svg"></svg>'],
]);

test('oversized files (> 2 MB), invalid dimensions (> 4096), and MIME/content mismatches are rejected', function () {
    $admin = createProductImageTestUser($this, ['Admin']);
    $product = createProductImageFixture($this);

    // 1. Oversized valid PNG (> 2 MB)
    $oversizedBytes = makePngBytes(1, 1, (2 * 1024 * 1024) + 128);
    $oversized = makeUploadedFileFromBytes($oversizedBytes, 'big.png', 'image/png', $this->tempFiles);

    $this->actingAs($admin, 'web')
        ->post("/api/products/{$product->getKey()}/image", ['image' => $oversized], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    // 2. Width exceeding 4096 pixels
    $tooWide = makeUploadedFileFromBytes(makePngBytes(4097, 1), 'wide.png', 'image/png', $this->tempFiles);

    $this->actingAs($admin, 'web')
        ->post("/api/products/{$product->getKey()}/image", ['image' => $tooWide], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    // 3. Height exceeding 4096 pixels
    $tooTall = makeUploadedFileFromBytes(makePngBytes(1, 4097), 'tall.png', 'image/png', $this->tempFiles);

    $this->actingAs($admin, 'web')
        ->post("/api/products/{$product->getKey()}/image", ['image' => $tooTall], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    // 4. MIME/content mismatch: PNG magic header with corrupted/non-image payload
    $corruptedPng = makeUploadedFileFromBytes("\x89PNG\r\n\x1a\nnot-a-real-image-body", 'fake.png', 'image/png', $this->tempFiles);

    $this->actingAs($admin, 'web')
        ->post("/api/products/{$product->getKey()}/image", ['image' => $corruptedPng], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    // 5. Plain text file disguised as JPEG
    $textFile = makeUploadedFileFromBytes('hello world plain text', 'photo.jpg', 'image/jpeg', $this->tempFiles);

    $this->actingAs($admin, 'web')
        ->post("/api/products/{$product->getKey()}/image", ['image' => $textFile], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_ERROR');

    expect($product->fresh()->image_reference)->toBeNull()
        ->and(Storage::disk(ProductImageService::DISK)->allFiles())->toBe([]);
});

function actAsImageActor(object $test, ?User $user): object
{
    auth()->guard('web')->logout();
    auth()->guard('sanctum')->forgetUser();

    if ($user === null) {
        return $test;
    }

    return $test->actingAs($user, 'web')->actingAs($user, 'sanctum');
}

test('upload and delete authorization allows Admin and Manager and denies all other roles and unauthenticated visitors', function () {
    $product = createProductImageFixture($this);

    // Unauthenticated visitor -> 401
    $upload1 = makeUploadedFileFromBytes(makePngBytes(), 'v.png', 'image/png', $this->tempFiles);
    actAsImageActor($this, null)
        ->post("/api/products/{$product->getKey()}/image", ['image' => $upload1], ['Accept' => 'application/json'])
        ->assertStatus(401)
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    actAsImageActor($this, null)
        ->deleteJson("/api/products/{$product->getKey()}/image")
        ->assertStatus(401)
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    // Unauthorized roles -> 403
    foreach ([['Staff'], ['Viewer'], ['Customer'], [], ['Admin', 'Staff']] as $deniedRoles) {
        $actor = createProductImageTestUser($this, $deniedRoles, $deniedRoles === ['Customer'] ? 'MY' : null);
        $uploadDenied = makeUploadedFileFromBytes(makePngBytes(), 'denied.png', 'image/png', $this->tempFiles);

        actAsImageActor($this, $actor)
            ->post("/api/products/{$product->getKey()}/image", ['image' => $uploadDenied], ['Accept' => 'application/json'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        actAsImageActor($this, $actor)
            ->deleteJson("/api/products/{$product->getKey()}/image")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }

    // Manager and Admin+Manager -> 200 upload & delete
    foreach ([['Manager'], ['Admin', 'Manager']] as $allowedRoles) {
        $allowedActor = createProductImageTestUser($this, $allowedRoles);
        $uploadAllowed = makeUploadedFileFromBytes(makePngBytes(), 'mgr.png', 'image/png', $this->tempFiles);

        actAsImageActor($this, $allowedActor)
            ->post("/api/products/{$product->getKey()}/image", ['image' => $uploadAllowed], ['Accept' => 'application/json'])
            ->assertOk();

        actAsImageActor($this, $allowedActor)
            ->deleteJson("/api/products/{$product->getKey()}/image")
            ->assertOk()
            ->assertJsonPath('data.image_reference', null);
    }
});

test('image retrieval enforces Product visibility rules for Visitor, Customer, unpriced Customer product, and archived Product/Category', function () {
    $admin = createProductImageTestUser($this, ['Admin']);
    $staff = createProductImageTestUser($this, ['Staff']);
    $viewer = createProductImageTestUser($this, ['Viewer']);
    $customerMy = createProductImageTestUser($this, ['Customer'], 'MY');
    $customerSg = createProductImageTestUser($this, ['Customer'], 'SG');

    // Active product in active category priced only in MYR
    $activeProduct = createProductImageFixture($this, true, true, null, ['MYR']);
    $upload = makeUploadedFileFromBytes(makePngBytes(4, 4), 'active.png', 'image/png', $this->tempFiles);
    $activeKey = actAsImageActor($this, $admin)
        ->post("/api/products/{$activeProduct->getKey()}/image", ['image' => $upload], ['Accept' => 'application/json'])
        ->assertOk()
        ->json('data.image_reference');

    // Visitor -> 200 (active product in active category, including optional cache-buster query param ?v=)
    actAsImageActor($this, null)
        ->get("/api/products/{$activeProduct->getKey()}/image?v={$activeKey}")
        ->assertOk();

    // Customer (MY -> MYR price exists) -> 200
    actAsImageActor($this, $customerMy)
        ->get("/api/products/{$activeProduct->getKey()}/image")
        ->assertOk();

    // Customer (SG -> SGD price unavailable) -> 404
    actAsImageActor($this, $customerSg)
        ->get("/api/products/{$activeProduct->getKey()}/image")
        ->assertStatus(404)
        ->assertJsonPath('error.code', 'NOT_FOUND');

    // Internal roles -> 200
    foreach ([$admin, $staff, $viewer] as $internalUser) {
        actAsImageActor($this, $internalUser)
            ->get("/api/products/{$activeProduct->getKey()}/image")
            ->assertOk();
    }

    // Archived Product -> Visitor & Customer receive 404, internal roles receive 200
    $archivedProduct = createProductImageFixture($this, false, true, null, ['MYR']);
    $upload2 = makeUploadedFileFromBytes(makePngBytes(4, 4), 'arch.png', 'image/png', $this->tempFiles);
    actAsImageActor($this, $admin)
        ->post("/api/products/{$archivedProduct->getKey()}/image", ['image' => $upload2], ['Accept' => 'application/json'])
        ->assertOk();

    actAsImageActor($this, null)
        ->get("/api/products/{$archivedProduct->getKey()}/image")
        ->assertStatus(404);
    actAsImageActor($this, $customerMy)
        ->get("/api/products/{$archivedProduct->getKey()}/image")
        ->assertStatus(404);
    actAsImageActor($this, $viewer)
        ->get("/api/products/{$archivedProduct->getKey()}/image")
        ->assertOk();

    // Active Product in Archived Category -> Visitor & Customer receive 404, internal roles receive 200
    $archivedCategoryProduct = createProductImageFixture($this, true, false, null, ['MYR']);
    $upload3 = makeUploadedFileFromBytes(makePngBytes(4, 4), 'archcat.png', 'image/png', $this->tempFiles);
    actAsImageActor($this, $admin)
        ->post("/api/products/{$archivedCategoryProduct->getKey()}/image", ['image' => $upload3], ['Accept' => 'application/json'])
        ->assertOk();

    actAsImageActor($this, null)
        ->get("/api/products/{$archivedCategoryProduct->getKey()}/image")
        ->assertStatus(404);
    actAsImageActor($this, $customerMy)
        ->get("/api/products/{$archivedCategoryProduct->getKey()}/image")
        ->assertStatus(404);
    actAsImageActor($this, $staff)
        ->get("/api/products/{$archivedCategoryProduct->getKey()}/image")
        ->assertOk();
});

test('missing image file, null image_reference, and malformed/traversal stored keys return 404 without path leakage', function (?string $storedReference) {
    $product = createProductImageFixture($this, true, true, $storedReference, ['MYR']);

    $response = $this->get("/api/products/{$product->getKey()}/image");

    $response->assertStatus(404)
        ->assertExactJson([
            'error' => [
                'code' => 'NOT_FOUND',
                'message' => 'The requested product image was not found.',
            ],
        ]);

    expect($response->getContent())
        ->not->toContain($this->imageDiskRoot);
})->with([
    'null image reference' => [null],
    'managed UUID key missing on disk' => [strtolower((string) Str::uuid()).'.png'],
    'path traversal stored key' => ['../.env'],
    'nested path traversal key' => ['sub/../../etc/passwd'],
    'legacy non-managed key' => ['products/legacy-image.png'],
    'non-v4 UUID key' => ['00000000-0000-1000-8000-000000000000.png'],
    'disallowed extension key' => [strtolower((string) Str::uuid()).'.svg'],
]);

test('replacing an image deletes the previous managed file only after commit and cleans up the new file on DB failure', function () {
    $product = createProductImageFixture($this);
    $service = app(ProductImageService::class);

    // 1. Initial upload
    $firstFile = makeUploadedFileFromBytes(makePngBytes(2, 2), 'first.png', 'image/png', $this->tempFiles);
    $afterFirst = $service->upload($product, $firstFile);
    $firstKey = $afterFirst->image_reference;

    expect(ProductImageService::isManagedKey($firstKey))->toBeTrue()
        ->and(Storage::disk(ProductImageService::DISK)->exists($firstKey))->toBeTrue();

    // 2. Simulated DB failure during replacement -> rolls back DB, deletes newly written file, keeps first file intact
    $failedFile = makeUploadedFileFromBytes(makeJpegBytes(), 'fail.jpg', 'image/jpeg', $this->tempFiles);

    expect(fn () => $service->upload(
        $afterFirst,
        $failedFile,
        static function (): void {
            throw new RuntimeException('Simulated DB failure before commit');
        },
    ))->toThrow(RuntimeException::class);

    expect($product->fresh()->image_reference)->toBe($firstKey)
        ->and(Storage::disk(ProductImageService::DISK)->exists($firstKey))->toBeTrue()
        ->and(Storage::disk(ProductImageService::DISK)->allFiles())->toBe([$firstKey]);

    // 3. Successful replacement -> old file STILL exists during transaction, deleted ONLY after commit
    $existedBeforeCommit = false;
    $secondFile = makeUploadedFileFromBytes(makeWebpBytes(), 'second.webp', 'image/webp', $this->tempFiles);

    $afterSecond = $service->upload(
        $afterFirst,
        $secondFile,
        function () use ($firstKey, &$existedBeforeCommit): void {
            $existedBeforeCommit = Storage::disk(ProductImageService::DISK)->exists($firstKey);
        },
    );
    $secondKey = $afterSecond->image_reference;

    expect($existedBeforeCommit)->toBeTrue()
        ->and($secondKey)->not->toBe($firstKey)
        ->and(Storage::disk(ProductImageService::DISK)->exists($firstKey))->toBeFalse()
        ->and(Storage::disk(ProductImageService::DISK)->exists($secondKey))->toBeTrue();
});

test('deleting a product image is idempotent and returns HTTP 200 with ProductResource', function () {
    $admin = createProductImageTestUser($this, ['Admin']);
    $product = createProductImageFixture($this);

    // 1. Delete when no image exists -> 200 with ProductResource
    $this->actingAs($admin, 'web')
        ->deleteJson("/api/products/{$product->getKey()}/image")
        ->assertOk()
        ->assertJsonPath('data.id', (string) $product->getKey())
        ->assertJsonPath('data.image_reference', null);

    // 2. Upload then delete -> 200 with null image_reference and managed file removed post-commit
    $upload = makeUploadedFileFromBytes(makePngBytes(), 'del.png', 'image/png', $this->tempFiles);
    $uploaded = $this->actingAs($admin, 'web')
        ->post("/api/products/{$product->getKey()}/image", ['image' => $upload], ['Accept' => 'application/json'])
        ->assertOk();
    $key = $uploaded->json('data.image_reference');
    expect(Storage::disk(ProductImageService::DISK)->exists($key))->toBeTrue();

    $this->actingAs($admin, 'web')
        ->deleteJson("/api/products/{$product->getKey()}/image")
        ->assertOk()
        ->assertJsonPath('data.id', (string) $product->getKey())
        ->assertJsonPath('data.image_reference', null);

    expect(Storage::disk(ProductImageService::DISK)->exists($key))->toBeFalse();

    // 3. Repeat delete -> still idempotent 200
    $this->actingAs($admin, 'web')
        ->deleteJson("/api/products/{$product->getKey()}/image")
        ->assertOk()
        ->assertJsonPath('data.image_reference', null);
});

test('PUT /api/products/{product} preserves metadata-only managed image, cleans up cleared managed image post-commit, and preserves legacy references', function () {
    $admin = createProductImageTestUser($this, ['Admin']);
    $product = createProductImageFixture($this);

    // 1. Upload managed image
    $upload = makeUploadedFileFromBytes(makePngBytes(), 'keep.png', 'image/png', $this->tempFiles);
    $managedKey = $this->actingAs($admin, 'web')
        ->post("/api/products/{$product->getKey()}/image", ['image' => $upload], ['Accept' => 'application/json'])
        ->assertOk()
        ->json('data.image_reference');

    // 2. Metadata-only PUT keeping the same managed image_reference preserves the file
    $this->actingAs($admin, 'web')
        ->putJson("/api/products/{$product->getKey()}", [
            'name' => 'Updated Name',
            'description' => 'Updated Description',
            'category_id' => $product->category_id,
            'image_reference' => $managedKey,
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Updated Name')
        ->assertJsonPath('data.image_reference', $managedKey);

    expect(Storage::disk(ProductImageService::DISK)->exists($managedKey))->toBeTrue();

    // 3. Clearing/replacing a managed image_reference via PUT removes the old managed file post-commit
    $this->actingAs($admin, 'web')
        ->putJson("/api/products/{$product->getKey()}", [
            'name' => 'Updated Name 2',
            'description' => 'Updated Description 2',
            'category_id' => $product->category_id,
            'image_reference' => 'legacy/custom-ref.png',
        ])
        ->assertOk()
        ->assertJsonPath('data.image_reference', 'legacy/custom-ref.png');

    expect(Storage::disk(ProductImageService::DISK)->exists($managedKey))->toBeFalse();

    // 4. Clearing a legacy non-managed reference does not fail or touch unrelated files
    $this->actingAs($admin, 'web')
        ->putJson("/api/products/{$product->getKey()}", [
            'name' => 'Updated Name 3',
            'description' => 'Updated Description 3',
            'category_id' => $product->category_id,
            'image_reference' => null,
        ])
        ->assertOk()
        ->assertJsonPath('data.image_reference', null);
});

test('storage write exception after partial write cleans up the partial file, preserves original image_reference, and rethrows original exception', function () {
    $product = createProductImageFixture($this);
    $service = app(ProductImageService::class);

    // Seed an existing managed image so we verify it remains intact.
    $initialFile = makeUploadedFileFromBytes(makePngBytes(2, 2), 'initial.png', 'image/png', $this->tempFiles);
    $afterInitial = $service->upload($product, $initialFile);
    $originalKey = $afterInitial->image_reference;

    $realDisk = Storage::disk(ProductImageService::DISK);
    $partialKey = null;
    $partialExistedDuringWrite = false;

    $failingDisk = Mockery::mock(Filesystem::class);
    $failingDisk->shouldReceive('put')
        ->once()
        ->andReturnUsing(function (string $path) use ($realDisk, &$partialKey, &$partialExistedDuringWrite): never {
            $partialKey = $path;
            $realDisk->put($path, 'partial-corrupt-bytes');
            $partialExistedDuringWrite = $realDisk->exists($path);

            throw new RuntimeException('Simulated partial write failure');
        });
    $failingDisk->shouldReceive('exists')
        ->once()
        ->andReturnUsing(fn (string $path): bool => $realDisk->exists($path));
    $failingDisk->shouldReceive('delete')
        ->once()
        ->andReturnUsing(fn (string $path): bool => $realDisk->delete($path));

    Storage::set(ProductImageService::DISK, $failingDisk);

    try {
        $nextFile = makeUploadedFileFromBytes(makeJpegBytes(), 'next.jpg', 'image/jpeg', $this->tempFiles);

        expect(fn () => $service->upload($afterInitial, $nextFile))
            ->toThrow(RuntimeException::class, 'Simulated partial write failure');
    } finally {
        Storage::forgetDisk(ProductImageService::DISK);
    }

    expect($partialExistedDuringWrite)->toBeTrue()
        ->and($partialKey)->toBeString()
        ->and(Storage::disk(ProductImageService::DISK)->exists($partialKey))->toBeFalse()
        ->and(Storage::disk(ProductImageService::DISK)->exists($originalKey))->toBeTrue()
        ->and(Storage::disk(ProductImageService::DISK)->allFiles())->toBe([$originalKey])
        ->and($product->fresh()->image_reference)->toBe($originalKey);
});

test('storage put returning false is treated as a write failure, cleans up partial file, and preserves original image_reference', function () {
    $product = createProductImageFixture($this);
    $service = app(ProductImageService::class);

    $initialFile = makeUploadedFileFromBytes(makePngBytes(2, 2), 'initial.png', 'image/png', $this->tempFiles);
    $afterInitial = $service->upload($product, $initialFile);
    $originalKey = $afterInitial->image_reference;

    $realDisk = Storage::disk(ProductImageService::DISK);
    $partialKey = null;

    $falseDisk = Mockery::mock(Filesystem::class);
    $falseDisk->shouldReceive('put')
        ->once()
        ->andReturnUsing(function (string $path) use ($realDisk, &$partialKey): bool {
            $partialKey = $path;
            $realDisk->put($path, 'partial-bytes-before-false');

            return false;
        });
    $falseDisk->shouldReceive('exists')
        ->once()
        ->andReturnUsing(fn (string $path): bool => $realDisk->exists($path));
    $falseDisk->shouldReceive('delete')
        ->once()
        ->andReturnUsing(fn (string $path): bool => $realDisk->delete($path));

    Storage::set(ProductImageService::DISK, $falseDisk);

    try {
        $nextFile = makeUploadedFileFromBytes(makeWebpBytes(), 'next.webp', 'image/webp', $this->tempFiles);

        expect(fn () => $service->upload($afterInitial, $nextFile))
            ->toThrow(RuntimeException::class, 'Failed to store uploaded product image.');
    } finally {
        Storage::forgetDisk(ProductImageService::DISK);
    }

    expect($partialKey)->toBeString()
        ->and(Storage::disk(ProductImageService::DISK)->exists($partialKey))->toBeFalse()
        ->and(Storage::disk(ProductImageService::DISK)->exists($originalKey))->toBeTrue()
        ->and(Storage::disk(ProductImageService::DISK)->allFiles())->toBe([$originalKey])
        ->and($product->fresh()->image_reference)->toBe($originalKey);
});

test('cleanup failure after a storage write exception logs a warning and preserves the original write exception', function () {
    $product = createProductImageFixture($this);
    $service = app(ProductImageService::class);

    $initialFile = makeUploadedFileFromBytes(makePngBytes(2, 2), 'initial.png', 'image/png', $this->tempFiles);
    $afterInitial = $service->upload($product, $initialFile);
    $originalKey = $afterInitial->image_reference;

    $realDisk = Storage::disk(ProductImageService::DISK);
    $partialKey = null;

    $failingDisk = Mockery::mock(Filesystem::class);
    $failingDisk->shouldReceive('put')
        ->once()
        ->andReturnUsing(function (string $path) use ($realDisk, &$partialKey): never {
            $partialKey = $path;
            $realDisk->put($path, 'partial-bytes-uncleanable');

            throw new RuntimeException('Original storage write error');
        });
    $failingDisk->shouldReceive('exists')
        ->once()
        ->andReturn(true);
    $failingDisk->shouldReceive('delete')
        ->once()
        ->andThrow(new RuntimeException('Secondary cleanup failure'));

    Log::shouldReceive('warning')
        ->once()
        ->with('Failed to delete managed product image file.', [
            'exception_type' => RuntimeException::class,
        ]);

    Storage::set(ProductImageService::DISK, $failingDisk);

    try {
        $nextFile = makeUploadedFileFromBytes(makeJpegBytes(), 'next.jpg', 'image/jpeg', $this->tempFiles);

        expect(fn () => $service->upload($afterInitial, $nextFile))
            ->toThrow(RuntimeException::class, 'Original storage write error');
    } finally {
        Storage::forgetDisk(ProductImageService::DISK);
    }

    expect($partialKey)->toBeString()
        ->and($product->fresh()->image_reference)->toBe($originalKey);
});
