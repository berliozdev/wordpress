#!/usr/bin/env bash
# Lance tous les tests autonomes (aucune dépendance WordPress).
set -uo pipefail
cd "$(dirname "$0")/.."
PHP="${PHP:-php}"
status=0
for t in tests/test_*.php; do
    if out=$("$PHP" "$t" 2>&1); then
        echo "OK      $t ($(grep -c '^ok:' <<<"$out") vérifications)"
    else
        echo "ÉCHEC   $t"
        grep -v '^ok:' <<<"$out"
        status=1
    fi
done
exit $status
