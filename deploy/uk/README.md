# The UK site's own backend and database

The UK (Agrisiti Learn) has its own database, `agrisiti_uk`, on the same database
server as the main one, and its own copy of the backend on the same web server
(`/var/www/agrisiti-uk`). Nothing is shared between the two databases. After each main
deploy the pipeline job `deploy-uk` runs `deploy/uk/deploy.sh`, which brings the UK up to date.

| | Main | UK |
| --- | --- | --- |
| API | academy-backends.agrisiti.com/api | uk-academy-backends.agrisiti.com/api |
| Admin | academy-backends.agrisiti.com/admin | uk-academy-backends.agrisiti.com/admin |

What you create in an admin panel is saved in that panel's database. The region
menu at the top of each panel opens the other one. Superadmins are copied to the UK with the
password they had at that moment; later password changes, and removing an account, are done on each panel.

## Switches (GitHub → Settings → Secrets and variables → Actions → Variables)

- `UK_DEPLOY_ENABLED` = `true`: build and update the UK copy.
- `UK_LIVE` = `true`: the main site stops serving the UK. Set it only after the website
  has been published with `VITE_API_BASE_URL_UK=https://uk-academy-backends.agrisiti.com/api`.
- `UK_REGISTRATION_OPEN` = `true`: open UK sign-up, once the UK privacy notice is published.

DNS: an A record for `uk-academy-backends` pointing to the web server.

## Moving to another AWS region later

Copy the `agrisiti_uk` database and `/var/www/agrisiti-uk/storage` to the new server, keep the
UK `.env` (its `APP_KEY` must not change), and point the DNS record there.
