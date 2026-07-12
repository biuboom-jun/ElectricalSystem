# Deployment

This site needs PHP because `login.html` calls `update_count.php`, which updates
the usage counter in `data.js`. It cannot be deployed to a static-only host.

## Run locally or on a server

1. Install Docker Desktop (Windows) or Docker Engine (Linux server).
2. From this directory, run:

   ```powershell
   docker compose up -d --build
   ```

3. Open `http://localhost:8080/login.html`.

For another device on the same LAN, replace `localhost` with the computer's
IPv4 address, for example `http://192.168.1.20:8080/login.html`.

## Publish publicly

Run the same command on an internet-accessible Linux server, allow inbound port
80 (or proxy a domain to port 8080), and point the domain DNS record at that
server. Do not expose `phpinfo.php` publicly; remove it before publishing.

The container writes login counts to `data.js`. A full image rebuild resets
those counts, so copy `data.js` out before redeploying if the current counts
must be retained.
