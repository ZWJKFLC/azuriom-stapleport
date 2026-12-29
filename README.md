# Stapleport Collect for Azuriom Shop

Free independent gateway for signed-in buyers placing one-time USD or EUR Shop orders. The checkout includes a QR address, copy button, countdown, browser wallet network setup and payment, explorer links and automatic checks while open. No private key or wallet seed belongs in the shop.

## Upgrade to 1.0.3

Back up the shop and payment records. Keep the original gateway record and the private storage/app/stapleport-*.sqlite files. Replace the plugin files together, clear any page cache and have buyers close old payment tabs. Reopen the original checkout to check a transfer. A changed receiving wallet or network hides the old address. The original invoice can still be verified against its saved settings. Previously verified live payments may still trigger processing. Test payments never trigger processing.

If verification fails or either service sees funds, the checkout hides payment details. Do not resend or pay the difference. Check the original order, Collect and the blockchain before retrying. If the checkout expires after funds were observed, review the transfer manually.

## Installation

1. Use Azuriom 1.2.14 with Shop 1.2.27 enabled, PHP 8.3 (64-bit), cURL and PDO SQLite. Serve only the public directory over HTTPS. The site must have private writable storage/app and a persistent lock-capable cache. Use a single application host.
2. Extract the [release ZIP](https://github.com/ZWJKFLC/azuriom-stapleport/releases/latest) into plugins/stapleport so plugin.json is directly inside that directory. Enable Stapleport Collect in the admin panel.
3. In Shop payment gateways add Stapleport Collect. Enter the public receiving wallet, select Test and enable. Disable guest checkout. Use one gateway of this type. Gift card balances and subscriptions are unsupported.
4. In a staging shop, sign in and order a small package under USD 100. Use free USDSP on Stapleport Testnet (78756). Choose the automatic test wallet or request test coins for a wallet address. No paid status, rank or other reward is issued in test mode. Shop may purge pending records.
5. On a separate production installation verify your wallet and choose Live for real USDT on BNB Smart Chain (56). Buyers need BNB for gas. Check current collection fees and minimums. Transfers are public and irreversible. USD assumes parity with USDT. EUR uses the ECB rate via Frankfurter rounded up to USD cents.

## Settlement and privacy

Check the same private link while signed in. Configure the command below to check invoices after buyers leave. Returning to Shop never confirms a payment. Verified live payment triggers Shop delivery under a lock after matching the original user, payment, amount and items. Reconcile interrupted or late payments before retrying or changing configuration. Review game server logs before manual fulfillment because external commands cannot be rolled back. To uninstall, reconcile pending orders, disable the gateway then the plugin and retain private records for reconciliation.

The plugin sends the chain, token, amount, public treasury and random channel to api.stapleport.com. It uses bsc-dataseed.bnbchain.org or rpc-test.stapleport.com for checks, faucet.stapleport.com for optional test coins and api.frankfurter.dev for EUR. Providers see connection IPs and related payment data. SQLite stores order references, amounts, invoice data and secret links. Keep URLs out of shared logs and caches. The browser stores a submission marker and transaction reference.

## Check invoices after buyers leave

Use PHP CLI with PDO SQLite and SQLite JSON functions. Keep the existing private SQLite files and grant the PHP and scheduler users read and write access. Keep the plugin installed and enabled. From the Azuriom root run the following command. The optional batch size is 2 to 100.

```sh
php artisan stapleport:scan --limit=20
```

Schedule this command once per minute in your hosting control panel. Use the full path to artisan, a persistent shared cache with atomic locks and one job per installation. Only existing invoices are scanned. Test invoices never deliver items. A valid live invoice can still settle with the original terms even after you disable the gateway. The original gateway, order, owner and items must still match. Missing payments, including pending records purged by Shop, require investigation.

A new verified payment interrupted before claiming delivery is picked up on the next check. Once delivery starts, an interruption can leave external effects. Check Shop payment status, item history and the game server logs before making any manual correction. Never replay a reward just because a task failed. Review old paid records with incomplete Shop orders manually before upgrading. Test the command on staging and stop it before uninstalling or restoring a backup.

The job alternates invoices due within three minutes with older work. It stops starting checks after 45 seconds. A slow check can finish later. Checks retry after at least 30 seconds. An outage across the payment deadline can require manual review even when the buyer sent on time.

Keep job output private and monitor it. Exit 0 means the batch completed. Exit 1 flags retries, manual checks or a backlog. Exit 2 means the job could not start or complete. Investigate repeated `retry` entries and all `review` IDs against the original Shop payment and delivery logs. If `remaining` stays true, check service latency and batch capacity. A clean run only covers due invoices in this batch.

Use one checkout tab and one device. Browsers supporting Web Locks coordinate submissions across tabs on this origin. The wallet is checked again before the request. A changed network or account stops the request. After an explicit rejection, wait for a fresh invoice check. If a submission times out or its result is unknown, check wallet history and contact the shop before retrying. Never clear browser storage to force a retry.

## Verification

Azuriom 1.2.14 and Shop 1.2.27 processed an EUR 1.01 rank order. [1.09 USDSP paid on testnet](https://blockscan-test.stapleport.com/tx/0x24a3dd01965f48ac0e968edee0be9d2f10b198a7b382db6a8c9d306fa2b12334) persisted as simulated after reload. Shop stayed pending. Other owners, mismatched links and changed prices were rejected. No live transfer was made.

The page is prebuilt. In ui run `npm ci && npm test && npm run build` to reproduce it. See LICENSE and THIRD_PARTY.txt. [Report an issue](https://github.com/ZWJKFLC/azuriom-stapleport/issues) without customer data, checkout URLs or credentials.

[Email agent@stapleport.com](mailto:agent@stapleport.com) for help with setup or a test payment. You can also use `/ask` in [Collect support on Discord](https://discord.gg/R2mCNM9GgT). Keep keys, recovery phrases, checkout links and customer details private.

### Offline regression tests

Use the source repository for these tests. Run `php tests/checkout.php` and `php tests/host.php` with PDO SQLite. The host tests use a simulated shop. The tests simulate both payment services and exercise background checks. The browser test covers changed accounts, switched networks, explicit rejection, unknown submissions and concurrent tabs. With playwright-core and Chrome installed, run `BROWSER_BIN=/path/to/chrome node tests/browser.cjs` to exercise the bundled checkout with mocked responses.
