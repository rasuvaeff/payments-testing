<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsTesting;

use Rasuvaeff\Payments\CreateRefundRequest;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\PaymentGatewayInterface;
use Rasuvaeff\Payments\RefundAttempt;
use Rasuvaeff\Payments\RefundGatewayInterface;
use Rasuvaeff\Payments\RetrieveRefundRequest;
use Rasuvaeff\PaymentsTesting\Internal\AttemptAssertions;
use Rasuvaeff\PaymentsTesting\Internal\KeyReuseProbe;

/**
 * @api
 */
final class RefundGatewayAssertions
{
    public static function assertCreateRefund(
        PaymentGatewayInterface&RefundGatewayInterface $gateway,
        CreateRefundRequest $request,
    ): RefundAttempt {
        $attempt = $gateway->createRefund($request);
        AttemptAssertions::refund(
            attempt: $attempt,
            provider: $gateway->provider(),
            operationId: $request->operationId,
            payment: $request->payment,
            amount: $request->amount,
        );

        return $attempt;
    }

    public static function assertCreateRefundIdempotency(
        PaymentGatewayInterface&RefundGatewayInterface $gateway,
        CreateRefundRequest $request,
    ): RefundAttempt {
        $key = $request->idempotencyKey;

        if ($key === null) {
            throw new \InvalidArgumentException('Idempotency assertion requires an idempotency key');
        }

        $first = self::assertCreateRefund($gateway, $request);
        $second = self::assertCreateRefund($gateway, $request);
        AttemptAssertions::same($second->refund, $first->refund, 'Refund idempotency key produced another reference');

        $otherRequest = self::withKey(request: $request, key: KeyReuseProbe::otherKey($key));
        $otherKey = self::refundUnlessRefused($gateway, $otherRequest);

        if ($otherKey instanceof RefundAttempt) {
            AttemptAssertions::refund(
                attempt: $otherKey,
                provider: $gateway->provider(),
                operationId: $otherRequest->operationId,
                payment: $otherRequest->payment,
                amount: $otherRequest->amount,
            );

            if ($otherKey->refund->id === $first->refund->id) {
                throw new ContractViolationException('A different idempotency key returned the original refund reference');
            }
        }

        self::assertKeyReuseRejected($gateway, $request, $key, $first->requestedAmount);

        return $second;
    }

    /**
     * Reusing a key with a different request must not be answered from the
     * original: that would refund one amount and report another.
     *
     * The probe asks for one minor unit *less* than the original wherever it
     * can. A smaller partial refund is always within what was captured, so a
     * gateway that refuses it can only be refusing the key reuse — an amount
     * above the original would let an ordinary balance check masquerade as
     * idempotency enforcement.
     */
    private static function assertKeyReuseRejected(
        PaymentGatewayInterface&RefundGatewayInterface $gateway,
        CreateRefundRequest $request,
        string $key,
        Money $original,
    ): void {
        $conflicting = new CreateRefundRequest(
            operationId: $request->operationId,
            payment: $request->payment,
            amount: new Money(
                minorUnits: $original->minorUnits > 1 ? $original->minorUnits - 1 : $original->minorUnits + 1,
                currency: $original->currency,
            ),
            reason: $request->reason,
            idempotencyKey: $key,
        );

        if (KeyReuseProbe::refused(static fn(): RefundAttempt => $gateway->createRefund($conflicting))) {
            return;
        }

        throw new ContractViolationException('Reusing a refund idempotency key with a different request was accepted');
    }

    /**
     * The same refund under another key is a second refund, and a gateway may
     * have nothing left to give it: the first one took the whole payment, or
     * more than half of it, or the provider allows one refund per payment.
     * Such a refusal is a correct answer, so it ends the "different key" half
     * instead of failing the assertion. What it must never do is come back as
     * the original refund, and that is checked whenever a refund is created.
     *
     * Only an answer counts as a refusal: a network failure, a 5xx, a rate
     * limit or rejected credentials propagate, as in {@see KeyReuseProbe}.
     *
     * A request that exhausts the payment also weakens the key-reuse probe
     * that follows: with nothing left to refund, a gateway may refuse the
     * changed request for lack of balance rather than for the reused key, and
     * the two cannot be told apart. A partial refund of at most half the
     * refundable balance, at a gateway that allows a second refund, is the
     * request that exercises every half of the contract.
     */
    private static function refundUnlessRefused(
        PaymentGatewayInterface&RefundGatewayInterface $gateway,
        CreateRefundRequest $request,
    ): ?RefundAttempt {
        $attempt = null;

        KeyReuseProbe::refused(static function () use ($gateway, $request, &$attempt): void {
            $attempt = $gateway->createRefund($request);
        });

        return $attempt;
    }

    private static function withKey(CreateRefundRequest $request, string $key): CreateRefundRequest
    {
        return new CreateRefundRequest(
            operationId: $request->operationId,
            payment: $request->payment,
            amount: $request->amount,
            reason: $request->reason,
            idempotencyKey: $key,
        );
    }

    public static function assertRetrieveRefund(
        PaymentGatewayInterface&RefundGatewayInterface $gateway,
        RetrieveRefundRequest $request,
    ): RefundAttempt {
        $attempt = $gateway->retrieveRefund($request);
        AttemptAssertions::refund(
            attempt: $attempt,
            provider: $gateway->provider(),
            operationId: $request->operationId,
            refund: $request->refund,
        );

        return $attempt;
    }

    private function __construct() {}
}
