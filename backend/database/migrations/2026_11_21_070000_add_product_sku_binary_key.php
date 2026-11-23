<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->assertCompatibleSkus();
        $this->assertNoCollisions(true);

        try {
            DB::statement('ALTER TABLE products ADD COLUMN sku_key VARBINARY(64) GENERATED ALWAYS AS (CAST(LOWER(sku) AS BINARY)) VIRTUAL NOT NULL');
            DB::statement('ALTER TABLE products ADD UNIQUE INDEX products_sku_key_unique (sku_key)');
            $this->assertUniqueIndex('products_sku_key_unique', 'sku_key');
            $this->assertCompatibleSkus();
            DB::statement('ALTER TABLE products DROP INDEX products_sku_unique');
        } catch (RuntimeException $exception) {
            throw new RuntimeException(
                'SKU migration failed: '.$exception->getMessage().' Schema state: '.$this->schemaState().'. Inspect this state before recovery; do not remove an existing unique index without verifying its replacement.',
                previous: $exception,
            );
        }
    }

    public function down(): void
    {
        $this->assertNoCollisions(false);

        try {
            DB::statement('ALTER TABLE products ADD UNIQUE INDEX products_sku_unique (sku)');
            $this->assertUniqueIndex('products_sku_unique', 'sku');
            DB::statement('ALTER TABLE products DROP INDEX products_sku_key_unique, DROP COLUMN sku_key');
        } catch (RuntimeException $exception) {
            throw new RuntimeException(
                'SKU rollback failed: '.$exception->getMessage().' Schema state: '.$this->schemaState().'. Inspect this state before recovery; do not remove an existing unique index without verifying its replacement.',
                previous: $exception,
            );
        }
    }

    private function assertCompatibleSkus(): void
    {
        $invalid = DB::table('products')
            ->select('id', 'sku')
            ->whereRaw('sku IS NULL OR OCTET_LENGTH(sku) NOT BETWEEN 1 AND 64 OR CHAR_LENGTH(sku) <> OCTET_LENGTH(sku) OR ASCII(LEFT(sku, 1)) IN (9, 10, 11, 12, 13, 32) OR ASCII(RIGHT(sku, 1)) IN (9, 10, 11, 12, 13, 32)')
            ->orderBy('id')
            ->get();

        if ($invalid->isNotEmpty()) {
            throw new RuntimeException('Incompatible Product SKUs: '.json_encode($invalid, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }
    }

    private function assertNoCollisions(bool $binaryKey): void
    {
        $expression = $binaryKey ? 'CAST(LOWER(sku) AS BINARY)' : 'sku COLLATE utf8mb4_0900_as_ci';
        $groups = DB::select("SELECT {$expression} AS candidate FROM products GROUP BY candidate HAVING COUNT(*) > 1");
        $conflicts = [];

        foreach ($groups as $group) {
            $conflicts[] = DB::table('products')
                ->select('id', 'sku')
                ->whereRaw("{$expression} = ?", [$group->candidate])
                ->orderBy('id')
                ->get()
                ->all();
        }

        if ($conflicts !== []) {
            $comparison = $binaryKey ? 'binary SKU key' : 'old SKU collation';
            throw new RuntimeException("Cannot use {$comparison}; conflicting Products: ".json_encode($conflicts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }
    }

    private function assertUniqueIndex(string $name, string $column): void
    {
        $indexes = collect(DB::select('SHOW INDEX FROM products'))
            ->where('Key_name', $name)
            ->values();

        if ($indexes->count() !== 1
            || (int) $indexes[0]->Non_unique !== 0
            || (int) $indexes[0]->Seq_in_index !== 1
            || $indexes[0]->Column_name !== $column
            || $indexes[0]->Sub_part !== null) {
            throw new RuntimeException("The {$name} unique index is missing or has an unexpected definition.");
        }
    }

    private function schemaState(): string
    {
        $column = collect(DB::select('SHOW FULL COLUMNS FROM products'))->firstWhere('Field', 'sku_key');
        $indexes = collect(DB::select('SHOW INDEX FROM products'))
            ->whereIn('Key_name', ['products_sku_unique', 'products_sku_key_unique'])
            ->map(fn (object $index): array => [
                'name' => $index->Key_name,
                'non_unique' => $index->Non_unique,
                'position' => $index->Seq_in_index,
                'column' => $index->Column_name,
                'prefix_length' => $index->Sub_part,
            ])->values()->all();

        return json_encode(['sku_key' => $column, 'indexes' => $indexes], JSON_THROW_ON_ERROR);
    }
};
