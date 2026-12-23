# Stapleport Collect for CubeCart

Accept USDT on BNB Smart Chain for USD orders. Customers can scan the unique payment address, copy it or connect a browser wallet. Checkout runs on your store in English or Chinese. Free test payments on Stapleport Testnet never mark orders paid.

## Upgrade to 1.0.3

Back up the shop and payment records. Keep the original private SQLite file. To reconcile an older order after moving databases, run the CLI with SP_DB pointing to the original file. Replace the plugin files together, clear any page cache and have buyers close old payment tabs. Reopen the original checkout to check a transfer. A changed receiving wallet or network hides the old address. The original invoice can still be verified against its saved settings. Previously verified live payments may still trigger processing. Test payments never trigger processing.

If verification fails or either service sees funds, the checkout hides payment details. Do not resend or pay the difference. Check the original order, Collect and the blockchain before retrying. If the checkout expires after funds were observed, review the transfer manually.

## Install

Tested on CubeCart 6.8.7 with 64-bit PHP 8.3.27, cURL, PDO SQLite and MariaDB. Use HTTPS, transactional InnoDB order and transaction tables, and USD for both the store and checkout. The gateway accepts positive totals without store credit. One USD is quoted as one USDT in live mode.

1. Download the [release ZIP](https://github.com/ZWJKFLC/cubecart-stapleport/releases/latest). Extract it into `modules/gateway/` so the file `modules/gateway/Stapleport/config.xml` exists. No Composer or Node installation is needed on the shop.
2. Create an empty SQLite file in a dedicated private directory outside the document root. Give only the PHP service account access to the directory and file. SQLite needs write access to both. Set these environment variables for the PHP worker and for the CLI. Replace the recipient with your public EVM address. Never supply a private key or seed phrase.

   ```ini
   SP_DB=/var/lib/stapleport/cubecart-test.sqlite
   SP_TREASURY=YOUR_PUBLIC_EVM_ADDRESS
   ```

3. In CubeCart Admin, open Manage Extensions and edit Stapleport Collect. Enable the module, keep Testnet selected and save. Exclude checkout and status URLs from logging, analytics and caching. Keep the same origin and session cookies throughout checkout. Apply per-client request limits at the reverse proxy.
4. Use a staging store and place a USD order under 100. Select the free test payment on chain 78756. The browser generates a temporary signing key in memory, requests free USDSP and sends the payment. Check for **Test payment confirmed**, refresh and confirm the CubeCart order remains Pending. Ordinary CubeCart order creation can still trigger stock reservations and notifications.

## Verification and recovery

Checkout polls while open. Only the originating customer session can access its private checkout link. To recheck a closed checkout, run this command as the service account from the store root with the same environment and the internal CubeCart cart_order_id. Replace the example order number.

```sh
php modules/gateway/Stapleport/reconcile.php 261220-003838-1623
```

The command verifies one order and never forces payment. It can process a verified live payment. Repeat while pending or confirming, before the invoice expires. There is no background worker or webhook. Investigate expired invoices, late transfers, excess payments, changed orders and verification errors before taking any action. Do not ask a customer to pay twice. Keep the SQLite file backed up together with CubeCart and protect it against modification.

For live checkout, use a separate private database, verify your recipient, check [Collect](https://collect.stapleport.com/) fees and limits and select Live. Send only USDT on BNB Smart Chain (56) and keep BNB for network fees. Transfers are irreversible. Refunds require separate handling.

The server checks the invoice and finalized chain data against the expected network, token, address, amount and expiry. A matching live payment locks the order, checks its terms again, records the Collect ID and invokes CubeCart Processing. CubeCart may complete digital orders automatically. Repeated checks reuse the transaction. External effects of CubeCart hooks, including messages, may survive database rollback.

## Data and services

The store sends the payment amount, network, token, public recipient and random channel to api.stapleport.com. Verification uses rpc-test.stapleport.com or bsc-dataseed.bnbchain.org. The free test flow also contacts faucet.stapleport.com. Services can see request IP addresses and relevant public payment data. Blockchain payments are public. SQLite stores order and customer IDs, amount, a session digest, secret checkout links and invoice data. Browser storage retains a submission marker and may retain the transaction hash.

## Validation and development

A [1.03 USDSP browser payment](https://blockscan-test.stapleport.com/tx/0x730e529b522c784e4210ea17af53632929ba6ea1948bd8faa7b3ab842b5e49df) on CubeCart 6.8.7 returned `test_paid` after reload. The order stayed Pending with zero transaction records. Other sessions and modified links received HTTP 403. A separate local database fixture exercised order processing twice and produced one transaction. No mainnet payment was made.

To rebuild the bundled page, run `npm ci && npm test && npm run build` in `ui/`. Package the `Stapleport/` directory from `modules/gateway/`. See LICENSE and THIRD_PARTY.txt.

Need help with setup or a test payment? Use `/ask` in [Collect support on Discord](https://discord.gg/R2mCNM9GgT). Keep keys, checkout links and customer details private.

### Offline regression tests

Use the source repository for these tests. Run `php tests/checkout.php` and `php tests/host.php` with PDO SQLite. The host tests use a simulated shop. The tests simulate both payment services. With playwright-core and Chrome installed, run `BROWSER_BIN=/path/to/chrome node tests/browser.cjs` to exercise the bundled checkout with mocked responses.
