# Tenant WhatsApp Business Account (WABA) Connection Plan — Meta Embedded Signup

**Status:** Planned (Not Started)  
**Created:** 2026-12-14  
**Goal:** Allow each DoodhBee dairy tenant to connect their own WhatsApp Business Account (WABA) and phone number to our central Meta App via **Meta Embedded Signup (Tech Provider flow)** instead of manually copying tokens and Phone Number IDs.

---

## 1. Current State & Gaps in DoodhBee

- **Manual-only credentials (`views/settings/index.php`, `src/Controllers/Api/SettingsApiController.php`):**
  - Tenants must create a System User token in Meta Business Manager and manually paste `whatsapp_phone_number_id` and `whatsapp_api_token` into `tenant_settings`.
- **Plaintext token storage & exposure (`src/Controllers/Api/SettingsApiController.php`, `views/settings/index.php`):**
  - `GET /api/settings` returns raw `whatsapp_api_token`, and `views/settings/index.php` renders it in the HTML `<input type="password" value="...">`.
  - Submitting `updateWhatsApp()` with an empty token field overwrites the stored token with `NULL`.
- **Webhook handling (`src/Controllers/Api/WebhookApiController.php`):**
  - `GET/POST /api/webhooks/whatsapp` verifies `WHATSAPP_WEBHOOK_VERIFY_TOKEN` and `X-Hub-Signature-256` via `WHATSAPP_APP_SECRET`, and updates `whatsapp_messages` by `provider_message_id`.
  - It does not resolve `tenant_id` from `waba_id` / `metadata.phone_number_id`, nor handle `account_update`, `phone_number_quality_update`, or `message_template_status_update` webhooks.
- **24-hour customer service window / Template requirement (`src/Services/WhatsAppService.php`):**
  - `sendViaMetaCloud()` currently sends `type: 'document'` directly.
  - Meta Cloud API rejects business-initiated free-form messages sent outside the 24-hour customer-initiated window (error `131047`) unless sent as an **approved WhatsApp Message Template** (`type: 'template'`).

---

## 2. Target Architecture: Meta Embedded Signup Flow

```text
Tenant clicks "Connect WhatsApp Business Account" (views/settings/index.php)
   │
   ├─► 1. Frontend opens Facebook Login for Business JS SDK (FB.login with config_id)
   │      • Tenant logs in, creates/picks Meta Business + WABA + Phone Number, verifies OTP
   │      • Popup emits WA_EMBEDDED_SIGNUP postMessage → { waba_id, phone_number_id, business_id }
   │      • FB.login callback returns short-lived OAuth `code`
   │
   ├─► 2. Frontend POSTs { code, waba_id, phone_number_id, business_id } to DoodhBee backend
   │
   └─► 3. Backend (MetaEmbeddedSignupService) orchestrates via Graph API v21.0:
          a. Exchange `code` + App ID + App Secret → Business / System User access token
          b. Subscribe DoodhBee Meta App to tenant's WABA (`POST /{waba_id}/subscribed_apps`)
          c. Fetch phone metadata (`GET /{phone_number_id}`) → display number, verified name, quality
          d. Register phone number on Cloud API if needed (`POST /{phone_number_id}/register`)
          e. Encrypt & save token + metadata in `tenant_settings` (`whatsapp_provider = 'meta_cloud'`)
```

---

## 3. External Meta Platform Prerequisites (One-Time Setup in Meta)

1. **Meta App Configuration:** App ID, App Secret, and **Tech Provider** onboarding in the Meta App Dashboard (WhatsApp product added).
2. **Facebook Login for Business Configuration:** Create an Embedded Signup configuration (`META_EMBEDDED_SIGNUP_CONFIG_ID`) requesting `whatsapp_business_management` and `whatsapp_business_messaging`.
3. **App Review & Business Verification:** Required by Meta before external dairy tenants (non-admin/non-tester users) can connect their WABAs in live mode.
4. **Webhook & Compliance URLs:**
   - Webhook Callback URL: `https://<your-domain>/api/webhooks/whatsapp` (already in `routes_api.php`), subscribed to `messages`, `account_update`, `phone_number_quality_update`, and `message_template_status_update`.
   - Privacy Policy URL: `https://<your-domain>/privacy-policy` (`views/legal/privacy_policy.php`).
   - Data Deletion Callback URL (if required by Meta App Review).

---

## 4. Step-by-Step Implementation Plan

### Step 1: Environment & Platform Config
- Update `.env.example` with:
  - `META_APP_ID=`
  - `META_APP_SECRET=` (align/fallback with `WHATSAPP_APP_SECRET`)
  - `META_EMBEDDED_SIGNUP_CONFIG_ID=`
  - `META_GRAPH_API_VERSION=v21.0`
- Optionally expose non-secret Meta configuration (`META_APP_ID`, `META_EMBEDDED_SIGNUP_CONFIG_ID`) in Super Admin settings if runtime management via DB is preferred.

### Step 2: Database Schema & Migration (`database/schema.sql`, `scripts/migrate.php`)
- Add columns to `tenant_settings`:
  - `whatsapp_waba_id VARCHAR(100) NULL`
  - `whatsapp_meta_business_id VARCHAR(100) NULL`
  - `whatsapp_display_phone VARCHAR(30) NULL`
  - `whatsapp_verified_name VARCHAR(150) NULL`
  - `whatsapp_quality_rating VARCHAR(20) NULL`
  - `whatsapp_connection_type ENUM('manual', 'embedded_signup') DEFAULT 'manual'`
  - `whatsapp_connection_status ENUM('disconnected', 'pending', 'connected', 'error') DEFAULT 'disconnected'`
  - `whatsapp_connected_at DATETIME NULL`
  - `whatsapp_token_encrypted TINYINT(1) DEFAULT 0`
  - `whatsapp_template_name VARCHAR(100) NULL`
  - `whatsapp_template_lang VARCHAR(20) DEFAULT 'en'`
- Add indexes on `tenant_settings(whatsapp_phone_number_id)` and `tenant_settings(whatsapp_waba_id)` for O(1) webhook tenant lookup.
- Optionally add `delivered_at DATETIME NULL` and `read_at DATETIME NULL` to `whatsapp_messages` for full delivery tracking.

### Step 3: Token Encryption & Embedded Signup Service (`src/Services/MetaEmbeddedSignupService.php`)
- **Token encryption at rest:** AES-256-GCM encryption/decryption helper derived from `APP_KEY`, with backward-compatible fallback when `whatsapp_token_encrypted = 0`.
- **`getPublicConfig()`:** Returns `{ enabled, app_id, config_id, graph_version }` (never exposes `app_secret`).
- **`completeSignup(int $tenantId, array $input)`:**
  1. Validate `code`, `waba_id`, `phone_number_id` (plus optional `business_id` and 6-digit registration `pin`).
  2. Exchange `code` at `GET https://graph.facebook.com/{version}/oauth/access_token`.
  3. Subscribe our Meta App to the WABA: `POST /{waba_id}/subscribed_apps`.
  4. Fetch phone metadata: `GET /{phone_number_id}?fields=display_phone_number,verified_name,quality_rating,code_verification_status`.
  5. Register phone number (`POST /{phone_number_id}/register`) if needed / PIN supplied.
  6. Encrypt token and save all WABA metadata into `tenant_settings` with `whatsapp_provider = 'meta_cloud'`, `whatsapp_connection_type = 'embedded_signup'`, `whatsapp_connection_status = 'connected'`.
- **`syncConnectionStatus(int $tenantId)`:** Refreshes `quality_rating`, `verified_name`, `display_phone`, and webhook subscription state from Graph API.
- **`disconnect(int $tenantId)`:** Calls `DELETE /{waba_id}/subscribed_apps`, clears credentials, resets status to `disconnected`, and switches `whatsapp_provider` to `'browser'`.
- **`sendTestMessage(int $tenantId, string $phone)`:** Sends a quick verification message/template to confirm live delivery.

### Step 4: Routes & Controllers (`routes_api.php`, `routes.php`, `SettingsApiController.php`, `SettingsController.php`)
- Add API & web endpoints:
  - `GET /api/settings/whatsapp/meta-config`
  - `POST /api/settings/whatsapp/meta-connect`
  - `POST /api/settings/whatsapp/meta-sync`
  - `POST /api/settings/whatsapp/meta-disconnect`
  - `POST /api/settings/whatsapp/test`
  - (Optional Meta App Review compliance) `POST /api/webhooks/meta/data-deletion`
- Update `SettingsApiController::getSettings()` and `updateWhatsApp()`:
  - Mask `whatsapp_api_token` in responses (return `whatsapp_has_token: true` + masked preview; never return raw token).
  - Preserve existing token if manual `updateWhatsApp()` is submitted with an empty token field, and encrypt manually saved tokens.

### Step 5: Outbound Messaging & Multi-Tenant Webhooks (`WhatsAppService.php`, `WebhookApiController.php`)
- **`WhatsAppService.php`:**
  - Decrypt `whatsapp_api_token` before calling Graph API in `sendViaMetaCloud()`.
  - Support **WhatsApp Message Templates** (`type: 'template'` with PDF document header + body variables for customer name, billing month, amount, UPI ID) when `whatsapp_template_name` is configured, while keeping `type: 'document'` as fallback/in-window mode.
- **`WebhookApiController.php`:**
  - Resolve `tenant_id` via `entry[].id` (`waba_id`) or `value.metadata.phone_number_id`.
  - Handle `account_update` and `phone_number_quality_update` webhooks to keep `whatsapp_quality_rating` and `whatsapp_connection_status` up to date.
  - Enforce `WHATSAPP_APP_SECRET` signature verification strictly in production.

### Step 6: Tenant Settings UI (`views/settings/index.php`)
- Under **WhatsApp Gateway & Document Delivery → Meta Cloud API (Graph API)**:
  1. **Primary Embedded Signup / Connected Card:**
     - **Disconnected state:** **"Connect WhatsApp Business Account"** button that loads `https://connect.facebook.net/en_US/sdk.js`, listens to `WA_EMBEDDED_SIGNUP` events (verifying `facebook.com` origin), triggers `FB.login(...)`, and POSTs the payload to the backend with loading/error handling.
     - **Connected state:** Displays **Verified Business Name**, **Display Phone Number**, **WABA ID**, **Phone Number ID**, **Quality Rating badge** (`GREEN`/`YELLOW`/`RED`), **Send Test Message**, **Refresh Status**, and **Disconnect** actions.
  2. **Collapsible "Manual Credentials (Advanced)" section:**
     - Retains `whatsapp_phone_number_id` + `whatsapp_api_token` inputs (without echoing raw token into HTML) plus optional **Invoice Template Name** & **Language** fields.

### Step 7: Tests & Verification (`tests/whatsapp_test_suite.php`)
- Add unit & integration tests (with mocked Graph API HTTP responses so tests run offline):
  - Token encryption/decryption roundtrip and legacy plaintext fallback
  - Token masking in `GET /api/settings` and preserving token on partial updates
  - `MetaEmbeddedSignupService` validation & DB persistence
  - Multi-tenant webhook routing by `waba_id` / `phone_number_id` and quality/status updates
  - Template payload vs document payload generation in `WhatsAppService`

---

## 5. Open Decisions to Confirm Before Starting

1. **Billing & Token Model:** Should each dairy tenant attach their own payment method inside their WABA during Embedded Signup (standard self-serve Tech Provider model, zero Meta conversation fee on DoodhBee), or will DoodhBee cover messaging via a shared credit line?
2. **Utility Template Support:** Since monthly milk bills are business-initiated (outside 24h), should we include **Utility Template** support (and optionally auto-create a default `doodhbee_monthly_bill` template on the tenant's WABA upon signup)?
3. **Meta App Credentials:** Do you already have `META_APP_ID`, `META_APP_SECRET`, and `META_EMBEDDED_SIGNUP_CONFIG_ID` ready, or should the UI gracefully display a "Meta App not yet configured by platform admin" notice until `.env` is populated?
