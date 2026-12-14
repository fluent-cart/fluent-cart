#!/usr/bin/env bash
# Mechanical gate for a payment gateway: flags patterns DECISIONS.md / HARDENING.md settled.
# Usage: scan-gateway.sh <gateway dir> [more dirs...]   (exit 1 on any hit)
# Silence a reviewed line with a trailing "scan-ok: <reason>" comment.
set -u

if [ $# -eq 0 ]; then
    echo "usage: $0 <gateway dir> [...]" >&2
    exit 2
fi

for d in "$@"; do [ -e "$d" ] || { echo "not found: $d" >&2; exit 2; }; done

files=$(find "$@" -name '*.php' -not -path '*/vendor/*' -not -path '*/tests/*' -not -path '*/node_modules/*' 2>/dev/null)
count=$(printf '%s\n' "$files" | grep -c . || true)
echo "scan-gateway: $count PHP files"
[ "$count" -eq 0 ] && { echo "no PHP files found" >&2; exit 2; }

hits=0
report() { # $1 rule, $2 grep output
    [ -z "$2" ] && return
    echo
    echo "== $1"
    echo "$2"
    hits=$((hits + $(printf '%s\n' "$2" | grep -c .)))
}

scan() { printf '%s\n' "$files" | tr '\n' '\0' | xargs -0 grep -HnE "$1" 2>/dev/null | grep -v 'scan-ok' | grep -vE '^[^:]+:[0-9]+:\s*(//|\*|#)'; }

report "D-09 subscription status guard on 'pending' only — use [pending, intended]" \
    "$(scan "(->status\s*(===|!==|==|!=)\s*(Status::SUBSCRIPTION_PENDING|'pending')|(Status::SUBSCRIPTION_PENDING|'pending')\s*(===|!==|==|!=)\s*\\\$[A-Za-z_]*[Ss]ub[A-Za-z_]*->status|where\('status',\s*(Status::SUBSCRIPTION_PENDING|'pending')\))" \
        | awk '{ l=$0; sub(/^[^:]+:[0-9]+:/, "", l); if (l ~ /[Ss]ub/ && tolower(l) !~ /intended|setup_statuses|transaction|txn|order->/) print }')"

report "D-14 idempotency key built from a card token / nonce — use getIdempotencySeed()" \
    "$(scan "(idempotency_key|Idempotency-Key|request_id)" | grep -iE '(token|nonce|source_?id)')"

report "D-22 hardcoded zero-decimal list — rounding uses Money::getDecimals(); a wire list needs a doc URL on the line or the 2 above" \
    "$(printf '%s\n' "$files" | tr '\n' '\0' | xargs -0 grep -HinE -B2 "zero_?decimal[A-Za-z_]*\s*=\s*(\[|array\()|=\s*\[\s*'(JPY|KRW|HUF|ISK|TWD)'" 2>/dev/null \
        | awk '
            /^--$/ { url=0; next }
            { if ($0 ~ /https?:\/\//) url=1 }
            /^[^:]+:[0-9]+:/ { if (!url && $0 !~ /scan-ok/) print; url=0; next }
          ')"

report "D-06 refund inside a subscription-failure path — keep the money, retry by cron" \
    "$(printf '%s\n' "$files" | tr '\n' '\0' | xargs -0 awk '
        FNR==1 { fn=""; c=0 }
        /function[ \t]+[A-Za-z_0-9]+/ { match($0, /function[ \t]+[A-Za-z_0-9]+/); fn=substr($0, RSTART+9, RLENGTH-9); gsub(/[ \t]/, "", fn); c=0 }
        /(create[A-Za-z]*Subscription[A-Za-z]*\(|\x27subscriptions\x27[ \t]*,|\/subscriptions\x27)/ && $0 !~ /function/ { c=1 }
        ((fn ~ /[Ff]ail/ && fn ~ /[Ss]ubscri/) || c) && $0 ~ /(->refund|[Rr]efund[A-Za-z]*\(|\x27refunds\x27)/ && $0 !~ /scan-ok/ && $0 !~ /^[ \t]*(\/\/|\*)/ {
            print FILENAME ":" FNR ":" $0
        }' 2>/dev/null)"

report "D-08 vendor_subscription_id written before the remote create in the same function" \
    "$(printf '%s\n' "$files" | tr '\n' '\0' | xargs -0 awk '
        function flush() { if (w && c && w < c) print pf ":" w ":" wl; w=0; c=0 }
        FNR==1 { flush(); pf=FILENAME }
        /function[ \t]+[A-Za-z_0-9]+/ { flush() }
        (/\x27vendor_subscription_id\x27[ \t]*=>[ \t]*[^ \t\x27]/ || /->vendor_subscription_id[ \t]*=[^=>]/) && $0 !~ /=>[ \t]*\$[A-Za-z_]+->vendor_subscription_id/ && $0 !~ /(where|firstOrCreate|first)\(/ && !w && $0 !~ /scan-ok/ { w=FNR; wl=$0 }
        /(create[A-Za-z]*Subscription[A-Za-z]*\(|\x27subscriptions\x27[ \t]*,|\/subscriptions\x27)/ && !c && $0 !~ /function/ { c=FNR }
        END { flush() }' 2>/dev/null)"

echo
if [ "$hits" -gt 0 ]; then
    echo "scan-gateway: $hits hit(s). Fix, or mark a reviewed line with 'scan-ok: <reason>'."
    exit 1
fi
echo "scan-gateway: clean"
