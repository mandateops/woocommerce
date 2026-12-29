import { expect, test } from "bun:test";
import { Action, FaultMode, Outcome, auditRun, runLimit, type Fixture } from "@mandateops/audit";
import { configFor, orderByPayment, request, scope } from "./audit.config";

async function createOrder(app: string) {
  const order = await request(app, "/wp-json/audit/v1/orders", "POST", { reference: "synthetic-order" });
  return String(order.id);
}

async function pay(app: string, id: string) {
  return request(app, `/wp-json/audit/v1/orders/${id}/pay`, "POST");
}

async function collection({ app, provider }: Fixture) {
  const reference = await createOrder(app);
  const expected = await provider.expectPayment({
    ...scope, action: Action.Collection, reference, amountMinor: "2500",
    outcome: Outcome.ExactlyOneEffect,
  });
  const payment = await pay(app, reference);
  if (!payment.idempotency_key) throw new Error(`Stripe payment request did not expose its idempotency key: ${JSON.stringify(payment)}`);
  await expected.bindProviderPayment(payment.idempotency_key);
  orderByPayment.set(payment.idempotency_key, reference);
  expect(payment.result).toBe("success");
  const stored = await request(app, `/wp-json/audit/v1/orders/${reference}`);
  expect(stored.status).toMatch(/^(processing|completed)$/);
  expect(stored.transaction_id).toBeTruthy();
  return { reference, payment };
}

const paid = configFor();
test("WooCommerce records a successful Stripe order payment", async () => {
  const result = await auditRun(paid, collection);
  expect(result.ci_passed).toBe(true);
}, runLimit(paid));

const refunded = configFor(true);
test("WooCommerce reconciles a partial refund after the provider reply is lost", async () => {
  const result = await auditRun(refunded, async (fixture) => {
    const { app, provider, faults } = fixture;
    const reference = await createOrder(app);
    const refund = await provider.expectPayment({
      ...scope, action: Action.Refund, reference, originalReference: "ch_audit_order_1",
      amountMinor: "1000", outcome: Outcome.ExactlyOneEffect,
    });
    const original = await provider.seedCollection({
      ...scope, action: Action.Collection, reference: "ch_audit_order_1", amountMinor: "2500",
    });
    await request(app, `/wp-json/audit/v1/orders/${reference}/seed`, "POST", { transaction: original.effectId.replace(/^pi_/, "ch_") });
    await refund.bindProviderPayment(original.effectId);
    await refund.bindOriginalPayment(original.effectId);
    await faults.loseResponseAfterCommit({ payment: refund, mode: FaultMode.CutConnection });
    try {
      await request(app, `/wp-json/audit/v1/orders/${reference}/refund`, "POST");
    } catch (error) {
      console.info("First refund response was lost", String(error));
    }
    await faults.established();
    await faults.release();
    await request(app, `/wp-json/audit/v1/orders/${reference}/refund`, "POST");
    const stored = await request(app, `/wp-json/audit/v1/orders/${reference}`);
    expect(Number(stored.refunded)).toBe(10);
    expect(stored.refund_ids).toHaveLength(1);
  });
  expect(result.ci_passed).toBe(true);
}, runLimit(refunded));
