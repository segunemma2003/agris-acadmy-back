# UK server (Agrisiti Learn)

The UK site has its own server and database in AWS London. The same pipeline
deploys both: a push to `main` updates the main server and, once switched on, this one.

## One-time setup

1. **AWS, region London (eu-west-2)**
   - EC2 → Key pairs → create `agrisiti-uk` (RSA, .pem) and keep the file safe.
   - CloudFormation → Create stack → upload `deploy/uk/stack.yml`. Choose the key pair
     and a database password (20 to 41 letters and numbers).
   - When it finishes, open **Outputs**: you need `ServerAddress` and `DatabaseHost`.
2. **DNS (Namecheap)**: add an A record, host `uk-academy-backends`, value `ServerAddress`.
3. **GitHub → the backend repository that runs the pipeline → Settings → Secrets and variables → Actions**

   | Secret | Value |
   | --- | --- |
   | `UK_EC2_HOST` | `ServerAddress` |
   | `UK_EC2_SSH_KEY` | the whole .pem file |
   | `UK_DB_HOST` | `DatabaseHost` |
   | `UK_DB_PASSWORD` | the database password |
   | `UK_APP_KEY` | output of `php artisan key:generate --show` (new, never changed later) |
   | `UK_ADMIN_EMAIL` | your admin email |
   | `UK_ADMIN_PASSWORD` | 12 characters or more; only used to create the account |
   | `UK_ANTHROPIC_API_KEY` | optional: turns on Coco's typed replies |

   | Variable | Value |
   | --- | --- |
   | `UK_DEPLOY_ENABLED` | `true` (add this last) |
   | `UK_REGISTRATION_OPEN` | `true` once the UK privacy notice is published |
   | `UK_ENQUIRY_EMAIL` | optional, default info@agrisiti.com |

   Email settings (`MAIL_*`) are shared with the main server.
4. **Run the pipeline** (Actions → CI/CD Pipeline → Run workflow). It ends by checking
   `https://uk-academy-backends.agrisiti.com/api/uk/site`.
5. **Website**: set `VITE_API_BASE_URL_UK=https://uk-academy-backends.agrisiti.com/api`
   where the website is built (Netlify, or the website repository's variables), then deploy it.

The UK admin panel is `https://uk-academy-backends.agrisiti.com/admin`. A superadmin has an
account on each server; the top bar of each panel links to the other.

## Good to know

- Setting `UK_DEPLOY_ENABLED` also makes the main server refuse `/api/uk`. Any UK
  records already in the main database stay there; they are not moved.
- The database keeps 7 days of backups. Uploaded files are on the server's own disk:
  turn on EBS snapshots for it.
