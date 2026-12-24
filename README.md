# Total Mail Queue

A WordPress plugin that puts every email the site sends through a managed queue. It sends at the pace you set, through the SMTP accounts you choose, within their daily and monthly limits, and keeps a searchable log of what went out. If the site starts sending far more than usual, for example because a spam bot is submitting a form, it warns you and can stop sending until you have looked.

The complete reference ships inside the plugin, under **Total Mail Queue → Documentation**.

**Requires** WordPress 6.8 or later and PHP 8.3 or later · **License** AGPLv3 or later

**Try it in your browser:** [open a demo in WordPress Playground](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/rpgmem/total-mail-queue/main/docs/playground/blueprint.json). It installs the latest release, fills the queue and the log with fictitious mail and signs you in as the administrator. Everything runs in your browser, nothing is really sent, and it is gone when you close the tab.

![Log](docs/screenshots/01-log.png)

## Queue and log

The plugin intercepts `wp_mail()`. The **Operation Mode** decides what happens next:
- **Queue** stores each message and sends a set number per interval through WP-Cron.
- **Block** holds everything until you switch back.
- **Disabled** leaves WordPress mail alone.

Failed messages are retried up to a limit you set, and you can resend them from the log. The Log and Retention lists filter by status, source, text and date range.

![Retention](docs/screenshots/02-retention.png)

## SMTP accounts

Add as many SMTP accounts as you need, each with a priority and daily and monthly sending limits. Test a connection before using it. When an account reaches its limit, the next one takes over, and an account can be kept switched off in reserve. Passwords are stored encrypted. Without any account, the plugin keeps whatever delivery the site already uses.

![SMTP accounts](docs/screenshots/03-smtp-accounts.png)

## Sources

Every email is tagged with the plugin or WordPress feature that sent it, such as WooCommerce, Contact Form 7 or password resets. New sources are detected on their own. For each source you can:
- switch it off, so its mail is held as "Blocked by source";
- give it a priority, so password resets go first;
- send it through a preferred SMTP account.

![Sources](docs/screenshots/04-sources.png)

## HTML templates

Wrap plain-text and HTML mail in one template with your own header, footer and colours. Tokens such as `{site_title}` and `{site_url}` are filled in. A live preview beside the form shows a sample email as you edit, before you save.

![Templates with live preview](docs/screenshots/05-templates-preview.png)

## Alerts and access

- **Alerts.** You get an email when the queue grows unexpectedly or when WordPress cannot send. With **Block on alert** on, the alert also switches the site to Block, so a flood stops until someone has looked. Password resets still go out unless you turn that off.
- **Access.** Administrators always have full access. They choose which other roles may view the plugin and which may manage it. SMTP accounts, Export / Import and one-time account-link emails stay administrator-only.

| Settings | Access |
| --- | --- |
| ![Settings](docs/screenshots/06-settings.png) | ![Access](docs/screenshots/07-access.png) |

## Cron

The queue is sent by WP-Cron, which only runs when someone visits the site. The **Cron** tab says whether the queue worker is running, asleep, waiting for an SMTP limit, overdue or stalled, with its next and last run. It also shows whether WP-Cron's visit trigger is on and which scheduled events are overdue. For administrators, it builds the server cron line to copy (WP-CLI, wget or curl) at the frequency you choose.

![Cron](docs/screenshots/10-cron.png)

## More

- **Export / Import:** plugin settings and SMTP accounts move between sites as an XML file.
- **Documentation:** a built-in tab that explains every screen and setting.
- **Dark mode:** for the plugin's own screens, either always on or following the operating system; where Free Form Certificate is active, its dark mode decides and this setting is shown disabled.

| Documentation | Dark mode |
| --- | --- |
| ![Documentation](docs/screenshots/08-documentation.png) | ![Dark mode](docs/screenshots/09-dark-mode.png) |

## Installation

1. Download `total-mail-queue-X.Y.Z.zip` from the [latest release](https://github.com/rpgmem/total-mail-queue/releases/latest).
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, choose the zip and activate it.
3. Open **Total Mail Queue → Settings**, set the Operation Mode to Queue and choose how many emails to send and how often.

Later updates arrive through the normal WordPress update screen, straight from this repository's releases. Each package is checked against its SHA-256 before it is installed.

The queue is sent by WP-Cron, so make sure it runs reliably. On a site behind a page cache, or with little traffic, call `wp-cron.php` from a server cron job every few minutes: the Cron tab gives the exact line.

## Documentation and credits

- [CHANGELOG.md](CHANGELOG.md): what changed in each release.
- This plugin is a fork of [Mail Queue](https://wordpress.org/plugins/mail-queue/) by WDM, which is GPLv3 or later.
- `lib/html2text-2.1.0` is [html2text](https://github.com/soundasleep/html2text) 2.1.0, MIT, with its own `LICENSE.md`; the folder names the release, and `HtmlPreview::HTML2TEXT_VERSION` builds the path from it.

Every screenshot above comes from a throwaway WordPress filled with invented people and data. `.github/scripts/screenshots/` holds the two scripts that rebuild them: `seed.php` and `capture.mjs`.
