# Trustbaazaar mobile OTP pilot — staging only

Upstream: UmangSattawan/OpenWA-OTP (MIT). The fork retains the secure official-provider Node gateway as an optional standalone project. **Recommended for Trustbaazaar:** use the included WordPress direct OTP plugin; it needs no separate hosting app or paid hosting upgrade. WordPress persists challenges and rate limits; Meta Cloud API delivers the approved authentication template. No delivery is enabled by default.

## Current checks

- Standalone Node gateway: frozen dependency install and package policy checks, TypeScript, build, six local tests (including mocked HTTP).
- WordPress plugin v0.2: parsed and executed with PHP 8.3 WebAssembly runtime and mocked WordPress/Meta functions, including exact staging origin, phone normalization, restricted recipient, no call on invalid input, fixed TLS endpoint, template parameters, accepted/failed provider responses, and HMAC isolation. Browser JS syntax checked.
- Not yet tested: actual WordPress/MySQL transactions, login/security-plugin hooks, actual Meta delivery, checkout, account-linking and signup end-to-end or production traffic. Keep draft and disabled pending checks.

## Staging on the existing WordPress hosting

1. Back up and inspect the staging site. Install the folder `integrations/wordpress/trustbaazaar-mobile-login` as a WordPress plugin zip. Activating with no configuration creates only the plugin's own three tables and cleanup schedule. Login UI and sending remain disabled. Test the schema and how this marketplace handles new users, blocked users, authentication hooks, 2FA, checkout and vendor/reseller roles. Admin, shop managers and staff must retain existing login.
2. Privately configure constants in staging `wp-config.php` before the WordPress bootstrap (or via a secure existing host secrets mechanism). Do not paste real tokens or peppers into Git, chat, or publicly accessible code. Start with the switches false:
   - `TBML_ENABLED=false`
   - `TBML_ALLOW_LIVE=false`
   - `TBML_TEST_PHONE`: owner's specifically authorized Indian WhatsApp number; required for staging even if live switch is true.
   - `TBML_PHONE_PEPPER`: stable random secret of at least 32 characters, backed up securely; never reuse staging secret on production. Changing it invalidates linked hashes.
   - `TBML_META_TOKEN`, `TBML_META_PHONE_ID`, `TBML_META_API_VERSION`, `TBML_META_TEMPLATE`, `TBML_META_LANG`: correct private official Cloud API configuration; use an approved AUTHENTICATION copy-code template and verified Graph API version. Choose a separate approved authentication template instead of order templates. Verify template language and variable/button structure in Meta first.
   - `TBML_DAILY_SEND_CAP`: default 10, configurable 1–100 during pilot, plus 60-second recipient cooldown and IP / recipient quotas.
3. Verify possible messaging charges, obtain explicit approval before real sends, and enable `TBML_ENABLED` on staging only with the authorized test number. Test replay rejection, wrong code, five attempts, concurrent correct requests, timeout and retry, failure handling, cross-origin requests, cleanup, duplicate accounts, link requiring existing password, customer signup, seller/reseller eligibility, disabled users and all installed login security/2FA controls. Use a custom `tbml_allow_otp_login` filter if needed to enforce marketplace/account-specific restrictions. No automatic account claim by billing phone. Verify returning users, password fallback, WooCommerce cart and session retention. Do not allow the OTP method to bypass any site-required MFA. No automatic upgrade of roles.
4. Production activation is a separate step only after staging checks and explicit approval. Use verified backups, a distinct production pepper, correct site configuration, `TBML_ALLOW_LIVE=false` for authorized-number-only pilot. Only enable the live switch after real pilot, charge approval, concurrency test, and security review. Keep the original password form. Never enable an unconfigured provider or public test bypass.
5. Rollback: set `TBML_ENABLED=false` or deactivate this plugin. Deactivation stops cleanup schedule; it does not delete mapped accounts, orders or tables. Review pending signup reservations after a failed/crashed account update; never auto-claim an existing account. Manual admin recovery and actual MySQL/schema checks are required before production.

## Optional standalone gateway

The Node gateway remains available for a distinct app if hosting capacity becomes available. It is not needed by this direct WordPress integration. Run `pnpm install --frozen-lockfile`, `pnpm typecheck`, `pnpm build`, `node --test test/security.test.js test/gateway.test.js` in a clean trusted environment without configured provider secrets. Production requires official Meta credentials, strong admin password, JWT secret and HTTPS. Replace in-memory OTP state with durable shared state before scaling. Do not use unofficial sender pairing, free-message claims, or paid hosting without approval.
