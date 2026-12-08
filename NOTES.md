# Gnana Sakthi Peedam website: decisions

## WhatsApp integration: chosen method (2026-12-07)
**WhatsApp Click to Chat** (a `wa.me` link with a pre-filled message)

- **Cost:** ₹0, always. No Meta account, no API, no template, no token.
- **Needs:** only the WhatsApp number that receives the details, written with the country code and without `+` or spaces (e.g. `91XXXXXXXXXX`).
- **Where to set it:** `index2.html` → `CONFIG.WHATSAPP_NUMBER`
- **Flow:** Customer fills the form → (payment) → WhatsApp opens with the details pre-filled → the customer presses **Send** → the message reaches the client's WhatsApp.
- **Limitation:** If the customer does not press Send, the message does not arrive. Free backup option: Google Sheet or email.
- **Rejected:** WhatsApp Cloud API. It is automatic, but every message costs money in live, and the client wants zero cost. Unofficial "free WhatsApp API" tools were also rejected, because they risk a number ban.
