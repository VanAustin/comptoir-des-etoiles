<?php

namespace App\Tests\Service;

use App\Service\FrenchDate;
use PHPUnit\Framework\TestCase;

class FrenchDateTest extends TestCase
{
    public function testDatesInFull(): void
    {
        self::assertSame('samedi 27 février 2027', FrenchDate::long(new \DateTimeImmutable('2027-02-27')));
        self::assertSame('dimanche 1er août 2027', FrenchDate::long(new \DateTimeImmutable('2027-08-01')));
        self::assertSame('31 décembre', FrenchDate::short(new \DateTimeImmutable('2026-12-31')));
    }
}
