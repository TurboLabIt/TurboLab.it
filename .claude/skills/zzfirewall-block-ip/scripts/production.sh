# Read-only. firewall.py sends it to production's shell, as `sh -s -- DAYS ADDRESS [ADDRESS…]`, and reads what it says:
#   @own NETWORK       ours: this server, whoever is connected to it now, what its own firewall whitelist lets in
#   @set ADDRESS SET   a zzfirewall set that holds the address
#   a log line         what the address asked of any site of this server, from the last DAYS days of nginx's logs
#   @end               it got to the end: without it, nothing above can be trusted
set -eu

days=$1
shift

whitelist=$(iptables -S ZZFIREWALL_WHITELISTER)
sets=$(ipset list -n | grep '^zzfw_')

for address in $(hostname -I) "${SSH_CONNECTION%% *}"; do
    echo "@own $address"
done
echo "$whitelist" | sed -n 's|.* -s \([0-9./]*\) .*-j ACCEPT.*|@own \1|p'

for name in $sets; do
    for address; do
        if ipset -q test "$name" "$address"; then
            echo "@set $address $name"
        fi
    done
done

starts_with="^($(echo "$*" | sed 's/[.]/[.]/g; s/ /|/g')) "
find /var/log/nginx -maxdepth 1 -type f -name '*access.log*' -mtime "-$days" -print0 \
    | xargs -0 -r nice -n 19 ionice -c 3 zcat -f \
    | LC_ALL=C nice -n 19 grep -E "$starts_with" \
    | head -n 300000

echo '@end'
