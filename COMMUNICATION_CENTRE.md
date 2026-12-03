# Communication Centre — Facebook & WhatsApp two-way inbox

Classic POS receives customer messages from your **Facebook Page** (Messenger and Page post comments) and your **WhatsApp Business** number. Staff can read and reply from inside the POS, look up real stock and prices, and get AI-drafted replies that a person must approve before anything is sent.

Only official Meta APIs are used: the Graph API, the Messenger Platform, Page webhooks and the WhatsApp Business Cloud API. There is no scraping and no browser automation.

---

## 1. How it works

```
Customer ──► Facebook Page / WhatsApp number
                    │  (Meta webhook, HTTPS POST, signed with your app secret)
                    ▼
     webhooks/meta.php  ── verifies X-Hub-Signature-256, stores the raw event (de-duplicated by hash)
                    ▼
     CommWebhookProcessor ── saves contact, conversation, message, attachments (de-duplicated by message id)
                    ▼
     communication_centre.php (inbox polls every 8 s) ── staff read, look up products, ask AI, approve
                    ▼
     CommSender ── checks the messaging window ──► Graph API / Cloud API ──► customer's original chat
                    ▲
     delivery / read receipts come back through the same webhook
```

* **Facebook Messenger:** text, images, video, audio and files; postbacks; reactions; ad and link referrals (ad ID, ad title, post); delivery and read receipts; replies sent from Meta Business Suite (echoes) are recorded as "sent outside POS".
* **Facebook Page comments:** each commenter on a post becomes a conversation. You can post a public reply under the comment, or send one private Messenger reply per comment within 7 days.
* **WhatsApp:** text, image, video, audio, documents, stickers, location, contacts, button and list replies, catalogue orders and Click-to-WhatsApp ad referrals; sent, delivered, read and failed statuses; approved templates.
* **Messaging policy enforcement:**
  * WhatsApp allows free-form replies only within 24 hours of the customer's last message. After that, only an approved template can be sent.
  * Messenger allows standard replies within 24 hours. With Meta's **Human Agent** permission, which you enable in settings, staff can reply for up to 7 days.
  * Replies the platform would refuse are blocked before any API call, with a plain-language explanation.

## 2. Setting up (one time)

### 2.1 Server configuration

All secrets live on the server only, either as environment variables or in **`config/communication.local.php`**. Environment variables win. An example with every key is in `config/communication.local.example.php`.

`config/communication.local.php` has already been created with:

* a freshly generated **`COMM_ENCRYPTION_KEY`**, which encrypts stored Page and WhatsApp access tokens with libsodium;
* a random **`META_WEBHOOK_VERIFY_TOKEN`**.

You still need to fill in:

| Key | Where to find it |
|---|---|
| `META_APP_ID` | Meta App Dashboard → App settings → Basic |
| `META_APP_SECRET` | Meta App Dashboard → App settings → Basic → App secret (used to verify every webhook) |
| `APP_BASE_URL` | The public **HTTPS** address of this POS, e.g. `https://pos.yourbusiness.co.zw` |
| `OPENAI_API_KEY` *(optional)* | Leave empty to reuse the Business Adviser's key. Without any key, the assistant uses rules-based drafts built from the same verified data. |

> **Back up `config/communication.local.php` privately.** If the encryption key is lost, you only need to reconnect the accounts; message history is not affected. Never email the file, commit it or put it in a shared folder. Apache is blocked from serving it by `config/.htaccess`, and the PHP dev server's router blocks `config/` too.

### 2.2 A public HTTPS address (required by Meta)

Meta can only deliver webhooks to a public HTTPS URL. `localhost` or a LAN IP will not receive messages. Choose one of:

* **Recommended:** host the POS on a server or domain with an SSL certificate.
* **For testing:** expose your PC through a secure tunnel such as Cloudflare Tunnel or ngrok, and set `APP_BASE_URL` to the tunnel's HTTPS address. Only the webhook needs to be public; staff still sign in normally.

Open **Communication Centre → ⚙ Communication Settings**. The setup checklist shows what is still missing and gives you the exact URLs to copy into Meta.

### 2.3 Meta app (developers.facebook.com)

1. Create a Meta developer account and an app of type **Business**. Connect it to your Meta Business portfolio.
2. **App settings → Basic:** add a Privacy Policy URL and your App Domain (required before going live). Copy the App ID and App Secret into the config.
3. Add the products **Facebook Login for Business** (or Facebook Login), **Messenger**, **Webhooks** and **WhatsApp**.
4. **Facebook Login → Settings → Valid OAuth Redirect URIs:** paste `{APP_BASE_URL}/communication_facebook_connect.php`. It is shown on the settings page.
5. **Webhooks → Page:** set the callback URL to `{APP_BASE_URL}/webhooks/meta.php` and the verify token to your `META_WEBHOOK_VERIFY_TOKEN`. Subscribe to `messages`, `messaging_postbacks`, `message_deliveries`, `message_reads`, `message_echoes`, `messaging_referrals`, `message_reactions` and `feed`.
6. **WhatsApp → Configuration → Webhook:** use the same callback URL and verify token, then subscribe to `messages` and `message_template_status_update`.

### 2.4 Connect the Facebook Page

Go to Communication Settings → **Connect with Facebook**. Sign in as someone who manages the Page, approve the permissions, and choose the Page.

The POS then:

1. verifies the Page token;
2. subscribes the Page to the webhook fields;
3. encrypts and stores the token.

Page tokens obtained this way do not normally expire. For the most robust setup, an advanced option lets you paste a Page token generated by a Business Manager **System User**.

### 2.5 Connect WhatsApp

1. In **WhatsApp → API Setup**, add and verify your business phone number. Note the **Phone number ID** and the **WhatsApp Business Account ID** (these are numeric IDs, not the phone number itself).
2. In **Business Settings → Users → System users**:
   * create a system user (Admin);
   * assign it your app and the WhatsApp account (full control);
   * **Generate token** with `whatsapp_business_messaging` and `whatsapp_business_management`. System-user tokens do not expire.
3. In Communication Settings → WhatsApp, enter both IDs and the token, then click **Verify & connect**. The POS checks the number, subscribes the app to the WhatsApp Business Account, and syncs your approved templates.
4. Create message templates in **WhatsApp Manager**, then click **Sync templates**. Business-initiated template messages need a payment method on the WhatsApp Business Account.

### 2.6 Permissions and App Review

While the app is in **Development mode**, only people with a role on the app (admins, developers, testers) can message it. That is enough to test. To receive messages from the public you need **Business Verification** and **App Review** for Advanced Access to:

| Permission | Used for |
|---|---|
| `pages_messaging` | Read and reply to Messenger conversations |
| `pages_manage_metadata` | Subscribe the Page to webhooks |
| `pages_show_list` | List your Pages during connection |
| `pages_read_engagement`, `pages_read_user_content` | Read post details and comments |
| `pages_manage_engagement` | Reply to comments |
| `business_management` | Pages owned through a Business portfolio |
| Human Agent *(optional)* | Messenger replies up to 7 days after the customer's last message |
| `whatsapp_business_messaging`, `whatsapp_business_management` | Send and receive WhatsApp messages, templates |

For App Review, Meta asks for a screencast. Record: a customer message arriving in the Communication Centre → a staff member opening it → replying → the reply arriving on Facebook.

### 2.7 Staff access

| Role | Access |
|---|---|
| Admin | Everything, including connecting accounts, settings and staff access |
| Manager | Read and reply, assign, update CRM fields, AI drafts, quotations |
| Cashier / Viewer | **No access** unless an admin grants *Read only* or *Read & reply* in Communication Settings → Staff access |

## 3. Daily use

* **Inbox filters:** All / Facebook / WhatsApp; Unread, Read, Pending (awaiting your reply), Replied, Closed, Mine, Follow-up and Comments. Search works on name, phone and message text.
* **Products panel:** search the live inventory and insert *"name — price each, N in stock."* into the reply, or link products to the conversation as products of interest.
* **Quotation:** add products and quantities. Totals are calculated on the server from current POS prices, with a warning if a quantity exceeds stock. The quotation is inserted into the reply box for review.
* **AI suggest:** drafts a reply from the conversation history and verified POS facts only, and lists the facts it used, what needs confirmation, and follow-up questions. Any figure that doesn't match a POS price or stock quantity is flagged. The draft can't be sent until you tick *"I have reviewed this AI-drafted reply"* and click **Approve & send**.
* **Business information** (Settings): delivery, installation, hours, payment and location. The AI states these only if they are filled in; otherwise it says staff will confirm.
* **CRM:** link the contact to an existing customer, or create one. Possible duplicates (same phone, email or name) are shown first. WhatsApp contacts are linked automatically when exactly one customer has the same phone number. Each conversation tracks status, assigned staff, sales status (new → interested → quoted → won/lost), follow-up date and internal notes.

## 4. Database changes

Created by `database/migrations/20261113_communication_centre.php`. It only adds tables and is safe to re-run. No existing table was altered.

| Table | Purpose |
|---|---|
| `comm_accounts` | Connected Page / WhatsApp number, encrypted token, expiry, scopes, status |
| `comm_contacts` | Platform identity (PSID / wa_id), name, phone, link to `customers` |
| `comm_conversations` | Thread, status, unread count, referral/ad, assignment, follow-up, sales status, notes |
| `comm_messages` | Every inbound/outbound message; unique `(platform, external_message_id)` prevents duplicates |
| `comm_attachments` | Media stored privately in `storage/communication/` (not web-accessible) |
| `comm_message_status_events` | Delivery/read/failed history |
| `comm_webhook_events` | Raw webhook deliveries (de-duplicated by SHA-256), processing status, retry |
| `comm_conversation_products` | Products of interest per conversation |
| `comm_ai_suggestions` | Every AI draft, its analysis, and who approved it |
| `comm_wa_templates` | Synced WhatsApp templates |
| `comm_settings` | Business reply information, currency |
| `comm_audit_log` | Who did what, and when (sends, failures, AI approvals, assignments, connections) |

Staff permissions reuse the existing `user_permissions` table (`comm_view`, `comm_reply`). New-message alerts reuse `notifications`; message text is never copied into notifications.

## 5. Testing

```bash
bash tests/run_communication_tests.sh   # 78 checks: webhooks, de-duplication, windows, sending, AI, permissions
bash tests/http_smoke.sh                # 42 checks through the real web server, incl. the real Graph API
```

Both scripts build a temporary database for each run (named like `inventory_run1234_commtest`, using the process ID so runs at the same time cannot collide), copying table structures only, and delete it afterwards, even if a run is interrupted. Set `TEST_DB` to choose the name; it must end in `_commtest`, and the tests refuse to run against any other database.

**Live acceptance test** (needs a connected Page and number):

1. Message the Page from a tester account; the message appears within about 8 seconds.
2. Reply from the POS; it arrives in Messenger.
3. Repeat both steps on WhatsApp.
4. Ask *"how much are the black rubber tiles?"* and click AI suggest; check the price and stock match the Products page.

## 6. Troubleshooting

| Symptom | Check |
|---|---|
| Meta says "callback URL couldn't be validated" | `APP_BASE_URL` must be public HTTPS and `META_WEBHOOK_VERIFY_TOKEN` must match exactly |
| No messages arrive | Settings → Webhook health; Page subscription (*Check connection*); app in Development mode only accepts app-role users |
| Webhook events rejected | `META_APP_SECRET` wrong (signature check fails); for a separate WhatsApp app set `WHATSAPP_APP_SECRET` |
| "Token expired" banner | Reconnect in Communication Settings. Admins are notified automatically. |
| "Window closed" | WhatsApp: send a template. Messenger: wait for the customer, or enable Human Agent after Meta approval. |
| Failed webhook events | Settings → Webhook health → *Retry failed events* |
| Slow or failed calls to Meta on some networks | The POS uses IPv4 by default. To allow IPv6 set `COMM_CURL_IPRESOLVE=any`. |

---

## 7. AI customer assistant (automatic replies + website chat)

Switch it on in **Communication Settings → AI customer assistant**. It is **off by default**.

| Feature | What it does |
|---|---|
| **Auto-reply on WhatsApp & Messenger** | Answers enquiries automatically using live POS prices and stock, plus the business information you enter. Choose **Always (24/7)** or **Only outside business hours**. |
| **Website chat** | A chat bubble on the customer catalogue (`catalogue.php`). It answers only from what the catalogue may show and offers a WhatsApp button for staff. |

**Guardrails.** All of these are enforced before anything is sent and covered by `tests/ai_assistant_selftest.php`:

* **Handed to staff, never answered by the AI:** complaints, refunds, payments, orders and reservations, quotations, requests for a person ("STAFF"), photos or other media, and products it can't find. The customer gets a polite holding message ("someone will reply shortly", or your opening hours if you're closed), and staff get a high-priority notification. The conversation shows a **Needs staff** tag.
* **Unverified figures are blocked:** any AI draft containing a price or quantity that doesn't match the POS is never sent; the conversation is handed over instead.
* **Stays quiet** while staff are replying (30 minutes), for 12 hours after a handover, when the conversation is closed or paused, and above the hourly limit per customer (default 6).
* **Never replies to public Page comments.**
* **Clearly labelled:** the first AI message introduces the assistant and says "Reply STAFF at any time to talk to a person". In the inbox, AI messages are marked 🤖 *AI auto-reply* and the conversation stays unread so staff can review it.
* **Staff control:** each conversation has **Pause AI for this customer** / **Resume AI**.
* **Web chat protection:** rate-limited per visitor (20 messages per 10 minutes); refuses requests from other websites; only shows active, in-stock products, with prices and stock wording per the catalogue settings.

**AI quality.** Without `OPENAI_API_KEY` the assistant uses rules-based replies: prices, stock, greetings, thanks and opening hours, with everything else handed to staff. Add the key to `config/communication.local.php` for natural conversational answers. The same guardrails apply either way.

Database changes: `database/migrations/20261117_ai_customer_assistant.php` adds `comm_conversations.ai_mode / ai_handover_at / ai_handover_reason`, the message source `ai_auto`, and the table `comm_webchat_messages`. It only adds things and is safe to re-run.

---

## 8. Entering setup details on the settings page (no file editing)

You can type the **Facebook App ID, App Secret, public web address and OpenAI key** on *Communication Settings → Connection setup* instead of editing `config/communication.local.php`:

* **App ID and App Secret** are checked with Facebook when you click **Save & check**; wrong details are rejected and nothing is saved.
* **The public address** must start with `https://`. The POS tests it the same way Facebook will and warns you if it can't be reached.
* **The App Secret and OpenAI key** are stored encrypted with `COMM_ENCRYPTION_KEY` (which stays in the config file) and are never shown again.
* **Values in the config file or environment take priority**, and appear as read-only on the page.

Each step has a built-in **"Show me how"** guide. Facebook needs no manual token: once both steps are done, click **Connect with Facebook**, from the public address. WhatsApp needs a Phone number ID, a WhatsApp Business Account ID and a System User access token; the WhatsApp card has a step-by-step guide.
