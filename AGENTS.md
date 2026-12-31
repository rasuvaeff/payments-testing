# AGENTS.md — payments-testing

Guidance for AI agents working on this package. Read before changing code.

## What this is

`rasuvaeff/payments-testing` is the testing toolkit for the `rasuvaeff/payments`
contracts, namespace `Rasuvaeff\PaymentsTesting`. It has two parts:
deterministic in-memory fake gateways (`FakePaymentGateway`,
`FakeCaptureGateway`, `FakeConfirmGateway`, `FakeCancelGateway`,
`FakeRefundGateway`, configured via `FakeGatewayConfig`) and framework-agnostic
contract assertions (`PaymentGatewayAssertions`, `CaptureGatewayAssertions`,
`ConfirmGatewayAssertions`, `CancelGatewayAssertions`,
`RefundGatewayAssertions`) that throw `ContractViolationException` when an
adapter breaks the contract.

## Golden rules

1. **Verification is mandatory.** Never claim done without a fresh green `composer build`.
2. **No suppressions.** Fix Psalm findings at their source.
3. **Optional interfaces stay truthful.** The base fake must never implement capture, confirm, cancel or refund implicitly, and the assertions must catch a gateway that advertises a capability it does not implement.
4. **Preserve the public contract.** Update both README files, llms.txt and tests with API changes.
- **CI steps live in [`rasuvaeff/ci`](https://github.com/rasuvaeff/ci).** The
  workflows here keep the jobs, their names and the PHP matrix, and call
  `rasuvaeff/ci/<action>@v1`. Fix a step there, not here. Job names are
  required checks and `release.yml` looks them up: do not rename them. Any
  other `uses:` must reference a 40-char commit SHA with a `# vN` comment.
  Verify with `zizmor --persona=auditor .github/`.

## Commands

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
```

## Invariants & gotchas

- **A contract assertion must fail the implementation it is named after.**
  `assertCreatePaymentIdempotency()` checks three things — replay returns the
  original, a different key starts a new payment, and a key reused with a
  changed request is refused. Checking only the replay passed a gateway that
  ignored the key entirely, which is exactly the defect the assertion exists to
  catch. When adding an assertion, write the broken double first and confirm it
  fails.

- Same idempotency key plus same fingerprint returns the same reference. The
  key alone is the scope — never the `OperationId`, which no provider sees.
  Scoping by operation makes the fake accept a key collision that the real
  gateway refuses, and a permissive double is the one failure mode a testing
  package cannot afford.
- Same key plus different fingerprint (operation, payment, payload) throws;
  calls without a key remain distinct.
  A replay of any keyed operation answers from its saved response and never
  runs the operation again.
- **The fake refuses what a provider refuses**: capture only from
  `RequiresCapture` and never above `amount`; confirm only from
  `Pending`/`RequiresAction`; cancel never from `Succeeded`/`Failed`/`Canceled`;
  refunds only of `Succeeded`, same currency, up to `capturedAmount` less
  earlier refunds, only the whole rest without `PartialRefundCapability` and at
  most `maximumRefunds` of them; a zero capture or refund amount is refused
  before the key is looked at (validation, nothing saved). A refusal from the
  executing operation (state, balance, capability) is saved under its key like
  a result, as Stripe saves errors: the same request rethrows it, a changed one
  conflicts. A manual-capture payment reaches `Succeeded` through
  `simulateTransition()` only from `RequiresCapture`/`Processing`. The state table is the docblock of
  `Internal\FakeGatewayCore` and the README; keep all three in step.
  `FakeGatewayCoreTest::ledgerAgreesWithAProviderModel` (rule machine in
  `tests/Support/FakeLedgerMachine.php`, six create scenarios) is the model,
  written from provider rules — never derive it from the fake's code or from
  `canTransitionTo()`. Extend the machine when the fake learns a rule, and
  re-measure the `Classify::cover` shares before changing a threshold.
- **`amount` is never rewritten by a capture.** `capturedAmount` carries what
  was taken, gross (refunds never lower it); `assertCapturePayment()` requires
  it equal to the request only for a `Succeeded` capture; the default create state follows the request (no method →
  `RequiresPaymentMethod`, manual confirmation → `Pending`, manual capture →
  `RequiresCapture`, else `Succeeded`).
- **One key space across operations.** A key conflict throws
  `IdempotencyConflictException` — the exception real adapters raise — never
  `\InvalidArgumentException`.
- A key-reuse probe counts only an answer as a refusal (`Internal\KeyReuseProbe`):
  transport, 5xx, rate-limit and credential failures propagate.
- References from another provider and unknown references are rejected.
- Time is fixed through `FakeGatewayConfig`; tests must not use the wall clock.
- Capability-specific assertions take intersection types
  (`PaymentGatewayInterface&CaptureGatewayInterface` etc.) — missing optional
  interfaces are a type error, not a runtime check.
- Assertions are framework-agnostic: they signal failure only by throwing
  `ContractViolationException`; never couple them to a test framework API.
- CI workflows remain SHA-pinned with read-only permissions and disabled checkout credentials.

## When you finish

- Update `README.md` and `README.ru.md` together, plus examples and llms.txt.
- Run `composer build` and `bin/package-audit payments-testing`.
