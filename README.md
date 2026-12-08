# Gnana Sakthi Peedam website

The website of Gnana Sakthi Peedam, Tiruvannamalai (gnanasakthipeedam.in): the Kodi Lingam Thiruppani and Dhyanalingam registration.

## Files
| File | What it is |
|---|---|
| `index.html` | The original site, which is live on Hostinger |
| `index2.html` | New demo design for client review: animated language selection (Tamil, English, Kannada, Telugu, Hindi), a scroll-driven story, the registration form, Razorpay payment and WhatsApp Click to Chat |
| `assets/` | Images (supplied by the client) |
| `NOTES.md` | Decisions (WhatsApp method, payment) |

## Flow in `index2.html`
Form → Razorpay checkout → payment success → WhatsApp opens with the registration and payment details pre-filled (`wa.me`) → the customer presses Send.

## Project layout
```
index.html          original site (live on Hostinger)
index2.html         new demo design (no keys or phone numbers inside)
assets/             images
api/settings.php    public flags for the page (payment on/off, test prefill)
api/create-order.php creates the Razorpay order on the server (uses the Key Secret)
api/complete.php    verifies the payment signature, then builds the WhatsApp link
api/lib.php         shared helpers (blocked from direct access)
.env.example        template for .env  (.env itself is git-ignored)
.htaccess           blocks .env / .git / lib.php on Apache (Hostinger)
dev-router.php      same blocking for PHP's built-in server (local testing)
```

## Settings: `.env` (copy from `.env.example`)
| Key | Test | Live |
|---|---|---|
| `PAYMENT_ENABLED` | `true` | `true` |
| `TEST_PREFILL` | `true` | **`false`** |
| `RAZORPAY_KEY_ID` / `RAZORPAY_KEY_SECRET` | `rzp_test_...` | Client's `rzp_live_...` |
| `AMOUNT_PAISE` | `10000` (₹100) | **`650000`** (₹6,500) |
| `WHATSAPP_NUMBER` | Developer's number | **Client's number** |

Security: the amount is set on the server, and the WhatsApp "PAID" message is only built after the Razorpay signature has been verified.

## Run locally (PHP 8+)
```
cp .env.example .env      # then fill in the values
php -S 127.0.0.1:5577 dev-router.php
```
Then open http://127.0.0.1:5577/index2.html

## Before going live
- [ ] Upload to Hostinger and create `.env` there (not in git)
- [ ] Whitelist the Hostinger server IP for the live Razorpay keys
- [ ] Get the client's Razorpay KYC approved and use the live key
- [ ] Set the settings in the table above to their live values
- [ ] Add Terms, Privacy, Refund and Contact pages
- [ ] Get the Kannada, Telugu and Hindi text checked by native speakers
