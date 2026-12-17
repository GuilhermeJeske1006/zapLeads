#!/usr/bin/env bash
# Run in OCI Cloud Shell (already authenticated). Creates the network once
# (VCN, internet gateway, route, security list: 22, 80, 443/tcp, 443/udp,
# public subnet) and retries launching the Always Free Ampere VM until the
# region has capacity: 4 OCPU / 24 GB first, then 2 OCPU / 12 GB.
#   bash oci-launch.sh ~/zapleads.pub      (log: ~/zl-launch.log)
set -u
PUB=${1:?public key file}
C=$OCI_TENANCY
NAME=zapleads-prod
q() { oci "$@" --raw-output 2>/dev/null; }

AD=$(q iam availability-domain list -c "$C" --query 'data[0].name')
VCN=$(q network vcn list -c "$C" --display-name zapleads-vcn --query 'data[0].id')
if [ -z "$VCN" ] || [ "$VCN" = null ]; then
  VCN=$(q network vcn create -c "$C" --display-name zapleads-vcn --cidr-blocks '["10.0.0.0/16"]' \
    --dns-label zapleads --wait-for-state AVAILABLE --query data.id)
  IGW=$(q network internet-gateway create -c "$C" --vcn-id "$VCN" --display-name zapleads-igw \
    --is-enabled true --wait-for-state AVAILABLE --query data.id)
  RT=$(q network vcn get --vcn-id "$VCN" --query 'data."default-route-table-id"')
  oci network route-table update --rt-id "$RT" --force \
    --route-rules "[{\"destination\":\"0.0.0.0/0\",\"destinationType\":\"CIDR_BLOCK\",\"networkEntityId\":\"$IGW\"}]" >/dev/null
  SL=$(q network vcn get --vcn-id "$VCN" --query 'data."default-security-list-id"')
  tcp() { echo "{\"source\":\"0.0.0.0/0\",\"protocol\":\"6\",\"tcpOptions\":{\"destinationPortRange\":{\"min\":$1,\"max\":$1}}}"; }
  oci network security-list update --security-list-id "$SL" --force \
    --egress-security-rules '[{"destination":"0.0.0.0/0","protocol":"all"}]' \
    --ingress-security-rules "[$(tcp 22),$(tcp 80),$(tcp 443),{\"source\":\"0.0.0.0/0\",\"protocol\":\"17\",\"udpOptions\":{\"destinationPortRange\":{\"min\":443,\"max\":443}}},{\"source\":\"0.0.0.0/0\",\"protocol\":\"1\",\"icmpOptions\":{\"type\":3,\"code\":4}},{\"source\":\"10.0.0.0/16\",\"protocol\":\"1\",\"icmpOptions\":{\"type\":3}}]" >/dev/null
fi
SUB=$(q network subnet list -c "$C" --vcn-id "$VCN" --display-name zapleads-public --query 'data[0].id')
if [ -z "$SUB" ] || [ "$SUB" = null ]; then
  SUB=$(q network subnet create -c "$C" --vcn-id "$VCN" --display-name zapleads-public \
    --cidr-block 10.0.0.0/24 --dns-label pub --wait-for-state AVAILABLE --query data.id)
fi
IMG=$(q compute image list -c "$C" --operating-system "Canonical Ubuntu" --operating-system-version 24.04 \
  --shape VM.Standard.A1.Flex --sort-by TIMECREATED --sort-order DESC --query 'data[0].id')
echo "AD=$AD VCN=$VCN SUB=$SUB IMG=$IMG"
[ -n "$SUB" ] && [ -n "$IMG" ] || { echo "network/image lookup failed"; exit 1; }

n=0
while :; do
  n=$((n + 1))
  for cfg in 4:24 2:12; do
    o=${cfg%:*}; m=${cfg#*:}
    out=$(oci compute instance launch -c "$C" --availability-domain "$AD" --display-name "$NAME" \
      --shape VM.Standard.A1.Flex --shape-config "{\"ocpus\":$o,\"memoryInGBs\":$m}" \
      --image-id "$IMG" --subnet-id "$SUB" --assign-public-ip true --boot-volume-size-in-gbs 150 \
      --ssh-authorized-keys-file "$PUB" --query data.id --raw-output --no-retry 2>&1)
    if [ $? -eq 0 ]; then echo "$(date) LAUNCHED $o/$m $out"; exit 0; fi
    echo "$(date) try $n $o/$m: $(echo "$out" | grep -oE '"message": "[^"]{0,80}' | head -1)"
    sleep 70
  done
done
