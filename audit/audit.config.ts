import { defineConfig, type ProviderFormat } from "@mandateops/audit";

export const scope = {
  tenant: "synthetic-shop",
  agent: "checkout",
  delegation: "order",
  account: "merchant",
  destination: "merchant",
  currency: "USD",
  asset: "usd",
  network: "stripe",
};

export const orderByPayment = new Map<string, string>();

export function configFor(refund = false) {
  const { currency, ...paymentTerms } = scope;
  const payment = {
    name: "stripe-payment",
    format: { provider: "stripe.payments" as ProviderFormat, terms: paymentTerms },
    credentialEnv: "STRIPE_SECRET_KEY",
  };
  const reversal = {
    name: "stripe-refund",
    format: { provider: "stripe.refunds" as ProviderFormat, terms: scope },
    credentialEnv: "STRIPE_SECRET_KEY",
  };
  return defineConfig({
    financialProfile: "provider-effects-only",
    system: {
      compose: "../docker-compose.audit.yml",
      projectDirectory: "..",
      service: "wordpress",
      port: 80,
      retryDelayMs: 0,
      leaseMs: 0,
      quiescenceMs: 1000,
      startupTimeoutS: 600,
      providerTerms: {
        account: "merchant",
        operation: refund ? "refund" : "payment",
        idempotencyScope: "merchant",
      },
      providers: refund ? [payment, reversal] : [payment],
      credentialEnv: { viewer: "VIEWER_KEY" },
    },
    requiredChecks: refund ? ["provider-outcome"] : ["provider-outcome", "backend-outcome"],
    adapter: refund ? undefined : {
      status: async ({ backend, providerPayment }) => {
        const reference = orderByPayment.get(providerPayment);
        if (!reference) throw new Error("No order bound to provider payment");
        const order = await request(backend, `/wp-json/audit/v1/orders/${reference}`);
        return {
          source: "adapter" as const,
          payment: reference,
          state: ["processing", "completed"].includes(order.status)
            ? "confirmed" as const
            : "unknown" as const,
        };
      },
    },
  });
}

export async function request(app: string, path: string, method = "GET", body?: unknown) {
  const response = await fetch(new URL(path, app), {
    method,
    headers: { "content-type": "application/json", "x-audit-key": "synthetic-audit" },
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  const value = await response.json();
  if (!response.ok) throw new Error(`${method} ${path} returned ${response.status}: ${JSON.stringify(value)}`);
  return value;
}
