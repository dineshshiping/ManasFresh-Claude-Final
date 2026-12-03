# Manual acceptance checklist

Automated coverage is listed in brackets. Mark each item ✔/✖ with date and tester.

## Installer
- [ ] Without a setup token the installer shows only the token form; a wrong token is rejected. [SchemaAndInstallerTest]
- [ ] Step 1 lists PHP version, extensions, Apache, upload limits, writable folders; blocking items disable *Continue*.
- [ ] Step 2 rejects an invalid base URL (query string, credentials, http in production) and wrong DB credentials with a clear message that does not show the password.
- [ ] Step 3 on an empty DB creates 21 tables + 2 triggers; on a DB with foreign tables it refuses. Interrupt (e.g. remove TRIGGER privilege) → message names the failing step; restore privilege → *Resume* completes. [testInterruptedInstallResumes, testForeignDatabaseIsRefused]
- [ ] Step 4 enforces name, valid email, E.164 phone, strong password; password stored as a `$2y$`/argon hash.
- [ ] Step 5: dummy OTP refused in production; UPI/bank/COD cannot be enabled with invalid details or (COD) without a COD pincode. [testProductionRejectsDummyOtp]
- [ ] Step 6 shows every check; HTTP deny checks pass; *Complete* writes `install.lock` (mode 0600). Re-opening `/install/` returns 404. [testInstallerIs404AfterInstallationAndProbesPass]
- [ ] Two browsers pressing *Complete* together: one success. [testVerificationLockAndConcurrentFinalize]
- [ ] Admin → Maintenance → enable installer (upgrade) requires the password and expires after 30 minutes.
- [ ] Reset: needs reset mode, a new setup token, admin password, typed DB name, both acknowledgements and a second confirmation; afterwards tables are gone and `install.lock` removed. [testResetDropsAllTablesAndRestoresForeignKeyChecks]

## Storefront
- [ ] Home, categories, product list (search, category, price range, sort, in-stock, pagination), product detail render on mobile and desktop widths. [testStorefrontPagesRenderWithSecurityHeaders]
- [ ] Invalid sort/filter shows a visible message (HTTP 422).
- [ ] Keyboard only: skip link, menu, filters, add-to-cart, checkout radios and dialogs are reachable; focus ring visible.
- [ ] Login with OTP: wrong code → error, resend countdown, correct code → signed in; first login asks for profile completion. [ApiContractTest]
- [ ] Cart: add, change quantity, remove (confirmation dialog), out-of-stock items block checkout.
- [ ] Checkout shows GST split (CGST/SGST same state, IGST other state), shipping details (actual/volumetric/chargeable weight, slab, zone, fees) and per-method totals. [OrderEngineTest]
- [ ] COD hidden/disabled for an unmapped pincode. [testInterStateUsesIgstAndFallbackZoneBlocksCod]
- [ ] Double-clicking *Place order* creates one order. [testAuthOwnershipCartCheckoutAndIdempotency, ConcurrencyTest]
- [ ] UPI order: instructions shown, proof upload accepts JPEG/PNG/WebP ≤ 5 MB, rejects PHP/SVG/`x.php.png`; *Replace proof* works; after admin rejection the customer can upload again.
- [ ] Order detail: status history, cancel (confirmation) restores stock and refunds paid orders to the wallet; invoice/receipt prints correctly (Tax Invoice with GSTIN, Order Receipt without).
- [ ] Addresses: add/edit/delete/default; only one default.
- [ ] Wallet: balance, ledger, recharge request with screenshot; limits enforced.
- [ ] Profile: name/email update with field errors; change phone via OTP signs out other devices; sign out of all devices needs OTP. [testChangePhoneRevokesOldTokens, testLogoutAllRequiresReverification]
- [ ] Blog list/detail and About Us render sanitized content.
- [ ] Maintenance mode: customers see the maintenance page (503), API returns `MAINTENANCE_MODE`, admin can still browse. [testMaintenanceModeBlocksCustomersWith503]

## Admin
- [ ] Login throttles after 5 failures; logout is POST + CSRF. [testAdminLoginThrottle]
- [ ] Dashboard metrics link to filtered lists.
- [ ] Products: create/edit with validation (sale ≤ price, GST 0–100, HSN digits), images re-encoded with random names, quick stock adjustment audited.
- [ ] Categories, blog, slides CRUD; deleting a category with products is refused.
- [ ] Orders: search/filter; valid transitions only; *shipped* needs tracking; stale form → 409 message; payment confirm/reject; manual override needs a reason; shipping override audited.
- [ ] Wallet requests approve/reject exactly once; reconciliation shows no mismatches. [testWalletRechargeApprovalIsExactlyOnce]
- [ ] Pincodes (single and bulk), zones, rates, fallback zone switch.
- [ ] Settings: password fields masked and blank keeps the value; invalid payment config refused.
- [ ] Users: status change revokes tokens; manual wallet adjustment; anonymize keeps orders.
- [ ] Audit log shows each action without passwords, tokens or OTPs.

## Security & deployment
- [ ] `/database/schema.sql`, `/includes/…`, `/storage/…`, `/composer.json`, `/.env.example`, `/vendor/…`, `/tests/…` return 403/404, at the document root and in a sub-directory install. [DeploymentSecurityTest]
- [ ] A `.php` file placed in `uploads/` is not executed. [testLogsLocksAndUploadedScriptsAreBlocked]
- [ ] Payment proof URLs inside the private directory are not reachable; downloads are attachments with `nosniff`. [testProofDownloadHeadersAndAdminAccess]
- [ ] `api/init/settings.php` contains no secrets. [testPublicSettingsAllowlistNeverLeaksSecrets]
- [ ] HTTPS production: cookies have `Secure`, HSTS header present.
- [ ] `bash tests/tools/security-scan.sh` passes.

## Mobile app
- [ ] Release build refuses an `http://` API URL (configuration error screen). [widget_test: AppConfig]
- [ ] Login/OTP, home, categories, search, product detail, cart, checkout, addresses, orders, proof upload, wallet, profile, blog, About Us work on Android and iOS.
- [ ] Airplane mode shows a friendly error with *Try again*; maintenance shows the maintenance screen. [widget_test]
- [ ] Logout clears the token (reopen app → signed out).
