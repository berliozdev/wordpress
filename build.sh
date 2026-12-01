#!/usr/bin/env bash
#
# Berlioz Dev — construit berlioz-dev.zip installable dans WordPress 5.6 à 7.x
# (Extensions → Ajouter → Téléverser). Le zip contient le dossier berlioz-dev/
# à sa racine (chemin attendu par l'installeur d'extensions et par
# Plugin_Upgrader pour la mise à jour par la plateforme).
#
set -euo pipefail
cd "$(dirname "$0")"

PHP="${PHP:-php}"
ZIP="berlioz-dev.zip"
rm -f "$ZIP"

if ! command -v "$PHP" >/dev/null 2>&1; then
    echo "PHP introuvable (variable PHP=...) : lint impossible, construction refusée." >&2
    exit 1
fi
count=0
while IFS= read -r -d '' file; do
    "$PHP" -l "$file" >/dev/null
    count=$((count + 1))
done < <(find berlioz-dev -name '*.php' -print0)
echo "php -l : OK sur $count fichiers PHP ($("$PHP" -r 'echo PHP_VERSION;'))"

zip -r -X -q "$ZIP" berlioz-dev \
    -x '*.DS_Store' \
    -x '*__MACOSX*' \
    -x '*.git*'

echo
echo "Contenu de $ZIP :"
unzip -l "$ZIP"
echo "sha256 : $(shasum -a 256 "$ZIP" | cut -d' ' -f1)"
