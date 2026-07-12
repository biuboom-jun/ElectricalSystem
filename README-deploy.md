# Deployment

This application now has server-side users, orders, sessions, and usage logs in
SQLite. GitHub Pages can host only a static demonstration and must not be used
as the live purchase or login endpoint.

## Run locally or on a server

1. Install Docker Desktop (Windows) or Docker Engine (Linux server).
2. From this directory, run:

   ```powershell
   docker compose up -d --build
   ```

3. Open `http://localhost:8080/login.html`. The included Docker profile is a
   development profile using a mock payment button. It creates an order, adds 5
   uses on activation, and decrements one use when the user logs in.

For another device on the same LAN, replace `localhost` with the computer's
IPv4 address, for example `http://192.168.1.20:8080/login.html`.

## Publish publicly

Run the same service on an internet-accessible HTTPS domain. For production,
override the Docker environment instead of using the mock profile:

```text
APP_ENV=production
APP_SECRET=<long random secret>
PAYMENT_PROVIDER=wechat
PRODUCT_PRICE_FEN=<price in fen>
WECHAT_APP_ID=<appid>
WECHAT_MCH_ID=<merchant id>
WECHAT_MCH_SERIAL_NO=<merchant certificate serial>
WECHAT_PRIVATE_KEY_PATH=<path inside the PHP container>
WECHAT_NOTIFY_URL=https://your-domain.example/api.php?action=wechat_notify
WECHAT_API_V3_KEY=<32 byte API v3 key>
WECHAT_PLATFORM_CERT_PATH=<trusted WeChat Pay platform certificate>
```

The `wechat_notify` endpoint verifies the notification signature, decrypts the
transaction, checks the paid amount, and changes a pending order to paid only
once. Protect the private key, API v3 key, and database volume; none belongs in
Git or GitHub Pages.

The checkout page currently uses `api.qrserver.com` only to render the returned
Native payment URL as an image. For a production deployment, vendor a local QR
code renderer before launch so payment URLs are not sent to that third party.
