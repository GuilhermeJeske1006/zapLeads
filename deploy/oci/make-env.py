#!/usr/bin/env python3
"""Builds the production .env for the OCI stack from the local one.

    python3 deploy/oci/make-env.py --domain app.1-2-3-4.sslip.io [--wuzapi-env ~/projetos/wuzapi/.env] [--no-imports]

--no-imports (small VM, e.g. Hostinger KVM 1/2): the monthly Receita and places imports don't run
on the server (RECEITA_AUTO_IMPORT / PLACES_AUTO_IMPORT=false, no worker-receita); they run on this
machine and go up with `deploy.sh <host> receita|places`.

Keeps the integration keys of the local .env (Anthropic, OpenAI, Mapbox, SMTP, Stripe, ...) and
APP_KEY (encrypted columns of migrated data need it), replaces every infrastructure value, and
generates new passwords/tokens. An existing output file keeps its generated secrets, so running it
again never rotates a database password under a live volume.

Writes deploy/oci/.secrets/production.env (gitignored, mode 600). Prints key names only.
"""
import argparse
import os
import secrets
import string
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / "deploy/oci/.secrets/production.env"

# Local-only or replaced below: never copied from the dev .env.
DROP = {
    "APP_ENV", "APP_DEBUG", "APP_URL", "LOG_CHANNEL", "LOG_STACK", "LOG_LEVEL", "DB_CONNECTION", "DB_HOST",
    "DB_PORT", "DB_DATABASE", "DB_USERNAME", "DB_PASSWORD", "DB_URL", "SESSION_DRIVER", "SESSION_DOMAIN",
    "SESSION_SECURE_COOKIE", "SESSION_ENCRYPT", "CACHE_STORE", "QUEUE_CONNECTION", "BROADCAST_CONNECTION",
    "MEMCACHED_HOST", "REDIS_CLIENT", "REDIS_HOST", "REDIS_PASSWORD", "REDIS_PORT", "REVERB_APP_ID",
    "REVERB_APP_KEY", "REVERB_APP_SECRET", "REVERB_HOST", "REVERB_PORT", "REVERB_SCHEME", "REVERB_SERVER_PORT",
    "VITE_REVERB_APP_KEY", "VITE_REVERB_HOST", "VITE_REVERB_PORT", "VITE_REVERB_SCHEME", "RECEITA_DB_HOST",
    "RECEITA_DB_PORT", "RECEITA_DB_DATABASE", "RECEITA_DB_USERNAME", "RECEITA_DB_PASSWORD", "WUZAPI_BASE_URL",
    "WUZAPI_WEBHOOK_URL", "WUZAPI_COMPOSE_DIR", "WUZAPI_ADMIN_TOKEN", "OPERATIONS_HEALTH_TOKEN",
    "TWILIO_WEBHOOK_VALIDATE", "SIMULATOR_ENABLED", "APP_MAINTENANCE_DRIVER", "PUSHER_APP_ID", "PUSHER_APP_KEY",
    "PUSHER_APP_SECRET", "PUSHER_HOST", "PUSHER_PORT", "PUSHER_SCHEME", "PUSHER_APP_CLUSTER", "BCRYPT_ROUNDS",
    "PLACES_AUTO_IMPORT", "RECEITA_AUTO_IMPORT", "PLACES_DUCKDB_BIN", "FILESYSTEM_DISK",
}

# Generated once, then kept from the existing output file.
GENERATED = ["DB_PASSWORD", "REDIS_PASSWORD", "RECEITA_DB_PASSWORD", "WUZAPI_DB_PASSWORD", "REVERB_APP_ID",
             "REVERB_APP_KEY", "REVERB_APP_SECRET", "OPERATIONS_HEALTH_TOKEN", "WUZAPI_ADMIN_TOKEN",
             "WUZAPI_GLOBAL_ENCRYPTION_KEY", "WUZAPI_GLOBAL_HMAC_KEY"]


def parse(path: Path) -> dict:
    values = {}
    if not path.exists():
        return values
    for line in path.read_text().splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, value = line.split("=", 1)
        value = value.strip()
        if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
            value = value[1:-1]
        values[key.strip()] = value
    return values


def token(n=40) -> str:
    alphabet = string.ascii_letters + string.digits
    return "".join(secrets.choice(alphabet) for _ in range(n))


def quote(value: str) -> str:
    if value == "" or any(c in value for c in " #\"'$\\`"):
        return '"' + value.replace("\\", "\\\\").replace('"', '\\"').replace("$", "\\$") + '"'
    return value


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--domain", required=True)
    ap.add_argument("--local-env", default=str(ROOT / ".env"))
    ap.add_argument("--wuzapi-env", help="local WuzAPI .env: reuse its admin/encryption/HMAC keys (migrated WuzAPI data needs them)")
    ap.add_argument("--out", default=str(OUT))
    ap.add_argument("--no-imports", action="store_true",
                    help="small VM: monthly Receita/places imports run elsewhere and are sent with deploy.sh")
    args = ap.parse_args()
    out = Path(args.out)

    local = parse(Path(args.local_env))
    previous = parse(out)
    wuz = parse(Path(os.path.expanduser(args.wuzapi_env))) if args.wuzapi_env else {}

    if not local.get("APP_KEY"):
        print("make-env: local .env has no APP_KEY", file=sys.stderr)
        return 1

    gen = {k: previous.get(k) or "" for k in GENERATED}
    for key, src in (("WUZAPI_ADMIN_TOKEN", "WUZAPI_ADMIN_TOKEN"), ("WUZAPI_GLOBAL_ENCRYPTION_KEY", "WUZAPI_GLOBAL_ENCRYPTION_KEY"),
                     ("WUZAPI_GLOBAL_HMAC_KEY", "WUZAPI_GLOBAL_HMAC_KEY")):
        if not gen[key] and wuz.get(src):
            gen[key] = wuz[src]
    for key in GENERATED:
        if not gen[key]:
            gen[key] = str(secrets.randbelow(900000) + 100000) if key == "REVERB_APP_ID" else token(32 if key == "WUZAPI_GLOBAL_ENCRYPTION_KEY" else 40)

    domain = args.domain.strip().lower()
    infra = {
        "APP_ENV": "production",
        "APP_DEBUG": "false",
        "APP_URL": f"https://{domain}",
        "APP_DOMAIN": domain,
        "LOG_CHANNEL": "stderr",
        "LOG_LEVEL": "info",
        "DB_CONNECTION": "pgsql",
        "DB_DATABASE": "zapleads",
        "DB_USERNAME": "zapleads",
        "DB_PASSWORD": gen["DB_PASSWORD"],
        "SESSION_DRIVER": "redis",
        "SESSION_SECURE_COOKIE": "true",
        "CACHE_STORE": "redis",
        "QUEUE_CONNECTION": "database",
        "BROADCAST_CONNECTION": "reverb",
        "FILESYSTEM_DISK": "public",
        "REDIS_CLIENT": "phpredis",
        "REDIS_PASSWORD": gen["REDIS_PASSWORD"],
        "REVERB_APP_ID": gen["REVERB_APP_ID"],
        "REVERB_APP_KEY": gen["REVERB_APP_KEY"],
        "REVERB_APP_SECRET": gen["REVERB_APP_SECRET"],
        "RECEITA_DB_DATABASE": "receita",
        "RECEITA_DB_USERNAME": "receita",
        "RECEITA_DB_PASSWORD": gen["RECEITA_DB_PASSWORD"],
        "WUZAPI_DB_PASSWORD": gen["WUZAPI_DB_PASSWORD"],
        "WUZAPI_ADMIN_TOKEN": gen["WUZAPI_ADMIN_TOKEN"],
        "WUZAPI_GLOBAL_ENCRYPTION_KEY": gen["WUZAPI_GLOBAL_ENCRYPTION_KEY"],
        "WUZAPI_GLOBAL_HMAC_KEY": gen["WUZAPI_GLOBAL_HMAC_KEY"],
        "OPERATIONS_HEALTH_TOKEN": gen["OPERATIONS_HEALTH_TOKEN"],
        "TWILIO_WEBHOOK_VALIDATE": "true",
        "PLACES_AUTO_IMPORT": "false" if args.no_imports else "true",
        "RECEITA_AUTO_IMPORT": "false" if args.no_imports else "true",
        "PLACES_DUCKDB_BIN": "duckdb",
    }

    lines = ["# FA labs production .env, generated by deploy/oci/make-env.py. Secrets: never commit.", ""]
    lines += [f"{k}={quote(v)}" for k, v in infra.items()]
    lines += ["", "# Integrations (copied from the local .env)"]
    for key, value in local.items():
        if key in DROP or key in infra:
            continue
        lines.append(f"{key}={quote(value)}")

    out.parent.mkdir(parents=True, exist_ok=True)
    out.write_text("\n".join(lines) + "\n")
    os.chmod(out, 0o600)
    copied = [k for k in local if k not in DROP and k not in infra]
    print(f"make-env: wrote {out}")
    print("make-env: copied from local:", " ".join(copied))
    return 0


if __name__ == "__main__":
    sys.exit(main())
