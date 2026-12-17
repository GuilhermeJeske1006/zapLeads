#!/bin/bash
# Prepares the OCI VM (Ubuntu 24.04 aarch64, VM.Standard.A1.Flex). Idempotent: run by
# `deploy.sh <ip> setup` over SSH, or pasted as the instance's cloud-init script.
set -euxo pipefail
export DEBIAN_FRONTEND=noninteractive

apt-get update
apt-get -y upgrade
apt-get install -y docker.io docker-compose-v2 docker-buildx rsync git curl jq unattended-upgrades netfilter-persistent
systemctl enable --now docker
usermod -aG docker ubuntu

# Docker daemon: rotate logs, live-restore so a dockerd upgrade doesn't stop the stack.
cat > /etc/docker/daemon.json <<'JSON'
{ "log-driver": "json-file", "log-opts": { "max-size": "20m", "max-file": "5" }, "live-restore": true }
JSON
systemctl restart docker

# OCI's Ubuntu image rejects everything but SSH in iptables: open HTTP/HTTPS (and HTTP/3).
for rule in "-p tcp --dport 80" "-p tcp --dport 443" "-p udp --dport 443"; do
    iptables -C INPUT $rule -m state --state NEW -j ACCEPT 2>/dev/null || iptables -I INPUT 5 $rule -m state --state NEW -j ACCEPT
done
netfilter-persistent save

# 4 GB swap: headroom for builds and the monthly imports.
if [ ! -f /swapfile ]; then
    fallocate -l 4G /swapfile && chmod 600 /swapfile && mkswap /swapfile && swapon /swapfile
    echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi
sysctl -w vm.swappiness=10 && echo 'vm.swappiness=10' > /etc/sysctl.d/99-zapleads.conf

# Grow the root filesystem to the boot volume size chosen at creation.
growpart /dev/sda 1 2>/dev/null || true
resize2fs /dev/sda1 2>/dev/null || true

mkdir -p /opt/zapleads/app /opt/zapleads/backups
chown -R ubuntu:ubuntu /opt/zapleads

# Daily database backup at 03:10 (kept 14 days on the boot volume).
cat > /etc/cron.d/zapleads-backup <<'CRON'
10 3 * * * ubuntu /opt/zapleads/app/deploy/oci/backup.sh >> /opt/zapleads/backups/backup.log 2>&1
CRON

touch /opt/zapleads/.cloud-init-done
