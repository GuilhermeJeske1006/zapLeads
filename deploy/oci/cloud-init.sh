#!/bin/bash
# Prepares the VM: Ubuntu 22.04/24.04, arm64 (OCI A1) or x86_64 (Hostinger KVM). Idempotent: run by
# `deploy.sh <host> setup` over SSH, or pasted as the instance's cloud-init script.
# APP_USER: the SSH user that deploys (ubuntu on OCI, root on Hostinger).
set -euxo pipefail
export DEBIAN_FRONTEND=noninteractive
APP_USER=${APP_USER:-ubuntu}

apt-get update
apt-get -y upgrade
apt-get install -y rsync git curl jq unattended-upgrades cloud-guest-utils
# Images with Docker preinstalled (Hostinger "Ubuntu + Docker") bring docker-ce: don't mix in docker.io.
if ! docker compose version >/dev/null 2>&1; then
    apt-get install -y docker.io docker-compose-v2 docker-buildx
fi
docker buildx version >/dev/null 2>&1 || apt-get install -y docker-buildx || apt-get install -y docker-buildx-plugin
systemctl enable --now docker
[ "$APP_USER" = root ] || usermod -aG docker "$APP_USER"

# Docker daemon: rotate logs, live-restore so a dockerd upgrade doesn't stop the stack.
cat > /etc/docker/daemon.json <<'JSON'
{ "log-driver": "json-file", "log-opts": { "max-size": "20m", "max-file": "5" }, "live-restore": true }
JSON
systemctl restart docker

# Firewall. OCI's Ubuntu image rejects everything but SSH in iptables: open HTTP/HTTPS (and HTTP/3)
# ahead of its REJECT rule. With ufw active (some VPS images), allow them there. Hostinger's panel
# firewall, when used, needs 22, 80, 443 tcp and 443 udp too.
if iptables -S INPUT 2>/dev/null | grep -q -- '-j REJECT'; then
    apt-get install -y netfilter-persistent iptables-persistent
    for rule in "-p tcp --dport 80" "-p tcp --dport 443" "-p udp --dport 443"; do
        iptables -C INPUT $rule -m state --state NEW -j ACCEPT 2>/dev/null || iptables -I INPUT 1 $rule -m state --state NEW -j ACCEPT
    done
    netfilter-persistent save
fi
if command -v ufw >/dev/null && ufw status | grep -q 'Status: active'; then
    ufw allow 22/tcp && ufw allow 80/tcp && ufw allow 443/tcp && ufw allow 443/udp
fi

# 4 GB swap: headroom for builds (Vite, Composer) and restores. Kept if the image already has swap.
if [ ! -f /swapfile ] && [ "$(swapon --show --noheadings | wc -l)" -eq 0 ]; then
    fallocate -l 4G /swapfile && chmod 600 /swapfile && mkswap /swapfile && swapon /swapfile
    echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi
sysctl -w vm.swappiness=10 && echo 'vm.swappiness=10' > /etc/sysctl.d/99-zapleads.conf

# Grow the root filesystem to the disk size (OCI boot volume chosen at creation).
root_dev="$(findmnt -n -o SOURCE /)"
if [[ "$root_dev" =~ ^(/dev/[a-z]+)([0-9]+)$ ]]; then
    growpart "${BASH_REMATCH[1]}" "${BASH_REMATCH[2]}" 2>/dev/null || true
    resize2fs "$root_dev" 2>/dev/null || true
fi

mkdir -p /opt/zapleads/app /opt/zapleads/backups
chown -R "$APP_USER:$APP_USER" /opt/zapleads

# Daily database backup at 03:10 (kept 14 days on the same disk: copy them off the VM).
cat > /etc/cron.d/zapleads-backup <<CRON
10 3 * * * $APP_USER /opt/zapleads/app/deploy/oci/backup.sh >> /opt/zapleads/backups/backup.log 2>&1
CRON

touch /opt/zapleads/.cloud-init-done
