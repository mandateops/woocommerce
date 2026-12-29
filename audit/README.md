# WooCommerce payment audit

The suite exercises the pinned WooCommerce source with the official Stripe gateway 11.3.0 release. The gateway archive is from [the upstream release](https://github.com/woocommerce/woocommerce-gateway-stripe/releases/tag/11.3.0); its SHA-256 is checked during the image build. The archive includes the upstream licence.

The test-only WordPress routes create synthetic orders, invoke the installed gateway and read persisted order and refund records. The gateway's Stripe authentication is expressed as Bearer for the isolated lab; the bridge requires the lab certificate bundle before permitting Stripe HTTP requests. No live Stripe credentials are used. These routes are for the isolated audit image only.

Install the pinned packages with `bun install --frozen-lockfile` in this directory, then run `bun test --timeout 300000`. The suite checks a successful order payment and a partial refund after a lost reply. It does not cover browser checkout, disputes or live settlement.
