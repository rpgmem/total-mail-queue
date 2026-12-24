#!/usr/bin/env bash
#
# Refresh the translation catalogues after changing a translatable string.
#
#   bash bin/i18n.sh
#
# 1. Extracts every string from the PHP sources into languages/*.pot, plus the
#    plugin header fields WordPress translates on the Plugins screen.
# 2. Merges the .pot into each .po, keeping the translations already there
#    and dropping the entries no call site uses any more.
# 3. Compiles each .po through bin/compile-translations.php.
#
# Translate the new or changed entries in the .po files, then run it again
# to recompile. Needs GNU gettext (xgettext, msgcat, msgmerge, msgattrib,
# msgfmt). TranslationSourceCoverageTest fails when a source string has no
# translation, or an entry has no call site.

set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"

main="total-mail-queue.php"
pot="languages/total-mail-queue.pot"
version=$(grep -m1 -E 'Version:' "$main" | sed -E 's/.*Version:[[:space:]]*//')
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

xgettext --language=PHP --from-code=UTF-8 --sort-by-file --no-wrap \
	--keyword=__ --keyword=_e --keyword=esc_html__ --keyword=esc_html_e \
	--keyword=esc_attr__ --keyword=esc_attr_e --keyword=_x:1,2c \
	--keyword=esc_html_x:1,2c --keyword=esc_attr_x:1,2c \
	--keyword=_n:1,2 --keyword=_nx:1,2,4c --keyword=_n_noop:1,2 \
	--add-comments=translators: \
	--package-name="Total Mail Queue" --package-version="$version" \
	--msgid-bugs-address="https://github.com/rpgmem/total-mail-queue/issues" \
	-o "$work/code.pot" "$main" $(find src -name "*.php" | sort)

# The header fields are translated by WordPress on the Plugins screen, but
# they are not __() calls, so xgettext cannot see them.
{
	printf 'msgid ""\nmsgstr ""\n"Content-Type: text/plain; charset=UTF-8\\n"\n'
	for field in 'Plugin Name' 'Plugin URI' 'Description' 'Author' 'Author URI'; do
		value=$(grep -m1 -E "^[[:space:]]*\*[[:space:]]*${field}:" "$main" | sed -E "s/.*${field}:[[:space:]]*//")
		printf '\n#. Plugin header: %s\nmsgid "%s"\nmsgstr ""\n' "$field" "$value"
	done
} >"$work/header.pot"

# xgettext leaves the charset as a placeholder; the sources are UTF-8.
sed -i 's/charset=CHARSET/charset=UTF-8/' "$work/code.pot"
msgcat --use-first --no-wrap --sort-by-file -o "$pot" "$work/code.pot" "$work/header.pot"

shopt -s nullglob
for po in languages/*.po; do
	msgmerge --quiet --update --backup=none --no-wrap --no-fuzzy-matching "$po" "$pot"
	msgattrib --no-obsolete --no-wrap -o "$po" "$po"
done
php bin/compile-translations.php

echo "Catalogues refreshed."
