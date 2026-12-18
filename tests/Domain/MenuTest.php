<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Domain;

use MenuMania\FreeCore\Domain\DomainValidationException;
use MenuMania\FreeCore\Domain\Menu;
use PHPUnit\Framework\TestCase;

final class MenuTest extends TestCase
{
    public function testCreatesRightToLeftMenuByDefault(): void
    {
        $menu = new Menu('menu-1', 'منوی کافه');

        self::assertSame('fa-IR', $menu->locale());
        self::assertSame('rtl', $menu->direction());
        self::assertFalse($menu->isPublished());
    }

    public function testRejectsInvalidDirection(): void
    {
        $this->expectException(DomainValidationException::class);
        new Menu('menu-1', 'Cafe', 'en', 'sideways');
    }
}
