<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Domain;

use MenuMania\FreeCore\Domain\Category;
use MenuMania\FreeCore\Domain\DomainValidationException;
use PHPUnit\Framework\TestCase;

final class CategoryTest extends TestCase
{
    public function testTrimsRequiredFieldsAndKeepsDefaults(): void
    {
        $category = new Category(' category-1 ', ' menu-1 ', ' نوشیدنی ');

        self::assertSame('category-1', $category->id());
        self::assertSame('menu-1', $category->menuId());
        self::assertSame('نوشیدنی', $category->title());
        self::assertSame(0, $category->sortOrder());
        self::assertTrue($category->isVisible());
    }

    public function testRejectsMissingRequiredFields(): void
    {
        $this->expectException(DomainValidationException::class);
        new Category('category-1', 'menu-1', '  ');
    }

    public function testRejectsNegativeSortOrder(): void
    {
        $this->expectException(DomainValidationException::class);
        new Category('category-1', 'menu-1', 'Drinks', -1);
    }

    public function testCanBeHidden(): void
    {
        $category = new Category('category-1', 'menu-1', 'Drinks', 2, false);

        self::assertFalse($category->isVisible());
        self::assertSame(2, $category->sortOrder());
    }
}
