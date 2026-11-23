<?php

use App\Models\Category;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * @param  list<array{currency: string, selling_price: string, cost_price: string}>  $jobs
 * @return list<array{status: int, data: array<string, mixed>|null, error: array<string, mixed>|null}>
 */
function runProductPriceWorkers(array $jobs, int $productId, int $userId, ?string $lockedCurrency = null): array
{
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stockflow-product-price-'.Str::uuid();

    if (! mkdir($directory, 0700)) {
        throw new RuntimeException('Could not create the Product Price concurrency test directory.');
    }

    $startPath = $directory.DIRECTORY_SEPARATOR.'start';
    $createPath = $directory.DIRECTORY_SEPARATOR.'create';
    $paths = [$startPath, $createPath];
    $workerPaths = [];
    $processes = [];
    $transactionOpen = false;

    try {
        if ($lockedCurrency !== null) {
            DB::beginTransaction();
            $transactionOpen = true;

            ProductPrice::query()
                ->where('product_id', $productId)
                ->where('currency_code', $lockedCurrency)
                ->lockForUpdate()
                ->firstOrFail();
        }

        foreach ($jobs as $index => $job) {
            $workerPaths[$index] = [
                'ready' => $directory.DIRECTORY_SEPARATOR.'ready-'.$index,
                'attempting' => $directory.DIRECTORY_SEPARATOR.'attempting-'.$index,
                'checked' => $directory.DIRECTORY_SEPARATOR.'checked-'.$index,
                'result' => $directory.DIRECTORY_SEPARATOR.'result-'.$index,
            ];
            $paths = array_merge($paths, array_values($workerPaths[$index]));

            $payload = [
                'product_id' => $productId,
                'user_id' => $userId,
                'currency' => $job['currency'],
                'selling_price' => $job['selling_price'],
                'cost_price' => $job['cost_price'],
                'ready_path' => $workerPaths[$index]['ready'],
                'attempting_path' => $workerPaths[$index]['attempting'],
                'checked_path' => $workerPaths[$index]['checked'],
                'result_path' => $workerPaths[$index]['result'],
                'start_path' => $startPath,
                'create_path' => $createPath,
                'synchronize_creation' => $lockedCurrency === null
                    && count(array_unique(array_column($jobs, 'currency'))) === 1,
            ];

            $process = new Process(
                [
                    PHP_BINARY,
                    'artisan',
                    'test',
                    'tests/Feature/ProductPriceProcessWorkerTest.php',
                ],
                base_path(),
                [
                    'APP_ENV' => 'testing',
                    'PRODUCT_PRICE_WORKER_PAYLOAD' => base64_encode(
                        json_encode($payload, JSON_THROW_ON_ERROR),
                    ),
                ],
            );
            $process->setTimeout(60);
            $process->start();
            $processes[] = $process;
        }

        $waitForPaths = function (array $pathsToWaitFor) use ($processes): void {
            $deadline = microtime(true) + 45;

            while (count(array_filter($pathsToWaitFor, 'is_file')) !== count($pathsToWaitFor)) {
                foreach ($processes as $process) {
                    if (! $process->isRunning() && ! $process->isSuccessful()) {
                        throw new RuntimeException(
                            'A Product Price worker failed: '.$process->getErrorOutput().$process->getOutput(),
                        );
                    }
                }

                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Timed out waiting for Product Price workers.');
                }

                usleep(10000);
            }
        };

        $waitForPaths(array_column($workerPaths, 'ready'));

        if (file_put_contents($startPath, 'start', LOCK_EX) === false) {
            throw new RuntimeException('Could not release Product Price workers.');
        }

        if ($lockedCurrency !== null) {
            $waitForPaths(array_column($workerPaths, 'attempting'));
            usleep(200000);

            foreach ($workerPaths as $workerPath) {
                if (is_file($workerPath['result'])) {
                    throw new RuntimeException('A worker completed while the Product Price row was locked.');
                }
            }

            DB::commit();
            $transactionOpen = false;
        } elseif (count(array_unique(array_column($jobs, 'currency'))) === 1) {
            $waitForPaths(array_column($workerPaths, 'checked'));

            if (file_put_contents($createPath, 'create', LOCK_EX) === false) {
                throw new RuntimeException('Could not release synchronized Product Price creates.');
            }
        }

        foreach ($processes as $process) {
            $process->wait();

            if (! $process->isSuccessful()) {
                throw new RuntimeException(
                    'A Product Price worker failed: '.$process->getErrorOutput().$process->getOutput(),
                );
            }
        }

        return array_map(
            fn (array $workerPath): array => json_decode(
                file_get_contents($workerPath['result']),
                true,
                flags: JSON_THROW_ON_ERROR,
            ),
            $workerPaths,
        );
    } finally {
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }

        if ($transactionOpen) {
            DB::rollBack();
        }

        foreach ($paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        rmdir($directory);
    }
}

/**
 * @return array{category_id: int, product_id: int, user_id: int, role_id: int, role_created: bool}
 */
function createProductPriceConcurrencyFixture(): array
{
    foreach (['MYR', 'SGD', 'USD'] as $currency) {
        DB::table('currencies')->insertOrIgnore([
            'currency_code' => $currency,
            'currency_name' => $currency,
        ]);
    }

    $role = Role::query()->firstOrCreate(['role_name' => 'Admin']);
    $user = User::query()->create([
        'name' => 'Product Price Concurrency User',
        'email' => 'product-price-concurrency-'.Str::uuid().'@example.test',
        'password' => 'product-price-concurrency-password',
    ]);
    $user->roles()->sync([$role->getKey()]);

    $category = new Category;
    $category->name = 'Product Price Concurrency Category '.Str::uuid();
    $category->is_active = true;
    $category->save();
    $productId = DB::table('products')->insertGetId([
        'category_id' => $category->getKey(),
        'name' => 'Product Price Concurrency Product '.Str::uuid(),
        'sku' => 'SKU-'.Str::upper(Str::random(12)),
        'description' => 'Concurrency test product',
        'image_reference' => 'products/test/main.webp',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return [
        'category_id' => (int) $category->getKey(),
        'product_id' => $productId,
        'user_id' => (int) $user->getKey(),
        'role_id' => (int) $role->getKey(),
        'role_created' => $role->wasRecentlyCreated,
    ];
}

function cleanProductPriceConcurrencyFixture(array $fixture): void
{
    DB::table('product_prices')->where('product_id', $fixture['product_id'])->delete();
    DB::table('products')->where('id', $fixture['product_id'])->delete();
    DB::table('categories')->where('id', $fixture['category_id'])->delete();
    DB::table('user_role')->where('user_id', $fixture['user_id'])->delete();
    User::query()->whereKey($fixture['user_id'])->delete();

    if ($fixture['role_created']) {
        Role::query()->whereKey($fixture['role_id'])->delete();
    }
}

function cleanStaleProductPriceConcurrencyFixtures(): void
{
    $productIds = DB::table('products')
        ->where('name', 'like', 'Product Price Concurrency Product %')
        ->pluck('id');
    $categoryIds = DB::table('categories')
        ->where('name', 'like', 'Product Price Concurrency Category %')
        ->pluck('id');
    $userIds = DB::table('users')
        ->where('email', 'like', 'product-price-concurrency-%')
        ->pluck('id');

    DB::table('product_prices')->whereIn('product_id', $productIds)->delete();
    DB::table('products')->whereIn('id', $productIds)->delete();
    DB::table('categories')->whereIn('id', $categoryIds)->delete();
    DB::table('user_role')->whereIn('user_id', $userIds)->delete();
    DB::table('users')->whereIn('id', $userIds)->delete();
}

beforeEach(function (): void {
    cleanStaleProductPriceConcurrencyFixtures();
});

afterEach(function (): void {
    cleanStaleProductPriceConcurrencyFixtures();
});

test('independent concurrent same-currency updates serialize without lost versions or partial prices', function () {
    $fixture = createProductPriceConcurrencyFixture();

    try {
        DB::table('product_prices')->insert([
            'product_id' => $fixture['product_id'],
            'currency_code' => 'MYR',
            'selling_price' => '100.00',
            'cost_price' => '60.00',
            'price_version' => 1,
        ]);

        $results = runProductPriceWorkers([
            ['currency' => 'MYR', 'selling_price' => '110.00', 'cost_price' => '65.00'],
            ['currency' => 'MYR', 'selling_price' => '120.00', 'cost_price' => '70.00'],
        ], $fixture['product_id'], $fixture['user_id'], 'MYR');

        expect(array_column($results, 'status'))->toBe([200, 200]);
        $price = ProductPrice::query()
            ->where('product_id', $fixture['product_id'])
            ->where('currency_code', 'MYR')
            ->firstOrFail();

        expect((int) $price->price_version)->toBe(3)
            ->and([
                (string) $price->selling_price,
                (string) $price->cost_price,
            ])->toBeIn([
                ['110.00', '65.00'],
                ['120.00', '70.00'],
            ]);
    } finally {
        cleanProductPriceConcurrencyFixture($fixture);
    }
});

test('independent concurrent updates keep currency versions and monetary values separate', function () {
    $fixture = createProductPriceConcurrencyFixture();

    try {
        foreach (['MYR' => ['100.00', '60.00'], 'USD' => ['30.00', '20.00']] as $currency => [$selling, $cost]) {
            DB::table('product_prices')->insert([
                'product_id' => $fixture['product_id'],
                'currency_code' => $currency,
                'selling_price' => $selling,
                'cost_price' => $cost,
                'price_version' => 1,
            ]);
        }

        $results = runProductPriceWorkers([
            ['currency' => 'MYR', 'selling_price' => '110.00', 'cost_price' => '65.00'],
            ['currency' => 'USD', 'selling_price' => '35.00', 'cost_price' => '22.00'],
        ], $fixture['product_id'], $fixture['user_id']);

        expect(array_column($results, 'status'))->toBe([200, 200])
            ->and(ProductPrice::query()
                ->where('product_id', $fixture['product_id'])
                ->where('currency_code', 'MYR')
                ->firstOrFail()
                ->only(['selling_price', 'cost_price', 'price_version']))
            ->toMatchArray(['selling_price' => '110.00', 'cost_price' => '65.00', 'price_version' => 2])
            ->and(ProductPrice::query()
                ->where('product_id', $fixture['product_id'])
                ->where('currency_code', 'USD')
                ->firstOrFail()
                ->only(['selling_price', 'cost_price', 'price_version']))
            ->toMatchArray(['selling_price' => '35.00', 'cost_price' => '22.00', 'price_version' => 2]);
    } finally {
        cleanProductPriceConcurrencyFixture($fixture);
    }
});

test('simultaneous creation for one product currency returns success and conflict without overwriting', function () {
    $fixture = createProductPriceConcurrencyFixture();

    try {
        $results = runProductPriceWorkers([
            ['currency' => 'SGD', 'selling_price' => '40.00', 'cost_price' => '20.00'],
            ['currency' => 'SGD', 'selling_price' => '45.00', 'cost_price' => '25.00'],
        ], $fixture['product_id'], $fixture['user_id']);

        expect(array_column($results, 'status'))->toContain(201)
            ->and(array_column($results, 'status'))->toContain(409)
            ->and(DB::table('product_prices')
                ->where('product_id', $fixture['product_id'])
                ->where('currency_code', 'SGD')
                ->count())
            ->toBe(1);

        $winner = ProductPrice::query()
            ->where('product_id', $fixture['product_id'])
            ->where('currency_code', 'SGD')
            ->firstOrFail();
        expect([
            (string) $winner->selling_price,
            (string) $winner->cost_price,
            (int) $winner->price_version,
        ])->toBeIn([
            ['40.00', '20.00', 1],
            ['45.00', '25.00', 1],
        ]);
    } finally {
        cleanProductPriceConcurrencyFixture($fixture);
    }
});
