#!/usr/bin/env python3
"""Print the UK server's .env from the pipeline's secrets (environment variables)."""
import os
import sys

DOMAIN = os.environ["UK_DOMAIN"]
REQUIRED = ["UK_APP_KEY", "UK_DB_HOST", "UK_DB_PASSWORD"]

missing = [k for k in REQUIRED if not os.environ.get(k)]
if missing:
    sys.exit("Missing GitHub secrets: " + ", ".join(missing))


def env(name, default=""):
    return os.environ.get(name) or default


values = {
    "APP_NAME": "Agrisiti Learn",
    "APP_ENV": "production",
    "APP_KEY": env("UK_APP_KEY"),
    "APP_DEBUG": "false",
    "APP_URL": f"https://{DOMAIN}",
    "APP_REGION": "uk",
    "OTHER_ADMIN_URL": "https://academy-backends.agrisiti.com/admin",
    "UK_REGISTRATION_OPEN": env("UK_REGISTRATION_OPEN", "false"),
    "UK_ENQUIRY_EMAIL": env("UK_ENQUIRY_EMAIL", "info@agrisiti.com"),
    "FIRST_ADMIN_EMAIL": env("UK_ADMIN_EMAIL"),
    "FIRST_ADMIN_PASSWORD": env("UK_ADMIN_PASSWORD"),
    "FRONTEND_URL": "https://academy.agrisiti.com",
    "LOG_CHANNEL": "daily",
    "LOG_LEVEL": "warning",
    "DB_CONNECTION": "mysql",
    "DB_HOST": env("UK_DB_HOST"),
    "DB_PORT": "3306",
    "DB_DATABASE": "agrisiti_uk",
    "DB_USERNAME": "agrisiti",
    "DB_PASSWORD": env("UK_DB_PASSWORD"),
    "MYSQL_ATTR_SSL_CA": "/etc/ssl/certs/rds-global-bundle.pem",
    "SESSION_DRIVER": "database",
    "SESSION_SECURE_COOKIE": "true",
    "SESSION_SAME_SITE": "lax",
    "CACHE_STORE": "database",
    "QUEUE_CONNECTION": "database",
    "BROADCAST_CONNECTION": "null",
    "FILESYSTEM_DISK": "public",
    "MAIL_MAILER": env("MAIL_MAILER", "smtp"),
    "MAIL_HOST": env("MAIL_HOST"),
    "MAIL_PORT": env("MAIL_PORT", "587"),
    "MAIL_USERNAME": env("MAIL_USERNAME"),
    "MAIL_PASSWORD": env("MAIL_PASSWORD"),
    "MAIL_ENCRYPTION": env("MAIL_ENCRYPTION", "tls"),
    "MAIL_FROM_ADDRESS": env("MAIL_FROM_ADDRESS", "info@agrisiti.com"),
    "MAIL_FROM_NAME": "Agrisiti Learn",
    # Coco. Empty = Coco's typed replies are unavailable; the course finder still works.
    "ANTHROPIC_API_KEY": env("UK_ANTHROPIC_API_KEY"),
}

for key, value in values.items():
    if "\n" in value:
        sys.exit(f"{key} must be a single line")
    escaped = value.replace("\\", "\\\\").replace('"', '\\"').replace("$", "\\$")
    print(f'{key}="{escaped}"')
