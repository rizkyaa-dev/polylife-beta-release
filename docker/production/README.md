# PolyLife deployment and web rollback

Before the first release with billing, the VPS operator installs the updated
`compose.yml` at `/opt/polylife/compose.yml` and the root-owned Python helper at
`/usr/local/libexec/polylife-deploy.py`. Apply the exact Midtrans location and
loopback upstream from `nginx.conf` to the live HTTPS virtual host. Validate and
reload Nginx through the existing host procedure. The deploy workflow uses
`deploy-safe` so an older helper rejects the release before changing containers.

The new helper first stops the scheduler and drains the previous workers using
the Compose grace periods. It applies migrations, checks that the billing route
is registered, and waits for the new workers before switching web traffic. The
billing listener on port 8087 binds to loopback, and Nginx sends only
`/api/webhooks/midtrans` to it.

To revert to a specific previous web image, run
`sudo -n /usr/local/sbin/polylife-deploy rollback "$PREVIOUS_WEB_DIGEST"` with the
verified full digest of that release. The helper starts the previous web image
while keeping the billing and worker image pinned in `services.env`. It retains
the expanded database schema. The available checkout and account views depend on
the web version running during recovery.

Use both `image.env` and `services.env` alongside the normal `.env` for manual
Compose starts. Preserve the pinned service digest in the registry. Check
`polylife-deploy status`, container health, the latest queue errors, and the
Midtrans notification history during a rollback. The proxy returns 503 when
the billing listener is unavailable. If delivery retries are exhausted, reconcile
affected payments and refunds against Midtrans's status and notification history
using the billing-capable release.
