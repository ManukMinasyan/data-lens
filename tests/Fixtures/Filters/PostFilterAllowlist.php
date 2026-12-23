<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Filters;

use Padmission\DataLens\Filters\Allowlist\FilterLimits;
use Padmission\DataLens\Filters\Allowlist\ModelFilterAllowlist;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;

/**
 * Posts filtered by title, publish date and their author's name. Content
 * and every other column and relationship are off limits.
 */
class PostFilterAllowlist extends ModelFilterAllowlist
{
    public function __construct(private readonly FilterLimits $limits = new FilterLimits) {}

    public function model(): string
    {
        return Post::class;
    }

    protected function fieldNames(string $model): array
    {
        return match ($model) {
            Post::class => ['title', 'published_at', 'created_at'],
            User::class => ['name'],
            default => [],
        };
    }

    public function relationships(): array
    {
        return ['user' => ['model' => User::class, 'label' => 'Author']];
    }

    public function operators(string $model, ?string $field): array
    {
        $operators = parent::operators($model, $field);

        return $field === 'title' ? array_intersect_key($operators, array_flip(['equals', 'starts_with'])) : $operators;
    }

    public function limits(): FilterLimits
    {
        return $this->limits;
    }
}
