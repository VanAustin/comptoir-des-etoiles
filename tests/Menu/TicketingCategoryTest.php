<?php

namespace App\Tests\Menu;

use App\Menu\Categories;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class TicketingCategoryTest extends TestCase
{
    #[TestWith(['Cartons du loto', true])]
    #[TestWith(['BILLETTERIE', true])]
    #[TestWith(['Jeton', true])]
    #[TestWith(['Tickets boisson', true])]
    #[TestWith(['Tombola', true])]
    #[TestWith(['Entrée', true])]
    #[TestWith(['entrees', true])]
    #[TestWith(['Boissons', false])]
    #[TestWith(['Sucré', false])]
    #[TestWith(['', false])]
    public function testRecognisedByName(string $category, bool $expected): void
    {
        self::assertSame($expected, Categories::isTicketing($category));
    }
}
