<?php

namespace App\Services;

use App\Exceptions\CategoryNameConflictException;
use App\Models\Category;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class CategoryManagementService
{
    public function create(string $name): Category
    {
        return $this->translateUniqueViolation(function () use ($name): Category {
            return DB::transaction(function () use ($name): Category {
                $this->assertNameAvailable($name);

                $category = new Category;
                $category->name = $name;
                $category->is_active = true;
                $category->save();

                return $category;
            });
        });
    }

    public function update(Category $category, string $name): Category
    {
        return $this->translateUniqueViolation(function () use ($category, $name): Category {
            return DB::transaction(function () use ($category, $name): Category {
                $category = Category::query()
                    ->lockForUpdate()
                    ->findOrFail($category->getKey());

                if ($category->is_active) {
                    $this->assertNameAvailable($name, $category->getKey());
                }

                $category->name = $name;
                $category->save();

                return $category;
            });
        });
    }

    public function archive(Category $category): Category
    {
        return DB::transaction(function () use ($category): Category {
            $category = Category::query()
                ->lockForUpdate()
                ->findOrFail($category->getKey());

            if (! $category->is_active) {
                return $category;
            }

            $category->is_active = false;
            $category->save();

            return $category;
        });
    }

    public function reactivate(Category $category): Category
    {
        return $this->translateUniqueViolation(function () use ($category): Category {
            return DB::transaction(function () use ($category): Category {
                $category = Category::query()
                    ->lockForUpdate()
                    ->findOrFail($category->getKey());

                if ($category->is_active) {
                    return $category;
                }

                $this->assertNameAvailable($category->name, $category->getKey());
                $category->is_active = true;
                $category->save();

                return $category;
            });
        });
    }

    private function assertNameAvailable(string $name, int|string|null $exceptId = null): void
    {
        $query = Category::query()
            ->where('active_category_name', trim($name));

        if ($exceptId !== null) {
            $query->where('id', '<>', $exceptId);
        }

        if ($query->exists()) {
            throw new CategoryNameConflictException;
        }
    }

    /**
     * @param  Closure(): Category  $operation
     */
    private function translateUniqueViolation(Closure $operation): Category
    {
        try {
            return $operation();
        } catch (QueryException $exception) {
            $errorInfo = $exception->errorInfo ?? [];
            $driverCode = $errorInfo[1] ?? null;
            $driverMessage = (string) ($errorInfo[2] ?? '');

            if ((int) $driverCode !== 1062
                || ! str_contains($driverMessage, 'categories_active_category_name_unique')) {
                throw $exception;
            }

            throw new CategoryNameConflictException(previous: $exception);
        }
    }
}
