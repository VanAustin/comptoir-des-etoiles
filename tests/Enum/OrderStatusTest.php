<?php

namespace App\Tests\Enum;

use App\Enum\OrderStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OrderStatusTest extends TestCase
{
    /** @return iterable<string, array{OrderStatus, OrderStatus}> */
    public static function allowedTransitions(): iterable
    {
        yield 'new → ready' => [OrderStatus::New, OrderStatus::Ready];
        // Ancienne étape, pour les commandes existantes au moment du déploiement
        yield 'prep → ready' => [OrderStatus::Prep, OrderStatus::Ready];
        yield 'ready → served' => [OrderStatus::Ready, OrderStatus::Served];
    }

    #[DataProvider('allowedTransitions')]
    public function testAllowedTransition(OrderStatus $from, OrderStatus $to): void
    {
        self::assertTrue($from->canAdvanceTo($to));
    }

    public function testEveryOtherTransitionIsRefused(): void
    {
        $allowed = [];
        foreach (self::allowedTransitions() as [$from, $to]) {
            $allowed[] = $from->value.'>'.$to->value;
        }

        foreach (OrderStatus::cases() as $from) {
            foreach (OrderStatus::cases() as $to) {
                if (!\in_array($from->value.'>'.$to->value, $allowed, true)) {
                    self::assertFalse($from->canAdvanceTo($to), \sprintf('%s → %s doit être refusé', $from->value, $to->value));
                }
            }
        }
    }

    public function testTabletsCannotCancel(): void
    {
        foreach (OrderStatus::cases() as $from) {
            self::assertFalse($from->canAdvanceTo(OrderStatus::Cancelled));
        }
    }

    public function testOnlyCancelledOrderCannotBeCancelledAgain(): void
    {
        foreach (OrderStatus::cases() as $status) {
            self::assertSame(OrderStatus::Cancelled !== $status, $status->canBeCancelled());
        }
    }

    public function testPrepIsNoLongerOffered(): void
    {
        self::assertFalse(OrderStatus::New->canAdvanceTo(OrderStatus::Prep));
    }

    public function testServedOrderComesBackOnlyThroughTheReturnToThePass(): void
    {
        // served → ready : route à part, limitée à 15 minutes (KitchenController::returnToPass)
        self::assertFalse(OrderStatus::Served->canAdvanceTo(OrderStatus::Ready));
        self::assertSame(15, OrderStatus::RETURN_MINUTES);
    }

    /** @return iterable<string, array{OrderStatus, string, string}> */
    public static function labels(): iterable
    {
        yield 'new' => [OrderStatus::New, 'En cuisine', 'st-new'];
        yield 'prep, affichée comme new' => [OrderStatus::Prep, 'En cuisine', 'st-new'];
        yield 'ready' => [OrderStatus::Ready, 'Prête', 'st-ready'];
        yield 'served' => [OrderStatus::Served, 'Remise', 'st-served'];
        yield 'cancelled' => [OrderStatus::Cancelled, 'Annulée', 'st-cancelled'];
    }

    #[DataProvider('labels')]
    public function testSameLabelAndColourOnEveryScreen(OrderStatus $status, string $label, string $class): void
    {
        self::assertSame($label, $status->label());
        self::assertSame($class, $status->cssClass());
    }

    /** Libellés écrits deux fois, en PHP et en JavaScript : ils doivent rester identiques. */
    public function testJavascriptUsesTheSameLabels(): void
    {
        $js = (string) file_get_contents(\dirname(__DIR__, 2).'/public/js/order-status.js');

        foreach (['new', 'ready', 'served', 'cancelled'] as $value) {
            self::assertStringContainsString(\sprintf('%s: "%s"', $value, OrderStatus::from($value)->label()), $js);
        }
    }
}
