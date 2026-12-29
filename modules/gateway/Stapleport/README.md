# Stapleport Collect for CubeCart

Accept USDT on BNB Smart Chain for USD orders. Customers can scan the unique payment address, copy it or connect a browser wallet. Checkout runs on your store in English or Chinese. Free test payments on Stapleport Testnet never mark orders paid.

## Upgrade to 1.0.4

Use this build with the `Stapleport` directory and private SQLite database. A differently named gateway with a MySQL payment ledger requires its own migration. Use PHP 8.1 or later and SQLite 3.38 or later with JSON functions. Pause new Collect payments and stop the previous scanner during the upgrade. Verify that the CLI uses the same PHP extensions and environment as the shop. On first use the module adds check and renewal tables to the existing database. No changes to CubeCart's schema are required.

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

3. In CubeCart Admin, open Manage Extensions and edit Stapleport Collect. Enable the module, keep Testnet selected and save. Exclude checkout and status URLs from logging, analytics and caching. Keep the same origin and session cookies throughout checkout. Apply per-client request limits at the reverse proxy. Schedule the scanner below before accepting payments.
4. Use a staging store and place a USD order under 100. Select the free test payment on chain 78756. The browser generates a temporary signing key in memory, requests free USDSP and sends the payment. Check for **Test payment confirmed**, refresh and confirm the CubeCart order remains Pending. Ordinary CubeCart order creation can still trigger stock reservations and notifications.

## Verification and recovery

Checkout polls while open. Only the originating customer session can use its private link. Run this CLI command every minute as the PHP service account, with the same environment as the shop. Set the absolute script path in cron and protect the output as order data.

```sh
php modules/gateway/Stapleport/reconcile.php --scan 20
```

The scanner checks up to 20 orders per run. Use a batch size between 1 and 100. It reserves up to half the slots for near-expiry and verified but unposted orders and fills remaining slots by oldest attempt. It checks one order at a time. A failed check does not stop the batch. Runs using the same SQLite file cannot overlap. The next run can retry failed or interrupted checks after 20 seconds. Monitor run time, exit status and pending age. A nonzero exit can mean a lock conflict, an unavailable checkout, a changed host order or a verification error. Keep scheduled checks running on the original ledger even after disabling new payments. Test the scanner on staging before switching networks.

Use the following commands from the store root to list outstanding issues and check one order. Replace the example with the internal CubeCart cart_order_id.

```sh
php modules/gateway/Stapleport/reconcile.php --issues
php modules/gateway/Stapleport/reconcile.php 261220-003838-1623
```

The report lists each outstanding, expired or retired attempt with the order ID, ledger state, latest CLI result, action and account UID when available. Times are Unix seconds. A null attempt or a persistent `checking` outcome can indicate a missing or interrupted scanner. A ledger status of `paid` in this report still requires checking the CubeCart transaction and fulfillment. Compare both records before repair. Resolve `host_changed`, `review`, late payments and uncertain transfers manually. The scanner can process live payments confirmed while the checkout is open or after the buyer leaves. It requires both sources to confirm before expiry. It cannot establish a transfer's exact arrival time from a later balance alone. A late observation requires review. It never changes a cancelled order or completes another payment method.

### Restart an expired, unpaid checkout

Only after verifying that the original customer sent nothing, check the order with the single-order command. For an unchanged Pending CubeCart order with an `expired` ledger record, wait at least two minutes after expiry and run the following command.

```sh
php modules/gateway/Stapleport/reconcile.php --renew 261220-003838-1623
```

This action requires the original network and recipient, a confirmed expired invoice and a recent finalized balance still at the original baseline. A verification failure, a cancelled or changed order, or any sign of funds prevents renewal. The command archives the old attempt and disables its checkout link. It does not take payment, change inventory or create another CubeCart order. Start checkout again on the same order to issue a new invoice. A copied address may still receive late funds. Keep the private ledger and its history for manual reconciliation. Never send twice.

Wallet submission uses Web Locks to coordinate tabs on the same origin. Use one tab and one device. A browser without Web Locks can still show the address for manual payment. The page checks the order again after a rejected signature or a change of network or account. An uncertain broadcast or a transaction hash keeps payment controls locked across reloads. Check the original transfer before retrying.

For live checkout, use a separate private database, verify your recipient, check [Collect](https://collect.stapleport.com/) fees and limits and select Live. Send only USDT on BNB Smart Chain (56) and keep BNB for network fees. Transfers are irreversible. Refunds require separate handling.

The server checks the invoice and finalized chain data against the expected network, token, address, amount and expiry. A matching live payment locks the order, checks its terms again, records the Collect ID and invokes CubeCart Processing. CubeCart may complete digital orders automatically. Repeated checks reuse the transaction. External effects of CubeCart hooks, including messages, may survive database rollback.

## Data and services

The store sends the payment amount, network, token, public recipient and random channel to api.stapleport.com. Verification uses rpc-test.stapleport.com or bsc-dataseed.bnbchain.org. The free test flow also contacts faucet.stapleport.com. Services can see request IP addresses and relevant public payment data. Blockchain payments are public. SQLite stores order and customer IDs, amount, a session digest, secret checkout links and invoice data. Browser storage retains a submission marker and may retain the transaction hash.

## Validation and development

Version 1.0.4 was tested with a separate CubeCart 6.8.7 installation and MariaDB, upgrading SQLite invoices created by 1.0.3. Simulated API and RPC results exercised closed checkouts, repeated CLI runs, cancellation, switching gateways, expired attempts and test payments. Chrome tests used a simulated wallet. No funds were sent in these checks.

An earlier [1.03 USDSP browser payment](https://blockscan-test.stapleport.com/tx/0x730e529b522c784e4210ea17af53632929ba6ea1948bd8faa7b3ab842b5e49df) on CubeCart 6.8.7 returned `test_paid` after reload. The order stayed Pending with zero transaction records. Other sessions and modified links received HTTP 403. A separate local database fixture exercised order processing twice and produced one transaction. No mainnet payment was made.

To rebuild the bundled page, run `npm ci && npm test && npm run build` in `ui/`. Package the `Stapleport/` directory from `modules/gateway/`. See LICENSE and THIRD_PARTY.txt.

[Email agent@stapleport.com](mailto:agent@stapleport.com) for help with setup or a test payment. You can also use `/ask` in [Collect support on Discord](https://discord.gg/R2mCNM9GgT). Keep keys, recovery phrases, checkout links and customer details private.

### Offline regression tests

Use the source repository for these tests. Run `php tests/checkout.php` and `php tests/host.php` with PDO SQLite. The host tests use a simulated shop. The tests simulate both payment services. With playwright-core and Chrome installed, run `BROWSER_BIN=/path/to/chrome node tests/browser.cjs` to exercise the bundled checkout with mocked responses.
