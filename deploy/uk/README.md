# One address, one database per region

Everything is at `https://academy-backends.agrisiti.com`. The UK (Agrisiti Learn) has its own
database, `agrisiti_uk`, on the same database server as the main one, and its own copy of the
backend beside it (`/var/www/agrisiti-uk`). `bootstrap/region.php` sends each request to the right copy.

| Request | Database |
| --- | --- |
| API with the header `X-Region: uk` | UK |
| API with `X-Region: ng`, or no header | Main (Nigeria and worldwide) |
| `/api/uk/...`, `/api/ng/...` | Same choice, written in the address |
| Admin, tutor and facilitator panels | Chosen in the region menu (login page and top bar) |

What you create in a panel is saved in the chosen region's database. Superadmins are copied to
the UK with the password they had at that moment; later password changes, and removing an
account, are done in each region. UK uploads are at `/uk/storage/...`.

After each main deploy the pipeline job `deploy-uk` runs `deploy/uk/deploy.sh`, which brings the UK
copy up to date. GitHub variables: `UK_DEPLOY_ENABLED` = `true` turns the job on;
`UK_REGISTRATION_OPEN` = `true` opens UK sign-up, once the UK privacy notice is published.

To go back to one shared copy, delete `/var/www/agrisiti-uk/.ready`.

## Moving the UK to another AWS region later

Copy the `agrisiti_uk` database and `/var/www/agrisiti-uk/storage`, and keep the UK `.env`
(its `APP_KEY` must not change).
