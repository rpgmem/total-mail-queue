---
name: i18n-string
description: Add, change or remove a translatable string in this plugin — the English source call, the .pot and pt_BR .po entries, the compiled catalogues and the translation guards. Use whenever a diff touches __(), _e(), esc_html__(), _x(), _n() or a script's localized strings.
---

# Changing a translatable string

The rules behind this are in `CLAUDE.md` "Language" and `CLAUDE.md` "Translations".

## 1. The source string

- English, in the source call, with the text domain `total-mail-queue`. A string the code cannot read as a literal (built at run time) is not extracted; keep every user-facing string a literal.
- An apostrophe inside a single-quoted PHP literal is escaped: `'Point your phone\'s camera'`. Run `php -l` on the file after editing, because a wrong escape breaks the file, not the catalogue.
- Use `_x()` with a context when the same English word needs two translations, and `_n()` for a count.
- Add a `/* translators: */` comment above a call with placeholders, naming what each one is.

## 2. The catalogues

Never edit the `.pot` or a compiled file by hand. Run the script, translate, run it again:

```
bash bin/i18n.sh
```

- It extracts `languages/total-mail-queue.pot` from the sources and the plugin header, merges it into `languages/total-mail-queue-pt_BR.po` (a changed string's old entry goes, a new one arrives with `msgstr ""`) and compiles the `.mo` and the `.l10n.php` through `php bin/compile-translations.php`.
- Fill each new `msgstr` in the `.po`, by hand or in Loco: an empty one leaves pt_BR rendering the English. Plurals take `msgstr[0]` and `msgstr[1]`.
- Then run `bash bin/i18n.sh` again to recompile.

## 3. pt_BR wording

- Write natural Brazilian Portuguese for an operator in a public school network, not a word-for-word copy of the English.
- *Configurações* for "Settings". A path a reader is sent to ("Settings → Tab") names the tab exactly as translated.

## 4. Prove it

```
vendor/bin/phpunit --filter 'TranslationSourceCoverage|TranslationCatalogueAgreement|CommentLanguage'
```
