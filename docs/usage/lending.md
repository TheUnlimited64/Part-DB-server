---
title: Lending
layout: default
parent: Usage
---

# Lending

Enable categories under **System → Lending categories**. Each category is configured individually. Use **Lendable items** in the navbar to check out an item and **Open loans** in the sidebar to record a return.

For lending, catalogue each physical item as a separate Part with one lot containing one known unit, without a measurement unit. Checkout withdraws that unit, and return restores it to its original lot. A category change or deactivation leaves open loans returnable. Existing bulk stock remains usable through normal Part-DB inventory functions.

## Permissions

Grant the applicable **Lending** permissions through the native user or group editor. Catalogue and open-loan access also require Part read permission. Checkout requires catalogue, availability, and checkout access, and respects lot ownership. Return requires availability and return access. Date and borrower visibility can be granted independently to open-loan viewers. Category managers also need category edit permission. Native inventory readers continue to see the actual stock quantity.

## Sending reminders

Configure a real `MAILER_DSN` and set `LENDING_MANAGER_EMAIL` to the mailbox responsible for loans. Schedule the following hourly in the application environment. It uses the installation timezone. The `--dry-run` option reports eligible deliveries without sending mail or changing state.

```sh
php bin/console partdb:lending:send-reminders -n --env=prod
```

Reminders go separately to the borrower and manager 14 days and 7 days before the due date and on the due date. A short loan skips earlier milestones. After an outage, the command catches up on the latest applicable milestone through the due date. Temporary failures can retry within that milestone’s window. A message already in flight can arrive after return. If the process stops after SMTP acceptance and before recording delivery, a retry can send a duplicate.

Borrower name and email are removed from the live loan record when the item is returned. Database backups taken during an open loan can still contain that information.

## Building and upgrading

Keep the lending commits on a branch based on a recorded upstream commit. Run **Build Part-DB with lending** from that branch and enter the target upstream release and the commit immediately before the lending changes. The workflow applies the combined patch, builds the frontend, checks the application on SQLite, MySQL, MariaDB, and PostgreSQL, then creates the custom image artifact. The workflow also provides the patch and the exact patched source. The image tag includes both the upstream and lending commit IDs. Use `docker load -i partdb-lending.tar.gz` to load the image.

Before deploying, run migrations against a copy of the live database and confirm that an existing open loan can still be returned. Keep the prior compatible image and a database backup. Pin deployment to a verified custom image and disable update paths that replace it with an upstream-only image. Close all open loans before removing the lending migration or switching to an upstream-only deployment.
