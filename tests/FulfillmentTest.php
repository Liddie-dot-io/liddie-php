<?php

declare(strict_types=1);

namespace Liddie\Tests;

use Liddie\Fulfillment;
use PHPUnit\Framework\TestCase;

final class FulfillmentTest extends TestCase
{
    private const ID = '6a0000000000000000000001';
    private const SETTLED = ['_id' => self::ID, 'status' => 'FINISHED', 'amount' => 100, 'amountPaid' => 100];
    private const PAID = ['paymentId' => self::ID, 'underpaid' => false, 'amountPaid' => 100];

    public function testShouldFulfilASettledPaymentReportedAsNotUnderpaid(): void
    {
        self::assertSame(Fulfillment::FULFIL, Fulfillment::decide(self::PAID, self::SETTLED));
        self::assertSame(Fulfillment::FULFIL, Fulfillment::decide(['amountPaid' => 100.0] + self::PAID, ['status' => 'SWEPT'] + self::SETTLED));
    }

    public function testShouldNotShipASettledUnderpayment(): void
    {
        self::assertSame(Fulfillment::UNDERPAID, Fulfillment::decide(['underpaid' => true, 'amountPaid' => 60] + self::PAID, ['amountPaid' => 60] + self::SETTLED));
    }

    public function testShouldTreatAMissingOrNonBooleanFlagAsUnderpaid(): void
    {
        $base = ['paymentId' => self::ID, 'amountPaid' => 100];
        foreach ([[], ['underpaid' => 'false'], ['underpaid' => 0], ['underpaid' => null]] as $flag) {
            self::assertSame(Fulfillment::UNDERPAID, Fulfillment::decide($flag + $base, self::SETTLED));
        }
    }

    public function testShouldWaitWhenTheWebhookDescribesAnOlderOrNonNumericAmount(): void
    {
        self::assertSame(Fulfillment::PENDING, Fulfillment::decide(['amountPaid' => 50] + self::PAID, self::SETTLED));
        self::assertSame(Fulfillment::PENDING, Fulfillment::decide(['amountPaid' => '100'] + self::PAID, self::SETTLED));
        self::assertSame(Fulfillment::PENDING, Fulfillment::decide(['amountPaid' => true] + self::PAID, ['amountPaid' => 1] + self::SETTLED));
        self::assertSame(Fulfillment::PENDING, Fulfillment::decide(['paymentId' => self::ID, 'underpaid' => false], self::SETTLED));
    }

    public function testShouldNeverFulfilWhileTheApiSaysItIsNotSettled(): void
    {
        foreach (['WAITING', 'CONFIRMING', 'CONFIRMED', 'PARTIALLY_PAID', 'SWEEP_QUEUED', 'SWEEPING', 'SENDING', '', 'finished'] as $status) {
            self::assertSame(Fulfillment::PENDING, Fulfillment::decide(self::PAID, ['status' => $status] + self::SETTLED), $status);
        }
        self::assertSame(Fulfillment::PENDING, Fulfillment::decide(self::PAID, ['status' => ['FINISHED']] + self::SETTLED));
    }

    public function testShouldKeepExpiredApartFromCancelledBecauseALateDepositCanStillSettleIt(): void
    {
        self::assertSame(Fulfillment::EXPIRED, Fulfillment::decide(self::PAID, ['status' => 'EXPIRED', 'amountPaid' => 0]));
        foreach (['CANCELLED', 'FAILED'] as $status) {
            self::assertSame(Fulfillment::CANCELLED, Fulfillment::decide(self::PAID, ['status' => $status, 'amountPaid' => 0]));
        }
    }

    public function testShouldSendARepeatDepositToReviewEvenWhenItLooksFullyPaid(): void
    {
        // A child payment's amount is set to what arrived, so underpaid is always false on it.
        $child = ['_id' => self::ID, 'status' => 'FINISHED', 'amount' => 5, 'amountPaid' => 5, 'parentPaymentId' => '6a00000000000000000000ff'];
        $payload = ['paymentId' => self::ID, 'underpaid' => false, 'amountPaid' => 5];
        self::assertSame(Fulfillment::REVIEW, Fulfillment::decide(['repeatDeposit' => true] + $payload, $child));
        self::assertSame(Fulfillment::REVIEW, Fulfillment::decide($payload, $child));
    }

    public function testShouldSendAnAcceptedWrongCurrencyDepositToReview(): void
    {
        self::assertSame(Fulfillment::REVIEW, Fulfillment::decide(['crossChainProcessed' => true] + self::PAID, self::SETTLED));
        self::assertSame(Fulfillment::REVIEW, Fulfillment::decide(self::PAID, ['crossChainProcessed' => true] + self::SETTLED));
    }

    public function testShouldRefuseAWebhookThatDescribesAnotherPayment(): void
    {
        self::assertSame(Fulfillment::REVIEW, Fulfillment::decide(['paymentId' => '6a0000000000000000000002'] + self::PAID, self::SETTLED));
        self::assertSame(Fulfillment::REVIEW, Fulfillment::decide(['underpaid' => false, 'amountPaid' => 100], self::SETTLED));
        self::assertSame(Fulfillment::REVIEW, Fulfillment::decide(self::PAID, ['_id' => null] + self::SETTLED));
    }

    public function testShouldSendAFinishedDeliveryWithAnotherAmountToReview(): void
    {
        self::assertSame(Fulfillment::REVIEW, Fulfillment::decide(['event' => 'payment.finished', 'amountPaid' => 90] + self::PAID, self::SETTLED));
        self::assertSame(Fulfillment::PENDING, Fulfillment::decide(['event' => 'payment.partially_paid', 'amountPaid' => 90] + self::PAID, self::SETTLED));
    }

    public function testShouldBeSafeWithEmptyInputs(): void
    {
        self::assertSame(Fulfillment::PENDING, Fulfillment::decide([], []));
        self::assertSame(Fulfillment::REVIEW, Fulfillment::decide([], self::SETTLED));
    }
}
