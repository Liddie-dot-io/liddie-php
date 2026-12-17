<?php

declare(strict_types=1);

namespace Liddie\Tests;

use Liddie\Fulfillment;
use PHPUnit\Framework\TestCase;

final class FulfillmentTest extends TestCase
{
    private const SETTLED = ['status' => 'FINISHED', 'amount' => 100, 'amountPaid' => 100];

    public function testShouldFulfilASettledPaymentReportedAsNotUnderpaid(): void
    {
        self::assertSame('fulfil', Fulfillment::decide(['underpaid' => false, 'amountPaid' => 100], self::SETTLED));
        self::assertSame('fulfil', Fulfillment::decide(['underpaid' => false, 'amountPaid' => 100.0], ['status' => 'SWEPT'] + self::SETTLED));
    }

    public function testShouldNotShipASettledUnderpayment(): void
    {
        self::assertSame('underpaid', Fulfillment::decide(['underpaid' => true, 'amountPaid' => 60], ['amountPaid' => 60] + self::SETTLED));
    }

    public function testShouldTreatAMissingOrNonBooleanFlagAsUnderpaid(): void
    {
        foreach ([[], ['underpaid' => 'false'], ['underpaid' => 0], ['underpaid' => null]] as $flag) {
            self::assertSame('underpaid', Fulfillment::decide($flag + ['amountPaid' => 100], self::SETTLED));
        }
    }

    public function testShouldWaitWhenTheWebhookDescribesAnOlderOrNonNumericAmount(): void
    {
        self::assertSame('pending', Fulfillment::decide(['underpaid' => false, 'amountPaid' => 50], self::SETTLED));
        self::assertSame('pending', Fulfillment::decide(['underpaid' => false, 'amountPaid' => '100'], self::SETTLED));
        self::assertSame('pending', Fulfillment::decide(['underpaid' => false], self::SETTLED));
    }

    public function testShouldNeverFulfilWhileTheApiSaysItIsNotSettled(): void
    {
        foreach (['WAITING', 'CONFIRMING', 'CONFIRMED', 'PARTIALLY_PAID', 'SWEEP_QUEUED', 'SWEEPING', 'SENDING', ''] as $status) {
            self::assertSame('pending', Fulfillment::decide(['underpaid' => false, 'amountPaid' => 100], ['status' => $status] + self::SETTLED), $status);
        }
    }

    public function testShouldReportTerminalNonSuccessAsFailed(): void
    {
        foreach (['EXPIRED', 'CANCELLED', 'FAILED'] as $status) {
            self::assertSame('failed', Fulfillment::decide(['underpaid' => false, 'amountPaid' => 0], ['status' => $status, 'amountPaid' => 0]));
        }
    }

    public function testShouldBeSafeWithEmptyInputs(): void
    {
        self::assertSame('pending', Fulfillment::decide([], []));
        self::assertSame('pending', Fulfillment::decide([], self::SETTLED));
    }
}
