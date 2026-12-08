# Gnana Sakthi Peedam website

The website of Gnana Sakthi Peedam, Tiruvannamalai (gnanasakthipeedam.in): the Kodi Lingam Thiruppani and Dhyanalingam registration.

## Folders
| Folder | What it holds |
|---|---|
| `frontend/` | The website: `index.html` (original live site), `index2.html` (new demo design), `assets/` (images) |
| `backend/` | The PHP code: Razorpay order creation, payment verification and the WhatsApp link, plus `.env` settings |
| root | `README.md`, `NOTES.md` (decisions), `.htaccess`, `dev-router.php` (local testing) |

## Flow in `index2.html`
Form → Razorpay checkout → payment success → WhatsApp opens with the registration and payment details pre-filled (`wa.me`) → the customer presses Send.

## Project layout
```
frontend/
  index.html            original site (live on Hostinger)
  index2.html           new demo design (no keys or phone numbers inside)
  assets/               images
backend/
  settings.php          public flags for the page (payment on/off, test prefill)
  create-order.php      creates the Razorpay order on the server (uses the Key Secret)
  complete.php          verifies the payment signature, e-mails the details, then builds the WhatsApp link
  mailer.php            small SMTP mailer for Gmail / Hostinger email (blocked from direct access)
  lib.php               shared helpers (blocked from direct access)
  .env.example          template for backend/.env  (.env itself is git-ignored)
  .htaccess             blocks .env, lib.php and mailer.php on Apache (Hostinger)
.htaccess               blocks hidden files (.env, .git) everywhere
dev-router.php          same blocking for PHP's built-in server (local testing)
```
The page calls the backend at `../backend/` (see `API_BASE` in `frontend/index2.html`). Keep both folders side by side on the server.

## Settings: `backend/.env` (copy from `backend/.env.example`)
| Key | Test | Live |
|---|---|---|
| `PAYMENT_ENABLED` | `true` | `true` |
| `TEST_PREFILL` | `true` | **`false`** |
| `RAZORPAY_KEY_ID` / `RAZORPAY_KEY_SECRET` | `rzp_test_...` | Client's `rzp_live_...` |
| `AMOUNT_PAISE` | `10000` (₹100) | **`650000`** (₹6,500) |
| `WHATSAPP_NUMBER` | Developer's number | **Client's number** |
| `MAIL_ENABLED` | `true` | `true` |
| `SMTP_USER` / `SMTP_PASS` | A Gmail + its App Password | Client Gmail App Password, or Hostinger email (`smtp.hostinger.com`) |
| `MAIL_TO` | Developer's Gmail | **Client's Gmail** |
| `MAIL_CUSTOMER` | `false` | `true` if the customer should get a confirmation |

Security: the amount is set on the server, and the WhatsApp "PAID" message is only built after the Razorpay signature has been verified.

## Run locally (PHP 8+)
```
cp backend/.env.example backend/.env      # then fill in the values
php -S 127.0.0.1:5577 dev-router.php      # run from the repo root
```
Then open http://127.0.0.1:5577/frontend/index2.html

## Before going live
- [ ] Upload `frontend/` and `backend/` to Hostinger and create `backend/.env` there (not in git)
- [ ] Whitelist the Hostinger server IP for the live Razorpay keys
- [ ] Get the client's Razorpay KYC approved and use the live key
- [ ] Set the settings in the table above to their live values
- [ ] Add Terms, Privacy, Refund and Contact pages
- [ ] Get the Kannada, Telugu and Hindi text checked by native speakers

<!-- push test -->
